<?php

namespace App\Billing;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;

class BillingOrder extends Model
{
    use HasUuids;

    public static function hasClaimedTrial(string $owner): bool
    {
        return static::where('owner_id', $owner)->where('price_minor', 0)->where('status', 'paid')->exists();
    }

    protected function casts(): array
    {
        return ['starts_at' => 'immutable_datetime', 'ends_at' => 'immutable_datetime', 'paid_at' => 'immutable_datetime', 'price_minor' => 'integer'];
    }
}
