<?php

namespace Tests\Feature\PublicApi;

use App\Models\User;
use App\Services\PublicApi\ApiTokens;

/**
 * Public API tests send a real token, made as the dashboard makes it.
 */
trait MakesApiTokens
{
    /** A token for the user (a new account when none is given), in full. */
    protected function apiToken(?User $user = null, string $name = 'Test server'): string
    {
        return ApiTokens::create($user ?? User::factory()->create(), $name)['plain'];
    }
}
