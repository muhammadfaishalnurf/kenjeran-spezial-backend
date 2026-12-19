<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Product;
use App\Models\Sale;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use PhpOffice\PhpSpreadsheet\Cell\Coordinate;
use PhpOffice\PhpSpreadsheet\Cell\DataType;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;
use Symfony\Component\HttpFoundation\StreamedResponse;

class ReportController extends Controller
{
    public function financial(Request $request): JsonResponse
    {
        $filters = $request->validate([
            'from' => ['nullable', 'date'],
            'to' => ['nullable', 'date', 'after_or_equal:from'],
        ]);

        return response()->json($this->financialData($filters));
    }

    public function sales(Request $request): JsonResponse
    {
        $filters = $request->validate([
            'from' => ['nullable', 'date'],
            'to' => ['nullable', 'date', 'after_or_equal:from'],
        ]);
        $report = $this->financialData($filters);

        return response()->json([
            'total_sales' => $report['total_income'],
            'transaction_count' => $report['transaction_count'],
            'average_transaction' => $report['average_transaction'],
            'units_sold' => $report['units_sold'],
            'by_channel' => $report['by_channel'],
            'products_sold' => $report['products_sold'],
        ]);
    }

    public function exportSales(Request $request): StreamedResponse
    {
        $filters = $request->validate([
            'from' => ['nullable', 'date'],
            'to' => ['nullable', 'date', 'after_or_equal:from'],
        ]);
        $report = $this->financialData($filters);

        return $this->downloadWorkbook('laporan-penjualan.xlsx', [
            [
                'title' => 'Ringkasan Penjualan',
                'rows' => [
                    ['Periode mulai', $filters['from'] ?? 'Semua'],
                    ['Periode sampai', $filters['to'] ?? 'Semua'],
                    ['Total penjualan', $report['total_income']],
                    ['Jumlah transaksi', $report['transaction_count']],
                    ['Rata-rata transaksi', $report['average_transaction']],
                    ['Jumlah produk terjual', $report['units_sold']],
                    [],
                    ['Saluran penjualan', 'Total'],
                    ...$report['by_channel']->map(fn ($row) => [$row->channel, (float) $row->total])->all(),
                ],
            ],
            [
                'title' => 'Produk Terjual',
                'rows' => [
                    ['Kode produk', 'Nama produk', 'Jumlah terjual', 'Omzet'],
                    ...$report['products_sold']->map(fn ($row) => [
                        $row->product_code,
                        $row->product_name,
                        (int) $row->quantity,
                        (float) $row->revenue,
                    ])->all(),
                ],
            ],
        ]);
    }

    public function exportFinancial(Request $request): StreamedResponse
    {
        $filters = $request->validate([
            'from' => ['nullable', 'date'],
            'to' => ['nullable', 'date', 'after_or_equal:from'],
        ]);
        $report = $this->financialData($filters);

        return $this->downloadWorkbook('laporan-keuangan.xlsx', [
            [
                'title' => 'Ringkasan',
                'rows' => [
                    ['Periode mulai', $filters['from'] ?? 'Semua'],
                    ['Periode sampai', $filters['to'] ?? 'Semua'],
                    ['Total pemasukan', $report['total_income']],
                    ['Jumlah transaksi', $report['transaction_count']],
                    ['Total modal produk terjual', $report['total_cost']],
                    ['Laba kotor', $report['gross_profit']],
                    ['Laba bersih (pemasukan - modal barang)', $report['net_profit']],
                    [],
                    ['Metode pembayaran', 'Total'],
                    ...$report['by_payment_method']->map(fn ($row) => [$row->payment_method_name, (float) $row->total])->all(),
                    [],
                    ['Saluran penjualan', 'Total'],
                    ...$report['by_channel']->map(fn ($row) => [$row->channel, (float) $row->total])->all(),
                ],
            ],
            [
                'title' => 'Produk Terjual',
                'rows' => [
                    ['Kode produk', 'Nama produk', 'Jumlah terjual', 'Omzet', 'Modal', 'Laba kotor', 'Laba bersih'],
                    ...$report['products_sold']->map(fn ($row) => [
                        $row->product_code,
                        $row->product_name,
                        (int) $row->quantity,
                        (float) $row->revenue,
                        (float) $row->cost,
                        (float) $row->gross_profit,
                        (float) $row->net_profit,
                    ])->all(),
                ],
            ],
        ]);
    }

