<?php

declare(strict_types=1);

namespace App\Tests\Unit\Catalog\Application\Port;

use App\Catalog\Application\Port\QueuedArtistSyncsInterface;
use App\Shared\Application\Port\QueuedJobWorkInterface;
use App\Tests\Fixtures\Catalog\InMemoryQueuedArtistSyncs;
use App\Tests\Fixtures\Catalog\QueuedArtistSyncsContract;
use PHPUnit\Framework\TestCase;

/** The store the handlers' tests use keeps the contract of the Redis store. */
final class InMemoryQueuedArtistSyncsTest extends TestCase
{
    use QueuedArtistSyncsContract;

    private InMemoryQueuedArtistSyncs $syncs;

    protected function setUp(): void
    {
        $this->syncs = new InMemoryQueuedArtistSyncs();
    }

    private function syncs(): QueuedArtistSyncsInterface&QueuedJobWorkInterface
    {
        return $this->syncs;
    }
}
