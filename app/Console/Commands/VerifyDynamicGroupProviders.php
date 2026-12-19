<?php

namespace App\Console\Commands;

use App\Jobs\VerifyDynamicGroupProviders as VerifyDynamicGroupProvidersJob;
use App\Models\DynamicGroup;
use App\Models\Playlist;
use Illuminate\Console\Command;

/**
 * FORK-ONLY: dispatch the weekly per-title provider verification pass for
 * every playlist that has an enabled "Everything Else" overflow rule.
 *
 * Verification cannot run inside the regular dynamic-group sync: it makes one
 * TMDB request per overflow member (~19k for a large playlist) and moves
 * matches into their service groups with `verified_at`, which the regular
 * full-sync rewrites preserve. See VerifyDynamicGroupProviders.
 */
class VerifyDynamicGroupProviders extends Command
{
    /**
     * The name and signature of the console command.
     *
     * @var string
     */
    protected $signature = 'app:verify-dynamic-group-providers';

    /**
     * The console command description.
     *
     * @var string
     */
    protected $description = 'Verify overflow dynamic-group members against TMDB per-title providers and move matches into their service groups';

    /**
     * Execute the console command.
     */
    public function handle(): int
    {
        $count = 0;
        $skipped = 0;

        // cursor() over the playlist set — never ->all()/->get() on a table
        // that grows with users.
        Playlist::query()
            ->whereNotNull('dynamic_groups_config')
            ->cursor()
            ->each(function (Playlist $playlist) use (&$count, &$skipped): void {
                $hasOverflowRule = collect($playlist->dynamic_groups_config ?? [])
                    ->contains(fn (array $rule): bool => (string) ($rule['source'] ?? '') === DynamicGroup::SOURCE_EVERYTHING_ELSE
                        && (bool) ($rule['enabled'] ?? false));

                if (! $hasOverflowRule) {
                    $skipped++;

                    return;
                }

                dispatch(new VerifyDynamicGroupProvidersJob(playlistId: $playlist->id));
                $count++;
            });

        $this->info("Dispatched provider verification for {$count} playlist(s); skipped {$skipped} without an enabled overflow rule.");

        return self::SUCCESS;
    }
}
