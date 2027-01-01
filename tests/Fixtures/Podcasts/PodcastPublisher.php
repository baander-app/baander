<?php

declare(strict_types=1);

namespace App\Tests\Fixtures\Podcasts;

use Baander\HttpClient\PublicDestinationPolicy;
use Baander\HttpClient\PublicDownload;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;

/** The server of a publisher, in place of the network. It sends parts of files, and tells what it was asked for. */
final class PodcastPublisher
{
    /** @var array<string, string|\Closure(array<string, mixed>): MockResponse> what is at an address */
    public array $answers = [];

    /** @var array<string, string> the address behind the name of a host, 1.1.1.1 for the others */
    public array $hosts = [];

    /** @var list<string> */
    public array $asked = [];

    /** The seconds that go by with each look at the clock, so that a turn can end in the middle of a file. */
    public float $pace = 0.0;

    private float $time = 0.0;

    public function download(): PublicDownload
    {
        return new PublicDownload(
            new MockHttpClient($this->answer(...)),
            new PublicDestinationPolicy(fn (string $host): array => [$this->hosts[$host] ?? '1.1.1.1']),
            fn (): float => $this->time += $this->pace,
        );
    }

    /**
     * @param array<string, array{string, int, 2?: string}> $episodes title, day of December and file address of each, by ID
     * @param string                                        $more     further elements of the show
     */
    public static function feed(string $title, array $episodes, string $more = ''): string
    {
        $items = '';
        foreach ($episodes as $guid => $episode) {
            [$name, $day] = $episode;
            $address = htmlspecialchars($episode[2] ?? "https://media.baander.app/{$guid}.mp3", ENT_XML1);
            $date = gmdate(DATE_RSS, gmmktime(6, 0, 0, 12, $day, 2026));
            $items .= "<item><title>{$name}</title><guid>{$guid}</guid><pubDate>{$date}</pubDate><enclosure url=\"{$address}\" type=\"audio/mpeg\" length=\"0\"/></item>";
        }

        return "<?xml version=\"1.0\"?><rss version=\"2.0\"><channel><title>{$title}</title>{$more}{$items}</channel></rss>";
    }

    /** @param array<string, mixed> $options */
    private function answer(string $method, string $url, array $options): MockResponse
    {
        $this->asked[] = $url;
        $answer = $this->answers[$url] ?? null;
        if (!is_string($answer)) {
            return $answer === null ? new MockResponse('', ['http_code' => 404]) : $answer($options);
        }
        $etag = '"' . hash('xxh3', $answer) . '"';
        $asked = [];
        foreach (['if-none-match', 'if-range', 'range'] as $name) {
            $asked[$name] = substr($options['normalized_headers'][$name][0] ?? '', strlen($name) + 2);
        }
        if ($asked['if-none-match'] === $etag) {
            return new MockResponse('', ['http_code' => 304]);
        }
        $from = $asked['if-range'] === $etag ? (int) substr($asked['range'], strlen('bytes=')) : 0;
        $size = strlen($answer);
        $last = $size - 1;

        return new MockResponse(substr($answer, $from), [
            'http_code' => $from > 0 ? 206 : 200,
            'response_headers' => ["etag: {$etag}", 'content-length: ' . ($size - $from), ...($from > 0 ? ["content-range: bytes {$from}-{$last}/{$size}"] : [])],
        ]);
    }
}
