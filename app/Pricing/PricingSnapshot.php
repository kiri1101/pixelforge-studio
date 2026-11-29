<?php

namespace App\Pricing;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

/**
 * @property int $id
 * @property Carbon $fetched_at
 * @property array<string, mixed> $body
 */
final class PricingSnapshot extends Model
{
    public $timestamps = false;

    protected $table = 'pricing_snapshots';

    protected $guarded = [];

    protected $casts = [
        'fetched_at' => 'immutable_datetime',
        'body' => NumberPreservingJsonCast::class,
    ];
}
