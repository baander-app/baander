<?php

declare(strict_types=1);

namespace App\Shared\Infrastructure\Logging;

use Monolog\LogRecord;
use Monolog\Processor\ProcessorInterface;

/**
 * Removes signed delivery signatures, WebSocket query credentials and the sign-in of Subsonic
 * requests from every log record.
 *
 * The signature is a bearer capability for the media until the URL expires, and a request
 * URL reaches the log through the web processor's `url` field, the access log line and any
 * message or context value that quotes a request. The `sig`, `token` and `ticket` query values are
 * replaced wherever they appear, including percent-encoded parameter names; the rest of
 * the URL, including `exp`, is kept. Runs after the web processor.
 *
 * A Subsonic client signs in with the query of each request: `p` is a password, and `t` with its
 * salt `s` is accepted again at any time. Their names are too common to replace outside `/rest/`.
 */
final class StreamSignatureRedactionProcessor implements ProcessorInterface
{
    private const array SECRETS = ['sig', 'token', 'ticket'];
    private const string PATTERN = '/([?&])([^=&\s"\'<>\\\\]+)=([^&\s"\'<>\\\\]+)/';

    private const string SUBSONIC_PATH = '/rest/';
    private const array SUBSONIC_SECRETS = [...self::SECRETS, 'p', 't', 's', 'apiKey'];
    /** A password may hold what clients leave unencoded, such as an apostrophe; in a JSON record its quotes are escaped. */
    private const string SUBSONIC_PATTERN = '/([?&])([^=&\s"\'<>\\\\]+)=((?:\\\\.|[^&\s"\\\\])+)/';

    public function __invoke(LogRecord $record): LogRecord
    {
        $message = $this->redactString($record->message);
        $context = $this->redact($record->context);
        $extra = $this->redact($record->extra);
        if ($message === $record->message && $context === $record->context && $extra === $record->extra) {
            return $record;
        }

        return $record->with(message: $message, context: $context, extra: $extra);
    }

    /**
     * @param array<array-key, mixed> $values
     *
     * @return array<array-key, mixed>
     */
    private function redact(array $values): array
    {
        foreach ($values as $key => $value) {
            if (is_string($value) || is_array($value)) {
                $redacted = is_string($value) ? $this->redactString($value) : $this->redact($value);
                if ($redacted !== $value) {
                    $values[$key] = $redacted;
                }
            }
        }

        return $values;
    }

    private function redactString(string $value): string
    {
        if (!str_contains($value, '?') && !str_contains($value, '&')) {
            return $value;
        }

        [$pattern, $secrets] = str_contains($value, self::SUBSONIC_PATH)
            ? [self::SUBSONIC_PATTERN, self::SUBSONIC_SECRETS]
            : [self::PATTERN, self::SECRETS];

        return preg_replace_callback(
            $pattern,
            static fn (array $match): string => in_array(rawurldecode($match[2]), $secrets, true)
                ? $match[1] . $match[2] . '=[redacted]'
                : $match[0],
            $value,
        ) ?? $value;
    }
}
