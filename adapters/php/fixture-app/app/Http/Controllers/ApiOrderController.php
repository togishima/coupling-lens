<?php

namespace FixtureApp\Http\Controllers;

use FixtureApp\Services\CheckoutService;
use Illuminate\Http\Request;

class ApiOrderController
{
    public function __construct(
        private CheckoutService $checkout,
    ) {
    }

    public function store(Request $request): array
    {
        $payload = $this->payload($request);
        $order = $this->checkout->placeOrder($payload);

        return ['status' => $order->status];
    }

    private function payload(Request $request): array
    {
        return [
            'product_id' => (int) $request->input('product_id', 0),
            'source' => 'api',
        ];
    }
}
