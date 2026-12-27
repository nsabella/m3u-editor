<?php

use App\Models\Category;
use App\Models\Channel;
use App\Models\DvrRecording;
use App\Models\Group;
use App\Models\Playlist;
use App\Models\PlaylistAuth;
use App\Models\Series;
use App\Models\User;
use App\Settings\GeneralSettings;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Str;

uses(RefreshDatabase::class);

beforeEach(function () {
    // The Playlist model listener dispatches into the sync pipeline (Redis);
    // Bus::fake() neutralises the dispatcher.
    Bus::fake();

    $this->user = User::factory()->create();
    $this->playlist = Playlist::factory()->for($this->user)->create();
    $this->username = 'dupkeys_'.Str::random(5);
    $this->password = 'testpass';

    $playlistAuth = PlaylistAuth::create([
        'name' => 'Duplicate Keys Test Auth',
        'username' => $this->username,
        'password' => $this->password,
        'enabled' => true,
        'user_id' => $this->user->id,
    ]);
    $this->playlist->playlistAuths()->attach($playlistAuth);

    // `clean_title` strips the same configured prefixes the TMDB matcher
    // uses; set them on the container's shared settings instance (the one the
    // controller resolves) without persisting.
    $settings = app(GeneralSettings::class);
    $settings->vod_stream_file_sync_name_filter_enabled = true;
    $settings->vod_stream_file_sync_name_filter_patterns = ['EN - ', 'SC-4K - ', 'SC - '];
    $settings->stream_file_sync_name_filter_enabled = true;
    $settings->stream_file_sync_name_filter_patterns = ['EN - ', 'SC - '];
});

function dupKeysXtreamUrl(string $username, string $password, string $action, array $params = []): string
{
    $queryParams = array_merge([
        'username' => $username,
        'password' => $password,
        'action' => $action,
    ], $params);

    return route('xtream.api.player').'?'.http_build_query($queryParams);
}

it('shares one duplicate_key across movie copies and strips their prefixes', function () {
    $group = Group::factory()->create([
        'playlist_id' => $this->playlist->id,
        'user_id' => $this->user->id,
        'type' => 'vod',
        'name' => 'Movies',
    ]);

    $titles = [
        'EN - Spider-Man: Brand New Day (2026)',
        'SC-4K - Spider-Man: Brand New Day (2026)',
        'SC - Spider-Man: Brand New Day (2026)',
    ];

    $channels = collect($titles)->map(fn (string $title) => Channel::factory()->create([
        'user_id' => $this->user->id,
        'playlist_id' => $this->playlist->id,
        'group_id' => $group->id,
        'is_vod' => true,
        'enabled' => true,
        'title' => $title,
        'tmdb_id' => 969681,
    ]));

    $rows = collect($this->get(dupKeysXtreamUrl($this->username, $this->password, 'get_vod_streams'))->assertOk()->json())
        ->keyBy('stream_id');

    foreach ($channels as $channel) {
        $row = $rows[$channel->id] ?? null;
        expect($row)->not->toBeNull()
            ->and($row['duplicate_key'])->toBe('tmdb:969681')
            ->and($row['clean_title'])->toBe('Spider-Man: Brand New Day (2026)');
    }
});

it('omits duplicate_key and clean_title for DVR-created movie copies', function () {
    $group = Group::factory()->create([
        'playlist_id' => $this->playlist->id,
        'user_id' => $this->user->id,
        'type' => 'vod',
        'name' => 'DVR Recordings',
    ]);

    $recording = DvrRecording::factory()->create(['user_id' => $this->user->id]);

    $dvrChannel = Channel::factory()->create([
        'user_id' => $this->user->id,
        'playlist_id' => $this->playlist->id,
        'group_id' => $group->id,
        'is_vod' => true,
        'enabled' => true,
        'title' => 'DVR - Harry Potter and the Philosopher\'s Stone',
        'tmdb_id' => 671,
        'dvr_recording_id' => $recording->id,
    ]);

    $rows = collect($this->get(dupKeysXtreamUrl($this->username, $this->password, 'get_vod_streams'))->assertOk()->json())
        ->keyBy('stream_id');

    $row = $rows[$dvrChannel->id] ?? null;
    expect($row)->not->toBeNull()
        ->and($row)->not->toHaveKey('duplicate_key')
        ->and($row)->not->toHaveKey('clean_title')
        ->and($row['name'])->toBe('DVR - Harry Potter and the Philosopher\'s Stone');
});

