<?php

declare(strict_types=1);

namespace App\Tests\Fixtures\Party;

use App\Catalog\Application\Port\VideoPortInterface;
use App\Catalog\Infrastructure\VideoService;
use App\Party\Application\DTO\PartyPlaybackGrant;
use App\Party\Application\Exception\PartyRefusedException;
use App\Party\Application\Settings\PartySettingDefinitions;
use App\Party\Infrastructure\Doctrine\PartyPlaybackGrantLookup;
use App\Shared\Application\Port\SystemSettingsPortInterface;
use App\Shared\Domain\Model\PublicId;
use App\Shared\Domain\Model\Uuid;
use App\Shared\Infrastructure\Doctrine\Platform\BaanderDriverMiddleware;
use App\Shared\Infrastructure\Doctrine\Type\CustomTypesRegistrar;
use App\Tests\Support\LockOrder\RecordedConnection;
use App\Transcode\Application\Service\PartyTranscodeSlots;
use App\Transcode\Application\Service\TranscodePlaybackControl;
use App\Transcode\Infrastructure\Doctrine\PartyTranscodeSessionStore;
use Doctrine\DBAL\Configuration;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Tools\DsnParser;
use Psr\Log\NullLogger;

require_once dirname(__DIR__, 3) . '/vendor/autoload.php';

/**
 * The admission of one member's transcode start under a party's grant, on a connection of its own:
 * the party's slot check and the record of the admitted playback in one transaction, as the start's
 * transaction makes them, with the party's slot limit fixed.
 */
final class PartySlotRace
{
    public static function connect(string $schema, string $application): Connection
    {
        $url = getenv('OUTBOX_TEST_DATABASE_URL');
        if (!is_string($url) || $url === '') {
            throw new \LogicException('OUTBOX_TEST_DATABASE_URL must name a disposable PostgreSQL database.');
        }
        CustomTypesRegistrar::register();
        $configuration = new Configuration();
        $configuration->setMiddlewares([new BaanderDriverMiddleware()]);
        $connection = RecordedConnection::open(new DsnParser(['postgresql' => 'pdo_pgsql'])->parse($url), $configuration);
        $connection->executeStatement('SET search_path TO ' . $connection->quoteIdentifier($schema) . ', public');
        $connection->executeStatement("SET lock_timeout = '10s'");
        $connection->executeQuery("SELECT set_config('application_name', ?, false)", [$application])->free();

        return $connection;
    }

    /**
     * The production slots on the connection. Admission reads neither the catalog nor the playback
     * control, so both stand uninitialized: a call into either fails loudly.
     */
    public static function slots(Connection $connection, int $limit): PartyTranscodeSlots
    {
        $settings = new class ($limit) implements SystemSettingsPortInterface {
            public function __construct(private readonly int $limit)
            {
            }

            public function get(string $key): int
            {
                return $key === PartySettingDefinitions::MAX_TRANSCODE_SLOTS ? $this->limit : throw new \LogicException($key);
            }
        };
        /** @var VideoPortInterface $videos */
        $videos = new \ReflectionClass(VideoService::class)->newInstanceWithoutConstructor();
        $control = new \ReflectionClass(TranscodePlaybackControl::class)->newInstanceWithoutConstructor();

        return new PartyTranscodeSlots(
            new PartyTranscodeSessionStore($connection),
            new PartyPlaybackGrantLookup($connection, $videos, $settings),
            $control,
            new NullLogger(),
        );
    }

    /** @return string "admitted", or "refused:" and the party refusal code */
    public static function start(Connection $connection, PartyTranscodeSlots $slots, Uuid $user, PartyPlaybackGrant $grant, Uuid $session, Uuid $job): string
    {
        try {
            $connection->transactional(static function () use ($slots, $user, $grant, $session, $job): void {
                $slots->admit($user, $session->toString(), $grant);
                $slots->record($session, $job, $grant);
            });
        } catch (PartyRefusedException $refused) {
            return 'refused:' . $refused->refusal->value;
        }

        return 'admitted';
    }
}

if (realpath($_SERVER['SCRIPT_FILENAME'] ?? '') === __FILE__) {
    [, $schema, $application, $limit, $user, $party, $partyPublicId, $item, $video, $session, $job] = array_map(strval(...), $_SERVER['argv']);
    $connection = PartySlotRace::connect($schema, $application);
    $slots = PartySlotRace::slots($connection, (int) $limit);
    fwrite(STDOUT, "ready\n");
    fflush(STDOUT);
    if (trim((string) fgets(STDIN)) !== 'go') {
        throw new \LogicException('The parent must release the child explicitly.');
    }
    $grant = new PartyPlaybackGrant(Uuid::fromString($party), PublicId::fromString($partyPublicId), Uuid::fromString($item), Uuid::fromString($video));
    fwrite(STDOUT, PartySlotRace::start($connection, $slots, Uuid::fromString($user), $grant, Uuid::fromString($session), Uuid::fromString($job)));
}
