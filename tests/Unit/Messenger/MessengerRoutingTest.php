<?php

declare(strict_types=1);

namespace App\Tests\Unit\Messenger;

use App\Catalog\Application\Command\RunIntroAnalysisInlineCommand;
use App\Catalog\Application\Message\DrainAlbumMatchesMessage;
use App\Catalog\Application\Message\DrainIntroAnalysisMessage;
use App\Catalog\Application\Message\DrainVideoMatchesMessage;
use App\Catalog\Application\Message\RefreshVideoMatchMessage;
use App\Download\Application\Message\ComputeOriginalChecksum;
use App\Lyrics\Application\Command\FetchLyricsCommand;
use App\Metadata\Application\Message\SyncArtistMessage;
use App\Metadata\Application\Message\SyncArtistsMessage;
use App\Metadata\Application\Message\SyncPeopleMessage;
use App\Notification\Application\DTO\SendPushToSubscriptionCommand;
use App\Reading\Application\Message\FindLanguagesMessage;
use App\Reading\Application\Message\RecognizePagesMessage;
use App\Recommendation\Application\Message\MeasureSongSoundsMessage;
use App\Notification\Application\DTO\SendWebhookCommand;
use App\Scheduler\Application\Command\ExecuteScheduledOccurrenceCommand;
use App\Tests\Fixtures\Messaging\FailureTransportProbe;
use App\Tests\Fixtures\Messaging\MessengerConfiguration;
use App\Transcode\Application\Command\PrepareTimelinePreview;
use App\Transcode\Application\Command\PrepareSubtitleAsset;
use PHPUnit\Framework\TestCase;

final class MessengerRoutingTest extends TestCase
{
    public function testProductionRoutesPreserveLyricsSynchronousDispatchAndSchedulerIsolation(): void
    {
        $config = MessengerConfiguration::messenger();
        self::assertCount(35, $config['routing']);
        self::assertSame('scheduler', $config['routing'][ExecuteScheduledOccurrenceCommand::class]);
        self::assertCount(34, array_filter($config['routing'], static fn(string $queue): bool => $queue === 'async'));
        self::assertSame('async', $config['routing'][DrainAlbumMatchesMessage::class]);
        self::assertSame('async', $config['routing'][DrainVideoMatchesMessage::class]);
        self::assertSame('async', $config['routing'][DrainIntroAnalysisMessage::class]);
        self::assertSame('async', $config['routing'][RunIntroAnalysisInlineCommand::class]);
        self::assertSame('async', $config['routing'][RefreshVideoMatchMessage::class]);
        self::assertSame('async', $config['routing'][SyncArtistsMessage::class]);
        self::assertSame('async', $config['routing'][SyncArtistMessage::class]);
        self::assertSame('async', $config['routing'][SyncPeopleMessage::class]);
        self::assertSame('async', $config['routing'][PrepareTimelinePreview::class]);
        self::assertSame('async', $config['routing'][PrepareSubtitleAsset::class]);
        self::assertSame('async', $config['routing'][SendPushToSubscriptionCommand::class]);
        self::assertSame('async', $config['routing'][ComputeOriginalChecksum::class]);
        self::assertArrayNotHasKey(FetchLyricsCommand::class, $config['routing']);
        self::assertArrayNotHasKey(SendWebhookCommand::class, $config['routing']);
        self::assertArrayNotHasKey(FailureTransportProbe::class, $config['routing']);
        $workloads = MessengerConfiguration::container()->getParameter('app.messenger.workloads');
        self::assertCount(37, $workloads);
        foreach ([DrainIntroAnalysisMessage::class, RunIntroAnalysisInlineCommand::class, PrepareSubtitleAsset::class, MeasureSongSoundsMessage::class, RecognizePagesMessage::class, FindLanguagesMessage::class] as $cpuWorkload) {
            self::assertSame(['transport' => 'async', 'resource_class' => 'cpu', 'default' => true], $workloads[$cpuWorkload]);
        }
        self::assertSame(['transport' => 'async', 'resource_class' => 'io', 'default' => false], $workloads[FetchLyricsCommand::class]);
        self::assertSame(['transport' => 'async', 'resource_class' => 'io', 'default' => false], $workloads[SendWebhookCommand::class]);
    }

    public function testTestEnvironmentAddsOnlyTheExplicitFailureProbe(): void
    {
        $prod = MessengerConfiguration::messenger();
        $test = MessengerConfiguration::messenger('test');
        self::assertSame([FailureTransportProbe::class => 'async'], array_diff_key($test['routing'], $prod['routing']));
        self::assertSame('in-memory://', $test['transports']['async']['dsn']);
        self::assertSame('in-memory://', $test['transports']['scheduler']['dsn']);
        self::assertSame('doctrine://default', $test['transports']['failed']['dsn']);
    }

    public function testDurableReceiversKeepTheirRetryAndRetentionPolicies(): void
    {
        $transports = MessengerConfiguration::messenger()['transports'];
        self::assertSame(['async', 'scheduler', 'failed'], array_keys($transports));
        self::assertSame('%env(MESSENGER_TRANSPORT_DSN)%', $transports['async']['dsn']);
        self::assertSame('%env(REDIS_URL)%/scheduler_occurrences/baander', $transports['scheduler']['dsn']);
        foreach (['async' => 'messages', 'scheduler' => 'scheduler_occurrences'] as $name => $stream) {
            self::assertSame($stream, $transports[$name]['options']['stream']);
            self::assertSame('%env(MESSENGER_CONSUMER_NAME)%', $transports[$name]['options']['consumer']);
            self::assertSame(0, $transports[$name]['options']['stream_max_entries']);
            self::assertTrue($transports[$name]['options']['delete_after_ack']);
            self::assertSame(['max_retries' => 3, 'delay' => 1000, 'multiplier' => 2, 'max_delay' => 60000], $transports[$name]['retry_strategy']);
        }
    }
}
