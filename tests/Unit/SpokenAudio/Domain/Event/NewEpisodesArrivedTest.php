<?php

declare(strict_types=1);

namespace App\Tests\Unit\SpokenAudio\Domain\Event;

use App\Shared\Domain\Model\PublicId;
use App\Shared\Domain\Model\Uuid;
use App\SpokenAudio\Domain\Event\NewEpisodesArrived;
use DateTimeImmutable;
use MessageFormatter;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Yaml\Yaml;

final class NewEpisodesArrivedTest extends TestCase
{
    public function testItComesBackFromTheOutboxAsItWas(): void
    {
        $event = new NewEpisodesArrived(Uuid::v7(), new PublicId(), 'Havnesnak', new PublicId(), 'Broen & tågen', 3, new DateTimeImmutable('2027-01-01T06:00:00+00:00'));

        $payload = json_decode(json_encode($event->toPayload(), JSON_THROW_ON_ERROR), true, flags: JSON_THROW_ON_ERROR);

        self::assertEquals($event, NewEpisodesArrived::fromPayload($payload));
        self::assertSame('podcast.new_episodes', $event->eventName());
    }

    /** Thai has one form for every number. */
    #[TestWith(['en', '3 new episodes, the newest: Broen'])]
    #[TestWith(['da', '3 nye afsnit, det nyeste: Broen'])]
    #[TestWith(['th', 'ตอนใหม่ 3 ตอน ตอนล่าสุด: Broen'])]
    public function testOneEpisodeIsNamedAloneInEveryLanguage(string $language, string $several): void
    {
        $texts = Yaml::parseFile(dirname(__DIR__, 5) . "/translations/notification+intl-icu.{$language}.yaml")['podcast']['new_episodes'];
        $say = static fn (string $text, array $parameters): string|false => MessageFormatter::formatMessage($language, $text, $parameters);

        self::assertSame('Havnesnak', $say($texts['title'], ['show' => 'Havnesnak']));
        self::assertSame('Broen', $say($texts['body'], ['episode' => 'Broen', 'count' => 1]));
        self::assertSame($several, $say($texts['body'], ['episode' => 'Broen', 'count' => 3]));
    }
}
