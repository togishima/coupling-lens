<?php

namespace FixtureApp\Models;

use Illuminate\Database\Eloquent\Model;

class Product extends Model
{
    // No $table property: the table is implied by the naming convention
    // (Product -> products).

    public int $stock = 0;

    public function decrementStock(int $by = 1): void
    {
        $this->stock -= $by;
        $this->save();
    }
}
