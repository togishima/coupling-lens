<?php

namespace FixtureApp\Jobs;

use FixtureApp\Services\CheckoutService;

class PlaceOrderJob
{
    /**
     * @param array{product_id:int} $payload
     */
    public function __construct(
        private array $payload,
    ) {
    }

    // Method injection: the service is supplied by the caller/container,
    // not the constructor.
    public function handle(CheckoutService $checkout): void
    {
        $checkout->placeOrder($this->payload);
    }
}
