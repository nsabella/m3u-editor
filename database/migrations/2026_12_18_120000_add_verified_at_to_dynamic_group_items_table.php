<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * FORK: marks dynamic-group membership rows confirmed by the weekly
 * per-title provider verification pass (VerifyDynamicGroupProviders).
 *
 * TMDB's discover endpoint (the bulk source for group membership) does not
 * return every title its own per-title watch-providers endpoint attributes
 * to a service, so some titles can only be placed by verification. Regular
 * full-sync membership rewrites must not delete those rows, and the
 * "Everything Else" overflow computation must exclude them.
 *
 * Nullable timestamp column only — metadata-only DDL on Postgres (no table
 * rewrite, no lock escalation), safe while SyncDynamicGroups writes to the
 * table.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('dynamic_group_items', function (Blueprint $table) {
            $table->timestamp('verified_at')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('dynamic_group_items', function (Blueprint $table) {
            $table->dropColumn('verified_at');
        });
    }
};
