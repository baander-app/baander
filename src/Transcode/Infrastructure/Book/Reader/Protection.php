<?php

declare(strict_types=1);

namespace App\Transcode\Infrastructure\Book\Reader;

/**
 * What META-INF/encryption.xml says of the files. Fonts can be scrambled by two methods, whose keys stand in
 * the book itself; a file under any other method opens with the publisher's rights alone.
 */
final readonly class Protection
{
    private const string FILE = 'META-INF/encryption.xml';
    private const string IDPF = 'http://www.idpf.org/2008/embedding';
    private const string ADOBE = 'http://ns.adobe.com/pdf/enc#RC';

    public const int MAX_SCRAMBLED_BYTES = 1040;

    /** How many bytes at the start of a font each method scrambles. */
    private const array SCRAMBLED_BYTES = [self::IDPF => self::MAX_SCRAMBLED_BYTES, self::ADOBE => 1024];

    /** @param array<string, string> $methods by the name of the file */
    private function __construct(private array $methods)
    {
    }

    public static function read(Files $files): self
    {
        $methods = [];
        foreach (Package::parse($files, self::FILE)?->getElementsByTagNameNS('*', 'EncryptedData') ?? [] as $data) {
            $method = $data->getElementsByTagNameNS('*', 'EncryptionMethod')->item(0)?->getAttribute('Algorithm') ?? '';
            $address = $data->getElementsByTagNameNS('*', 'CipherReference')->item(0)?->getAttribute('URI') ?? '';
            $name = $files->find(Address::of($address, ''));
            if ($name !== null) {
                $methods[$name] = trim($method);
            }
        }

        return new self($methods);
    }

    public function covers(string $name): bool
    {
        return isset($this->methods[$name]) && !isset(self::SCRAMBLED_BYTES[$this->methods[$name]]);
    }

    /**
     * The key of a scrambled font, by which the start of the file is to be combined with XOR.
     *
     * @param list<string> $identifiers of the package, its own first
     *
     * @return array{key: string, bytes: int}|null
     */
    public function fontKey(string $name, array $identifiers): ?array
    {
        $method = $this->methods[$name] ?? '';
        $key = match ($method) {
            self::IDPF => isset($identifiers[0]) ? sha1((string) preg_replace('/[ \t\r\n]/', '', $identifiers[0]), true) : null,
            self::ADOBE => self::uuid($identifiers),
            default => null,
        };

        return $key === null ? null : ['key' => $key, 'bytes' => self::SCRAMBLED_BYTES[$method]];
    }

    public static function unscramble(string $start, string $key, int $bytes): string
    {
        $scrambled = substr($start, 0, $bytes);

        return ($scrambled ^ str_pad('', strlen($scrambled), $key)) . substr($start, $bytes);
    }

    /** @param list<string> $identifiers */
    private static function uuid(array $identifiers): ?string
    {
        foreach ($identifiers as $identifier) {
            $digits = preg_replace('/^urn:uuid:|-/i', '', $identifier) ?? '';
            if (preg_match('/^[0-9a-f]{32}$/iD', $digits) === 1) {
                return (string) hex2bin($digits);
            }
        }

        return null;
    }
}
