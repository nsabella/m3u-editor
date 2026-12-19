<?php

use App\Jobs\SyncDynamicGroups;
use App\Jobs\VerifyDynamicGroupProviders;
use App\Models\Channel;
use App\Models\DynamicGroup;
use App\Models\Playlist;
use App\Models\Series;
use App\Models\User;
use App\Services\TmdbService;
use App\Settings\GeneralSettings;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\RateLimiter;

uses(RefreshDatabase::class);

beforeEach(function () {
    Bus::fake();

    $this->user = User::factory()->create();
    $this->playlist = Playlist::factory()->for($this->user)->createQuietly([
        'dynamic_groups_config' => null,
    ]);

    $settings = new GeneralSettings;
    $settings->tmdb_api_key = 'fake-api-key';
    $settings->tmdb_language = 'en-US';
    $settings->tmdb_rate_limit = 40;
    $settings->tmdb_confidence_threshold = 80;

    app()->instance(GeneralSettings::class, $settings);
    app()->instance(TmdbService::class, new TmdbService($settings));

    RateLimiter::shouldReceive('tooManyAttempts')->andReturnFalse();
    RateLimiter::shouldReceive('hit')->andReturn(1);

    Cache::flush();
});

/**
 * Netflix discover returns only id 100; the per-title endpoint can place id
 * 200 on Netflix even though discover does not list it.
 */
function fakeTmdbForVerification(array $flatrateIds = [8]): void
{
    Http::fake([
        'https://api.themoviedb.org/3/discover/movie*' => Http::response([
            'results' => [
                ['id' => 100, 'title' => 'On Netflix', 'release_date' => '2024-01-01'],
            ],
            'total_pages' => 1,
        ], 200),
        'https://api.themoviedb.org/3/movie/200/watch/providers*' => Http::response([
            'results' => [
                'US' => [
                    'flatrate' => array_map(
                        fn (int $id): array => ['provider_id' => $id, 'provider_name' => 'Provider '.$id],
                        $flatrateIds,
                    ),
                ],
            ],
        ], 200),
    ]);
}

function playlistWithOverflowRule(User $user, Playlist $playlist): void
{
    $playlist->update([
        'dynamic_groups_config' => [
            [
                'enabled' => true,
                'type' => 'vod',
                'source' => 'provider',
                'name' => 'Netflix',
                'tmdb_params' => ['pages' => 1, 'region' => 'US', 'provider_id' => 8],
            ],
            [
                'enabled' => true,
                'type' => 'vod',
                'source' => DynamicGroup::SOURCE_EVERYTHING_ELSE,
                'name' => 'Other Services',
                'tmdb_params' => [],
            ],
        ],
    ]);
}

it('moves an overflow member onto its service when TMDB per-title data says so', function () {
    fakeTmdbForVerification([8]);

    $onNetflix = Channel::factory()->create([
        'user_id' => $this->user->id,
        'playlist_id' => $this->playlist->id,
        'is_vod' => true,
        'enabled' => true,
        'tmdb_id' => '100',
    ]);
    $onlyOnPerTitle = Channel::factory()->create([
        'user_id' => $this->user->id,
        'playlist_id' => $this->playlist->id,
        'is_vod' => true,
        'enabled' => true,
        'tmdb_id' => '200',
    ]);
    $noTmdb = Channel::factory()->create([
        'user_id' => $this->user->id,
        'playlist_id' => $this->playlist->id,
        'is_vod' => true,
        'enabled' => true,
        'tmdb_id' => null,
    ]);

    playlistWithOverflowRule($this->user, $this->playlist);
    (new SyncDynamicGroups(playlistId: $this->playlist->id))->handle();

    $netflix = DynamicGroup::where('playlist_id', $this->playlist->id)->where('name', 'Netflix')->firstOrFail();
    $overflow = DynamicGroup::where('playlist_id', $this->playlist->id)->where('name', 'Other Services')->firstOrFail();

    expect($netflix->channels()->pluck('channels.id')->all())->toBe([$onNetflix->id])
        ->and($overflow->channels()->pluck('channels.id')->sort()->values()->all())
        ->toBe(collect([$onlyOnPerTitle->id, $noTmdb->id])->sort()->values()->all());

    (new VerifyDynamicGroupProviders(playlistId: $this->playlist->id))->handle();

    $verifiedRow = DB::table('dynamic_group_items')
        ->where('dynamic_group_id', $netflix->id)
        ->where('item_id', $onlyOnPerTitle->id)
        ->first();

    expect($verifiedRow)->not->toBeNull()
        ->and($verifiedRow->verified_at)->not->toBeNull()
        ->and($overflow->channels()->pluck('channels.id')->all())->toBe([$noTmdb->id]);
});

