<?php

namespace App\Services;

use App\Models\Channel;
use App\Models\Series;
use App\Settings\GeneralSettings;

/**
 * FORK: provider-title helpers shared by the TMDB matcher and the Xtream API.
 *
 * `cleanTitle()` is the prefix stripping `FetchTmdbIds` has always applied
 * before searching TMDB (moved here so `get_vod_streams`/`get_series` can
 * reuse the same logic and settings for their `clean_title` key).
 * `movieKey()`/`seriesKey()` build the `duplicate_key` the m3u-tv app groups
 * identical copies by — one key per TMDB title, never for DVR-created rows.
 */
class DuplicateTitleService
{
    /**
     * Strip the configured provider prefixes (e.g. "EN - ", "SC-4K - ") from a
     * title. Uses the same per-kind settings the TMDB matcher reads: the VOD
     * and series pattern lists are separate.
     */
    public function cleanTitle(?string $title, bool $isSeries, GeneralSettings $settings): string
    {
        $title = $title ?? '';

        // Collapse internal whitespace first - providers double the space in
        // some prefixes ("EN  - Foo"), which made the literal "EN - " pattern
        // miss and left the prefix in the TMDB query.
        $title = preg_replace('/\s+/', ' ', $title) ?? $title;

        $enabled = $isSeries
            ? ($settings->stream_file_sync_name_filter_enabled ?? false)
            : ($settings->vod_stream_file_sync_name_filter_enabled ?? false);
        $patterns = $isSeries
            ? ($settings->stream_file_sync_name_filter_patterns ?? [])
            : ($settings->vod_stream_file_sync_name_filter_patterns ?? []);

        if ($enabled && ! empty($patterns)) {
            foreach ($patterns as $pattern) {
                $title = str_replace($pattern, '', $title);
            }
        }

        // Strip leading numbering ("123. " / "123) ") that remains after prefix removal.
        // Requires whitespace after the separator so "3.10 to Yuma" is not mangled.
        $title = preg_replace('/^\s*\d+[\.\)]\s+/', '', $title) ?? $title;

        return trim($title);
    }

    /**
     * The duplicate-variant group key for a movie: `tmdb:<id>` when the channel
     * carries a TMDB id, null for DVR-created copies (recordings stay their own
     * entries) and for rows without an id.
     */
    public function movieKey(Channel $channel): ?string
    {
        if ($channel->dvr_recording_id !== null) {
            return null;
        }

        $tmdbId = $channel->getTmdbId();

        return $tmdbId !== null && $tmdbId > 0 ? 'tmdb:'.$tmdbId : null;
    }

    /**
     * The duplicate-variant group key for a series: `tmdb:<id>`, null for
     * DVR-created series and rows without an id. Mirrors how `get_series`
     * resolves its `tmdb` field.
     */
    public function seriesKey(Series $series): ?string
    {
        if ($series->import_batch_no === 'dvr') {
            return null;
        }

        $tmdbId = $series->metadata['tmdb_id'] ?? $series->metadata['tmdb'] ?? $series->tmdb_id ?? null;
        $tmdbId = is_numeric($tmdbId) ? (int) $tmdbId : 0;

        return $tmdbId > 0 ? 'tmdb:'.$tmdbId : null;
    }
}
