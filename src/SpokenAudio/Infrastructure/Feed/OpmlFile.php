<?php

declare(strict_types=1);

namespace App\SpokenAudio\Infrastructure\Feed;

use App\SpokenAudio\Application\DTO\ListedPodcast;
use App\SpokenAudio\Application\Exception\SubscriptionRefusedException;
use App\SpokenAudio\Application\Port\PodcastListFormatInterface;
use App\SpokenAudio\Domain\ValueObject\SubscriptionRefusal;
use App\SpokenAudio\Infrastructure\OutsideText;
use Symfony\Component\DependencyInjection\Attribute\AsAlias;
use XMLReader;
use XMLWriter;

/** OPML 2.0: an `outline` for each podcast, which can stand in others that are groups. Everything stands in attributes. */
#[AsAlias(PodcastListFormatInterface::class)]
final readonly class OpmlFile implements PodcastListFormatInterface
{
    /** Some programs write the whole description of a podcast into its entry. */
    private const int MOST_BYTES = 4_194_304;

    /** Who follows more has to divide the list. */
    private const int MOST_PODCASTS = 1000;

    /** An address, or a name and a password in front of one. */
    private const string SECRET = '~://|\S:\S*@~';

    /** An ampersand that is mended takes so many bytes. */
    private const int MENDED_BYTES = 5;
    private const int LONGEST_NAME = 300;

    #[\Override]
    public function read(#[\SensitiveParameter] string $file): array
    {
        if (strlen($file) > self::MOST_BYTES) {
            throw new SubscriptionRefusedException(SubscriptionRefusal::ListTooLarge);
        }
        $path = tempnam(sys_get_temp_dir(), 'podcast-list-') ?: throw new \RuntimeException('The list cannot be read.');
        try {
            file_put_contents($path, $file);
            $podcasts = self::open($path, strlen($file));
        } finally {
            unlink($path);
        }

        return match (true) {
            $podcasts === [] => throw new SubscriptionRefusedException(SubscriptionRefusal::NoList),
            count($podcasts) > self::MOST_PODCASTS => throw new SubscriptionRefusedException(SubscriptionRefusal::ListTooLong),
            default => $podcasts,
        };
    }

    #[\Override]
    public function write(array $podcasts): string
    {
        $file = new XMLWriter();
        $file->openMemory();
        $file->setIndent(true);
        $file->startDocument('1.0', 'UTF-8');
        $file->startElement('opml');
        $file->writeAttribute('version', '2.0');
        $file->startElement('head');
        $file->writeElement('title', 'Podcasts from Bånder');
        $file->endElement();
        $file->startElement('body');
        foreach ($podcasts as $podcast) {
            $file->startElement('outline');
            foreach (['type' => 'rss', 'text' => $podcast->name, 'title' => $podcast->name, 'xmlUrl' => $podcast->address] as $attribute => $value) {
                $file->writeAttribute($attribute, $value);
            }
            $file->endElement();
        }
        $file->endDocument();

        return $file->outputMemory();
    }

    /** @return list<ListedPodcast> */
    private static function open(string $path, int $bytes): array
    {
        $breathe = static function (): void {};
        if (!FeedRepair::toUtf8($path, $breathe)) {
            return [];
        }
        $isCut = FeedRepair::cutCrafted($path, $breathe, $bytes);
        [$isWhole, $podcasts] = self::entries($path);
        if (!$isWhole && !$isCut) {
            FeedRepair::mend($path, $breathe);
            FeedRepair::cutCrafted($path, $breathe, self::MENDED_BYTES * $bytes);
            [, $podcasts] = self::entries($path);
        }

        return $podcasts;
    }

    /** @return array{bool, list<ListedPodcast>} whether the list was read to its end, and one podcast more than are read at most */
    private static function entries(string $path): array
    {
        $reader = @XMLReader::open($path, null, LIBXML_NONET);
        if (!$reader instanceof XMLReader) {
            return [true, []];
        }
        try {
            $podcasts = [];
            $isWhole = false;
            while (@$reader->read()) {
                // It is not needed, and can define entities that grow.
                if ($reader->nodeType === XMLReader::DOC_TYPE) {
                    return [true, []];
                }
                $isWhole = $reader->depth === 0 && ($reader->nodeType === XMLReader::END_ELEMENT || $reader->isEmptyElement);
                if ($reader->nodeType !== XMLReader::ELEMENT) {
                    continue;
                }
                $name = strtolower($reader->localName);
                if ($reader->depth === 0 && $name !== 'opml') {
                    return [true, []];
                }
                $podcast = $name === 'outline' ? self::podcast($reader) : null;
                if ($podcast !== null) {
                    $podcasts[] = $podcast;
                }
                if (count($podcasts) > self::MOST_PODCASTS) {
                    return [true, $podcasts];
                }
            }

            return [$isWhole, $podcasts];
        } finally {
            $reader->close();
        }
    }

    private static function podcast(XMLReader $reader): ?ListedPodcast
    {
        $texts = [];
        while ($reader->moveToNextAttribute()) {
            // Programs write xmlUrl, xmlurl and XMLURL.
            $texts[strtolower($reader->localName)] ??= $reader->value;
        }
        $reader->moveToElement();
        $address = trim($texts['xmlurl'] ?? '');

        // Some write what a podcast is about into the text.
        return $address === '' ? null : new ListedPodcast(self::name($texts['title'] ?? '') ?? self::name($texts['text'] ?? '') ?? self::host($address), $address);
    }

    private static function name(#[\SensitiveParameter] string $text): ?string
    {
        $name = OutsideText::clean((string) preg_replace('/\s+/u', ' ', $text));

        return $name === null || preg_match(self::SECRET, $name) === 1 ? null : mb_substr($name, 0, self::LONGEST_NAME);
    }

    private static function host(#[\SensitiveParameter] string $address): string
    {
        $host = parse_url($address, PHP_URL_HOST);

        return is_string($host) && $host !== '' ? mb_substr($host, 0, self::LONGEST_NAME) : 'Podcast';
    }
}
