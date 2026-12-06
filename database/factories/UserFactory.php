<?php

namespace Database\Factories;

use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;

/**
 * @extends Factory<User>
 */
class UserFactory extends Factory
{
    /**
     * The current password being used by the factory.
     */
    protected static ?string $password;

    /**
     * Define the model's default state.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'name' => fake()->name(),
            'email' => fake()->unique()->safeEmail(),
            'locale' => 'de',
            'currency' => 'eur',
            'deck_view_default' => 'text',
            'deck_sort_default' => 'mana',
            'collection_integration_enabled' => true,
            'email_verified_at' => now(),
            'first_verified_at' => now(),
            'password' => static::$password ??= Hash::make('password'),
            'remember_token' => Str::random(10),
        ];
    }

    /**
     * Indicate that the model's email address should be unverified — and
     * never verified before.
     */
    public function unverified(): static
    {
        return $this->state(fn (array $attributes) => [
            'email_verified_at' => null,
            'first_verified_at' => null,
        ]);
    }

    /**
     * An account that verified an address once and changed it since: the
     * new address awaits confirmation.
     */
    public function reverifying(): static
    {
        return $this->state(fn (array $attributes) => [
            'email_verified_at' => null,
            'first_verified_at' => now()->subYear(),
        ]);
    }
}
