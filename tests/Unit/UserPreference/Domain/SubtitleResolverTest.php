<?php

declare(strict_types=1);

namespace App\Tests\Unit\UserPreference\Domain;

use App\UserPreference\Domain\Model\SubtitleChoice;
use App\UserPreference\Domain\Service\SubtitleResolver;
use App\UserPreference\Domain\Model\SubtitleCandidate;
use PHPUnit\Framework\TestCase;

final class SubtitleResolverTest extends TestCase
{
    public function testMissingSdhUsesOrdinaryLanguageWithoutChangingIntent(): void
    {
        $choice = SubtitleChoice::track('eng', false, true, 'English SDH');
        $resolver = new SubtitleResolver();
        $ordinary = new SubtitleCandidate('sidecar-new', 'en', false, false, false, 'English');
        $result = $resolver->resolve($choice, 'de', false, [$ordinary]);
        self::assertSame($choice, $result->remembered);
        self::assertSame('sidecar-new', $result->trackKey);
        self::assertSame('series_substitute', $result->source);
        $sdh = new SubtitleCandidate('s42', 'en', false, true, false, 'English SDH');
        self::assertSame('s42', $resolver->resolve($choice, 'de', false, [$ordinary, $sdh])->trackKey);
    }

    public function testOffAndForcedOnlyDoNotSelectAnOrdinaryTrack(): void
    {
        $resolver = new SubtitleResolver();
        $tracks = [new SubtitleCandidate('s1', 'en', false, false, true, null)];
        self::assertNull($resolver->resolve(SubtitleChoice::off(), 'en', false, $tracks)->trackKey);
        self::assertNull($resolver->resolve(null, 'en', true, $tracks)->trackKey);
    }

    public function testMissingSavedLanguageFallsBackToAccountWithoutOverwritingIt(): void
    {
        $choice = SubtitleChoice::track('fr', false, true, null);
        $track = new SubtitleCandidate('s7', 'en', false, false, false, null);
        $result = (new SubtitleResolver())->resolve($choice, 'eng', false, [$track]);
        self::assertSame('s7', $result->trackKey);
        self::assertSame('account', $result->source);
        self::assertSame($choice, $result->remembered);
    }

    public function testExactRegionalLanguageOutranksTitleAndDefault(): void
    {
        $tracks = [
            new SubtitleCandidate('s1', 'en-US', false, false, true, 'Preferred'),
            new SubtitleCandidate('s2', 'en-GB', false, false, false, 'Other'),
        ];
        $choice = SubtitleChoice::track('en-GB', false, false, 'Preferred');
        self::assertSame('s2', (new SubtitleResolver())->resolve($choice, 'source', false, $tracks)->trackKey);
    }

    public function testForcedSourceDefaultRanksDefaultBeforeStableOrder(): void
    {
        $tracks = [new SubtitleCandidate('first', 'en', true, false, false, null), new SubtitleCandidate('default', 'fr', true, false, true, null)];
        self::assertSame('default', (new SubtitleResolver())->resolve(null, 'source', true, $tracks)->trackKey);
    }

    public function testNoPreferencesPreservesSourceDefaultAndTieOrderIsStable(): void
    {
        $tracks = [new SubtitleCandidate('first', 'en', false, false, false, null), new SubtitleCandidate('default', 'fr', false, false, true, null)];
        self::assertSame('default', (new SubtitleResolver())->resolve(null, 'source', false, $tracks)->trackKey);
        self::assertSame('first', (new SubtitleResolver())->resolve(null, 'en', false, $tracks)->trackKey);
    }
}
