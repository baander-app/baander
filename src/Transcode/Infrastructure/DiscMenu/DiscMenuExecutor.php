<?php

declare(strict_types=1);

namespace App\Transcode\Infrastructure\DiscMenu;

use App\Catalog\Application\Port\DiscTitleSource;
use App\Catalog\Application\Port\DiscTitleVideoLookupInterface;
use App\Library\Application\Port\LibraryReadScopeProviderInterface;
use App\Shared\Domain\ValueObject\DiscFormat;
use App\Shared\Infrastructure\Worker\NativeExecutionException;
use App\Transcode\Application\DTO\DiscMenu\DiscMenuSessionClaim;
use App\Transcode\Application\DTO\DiscMenu\DiscMenuState;
use App\Transcode\Application\DTO\DiscMenu\DiscMenuStatus;
use App\Transcode\Application\DTO\MediaOperation;
use App\Transcode\Application\Exception\MediaEncodingProhibitedException;
use App\Transcode\Application\Port\DiscMenuFilesInterface;
use App\Transcode\Application\Port\DiscMenuSessionStoreInterface;
use App\Transcode\Application\Service\MediaExecutionPolicy;
use Closure;
use Psr\Log\LoggerInterface;
use Throwable;

/**
 * Runs one claimed disc menu session in the media job: it authorizes and resolves the backup
 * again, starts the confined runtime and records how the session ended; the session checks the
 * owner's library access again at each lease renewal. Every failure of the session itself ends
 * it as failed, so the job exits normally; only an uncertain native execution outcome or a
 * failing session store escapes to the worker.
 */
