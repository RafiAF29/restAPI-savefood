<?php

use App\Http\Controllers\Api\AdminController;
use App\Http\Controllers\Api\AuthController;
use App\Http\Controllers\Api\FavoriteController;
use App\Http\Controllers\Api\FoodController;
use App\Http\Controllers\Api\MerchantController;
use App\Http\Controllers\Api\MerchantFeedbackController;
use App\Http\Controllers\Api\OrderController;
use Illuminate\Support\Facades\Route;

// Public routes
Route::post('/register', [AuthController::class, 'register']);
Route::post('/login', [AuthController::class, 'login']);

// Food & Merchant Public Catalog
Route::get('/foods', [FoodController::class, 'index']);
Route::get('/foods/featured', [FoodController::class, 'featured']);
Route::get('/foods/{id}', [FoodController::class, 'show']);
Route::get('/categories', [FoodController::class, 'categories']);
Route::get('/merchants/{id}', [MerchantFeedbackController::class, 'showPublic']);
Route::get('/merchants/{id}/reviews', [MerchantFeedbackController::class, 'reviews']);

// Protected routes
Route::middleware('auth:sanctum')->group(function () {
    Route::post('/logout', [AuthController::class, 'logout']);
    Route::get('/user', [AuthController::class, 'user']);
    Route::put('/user/profile', [AuthController::class, 'updateProfile']);

    // Customer routes
    Route::middleware('role:customer')->prefix('customer')->group(function () {
        Route::post('/orders', [OrderController::class, 'store']);
        Route::get('/orders', [OrderController::class, 'customerOrders']);
        Route::get('/orders/{id}', [OrderController::class, 'customerOrderDetail']);
        Route::post('/orders/{id}/payment-proof', [OrderController::class, 'uploadPaymentProof']);
        Route::patch('/orders/{id}/cancel', [OrderController::class, 'cancelOrder']);

        Route::get('/favorites', [FavoriteController::class, 'index']);
        Route::post('/favorites/foods/{foodId}', [FavoriteController::class, 'toggleFood']);
        Route::post('/favorites/merchants/{merchantId}', [FavoriteController::class, 'toggleMerchant']);

        Route::post('/merchants/{id}/reviews', [MerchantFeedbackController::class, 'storeReview']);
        Route::post('/merchants/{id}/reports', [MerchantFeedbackController::class, 'storeReport']);
    });

    // Merchant routes
    Route::middleware('role:merchant')->prefix('merchant')->group(function () {
        Route::get('/dashboard', [MerchantController::class, 'dashboard']);
        Route::get('/profile', [MerchantController::class, 'profile']);
        Route::put('/profile', [MerchantController::class, 'updateProfile']);
        Route::get('/foods', [MerchantController::class, 'listings']);
        Route::post('/foods', [MerchantController::class, 'store']);
        Route::get('/foods/{id}', [MerchantController::class, 'show']);
        Route::post('/foods/{id}', [MerchantController::class, 'update']);
        Route::delete('/foods/{id}', [MerchantController::class, 'destroy']);
        Route::patch('/foods/{id}/toggle', [MerchantController::class, 'toggleActive']);

        Route::get('/orders', [OrderController::class, 'merchantOrders']);
        Route::get('/orders/{id}', [OrderController::class, 'merchantOrderDetail']);
        Route::patch('/orders/{id}/status', [OrderController::class, 'updateStatus']);

        Route::get('/reviews', [MerchantFeedbackController::class, 'merchantReviews']);
    });

    // Admin routes
    Route::middleware('role:admin')->prefix('admin')->group(function () {
        Route::get('/dashboard', [AdminController::class, 'dashboard']);
        Route::get('/users', [AdminController::class, 'users']);
        Route::delete('/users/{id}', [AdminController::class, 'deleteUser']);
        Route::get('/merchants', [AdminController::class, 'merchants']);
        Route::patch('/merchants/{id}/verify', [AdminController::class, 'verifyMerchant']);
        Route::get('/foods', [AdminController::class, 'foods']);
        Route::patch('/foods/{id}/toggle', [AdminController::class, 'toggleFood']);
        Route::delete('/foods/{id}', [AdminController::class, 'deleteFood']);
        Route::get('/orders', [AdminController::class, 'orders']);
        Route::get('/reports', [AdminController::class, 'reports']);
        Route::patch('/reports/{id}', [AdminController::class, 'updateReportStatus']);
    });
});
