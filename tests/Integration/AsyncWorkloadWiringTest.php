<?php

declare(strict_types=1);

namespace App\Tests\Integration;

use App\Catalog\Application\Message\DrainAlbumMatchesMessage;
use App\Catalog\Application\Message\DrainVideoMatchesMessage;
use App\Catalog\Application\Message\RefreshVideoMatchMessage;
use App\Download\Application\Message\ComputeOriginalChecksum;
use App\Library\Application\Message\DiscBackupObserved;
use App\Lyrics\Application\Command\FetchLyricsCommand;
use App\Transcode\Application\Command\PrepareSubtitleAsset;
use App\Shared\Infrastructure\Messaging\AsyncWorkloadCatalog;
use App\Shared\Infrastructure\Messenger\ValidatedSendersLocator;
use App\Tests\Fixtures\Messaging\FailureTransportProbe;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\Stamp\TransportNamesStamp;
use App\Catalog\Application\Message\DrainIntroAnalysisMessage;

final class AsyncWorkloadWiringTest extends KernelTestCase
{
    public function testFrameworkCompilationPreservesTheValidatedCatalogAndDecorator(): void
    {
        self::bootKernel();
        $container = self::getContainer();
        $catalog = $container->get(AsyncWorkloadCatalog::class);
        self::assertCount(31, $catalog->workloads());
        self::assertCount(29, array_filter($catalog->workloads(), static fn(array $workload): bool => $workload['default']));
        self::assertSame(['transport' => 'async', 'resource_class' => 'io', 'default' => true], $catalog->workloads()[DiscBackupObserved::class]);
        self::assertSame(['transport' => 'async', 'resource_class' => 'io', 'default' => true], $catalog->workloads()[DrainAlbumMatchesMessage::class]);
        self::assertSame(['transport' => 'async', 'resource_class' => 'io', 'default' => true], $catalog->workloads()[DrainVideoMatchesMessage::class]);
        self::assertSame(['transport' => 'async', 'resource_class' => 'io', 'default' => true], $catalog->workloads()[RefreshVideoMatchMessage::class]);
        self::assertSame(['transport' => 'async', 'resource_class' => 'cpu', 'default' => true], $catalog->workloads()[DrainIntroAnalysisMessage::class]);
        self::assertSame(['transport' => 'async', 'resource_class' => 'cpu', 'default' => true], $catalog->workloads()[PrepareSubtitleAsset::class]);
        self::assertSame(['transport' => 'async', 'resource_class' => 'io', 'default' => true], $catalog->workloads()[ComputeOriginalChecksum::class]);
        self::assertSame(['async', 'scheduler'], $catalog->receivers());
        self::assertFalse($catalog->workloads()[FetchLyricsCommand::class]['default']);
        self::assertSame('async', $catalog->workloads()[FailureTransportProbe::class]['transport']);
        $senders = $container->get('messenger.senders_locator');
        self::assertInstanceOf(ValidatedSendersLocator::class, $senders);
        $subtitleSenders = $senders->getSenders(new Envelope(new PrepareSubtitleAsset('{}'))) |> iterator_to_array(...);
        self::assertSame(['async'], array_keys($subtitleSenders));
    }

    public function testSubtitlePreparationCannotSelectTheSchedulerTransport(): void
    {
        self::bootKernel();
        $senders = self::getContainer()->get('messenger.senders_locator');
        $this->expectException(\LogicException::class);
        $senders->getSenders(new Envelope(new PrepareSubtitleAsset('{}'), [new TransportNamesStamp(['scheduler'])])) |> iterator_to_array(...);
    }

    public function testEffectiveSenderOverrideIsRejectedByTheCompiledApplication(): void
    {
        self::bootKernel();
        $senders = self::getContainer()->get('messenger.senders_locator');
        $this->expectException(\LogicException::class);
        iterator_to_array($senders->getSenders(new Envelope(new \stdClass(), [new TransportNamesStamp(['async'])])));
    }
}
