<?php

use App\Services\DvrPostProcessorService;
use Symfony\Component\Process\Process;

/**
 * Tests for DvrPostProcessorService::concatHls().
 *
 * The mp4/mkv concat must go through FFmpeg's HLS demuxer (manifest copy +
 * #EXT-X-ENDLIST), not the concat demuxer: a capture restarted by the proxy
 * after an input drop continues in a fresh timestamp epoch, and the concat
 * demuxer ignores #EXT-X-DISCONTINUITY — it bakes backward audio/video jumps
 * into the output that stall every player. These tests exercise the real
 * ffmpeg binary against real segments.
 */
beforeEach(function (): void {
    $this->segmentDir = sys_get_temp_dir().'/dvr-concat-test-'.uniqid();
    mkdir($this->segmentDir);

    // One-second mpegts segment. Two of these both start at pts 0, exactly like
    // a capture restart (fresh ffmpeg process, fresh timestamp epoch).
    $this->makeSegment = function (string $filename): void {
        $process = new Process([
            config('dvr.ffmpeg_path', '/usr/bin/ffmpeg'),
            '-y', '-v', 'error',
            '-f', 'lavfi', '-i', 'testsrc=duration=1:size=128x72:rate=10',
            '-f', 'lavfi', '-i', 'anullsrc=r=48000:cl=stereo',
            '-t', '1',
            '-c:v', 'libx264', '-preset', 'ultrafast',
            '-c:a', 'aac',
            '-f', 'mpegts', $this->segmentDir.'/'.$filename,
        ]);
        $process->mustRun();
    };
});

afterEach(function (): void {
    foreach (glob($this->segmentDir.'/*') ?: [] as $file) {
        @unlink($file);
    }
    @rmdir($this->segmentDir);
});

function concatManifest(string $segmentDir, array $segmentFiles, bool $withDiscontinuity, bool $withEndlist = false): string
{
    $lines = [
        '#EXTM3U',
        '#EXT-X-TARGETDURATION:2',
        '#EXT-X-VERSION:3',
        '#EXT-X-MEDIA-SEQUENCE:0',
        '#EXT-X-PLAYLIST-TYPE:EVENT',
    ];
    foreach ($segmentFiles as $index => $segment) {
        if ($withDiscontinuity && $index > 0) {
            $lines[] = '#EXT-X-DISCONTINUITY';
        }
        $lines[] = '#EXTINF:1.0,';
        $lines[] = $segment;
    }
    if ($withEndlist) {
        $lines[] = '#EXT-X-ENDLIST';
    }

    file_put_contents($segmentDir.'/live.m3u8', implode("\n", $lines)."\n");

    return $segmentDir.'/live.m3u8';
}

function concatViaService(string $manifestPath, string $outputPath, string $format = 'mp4'): void
{
    $method = new ReflectionMethod(DvrPostProcessorService::class, 'concatHls');
    $method->invoke(app(DvrPostProcessorService::class), config('dvr.ffmpeg_path', '/usr/bin/ffmpeg'), $manifestPath, $outputPath, $format);
}

function outputDurationSeconds(string $outputPath): float
{
    $process = new Process([
        'ffprobe', '-v', 'error', '-show_entries', 'format=duration',
        '-of', 'csv=p=0', $outputPath,
    ]);
    $process->mustRun();

    return (float) trim($process->getOutput());
}

it('concatenates two same-epoch segments into a continuous timeline across a restart discontinuity', function (): void {
    ($this->makeSegment)('live000000.ts');
    ($this->makeSegment)('live000001.ts');
    $manifestPath = concatManifest($this->segmentDir, ['live000000.ts', 'live000001.ts'], withDiscontinuity: true);

    $outputPath = $this->segmentDir.'/out.mp4';
    concatViaService($manifestPath, $outputPath);

    expect(file_exists($outputPath))->toBeTrue();
    // Both epochs must be reset onto one timeline: ~2s total. The concat
    // demuxer would produce ~1s with a backward jump at the seam.
    expect(outputDurationSeconds($outputPath))->toBeGreaterThan(1.8);
    // The manifest copy must be cleaned up after the run.
    expect(file_exists($this->segmentDir.'/concat-manifest.m3u8'))->toBeFalse();
});

it('appends ENDLIST to an open EVENT playlist before concatenating', function (): void {
    ($this->makeSegment)('live000000.ts');
    ($this->makeSegment)('live000001.ts');
    // No ENDLIST: the proxy's DVR playlists omit it (omit_endlist flag).
    $manifestPath = concatManifest($this->segmentDir, ['live000000.ts', 'live000001.ts'], withDiscontinuity: false, withEndlist: false);

    $outputPath = $this->segmentDir.'/out.mp4';
    concatViaService($manifestPath, $outputPath);

    expect(file_exists($outputPath))->toBeTrue();
    expect(outputDurationSeconds($outputPath))->toBeGreaterThan(1.8);
});

it('concatenates to mkv when the mkv format is requested', function (): void {
    ($this->makeSegment)('live000000.ts');
    ($this->makeSegment)('live000001.ts');
    $manifestPath = concatManifest($this->segmentDir, ['live000000.ts', 'live000001.ts'], withDiscontinuity: true);

    $outputPath = $this->segmentDir.'/out.mkv';
    concatViaService($manifestPath, $outputPath, 'mkv');

    expect(file_exists($outputPath))->toBeTrue();
    expect(outputDurationSeconds($outputPath))->toBeGreaterThan(1.8);
});

it('leaves the mpegts fast path as a binary concat', function (): void {
    ($this->makeSegment)('live000000.ts');
    ($this->makeSegment)('live000001.ts');
    $manifestPath = concatManifest($this->segmentDir, ['live000000.ts', 'live000001.ts'], withDiscontinuity: false);

    $outputPath = $this->segmentDir.'/out.ts';
    concatViaService($manifestPath, $outputPath, 'ts');

    expect(file_exists($outputPath))->toBeTrue();
    expect(filesize($outputPath))->toBeGreaterThan(0);
});
