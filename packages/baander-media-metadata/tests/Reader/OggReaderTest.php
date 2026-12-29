<?php

declare(strict_types=1);

namespace Baander\MediaMetadata\Tests\Reader;

use Baander\MediaMetadata\Model\CoverArt;
use Baander\MediaMetadata\Model\ExtractedMetadata;
use Baander\MediaMetadata\Reader\OggReader;
use PHPUnit\Framework\MockObject\Stub;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;

final class OggReaderTest extends TestCase
{
    private OggReader $reader;
    private LoggerInterface&Stub $logger;

    /** @var list<string> The files of this test; other processes keep theirs in the same directory. */
    private array $files = [];

    protected function setUp(): void
    {
        $this->logger = $this->createStub(LoggerInterface::class);
        $this->reader = new OggReader($this->logger);
    }

    public function testReadExtractsBasicTags(): void
    {
        $file = $this->buildOggFile([
            'TITLE' => ['Ogg Title'],
            'ARTIST' => ['Ogg Artist'],
            'ALBUM' => ['Ogg Album'],
            'ALBUMARTIST' => ['VA'],
            'COMPOSER' => ['Writer'],
            'GENRE' => ['Jazz'],
            'TRACKNUMBER' => ['4'],
            'DISCNUMBER' => ['2'],
            'DATE' => ['2024'],
            'BPM' => ['140'],
            'DESCRIPTION' => ['ogg note'],
            'DURATION' => ['200.5'],
            'MUSICBRAINZ_TRACKID' => ['mb-track'],
            'MUSICBRAINZ_ALBUMID' => ['mb-album'],
            'BARCODE' => ['093624943327'],
            'CATALOGNUMBER' => ['9362-49433-2', 'W2 49433'],
            'MUSICBRAINZ_ARTISTID' => ['mb-artist'],
        ]);

        $metadata = $this->reader->read($file);

        $this->assertInstanceOf(ExtractedMetadata::class, $metadata);
        $this->assertSame('Ogg Title', $metadata->getTitle());
        $this->assertSame('Ogg Artist', $metadata->getArtist());
        $this->assertSame('Ogg Album', $metadata->getAlbum());
        $this->assertSame('VA', $metadata->getAlbumArtist());
        $this->assertSame('Writer', $metadata->getComposer());
        $this->assertSame(['Jazz'], $metadata->getGenre());
        $this->assertSame(4, $metadata->getTrackNumber());
        $this->assertSame(2, $metadata->getDiscNumber());
        $this->assertSame(2024, $metadata->getYear());
        $this->assertSame(140, $metadata->getBpm());
        $this->assertSame('ogg note', $metadata->getComment());
        $this->assertEqualsWithDelta(200.5, $metadata->getDuration(), 0.001);
        $this->assertSame('mb-track', $metadata->getMbid());
        $this->assertSame('mb-album', $metadata->getMbAlbumId());
        $this->assertSame('093624943327', $metadata->getBarcode());
        $this->assertSame(['9362-49433-2', 'W2 49433'], $metadata->getCatalogNumbers());
        $this->assertSame('mb-artist', $metadata->getMbArtistId());
    }

    public function testReadReturnsEveryArtistValueAndMusicBrainzId(): void
    {
        $file = $this->buildOggFile([
            'ARTIST' => ['Headhunterz', 'Sound Rush'],
            'MUSICBRAINZ_ARTISTID' => ['mb-artist-1', 'mb-artist-2'],
        ]);

        $metadata = $this->reader->read($file);

        $this->assertSame(['Headhunterz', 'Sound Rush'], $metadata->getArtists());
        $this->assertSame(['mb-artist-1', 'mb-artist-2'], $metadata->getMbArtistIds());
        $this->assertNull($metadata->getMbArtistId());
    }

    public function testReadReturnsEachIndividualArtistOfTheArtistsFieldInFileOrder(): void
    {
        $file = $this->buildOggFile([
            'ARTIST' => ['Post Malone feat. Luke Combs'],
            'ARTISTS' => ['Post Malone', ' Luke Combs ', ''],
        ]);

        $metadata = $this->reader->read($file);

        $this->assertSame(['Post Malone feat. Luke Combs'], $metadata->getArtists());
        $this->assertSame(['Post Malone', 'Luke Combs'], $metadata->getIndividualArtists());
    }

    public function testReadReturnsTheMusicBrainzAlbumArtistId(): void
    {
        $file = $this->buildOggFile([
            'ALBUMARTIST' => ['Headhunterz'],
            'MUSICBRAINZ_ALBUMARTISTID' => ['mb-album-artist'],
        ]);

        $metadata = $this->reader->read($file);

        $this->assertSame(['Headhunterz'], $metadata->getAlbumArtists());
        $this->assertSame(['mb-album-artist'], $metadata->getMbAlbumArtistIds());
    }

    public function testReadTrimsTagText(): void
    {
        $file = $this->buildOggFile(['ARTIST' => [' Disturbed ']]);

        $metadata = $this->reader->read($file);

        $this->assertSame('Disturbed', $metadata->getArtist());
    }

