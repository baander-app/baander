<?php

declare(strict_types=1);

namespace App\Tests\Integration\Reading;

use App\Shared\Infrastructure\Doctrine\IndexedText;
use App\Tests\Fixtures\Catalog\ArtistImportIdentityRace;
use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\Query\Query;
use DoctrineMigrations\Version20270101060000;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;

/** The migration that gives the pages of issues the form in which they are searched. */
final class SearchedPagesMigrationTest extends TestCase
{
    public function testThePagesFromBeforeGetTheFormOfThoseThatComeAfter(): void
    {
        if (!getenv('OUTBOX_TEST_DATABASE_URL')) {
            self::markTestSkipped('Set OUTBOX_TEST_DATABASE_URL to a disposable PostgreSQL database.');
        }
        $texts = [
            "Caf\u{E9} cafe\u{301} og id\u{E9}er p\u{E5} \u{C6}r\u{F8}, \u{DC}bergr\u{F6}\u{DF}e i Malm\u{F6}",
            "Har\u{AD}bour\u{200B} \u{202E}o\u{FB03}ce\u{202C} \u{FEFF}\u{1E69} \u{451}\u{43B}\u{43A}\u{430} \u{3AC}\u{3BD}\u{3B8}\u{3C1}\u{3C9}\u{3C0}\u{3BF}\u{3C2}",
            "คุณอยู่ที่ไหน ราคา 100 บาท ຂໍ້ຄວາມ ភាសាខ្មែរ မြန်မာ 東京駅 서울",
            'Plain words',
        ];
        $connection = ArtistImportIdentityRace::connect('public');
        try {
            // Hides the table of the test database, so that nothing of it changes.
            $connection->executeStatement('CREATE TEMPORARY TABLE issue_page_texts (page integer, text text, searched text)');
            foreach ($texts as $page => $text) {
                $connection->insert('issue_page_texts', ['page' => $page, 'text' => $text]);
            }

            require_once dirname(__DIR__, 3) . '/migrations/Version20270101060000.php';
            $migration = new Version20270101060000($connection, new NullLogger());
            $migration->up(new Schema());
            $change = array_find($migration->getSql(), static fn (Query $query): bool => str_starts_with($query->getStatement(), 'UPDATE'));
            self::assertNotNull($change);
            $connection->executeStatement($change->getStatement(), $change->getParameters());

            $words = static fn (string $text): array => preg_split('/\s+/', $text) ?: [];
            self::assertSame(
                array_map(static fn (string $text): array => $words(IndexedText::ofAny($text)), $texts),
                array_map($words, $connection->fetchFirstColumn('SELECT searched FROM issue_page_texts ORDER BY page')),
            );
        } finally {
            $connection->close();
        }
    }
}
