<?php

namespace App\Services;

// FORK: this resolver exists only on the fork — upstream m3ue/m3u-editor's
// DvrMetadataEnricherService resolves season/episode from air-date alone and
// rejects ambiguity. Re-verify on every merge of m3ue/master that
// DvrMetadataEnricherService still routes pass 2.5 through this class; if
// upstream reworks the enricher, re-port the two-stage resolver through the
// thin hook. Behavior is protected by tests/Feature/DvrMetadataEnricherServiceTest.php.

use App\Models\DvrRecording;
use Illuminate\Support\Carbon;

/**
 * Two-stage TMDB episode resolver for DVR recordings (enricher pass 2.5).
 *
 *   Stage 1 — Air-date match (programme_start date vs episode air_date),
 *   accepted only when corroborated by description/overview similarity — a
 *   bare date match can point at a completely different episode that merely
 *   premiered that day (rerun-heavy channels air old episodes).
 *
 *   Stage 2 — Full description/overview similarity scan across every TMDB
 *   episode of the show, ignoring air dates. This is what resolves reruns.
 *
 * Ambiguity or weak signal at either stage falls through to MMDD synthesis at
 * integration time — mislabeling is worse than a date-based number.
 */
class DvrTmdbEpisodeResolver
{
    // ── Description/overview similarity thresholds ────────────────────────────
    // Minimum description-coverage score to accept a TMDB episode as the
    // recording's source episode. Calibrated against real EPG data: multi-
    // segment EPG descriptions dilute coverage (a 3-segment block describing
    // its exact episode scores ~0.33), while unrelated episodes score ~0.1.
    private const DESC_SIM_ACCEPT = 0.30;

    // The top scorer must beat the runner-up by at least this much (ambiguity guard).
    private const DESC_SIM_MARGIN = 0.05;

    // Descriptions with fewer content tokens than this carry too little signal.
    private const DESC_SIM_MIN_TOKENS = 5;

    /**
     * Resolve season/episode for a recording from a pre-fetched TMDB episode map.
     *
     * @param  array<int, array<int, array<string, mixed>>>  $episodesBySeason
     * @return array{season: int, episode: int, name: ?string, score: float, method: string}|null
     */
    public static function resolve(DvrRecording $recording, array $episodesBySeason): ?array
    {
        return self::resolveViaAirDate($recording, $episodesBySeason)
            ?? self::resolveViaDescriptionSimilarity($recording, $episodesBySeason);
    }

    /**
     * Stage 1 — air-date matching, corroborated by description similarity.
     *
     * A single date match is only accepted when its overview actually
     * resembles the recording's description (a bare date match can point at
     * an unrelated premiere — the recording may be a rerun). Multiple date
     * matches are disambiguated by similarity; a tie falls through.
     *
     * @param  array<int, array<int, array<string, mixed>>>  $episodesBySeason
     * @return array{season: int, episode: int, name: ?string, score: float, method: string}|null
     */
    private static function resolveViaAirDate(DvrRecording $recording, array $episodesBySeason): ?array
    {
        $airDate = Carbon::parse($recording->programme_start)->toDateString();

        $matches = [];

        foreach ($episodesBySeason as $seasonNumber => $episodes) {
            foreach ($episodes as $ep) {
                if (($ep['air_date'] ?? null) === $airDate) {
                    $matches[] = [
                        'season' => (int) $seasonNumber,
                        'episode' => (int) $ep['episode_number'],
                        'name' => $ep['name'] ?? null,
                        'overview' => $ep['overview'] ?? null,
                    ];
                }
            }
        }

        if (empty($matches)) {
            return null;
        }

        if (count($matches) === 1) {
            $score = self::descriptionCoverage($recording->description, $matches[0]['overview']);

            if ($score !== null && $score >= self::DESC_SIM_ACCEPT) {
                return $matches[0] + ['score' => $score, 'method' => 'air_date'];
            }

            return null;
        }

        return self::pickDistinctTopScorer($recording->description, $matches, 'air_date');
    }

