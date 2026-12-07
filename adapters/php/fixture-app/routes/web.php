<?php

use FixtureApp\Services\CheckoutService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;

Route::get('/health', function () {
    return ['ok' => true];
});

Route::post('/orders', function (Request $request) {
    // Closure route handler that runs the same checkout operation as the
    // controllers, resolving the service manually instead of via DI.
    $service = new CheckoutService();

    return $service->placeOrder([
        'product_id' => (int) $request->input('product_id', 0),
    ]);
});