    public function testReadExtractsMetadataBlockPicture(): void
    {
        $imageData = "\xFF\xD8\xFF\xE0";
        $picturePayload = pack('N', 3)
                       . pack('N', strlen('image/jpeg')) . 'image/jpeg'
                       . pack('N', strlen('cover')) . 'cover'
                       . pack('NNNN', 100, 100, 24, 0)
                       . pack('N', strlen($imageData)) . $imageData;

        $file = $this->buildOggFile([
            'TITLE' => ['Pic Song'],
            'METADATA_BLOCK_PICTURE' => [base64_encode($picturePayload)],
        ]);

        $metadata = $this->reader->read($file);

        $pictures = $metadata->getPictures();
        $this->assertCount(1, $pictures);
        $this->assertInstanceOf(CoverArt::class, $pictures[0]);
        $this->assertSame(3, $pictures[0]->getType());
        $this->assertSame('image/jpeg', $pictures[0]->getMimeType());
        $this->assertSame($imageData, $pictures[0]->getImageData());
    }

    /** A page holds at most 65,025 bytes, so a header with a cover goes on over the next pages. */
    public function testReadsACommentHeaderOfSeveralPages(): void
    {
        $image = "\xFF\xD8\xFF\xE0" . str_repeat('image', 20_000);
        $picture = pack('NN', 3, 10) . 'image/jpeg' . pack('N6', 0, 100, 100, 24, 0, strlen($image)) . $image;

        $metadata = $this->reader->read($this->buildOggFile([
            'METADATA_BLOCK_PICTURE' => [base64_encode($picture)],
            'TITLE' => ['After the cover'],
        ]));

        $this->assertSame(md5($image), md5((string) $metadata->getFrontCover()?->getImageData()));
        $this->assertSame('After the cover', $metadata->getTitle());
    }

    public function testReadReturnsEmptyForNonExistentFile(): void
    {
        $metadata = $this->reader->read('/nonexistent/file.ogg');

        $this->assertInstanceOf(ExtractedMetadata::class, $metadata);
        $this->assertNull($metadata->getTitle());
    }

    public function testReadReturnsEmptyForInvalidFile(): void
    {
        $file = $this->tempFile('not ogg at all');

        $metadata = $this->reader->read($file);

        $this->assertInstanceOf(ExtractedMetadata::class, $metadata);
        $this->assertNull($metadata->getTitle());
    }

    public function testReadHandlesMultiValueGenre(): void
    {
        $file = $this->buildOggFile(['GENRE' => ['Rock, Pop']]);

        $metadata = $this->reader->read($file);

        $this->assertSame(['Rock', 'Pop'], $metadata->getGenre());
    }

    public function testReadHandlesTrackWithSlashFormat(): void
    {
        $file = $this->buildOggFile(['TRACKNUMBER' => ['5/12']]);

        $metadata = $this->reader->read($file);

        $this->assertSame(5, $metadata->getTrackNumber());
    }

    public function testReadHandlesYearFromDate(): void
    {
        $file = $this->buildOggFile(['DATE' => ['2023-06-15']]);

        $metadata = $this->reader->read($file);

        $this->assertSame(2023, $metadata->getYear());
    }

    public function testReadUsesCommentAsDescription(): void
    {
        $file = $this->buildOggFile([
            'DESCRIPTION' => ['desc text'],
            'COMMENT' => ['comment text'],
        ]);

        $metadata = $this->reader->read($file);

        // DESCRIPTION takes precedence over COMMENT
        $this->assertSame('desc text', $metadata->getComment());
    }

    public function testReadFallsBackToComment(): void
    {
        $file = $this->buildOggFile([
            'COMMENT' => ['fallback comment'],
        ]);

        $metadata = $this->reader->read($file);

        $this->assertSame('fallback comment', $metadata->getComment());
    }

    // ---- Helpers ----

    /** @param array<string, list<string>> $comments */
    private function buildOggFile(array $comments): string
    {
        $vendor = 'Test';
        $vendorLength = pack('V', strlen($vendor));
        $commentCount = array_map('count', $comments) |> array_sum(...);
        $commentPacket = "\x03vorbis"
                       . $vendorLength . $vendor
                       . pack('V', $commentCount);

        foreach ($comments as $key => $values) {
            foreach ($values as $value) {
                $entry = strtoupper($key) . '=' . $value;
                $commentPacket .= pack('V', strlen($entry)) . $entry;
            }
        }

        // A packet is cut into segments of 255 bytes and ends with a shorter one; a page holds 255 segments.
        $segments = [...str_split($commentPacket, 255), ...(strlen($commentPacket) % 255 === 0 ? [''] : [])];
        $pages = '';
        foreach (array_chunk($segments, 255) as $number => $held) {
            $pages .= "OggS\x00" . chr($number === 0 ? 2 : 1) . str_repeat("\x00", 8)
                . pack('VVV', 1, $number, 0) . chr(count($held))
                . implode('', array_map(static fn (string $segment): string => chr(strlen($segment)), $held)) . implode('', $held);
        }

        return $this->tempFile($pages);
    }
    private function tempFile(string $content): string
    {
        $path = sys_get_temp_dir() . '/ogg_' . uniqid() . '.ogg';
        file_put_contents($path, $content);
        $this->files[] = $path;

        return $path;
    }

    protected function tearDown(): void
    {
        foreach ($this->files as $file) {
            @unlink($file);
        }
    }
}
