<?php

namespace App\Jobs;

use App\Models\Channel;
use App\Models\DynamicGroup;
use App\Models\Playlist;
use App\Models\Series;
use App\Services\TmdbService;
use Illuminate\Contracts\Queue\ShouldBeUniqueUntilProcessing;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * FORK-ONLY: weekly per-title provider verification for dynamic groups.
 *
 * TMDB's discover endpoint (the bulk source for group membership) does not
 * return every title its own per-title watch-providers endpoint attributes
 * to a service, and the Prime Video list is capped at TMDB's 500-page
 * ceiling. This job walks the "Everything Else" overflow members and asks
 * TMDB per title; titles that report a tracked service's provider id are
 * moved into that service's group with `verified_at` set, which:
 *   - regular full-sync membership rewrites do not delete (see
 *     SyncDynamicGroups::replaceMembership()), and
 *   - the overflow computation excludes (see
 *     DynamicGroupOverflowService::verifiedItemIds()).
 *
 * Verified rows are re-checked after RECHECK_AFTER_DAYS and dropped when the
 * title is no longer on that service; it re-enters the overflow group on the
 * next overflow sync.
 *
 * Kept in its own file so upstream merges don't reconcile fork-only logic;
 * see the FORK markers at the SyncDynamicGroups / DynamicGroupOverflowService
 * call sites.
 */
class VerifyDynamicGroupProviders implements ShouldBeUniqueUntilProcessing, ShouldQueue
{
    use Queueable;

    /**
     * ~19k overflow members at up to 40 TMDB requests/second, serially.
     */
    public int $timeout = 3600;

    public int $uniqueFor = 7200;

    public int $tries = 1;

    /**
     * Days after which a verified membership is re-checked against TMDB.
     */
    public const RECHECK_AFTER_DAYS = 30;

    public function __construct(public int $playlistId) {}

    public function uniqueId(): string
    {
        return "playlist:{$this->playlistId}";
    }

    public function handle(): void
    {
        $playlist = Playlist::find($this->playlistId);
        if (! $playlist) {
            Log::warning("VerifyDynamicGroupProviders: playlist {$this->playlistId} not found");

            return;
        }

        $tmdb = app(TmdbService::class);
        if (! $tmdb->isConfigured()) {
            return;
        }

        $overflowGroups = DynamicGroup::query()
            ->where('playlist_id', $playlist->id)
            ->where('source', DynamicGroup::SOURCE_EVERYTHING_ELSE)
            ->where('enabled', true)
            ->get();

        if ($overflowGroups->isEmpty()) {
            return;
        }

        $config = collect($playlist->dynamic_groups_config ?? [])->values();
        $stats = ['checked' => 0, 'moved' => 0, 'failed' => 0, 'rechecked' => 0, 'dropped' => 0];

        foreach ($overflowGroups as $overflow) {
            $this->verifyOverflowMembers($playlist, $overflow, $config, $tmdb, $stats);
        }

        $this->recheckStaleVerifiedRows($playlist, $tmdb, $stats);

        Log::info('VerifyDynamicGroupProviders: finished', ['playlist_id' => $playlist->id] + $stats);
    }

    /**
     * Move overflow members that TMDB's per-title data places on a tracked
     * service into that service's group.
     *
     * @param  Collection<int, array<string, mixed>>  $config
     * @param  array<string, int>  $stats
     */
    private function verifyOverflowMembers(
        Playlist $playlist,
        DynamicGroup $overflow,
        Collection $config,
        TmdbService $tmdb,
        array &$stats,
    ): void {
        $type = $overflow->type;
        $providerGroups = $this->providerGroupsFor($playlist, $config, $type);

        if ($providerGroups === []) {
            return;
        }

        $itemType = $type === 'vod' ? Channel::class : Series::class;
        $table = $type === 'vod' ? 'channels' : 'series';
        $mediaType = $type === 'vod' ? 'movie' : 'tv';

        // Appended verified members sort after the discover-ranked ones.
        $maxPositions = [];
        foreach ($providerGroups as $providerId => $group) {
            $maxPositions[$providerId] = (int) DB::table('dynamic_group_items')
                ->where('dynamic_group_id', $group->id)
                ->max('position');
        }

        DB::table('dynamic_group_items')
            ->join($table, "{$table}.id", '=', 'dynamic_group_items.item_id')
            ->where('dynamic_group_items.dynamic_group_id', $overflow->id)
            ->where('dynamic_group_items.item_type', $itemType)
            ->whereNotNull("{$table}.tmdb_id")
            ->select([
                'dynamic_group_items.item_id',
                "{$table}.tmdb_id",
            ])
            ->chunkById(500, function (Collection $rows) use ($overflow, $itemType, $mediaType, $providerGroups, &$maxPositions, $tmdb, &$stats): void {
                foreach ($rows as $row) {
                    $stats['checked']++;

                    $providers = $tmdb->getTitleWatchProviderIds((int) $row->tmdb_id, mediaType: $mediaType);
                    if ($providers === null) {
                        // Transient failure / unconfigured — retry next run.
                        $stats['failed']++;

                        continue;
                    }

                    $matches = array_intersect($providers, array_keys($providerGroups));
                    if ($matches === []) {
                        continue;
                    }

                    foreach ($matches as $providerId) {
                        $group = $providerGroups[$providerId];
                        $position = ++$maxPositions[$providerId];

                        DB::table('dynamic_group_items')->upsert([[
                            'dynamic_group_id' => $group->id,
                            'item_type' => $itemType,
                            'item_id' => (int) $row->item_id,
                            'position' => $position,
                            'verified_at' => now(),
                        ]], ['dynamic_group_id', 'item_type', 'item_id'], ['position', 'verified_at']);
                    }

                    // Leave the overflow group immediately; the next overflow
                    // sync would exclude it anyway (verified membership).
                    DB::table('dynamic_group_items')
                        ->where('dynamic_group_id', $overflow->id)
                        ->where('item_type', $itemType)
                        ->where('item_id', (int) $row->item_id)
                        ->delete();

                    $stats['moved']++;
                }
            }, 'dynamic_group_items.item_id', 'item_id');
    }

