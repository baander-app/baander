<?php

declare(strict_types=1);

namespace App\Catalog\Interface\Controller\Subsonic;

use App\Shared\Application\Exception\InvalidInputException;
use App\Shared\Domain\Model\PublicId;
use Symfony\Component\HttpFoundation\Request;

/**
 * The parameters of a Subsonic request, from the query string and a form body. The protocol sends
 * several values under one name (`id=1&id=2`), of which PHP's own parsing keeps the last, so the
 * raw strings are read here.
 */
final readonly class SubsonicParameters
{
    /** Room to remove and add the 10,000 songs of the longest playlist in one request. */
    private const int MAXIMUM_BODY_BYTES = 655_360;

    /**
     * Parameters are split before the sign-in is checked. Their number bounds the memory that takes:
     * a body of one-letter parameters needs forty times its size.
     */
    private const int MAXIMUM_PARAMETERS = 20_100;

    /**
     * Far more than the protocol has. PHP's array hash is not keyed, so a body of thousands of names
     * chosen to collide would take seconds to group.
     */
    private const int MAXIMUM_NAMES = 100;

    /** @param array<string, non-empty-list<string>> $values */
    private function __construct(private array $values)
    {
    }

    /** @throws InvalidInputException when the body is too large or has too many parameters or names */
    public static function fromRequest(Request $request): self
    {
        $content = $request->getContent();
        if (strlen($content) > self::MAXIMUM_BODY_BYTES) {
            throw new InvalidInputException(sprintf('The request body is larger than %d bytes.', self::MAXIMUM_BODY_BYTES));
        }
        // A multipart form also has its raw body here; its fields arrive parsed.
        $isUrlEncoded = str_starts_with(strtolower($request->headers->get('Content-Type') ?? ''), 'application/x-www-form-urlencoded');
        $body = match (true) {
            !$request->isMethod('POST') => [],
            $isUrlEncoded && $content !== '' => self::parse($content),
            default => http_build_query($request->request->all()) |> self::parse(...),
        };

        return new self(array_replace(self::parse((string) $request->server->get('QUERY_STRING')), $body));
    }

    /**
     * @return array<string, non-empty-list<string>>
     */
    private static function parse(string $encoded): array
    {
        if (substr_count($encoded, '&') >= self::MAXIMUM_PARAMETERS) {
            throw new InvalidInputException(sprintf('The request has more than %d parameters.', self::MAXIMUM_PARAMETERS));
        }
        $values = [];
        foreach (explode('&', $encoded) as $pair) {
            [$name, $value] = [...explode('=', $pair, 2), ''];
            // `id[]=1&id[]=2` and `id[0]=1` are PHP's own forms of a repeated parameter.
            $name = (string) preg_replace('/\[\d*\]\z/', '', urldecode($name));
            if ($name === '') {
                continue;
            }
            if (!isset($values[$name]) && count($values) >= self::MAXIMUM_NAMES) {
                throw new InvalidInputException(sprintf('The request has parameters of more than %d names.', self::MAXIMUM_NAMES));
            }
            $values[$name][] = urldecode($value);
        }

        return $values;
    }

    /** @throws InvalidInputException when a value is not text */
    public function assertText(): void
    {
        foreach ($this->values as $values) {
            foreach ($values as $value) {
                if (!mb_check_encoding($value, 'UTF-8') || str_contains($value, "\0")) {
                    throw new InvalidInputException('A parameter is not valid UTF-8 text.');
                }
            }
        }
    }

    /** The first value, or null when the parameter is absent or empty. */
    public function optional(string $name): ?string
    {
        $value = $this->values[$name][0] ?? '';

        return $value === '' ? null : $value;
    }

    /** The first value, which can be empty, or null when the parameter is absent. */
    public function text(string $name): ?string
    {
        return $this->values[$name][0] ?? null;
    }

    public function has(string $name): bool
    {
        return isset($this->values[$name]);
    }

    public function required(string $name): string
    {
        return $this->optional($name) ?? throw self::missing($name);
    }

    /** @return list<string> every value of the parameter that is not empty */
    public function all(string $name): array
    {
        return array_values(array_filter($this->values[$name] ?? [], static fn (string $value): bool => $value !== ''));
    }

    public function integer(string $name, int $default, int $minimum = 0, int $maximum = PHP_INT_MAX): int
    {
        return max($minimum, min($this->optionalInteger($name) ?? $default, $maximum));
    }

    public function optionalInteger(string $name): ?int
    {
        $value = $this->optional($name);
        if ($value === null) {
            return null;
        }

        // Clients pad years with zeros (`0001`), which PHP's own validation refuses.
        return preg_match('/\A[+-]?\d{1,18}\z/', $value) === 1
            ? (int) $value
            : throw new InvalidInputException('Parameter must be an integer: ' . $name);
    }

    public function boolean(string $name): ?bool
    {
        return match (strtolower($this->optional($name) ?? '')) {
            '' => null,
            'true' => true,
            'false' => false,
            default => throw new InvalidInputException('Parameter must be true or false: ' . $name),
        };
    }

    /** @return list<int> every value of the parameter as a place counted from zero */
    public function places(string $name): array
    {
        return array_map(static fn (string $value): int => preg_match('/\A\d{1,9}\z/', $value) === 1
            ? (int) $value
            : throw new InvalidInputException('Parameter must be a place counted from zero: ' . $name), $this->all($name));
    }

    /** @throws SubsonicError when `username` names another account than the member's own */
    public function assertOwnUsername(string $own): void
    {
        if (strcasecmp(trim($this->optional('username') ?? $own), $own) !== 0) {
            throw new SubsonicError('An account can only ask about itself.', SubsonicError::NOT_AUTHORIZED);
        }
    }

    /** @throws SubsonicError when the parameter holds no ID that an item could have */
    public function id(string $name = 'id'): PublicId
    {
        return $this->required($name) |> self::publicId(...);
    }

    /**
     * @return list<PublicId>
     *
     * @throws SubsonicError when one of the values is no ID that an item could have
     */
    public function ids(string $name): array
    {
        return array_map(self::publicId(...), $this->all($name));
    }

    private static function publicId(string $value): PublicId
    {
        try {
            return PublicId::fromString($value);
        } catch (\InvalidArgumentException) {
            throw SubsonicError::notFound();
        }
    }

    private static function missing(string $name): InvalidInputException
    {
        return new InvalidInputException('Required parameter is missing: ' . $name);
    }
}
