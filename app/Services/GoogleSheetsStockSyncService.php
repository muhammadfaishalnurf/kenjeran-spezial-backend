<?php

namespace App\Services;

use App\Models\GoogleSheetsConnection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

class GoogleSheetsStockSyncService
{
    private const HEADERS = [
        'Kode Barang', 'Nama Produk', 'Kategori', 'Motif', 'Ukuran',
        'Harga Modal', 'Harga Jual', 'Stok Awal', 'Barang Masuk',
        'Barang Keluar', 'Stok Akhir', 'Tanggal Update',
    ];

    public function __construct(private readonly GoogleSheetsClient $google)
    {
    }

    public function run(): array
    {
        $connection = GoogleSheetsConnection::where('connection_key', 'primary')->first();
        if (! $connection || ! $connection->refresh_token) {
            throw new GoogleSheetsException('Hubungkan akun Google terlebih dahulu.', 401);
        }
        if (! $connection->spreadsheet_id) {
            throw new GoogleSheetsException('Pilih URL spreadsheet sebelum sinkronisasi.', 422);
        }

        $lockToken = (string) Str::uuid();
        $locked = GoogleSheetsConnection::query()
            ->whereKey($connection->id)
            ->where(function ($query) {
                $query->whereNull('sync_lock_expires_at')
                    ->orWhere('sync_lock_expires_at', '<', now());
            })
            ->update([
                'sync_lock_token' => $lockToken,
                'sync_lock_expires_at' => now()->addMinutes(5),
                'updated_at' => now(),
            ]);

        if (! $locked) {
            throw new GoogleSheetsException('Sinkronisasi Google Sheets sedang berjalan. Tunggu lalu coba lagi.', 409);
        }

        try {
            $connection->refresh();
            $this->google->ensureStockSheet($connection, $connection->spreadsheet_id);
            $existingRows = $this->google->getValues(
                $connection,
                $connection->spreadsheet_id,
                'Stock!A:L',
            );
            if ($existingRows !== []) {
                $header = array_slice(array_pad($existingRows[0], count(self::HEADERS), ''), 0, count(self::HEADERS));
                if ($header !== self::HEADERS) {
                    throw new GoogleSheetsException(
                        "Header tab 'Stock' tidak sesuai template POS. Periksa tab sebelum sinkronisasi.",
                        409,
                    );
                }
            }

            $values = [self::HEADERS];
            foreach ($this->productSnapshot() as $product) {
                $values[] = [
                    $product['code'],
                    $product['name'],
                    $product['category'],
                    $product['pattern'],
                    $product['size'],
                    $product['cost_price'],
                    $product['sale_price'],
                    $product['opening_stock'],
                    $product['inbound_total'],
                    $product['outbound_total'],
                    $product['stock'],
                    $product['updated_at'],
                ];
            }

            $rowCount = max(count($existingRows), count($values));
            for ($row = 0; $row < $rowCount; $row++) {
                $values[$row] = array_pad($values[$row] ?? [], count(self::HEADERS), '');
            }
            $this->google->updateStockValues($connection, $connection->spreadsheet_id, $values);

            $finishedAt = now();
            $message = 'Stok POS berhasil diperbarui ke Google Sheets.';
            $connection->forceFill([
                'last_status' => 'success',
                'last_message' => $message,
                'last_synced_at' => $finishedAt,
            ])->save();
            $this->recordRun('success', $message, $finishedAt);

            return [
                'status' => 'success',
                'message' => $message,
                'finished_at' => $finishedAt->toIso8601String(),
                'spreadsheet_title' => $connection->spreadsheet_title,
            ];
        } catch (\Throwable $error) {
            $status = $error instanceof GoogleSheetsException && $error->status === 409
                ? 'conflict'
                : 'failed';
            $finishedAt = now();
            $message = $error->getMessage();
            $connection->forceFill([
                'last_status' => $status,
                'last_message' => $message,
            ])->save();
            $this->recordRun($status, $message, $finishedAt);

            throw $error;
        } finally {
            GoogleSheetsConnection::query()
                ->whereKey($connection->id)
                ->where('sync_lock_token', $lockToken)
                ->update([
                    'sync_lock_token' => null,
                    'sync_lock_expires_at' => null,
                    'updated_at' => now(),
                ]);
        }
    }

    public function runScheduled(): ?array
    {
        $connection = GoogleSheetsConnection::where('connection_key', 'primary')->first();
        if (! $connection || ! $connection->refresh_token || ! $connection->spreadsheet_id) {
            return null;
        }

        return $this->run();
    }

    private function productSnapshot(): array
    {
        $totals = DB::table('stock_movements')
            ->select('product_id')
            ->selectRaw("SUM(CASE WHEN quantity_delta > 0 AND type <> 'opening' THEN quantity_delta ELSE 0 END) as inbound_total")
            ->selectRaw('SUM(CASE WHEN quantity_delta < 0 THEN -quantity_delta ELSE 0 END) as outbound_total')
            ->selectRaw("SUM(CASE WHEN type = 'opening' THEN quantity_delta ELSE 0 END) as opening_stock")
            ->groupBy('product_id')
            ->get()
            ->keyBy('product_id');

        return DB::table('products')
            ->whereNull('deleted_at')
            ->orderBy('code')
            ->get([
                'id', 'code', 'name', 'category', 'pattern', 'size',
                'cost_price', 'sale_price', 'stock', 'updated_at',
            ])
            ->map(function (\stdClass $product) use ($totals) {
                $movementTotals = $totals->get($product->id);

                return [
                    'code' => (string) $product->code,
                    'name' => (string) $product->name,
                    'category' => (string) $product->category,
                    'pattern' => (string) ($product->pattern ?? ''),
                    'size' => (string) ($product->size ?? ''),
                    'cost_price' => (float) $product->cost_price,
                    'sale_price' => (float) $product->sale_price,
                    'stock' => (int) $product->stock,
                    'inbound_total' => (int) ($movementTotals->inbound_total ?? 0),
                    'outbound_total' => (int) ($movementTotals->outbound_total ?? 0),
                    'opening_stock' => (int) ($movementTotals->opening_stock ?? 0),
                    'updated_at' => $product->updated_at
                        ? \Illuminate\Support\Carbon::parse($product->updated_at)->toDateString()
                        : now()->toDateString(),
                ];
            })
            ->all();
    }

    private function recordRun(string $status, string $message, $finishedAt): void
    {
        DB::table('sync_runs')->insert([
            'status' => $status,
            'message' => mb_substr($message, 0, 2000),
            'finished_at' => $finishedAt,
            'created_at' => $finishedAt,
            'updated_at' => $finishedAt,
        ]);
    }
}