it('prefers the TMDB-enriched name for clean_title', function () {
    $group = Group::factory()->create([
        'playlist_id' => $this->playlist->id,
        'user_id' => $this->user->id,
        'type' => 'vod',
        'name' => 'Movies',
    ]);

    $channel = Channel::factory()->create([
        'user_id' => $this->user->id,
        'playlist_id' => $this->playlist->id,
        'group_id' => $group->id,
        'is_vod' => true,
        'enabled' => true,
        'title' => 'EN - Spider-Man Brand New Day (2026)',
        'tmdb_id' => 969681,
        'info' => ['name' => 'Spider-Man: Brand New Day (2026)'],
    ]);

    $rows = collect($this->get(dupKeysXtreamUrl($this->username, $this->password, 'get_vod_streams'))->assertOk()->json())
        ->keyBy('stream_id');

    expect($rows[$channel->id]['clean_title'])->toBe('Spider-Man: Brand New Day (2026)');
});

it('emits a clean_title but no duplicate_key for movies without a TMDB id', function () {
    $group = Group::factory()->create([
        'playlist_id' => $this->playlist->id,
        'user_id' => $this->user->id,
        'type' => 'vod',
        'name' => 'Movies',
    ]);

    $channel = Channel::factory()->create([
        'user_id' => $this->user->id,
        'playlist_id' => $this->playlist->id,
        'group_id' => $group->id,
        'is_vod' => true,
        'enabled' => true,
        'title' => 'EN - Obscure Compilation (1998)',
        'tmdb_id' => null,
    ]);

    $rows = collect($this->get(dupKeysXtreamUrl($this->username, $this->password, 'get_vod_streams'))->assertOk()->json())
        ->keyBy('stream_id');

    $row = $rows[$channel->id] ?? null;
    expect($row)->not->toBeNull()
        ->and($row['clean_title'])->toBe('Obscure Compilation (1998)')
        ->and($row)->not->toHaveKey('duplicate_key');
});

it('shares one duplicate_key across series copies and omits it for DVR series', function () {
    $category = Category::factory()->create([
        'playlist_id' => $this->playlist->id,
        'user_id' => $this->user->id,
        'name' => 'Series',
    ]);

    $makeSeries = fn (string $name, array $attributes = []) => Series::factory()->create(array_merge([
        'user_id' => $this->user->id,
        'playlist_id' => $this->playlist->id,
        'category_id' => $category->id,
        'enabled' => true,
        'name' => $name,
        'metadata' => ['tmdb_id' => 1234],
    ], $attributes));

    $enCopy = $makeSeries('EN - The Show');
    $scCopy = $makeSeries('SC - The Show');
    $dvrSeries = $makeSeries('DVR - The Show', ['import_batch_no' => 'dvr']);

    $rows = collect($this->get(dupKeysXtreamUrl($this->username, $this->password, 'get_series'))->assertOk()->json())
        ->keyBy('series_id');

    expect($rows[$enCopy->id]['duplicate_key'])->toBe('tmdb:1234')
        ->and($rows[$enCopy->id]['clean_title'])->toBe('The Show')
        ->and($rows[$scCopy->id]['duplicate_key'])->toBe('tmdb:1234')
        ->and($rows[$scCopy->id]['clean_title'])->toBe('The Show')
        ->and($rows[$dvrSeries->id])->not->toHaveKey('duplicate_key')
        ->and($rows[$dvrSeries->id])->not->toHaveKey('clean_title')
        ->and($rows[$dvrSeries->id]['name'])->toBe('DVR - The Show');
});
