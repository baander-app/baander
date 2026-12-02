<?php

declare(strict_types=1);

namespace App\Tests\Unit\Transcode;

use App\Shared\Application\Port\SleeperInterface;
use App\Shared\Domain\Model\Uuid;
use App\Transcode\Application\DTO\DesiredTranscodeState;
use App\Transcode\Application\DTO\TranscodeRuntimeSnapshot;
use App\Transcode\Application\Port\TranscodeExecutionOwnershipPort;
use App\Transcode\Application\Service\TranscodeStartupWait;
use App\Transcode\Domain\ValueObject\AudioProfile;
use Doctrine\DBAL\Connection;

/**
 * For tests of start paths whose media workers accept at once: every session the fixture's
 * `transcode_runtime_state` table names for a job counts as accepted.
 */
trait AcceptingTranscodeStartup
{
    private function acceptingStartup(?Connection $runtimes = null): TranscodeStartupWait
    {
        $ownership = $this->createStub(TranscodeExecutionOwnershipPort::class);
        $ownership->method('find')->willReturnCallback(static function (Uuid $job) use ($runtimes): ?TranscodeRuntimeSnapshot {
            $row = $runtimes?->fetchAssociative('SELECT session_id, request_id FROM transcode_runtime_state WHERE job_id = ?', [$job->toString()]);

            return is_array($row)
                ? new TranscodeRuntimeSnapshot($job, Uuid::fromString($row['session_id']), $row['request_id'], new DesiredTranscodeState(AudioProfile::streamingStereo()), 1, 1, 1, 'accepted', null, null, true)
                : null;
        });

        return new TranscodeStartupWait($ownership, $this->createStub(SleeperInterface::class));
    }
}
