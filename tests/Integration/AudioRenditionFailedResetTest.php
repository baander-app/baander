<?php

declare(strict_types=1);

namespace App\Tests\Integration;

use App\Transcode\Application\DTO\AudioRenditionClaim;
use App\Transcode\Application\DTO\AudioRenditionInput;
use App\Transcode\Application\Port\AudioRenditionFormat;
use App\Transcode\Domain\ValueObject\AacImplementation;
use App\Transcode\Infrastructure\Doctrine\AudioRenditionRuntime;
use Doctrine\DBAL\Exception\DriverException;
use PHPUnit\Framework\TestCase;

final class AudioRenditionFailedResetTest extends TestCase
{
    use MediaRuntimePersistenceHarness;

    private function running(AudioRenditionRuntime $runtime, string $boot = 'a'): AudioRenditionClaim
    {
        $row = $runtime->admit(new AudioRenditionInput('baander-track', 'track-123.m4a', '/fixture/source.flac', AudioRenditionFormat::Aac, 256000, '/fixture/derived/track'));
        $claim = $runtime->claim($row->key, $this->worker($boot));
        self::assertNotNull($claim);
        $directory = $claim->runtime->generationDirectory();
        self::assertTrue($runtime->start($claim, $directory . '/audio.partial', $directory . '/audio.m4a'));
        return $claim;
    }

    private function failed(AudioRenditionRuntime $runtime, ?AacImplementation $implementation): AudioRenditionClaim
    {
        $claim = $this->running($runtime);
        self::assertTrue($runtime->fail($claim, 'the encoder failed', $implementation));
        return $claim;
    }

    private function refused(AudioRenditionRuntime $runtime): AudioRenditionClaim
    {
        $claim = $this->running($runtime);
        self::assertTrue($runtime->refuse($claim, 'the source audio codec could not be identified'));
        return $claim;
    }

    public function testFailureUnderAnotherImplementationReopensTheObservedGeneration(): void
    {
        $runtime = new AudioRenditionRuntime($this->first);
        $other = new AudioRenditionRuntime($this->second);
        $claim = $this->failed($runtime, AacImplementation::Bac);
        $key = $claim->runtime->key;
        $failed = $other->find($key);
        self::assertNotNull($failed);
        self::assertSame('failed', $failed->state);
        self::assertSame(AacImplementation::Bac, $failed->failedAacImplementation);

        self::assertTrue($other->resetFailed($key, $failed->generation, AacImplementation::Ffmpeg));
        $pending = $runtime->find($key);
        self::assertNotNull($pending);
        self::assertSame('pending', $pending->state);
        self::assertSame($failed->generation, $pending->generation);
        self::assertNull($pending->partialPath);
        self::assertNull($pending->finalPath);
        self::assertNull($pending->error);
        self::assertNull($pending->failedAacImplementation);
        self::assertFalse($pending->ownershipLive);
        self::assertSame([$key], array_map(static fn ($row): string => $row->key, $runtime->pending()));
        self::assertNull($this->second->fetchOne('SELECT claim_token FROM audio_rendition_runtime WHERE rendition_key = ?', [$key]));

        self::assertFalse($runtime->resetFailed($key, $failed->generation, AacImplementation::Ffmpeg), 'A reopened row is no longer failed.');
        self::assertFalse($runtime->renew($claim), 'The failed generation owner cannot act on the reopened row.');
        $next = $runtime->claim($key, $this->worker('b'));
        self::assertNotNull($next);
        self::assertGreaterThan($failed->generation, $next->runtime->generation);
    }

    public function testFailureUnderTheCurrentImplementationStaysFailed(): void
    {
        $runtime = new AudioRenditionRuntime($this->first);
        $claim = $this->failed($runtime, AacImplementation::Bac);
        self::assertFalse($runtime->resetFailed($claim->runtime->key, $claim->runtime->generation, AacImplementation::Bac));
        $row = $runtime->find($claim->runtime->key);
        self::assertSame('failed', $row?->state);
        self::assertSame('the encoder failed', $row->error);
        self::assertSame(AacImplementation::Bac, $row->failedAacImplementation);
    }

    public function testFailureWithoutAnImplementationStaysFailed(): void
    {
        $runtime = new AudioRenditionRuntime($this->first);
        $claim = $this->failed($runtime, null);
        foreach (AacImplementation::cases() as $current) {
            self::assertFalse($runtime->resetFailed($claim->runtime->key, $claim->runtime->generation, $current), $current->value);
        }
        $row = $runtime->find($claim->runtime->key);
        self::assertSame('failed', $row?->state);
        self::assertNull($row->failedAacImplementation);
    }

