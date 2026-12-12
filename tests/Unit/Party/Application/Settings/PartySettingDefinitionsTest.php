<?php

declare(strict_types=1);

namespace App\Tests\Unit\Party\Application\Settings;

use App\Party\Application\Settings\PartySettingDefinitions;
use App\Shared\Domain\Model\Uuid;
use App\Tests\Unit\Party\Application\PartySettings;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Before anyone changes them, parties are on within their limits, and a new user may host and
 * has party playback counted in their history. Only "May host parties" is beyond the user's reach.
 */
final class PartySettingDefinitionsTest extends TestCase
{
    public function testTheServerDefaultsLetPartiesRunWithinTheirLimits(): void
    {
        $settings = (new PartySettings())->systemSettings();

        self::assertTrue($settings->get('party.enabled'));
        self::assertSame(50, $settings->get('party.max_members'));
        self::assertSame(10, $settings->get('party.max_concurrent'));
        self::assertSame(4, $settings->get('party.max_transcode_slots'));
    }

    public function testANewUserMayHostAndHasPartyPlaybackCounted(): void
    {
        $settings = (new PartySettings())->userSettings();
        $user = Uuid::v4()->toString();

        $mayHost = $settings->setting($user, 'party.may_host');
        $counted = $settings->setting($user, 'party.count_in_history');

        self::assertTrue($mayHost->value);
        self::assertSame('default', $mayHost->source);
        self::assertTrue($counted->value);
        self::assertSame('default', $counted->source);
    }

    public function testUsersChangeWhetherPartyPlaybackCountsButNotWhetherTheyMayHost(): void
    {
        $settings = (new PartySettings())->userSettings();
        $user = Uuid::v4()->toString();

        self::assertTrue($settings->setting($user, 'party.count_in_history')->userEditable);
        self::assertFalse($settings->setting($user, 'party.may_host')->userEditable);
    }

    /** @return iterable<string, array{string, int}> each bounded limit with a value outside its bounds */
    public static function valuesOutsideTheBounds(): iterable
    {
        yield 'a party of one' => ['party.max_members', 1];
        yield 'a party larger than a party may be created' => ['party.max_members', 51];
        yield 'no parties at once' => ['party.max_concurrent', 0];
        yield 'no transcode slot per party' => ['party.max_transcode_slots', 0];
    }

    #[DataProvider('valuesOutsideTheBounds')]
    public function testALimitOutsideItsBoundsIsNotAllowed(string $key, int $value): void
    {
        $definition = (new PartySettings())->systemSettings()->definition($key);

        self::assertFalse($definition->allows($value));
    }

    public function testTheDefinitionsGroupEverySettingUnderParties(): void
    {
        $groups = [];
        foreach ((new PartySettingDefinitions())->definitions() as $definition) {
            $groups[$definition->key] = $definition->group;
        }

        self::assertSame([
            'party.enabled' => 'Parties',
            'party.max_members' => 'Parties',
            'party.max_concurrent' => 'Parties',
            'party.max_transcode_slots' => 'Parties',
            'party.count_in_history' => 'Parties',
            'party.may_host' => 'Parties',
        ], $groups);
    }
}
