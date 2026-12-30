<?php

declare(strict_types=1);

namespace App\Tests\Integration;

use App\Shared\Application\DTO\DeploymentProfile;
use App\Tests\Support\FixedAacImplementationSetting;
use App\Tests\Support\NativeExecutionFixture;
use App\Transcode\Application\CommandHandler\SweepTranscodeCacheHandler;
use App\Transcode\Application\Exception\AudioRenditionBusyException;
use App\Transcode\Application\Exception\AudioRenditionFailedException;
use App\Transcode\Application\Port\AudioRenditionFormat;
use App\Transcode\Application\Port\DiscMenuSessionStoreInterface;
use App\Transcode\Application\Port\TranscodeJobPortInterface;
use App\Transcode\Application\Port\TranscodeSessionPortInterface;
use App\Transcode\Application\Service\MediaExecutionPolicy;
use App\Transcode\Infrastructure\Doctrine\AudioRenditionRuntime;
use App\Transcode\Infrastructure\Doctrine\PooledDatabase;
use App\Transcode\Infrastructure\Storage\DiscMenuFiles;
use App\Transcode\Infrastructure\Storage\SegmentFileResolver;
use App\Transcode\Infrastructure\Storage\TranscodeFileStorage;
use App\Transcode\Infrastructure\Transcode\AudioRenditionCache;
use Doctrine\Common\EventManager;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use SwooleBundle\SwooleBundle\Bridge\Swoole\Swoole;
use Symfony\Component\Process\Process;

final class AudioRenditionWorkerHandoffTest extends TestCase
{
    use MediaRuntimePersistenceHarness {
        setUp as private prepareDatabase;
        tearDown as private cleanDatabase;
    }

    private string $root;
    private string $source;
    private ?Process $workerProcess = null;
    private ?NativeExecutionFixture $native = null;

    protected function setUp(): void
    {
        $this->prepareDatabase();
        $this->root = sys_get_temp_dir() . '/audio-handoff-' . (random_bytes(8) |> bin2hex(...));
        mkdir($this->root);
        $this->source = $this->root . '/source.flac';
        $source = new Process(['/usr/bin/ffmpeg', '-nostdin', '-hide_banner', '-loglevel', 'error',
            '-f', 'lavfi', '-i', 'sine=frequency=440:duration=3', '-ac', '2', '-ar', '44100', '-c:a', 'flac', $this->source]);
        self::assertSame(0, $source->run(), $source->getErrorOutput());
    }

