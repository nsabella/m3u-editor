<?php

namespace App\Services;

use App\Models\Channel;
use App\Models\DynamicGroup;
use App\Models\Playlist;
use App\Models\Series;
use Illuminate\Support\Facades\DB;

/**
 * FORK-ONLY: membership for the "Everything Else" dynamic-group source
 * (DynamicGroup::SOURCE_EVERYTHING_ELSE), which upstream does not have.
 *
 * Every playlist item of the rule's type that is not covered by one of the
 * playlist's provider ("By Streaming Service") rules belongs to the overflow
 * group. The TMDB id union comes from the same collection the provider rules
 * use, so pages already fetched for the current sync are cache hits.
 *
 * Kept in its own file (rather than inside SyncDynamicGroups) so upstream
 * merges into that job don't have to reconcile fork-only logic — see the
 * FORK marker at the call site there.
 */
class DynamicGroupOverflowService
{
    /**
     * Union of TMDB ids covered by the playlist's provider rules for one
     * content type. Disabled rules are included: a title on a listed service
     * belongs to that service even while its group is hidden, so it must not
     * fall into the overflow group.
     *
     * @return array<int, string>
     */
    public function excludedTmdbIds(Playlist $playlist, string $type, TmdbService $tmdb): array
    {
        $ids = [];

        foreach ($playlist->dynamic_groups_config ?? [] as $rule) {
            if ((string) ($rule['type'] ?? '') !== $type || (string) ($rule['source'] ?? '') !== 'provider') {
                continue;
            }

            foreach ($tmdb->collectDynamicGroupResults($type, 'provider', (array) ($rule['tmdb_params'] ?? [])) as $item) {
                $ids[(string) ($item['tmdb_id'] ?? 0)] = true;
            }
        }

        // Stringify: channels.tmdb_id / series.tmdb_id are varchar, and a
        // numeric-string array key would otherwise become an int binding.
        return array_map('strval', array_keys($ids));
    }

    /**
     * Item id → position map for the overflow group's membership, ordered by
     * local id. Items without a tmdb_id can never match a provider group, so
     * they belong here too. The cursor keeps memory flat on large catalogs.
     *
     * @return array<int, int>
     */
    public function membershipFor(Playlist $playlist, string $type, TmdbService $tmdb): array
    {
        $excludedTmdbIds = $this->excludedTmdbIds($playlist, $type, $tmdb);

        $query = $type === 'vod'
            ? Channel::query()->where('playlist_id', $playlist->id)->where('is_vod', true)
            : Series::query()->where('playlist_id', $playlist->id);

        // FORK: DVR-created items belong to the DVR Recordings category only —
        // they are never "everything else" and never join a dynamic group.
        if ($type === 'vod') {
            $query->whereNull('dvr_recording_id');
        } else {
            $query->where(function ($query): void {
                $query->whereNull('import_batch_no')->orWhere('import_batch_no', '!=', 'dvr');
            });
        }

        if ($excludedTmdbIds !== []) {
            $query->where(function ($query) use ($excludedTmdbIds): void {
                $query->whereNull('tmdb_id')->orWhereNotIn('tmdb_id', $excludedTmdbIds);
            });
        }

        // FORK: titles placed on a service by the weekly verification pass
        // are excluded even when TMDB's discover list does not return them.
        $verifiedItemIds = $this->verifiedItemIds($playlist, $type);
        if ($verifiedItemIds !== []) {
            $query->whereNotIn('id', $verifiedItemIds);
        }

        $itemIdToPosition = [];
        $position = 0;
        foreach ($query->orderBy('id')->select('id')->cursor() as $item) {
            $itemIdToPosition[(int) $item->id] = $position++;
        }

        return $itemIdToPosition;
    }

    /**
     * FORK: item ids this playlist has verified onto a provider group
     * (VerifyDynamicGroupProviders). Used to keep them out of the overflow
     * group and to hide them from the overflow preview.
     *
     * @return array<int, int>
     */
    public function verifiedItemIds(Playlist $playlist, string $type): array
    {
        return DB::table('dynamic_group_items')
            ->join('dynamic_groups', 'dynamic_groups.id', '=', 'dynamic_group_items.dynamic_group_id')
            ->where('dynamic_groups.playlist_id', $playlist->id)
            ->where('dynamic_groups.type', $type)
            ->where('dynamic_groups.source', 'provider')
            ->whereNotNull('dynamic_group_items.verified_at')
            ->pluck('dynamic_group_items.item_id')
            ->map(fn ($id): int => (int) $id)
            ->all();
    }
}
