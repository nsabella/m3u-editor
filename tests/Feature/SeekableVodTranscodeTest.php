<?php

/**
 * FORK: seekable VOD/series transcoding (m3u-proxy `mode=vod`).
 *
 * A VOD channel or a series episode on an HLS-format stream profile must be
 * started in the proxy's VOD mode so the proxy publishes a complete static
 * playlist players can seek in. Live streams and non-HLS profiles must keep
 * sending exactly what they sent before.
 */

use App\Models\Playlist;
use App\Models\StreamProfile;
use App\Models\User;
use App\Services\M3uProxyService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;

uses(RefreshDatabase::class);

/**
 * Invoke one protected M3uProxyService method and return both its result and
 * the payload it POSTed to the proxy.
 *
 * @return array{result: mixed, payload: array<string, mixed>|null}
 */
function callWithCapturedTranscode(callable $call): array
{
    $captured = null;

    Http::fake([
        '*/transcode' => function ($request) use (&$captured) {
            $captured = $request->data();

            return Http::response(['stream_id' => 'stream-abc'], 200);
        },
        '*' => Http::response([], 200),
    ]);

    $result = $call();

    return ['result' => $result, 'payload' => $captured];
}

function makeProxyProfile(string $format): StreamProfile
{
    return StreamProfile::factory()->create([
        'format' => $format,
        'args' => '-i {input_url} -c:v libx264 -preset veryfast -b:v 1300k -c:a aac -f hls -hls_time 6 {output_args}',
    ]);
}

/**
 * @param  array<string, mixed>  $metadata
 * @return array{result: mixed, payload: array<string, mixed>|null}
 */
function createTranscodeWith(StreamProfile $profile, bool $seekableVod, array $metadata = []): array
{
    $service = app(M3uProxyService::class);
    $method = new ReflectionMethod($service, 'createTranscodedStream');

    return callWithCapturedTranscode(fn () => $method->invoke(
        $service,
        'http://provider.example/movie.mp4',
        $profile,
        false,
        null,
        [],
        $metadata,
        null,
        $seekableVod,
    ));
}

test('a VOD stream on an HLS profile is started in the proxy VOD mode', function () {
    ['result' => $streamId, 'payload' => $payload] = createTranscodeWith(makeProxyProfile('m3u8'), true);

    expect($streamId)->toBe('stream-abc')
        ->and($payload)->toHaveKey('mode', 'vod');
});

test('the hls profile format alias is treated the same way', function () {
    ['payload' => $payload] = createTranscodeWith(makeProxyProfile('hls'), true);

    expect($payload)->toHaveKey('mode', 'vod');
});

test('a live stream on the same profile does not get the VOD mode', function () {
    ['payload' => $payload] = createTranscodeWith(makeProxyProfile('m3u8'), false);

    expect($payload)->not->toHaveKey('mode');
});

test('a VOD stream on a non-HLS profile does not get the VOD mode', function () {
    ['payload' => $payload] = createTranscodeWith(makeProxyProfile('ts'), true);

    expect($payload)->not->toHaveKey('mode')
        ->and($payload)->toHaveKey('profile');
});

test('a VOD stream keeps the payload fields the proxy guard depends on', function () {
    ['payload' => $payload] = createTranscodeWith(makeProxyProfile('m3u8'), true);

    expect($payload)->toHaveKey('restrict_profile')
        ->and($payload['restrict_profile'])->toBeTrue();
});

test('an m3u8 profile returns the HLS endpoint, a ts profile the direct one', function () {
    $service = app(M3uProxyService::class);
    $method = new ReflectionMethod($service, 'buildTranscodeStreamUrl');

    expect($method->invoke($service, 'stream-abc', 'm3u8', null))
        ->toContain('/hls/stream-abc/playlist.m3u8')
        ->and($method->invoke($service, 'stream-abc', 'ts', null))
        ->toContain('/stream/stream-abc');
});

test('player_api advertises whether each profile is seekable', function () {
    $user = User::factory()->create(['permissions' => ['use_proxy']]);
    $playlist = Playlist::factory()->for($user)->create(['enable_proxy' => false, 'xtream' => false]);
    StreamProfile::factory()->for($user)->create(['name' => 'A VOD', 'format' => 'm3u8']);
    StreamProfile::factory()->for($user)->create(['name' => 'B live', 'format' => 'ts']);

    $response = $this->get('/player_api.php?'.http_build_query([
        'username' => $user->name,
        'password' => $playlist->uuid,
    ]));

    $response->assertOk();

    $profiles = collect($response->json('m3u_editor.proxy.profiles'))->keyBy('name');

    expect($profiles['A VOD']['seekable'])->toBeTrue()
        ->and($profiles['B live']['seekable'])->toBeFalse();
});