    protected function tearDown(): void
    {
        if (isset($this->root)) {
            try {
                $this->workerProcess?->stop(.2);
            } finally {
                $this->native?->close();
            }
            $entries = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($this->root, \FilesystemIterator::SKIP_DOTS), \RecursiveIteratorIterator::CHILD_FIRST);
            foreach ($entries as $entry) {
                $entry->isDir() ? rmdir($entry->getPathname()) : unlink($entry->getPathname());
            }
            rmdir($this->root);
        }
        $this->cleanDatabase();
    }

    public function testIndependentWorkerDiscoversCommittedAdmissionWithoutAWakeupAndPublishesGrowingBytes(): void
    {
        $this->startWorker(.3);
        $cache = $this->cache();
        $rendition = $cache->open('track', $this->source, AudioRenditionFormat::Mp3, 192000);
        self::assertFalse($rendition->isComplete());
        $encoded = implode('', iterator_to_array($rendition->chunks(), false));
        self::assertNotSame('', $encoded);
        self::assertSame(0, $this->workerProcess->wait(), $this->workerProcess->getErrorOutput());
        $cached = $cache->open('track', $this->source, AudioRenditionFormat::Mp3, 192000);
        self::assertTrue($cached->isComplete());
        self::assertSame($encoded, file_get_contents($cached->path));
        self::assertSame(1, (int) $this->first->fetchOne('SELECT count(*) FROM audio_rendition_runtime'));
        self::assertSame('complete', $this->first->fetchOne('SELECT state FROM audio_rendition_runtime'));
    }

    public function testSelectedNonzeroAacStreamIsCopiedWithoutTheVideoStream(): void
    {
        // A song container may carry a picture stream first, as an MPEG-4 file with its cover does.
        $source = $this->root . '/audio-with-video.m4a';
        $fixture = new Process(['/usr/bin/ffmpeg', '-nostdin', '-hide_banner', '-loglevel', 'error',
            '-f', 'lavfi', '-i', 'color=c=black:s=16x16:r=1:d=3', '-i', $this->source,
            '-map', '0:v:0', '-map', '1:a:0', '-c:v', 'mpeg4', '-c:a', 'aac', '-shortest', '-f', 'mp4', $source]);
        $fixture->mustRun();
        $reference = $this->root . '/reference.aac';
        new Process(['/usr/bin/ffmpeg', '-nostdin', '-hide_banner', '-loglevel', 'error', '-i', $source,
            '-map', '0:1', '-c:a', 'copy', '-f', 'adts', $reference])->mustRun();
        $this->startWorker(.1);
        $copy = $this->cache()->openCopy('track', $source, hash_file('xxh3', $source), 1);
        self::assertTrue($copy->isComplete());
        self::assertSame('audio/mp4', $copy->mimeType());
        self::assertSame(0, $this->workerProcess->wait(), $this->workerProcess->getErrorOutput());
        $roundtrip = $this->root . '/roundtrip.aac';
        new Process(['/usr/bin/ffmpeg', '-nostdin', '-hide_banner', '-loglevel', 'error', '-i', $copy->path,
            '-map', '0:a:0', '-c:a', 'copy', '-f', 'adts', $roundtrip])->mustRun();
        self::assertSame(hash_file('xxh3', $reference), hash_file('xxh3', $roundtrip));
        $probe = new Process(['/usr/bin/ffprobe', '-v', 'error', '-show_entries', 'stream=codec_type,codec_name', '-of', 'json', $copy->path]);
        $probe->mustRun();
        $streams = json_decode($probe->getOutput(), true, 32, JSON_THROW_ON_ERROR)['streams'];
        self::assertSame([['codec_name' => 'aac', 'codec_type' => 'audio']], $streams);
        self::assertSame(1, (int) $this->first->fetchOne('SELECT stream_index FROM audio_rendition_runtime'));
    }

    public function testMp3AudioOfVariableBitRateIsCopiedIntoMp4PacketByPacket(): void
    {
        $source = $this->root . '/part 1.mp3';
        new Process(['/usr/bin/ffmpeg', '-nostdin', '-hide_banner', '-loglevel', 'error', '-i', $this->source,
            '-c:a', 'libmp3lame', '-q:a', '5', '-write_xing', '0', '-f', 'mp3', $source])->mustRun();
        $packets = static fn (string $path): string => new Process(['/usr/bin/ffmpeg', '-nostdin', '-hide_banner', '-loglevel', 'error', '-i', $path,
            '-map', '0:a:0', '-c', 'copy', '-f', 'streamhash', '-hash', 'md5', '-'])->mustRun()->getOutput();
        $this->startWorker(.1);

        $copy = $this->cache()->openCopy('part', $source, (string) hash_file('xxh3', $source), 0, AudioRenditionFormat::Mp3);

        self::assertSame('audio/mp4', $copy->mimeType());
        self::assertSame(0, $this->workerProcess->wait(), $this->workerProcess->getErrorOutput());
        self::assertSame($packets($source), $packets((string) $copy->path));
        $probe = new Process(['/usr/bin/ffprobe', '-v', 'error', '-show_entries', 'format=format_name:stream=codec_name', '-of', 'csv=p=0', (string) $copy->path])->mustRun();
        $names = str_replace('"', '', $probe->getOutput());
        self::assertSame("mp3\nmov,mp4,m4a,3gp,3g2,mj2", trim($names));
    }

    public function testStartWaitWithoutAFreeAudioSlotReportsBusyAndKeepsTheWorkQueued(): void
    {
        try {
            $this->cache(startTimeoutSeconds: .2)->open('track', $this->source, AudioRenditionFormat::Mp3, 192000);
            self::fail('A start that no audio slot claims must report busy slots.');
        } catch (AudioRenditionBusyException) {
        }
        self::assertSame(1, (int) $this->first->fetchOne('SELECT count(*) FROM audio_rendition_runtime'));
        self::assertSame('pending', $this->first->fetchOne('SELECT state FROM audio_rendition_runtime'));
        self::assertSame(0, (int) $this->first->fetchOne('SELECT generation FROM audio_rendition_runtime'));

        $this->startWorker(.1);
        $rendition = $this->cache()->open('track', $this->source, AudioRenditionFormat::Mp3, 192000);
        $renditionBytes = implode('', iterator_to_array($rendition->chunks(), false));
        self::assertNotSame('', $renditionBytes);
        self::assertSame(0, $this->workerProcess->wait(), $this->workerProcess->getErrorOutput());
        self::assertSame(1, (int) $this->first->fetchOne('SELECT count(*) FROM audio_rendition_runtime'));
        self::assertSame('complete', $this->first->fetchOne('SELECT state FROM audio_rendition_runtime'));
        self::assertSame(1, (int) $this->first->fetchOne('SELECT generation FROM audio_rendition_runtime'));
    }

    public function testPinnedReaderRejectsLeaseLossAndExpiredWorkerCannotPublishACompletedFile(): void
    {
        $this->startWorker(2);
        $rendition = $this->cache()->open('track', $this->source, AudioRenditionFormat::Mp3, 192000);
        $chunks = $rendition->chunks();
        self::assertInstanceOf(\Generator::class, $chunks);
        self::assertNotSame('', $chunks->current());
        $final = (string) $this->first->fetchOne('SELECT final_path FROM audio_rendition_runtime');
        $this->first->executeStatement("UPDATE audio_rendition_runtime SET lease_expires_at = clock_timestamp() - interval '1 second'");
        try {
            // Bytes that the attempt wrote before are sent until the reader's next look at the row.
            while ($chunks->valid()) {
                $chunks->next();
            }
            self::fail('Reader must reject lost ownership.');
        } catch (AudioRenditionFailedException $error) {
            self::assertStringContainsString('lost ownership', $error->getMessage());
        }
        self::assertSame(0, $this->workerProcess->wait(), $this->workerProcess->getErrorOutput());
        self::assertFileDoesNotExist($final);
        self::assertFileDoesNotExist($final . '.part');
        self::assertCount(1, new AudioRenditionRuntime($this->second)->pending());
        $this->startWorker(.1);
        $deadline = microtime(true) + 2;
        while ((int) $this->first->fetchOne('SELECT generation FROM audio_rendition_runtime') < 2 && microtime(true) < $deadline) {
            usleep(10_000);
        }
        $recovered = $this->cache()->open('track', $this->source, AudioRenditionFormat::Mp3, 192000);
        $recoveredBytes = implode('', iterator_to_array($recovered->chunks(), false));
        self::assertNotSame('', $recoveredBytes);
        self::assertSame(0, $this->workerProcess->wait(), $this->workerProcess->getErrorOutput());
        self::assertSame(2, (int) $this->first->fetchOne('SELECT generation FROM audio_rendition_runtime'));
    }

    public function testEvictedCompletedAudioRebuildsFromTheSameSourceInANewWorkerGeneration(): void
    {
        $cache = $this->cache();
        $this->startWorker(.1);
        $original = $cache->open('track', $this->source, AudioRenditionFormat::Mp3, 192000);
        $encoded = $original->isComplete() ? file_get_contents($original->path) : implode('', iterator_to_array($original->chunks(), false));
        self::assertIsString($encoded);
        self::assertNotSame('', $encoded);
        self::assertSame(0, $this->workerProcess->wait(), $this->workerProcess->getErrorOutput());
        $key = $this->first->fetchOne('SELECT rendition_key FROM audio_rendition_runtime');
        $final = $this->first->fetchOne('SELECT final_path FROM audio_rendition_runtime');
        self::assertIsString($final);
        $storage = new TranscodeFileStorage(new SegmentFileResolver($this->root . '/cache'));
        $sweep = new SweepTranscodeCacheHandler(
            $storage,
            $this->createStub(TranscodeJobPortInterface::class),
            $this->createStub(TranscodeSessionPortInterface::class),
            new DiscMenuFiles($this->root . '/cache'),
            $this->createStub(DiscMenuSessionStoreInterface::class),
        );
        self::assertSame(['audio-renditions/track'], $sweep->sweep(['max_gb' => 0.0])->deletedDirectories);
        self::assertFileDoesNotExist($final);

        $this->startWorker(.1);
        $rebuilt = $cache->open('track', $this->source, AudioRenditionFormat::Mp3, 192000);
        self::assertSame($encoded, $rebuilt->isComplete() ? file_get_contents($rebuilt->path) : implode('', iterator_to_array($rebuilt->chunks(), false)));
        self::assertSame(0, $this->workerProcess->wait(), $this->workerProcess->getErrorOutput());
        self::assertSame($key, $this->first->fetchOne('SELECT rendition_key FROM audio_rendition_runtime'));
        self::assertSame(2, (int) $this->first->fetchOne('SELECT generation FROM audio_rendition_runtime'));
        self::assertSame(1, (int) $this->first->fetchOne('SELECT count(*) FROM audio_rendition_runtime'));
        self::assertSame('complete', $this->first->fetchOne('SELECT state FROM audio_rendition_runtime'));
    }

    public function testRenamedSourceWithUnchangedMetadataGetsIndependentOutputAndReusesIt(): void
    {
        $cache = $this->cache();
        $this->startWorker(.1);
        $original = $cache->open('track', $this->source, AudioRenditionFormat::Mp3, 192000);
        $encoded = $original->isComplete() ? file_get_contents($original->path) : implode('', iterator_to_array($original->chunks(), false));
        self::assertIsString($encoded);
        self::assertNotSame('', $encoded);
        self::assertSame(0, $this->workerProcess->wait(), $this->workerProcess->getErrorOutput());
        $before = $this->first->fetchAssociative('SELECT * FROM audio_rendition_runtime');
        self::assertIsArray($before);
        $modified = filemtime($this->source);
        $size = filesize($this->source);
        $renamed = $this->root . '/renamed.flac';
        self::assertTrue(rename($this->source, $renamed));
        clearstatcache();
        self::assertSame($modified, filemtime($renamed));
        self::assertSame($size, filesize($renamed));

        $this->startWorker(.1);
        $next = $cache->open('track', $renamed, AudioRenditionFormat::Mp3, 192000);
        self::assertSame($encoded, $next->isComplete() ? file_get_contents($next->path) : implode('', iterator_to_array($next->chunks(), false)));
        self::assertSame(0, $this->workerProcess->wait(), $this->workerProcess->getErrorOutput());
        $after = $this->first->fetchAssociative('SELECT * FROM audio_rendition_runtime WHERE source_path = ?', [$renamed]);
        self::assertIsArray($after);
        self::assertNotSame($before['rendition_key'], $after['rendition_key']);
        self::assertNotSame($before['output_directory'], $after['output_directory']);
        self::assertNotSame($before['final_path'], $after['final_path']);
        self::assertSame(1, (int) $before['generation']);
        self::assertSame(1, (int) $after['generation']);
        self::assertSame('complete', $before['state']);
        self::assertSame('complete', $after['state']);
        self::assertSame($encoded, file_get_contents($before['final_path']));
        self::assertSame($before, $this->first->fetchAssociative('SELECT * FROM audio_rendition_runtime WHERE rendition_key = ?', [$before['rendition_key']]));

        $cached = $cache->open('track', $renamed, AudioRenditionFormat::Mp3, 192000);
        self::assertTrue($cached->isComplete());
        self::assertSame($after['final_path'], $cached->path);
        self::assertSame($encoded, file_get_contents($cached->path));
        self::assertSame(2, (int) $this->first->fetchOne('SELECT count(*) FROM audio_rendition_runtime'));
        self::assertSame($after, $this->first->fetchAssociative('SELECT * FROM audio_rendition_runtime WHERE rendition_key = ?', [$after['rendition_key']]));
    }

    private function cache(float $startTimeoutSeconds = 3): AudioRenditionCache
    {
        $database = new PooledDatabase($this->createStub(EntityManagerInterface::class), $this->first, new EventManager(), new Swoole());

        return new AudioRenditionCache(new MediaExecutionPolicy(new DeploymentProfile()), new SegmentFileResolver($this->root . '/cache'), new AudioRenditionRuntime($this->first), new NullLogger(), new FixedAacImplementationSetting(), $database, pollIntervalSeconds: .005, startTimeoutSeconds: $startTimeoutSeconds);
    }

    private function startWorker(float $delay): void
    {
        $this->native?->close();
        $this->native = null;
        $this->native = new NativeExecutionFixture('baander.app:test', str_repeat('b', 32));
        $this->workerProcess = new Process([PHP_BINARY, dirname(__DIR__) . '/Fixtures/Media/audio-rendition-worker.php', $this->schema, (string) $delay], env: [
            'BAANDER_NATIVE_SOCKET' => $this->native->socketPath(),
            'BAANDER_WORKER_NAMESPACE' => 'baander.app:test',
            'BAANDER_WORKER_BOOT_ID' => str_repeat('b', 32),
            'BAANDER_WORKER_LEASE_EPOCH' => '1',
        ]);
        $this->workerProcess->setTimeout(8);
        $this->workerProcess->start();
    }
}