    /**
     * Re-check verified memberships older than RECHECK_AFTER_DAYS: refresh
     * the timestamp while the title is still on that service, drop the row
     * when it is not (it re-enters overflow on the next overflow sync).
     *
     * @param  array<string, int>  $stats
     */
    private function recheckStaleVerifiedRows(Playlist $playlist, TmdbService $tmdb, array &$stats): void
    {
        DB::table('dynamic_group_items')
            ->join('dynamic_groups', 'dynamic_groups.id', '=', 'dynamic_group_items.dynamic_group_id')
            ->where('dynamic_groups.playlist_id', $playlist->id)
            ->where('dynamic_groups.source', 'provider')
            ->whereNotNull('dynamic_group_items.verified_at')
            ->where('dynamic_group_items.verified_at', '<', now()->subDays(self::RECHECK_AFTER_DAYS))
            ->select([
                'dynamic_group_items.id',
                'dynamic_group_items.item_type',
                'dynamic_group_items.item_id',
                'dynamic_groups.type',
                'dynamic_groups.tmdb_params',
            ])
            ->chunkById(500, function (Collection $rows) use ($tmdb, &$stats): void {
                foreach ($rows as $row) {
                    $providerId = (int) (json_decode((string) $row->tmdb_params, true)['provider_id'] ?? 0);
                    $table = $row->type === 'vod' ? 'channels' : 'series';
                    $mediaType = $row->type === 'vod' ? 'movie' : 'tv';

                    $tmdbId = DB::table($table)->where('id', $row->item_id)->value('tmdb_id');

                    if ($tmdbId === null) {
                        // Item no longer exists — drop the orphaned pivot row.
                        DB::table('dynamic_group_items')->where('id', $row->id)->delete();
                        $stats['dropped']++;

                        continue;
                    }

                    $providers = $tmdb->getTitleWatchProviderIds((int) $tmdbId, mediaType: $mediaType);
                    if ($providers === null) {
                        continue;
                    }

                    $stats['rechecked']++;

                    if ($providerId > 0 && in_array($providerId, $providers, true)) {
                        DB::table('dynamic_group_items')->where('id', $row->id)->update(['verified_at' => now()]);
                    } else {
                        DB::table('dynamic_group_items')->where('id', $row->id)->delete();
                        $stats['dropped']++;
                    }
                }
            }, 'dynamic_group_items.id', 'id');
    }

    /**
     * Enabled provider rules for one content type, keyed by TMDB provider id.
     *
     * @param  Collection<int, array<string, mixed>>  $config
     * @return array<int, DynamicGroup>
     */
    private function providerGroupsFor(Playlist $playlist, Collection $config, string $type): array
    {
        $groupsByName = DynamicGroup::query()
            ->where('playlist_id', $playlist->id)
            ->where('type', $type)
            ->where('source', 'provider')
            ->where('enabled', true)
            ->get()
            ->keyBy('name');

        $map = [];

        foreach ($config as $rule) {
            if ((string) ($rule['type'] ?? '') !== $type
                || (string) ($rule['source'] ?? '') !== 'provider'
                || empty($rule['enabled'])) {
                continue;
            }

            $providerId = (int) ($rule['tmdb_params']['provider_id'] ?? 0);
            $group = $groupsByName->get((string) ($rule['name'] ?? ''));

            if ($providerId > 0 && $group !== null) {
                $map[$providerId] = $group;
            }
        }

        return $map;
    }
}
