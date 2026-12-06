<?php

namespace App\Services;

// FORK: this service exists only on the fork — upstream m3ue/m3u-editor has no
// timeshift-latest-wins eviction. Re-verify on every merge of m3ue/master:
// M3uProxyService::checkAndEnforceAuthStreamLimit() keeps a thin hook here
// (see the $isTimeshiftRequest branch); if upstream reworks per-auth eviction,
// re-port this through the hook instead of resolving conflicts line-by-line.
// Behavior is protected by tests/Feature/PlaylistAuthMaxConnectionsTest.php.

use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

/**
 * Evicts per-auth catchup (timeshift) streams so a new catchup window supersedes
 * the previous one instead of being blocked by it.
 *
 * Timeshift upstream URLs are recognizable by their `/timeshift/` path, so this
 * needs no proxy-side support. Used by
 * M3uProxyService::checkAndEnforceAuthStreamLimit() to implement latest-wins for
 * catchup: the normal "exclude requested channel" protection makes stop-oldest
 * useless there, because the superseded catchup stream usually belongs to the
 * very channel being requested again (a new window), and it then holds a slot
 * until idle cleanup.
 */
class TimeshiftStreamEvictor
{
    /**
     * Delete the oldest active timeshift (catchup) stream belonging to a PlaylistAuth.
     *
     * @return int Number of streams deleted (0 or 1)
     */
    public static function stopOldestTimeshiftStreamForAuth(int $playlistAuthId): int
    {
        $apiBaseUrl = rtrim(config('proxy.m3u_proxy_host', ''), '/');
        if ($port = config('proxy.m3u_proxy_port')) {
            $apiBaseUrl .= ':'.$port;
        }

        if (empty($apiBaseUrl)) {
            return 0;
        }

        $apiToken = config('proxy.m3u_proxy_token');

        try {
            $response = Http::timeout(5)->acceptJson()
                ->withHeaders($apiToken ? ['X-API-Token' => $apiToken] : [])
                ->get($apiBaseUrl.'/streams/by-metadata', [
                    'field' => 'playlist_auth_id',
                    'value' => (string) $playlistAuthId,
                    'active_only' => 'false', // include idle streams with no attached client
                ]);

            if (! $response->successful()) {
                return 0;
            }

            // Items carry `url` (not original_url/current_url) and `last_access` (no created_at).
            $candidates = collect($response->json('matching_streams') ?? [])
                ->filter(fn (array $stream): bool => str_contains(
                    mb_strtolower((string) ($stream['url'] ?? $stream['original_url'] ?? '')),
                    '/timeshift/',
                ))
                ->sortBy(fn (array $stream) => $stream['last_access'] ?? $stream['created_at'] ?? '');

            $oldest = $candidates->first();

            if (! $oldest || empty($oldest['stream_id'])) {
                return 0;
            }

            $deleted = (new M3uProxyService)->stopStream($oldest['stream_id']);

            if ($deleted) {
                M3uProxyService::invalidateMetadataCache('playlist_auth_id', (string) $playlistAuthId);

                Log::debug('Stopped oldest timeshift stream to free per-auth capacity for new catchup window', [
                    'playlist_auth_id' => $playlistAuthId,
                    'stream_id' => $oldest['stream_id'],
                    'stream_created_at' => $oldest['created_at'] ?? null,
                ]);

                return 1;
            }

            return 0;
        } catch (\Exception $e) {
            Log::warning('Failed to stop oldest timeshift stream for auth', [
                'playlist_auth_id' => $playlistAuthId,
                'exception_class' => $e::class,
                'exception_code' => $e->getCode(),
            ]);

            return 0;
        }
    }
}