    public function exportStock(): StreamedResponse
    {
        $products = Product::query()->orderBy('name')->get([
            'code', 'name', 'category', 'pattern', 'size', 'cost_price',
            'sale_price', 'stock', 'low_stock_threshold', 'updated_at',
        ]);

        return $this->downloadWorkbook('laporan-stok.xlsx', [[
            'title' => 'Stok Produk',
            'rows' => [
                ['Kode barang', 'Nama produk', 'Kategori', 'Motif', 'Ukuran', 'Harga modal', 'Harga jual', 'Stok saat ini', 'Batas minimum', 'Tanggal update'],
                ...$products->map(fn ($product) => [
                    $product->code,
                    $product->name,
                    $product->category,
                    $product->pattern ?? '',
                    $product->size ?? '',
                    (float) $product->cost_price,
                    (float) $product->sale_price,
                    (int) $product->stock,
                    (int) $product->low_stock_threshold,
                    $product->updated_at?->toDateTimeString() ?? '',
                ])->all(),
            ],
        ]]);
    }

    private function financialData(array $filters): array
    {
        $sales = Sale::query()
            ->when(isset($filters['from']), fn ($query) => $query->whereDate('created_at', '>=', $filters['from']))
            ->when(isset($filters['to']), fn ($query) => $query->whereDate('created_at', '<=', $filters['to']));
        $saleIds = (clone $sales)->select('id');
        $items = DB::table('sale_items')->whereIn('sale_id', $saleIds);
        $transactionCount = (clone $sales)->count();
        $totalIncome = (float) (clone $sales)->sum('total');
        $totalCost = (float) (clone $items)
            ->selectRaw('COALESCE(SUM(unit_cost * quantity), 0) as total')
            ->value('total');

        return [
            'total_income' => $totalIncome,
            'transaction_count' => $transactionCount,
            'average_transaction' => $transactionCount > 0
                ? (float) (clone $sales)->sum('total') / $transactionCount
                : 0,
            'units_sold' => (int) (clone $items)->sum('quantity'),
            'total_cost' => $totalCost,
            'gross_profit' => $totalIncome,
            'net_profit' => $totalIncome - $totalCost,
            'by_payment_method' => (clone $sales)
                ->select('payment_method_name', DB::raw('SUM(total) as total'))
                ->groupBy('payment_method_name')
                ->get(),
            'by_channel' => (clone $sales)
                ->select('channel', DB::raw('SUM(total) as total'))
                ->groupBy('channel')
                ->get(),
            'products_sold' => (clone $items)
                ->select(
                    'product_code',
                    'product_name',
                    DB::raw('SUM(quantity) as quantity'),
                    DB::raw('SUM(line_total) as revenue'),
                    DB::raw('SUM(unit_cost * quantity) as cost'),
                    DB::raw('SUM(line_total) as gross_profit'),
                    DB::raw('SUM(line_total - (unit_cost * quantity)) as net_profit'),
                    DB::raw('SUM((unit_price - unit_cost) * quantity) as profit'),
                )
                ->groupBy('product_code', 'product_name')
                ->orderByDesc('quantity')
                ->get(),
        ];
    }

    private function downloadWorkbook(string $filename, array $worksheets): StreamedResponse
    {
        return response()->streamDownload(static function () use ($worksheets): void {
            $spreadsheet = new Spreadsheet;
            $spreadsheet->getProperties()->setCreator('Kenjeran Spezial POS');

            foreach ($worksheets as $index => $worksheet) {
                $sheet = $index === 0
                    ? $spreadsheet->getActiveSheet()
                    : $spreadsheet->createSheet();
                $sheet->setTitle($worksheet['title']);
                $sheet->freezePane('A2');

                foreach ($worksheet['rows'] as $rowIndex => $row) {
                    foreach ($row as $columnIndex => $value) {
                        $coordinate = Coordinate::stringFromColumnIndex($columnIndex + 1).($rowIndex + 1);
                        $type = is_int($value) || is_float($value)
                            ? DataType::TYPE_NUMERIC
                            : DataType::TYPE_STRING;
                        $sheet->setCellValueExplicit($coordinate, $value, $type);
                    }
                }

                if (! empty($worksheet['rows'][0])) {
                    $lastColumn = Coordinate::stringFromColumnIndex(count($worksheet['rows'][0]));
                    $sheet->getStyle("A1:{$lastColumn}1")->getFont()->setBold(true);
                }

                foreach (range(1, max(array_map('count', $worksheet['rows']))) as $columnIndex) {
                    $sheet->getColumnDimension(Coordinate::stringFromColumnIndex($columnIndex))->setAutoSize(true);
                }
            }

            (new Xlsx($spreadsheet))->save('php://output');
        }, $filename, [
            'Content-Type' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
        ]);
    }

    public function stock(): JsonResponse
    {
        return response()->json([
            'data' => Product::query()->orderBy('name')->get([
                'code', 'name', 'category', 'pattern', 'size', 'stock',
                'low_stock_threshold', 'cost_price', 'sale_price', 'updated_at',
            ]),
        ]);
    }
}
