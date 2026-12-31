<?php

declare(strict_types=1);

namespace App\Tests\Unit\Transcode\Interface\Console;

use App\Transcode\Application\DTO\PagePictureCacheUsage;
use App\Transcode\Application\DTO\PreparedBookCacheUsage;
use App\Transcode\Application\Port\PagePictureCacheInterface;
use App\Transcode\Application\Port\PreparedBookCacheInterface;
use App\Transcode\Interface\Console\PagePictureCacheCommand;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\CommandTester;

final class PagePictureCacheCommandTest extends TestCase
{
    public function testItShowsWhatPicturesAndBooksTakeAndDeletesNothing(): void
    {
        $cache = $this->createMock(PagePictureCacheInterface::class);
        $cache->method('usage')->willReturn(new PagePictureCacheUsage(312, 160 * 1024 ** 2, 5 * 1024 ** 3));
        $cache->expects(self::never())->method('clear');
        $books = $this->createMock(PreparedBookCacheInterface::class);
        $books->method('usage')->willReturn(new PreparedBookCacheUsage(1, 3 * 1024 ** 2, 2 * 1024 ** 3));
        $books->expects(self::never())->method('clear');
        $command = new CommandTester(new PagePictureCacheCommand($cache, $books));

        self::assertSame(Command::SUCCESS, $command->execute([]));
        self::assertSame(
            "The cache holds 312 pages with 160.0 MiB of at most 5 GiB.\nThe cache holds 1 book with 3.0 MiB of at most 2 GiB.\n",
            $command->getDisplay(),
        );
    }

    public function testClearSaysWhatWasDeleted(): void
    {
        $cache = $this->createMock(PagePictureCacheInterface::class);
        $cache->expects(self::once())->method('clear')->willReturn(new PagePictureCacheUsage(1, 512 * 1024, 5 * 1024 ** 3));
        $books = $this->createMock(PreparedBookCacheInterface::class);
        $books->expects(self::once())->method('clear')->willReturn(new PreparedBookCacheUsage(12, 1024 ** 2, 5 * 1024 ** 3));
        $command = new CommandTester(new PagePictureCacheCommand($cache, $books));

        self::assertSame(Command::SUCCESS, $command->execute(['--clear' => true]));
        self::assertStringContainsString('Deleted 1 page with 0.5 MiB and 12 books with 1.0 MiB.', $command->getDisplay());
    }
}