    public function testStaleGenerationDoesNotReopen(): void
    {
        $runtime = new AudioRenditionRuntime($this->first);
        $claim = $this->failed($runtime, AacImplementation::FdkAac);
        $key = $claim->runtime->key;
        self::assertFalse($runtime->resetFailed($key, $claim->runtime->generation - 1, AacImplementation::Bac));
        self::assertFalse($runtime->resetFailed($key, $claim->runtime->generation + 1, AacImplementation::Bac));
        self::assertSame('failed', $runtime->find($key)?->state);
        self::assertFalse($runtime->resetFailed('unknown-rendition', $claim->runtime->generation, AacImplementation::Bac));
    }

    public function testCompletedOutputIsNotReopenedAsAFailure(): void
    {
        $runtime = new AudioRenditionRuntime($this->first);
        $row = $runtime->admit(new AudioRenditionInput('baander-track', 'track-123.m4a', '/fixture/source.flac', AudioRenditionFormat::Aac, 256000, '/fixture/derived/track'));
        $claim = $runtime->claim($row->key, $this->worker());
        self::assertNotNull($claim);
        $directory = $claim->runtime->generationDirectory();
        self::assertTrue($runtime->start($claim, $directory . '/audio.partial', $directory . '/audio.m4a'));
        self::assertTrue($runtime->complete($claim));
        self::assertFalse($runtime->resetFailed($row->key, $claim->runtime->generation, AacImplementation::Ffmpeg));
        self::assertSame('complete', $runtime->find($row->key)?->state);
    }

    public function testTheCatalogRejectsAnImplementationOutsideAFailureOrTheKnownValues(): void
    {
        $runtime = new AudioRenditionRuntime($this->first);
        $claim = $this->failed($runtime, AacImplementation::Bac);
        foreach ([
            "UPDATE audio_rendition_runtime SET failed_aac_implementation = 'libfdk_aac'",
            "UPDATE audio_rendition_runtime SET state = 'pending'",
        ] as $statement) {
            try {
                $this->second->executeStatement($statement);
                self::fail($statement . ' was accepted.');
            } catch (DriverException $error) {
                self::assertSame('23514', $error->getSQLState(), $statement);
                self::assertStringContainsString('chk_audio_rendition_runtime_failed_aac_implementation', $error->getMessage());
            }
        }
        self::assertSame(AacImplementation::Bac, $runtime->find($claim->runtime->key)?->failedAacImplementation);
    }

    public function testARefusalIsStoredAsARetryableFailureWithoutAnImplementation(): void
    {
        $runtime = new AudioRenditionRuntime($this->first);
        $claim = $this->refused($runtime);
        $row = new AudioRenditionRuntime($this->second)->find($claim->runtime->key);
        self::assertNotNull($row);
        self::assertSame('failed', $row->state);
        self::assertSame('the source audio codec could not be identified', $row->error);
        self::assertNull($row->failedAacImplementation);
        self::assertTrue($row->failureRetryable);
        self::assertSame($claim->runtime->generation, $row->generation);
        self::assertSame([], $runtime->pending(), 'Only a request reopens a refusal; the worker scan does not.');
        self::assertNull($runtime->claim($claim->runtime->key, $this->worker('b')));
        self::assertFalse($runtime->refuse($claim, 'refused twice'), 'A refusal ends the claim.');
    }

    public function testAStaleClaimCannotRefuse(): void
    {
        $runtime = new AudioRenditionRuntime($this->first);
        $old = $this->running($runtime);
        $this->first->executeStatement("UPDATE audio_rendition_runtime SET lease_expires_at = clock_timestamp() - interval '1 second'");
        $new = $runtime->claim($old->runtime->key, $this->worker('b'));
        self::assertNotNull($new);
        self::assertFalse($runtime->refuse($old, 'stale refusal'));
        $row = $runtime->find($old->runtime->key);
        self::assertSame('pending', $row?->state);
        self::assertNull($row->error);
        self::assertFalse($row->failureRetryable);
        self::assertSame($new->runtime->generation, $row->generation);
    }

