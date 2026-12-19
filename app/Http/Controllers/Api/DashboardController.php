<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Product;
use App\Models\Sale;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

class DashboardController extends Controller
{
    public function index(): JsonResponse
    {
        $today = Carbon::today();
        $salesToday = Sale::whereDate('created_at', $today);

        return response()->json([
            'today' => [
                'sales_total' => (float) (clone $salesToday)->sum('total'),
                'transaction_count' => (clone $salesToday)->count(),
            ],
            'product_count' => Product::count(),
            'low_stock_count' => Product::whereColumn('stock', '<=', 'low_stock_threshold')->count(),
            'channel_totals' => (clone $salesToday)
                ->select('channel', DB::raw('SUM(total) as total'))
                ->groupBy('channel')
                ->pluck('total', 'channel'),
            'payment_totals' => (clone $salesToday)
                ->select('payment_method_name', DB::raw('SUM(total) as total'))
                ->groupBy('payment_method_name')
                ->pluck('total', 'payment_method_name'),
            'weekly_sales' => Sale::query()
                ->where('created_at', '>=', $today->copy()->subDays(6))
                ->selectRaw('DATE(created_at) as date, SUM(total) as total')
                ->groupBy('date')
                ->orderBy('date')
                ->get(),
        ]);
    }
}
