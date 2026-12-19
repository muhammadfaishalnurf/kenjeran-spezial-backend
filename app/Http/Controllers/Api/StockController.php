<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Product;
use App\Models\StockMovement;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class StockController extends Controller
{
    public function movements(Request $request): JsonResponse
    {
        $movements = StockMovement::with([
            'product' => fn ($query) => $query->withTrashed()->select('id', 'code', 'name'),
        ])
            ->latest()
            ->paginate(min(max($request->integer('per_page', 30), 1), 100));

        return response()->json($movements);
    }

    public function adjust(Request $request, Product $product): JsonResponse
    {
        $data = $request->validate([
            'quantity_delta' => ['required', 'integer', 'not_in:0'],
            'reason' => ['required', 'string', 'max:255'],
            'expected_stock_version' => ['required', 'integer', 'min:0'],
        ]);

        $movement = DB::transaction(function () use ($data, $product, $request) {
            $lockedProduct = Product::whereKey($product->id)->lockForUpdate()->firstOrFail();

            if ($lockedProduct->stock_version !== $data['expected_stock_version']) {
                abort(response()->json([
                    'message' => 'Stok berubah sejak data dimuat. Muat ulang sebelum mencoba lagi.',
                    'current_stock' => $lockedProduct->stock,
                    'current_stock_version' => $lockedProduct->stock_version,
                ], 409));
            }

            $newStock = $lockedProduct->stock + $data['quantity_delta'];
            if ($newStock < 0) {
                abort(response()->json(['message' => 'Stok tidak mencukupi.'], 422));
            }

            $newVersion = $lockedProduct->stock_version + 1;
            $lockedProduct->update(['stock' => $newStock, 'stock_version' => $newVersion]);

            return StockMovement::create([
                'product_id' => $lockedProduct->id,
                'user_id' => $request->user()->id,
                'type' => $data['quantity_delta'] > 0 ? 'in' : 'out',
                'quantity_delta' => $data['quantity_delta'],
                'stock_before' => $lockedProduct->stock - $data['quantity_delta'],
                'stock_after' => $lockedProduct->stock,
                'stock_version' => $newVersion,
                'source' => 'pos',
                'reason' => $data['reason'],
            ]);
        });

        return response()->json(['data' => $movement->load('product:id,code,name')], 201);
    }
}
