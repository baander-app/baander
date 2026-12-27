<?php

declare(strict_types=1);

namespace Baander\DevWebsite\Tests;

use Baander\DevWebsite\Assets\Screenshots;
use Baander\DevWebsite\Tests\Fixtures\RecordedPictures;
use Closure;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class ScreenshotsTest extends TestCase
{
    private const string DIRECTORY = 'ui/site/assets/screenshots/';
    private string $root;
    private RecordedPictures $pictures;

    protected function setUp(): void
    {
        $this->root = sys_get_temp_dir() . '/baander-screenshots-' . bin2hex(random_bytes(6));
        $this->pictures = new RecordedPictures($this->root);
    }

    protected function tearDown(): void
    {
        $files = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($this->root, \FilesystemIterator::SKIP_DOTS), \RecursiveIteratorIterator::CHILD_FIRST);
        foreach ($files as $file) {
            $file->isDir() ? rmdir($file->getPathname()) : unlink($file->getPathname());
        }
        rmdir($this->root);
    }

    public function testAPictureIsPublishedInTwoWidthsAndBothAppearancesAtHalfItsPixels(): void
    {
        $this->pictures->picture('music');
        $this->pictures->record(['music' => RecordedPictures::files('music')]);

        $file = fn(string $large, string $half): array => [
            'src' => $this->pictures->address($large),
            'srcset' => $this->pictures->address($half) . ' 4w, ' . $this->pictures->address($large) . ' 8w',
            'width' => 4,
            'height' => 2,
        ];
        self::assertSame(['music' => [
            'full' => ['dark' => $file('music.webp', 'music-half.webp'), 'light' => $file('music-light.webp', 'music-light-half.webp')],
            'tablet' => null,
            'phone' => null,
        ]], $this->screenshots()->published());
    }

    public function testTheSrcsetNamesTheWidthInPixelsOfEachFile(): void
    {
        $this->pictures->write('window.webp', 2272, 1420);
        $this->pictures->write('window-half.webp', 1136, 710);
        $this->pictures->record(['window' => ['window.webp', 'window-half.webp']]);

        self::assertSame([], $this->screenshots()->allProblems());
        ['srcset' => $srcset, 'width' => $width, 'height' => $height] = $this->screenshots()->published()['window']['full']['dark'];
        self::assertSame($this->pictures->address('window-half.webp') . ' 1136w, ' . $this->pictures->address('window.webp') . ' 2272w', $srcset);
        self::assertSame([1136, 710], [$width, $height]);
    }

    public function testACropIsPublishedInOneWidthWithItsOwnShape(): void
    {
        $this->pictures->picture('music');
        $crops = ['music-tablet.webp' => [6, 4], 'music-tablet-light.webp' => [6, 4], 'music-phone.webp' => [2, 4], 'music-phone-light.webp' => [2, 4]];
        foreach ($crops as $file => [$width, $height]) {
            $this->pictures->write($file, $width, $height);
        }
        $this->pictures->record(['music' => [...RecordedPictures::files('music'), ...array_keys($crops)]]);

        self::assertSame([], $this->screenshots()->allProblems());
        ['tablet' => $tablet, 'phone' => $phone] = $this->screenshots()->published()['music'];
        self::assertSame(
            ['src' => $this->pictures->address('music-tablet.webp'), 'srcset' => $this->pictures->address('music-tablet.webp') . ' 6w', 'width' => 3, 'height' => 2],
            $tablet['dark'] ?? null,
        );
        self::assertSame(
            ['src' => $this->pictures->address('music-phone-light.webp'), 'srcset' => $this->pictures->address('music-phone-light.webp') . ' 2w', 'width' => 1, 'height' => 2],
            $phone['light'] ?? null,
        );
    }

    public function testAPictureOfOneAppearanceHasNoLightFile(): void
    {
        $this->pictures->picture('television', light: false);
        $this->pictures->write('television-phone.webp', 2, 4);
        $this->pictures->record(['television' => [...RecordedPictures::files('television', light: false), 'television-phone.webp']]);

        self::assertSame([], $this->screenshots()->allProblems());
        ['full' => $full, 'phone' => $phone] = $this->screenshots()->published()['television'];
        self::assertSame($this->pictures->address('television.webp'), $full['dark']['src']);
        self::assertNull($full['light']);
        self::assertNull($phone['light'] ?? null);
    }

    public function testEveryFileIsCopiedToItsAddressWhichChangesWithItsBytes(): void
    {
        $this->pictures->picture('music');
        $this->pictures->picture('television', light: false);
        $files = [...RecordedPictures::files('music'), ...RecordedPictures::files('television', light: false)];
        $record = ['music' => RecordedPictures::files('music'), 'television' => RecordedPictures::files('television', light: false)];
        $this->pictures->record($record);
        $this->screenshots()->publish($this->root . '/staging');

        $published = glob($this->root . '/staging/assets/site/screenshots/*') ?: [];
        self::assertEqualsCanonicalizing(array_map(fn(string $file): string => $this->root . '/staging' . $this->pictures->address($file), $files), $published);
        foreach ($files as $file) {
            self::assertFileEquals($this->pictures->path($file), $this->root . '/staging' . $this->pictures->address($file));
        }

        $before = $this->screenshots()->published()['music']['full']['dark'];
        $this->pictures->pad('music-half.webp', 1);
        $this->pictures->record($record);
        $after = $this->screenshots()->published()['music']['full']['dark'];
        self::assertSame($before['src'], $after['src']);
        self::assertNotSame($before['srcset'], $after['srcset']);
    }

    /** @return iterable<string, array{Closure(RecordedPictures): mixed, string}> what happens to a file after its picture was recorded */
    public static function changedFiles(): iterable
    {
        yield 'removed' => [static fn(RecordedPictures $pictures): bool => unlink($pictures->path('music-half.webp')), 'music-half.webp does not exist'];
        yield 'dark file edited' => [static fn(RecordedPictures $pictures) => $pictures->pad('music.webp', 1), 'music.webp is not the file recorded in ui/site/features/captures.json'];
        yield 'light file edited' => [static fn(RecordedPictures $pictures) => $pictures->pad('music-light-half.webp', 1), 'music-light-half.webp is not the file recorded in ui/site/features/captures.json'];
    }

    /** @param Closure(RecordedPictures): mixed $change */
    #[DataProvider('changedFiles')]
    public function testAFileThatIsNotTheRecordedOneIsNamed(Closure $change, string $problem): void
    {
        $this->pictures->picture('music');
        $this->pictures->record(['music' => RecordedPictures::files('music')]);
        self::assertSame([], $this->screenshots()->problems('music'));

        $change($this->pictures);
        self::assertSame(['picture "music" cannot be shown: ' . self::DIRECTORY . $problem], $this->screenshots()->problems('music'));
    }

    public function testAFileMustBeAPictureWithinTheSizeCeiling(): void
    {
        $this->pictures->picture('music');
        $size = (int) filesize($this->pictures->path('music.webp'));
        $this->pictures->pad('music.webp', 500_000 - $size);
        $this->pictures->record(['music' => RecordedPictures::files('music')]);
        self::assertSame([], $this->screenshots()->problems('music'));

        $this->pictures->pad('music.webp', 1);
        file_put_contents($this->pictures->path('music-light.webp'), 'not a picture');
        $this->pictures->record(['music' => RecordedPictures::files('music')]);
        self::assertSame([
            'picture "music" cannot be shown: ' . self::DIRECTORY . 'music.webp is 500001 bytes; a picture file has at most 500000',
            'picture "music" cannot be shown: ' . self::DIRECTORY . 'music-light.webp is not a picture',
        ], $this->screenshots()->problems('music'));
    }

    /** @return iterable<string, array{list<string>, list<string>}> the files recorded for a picture and what is wrong with them */
    public static function incompletePictures(): iterable
    {
        yield 'no half-width file' => [['music.webp', 'music-light.webp', 'music-light-half.webp'], ['has no file music-half.webp']];
        yield 'a light file without its half width' => [['music.webp', 'music-half.webp', 'music-light.webp'], ['has no file music-light-half.webp']];
        yield 'a crop in one appearance of two' => [[...RecordedPictures::files('music'), 'music-phone.webp'], ['has no file music-phone-light.webp']];
        yield 'a light crop of a dark picture' => [
            ['music.webp', 'music-half.webp', 'music-tablet.webp', 'music-tablet-light.webp'],
            ['has no file music-light.webp', 'has no file music-light-half.webp'],
        ];
        yield 'a file of another picture' => [
            [...RecordedPictures::files('music'), 'player.webp'],
            ['records player.webp, which is no name for one of its files'],
        ];
        yield 'no files' => [[], ['has no file music.webp', 'has no file music-half.webp']];
    }

    /**
     * @param list<string> $files
     * @param list<string> $problems
     */
    #[DataProvider('incompletePictures')]
    public function testAPictureNeedsEveryFileOfTheAppearancesItHas(array $files, array $problems): void
    {
        foreach ($files as $file) {
            $this->pictures->write($file, 8, 4);
        }
        $this->pictures->record(['music' => $files]);
        self::assertSame(array_map(static fn(string $problem): string => 'picture "music" ' . $problem, $problems), $this->screenshots()->problems('music'));
    }

    /** @return iterable<string, array{array<string, array{int, int}>, list<string>}> files whose size differs from a sound picture's and what is wrong with them */
    public static function mismatchedSizes(): iterable
    {
        yield 'appearances of two sizes' => [['music-light.webp' => [6, 4]], ['has two sizes: music.webp is 8 × 4 and music-light.webp is 6 × 4']];
        yield 'crops of two sizes' => [
            ['music-phone.webp' => [2, 4], 'music-phone-light.webp' => [2, 6]],
            ['has two sizes: music-phone.webp is 2 × 4 and music-phone-light.webp is 2 × 6'],
        ];
        yield 'an odd width' => [
            ['music.webp' => [7, 4], 'music-light.webp' => [7, 4]],
            ['has an odd size: music.webp is 7 × 4'],
        ];
        yield 'an odd height in a crop' => [
            ['music-tablet.webp' => [6, 3], 'music-tablet-light.webp' => [6, 3]],
            ['has an odd size: music-tablet.webp is 6 × 3'],
        ];
        yield 'a half-width file of another shape' => [
            ['music-light-half.webp' => [4, 3]],
            ['has a half-width file of another shape: music-light-half.webp is 4 × 3'],
        ];
    }

    /**
     * @param array<string, array{int, int}> $sizes
     * @param list<string> $problems
     */
    #[DataProvider('mismatchedSizes')]
    public function testTheFilesOfAPictureHaveSizesThatBelongTogether(array $sizes, array $problems): void
    {
        $this->pictures->picture('music');
        foreach ($sizes as $file => [$width, $height]) {
            $this->pictures->write($file, $width, $height);
        }
        $files = array_unique([...RecordedPictures::files('music'), ...array_keys($sizes)]) |> array_values(...);
        $this->pictures->record(['music' => $files]);
        self::assertSame(array_map(static fn(string $problem): string => 'picture "music" ' . $problem, $problems), $this->screenshots()->problems('music'));
    }

    public function testTheProblemsOfEveryRecordedPictureAreReportedAtOnce(): void
    {
        $record = [];
        foreach (['music', 'player', 'queue'] as $name) {
            $this->pictures->picture($name);
            $record[$name] = RecordedPictures::files($name);
        }
        $this->pictures->record($record);
        unlink($this->pictures->path('music-half.webp'));
        $this->pictures->pad('queue.webp', 1);
        self::assertSame([
            'picture "music" cannot be shown: ' . self::DIRECTORY . 'music-half.webp does not exist',
            'picture "queue" cannot be shown: ' . self::DIRECTORY . 'queue.webp is not the file recorded in ui/site/features/captures.json',
        ], $this->screenshots()->allProblems());
    }

    public function testAPictureOutsideTheRecordIsUnknownWithOrWithoutARecordFile(): void
    {
        $this->pictures->picture('music');
        $this->pictures->picture('player');
        $unknown = ['picture "player" has no record in ui/site/features/captures.json'];
        self::assertSame([], $this->screenshots()->published());
        self::assertSame($unknown, $this->screenshots()->problems('player'));

        $this->pictures->record(['music' => RecordedPictures::files('music')]);
        $published = $this->screenshots()->published();
        self::assertSame(['music'], array_keys($published));
        self::assertSame($unknown, $this->screenshots()->problems('player'));
        self::assertSame([], $this->screenshots()->paths('player'));
        self::assertSame(
            array_map(static fn(string $file): string => self::DIRECTORY . $file, RecordedPictures::files('music')),
            $this->screenshots()->paths('music'),
        );
    }

    public function testARecordThatIsNotJsonIsNamed(): void
    {
        file_put_contents($this->root . '/ui/site/features/captures.json', "<<<<<<< HEAD\n{}");
        $this->expectExceptionMessage('ui/site/features/captures.json: is not valid JSON (Syntax error)');
        $this->screenshots();
    }

    private function screenshots(): Screenshots
    {
        return Screenshots::load($this->root);
    }
}
