<?php

declare(strict_types=1);

namespace App\Tests\Integration;

use App\Media\Interface\Request\CreateReceiverGrantRequest;
use App\Session\Application\DTO\PlaybackDestinationKind;
use App\Session\Application\DTO\PlaybackProtocol;
use App\Session\Application\DTO\PlaybackRejectionReason;
use App\Session\Domain\Model\Playback\PlaybackCommandType;
use App\Session\Infrastructure\Doctrine\PlaybackStore;
use App\Tests\Fixtures\Session\PlaybackPersistenceFixture;
use Doctrine\DBAL\Connection;
use PHPUnit\Framework\TestCase;
use ReflectionClass;
use ReflectionProperty;
use Symfony\Component\Validator\Constraints\Choice;

require_once dirname(__DIR__) . '/Fixtures/Session/playback-concurrent-transfer.php';

/**
 * The playback protocol has closed lists. The server refuses a word that it does not know, the web
 * client a whole snapshot that has one, and the database the row. This test fails when a word is
 * added to one of the lists and not to the others.
 */
final class PlaybackProtocolVocabularyTest extends TestCase
{
    private Connection $connection;

    protected function setUp(): void
    {
        if (!getenv('OUTBOX_TEST_DATABASE_URL')) {
            self::markTestSkipped('Requires disposable PostgreSQL.');
        }
        $this->connection = PlaybackPersistenceFixture::connect('public');
    }

    protected function tearDown(): void
    {
        if (isset($this->connection)) {
            $this->connection->close();
        }
    }

    public function testTheKindsOfMedia(): void
    {
        $grant = new ReflectionProperty(CreateReceiverGrantRequest::class, 'mediaKind')->getAttributes(Choice::class)[0]->newInstance();

        self::assertSameWords(PlaybackProtocol::MEDIA_KINDS, [
            'the check on receiver grants' => $this->checked('receiver_playback_grants_media_kind_check'),
            'the request for a receiver grant' => $grant->choices,
            'the web parser' => self::web('MEDIA_KINDS = \[(.*?)\]'),
        ]);
    }

    public function testTheCommands(): void
    {
        self::assertSameWords(PlaybackCommandType::VALUES, [
            'the check on commands' => $this->checked('playback_commands_type_check'),
            'the web parser' => self::web('commands = new Set\(\[(.*?)\]\)'),
        ]);
    }

    public function testTheCommandsThatHoldAnotherControlBack(): void
    {
        $index = (string) $this->connection->fetchOne("SELECT pg_get_indexdef('idx_playback_commands_pending_controls'::regclass)");
        $query = (string) new ReflectionClass(PlaybackStore::class)->getConstant('CONTROL_TYPES');

        self::assertSameWords([...PlaybackCommandType::CONTROLS, 'advance'], [
            'the partial index' => self::quoted($index),
            'the query that has to match it' => self::quoted($query),
        ]);
    }

    public function testTheControlsThatASessionTakesWhileNothingPlays(): void
    {
        self::assertSameWords(array_diff(PlaybackCommandType::CONTROLS, ['volume']), [
            'the check on commands' => array_diff($this->checked('chk_playback_commands_authority'), ['retained']),
        ]);
    }

    public function testTheCapabilitiesAndKindsOfADestination(): void
    {
        self::assertSameWords(PlaybackProtocol::CAPABILITIES, [
            'the web parser' => [...self::web('MEDIA_KINDS = \[(.*?)\]'), ...self::web('capabilities = new Set\(\[\.\.\.mediaKinds, (.*?)\]\)')],
        ]);
        self::assertSameWords(PlaybackDestinationKind::VALUES, ['the web parser' => self::web('destinationKinds = new Set\(\[(.*?)\]\)')]);
    }

    public function testTheReasonsForARejection(): void
    {
        $core = (string) file_get_contents(self::repository('packages/baander-client-core/src/playback/playback_adapter.cpp'));
        self::assertSame(1, preg_match('/kReasons\{(.*?)\}/s', $core, $reasons));

        self::assertSameWords(PlaybackRejectionReason::VALUES, [
            'the check on commands' => array_diff($this->checked('chk_playback_commands_rejection_reason'), ['rejected']),
            // The core sends `unknown` for a reason that is not in its list.
            'the client core' => [...self::quoted($reasons[1]), 'unknown'],
        ]);
    }

    /**
     * @param array<int, string> $words
     * @param array<string, array<int, string>> $others by where they stand
     */
    private static function assertSameWords(array $words, array $others): void
    {
        sort($words);
        foreach ($others as $place => $list) {
            sort($list);
            self::assertSame($words, $list, "The list of {$place} is another one than the server's.");
        }
    }

    /** @return list<string> the words that a check constraint names */
    private function checked(string $constraint): array
    {
        return self::quoted((string) $this->connection->fetchOne('SELECT pg_get_constraintdef(oid) FROM pg_constraint WHERE conname = ?', [$constraint]));
    }

    /** @return list<string> */
    private static function web(string $pattern): array
    {
        $parser = (string) file_get_contents(self::repository('ui/web/src/features/session/services/playback-protocol.ts'));
        self::assertSame(1, preg_match('/' . $pattern . '/s', $parser, $list), "The web parser has no list that matches {$pattern}.");

        return self::quoted($list[1]);
    }

    /** @return list<string> */
    private static function quoted(string $text): array
    {
        preg_match_all('/([\'"])([a-z_-]+)\1/', $text, $words);

        return $words[2];
    }

    private static function repository(string $path): string
    {
        return dirname(__DIR__, 2) . '/' . $path;
    }
}