    /**
     * Stage 2 — full description/overview similarity scan across every TMDB
     * episode of the show, ignoring air dates. This is what resolves reruns.
     *
     * @param  array<int, array<int, array<string, mixed>>>  $episodesBySeason
     * @return array{season: int, episode: int, name: ?string, score: float, method: string}|null
     */
    private static function resolveViaDescriptionSimilarity(DvrRecording $recording, array $episodesBySeason): ?array
    {
        $best = null;
        $secondBest = null;

        foreach ($episodesBySeason as $seasonNumber => $episodes) {
            foreach ($episodes as $ep) {
                $score = self::descriptionCoverage($recording->description, $ep['overview'] ?? null);

                if ($score === null) {
                    continue;
                }

                if ($best === null || $score > $best['score']) {
                    $secondBest = $best;
                    $best = [
                        'season' => (int) $seasonNumber,
                        'episode' => (int) $ep['episode_number'],
                        'name' => $ep['name'] ?? null,
                        'score' => $score,
                    ];
                } elseif ($secondBest === null || $score > $secondBest['score']) {
                    $secondBest = ['score' => $score];
                }
            }
        }

        if ($best === null || $best['score'] < self::DESC_SIM_ACCEPT) {
            return null;
        }

        if ($secondBest !== null && ($best['score'] - $secondBest['score']) < self::DESC_SIM_MARGIN) {
            return null;
        }

        return $best + ['method' => 'description_similarity'];
    }

    /**
     * Score an array of episode candidates by description/overview similarity
     * and return the top one — but only if it clears the acceptance threshold
     * and beats the runner-up by the margin.
     *
     * @param  array<int, array<string, mixed>>  $candidates
     * @return array{season: int, episode: int, name: ?string, score: float, method: string}|null
     */
    private static function pickDistinctTopScorer(?string $description, array $candidates, string $method): ?array
    {
        $scored = [];

        foreach ($candidates as $candidate) {
            $score = self::descriptionCoverage($description, $candidate['overview'] ?? null);

            if ($score !== null) {
                $scored[] = ['candidate' => $candidate, 'score' => $score];
            }
        }

        if (empty($scored)) {
            return null;
        }

        usort($scored, fn ($a, $b) => $b['score'] <=> $a['score']);

        if ($scored[0]['score'] < self::DESC_SIM_ACCEPT) {
            return null;
        }

        if (count($scored) > 1 && ($scored[0]['score'] - $scored[1]['score']) < self::DESC_SIM_MARGIN) {
            return null;
        }

        return $scored[0]['candidate'] + ['score' => $scored[0]['score'], 'method' => $method];
    }

    /**
     * Fraction of the description's content tokens that also appear in the
     * TMDB overview (coverage, not Jaccard — EPG descriptions typically carry
     * extra synopsis material absent from the shorter overview).
     *
     * Returns null when either side carries too little signal to score:
     * the description has fewer than DESC_SIM_MIN_TOKENS content tokens, or
     * the overview is empty.
     */
    private static function descriptionCoverage(?string $description, ?string $overview): ?float
    {
        $descriptionTokens = self::contentTokens($description);

        if (count($descriptionTokens) < self::DESC_SIM_MIN_TOKENS) {
            return null;
        }

        $overviewTokens = self::contentTokens($overview);

        if (empty($overviewTokens)) {
            return null;
        }

        return count(array_intersect($descriptionTokens, $overviewTokens)) / count($descriptionTokens);
    }

    /**
     * Lowercase, strip punctuation, split on whitespace, drop tokens shorter
     * than 4 characters, and dedupe.
     *
     * @return string[]
     */
    private static function contentTokens(?string $text): array
    {
        $normalized = mb_strtolower((string) $text);
        $normalized = preg_replace("/[^a-z0-9\s]/u", ' ', $normalized) ?? '';

        $tokens = preg_split('/\s+/', $normalized, -1, PREG_SPLIT_NO_EMPTY) ?: [];

        return array_values(array_unique(array_filter(
            $tokens,
            fn (string $token): bool => mb_strlen($token) >= 4,
        )));
    }
}
