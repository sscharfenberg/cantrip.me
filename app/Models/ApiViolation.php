<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Prunable;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * A day an account's API requests went over the limits, and in how many minutes of it requests
 * were refused (ApiViolations). Kept {@see KEEP_DAYS} days, then deleted by `model:prune`.
 *
 * @property int $id
 * @property string $user_id
 * @property string $day The UTC day, `Y-m-d` — a string, not a date cast: a cast would store a
 *                       time with it on SQLite, which neither the day's lookup nor a comparison
 *                       with another day would match.
 * @property int $refused_minutes
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 */
class ApiViolation extends Model
{
    use Prunable;

    /** Days a violation is kept. */
    public const int KEEP_DAYS = 90;

    protected $fillable = [
        'user_id',
        'day',
        'refused_minutes',
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'refused_minutes' => 'integer',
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
     * Older than {@see KEEP_DAYS} days.
     *
     * @return Builder<ApiViolation>
     */
    public function prunable(): Builder
    {
        return static::query()->where('day', '<', now()->subDays(self::KEEP_DAYS)->toDateString());
    }
}
