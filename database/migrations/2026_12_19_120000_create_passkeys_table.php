<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * `passkeys` — one WebAuthn credential a user may sign in with, beside their password.
     *
     * The shape is laravel/passkeys', whose actions read and write it (`StorePasskey`,
     * `VerifyPasskey`): `credential` is the library's serialised credential record — public key,
     * signature counter, AAGUID, the user handle it was minted for — and `credential_id` is the
     * same id base64url-encoded, unique, because it is what an assertion names and therefore what
     * a sign-in looks the row up by. Nothing secret is stored; a passkey's private half never
     * leaves the user's device.
     *
     * Two departures from the package's own migration:
     *
     * - A UUID key rather than an auto-increment, as on every table here. The id travels in the
     *   rename and delete URLs, and a counter there would tell anyone how many passkeys the site
     *   holds.
     * - `credential_id` is 1364 long, not 255. WebAuthn allows a credential id of up to 1023
     *   bytes and this column holds it base64url-encoded; platform passkeys use 16–64, but a
     *   hardware key is free to use more, and a 255 cap would refuse it with a database error.
     *
     * Deleting an account deletes its passkeys (cascade). `user_id` gets its own index, as every
     * foreign key column does (ForeignKeyIndexTest).
     */
    public function up(): void
    {
        Schema::create('passkeys', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('user_id')->constrained()->cascadeOnDelete();

            // What the dashboard calls it — named after the password manager that holds it when
            // its AAGUID says which one, renamable by the user.
            $table->string('name', 60);

            $table->string('credential_id', 1364)->unique();
            $table->json('credential');

            // Null until the first sign-in with it, which the dashboard shows as "never".
            $table->timestamp('last_used_at')->nullable();
            $table->timestamps();

            $table->index('user_id');
        });
    }

    /** Drop the table — every user's passkeys with it. */
    public function down(): void
    {
        Schema::dropIfExists('passkeys');
    }
};
