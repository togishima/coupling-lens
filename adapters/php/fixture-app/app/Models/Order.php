<?php

namespace FixtureApp\Models;

use Illuminate\Database\Eloquent\Model;

class Order extends Model
{
    // Explicit table name: does NOT follow the naming convention.
    protected $table = 'custom_orders';

    public string $status = 'pending';

    public function markAsPaid(): void
    {
        $this->status = 'paid';
        $this->save();
    }

    public function cancel(): void
    {
        $this->status = 'cancelled';
        $this->save();
    }
}
