<?php

use App\Http\Controllers\Api\AuthController;
use App\Http\Controllers\Api\DashboardController;
use App\Http\Controllers\Api\PaymentMethodController;
use App\Http\Controllers\Api\ProductController;
use App\Http\Controllers\Api\ReportController;
use App\Http\Controllers\Api\SaleController;
use App\Http\Controllers\Api\StockController;
use App\Http\Controllers\Api\SyncController;
use App\Http\Controllers\Api\OneDriveController;
use App\Http\Controllers\Api\UserController;
use Illuminate\Support\Facades\Route;

Route::post('/auth/login', [AuthController::class, 'login'])->middleware('throttle:10,1');
Route::get('/auth/session', [AuthController::class, 'session']);

Route::middleware('sync.service')->prefix('sync/agent')->group(function () {
    Route::get('/snapshot', [SyncController::class, 'snapshot']);
    Route::post('/movements', [SyncController::class, 'applyMovement']);
    Route::post('/runs', [SyncController::class, 'recordRun']);
    Route::get('/requests', [SyncController::class, 'pendingRequests']);
    Route::post('/requests/{id}/complete', [SyncController::class, 'completeRequest']);
});

Route::get('/onedrive/callback', [OneDriveController::class, 'callback']);

Route::middleware('api.token')->group(function () {
    Route::get('/auth/me', [AuthController::class, 'me']);
    Route::post('/auth/logout', [AuthController::class, 'logout']);
    Route::get('/dashboard', [DashboardController::class, 'index']);
    Route::get('/sync/status', [SyncController::class, 'status']);
    Route::post('/sync/request', [SyncController::class, 'requestSync'])->middleware('admin');
    Route::get('/onedrive/status', [OneDriveController::class, 'status']);
    Route::get('/products/{product}/photo', [ProductController::class, 'photo'])->name('products.photo');
    Route::get('/products', [ProductController::class, 'index']);
    Route::get('/payment-methods', [PaymentMethodController::class, 'index']);
    Route::get('/stock/movements', [StockController::class, 'movements']);
    Route::get('/sales', [SaleController::class, 'index']);
    Route::get('/reports/sales', [ReportController::class, 'sales']);
    Route::get('/reports/sales/export', [ReportController::class, 'exportSales']);
    Route::get('/reports/financial', [ReportController::class, 'financial']);
    Route::get('/reports/financial/export', [ReportController::class, 'exportFinancial']);
    Route::get('/reports/stock', [ReportController::class, 'stock']);
    Route::get('/reports/stock/export', [ReportController::class, 'exportStock']);
    Route::post('/sales', [SaleController::class, 'store']);

    Route::middleware('admin')->group(function () {
        Route::post('/onedrive/connect', [OneDriveController::class, 'connect']);
        Route::get('/onedrive/files', [OneDriveController::class, 'files']);
        Route::post('/onedrive/file', [OneDriveController::class, 'selectFile']);
        Route::post('/onedrive/sync', [OneDriveController::class, 'sync']);
        Route::post('/onedrive/disconnect', [OneDriveController::class, 'disconnect']);
        Route::get('/users', [UserController::class, 'index']);
        Route::post('/users', [UserController::class, 'store']);
        Route::post('/products', [ProductController::class, 'store']);
        Route::put('/products/{product}', [ProductController::class, 'update']);
        Route::delete('/products/{product}', [ProductController::class, 'destroy']);
        Route::post('/products/{product}/stock', [StockController::class, 'adjust']);
        Route::post('/payment-methods', [PaymentMethodController::class, 'store']);
    });
});
