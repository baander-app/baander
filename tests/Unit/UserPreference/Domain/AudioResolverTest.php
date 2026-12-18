<?php

declare(strict_types=1);

namespace App\Tests\Unit\UserPreference\Domain;

use App\UserPreference\Domain\Model\AudioCandidate;
use App\UserPreference\Domain\Model\AudioChoice;
use App\UserPreference\Domain\Service\AudioResolver;
use PHPUnit\Framework\TestCase;

final class AudioResolverTest extends TestCase
{
    public function testMatchingLanguageAndCommentaryPicksMostChannels(): void
    {
        $choice = AudioChoice::track('dan', 6, false);
        $tracks = [
            new AudioCandidate('a1', 'eng', 6, false, false, 'English'),
            new AudioCandidate('a2', 'dan', 2, false, false, 'Danish stereo'),
            new AudioCandidate('a3', 'dan', 6, false, false, 'Danish 5.1'),
        ];
        $result = (new AudioResolver())->resolve($choice, $tracks);
        self::assertSame($choice, $result->remembered);
        self::assertSame('a3', $result->trackKey);
        self::assertSame('series', $result->source);
    }

    public function testMissingLanguageFallsBackToSourceDefaultWithoutChangingIntent(): void
    {
        $choice = AudioChoice::track('da', 6, false);
        $tracks = [
            new AudioCandidate('a1', 'eng', 2, false, false, 'English'),
            new AudioCandidate('a2', 'fra', 6, false, true, 'French 5.1'),
        ];
        $result = (new AudioResolver())->resolve($choice, $tracks);
        self::assertSame($choice, $result->remembered);
        self::assertSame('a2', $result->trackKey);
        self::assertSame('source', $result->source);
    }

    public function testCommentaryIsNeverPickedUnlessRequested(): void
    {
        $choice = AudioChoice::track('en', 2, false);
        $tracks = [
            new AudioCandidate('a1', 'en', 6, true, true, 'Director Commentary'),
            new AudioCandidate('a2', 'en', 2, false, false, 'English'),
        ];
        self::assertSame('a2', (new AudioResolver())->resolve($choice, $tracks)->trackKey);

        $commentary = AudioChoice::track('en', 6, true);
        self::assertSame('a1', (new AudioResolver())->resolve($commentary, $tracks)->trackKey);
        self::assertSame('a2', (new AudioResolver())->resolve(null, $tracks)->trackKey);
    }

    public function testNoChoiceUsesSourceDefaultAndKeepsStableOrder(): void
    {
        $tracks = [
            new AudioCandidate('a1', 'en', 2, false, false, 'English'),
            new AudioCandidate('a2', 'fr', 6, false, true, 'French'),
        ];
        $resolver = new AudioResolver();
        $result = $resolver->resolve(null, $tracks);
        self::assertNull($result->remembered);
        self::assertSame('a2', $result->trackKey);
        self::assertSame('source', $result->source);

        $withoutDefault = [
            new AudioCandidate('a1', 'en', 2, false, false, 'English'),
            new AudioCandidate('a2', 'en', 6, false, false, 'English 5.1'),
        ];
        self::assertSame('a1', $resolver->resolve(null, $withoutDefault)->trackKey);
    }
}
