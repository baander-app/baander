<?php

declare(strict_types=1);

namespace App\Tests\Unit\Catalog\Application\Service\MusicBrainzMatch;

use App\Catalog\Application\Query\MusicBrainzMatch\MatchEvidence;
use App\Catalog\Application\Service\MusicBrainzMatch\ReleaseSearchHits;
use App\Catalog\Application\Service\MusicBrainzMatch\ReleaseTags;
use App\Metadata\Application\DTO\MusicBrainz\MusicBrainzArtistCredit;
use App\Metadata\Application\DTO\MusicBrainz\MusicBrainzLabel;
use App\Metadata\Application\DTO\MusicBrainz\MusicBrainzReleaseSummary;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class ReleaseSearchHitsTest extends TestCase
{
    /** @return iterable<string, array{ReleaseTags, list<string>, array<string, MatchEvidence>}> the files' tags, the title's list and the hits named */
    public static function names(): iterable
    {
        $title = ['Reprise Records', '9362-49433-2', 'EU'];

        yield 'the barcode before the numbers' => [new ReleaseTags(null, '093624943327', ['W2 49433']), $title, ['american' => MatchEvidence::FileBarcode]];
        yield 'an EAN that is the UPC with a zero before it' => [new ReleaseTags(null, '0093624943327'), [], ['american' => MatchEvidence::FileBarcode]];
        yield 'a barcode with spaces' => [new ReleaseTags(null, '0 93624 94332 7'), [], ['american' => MatchEvidence::FileBarcode]];
        yield 'a barcode that no hit has' => [new ReleaseTags(null, '602475920000', ['W2 49433']), $title, ['american' => MatchEvidence::FileCatalogNumber]];
        yield 'zeros and words for a barcode' => [new ReleaseTags(null, '0'), $title, ['european' => MatchEvidence::TitleCatalogNumber]];
        yield 'the files\' number before the title\'s' => [new ReleaseTags(null, null, ['w2 49433']), $title, ['american' => MatchEvidence::FileCatalogNumber]];
        yield 'one of the files\' numbers, written otherwise' => [new ReleaseTags(null, null, ['CAT-1', '9362.49433.2']), [], ['european' => MatchEvidence::FileCatalogNumber]];
        yield 'a word for a number' => [new ReleaseTags(null, null, ['none']), $title, ['european' => MatchEvidence::TitleCatalogNumber]];
        yield 'nothing' => [new ReleaseTags('6d1c3e5a-0b2f-4a7e-9c1d-3f5e7a9b1c2d'), [], []];
    }

    /**
     * @param list<string>                 $listed
     * @param array<string, MatchEvidence> $expected
     */
    #[DataProvider('names')]
    public function testTheMostExactOfWhatTheFilesAndTheTitleSayNamesTheEdition(ReleaseTags $tags, array $listed, array $expected): void
    {
        $hits = [self::hit('american', '093624943327', 'W2 49433'), self::hit('european', '', '9362-49433-2'), self::hit('unnumbered', null, 'none')];
        $named = new ReleaseSearchHits('Ten Thousand Fists', $hits, $listed)->namedEditions($tags);

        $evidence = array_column($hits, 'id') |> (static fn (array $ids): array => array_combine($ids, array_map($named->evidenceOf(...), $ids)));
        self::assertSame($expected, array_filter($evidence));
        self::assertSame(array_keys($expected), array_keys($evidence) |> (static fn (array $ids): array => array_filter($ids, $named->include(...))) |> array_values(...));
    }

    private static function hit(string $id, ?string $barcode, string $catalogNumber): MusicBrainzReleaseSummary
    {
        return new MusicBrainzReleaseSummary($id, 'Ten Thousand Fists', 100, new MusicBrainzArtistCredit([]), null, null, null, null, $barcode, [new MusicBrainzLabel(null, 'Reprise Records', $catalogNumber)], [], 14, null);
    }
}
