<?php

namespace FixtureApp\Console\Commands;

use FixtureApp\Services\CheckoutService;
use Illuminate\Support\Facades\DB;

class ImportOrdersCommand
{
    public function __construct(
        private CheckoutService $checkout,
    ) {
    }

    /**
     * CLI entry point: replays imported rows through the same checkout
     * operation the web controllers use.
     *
     * @param list<array{product_id:int}> $rows
     */
    public function handle(array $rows): int
    {
        DB::table('import_batches')->insert([
            'source' => 'csv',
            'rows' => count($rows),
        ]);

        $placed = 0;
        foreach ($rows as $row) {
            $this->checkout->placeOrder($row);
            $placed++;
        }

        return $placed;
    }
}
