<?php

declare(strict_types=1);

namespace App\SpokenAudio\Infrastructure\Feed;

use App\SpokenAudio\Application\DTO\ListedPodcast;
use App\SpokenAudio\Application\Exception\SubscriptionRefusedException;
use App\SpokenAudio\Application\Port\PodcastListFormatInterface;
use App\SpokenAudio\Domain\ValueObject\SubscriptionRefusal;
use App\SpokenAudio\Infrastructure\OutsideText;
use Generator;
use Symfony\Component\DependencyInjection\Attribute\AsAlias;
use XMLWriter;

/**
 * OPML 2.0: an `outline` for each podcast, which can stand in others that are groups. Everything stands in attributes, so
 * the tags are read one after the other and without libxml. That takes minutes for some tags, and it ends at the first
 * mistake, such as an ampersand that is not written as one.
 */
#[AsAlias(PodcastListFormatInterface::class)]
final readonly class OpmlFile implements PodcastListFormatInterface
{
    /** Some programs write the whole description of a podcast into its entry. */
    private const int MOST_BYTES = 4_194_304;

    /** Who follows more has to divide the list. */
    private const int MOST_PODCASTS = 1000;
    private const int LONGEST_NAME = 300;

    /** Of one tag. */
    private const int MOST_ATTRIBUTES = 100;

    /** An address, or a name and a password in front of one. */
    private const string SECRET = '~://|\S:\S*@~';

    /** A value can hold both brackets. */
    private const string TAG = '~\G<(?:[\w.-]++:)?+([\w.-]++)((?:[^<>"\']++|"[^"]*+"|\'[^\']*+\')*+)>~';
    private const string ATTRIBUTE = '~\G[\s/]*+([^\s=<>"\'/]++)\s*+=\s*+(?:"([^"]*+)"|\'([^\']*+)\')~';

    /** What holds no tags, by how it begins. */
    private const array PASSED = ['<!--' => '-->', '<![CDATA[' => ']]>', '<!' => '>', '<?' => '?>', '</' => '>'];

    #[\Override]
    public function read(#[\SensitiveParameter] string $file): array
    {
        if (strlen($file) > self::MOST_BYTES) {
            throw new SubscriptionRefusedException(SubscriptionRefusal::ListTooLarge);
        }
        $podcasts = [];
        foreach (self::tags(self::utf8($file)) as $name => $tag) {
            if ($tag === null && $name !== 'opml') {
                break;
            }
            $podcast = $name === 'outline' ? self::podcast((string) $tag) : null;
            if ($podcast !== null) {
                $podcasts[] = $podcast;
            }
            if (count($podcasts) > self::MOST_PODCASTS) {
                throw new SubscriptionRefusedException(SubscriptionRefusal::ListTooLong);
            }
        }

        return $podcasts === [] ? throw new SubscriptionRefusedException(SubscriptionRefusal::NoList) : $podcasts;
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

    /** @return string without the declaration, and empty for what is no text that begins with a tag */
    private static function utf8(#[\SensitiveParameter] string $file): string
    {
        $path = tempnam(sys_get_temp_dir(), 'podcast-list-') ?: throw new \RuntimeException('The list cannot be read.');
        try {
            file_put_contents($path, $file);

            return FeedRepair::toUtf8($path, static function (): void {}) ? (string) file_get_contents($path) : '';
        } finally {
            unlink($path);
        }
    }

    /**
     * The opening tags in their order, up to the first one without an end.
     *
     * @return Generator<string, ?string> what stands behind the name of each, and null for the first one, which says what the file is
     */
    private static function tags(#[\SensitiveParameter] string $text): Generator
    {
        $isFirst = true;
        for ($at = strpos($text, '<'); $at !== false; $at = strpos($text, '<', $at)) {
            $sign = $text[$at + 1] ?? '';
            if ($sign === '!' || $sign === '?' || $sign === '/') {
                $end = array_find(self::PASSED, static fn (string $end, string $begin): bool => substr_compare($text, $begin, $at, strlen($begin)) === 0);
                $close = strpos($text, (string) $end, $at);
                if ($close === false) {
                    return;
                }
                $at = $close + strlen((string) $end);
            } elseif (!ctype_alpha($sign) && $sign !== '_') {
                ++$at;
            } elseif (preg_match(self::TAG, $text, $tag, 0, $at) === 1) {
                yield strtolower($tag[1]) => $isFirst ? null : $tag[2];
                $isFirst = false;
                $at += strlen($tag[0]);
            } else {
                // Each further one could be looked at to the end of the file again.
                return;
            }
        }
    }

    private static function podcast(#[\SensitiveParameter] string $tag): ?ListedPodcast
    {
        $texts = [];
        $at = 0;
        for ($number = 0; $number < self::MOST_ATTRIBUTES && preg_match(self::ATTRIBUTE, $tag, $found, 0, $at) === 1; ++$number) {
            $at += strlen($found[0]);
            // Programs write xmlUrl, xmlurl and XMLURL.
            $texts[strtolower($found[1])] ??= html_entity_decode($found[3] ?? $found[2], ENT_QUOTES | ENT_HTML5);
        }
        // A quotation mark in a text that is not written as one ends the attributes there.
        if (!isset($texts['xmlurl']) && preg_match('~\sxmlurl\s*+=\s*+"([^"]*+)"~i', $tag, $found) === 1) {
            $texts['xmlurl'] = html_entity_decode($found[1], ENT_QUOTES | ENT_HTML5);
        }
        $address = trim($texts['xmlurl'] ?? '');

        // Some write what a podcast is about into the text.
        return $address === '' ? null : new ListedPodcast(self::name($texts['title'] ?? '', $address) ?? self::name($texts['text'] ?? '', $address) ?? self::host($address), $address);
    }

    private static function name(#[\SensitiveParameter] string $text, #[\SensitiveParameter] string $address): ?string
    {
        $name = OutsideText::clean((string) preg_replace('/\s+/u', ' ', mb_scrub($text)));

        return $name === null || $name === $address || preg_match(self::SECRET, $name) === 1 ? null : mb_substr($name, 0, self::LONGEST_NAME);
    }

    private static function host(#[\SensitiveParameter] string $address): string
    {
        $host = parse_url($address, PHP_URL_HOST);

        return is_string($host) && $host !== '' ? mb_substr($host, 0, self::LONGEST_NAME) : 'Podcast';
    }
}
