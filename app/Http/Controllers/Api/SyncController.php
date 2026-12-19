<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Product;
use App\Models\StockMovement;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

class SyncController extends Controller
{
    public function status(): JsonResponse
    {
        return response()->json([
            'configured' => config('pos.sync_token') !== null && config('pos.sync_token') !== '',
            'last_run' => DB::table('sync_runs')->latest('finished_at')->first(),
            'latest_request' => DB::table('sync_requests')->latest()->first(),
        ]);
    }

    public function requestSync(Request $request): JsonResponse
    {
        $id = (string) Str::uuid();
        DB::table('sync_requests')->insert([
            'id' => $id,
            'requested_by' => $request->user()->id,
            'status' => 'pending',
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        return response()->json(['id' => $id, 'status' => 'pending'], 202);
    }

    public function pendingRequests(): JsonResponse
    {
        $requests = DB::transaction(function () {
            $requests = DB::table('sync_requests')
                ->where('status', 'pending')
                ->orderBy('created_at')
                ->lockForUpdate()
                ->limit(10)
                ->get();

            if ($requests->isNotEmpty()) {
                DB::table('sync_requests')->whereIn('id', $requests->pluck('id'))
                    ->update(['status' => 'processing', 'updated_at' => now()]);
            }

            return $requests;
        });

        return response()->json(['data' => $requests]);
    }

    public function completeRequest(Request $request, string $id): JsonResponse
    {
        $data = $request->validate([
            'status' => ['required', 'in:success,failed,conflict'],
            'message' => ['nullable', 'string', 'max:2000'],
        ]);

        $updated = DB::table('sync_requests')->where('id', $id)
            ->where('status', 'processing')
            ->update([
                'status' => $data['status'],
                'message' => $data['message'] ?? null,
                'finished_at' => now(),
                'updated_at' => now(),
            ]);

        if (! $updated) {
            return response()->json(['message' => 'Sync request is not pending or does not exist.'], 404);
        }

        return response()->json(['status' => $data['status']]);
    }

    public function recordRun(Request $request): JsonResponse
    {
        $data = $request->validate([
            'status' => ['required', 'in:success,failed,conflict'],
            'message' => ['nullable', 'string', 'max:2000'],
        ]);

        $id = DB::table('sync_runs')->insertGetId([
            'status' => $data['status'],
            'message' => $data['message'] ?? null,
            'finished_at' => now(),
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        return response()->json(['id' => $id], 201);
    }

    public function snapshot(): JsonResponse
    {
        $movementTotals = DB::table('stock_movements')
            ->select('product_id')
            ->selectRaw("SUM(CASE WHEN quantity_delta > 0 AND type <> 'opening' THEN quantity_delta ELSE 0 END) as inbound_total")
            ->selectRaw('SUM(CASE WHEN quantity_delta < 0 THEN -quantity_delta ELSE 0 END) as outbound_total')
            ->selectRaw("SUM(CASE WHEN type = 'opening' THEN quantity_delta ELSE 0 END) as opening_stock")
            ->groupBy('product_id')
            ->get()
            ->keyBy('product_id');

        $products = Product::query()->orderBy('code')->get([
            'id', 'code', 'name', 'category', 'pattern', 'size', 'cost_price',
            'sale_price', 'stock', 'stock_version', 'updated_at',
        ])->map(function (Product $product) use ($movementTotals) {
            $totals = $movementTotals->get($product->id);
            $product->setAttribute('inbound_total', (int) ($totals->inbound_total ?? 0));
            $product->setAttribute('outbound_total', (int) ($totals->outbound_total ?? 0));
            $product->setAttribute('opening_stock', (int) ($totals->opening_stock ?? 0));

            return $product;
        });

        return response()->json([
            'products' => $products,
            'generated_at' => now()->toIso8601String(),
        ]);
    }

    public function applyMovement(Request $request): JsonResponse
    {
        $data = $request->validate([
            'event_uuid' => ['required', 'uuid'],
            'product_code' => ['required', 'regex:/^\d+$/', 'exists:products,code'],
            'quantity_delta' => ['required', 'integer', 'not_in:0'],
            'expected_stock_version' => ['required', 'integer', 'min:0'],
            'reason' => ['required', 'string', 'max:255'],
        ]);

        $previouslyApplied = StockMovement::where('event_uuid', $data['event_uuid'])->first();
        if ($previouslyApplied) {
            return response()->json(['data' => $previouslyApplied, 'duplicate' => true]);
        }

        $movement = DB::transaction(function () use ($data) {
            $product = Product::where('code', $data['product_code'])->lockForUpdate()->firstOrFail();

            if ($product->stock_version !== $data['expected_stock_version']) {
                abort(response()->json([
                    'message' => 'Konflik versi stok; perubahan Excel belum diterapkan.',
                    'current_stock' => $product->stock,
                    'current_stock_version' => $product->stock_version,
                ], 409));
            }

            $before = $product->stock;
            $after = $before + $data['quantity_delta'];
            if ($after < 0) {
                abort(response()->json(['message' => 'Perubahan Excel menghasilkan stok negatif.'], 422));
            }

            $version = $product->stock_version + 1;
            $product->update(['stock' => $after, 'stock_version' => $version]);

            return StockMovement::create([
                'product_id' => $product->id,
                'event_uuid' => $data['event_uuid'],
                'type' => $data['quantity_delta'] > 0 ? 'in' : 'out',
                'quantity_delta' => $data['quantity_delta'],
                'stock_before' => $before,
                'stock_after' => $after,
                'stock_version' => $version,
                'source' => 'excel',
                'reason' => $data['reason'],
            ]);
        });

        return response()->json(['data' => $movement, 'duplicate' => false], 201);
    }
}