    public function testARefusalReopensOnlyAtItsObservedGeneration(): void
    {
        $runtime = new AudioRenditionRuntime($this->first);
        $other = new AudioRenditionRuntime($this->second);
        $claim = $this->refused($runtime);
        $key = $claim->runtime->key;
        $generation = $claim->runtime->generation;
        self::assertFalse($runtime->resetRefused($key, $generation - 1));
        self::assertFalse($runtime->resetRefused($key, $generation + 1));
        self::assertFalse($runtime->resetRefused('unknown-rendition', $generation));
        self::assertSame('failed', $runtime->find($key)?->state);

        self::assertTrue($other->resetRefused($key, $generation));
        $pending = $runtime->find($key);
        self::assertSame('pending', $pending->state);
        self::assertSame($generation, $pending->generation);
        self::assertNull($pending->partialPath);
        self::assertNull($pending->finalPath);
        self::assertNull($pending->error);
        self::assertNull($pending->failedAacImplementation);
        self::assertFalse($pending->failureRetryable);
        self::assertFalse($pending->ownershipLive);
        self::assertSame([$key], array_map(static fn ($row): string => $row->key, $runtime->pending()));
        self::assertFalse($runtime->resetRefused($key, $generation), 'Of two requests that found one refusal, only the first reopens it.');
        self::assertFalse($runtime->renew($claim), 'The refused generation owner cannot act on the reopened row.');

        $next = $runtime->claim($key, $this->worker('b'));
        self::assertNotNull($next);
        self::assertGreaterThan($generation, $next->runtime->generation);
        $directory = $next->runtime->generationDirectory();
        self::assertTrue($runtime->start($next, $directory . '/audio.partial', $directory . '/audio.m4a'));
        self::assertTrue($runtime->refuse($next, 'refused again'));
        self::assertFalse($runtime->resetRefused($key, $generation), 'A refusal by a later attempt carries a later generation.');
        self::assertSame('refused again', $runtime->find($key)->error);
        self::assertTrue($runtime->resetRefused($key, $next->runtime->generation));
    }

    public function testAFailureWithoutTheRetryableMarkIsNotReopenedAsARefusal(): void
    {
        foreach ([AacImplementation::Bac, null] as $implementation) {
            $runtime = new AudioRenditionRuntime($this->first);
            $claim = $this->failed($runtime, $implementation);
            self::assertFalse($runtime->find($claim->runtime->key)?->failureRetryable);
            self::assertFalse($runtime->resetRefused($claim->runtime->key, $claim->runtime->generation), $implementation === null ? 'none' : $implementation->value);
            self::assertSame('failed', $runtime->find($claim->runtime->key)->state);
            $this->first->executeStatement('DELETE FROM audio_rendition_runtime');
        }
    }

    public function testASettingChangeDoesNotReopenARefusal(): void
    {
        $runtime = new AudioRenditionRuntime($this->first);
        $claim = $this->refused($runtime);
        foreach (AacImplementation::cases() as $current) {
            self::assertFalse($runtime->resetFailed($claim->runtime->key, $claim->runtime->generation, $current), $current->value);
        }
        self::assertTrue($runtime->find($claim->runtime->key)?->failureRetryable);
    }

    public function testTheCatalogAllowsTheRetryableMarkOnlyOnAFailureWithoutAnImplementation(): void
    {
        $runtime = new AudioRenditionRuntime($this->first);
        $this->running($runtime);
        $this->assertRejectedByTheRetryableCheck('UPDATE audio_rendition_runtime SET failure_retryable = true');
        $this->first->executeStatement('DELETE FROM audio_rendition_runtime');

        $this->failed($runtime, AacImplementation::Bac);
        $this->assertRejectedByTheRetryableCheck('UPDATE audio_rendition_runtime SET failure_retryable = true');
        $this->first->executeStatement('DELETE FROM audio_rendition_runtime');

        $refused = $this->refused($runtime);
        foreach ([
            "UPDATE audio_rendition_runtime SET failed_aac_implementation = 'bac'",
            "UPDATE audio_rendition_runtime SET state = 'pending'",
            "UPDATE audio_rendition_runtime SET state = 'complete'",
        ] as $statement) {
            $this->assertRejectedByTheRetryableCheck($statement);
        }
        self::assertTrue($runtime->find($refused->runtime->key)?->failureRetryable);
    }

    private function assertRejectedByTheRetryableCheck(string $statement): void
    {
        try {
            $this->second->executeStatement($statement);
            self::fail($statement . ' was accepted.');
        } catch (DriverException $error) {
            self::assertSame('23514', $error->getSQLState(), $statement);
            self::assertStringContainsString('chk_audio_rendition_runtime_failure_retryable', $error->getMessage(), $statement);
        }
    }
}
