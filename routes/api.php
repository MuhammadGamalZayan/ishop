<?php

use App\Http\Controllers\Api\V1\AccountController;
use App\Http\Controllers\Api\V1\AuthController;
use App\Http\Controllers\Api\V1\CartController;
use App\Http\Controllers\Api\V1\CatalogController;
use App\Http\Controllers\Api\V1\CheckoutController;
use Illuminate\Support\Facades\Route;

/*
| Mobile app API, version 1. Contract: docs/api/README.md.
| - JSON only; language from Accept-Language (ApiContext).
| - Sign-in by Bearer token (Sanctum), guests by X-Guest-Token.
| - Every route is rate limited (throttle:api), sign-in and checkout more.
*/
Route::prefix('v1')->name('api.')->middleware('throttle:api')->group(function () {
    Route::get('home', [CatalogController::class, 'home'])->name('home');
    Route::get('menu', [CatalogController::class, 'menu'])->name('menu');
    Route::get('categories/{slug}', [CatalogController::class, 'category'])->where('slug', '[a-z0-9-]+')->name('category');
    Route::get('products/{slug}', [CatalogController::class, 'product'])->where('slug', '[a-z0-9-]+')->name('product');
    Route::get('pages/{slug}', [CatalogController::class, 'page'])->where('slug', '[a-z0-9-]+')->name('page');
    Route::get('governorates', [CatalogController::class, 'governorates'])->name('governorates');

    Route::middleware('throttle:api-auth')->prefix('auth')->group(function () {
        Route::post('register', [AuthController::class, 'register'])->name('register');
        Route::post('login', [AuthController::class, 'login'])->name('login');
        Route::post('forgot-password', [AuthController::class, 'forgotPassword'])->name('forgot');
    });

    // Guests (X-Guest-Token) and customers (token).
    Route::middleware('throttle:cart')->group(function () {
        Route::get('cart', [CartController::class, 'show'])->name('cart');
        Route::post('cart/items', [CartController::class, 'store'])->name('cart.store');
        Route::patch('cart/items/{item}', [CartController::class, 'update'])->whereNumber('item')->name('cart.update');
        Route::delete('cart/items/{item}', [CartController::class, 'destroy'])->whereNumber('item')->name('cart.destroy');
        Route::get('wishlist', [CartController::class, 'wishlist'])->name('wishlist');
        Route::post('wishlist/{product}', [CartController::class, 'toggleWishlist'])->whereNumber('product')->name('wishlist.toggle');
    });

    Route::middleware('auth:sanctum')->group(function () {
        Route::get('me', [AuthController::class, 'me'])->name('me');
        Route::post('auth/logout', [AuthController::class, 'logout'])->name('logout');

        Route::get('checkout', [CheckoutController::class, 'show'])->name('checkout');
        Route::middleware('throttle:checkout')->group(function () {
            Route::post('checkout', [CheckoutController::class, 'store'])->name('checkout.store');
            Route::post('checkout/coupon', [CheckoutController::class, 'applyCoupon'])->name('checkout.coupon');
            Route::delete('checkout/coupon', [CheckoutController::class, 'removeCoupon'])->name('checkout.coupon.remove');
        });

        Route::get('orders', [AccountController::class, 'orders'])->name('orders');
        Route::get('orders/{number}', [AccountController::class, 'order'])->name('order');
        Route::post('orders/{number}/cancel', [AccountController::class, 'cancel'])->middleware('throttle:checkout')->name('order.cancel');

        Route::get('addresses', [AccountController::class, 'addresses'])->name('addresses');
        Route::post('addresses', [AccountController::class, 'storeAddress'])->name('addresses.store');
        Route::put('addresses/{address}', [AccountController::class, 'updateAddress'])->whereNumber('address')->name('addresses.update');
        Route::delete('addresses/{address}', [AccountController::class, 'destroyAddress'])->whereNumber('address')->name('addresses.destroy');
        Route::post('addresses/{address}/default', [AccountController::class, 'defaultAddress'])->whereNumber('address')->name('addresses.default');
    });
});
