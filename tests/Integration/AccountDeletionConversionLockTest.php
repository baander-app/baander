<?php

declare(strict_types=1);

namespace App\Tests\Integration;

use App\Tests\Fixtures\Party\PartyRaceChild;
use App\Tests\Fixtures\Party\RacesAccountDeletion;
use App\Tests\Support\FixtureTables;
use App\Transcode\Application\DTO\AudioRenditionInput;
use App\Transcode\Application\Port\AudioRenditionFormat;
use App\Transcode\Infrastructure\Doctrine\AudioRenditionRuntime;
use PHPUnit\Framework\TestCase;

/**
 * The deletion of an account and a new conversion of the same member both change the member's conversions.
 * They lock the member first, so that one of them waits while it holds none of the conversions.
 */
final class AccountDeletionConversionLockTest extends TestCase
{
    use RacesAccountDeletion {
        setUp as private setUpRace;
    }

    protected function setUp(): void
    {
        $this->setUpRace();
        FixtureTables::copy($this->observer, ['audio_rendition_runtime']);
        $this->observer->executeStatement(
            'ALTER TABLE audio_rendition_runtime ADD CONSTRAINT fk_audio_rendition_runtime_requester_user_id FOREIGN KEY (requester_user_id) REFERENCES users (id) ON DELETE SET NULL',
        );
    }

    public function testADeletionThatMeetsANewConversionThatTakesThePlaceOfAnother(): void
    {
        $member = $this->user('Member');
        $conversions = new AudioRenditionRuntime($this->writer);
        foreach (['left', 'waited for'] as $track) {
            self::assertTrue($conversions->enqueue(self::conversion($track), $member['id']));
        }
        $this->writer->executeStatement("UPDATE audio_rendition_runtime SET requested_at = clock_timestamp() - interval '1 minute' WHERE track_key = 'left'");
        // The new conversion has removed the one that was left when it meets a row of the same key, which is not committed.
        $this->gate->beginTransaction();
        new AudioRenditionRuntime($this->gate)->admit(self::conversion('new'));
        $request = PartyRaceChild::start('../Transcode/conversion-queue.php', 'conversion_queue_', $this->schema, $member['id']->toString(), 'new');
        $this->children[] = $request;
        $this->awaitWait($request);

        $deletion = $this->start('delete', $member['email']);

        self::assertSame('users ' . $member['id']->toString(), $this->awaitWait($deletion), 'It waits before it holds a conversion.');
        $this->gate->rollBack();
        self::assertSame(['done' => true], $this->finish($request));
        self::assertSame(['done' => true], $this->finish($deletion));
        self::assertSame(
            [['new', null], ['waited for', null]],
            $this->observer->fetchAllNumeric('SELECT track_key, requester_user_id FROM audio_rendition_runtime ORDER BY track_key'),
        );
    }

    public static function conversion(string $track): AudioRenditionInput
    {
        return new AudioRenditionInput($track, 'part.opus', '/media/part.wma', AudioRenditionFormat::Opus, 128_000, '/media/derived/' . $track, lengthMs: 3_600_000);
    }
}
