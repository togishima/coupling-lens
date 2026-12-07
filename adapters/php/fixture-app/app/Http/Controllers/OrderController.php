<?php

namespace FixtureApp\Http\Controllers;

use FixtureApp\Models\Order;
use FixtureApp\Services\CheckoutService;
use Illuminate\Http\Request;

class OrderController
{
    public function __construct(
        private CheckoutService $checkout,
    ) {
    }

    public function store(Request $request): Order
    {
        $data = $request->validate([
            'product_id' => 'required',
        ]);

        return $this->checkout->placeOrder($data);
    }

    public function cancel(Request $request, Order $order): void
    {
        $this->checkout->cancelOrder($order);
    }
}
