<?php

namespace App\Services;

use App\Models\GoogleSheetsConnection;
use App\Models\GoogleSheetsStockState;
use App\Models\Product;
use App\Models\StockMovement;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use PhpOffice\PhpSpreadsheet\Cell\Coordinate;
use PhpOffice\PhpSpreadsheet\Cell\DataType;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Style\Alignment;
use PhpOffice\PhpSpreadsheet\Style\Fill;
use PhpOffice\PhpSpreadsheet\Worksheet\Worksheet;

class GoogleSheetsStockSyncService
{
    private const STOCK_SHEET = 'Stock';
    private const META_SHEET = '__POS_META';
    private const HEADERS = [
        'Kode Barang', 'Nama Produk', 'Kategori', 'Motif', 'Ukuran',
        'Harga Modal', 'Harga Jual', 'Stok Awal', 'Barang Masuk',
        'Barang Keluar', 'Stok Akhir', 'Tanggal Update',
    ];
    private const META_HEADERS = [
        'Kode Barang', 'Versi Stok', 'Barang Masuk', 'Barang Keluar',
        'Stok POS', 'Fingerprint Produk',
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
            throw new GoogleSheetsException('Masukkan URL Google Sheets sebelum memulai sinkronisasi.', 422);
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
            $this->google->ensureStockSheets($connection, $connection->spreadsheet_id);
            $inputValues = $this->readGoogleValues($connection, $connection->spreadsheet_id);
            $inputFingerprint = $this->valuesFingerprint($inputValues);
            $spreadsheet = $this->spreadsheetFromValues($inputValues);
            $stockSheet = $this->resolveStockSheet($spreadsheet);
            $metaSheet = $spreadsheet->getSheetByName(self::META_SHEET);
            if ($metaSheet && $this->isBlankSheet($metaSheet)) {
                $metaSheet = null;
            }
            $products = $this->productSnapshot();
            $inspection = $this->inspectWorkbook($stockSheet, $metaSheet, $products);

            if ($inspection['conflicts'] !== []) {
                throw new GoogleSheetsException(
                    'Konflik spreadsheet: '.implode('; ', array_slice($inspection['conflicts'], 0, 5)),
                    409,
                );
            }

            $this->applyWorkbookMovements($inspection['movements']);
            $products = $this->productSnapshot();
            $this->writeWorkbook($spreadsheet, $stockSheet, $products);

            $stockValues = $this->worksheetValues($stockSheet, 12);
            $metaSheet = $spreadsheet->getSheetByName(self::META_SHEET);
            if (! $metaSheet) {
                throw new GoogleSheetsException('Sheet metadata sinkronisasi tidak ditemukan.', 500);
            }
            $metaValues = $this->worksheetValues($metaSheet, count(self::META_HEADERS));

            $this->saveCheckpoint($products);
            $latestValues = $this->readGoogleValues($connection, $connection->spreadsheet_id);
            if (! hash_equals($inputFingerprint, $this->valuesFingerprint($latestValues))) {
                throw new GoogleSheetsException(
                    'Spreadsheet berubah selama sinkronisasi; perubahan dipertahankan. Periksa stok lalu sinkronkan kembali.',
                    409,
                );
            }

            $this->google->updateValues($connection, $connection->spreadsheet_id, [
                [
                    'range' => "'".self::STOCK_SHEET."'!A1:L".count($stockValues),
                    'values' => $stockValues,
                ],
                [
                    'range' => "'".self::META_SHEET."'!A1:F".count($metaValues),
                    'values' => $metaValues,
                ],
            ]);
            $finishedAt = now();
            $message = 'Google Sheets berhasil disinkronkan.';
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

    private function readGoogleValues(GoogleSheetsConnection $connection, string $spreadsheetId): array
    {
        return [
            'stock' => $this->google->getValues($connection, $spreadsheetId, "'".self::STOCK_SHEET."'!A:L"),
            'meta' => $this->google->getValues($connection, $spreadsheetId, "'".self::META_SHEET."'!A:F"),
        ];
    }

    private function spreadsheetFromValues(array $values): Spreadsheet
    {
        $spreadsheet = new Spreadsheet();
        $stockSheet = $spreadsheet->getActiveSheet();
        $stockSheet->setTitle(self::STOCK_SHEET);
        $metaSheet = $spreadsheet->createSheet();
        $metaSheet->setTitle(self::META_SHEET);

        $this->populateSheet($stockSheet, $values['stock'] ?? []);
        $this->populateSheet($metaSheet, $values['meta'] ?? []);

        return $spreadsheet;
    }

    private function populateSheet(Worksheet $sheet, array $rows): void
    {
        foreach ($rows as $rowIndex => $row) {
            foreach ($row as $columnIndex => $value) {
                if ($value === null || $value === '') {
                    continue;
                }

                $coordinate = Coordinate::stringFromColumnIndex($columnIndex + 1).($rowIndex + 1);
                if (is_string($value)) {
                    $sheet->setCellValueExplicit($coordinate, $value, DataType::TYPE_STRING);
                } else {
                    $sheet->setCellValue($coordinate, $value);
                }
            }
        }
    }

    private function worksheetValues(Worksheet $sheet, int $columnCount): array
    {
        $lastColumn = Coordinate::stringFromColumnIndex($columnCount);
        $lastRow = max(1, $sheet->getHighestDataRow());
        $rows = $sheet->rangeToArray(
            "A1:{$lastColumn}{$lastRow}",
            null,
            false,
            false,
            false,
        );

        return array_map(
            fn (array $row) => array_map(
                fn ($value) => $value === null ? '' : $value,
                array_slice(array_pad($row, $columnCount, ''), 0, $columnCount),
            ),
            $rows,
        );
    }

    private function valuesFingerprint(array $values): string
    {
        $normalized = [
            $this->normalizeGrid($values['stock'] ?? [], 12),
            $this->normalizeGrid($values['meta'] ?? [], count(self::META_HEADERS)),
        ];

        return hash('sha256', json_encode(
            $normalized,
            JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRESERVE_ZERO_FRACTION | JSON_THROW_ON_ERROR,
        ));
    }

    private function normalizeGrid(array $rows, int $columnCount): array
    {
        $grid = [];
        foreach ($rows as $row) {
            $normalizedRow = [];
            for ($column = 0; $column < $columnCount; $column++) {
                $value = $row[$column] ?? null;
                $normalizedRow[] = $value === '' ? null : $value;
            }
            $grid[] = $normalizedRow;
        }

        while ($grid !== [] && ! array_filter(end($grid), fn ($value) => $value !== null)) {
            array_pop($grid);
        }

        return $grid;
    }

    private function resolveStockSheet(Spreadsheet $spreadsheet): Worksheet
    {
        $sheet = $spreadsheet->getSheetByName(self::STOCK_SHEET);
        if ($sheet) {
            if ($this->isBlankSheet($sheet)) {
                $sheet->fromArray(self::HEADERS, null, 'A1');

                return $sheet;
            }
            if ($this->readHeaders($sheet) !== self::HEADERS) {
                throw new GoogleSheetsException("Header sheet 'Stock' tidak sesuai template POS.", 409);
            }

            return $sheet;
        }

        $active = $spreadsheet->getActiveSheet();
        if ($this->isBlankSheet($active)) {
            $active->setTitle(self::STOCK_SHEET);
            $active->fromArray(self::HEADERS, null, 'A1');

            return $active;
        }
        if ($this->readHeaders($active) === self::HEADERS) {
            $active->setTitle(self::STOCK_SHEET);

            return $active;
        }

        throw new GoogleSheetsException("Sheet 'Stock' tidak ditemukan; buat sheet Stock dengan header template POS.", 409);
    }

    private function inspectWorkbook(Worksheet $sheet, ?Worksheet $metaSheet, array $products): array
    {
        $byCode = [];
        foreach ($products as $product) {
            $byCode[(string) $product['code']] = $product;
        }

        $meta = [];
        if ($metaSheet) {
            if ($this->readHeaders($metaSheet, count(self::META_HEADERS)) !== self::META_HEADERS) {
                return ['movements' => [], 'conflicts' => ['Metadata sinkronisasi rusak; jangan mengedit sheet tersembunyi.']];
            }
            for ($row = 2; $row <= $metaSheet->getHighestDataRow(); $row++) {
                $code = trim((string) $metaSheet->getCell("A{$row}")->getValue());
                if ($code !== '') {
                    if (isset($meta[$code])) {
                        return ['movements' => [], 'conflicts' => ["Kode {$code} duplikat pada metadata sinkronisasi."]];
                    }
                    $meta[$code] = [
                        'version' => $this->nonNegativeInt($metaSheet->getCell("B{$row}")->getValue(), $code),
                        'inbound' => $this->nonNegativeInt($metaSheet->getCell("C{$row}")->getValue(), $code),
                        'outbound' => $this->nonNegativeInt($metaSheet->getCell("D{$row}")->getValue(), $code),
                        'stock' => $this->nonNegativeInt($metaSheet->getCell("E{$row}")->getValue(), $code),
                        'fingerprint' => (string) $metaSheet->getCell("F{$row}")->getValue(),
                    ];
                }
            }
        }

        $stateByProduct = GoogleSheetsStockState::query()->get()->keyBy('product_id');
        $seen = [];
        $movements = [];
        $conflicts = [];
        $newWorkbook = $this->isBlankDataArea($sheet)
            && $meta === []
            && $stateByProduct->isEmpty();
        if ($newWorkbook) {
            return ['movements' => [], 'conflicts' => [], 'new_workbook' => true];
        }
        if ($this->isBlankDataArea($sheet)) {
            return [
                'movements' => [],
                'conflicts' => ['Workbook tidak memiliki baris stok padahal sudah ada baseline; pulihkan baris atau pilih workbook yang benar.'],
            ];
        }

        for ($row = 2; $row <= $sheet->getHighestDataRow(); $row++) {
            $codeValue = $sheet->getCell("A{$row}")->getValue();
            if ($codeValue === null || trim((string) $codeValue) === '') {
                continue;
            }
            $code = trim((string) $codeValue);
            if (isset($seen[$code])) {
                $conflicts[] = "Kode {$code} muncul lebih dari sekali.";
                continue;
            }
            $seen[$code] = true;
            $product = $byCode[$code] ?? null;
            if (! $product) {
                $conflicts[] = "Kode {$code} tidak ditemukan di POS.";
                continue;
            }

            try {
                $inbound = $this->nonNegativeInt($sheet->getCell("I{$row}")->getValue(), $code);
                $outbound = $this->nonNegativeInt($sheet->getCell("J{$row}")->getValue(), $code);
                $excelStock = $this->nonNegativeInt($sheet->getCell("K{$row}")->getValue(), $code);
                $fingerprint = $this->rowFingerprint([
                    $sheet->getCell("B{$row}")->getValue(),
                    $sheet->getCell("C{$row}")->getValue(),
                    $sheet->getCell("D{$row}")->getValue(),
                    $sheet->getCell("E{$row}")->getValue(),
                    $sheet->getCell("F{$row}")->getValue(),
                    $sheet->getCell("G{$row}")->getValue(),
                    $sheet->getCell("H{$row}")->getValue(),
                ]);
            } catch (GoogleSheetsException $error) {
                $conflicts[] = $error->getMessage();
                continue;
            }

            $state = $stateByProduct->get($product['id']);
            $saved = $meta[$code] ?? null;
            $productFingerprint = $this->productFingerprint($product);
            if (! $state && $saved && hash_equals($saved['fingerprint'], $fingerprint)) {
                $state = new GoogleSheetsStockState([
                    'product_id' => $product['id'],
                    'inbound_total' => $saved['inbound'],
                    'outbound_total' => $saved['outbound'],
                    'stock_version' => $saved['version'],
                    'stock' => $saved['stock'],
                    'product_fingerprint' => $saved['fingerprint'],
                ]);
                $state->save();
            } elseif (! $state) {
                if (
                    $fingerprint === $productFingerprint
                    && $inbound === $product['inbound_total']
                    && $outbound === $product['outbound_total']
                    && $excelStock === $product['stock']
                ) {
                    continue;
                }
                $conflicts[] = "Kode {$code} belum memiliki baseline stok yang dapat diverifikasi.";
                continue;
            }

            if (! $saved || ! hash_equals($saved['fingerprint'], $fingerprint)) {
                if (
                    $fingerprint === $productFingerprint
                    && $inbound === $product['inbound_total']
                    && $outbound === $product['outbound_total']
                    && $excelStock === $product['stock']
                ) {
                    continue;
                }
                $conflicts[] = "Data produk Excel kode {$code} berubah di luar POS.";
                continue;
            }

            if ($excelStock !== $saved['stock']) {
                if (
                    $fingerprint === $productFingerprint
                    && $inbound === $product['inbound_total']
                    && $outbound === $product['outbound_total']
                    && $excelStock === $product['stock']
                ) {
                    continue;
                }
                $conflicts[] = "Stok Akhir kode {$code} adalah hasil hitung dan tidak boleh diedit langsung.";
                continue;
            }

            $savedInbound = (int) $state->inbound_total;
            $savedOutbound = (int) $state->outbound_total;
            if (
                ($inbound < $savedInbound && $inbound !== $saved['inbound'])
                || ($outbound < $savedOutbound && $outbound !== $saved['outbound'])
            ) {
                $conflicts[] = "Counter Barang Masuk/Keluar kode {$code} turun; perubahan ditahan.";
                continue;
            }
            if (
                ($inbound > $saved['inbound'] && $inbound < $savedInbound)
                || ($outbound > $saved['outbound'] && $outbound < $savedOutbound)
            ) {
                $conflicts[] = "Counter kode {$code} bertentangan dengan sinkronisasi sebelumnya.";
                continue;
            }

            $inboundDelta = max(0, $inbound - $savedInbound);
            $outboundDelta = max(0, $outbound - $savedOutbound);
            if ($outboundDelta > $product['stock'] + $inboundDelta) {
                $conflicts[] = "Barang Keluar kode {$code} melebihi stok POS.";
                continue;
            }

            if ($inboundDelta || $outboundDelta) {
                $movements[] = [
                    'product_id' => $product['id'],
                    'code' => $code,
                    'inbound_delta' => $inboundDelta,
                    'outbound_delta' => $outboundDelta,
                    'inbound_total' => max($savedInbound, $inbound),
                    'outbound_total' => max($savedOutbound, $outbound),
                ];
            }
        }

        if ($conflicts !== []) {
            return ['movements' => [], 'conflicts' => $conflicts];
        }

        return ['movements' => $movements, 'conflicts' => []];
    }

    private function applyWorkbookMovements(array $movements): void
    {
        DB::transaction(function () use ($movements) {
            foreach ($movements as $movement) {
                $product = Product::query()->whereKey($movement['product_id'])->lockForUpdate()->firstOrFail();
                $state = GoogleSheetsStockState::query()
                    ->where('product_id', $product->id)
                    ->lockForUpdate()
                    ->firstOrFail();

                $quantityChanges = [
                    ['delta' => $movement['inbound_delta'], 'type' => 'in', 'reason' => 'Perubahan dari Google Sheets (barang masuk)'],
                    ['delta' => -$movement['outbound_delta'], 'type' => 'out', 'reason' => 'Perubahan dari Google Sheets (barang keluar)'],
                ];
                foreach ($quantityChanges as $change) {
                    if ($change['delta'] === 0) {
                        continue;
                    }
                    $direction = $change['type'] === 'in' ? 'in' : 'out';
                    $targetTotal = $direction === 'in'
                        ? $movement['inbound_total']
                        : $movement['outbound_total'];
                    $eventId = hash('sha256', "google-sheets:{$product->id}:{$direction}:{$targetTotal}");
                    if (StockMovement::where('event_uuid', $eventId)->exists()) {
                        continue;
                    }
                    $before = (int) $product->stock;
                    $after = $before + $change['delta'];
                    if ($after < 0) {
                        throw new GoogleSheetsException("Barang Keluar kode {$movement['code']} menghasilkan stok negatif.", 409);
                    }
                    $version = (int) $product->stock_version + 1;
                    $product->update(['stock' => $after, 'stock_version' => $version]);
                    StockMovement::create([
                        'product_id' => $product->id,
                        'event_uuid' => $eventId,
                        'type' => $change['type'],
                        'quantity_delta' => $change['delta'],
                        'stock_before' => $before,
                        'stock_after' => $after,
                        'stock_version' => $version,
                        'source' => 'excel',
                        'reason' => $change['reason'],
                    ]);
                }

                $state->update([
                    'inbound_total' => $movement['inbound_total'],
                    'outbound_total' => $movement['outbound_total'],
                ]);
            }
        });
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

        return DB::table('products')->whereNull('deleted_at')->orderBy('code')->get([
            'id', 'code', 'name', 'category', 'pattern', 'size',
            'cost_price', 'sale_price', 'stock', 'stock_version', 'updated_at',
        ])->map(function (\stdClass $product) use ($totals) {
            $movementTotals = $totals->get($product->id);

            return [
                'id' => (int) $product->id,
                'code' => (string) $product->code,
                'name' => (string) $product->name,
                'category' => (string) $product->category,
                'pattern' => (string) ($product->pattern ?? ''),
                'size' => (string) ($product->size ?? ''),
                'cost_price' => (float) $product->cost_price,
                'sale_price' => (float) $product->sale_price,
                'stock' => (int) $product->stock,
                'stock_version' => (int) $product->stock_version,
                'inbound_total' => (int) ($movementTotals->inbound_total ?? 0),
                'outbound_total' => (int) ($movementTotals->outbound_total ?? 0),
                'opening_stock' => (int) ($movementTotals->opening_stock ?? 0),
                'updated_at' => $product->updated_at
                    ? \Illuminate\Support\Carbon::parse($product->updated_at)->toDateString()
                    : now()->toDateString(),
            ];
        })->all();
    }

    private function writeWorkbook(Spreadsheet $spreadsheet, Worksheet $sheet, array $products): void
    {
        $rowByCode = [];
        for ($row = 2; $row <= $sheet->getHighestDataRow(); $row++) {
            $code = trim((string) $sheet->getCell("A{$row}")->getValue());
            if ($code !== '') {
                $rowByCode[$code] = $row;
            }
        }

        $sheet->fromArray(self::HEADERS, null, 'A1');
        foreach ($products as $product) {
            $code = (string) $product['code'];
            $row = $rowByCode[$code] ?? ($sheet->getHighestDataRow() + 1);
            $rowByCode[$code] = $row;
            foreach ([
                'A' => $code,
                'B' => $product['name'],
                'C' => $product['category'],
                'D' => $product['pattern'],
                'E' => $product['size'],
                'L' => $product['updated_at'],
            ] as $column => $value) {
                $sheet->setCellValueExplicit("{$column}{$row}", $value, DataType::TYPE_STRING);
            }
            foreach ([
                'F' => $product['cost_price'],
                'G' => $product['sale_price'],
                'H' => $product['opening_stock'],
                'I' => $product['inbound_total'],
                'J' => $product['outbound_total'],
                'K' => $product['stock'],
            ] as $column => $value) {
                $sheet->setCellValue("{$column}{$row}", $value);
            }
        }
        $sheet->freezePane('A2');
        $sheet->setAutoFilter('A1:L'.max(1, $sheet->getHighestDataRow()));
        $sheet->getStyle('A1:L1')->applyFromArray([
            'font' => ['bold' => true, 'color' => ['rgb' => 'FFFFFF']],
            'fill' => ['fillType' => Fill::FILL_SOLID, 'startColor' => ['rgb' => '65704F']],
            'alignment' => ['vertical' => Alignment::VERTICAL_CENTER],
        ]);
        foreach (['A' => 16, 'B' => 26, 'C' => 18, 'D' => 18, 'E' => 13, 'F' => 16, 'G' => 16, 'H' => 13, 'I' => 14, 'J' => 14, 'K' => 13, 'L' => 17] as $column => $width) {
            $sheet->getColumnDimension($column)->setWidth($width);
        }

        $metaSheet = $spreadsheet->getSheetByName(self::META_SHEET);
        if (! $metaSheet) {
            $metaSheet = $spreadsheet->createSheet();
            $metaSheet->setTitle(self::META_SHEET);
        }
        $metaSheet->fromArray(self::META_HEADERS, null, 'A1');
        $metaSheet->fromArray(array_map(fn (array $product) => [
            $product['code'],
            $product['stock_version'],
            $product['inbound_total'],
            $product['outbound_total'],
            $product['stock'],
            $this->productFingerprint($product),
        ], $products), null, 'A2');
        $metaSheet->setSheetState(Worksheet::SHEETSTATE_HIDDEN);
    }

    private function saveCheckpoint(array $products): void
    {
        DB::transaction(function () use ($products) {
            foreach ($products as $product) {
                GoogleSheetsStockState::updateOrCreate(
                    ['product_id' => $product['id']],
                    [
                        'inbound_total' => $product['inbound_total'],
                        'outbound_total' => $product['outbound_total'],
                        'stock_version' => $product['stock_version'],
                        'stock' => $product['stock'],
                        'product_fingerprint' => $this->productFingerprint($product),
                    ],
                );
            }
        });
    }

    private function productFingerprint(array $product): string
    {
        return $this->rowFingerprint([
            $product['name'],
            $product['category'],
            $product['pattern'],
            $product['size'],
            $product['cost_price'],
            $product['sale_price'],
            $product['opening_stock'],
        ]);
    }

    private function rowFingerprint(array $values): string
    {
        $normalized = [];
        foreach ($values as $index => $value) {
            if ($index === 4 || $index === 5) {
                $normalized[] = round((float) ($value ?: 0), 2);
            } elseif ($index === 6) {
                $normalized[] = (int) ($value ?: 0);
            } else {
                $normalized[] = (string) ($value ?: '');
            }
        }
        $flags = JSON_UNESCAPED_UNICODE
            | JSON_UNESCAPED_SLASHES
            | JSON_UNESCAPED_LINE_TERMINATORS
            | JSON_PRESERVE_ZERO_FRACTION
            | JSON_THROW_ON_ERROR;
        $encoded = array_map(fn ($value) => json_encode($value, $flags), $normalized);

        return hash('sha256', '['.implode(', ', $encoded).']');
    }

    private function readHeaders(Worksheet $sheet, int $count = 12): array
    {
        $headers = [];
        for ($column = 1; $column <= $count; $column++) {
            $headers[] = $sheet->getCell(Coordinate::stringFromColumnIndex($column).'1')->getValue();
        }

        return $headers;
    }

    private function isBlankSheet(Worksheet $sheet): bool
    {
        return $sheet->getHighestDataRow() === 1
            && $sheet->getHighestDataColumn() === 'A'
            && $sheet->getCell('A1')->getValue() === null;
    }

    private function isBlankDataArea(Worksheet $sheet): bool
    {
        return $sheet->getHighestDataRow() <= 1;
    }

    private function nonNegativeInt(mixed $value, string $code): int
    {
        if (is_bool($value) || ! is_numeric($value) || (float) $value < 0 || floor((float) $value) !== (float) $value) {
            throw new GoogleSheetsException("Kode {$code}: jumlah stok/counter harus bilangan bulat non-negatif.", 409);
        }

        return (int) $value;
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
