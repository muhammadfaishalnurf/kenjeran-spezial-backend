<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\PaymentMethod;
use App\Models\Product;
use App\Models\Sale;
use App\Models\SaleItem;
use App\Models\StockMovement;
use Illuminate\Database\QueryException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

class SaleController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        $sales = Sale::with(['items', 'user:id,name'])
            ->when($request->filled('from'), fn ($query) => $query->whereDate('created_at', '>=', $request->date('from')))
            ->when($request->filled('to'), fn ($query) => $query->whereDate('created_at', '<=', $request->date('to')))
            ->latest()
            ->paginate(min(max($request->integer('per_page', 30), 1), 100));

        return response()->json($sales);
    }

    public function store(Request $request): JsonResponse
    {
        $data = $request->validate([
            'idempotency_key' => ['required', 'string', 'uuid'],
            'payment_method_id' => ['required', 'integer', 'exists:payment_methods,id'],
            'channel' => ['required', 'in:offline,online'],
            'amount_paid' => ['nullable', 'numeric', 'min:0', 'max:9999999999.99'],
            'items' => ['required', 'array', 'min:1'],
            'items.*.product_id' => ['required', 'integer', 'distinct', 'exists:products,id'],
            'items.*.quantity' => ['required', 'integer', 'min:1'],
        ]);

        $existing = Sale::with(['items', 'user:id,name'])->where('idempotency_key', $data['idempotency_key'])->first();
        if ($existing) {
            return response()->json(['data' => $existing, 'duplicate' => true]);
        }

        $paymentMethod = PaymentMethod::where('is_active', true)->findOrFail($data['payment_method_id']);
        $itemsByProduct = collect($data['items'])->keyBy('product_id');

        try {
            $sale = DB::transaction(function () use ($data, $itemsByProduct, $paymentMethod, $request) {
                $products = Product::whereIn('id', $itemsByProduct->keys())
                    ->orderBy('id')
                    ->lockForUpdate()
                    ->get()
                    ->keyBy('id');

                if ($products->count() !== $itemsByProduct->count()) {
                    abort(response()->json(['message' => 'Satu atau lebih produk tidak tersedia.'], 422));
                }

                foreach ($itemsByProduct as $productId => $item) {
                    if ($products[$productId]->stock < $item['quantity']) {
                        abort(response()->json([
                            'message' => 'Stok tidak mencukupi untuk '.$products[$productId]->name.'.',
                            'product_id' => (int) $productId,
                            'available_stock' => $products[$productId]->stock,
                        ], 422));
                    }
                }

                $totalCents = 0;
                foreach ($itemsByProduct as $productId => $item) {
                    $unitPriceCents = (int) round((float) $products[$productId]->sale_price * 100);
                    $totalCents += $unitPriceCents * $item['quantity'];
                }

                $amountPaidCents = isset($data['amount_paid'])
                    ? (int) round((float) $data['amount_paid'] * 100)
                    : $totalCents;
                if ($amountPaidCents < $totalCents) {
                    abort(response()->json(['message' => 'Nominal pembayaran kurang dari total transaksi.'], 422));
                }

                $isCash = \in_array(Str::lower(trim($paymentMethod->name)), ['cash', 'tunai'], true);
                if (! $isCash && $amountPaidCents !== $totalCents) {
                    abort(response()->json(['message' => 'Nominal pembayaran non-tunai harus sama dengan total transaksi.'], 422));
                }

                $sale = Sale::create([
                    'receipt_number' => 'TRX-'.now()->format('Ymd').'-'.Str::upper(Str::random(6)),
                    'idempotency_key' => $data['idempotency_key'],
                    'user_id' => $request->user()->id,
                    'payment_method_id' => $paymentMethod->id,
                    'payment_method_name' => $paymentMethod->name,
                    'channel' => $data['channel'],
                    'total' => number_format($totalCents / 100, 2, '.', ''),
                    'amount_paid' => number_format($amountPaidCents / 100, 2, '.', ''),
                    'change_amount' => number_format(($isCash ? $amountPaidCents - $totalCents : 0) / 100, 2, '.', ''),
                ]);

                foreach ($itemsByProduct as $productId => $item) {
                    $product = $products[$productId];
                    $before = $product->stock;
                    $after = $before - $item['quantity'];
                    $version = $product->stock_version + 1;
                    $unitPriceCents = (int) round((float) $product->sale_price * 100);
                    $lineTotal = number_format(($unitPriceCents * $item['quantity']) / 100, 2, '.', '');

                    SaleItem::create([
                        'sale_id' => $sale->id,
                        'product_id' => $product->id,
                        'product_code' => $product->code,
                        'product_name' => $product->name,
                        'quantity' => $item['quantity'],
                        'unit_cost' => $product->cost_price,
                        'unit_price' => $product->sale_price,
                        'line_total' => $lineTotal,
                    ]);

                    $product->update(['stock' => $after, 'stock_version' => $version]);
                    StockMovement::create([
                        'product_id' => $product->id,
                        'user_id' => $request->user()->id,
                        'sale_id' => $sale->id,
                        'type' => 'sale',
                        'quantity_delta' => -$item['quantity'],
                        'stock_before' => $before,
                        'stock_after' => $after,
                        'stock_version' => $version,
                        'source' => 'pos',
                        'reason' => 'Penjualan '.$sale->receipt_number,
                    ]);
                }

                return $sale->load(['items', 'user:id,name']);
            }, 3);
        } catch (QueryException $error) {
            $existing = Sale::with(['items', 'user:id,name'])->where('idempotency_key', $data['idempotency_key'])->first();
            if (! $existing) {
                throw $error;
            }

            return response()->json(['data' => $existing, 'duplicate' => true]);
        }

        return response()->json(['data' => $sale, 'duplicate' => false], 201);
    }
}
