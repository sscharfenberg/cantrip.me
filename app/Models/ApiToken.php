<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * A token a server reads the public API (`/api/v1`) with, made on its owner's dashboard
 * (ApiTokens). The token itself is shown once and never stored: `token_hash` is its SHA-256, and
 * `hint` its last four characters, which the dashboard shows to tell the rows apart.
 *
 * @property string $id
 * @property string $user_id
 * @property string $name
 * @property string $token_hash
 * @property string $hint
 * @property Carbon|null $last_used_at
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 * @property-read User $user
 */
class ApiToken extends Model
{
    use HasUuids;

    protected $fillable = [
        'name',
        'token_hash',
        'hint',
        'last_used_at',
    ];

    protected $hidden = [
        'token_hash',
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'last_used_at' => 'datetime',
        ];
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}
