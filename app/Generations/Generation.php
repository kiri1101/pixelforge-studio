<?php

namespace App\Generations;

use App\Models\User;
use App\Money\BigDecimalCast;
use Brick\Math\BigDecimal;
use Carbon\CarbonImmutable;
use Database\Factories\GenerationFactory;
use Illuminate\Database\Eloquent\Attributes\Scope;
use Illuminate\Database\Eloquent\Attributes\UseFactory;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * @property string $id
 * @property int $user_id
 * @property string $client_submission_id
 * @property string $api_key_label
 * @property string|null $pixelforge_id
 * @property string $prompt
 * @property string $size
 * @property string $quality
 * @property list<string> $reference_images
 * @property Status $status
 * @property FailureCode|null $failure_code
 * @property string|null $failure_source
 * @property string|null $provider_error_code
 * @property string|null $provider_error_message
 * @property bool $uncertain_attempt
 * @property string|null $uncertain_cause
 * @property int $attempts
 * @property CarbonImmutable|null $cycle_started_at
 * @property int $resend_count
 * @property CarbonImmutable|null $last_activity_at
 * @property CarbonImmutable|null $next_check_at
 * @property CarbonImmutable|null $unconfirmed_since
 * @property CarbonImmutable|null $parked_at
 * @property array<string, string|int>|null $rates
 * @property array<string, int>|null $usage
 * @property BigDecimal $markup
 * @property BigDecimal $estimate_min_usd
 * @property BigDecimal $estimate_max_usd
 * @property BigDecimal|null $provider_cost_usd
 * @property BigDecimal|null $charge_usd
 * @property string $charge_policy
 * @property string|null $image_url
 * @property CarbonImmutable|null $image_url_expires_at
 * @property CarbonImmutable|null $sent_at
 * @property CarbonImmutable|null $submitted_at
 * @property CarbonImmutable|null $started_at
 * @property CarbonImmutable|null $completed_at
 * @property CarbonImmutable|null $created_at
 * @property CarbonImmutable|null $updated_at
 */
#[UseFactory(GenerationFactory::class)]
final class Generation extends Model
{
    /** @use HasFactory<GenerationFactory> */
    use HasFactory, HasUuids;

    public const SLOT_STATUSES = ['submitting', 'queued', 'processing'];

    public const ACTIVE_STATUSES = ['pending', 'submitting', 'queued', 'processing'];

    public bool $wasIgnored = false;

    protected $table = 'generations';

    protected $guarded = [];

    protected $dateFormat = 'Y-m-d H:i:s.uP';

    protected $attributes = [
        'status' => 'pending',
        'uncertain_attempt' => false,
        'attempts' => 0,
        'resend_count' => 0,
        'charge_policy' => 'standard',
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'reference_images' => 'array',
            'status' => Status::class,
            'failure_code' => FailureCode::class,
            'uncertain_attempt' => 'boolean',
            'attempts' => 'integer',
            'resend_count' => 'integer',
            'cycle_started_at' => 'immutable_datetime',
            'last_activity_at' => 'immutable_datetime',
            'next_check_at' => 'immutable_datetime',
            'unconfirmed_since' => 'immutable_datetime',
            'parked_at' => 'immutable_datetime',
            'rates' => 'array',
            'usage' => 'array',
            'markup' => BigDecimalCast::class,
            'estimate_min_usd' => BigDecimalCast::class,
            'estimate_max_usd' => BigDecimalCast::class,
            'provider_cost_usd' => BigDecimalCast::class,
            'charge_usd' => BigDecimalCast::class,
            'image_url_expires_at' => 'immutable_datetime',
            'sent_at' => 'immutable_datetime',
            'submitted_at' => 'immutable_datetime',
            'started_at' => 'immutable_datetime',
            'completed_at' => 'immutable_datetime',
            'created_at' => 'immutable_datetime',
            'updated_at' => 'immutable_datetime',
        ];
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    /**
     * @param  Builder<self>  $query
     */
    #[Scope]
    protected function active(Builder $query): void
    {
        $this->inGroup($query, self::ACTIVE_STATUSES);
    }

    /**
     * @param  Builder<self>  $query
     */
    #[Scope]
    protected function slot(Builder $query): void
    {
        $this->inGroup($query, self::SLOT_STATUSES);
    }

    /**
     * @param  Builder<self>  $query
     * @param  list<string>  $statuses
     */
    private function inGroup(Builder $query, array $statuses): void
    {
        $query->where(function (Builder $group) use ($statuses) {
            $group->whereIn('status', $statuses)
                ->orWhere(function (Builder $unconfirmed) {
                    $unconfirmed->where('status', Status::Unconfirmed->value)->whereNull('parked_at');
                });
        });
    }
}
