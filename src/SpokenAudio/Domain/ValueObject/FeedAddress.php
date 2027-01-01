<?php

declare(strict_types=1);

namespace App\SpokenAudio\Domain\ValueObject;

/** The address of a feed in the one form in which it is stored and compared. It can hold the key of a subscriber. */
final readonly class FeedAddress
{
    private const int LONGEST = 2000;

    private function __construct(
        #[\SensitiveParameter]
        public string $url,
    ) {}

    /**
     * Reads what a person pastes, which may begin as podcast programs write it, or without a scheme.
     *
     * @return self|FeedRefusal why it is no address that the server asks
     */
    public static function fromText(#[\SensitiveParameter] string $text): self|FeedRefusal
    {
        $address = preg_replace(['/^(?:feed|pcast|itpc|podcast):(?:\/\/)?(?=https?:)/i', '/^(?:feed|pcast|itpc|podcast|http):\/\//i', '/#.*$/s'], ['', 'https://', ''], trim($text));
        if (preg_match('/^[a-z][a-z0-9+.-]*:/i', (string) $address) !== 1 || preg_match('/^[^\/:]+\.[^\/:]+:\d+/', (string) $address) === 1) {
            $address = 'https://' . ltrim((string) $address, '/');
        }
        $parts = parse_url((string) $address);
        $host = strtolower($parts['host'] ?? '');
        if ($parts === false || strtolower($parts['scheme'] ?? '') !== 'https' || !str_contains(trim($host, '.'), '.') || preg_match('/[\x00-\x20\x7F\\\\]/', (string) $address) === 1 || strlen((string) $address) > self::LONGEST) {
            return FeedRefusal::NoAddress;
        }
        if (isset($parts['user']) || isset($parts['pass'])) {
            return FeedRefusal::NeedsPassword;
        }
        if (!in_array($parts['port'] ?? 443, [80, 443], true)) {
            return FeedRefusal::NotPublic;
        }

        // Letters beyond ASCII are encoded, as browsers do it.
        $encode = static fn (string $text): string => (string) preg_replace_callback('/[^\x21-\x7E]+/', static fn (array $found): string => rawurlencode($found[0]), $text);

        return new self("https://{$host}" . $encode($parts['path'] ?? '/') . (isset($parts['query']) ? '?' . $encode($parts['query']) : ''));
    }

    public static function stored(#[\SensitiveParameter] string $url): self
    {
        return new self($url);
    }

    /** What a library knows a feed by. */
    public function digest(): string
    {
        return hash('sha256', $this->url);
    }
}
