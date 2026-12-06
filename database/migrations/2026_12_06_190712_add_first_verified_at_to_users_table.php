<?php

use App\Models\User;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * When an account's address was verified for the first time. Changing the
 * address clears `email_verified_at` until the new one is confirmed; this
 * column keeps telling such an account from one that never verified, which
 * {@see User::prunable} deletes.
 *
 * Existing accounts: a verified one is filled from `email_verified_at`; an
 * unverified one changed since it was created is treated as verified before
 * (filled from `updated_at`), since that is what an address change leaves —
 * an account that never verified has had nothing to change.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table): void {
            $table->timestamp('first_verified_at')->nullable()->after('email_verified_at');
        });

        DB::table('users')->whereNotNull('email_verified_at')->update(['first_verified_at' => DB::raw('email_verified_at')]);
        DB::table('users')
            ->whereNull('email_verified_at')
            ->whereColumn('updated_at', '>', 'created_at')
            ->update(['first_verified_at' => DB::raw('updated_at')]);
    }

    public function down(): void
    {
        Schema::table('users', function (Blueprint $table): void {
            $table->dropColumn('first_verified_at');
        });
    }
};