final readonly class DiscMenuExecutor
{
    /** @param list<string> $runtimeCommand */
    public function __construct(
        private DiscMenuSessionStoreInterface $sessions,
        private DiscMenuFilesInterface $files,
        private DiscTitleVideoLookupInterface $titles,
        private LibraryReadScopeProviderInterface $scopes,
        private MediaExecutionPolicy $executionPolicy,
        private DiscMenuPresentationEncoderInterface $encoder,
        private LoggerInterface $logger,
        private array $runtimeCommand = [DiscMenuRuntimeProcess::EXECUTABLE],
        private string $eventStream = 'php://fd/3',
        private int $scratchLimitBytes = DiscMenuSessionRun::SCRATCH_LIMIT_BYTES,
        private int $replacedFileWindowNanoseconds = DiscMenuSessionRun::REPLACED_FILE_WINDOW_NANOSECONDS,
        private int $replacedFileCeiling = DiscMenuSessionRun::REPLACED_FILE_CEILING,
        private int $directoryLimitBytes = DiscMenuSessionRun::DIRECTORY_LIMIT_BYTES,
        private int $threadCeiling = DiscMenuSessionRun::THREAD_CEILING,
    ) {
    }

    /**
     * @param callable(): bool          $stopRequested
     * @param DiscMenuSlotInterface|null $slot the media worker's slot channel; without one the session keeps its slot
     */
    public function run(DiscMenuSessionClaim $claim, callable $stopRequested, ?DiscMenuSlotInterface $slot = null): void
    {
        $runtime = null;
        $events = @fopen($this->eventStream, 'a');
        try {
            $this->executionPolicy->assertAllowed(MediaOperation::VideoEncode);
            $source = $this->resolve($claim);
            // A worker that died during an earlier claim left its captures here, and the new
            // runtime numbers its cells from one again.
            $this->files->remove($claim->sessionId);
            $this->files->directory($claim->sessionId);
            $scratch = $source->format === DiscFormat::Bluray ? $this->files->scratchDirectory($claim->sessionId) : null;
            $runtime = DiscMenuRuntimeProcess::start(
                $this->runtimeCommand,
                $source->libraryRoot,
                $source->backupRelativePath,
                $source->format,
                $scratch,
            );
            $run = new DiscMenuSessionRun(
                $claim,
                $source,
                $runtime,
                $this->sessions,
                $this->files,
                $this->titles,
                $this->scopes,
                $this->encoder,
                self::eventWriter($events),
                $stopRequested(...),
                $slot ?? new KeptDiscMenuSlot(),
                $scratch,
                $this->scratchLimitBytes,
                $this->replacedFileWindowNanoseconds,
                $this->replacedFileCeiling,
                $this->directoryLimitBytes,
                $this->threadCeiling,
            );
            $run->execute();
            // A failure does not get here: its record already holds the runtime's error output.
            if ($run->showedNothingOnBdj()) {
                $this->logger->warning('Disc menu session of a BD-J disc ended without showing a menu or a title', [
                    'session' => $claim->sessionId->toString(),
                    'runtimeErrors' => DiscMenuRuntimeProcess::loggable($runtime->errorTail()),
                ]);
                $this->logErrorOutput($claim, $runtime);
            }
        } catch (MediaEncodingProhibitedException $refusal) {
            $this->fail($claim, 'This server does not encode video, which disc menus need.', $refusal->getMessage(), $runtime);
        } catch (DiscMenuFailure $failure) {
            $this->fail($claim, $failure->getMessage(), $failure->diagnostics, $runtime);
        } catch (NativeExecutionException $error) {
            if ($error->uncertain) {
                throw $error;
            }
            $this->fail($claim, 'A disc menu video could not be prepared.', $error->getMessage(), $runtime);
        } catch (Throwable $error) {
            $this->fail($claim, 'The disc menu failed.', $error::class . ': ' . $error->getMessage(), $runtime);
        } finally {
            $runtime?->stop();
            $this->removeFiles($claim);
            if (is_resource($events)) {
                fclose($events);
            }
        }
    }

    /**
     * The session's outcome is recorded by now. Files that stay, such as a tree the disc left
     * that cannot be removed, must not end the media job: the cache sweep tries them again.
     */
    private function removeFiles(DiscMenuSessionClaim $claim): void
    {
        try {
            $this->files->remove($claim->sessionId);
        } catch (Throwable $error) {
            $this->logger->error('The files of a disc menu session could not be removed', [
                'session' => $claim->sessionId->toString(),
                'exception' => $error::class,
                'reason' => $error->getMessage(),
            ]);
        }
    }

    /** The backup again, as the worker sees it now: still bound and still in a library the owner may read. */
    private function resolve(DiscMenuSessionClaim $claim): DiscTitleSource
    {
        $source = $this->titles->discSourceForVideo($claim->videoPublicId);
        if ($source === null || !$this->scopes->forUser($claim->ownerId)->allows($source->libraryId)) {
            throw new DiscMenuFailure('This disc is not available.');
        }

        return $source;
    }

    private function fail(DiscMenuSessionClaim $claim, string $message, string $diagnostics, ?DiscMenuRuntimeProcess $runtime): void
    {
        $this->logger->warning('Disc menu session failed: {message}', [
            'message' => $message,
            'session' => $claim->sessionId->toString(),
            'diagnostics' => DiscMenuRuntimeProcess::loggable($diagnostics),
            'runtimeErrors' => DiscMenuRuntimeProcess::loggable($runtime?->errorTail() ?? ''),
        ]);
        if ($runtime !== null) {
            $this->logErrorOutput($claim, $runtime);
        }
        $this->sessions->finish($claim, DiscMenuStatus::Failed, new DiscMenuState(error: $message));
    }

    /**
     * The whole error output the runtime kept, which a disc can fill with any text: a warning
     * holds its newest bytes, and only debug holds it all.
     */
    private function logErrorOutput(DiscMenuSessionClaim $claim, DiscMenuRuntimeProcess $runtime): void
    {
        $output = $runtime->errorTail();
        if (strlen($output) > DiscMenuRuntimeProcess::LOGGED_TEXT_BYTES) {
            $this->logger->debug('Disc menu runtime error output', [
                'session' => $claim->sessionId->toString(),
                'runtimeErrors' => DiscMenuRuntimeProcess::loggable($output, null),
            ]);
        }
    }

    /**
     * Structured worker events on the job's diagnostic descriptor, one JSON object per line.
     *
     * @param resource|false $events
     *
     * @return Closure(array<string, mixed>): void
     */
    private static function eventWriter($events): Closure
    {
        return static function (array $event) use ($events): void {
            if (is_resource($events)) {
                fwrite($events, json_encode($event, JSON_THROW_ON_ERROR | JSON_INVALID_UTF8_SUBSTITUTE) . "\n");
            }
        };
    }
}
