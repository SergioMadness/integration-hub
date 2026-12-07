<?php

namespace App\Billing;

use Illuminate\Database\Eloquent\Attributes\Scope;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;

class Tariff extends Model
{
    use HasUuids;

    protected $fillable = ['name', 'price_minor', 'days', 'run_limit', 'step_limit', 'published'];

    public function isTrial(): bool
    {
        return $this->price_minor === 0;
    }

    #[Scope]
    protected function forSale(Builder $query): void
    {
        $query->where('published', true)->orderBy('price_minor')->orderBy('id');
    }

    protected function casts(): array
    {
        return ['published' => 'boolean', 'price_minor' => 'integer'];
    }
}
