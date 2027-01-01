<?php

declare(strict_types=1);

/*
 * Child process of CraftedFeedTest: reads a crafted feed, page or list with the production readers. What libxml takes is in no
 * count of PHP, so the process tells its own size.
 *
 * Arguments: the kind of the file.
 * Prints the outcome, the seconds that the processor took, and the most memory that the process held, in MiB.
 */

use App\SpokenAudio\Application\Exception\NoPodcastException;
use App\SpokenAudio\Application\Exception\SubscriptionRefusedException;
use App\SpokenAudio\Infrastructure\Feed\FeedFile;
use App\SpokenAudio\Infrastructure\Feed\FeedLink;
use App\SpokenAudio\Infrastructure\Feed\OpmlFile;

require dirname(__DIR__, 3) . '/vendor/autoload.php';

const BYTES = 33_554_432;
const LIST_BYTES = 4_194_304;

$item = '<item><title>Molen</title><guid>a</guid><enclosure url="https://media.baander.app/a.mp3"/></item>';
$repeated = static function (string $head, string $part, string $tail): string {
    $times = intdiv(BYTES - strlen($head . $tail), strlen($part));

    return $head . str_repeat($part, $times) . $tail;
};
$channel = "<rss><channel><title>Havnesnak</title>{$item}";
$attributes = static function (string $value = '', int $bytes = BYTES, string $name = 'x') use ($channel): string {
    $tag = "<{$name}";
    for ($number = 0; strlen($tag) < $bytes - 1000; ++$number) {
        $tag .= " a{$number}=\"{$value}\"";
    }

    return "{$channel}{$tag}/></channel></rss>";
};
// Each name with a prefix is looked for in all that the tags around it declare.
$namespaces = static function (int $levels, int $each) use ($channel, $repeated): string {
    $many = static fn (int $count, Closure $attribute): string => range(1, $count) |> (static fn (array $numbers): array => array_map($attribute, $numbers)) |> implode(...);
    $head = $channel . '<g xmlns:q="u">';
    for ($level = 0; $level < $levels; ++$level) {
        $declared = $many($each, static fn (int $number): string => " xmlns:n{$level}-{$number}=\"u\"");
        $head .= "<g{$declared}>";
    }
    $named = $many(99, static fn (int $number): string => " q:a{$number}=\"\"");

    return $repeated($head, "<b{$named}/>", '</channel></rss>');
};
$list = static function (string $part, string $head = '<opml><body>', string $tail = ''): string {
    $times = intdiv(LIST_BYTES - strlen($head . $tail), strlen($part));

    return $head . str_repeat($part, $times) . $tail;
};
$kind = $_SERVER['argv'][1];
$document = match ($kind) {
    'elements in an unknown one' => $repeated("{$channel}<x>", '<a/>', '</x></channel></rss>'),
    'elements in an entry' => $repeated("{$channel}<item>", '<a/>', '</item></channel></rss>'),
    'elements in a title' => $repeated("{$channel}<item><title>", '<a/>', '</title></item></channel></rss>'),
    'empty entries' => $repeated($channel, '<item/>', '</channel></rss>'),
    'small entries' => $repeated($channel, '<item><enclosure url="https://a.baander.app/a"/></item>', '</channel></rss>'),
    'addresses of itself' => $repeated('<rss xmlns:a="http://www.w3.org/2005/Atom"><channel><title>Havnesnak</title>' . $item, '<a:link rel="self" href="https://a.baander.app/a"/>', '</channel></rss>'),
    'attributes of one tag' => $attributes(),
    // libxml itself ends a tag of ten million signs.
    'attributes of a tag with another letter' => $attributes(bytes: 2_800_000, name: 'é'),
    // Both bytes of the sign are those of a quotation mark.
    'attributes of one tag in UTF-16' => $attributes("\u{2222}", 2_800_000)
        |> (static fn (string $feed): string => mb_convert_encoding($feed, 'UTF-16', 'UTF-8'))
        |> (static fn (string $feed): string => "\xFE\xFF" . $feed),
    'attributes of one tag in UTF-7' => $attributes(bytes: 8_000_000)
        |> (static fn (string $feed): string => strtr($feed, ['<' => '+ADw-', '"' => '+ACI-']))
        |> (static fn (string $feed): string => '<?xml version="1.0" encoding="UTF-7"?>' . $feed),
    'marked texts and a mistake' => $repeated("{$channel}<x>&nbsp;", '<![CDATA[]]>', '</x></channel></rss>'),
    'entities' => $repeated("{$channel}<x>", '&amp;', '</x></channel></rss>'),
    'entities in many texts' => $repeated($channel, '<x>' . str_repeat('&amp;', 49_000) . '</x>', '</channel></rss>'),
    'mistakes' => $repeated("{$channel}<x>", '&', '</x></channel></rss>'),
    'signs of a tag' => $repeated("{$channel}<x>", '<', '</x></channel></rss>'),
    'quotes' => $repeated("{$channel}<x>", '<a b="', '</x></channel></rss>'),
    'nested namespaces' => $namespaces(240, 99),
    'namespaces in as many levels as there may be' => $namespaces(37, 5),
    'nested elements' => $repeated($channel, '<a>', ''),
    'links of a page' => $repeated('<html><head>', '<link a=', '</head></html>'),
    'list of brackets' => $list('<'),
    'list of tags without an end' => $list('<a "'),
    'list of small tags' => $list('</>'),
    'list of declarations' => $list('<!>'),
    'list of nested groups' => $list('<outline a="">'),
    'list with a long name' => $list('a:', '<opml><'),
    'list with attributes' => $list(' a=""', '<opml><outline xmlUrl="a"', '/>'),
    'list with attributes without an end' => $list(' a=""', '<opml><outline xmlUrl="a"'),
    'list with attributes without a value' => $list(' xmlurl ', '<opml><outline', '>'),
    'list with brackets in a text' => $list('>', '<opml><outline xmlUrl="a" text="', '"/>'),
    'list with entities' => $list('&amp;', '<opml><outline xmlUrl="a" text="', '"/>'),
    'list with addresses in a text' => $list('a:b@', '<opml><outline xmlUrl="a" text="', '"/>'),
    default => throw new InvalidArgumentException('Such a file is not known.'),
};
$path = (string) tempnam(sys_get_temp_dir(), 'crafted-');
file_put_contents($path, $document);
unset($document);
$worked = static fn (): float => getrusage() |> (static fn (array $use): float => $use['ru_utime.tv_sec'] + $use['ru_stime.tv_sec'] + ($use['ru_utime.tv_usec'] + $use['ru_stime.tv_usec']) / 1e6);
$begun = $worked();
try {
    $entries = str_starts_with($kind, 'list ') ? new OpmlFile()->read((string) file_get_contents($path)) : iterator_to_array(FeedFile::open($path)->entries(), false);
    $outcome = count($entries) . ' read';
} catch (NoPodcastException) {
    $outcome = FeedLink::in($path) ?? 'none';
} catch (SubscriptionRefusedException) {
    $outcome = 'none';
}
$seconds = $worked() - $begun;
unlink($path);
preg_match('/VmHWM:\s+(\d+)/', (string) file_get_contents('/proc/self/status'), $size);

echo json_encode([$outcome, round($seconds, 1), intdiv((int) $size[1], 1024)], JSON_THROW_ON_ERROR);