it('keeps verified memberships across a regular full-sync rewrite', function () {
    fakeTmdbForVerification([8]);

    $onlyOnPerTitle = Channel::factory()->create([
        'user_id' => $this->user->id,
        'playlist_id' => $this->playlist->id,
        'is_vod' => true,
        'enabled' => true,
        'tmdb_id' => '200',
    ]);

    playlistWithOverflowRule($this->user, $this->playlist);
    (new SyncDynamicGroups(playlistId: $this->playlist->id))->handle();
    (new VerifyDynamicGroupProviders(playlistId: $this->playlist->id))->handle();

    $netflix = DynamicGroup::where('playlist_id', $this->playlist->id)->where('name', 'Netflix')->firstOrFail();
    $overflow = DynamicGroup::where('playlist_id', $this->playlist->id)->where('name', 'Other Services')->firstOrFail();

    expect($netflix->channels()->where('channels.id', $onlyOnPerTitle->id)->exists())->toBeTrue();

    // Re-sync with the same discover fake (which does not include id 200):
    // the verified row must survive and must not return to overflow.
    Cache::flush();
    (new SyncDynamicGroups(playlistId: $this->playlist->id))->handle();

    expect($netflix->channels()->where('channels.id', $onlyOnPerTitle->id)->exists())->toBeTrue()
        ->and($overflow->channels()->where('channels.id', $onlyOnPerTitle->id)->exists())->toBeFalse();
});

it('leaves the member in overflow when the per-title lookup fails', function () {
    Http::fake([
        'https://api.themoviedb.org/3/discover/movie*' => Http::response([
            'results' => [],
            'total_pages' => 1,
        ], 200),
        'https://api.themoviedb.org/3/movie/200/watch/providers*' => Http::response(null, 500),
    ]);

    $channel = Channel::factory()->create([
        'user_id' => $this->user->id,
        'playlist_id' => $this->playlist->id,
        'is_vod' => true,
        'enabled' => true,
        'tmdb_id' => '200',
    ]);

    playlistWithOverflowRule($this->user, $this->playlist);
    (new SyncDynamicGroups(playlistId: $this->playlist->id))->handle();

    $overflow = DynamicGroup::where('playlist_id', $this->playlist->id)->where('name', 'Other Services')->firstOrFail();
    expect($overflow->channels()->where('channels.id', $channel->id)->exists())->toBeTrue();

    (new VerifyDynamicGroupProviders(playlistId: $this->playlist->id))->handle();

    expect($overflow->channels()->where('channels.id', $channel->id)->exists())->toBeTrue()
        ->and(DB::table('dynamic_group_items')->whereNotNull('verified_at')->count())->toBe(0);
});

it('verifies series overflow members through the tv watch-providers endpoint', function () {
    Http::fake([
        'https://api.themoviedb.org/3/discover/tv*' => Http::response([
            'results' => [
                ['id' => 301, 'name' => 'On Netflix Show', 'first_air_date' => '2024-01-01'],
            ],
            'total_pages' => 1,
        ], 200),
        'https://api.themoviedb.org/3/tv/300/watch/providers*' => Http::response([
            'results' => [
                'US' => [
                    'flatrate' => [['provider_id' => 8, 'provider_name' => 'Netflix']],
                ],
            ],
        ], 200),
    ]);

    Series::factory()->create([
        'user_id' => $this->user->id,
        'playlist_id' => $this->playlist->id,
        'enabled' => true,
        'tmdb_id' => '301',
    ]);
    $overflowSeries = Series::factory()->create([
        'user_id' => $this->user->id,
        'playlist_id' => $this->playlist->id,
        'enabled' => true,
        'tmdb_id' => '300',
    ]);

    $this->playlist->update([
        'dynamic_groups_config' => [
            [
                'enabled' => true,
                'type' => 'series',
                'source' => 'provider',
                'name' => 'Netflix',
                'tmdb_params' => ['pages' => 1, 'region' => 'US', 'provider_id' => 8],
            ],
            [
                'enabled' => true,
                'type' => 'series',
                'source' => DynamicGroup::SOURCE_EVERYTHING_ELSE,
                'name' => 'Other Services',
                'tmdb_params' => [],
            ],
        ],
    ]);

    (new SyncDynamicGroups(playlistId: $this->playlist->id))->handle();
    (new VerifyDynamicGroupProviders(playlistId: $this->playlist->id))->handle();

    $netflix = DynamicGroup::where('playlist_id', $this->playlist->id)
        ->where('type', 'series')
        ->where('name', 'Netflix')
        ->firstOrFail();

    expect($netflix->series()->where('series.id', $overflowSeries->id)->exists())->toBeTrue();

    Http::assertSent(fn ($request) => str_contains($request->url(), '/tv/300/watch/providers'));
});
