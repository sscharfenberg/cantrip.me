<?php

namespace App\Models;

use App\Enums\Currency;
use App\Enums\DeckSort;
use App\Enums\DeckView;
use App\Enums\Locale;
use App\Notifications\PasswordResetLinkNotification;
use App\Notifications\VerifyEmailNotification;
use Database\Factories\UserFactory;
use Illuminate\Contracts\Auth\MustVerifyEmail;
use Illuminate\Contracts\Translation\HasLocalePreference;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Prunable;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;
use Laravel\Fortify\Contracts\PasskeyUser;
use Laravel\Fortify\Features;
use Laravel\Fortify\PasskeyAuthenticatable;
use Laravel\Fortify\TwoFactorAuthenticatable;

class User extends Authenticatable implements HasLocalePreference, MustVerifyEmail, PasskeyUser
{
    /**
     * PasskeyAuthenticatable gives the `passkeys` relation and the WebAuthn user entity
     * (config/fortify.php → passkeys; docs/passkeys.md).
     *
     * @use HasFactory<UserFactory>
     */
    use HasFactory, HasUuids, Notifiable, PasskeyAuthenticatable, Prunable, TwoFactorAuthenticatable;

    const NAME_MIN = 8;

    /** Days an account may wait for its address to be verified before {@see Prunable} deletes it. */
    const UNVERIFIED_GRACE_DAYS = 30;

    const NAME_MAX = 80;

    /**
     * Characters a name may not contain: control and format characters
     * (zero-width space, bidi overrides), private-use characters and line or
     * paragraph separators — anything that prints nothing or makes a name
     * look like another one. The zero-width (non-)joiners stay allowed:
     * Persian and Indic scripts and emoji sequences need them. For a
     * `not_regex` rule.
     */
    const NAME_INVISIBLE_CHARACTERS = '/(?![\x{200C}\x{200D}])[\p{Cc}\p{Cf}\p{Co}\p{Zl}\p{Zp}]/u';

    /**
     * The attributes that are mass assignable.
     *
     * @var list<string>
     */
    protected $fillable = [
        'name',
        'email',
        'locale',
        'currency',
        'deck_view_default',
        'deck_sort_default',
        'collection_integration_enabled',
        'deck_alert_mails',
        'password',
    ];

    /**
     * The attributes that should be hidden for serialization.
     *
     * @var list<string>
     */
    protected $hidden = [
        'password',
        'remember_token',
        'two_factor_secret',
        'two_factor_recovery_codes',
    ];

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'email_verified_at' => 'datetime',
            'first_verified_at' => 'datetime',
            'password' => 'hashed',
            'locale' => Locale::class,
            'currency' => Currency::class,
            'deck_view_default' => DeckView::class,
            'deck_sort_default' => DeckSort::class,
            'collection_integration_enabled' => 'boolean',
            'deck_alert_mails' => 'boolean',
            'api_suspended_at' => 'datetime',
        ];
    }

    /**
     * Accounts that never verified an address, pruned nightly by
     * `model:prune`, which names this model alone (`routes/console.php`):
     * never verified (`first_verified_at` — an account changing its address
     * is unverified until it confirms the new one, but not this), unchanged
     * for {@see UNVERIFIED_GRACE_DAYS} days and owning nothing. An
     * unverified account cannot sign in, so it holds no data; the last two
     * conditions are the margin.
     *
     * @return Builder<static>
     */
    public function prunable(): Builder
    {
        return static::query()
            ->whereNull('email_verified_at')
            ->whereNull('first_verified_at')
            ->where('updated_at', '<', now()->subDays(self::UNVERIFIED_GRACE_DAYS))
            ->whereDoesntHave('decks')
            ->whereDoesntHave('containers')
            ->whereDoesntHave('cardStacks');
    }

    /**
     * Mark the address verified, and remember the first time an address of
     * this account was ({@see Prunable}).
     */
    public function markEmailAsVerified(): bool
    {
        return $this->forceFill([
            'email_verified_at' => $this->freshTimestamp(),
            'first_verified_at' => $this->first_verified_at ?? $this->freshTimestamp(),
        ])->save();
    }

    /**
     * The account name a password manager files this user's passkey under: the login name.
     *
     * The package defaults to the email address, which is the wrong one here — the login form
     * asks for the name (`Fortify::username()`), so a password manager has already saved the
     * password under it, and a passkey filed under the address would sit beside it as a second,
     * unrelated-looking account. Filed under the name, the two are one entry.
     */
    public function getPasskeyUsername(): string
    {
        return $this->name;
    }

    /**
     * The longer label shown beside the account name — also the login name.
     *
     * Nothing better exists: an account has no display name, and the email address would put the
     * second identifier back into the picker that the method above keeps out.
     */
    public function getPasskeyDisplayName(): string
    {
        return $this->name;
    }

    /**
     * Get the user's preferred locale for the HasLocalePreference interface.
     */
    public function preferredLocale(): string
    {
        return $this->locale->value;
    }

    /**
     * Send the email verification notification, if the feature is enabled.
     */
    public function sendEmailVerificationNotification(): void
    {
        if (! Features::enabled(Features::emailVerification())) {
            return;
        }

        $this->notify(new VerifyEmailNotification);
    }

    /**
     * Send the password reset notification.
     *
     * @param  string  $token
     */
    public function sendPasswordResetNotification(#[\SensitiveParameter] $token): void
    {
        $this->notify(new PasswordResetLinkNotification($token));
    }

    /**
     * Get the containers belonging to this user.
     *
     * @return HasMany<Container, User>
     */
    public function containers(): HasMany
    {
        return $this->hasMany(Container::class);
    }

    /**
     * Get the card stacks belonging to this user.
     *
     * @return HasMany<CardStack, User>
     */
    public function cardStacks(): HasMany
    {
        return $this->hasMany(CardStack::class);
    }

    /**
     * Get the decks belonging to this user.
     *
     * @return HasMany<Deck, User>
     */
    public function decks(): HasMany
    {
        return $this->hasMany(Deck::class);
    }

    /**
     * The tokens this user's servers read the public API with (ApiTokens).
     *
     * @return HasMany<ApiToken, User>
     */
    public function apiTokens(): HasMany
    {
        return $this->hasMany(ApiToken::class);
    }
}
