<?php

declare(strict_types=1);

namespace Baander\DevQualification\Fixtures;

use Baander\Process\Execution\ExecutionContext;

/**
 * A deployment's API as the web app reaches it: a password sign-in whose access token is bound to
 * this client's DPoP key, then each request with the token and a proof for its method and URL.
 */
final class MediaClient
{
    private \OpenSSLAsymmetricKey $key;
    /** @var array<string,string> */
    public readonly array $jwk;
    public ?string $token = null;
    private ?string $nonce = null;
    public readonly string $origin;
    /** @var \Closure(string, string, list<string>, ?string): (array{resource, list<string>}|null) */
    private readonly \Closure $transport;

    /**
     * @param string|null $ca the certificate authority an HTTPS origin's certificate must chain to; null trusts the system's store
     * @param (\Closure(string, string, list<string>, ?string): (array{resource, list<string>}|null))|null $transport sends one request and returns the stream at the start of its body and the lines of its head, or null when no complete head arrived; the default speaks HTTP/1.1 over a socket
     */
    public function __construct(string $origin, private readonly ?string $ca, private readonly ExecutionContext $context, ?\Closure $transport = null)
    {
        $this->origin = rtrim($origin, '/');
        $scheme = parse_url($this->origin, PHP_URL_SCHEME);
        self::check(in_array($scheme, ['http', 'https'], true), 'The deployment origin must be an HTTP or HTTPS origin.');
        $this->transport = $transport ?? $this->exchange(...);
        $key = openssl_pkey_new(['private_key_type' => OPENSSL_KEYTYPE_EC, 'curve_name' => 'prime256v1']);
        self::check($key !== false, 'Cannot generate DPoP signing key.');
        $this->key = $key;
        $details = openssl_pkey_get_details($key);
        self::check(
            is_array($details) && isset($details['ec']['x'], $details['ec']['y']),
            'Cannot read DPoP public key.',
        );
        $this->jwk = [
            'kty' => 'EC',
            'crv' => 'P-256',
            // OpenSSL drops leading zero bytes; a JWK coordinate is always the full 32 bytes.
            'x' => self::b64(str_pad($details['ec']['x'], 32, "\0", STR_PAD_LEFT)),
            'y' => self::b64(str_pad($details['ec']['y'], 32, "\0", STR_PAD_LEFT)),
        ];
    }

    private static function b64(string $value): string
    {
        return $value
            |> base64_encode(...)
            |> (static fn(string $encoded): string => strtr($encoded, '+/', '-_'))
            |> (static fn(string $encoded): string => rtrim($encoded, '='));
    }

    public function proof(string $method, string $url): string
    {
        $claims = [
            'htm' => $method,
            'htu' => preg_replace('/[?#].*$/', '', $url),
            'iat' => time(),
            'jti' => random_bytes(16) |> bin2hex(...),
        ];
        if ($this->nonce !== null) {
            $claims['nonce'] = $this->nonce;
        }
        if ($this->token !== null) {
            $claims['ath'] = self::b64(hash('sha256', $this->token, true));
        }
        $header = ['typ' => 'dpop+jwt', 'alg' => 'ES256', 'jwk' => $this->jwk];
        $message = self::b64(json_encode($header, JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR)) . '.'
            . self::b64(json_encode($claims, JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR));
        self::check(
            openssl_sign($message, $signature, $this->key, OPENSSL_ALGO_SHA256),
            'Cannot sign DPoP proof.',
        );
        // OpenSSL returns a DER sequence of two integers; JWT ES256 needs two 32-byte values.
        self::check(
            ord($signature[0]) === 0x30 && ord($signature[2]) === 0x02,
            'Invalid ECDSA signature.',
        );
        $rLength = ord($signature[3]);
        $r = substr($signature, 4, $rLength);
        $sOffset = 4 + $rLength;
        self::check(ord($signature[$sOffset]) === 0x02, 'Invalid ECDSA signature.');
        $s = substr($signature, $sOffset + 2, ord($signature[$sOffset + 1]));
        $raw = str_pad(ltrim($r, "\0"), 32, "\0", STR_PAD_LEFT)
            . str_pad(ltrim($s, "\0"), 32, "\0", STR_PAD_LEFT);
        self::check(strlen($raw) === 64, 'Invalid ES256 signature size.');
        return $message . '.' . self::b64($raw);
    }

    /**
     * Signs in through `/api/auth/login` as the web app does and keeps the access token for the
     * requests that follow.
     *
     * @return array<array-key,mixed> the signed-in user
     */
    public function signIn(string $email, #[\SensitiveParameter] string $password): array
    {
        $this->token = null;
        [, $login] = $this->request('/api/auth/login', 'POST', ['email' => $email, 'password' => $password, 'totpCode' => '']);
        $token = $login['data']['accessToken'] ?? null;
        self::check(is_string($token) && $token !== '', 'The sign-in returned no access token.');
        $this->token = $token;
        return is_array($login['data']['user'] ?? null) ? $login['data']['user'] : [];
    }

    /** @param array<string,mixed>|null $payload
     * @return array<mixed>
     */
    public function request(
        string $path,
        string $method = 'GET',
        #[\SensitiveParameter]
        ?array $payload = null,
        ?string $destination = null,
    ): array {
        $url = $this->origin . $path;
        for ($attempt = 0; $attempt < 3; $attempt++) {
            $headers = ['DPoP: ' . $this->proof($method, $url), 'Accept: application/json'];
            if ($payload !== null) {
                $headers[] = 'Content-Type: application/json';
            }
            if ($this->token !== null) {
                $headers[] = 'Authorization: DPoP ' . $this->token;
            }
            $exchange = ($this->transport)($method, $url, $headers, $payload === null ? null : json_encode(
                $payload === [] ? new \stdClass() : $payload,
                JSON_THROW_ON_ERROR,
            ));
            self::check(
                $exchange !== null,
                $method . ' ' . $path . ' received no complete response from ' . $this->origin . '.',
            );
            [$response, $responseHeaders] = $exchange;
            try {
                preg_match('/^HTTP\/\S+ (\d+)/', $responseHeaders[0] ?? '', $statusMatch);
                $status = (int) ($statusMatch[1] ?? 0);
                $parsed = [];
                foreach ($responseHeaders as $header) {
                    if (str_contains($header, ':')) {
                        [$name, $value] = explode(':', $header, 2);
                        $parsed[strtolower($name)] = trim($value);
                    }
                }
                $this->nonce = $parsed['dpop-nonce'] ?? $this->nonce;
                if ($status < 200 || $status >= 300) {
                    $detail = (string) stream_get_contents($response, 4096);
                    if (
                        $status >= 400
                        && isset($parsed['dpop-nonce'])
                        && $attempt < 2
                        && (str_contains($detail, 'use_dpop_nonce') || str_contains($detail, 'invalid_dpop_proof'))
                    ) {
                        continue;
                    }
                    throw new \RuntimeException($method . ' ' . $path . ' returned HTTP ' . $status . ': ' . $detail);
                }
                if ($destination === null) {
                    return [
                        $status,
                        json_decode(
                            (string) stream_get_contents($response),
                            true,
                            flags: JSON_THROW_ON_ERROR,
                        ),
                    ];
                }
                $output = fopen($destination, 'wb');
                self::check($output !== false, 'Cannot write playback evidence.');
                $digest = hash_init('sha256');
                $length = 0;
                try {
                    while (!feof($response)) {
                        $remaining = $this->context->remaining();
                        if ($remaining !== null) {
                            stream_set_timeout($response, (int) $remaining, (int) (($remaining - (int) $remaining) * 1_000_000));
                        }
                        $chunk = fread($response, 65536);
                        self::check(
                            $chunk !== false && !stream_get_meta_data($response)['timed_out'],
                            'Audio response timed out.',
                        );
                        self::check(
                            fwrite($output, $chunk) === strlen($chunk),
                            'Cannot write complete playback evidence.',
                        );
                        hash_update($digest, $chunk);
                        $length += strlen($chunk);
                    }
                } finally {
                    fclose($output);
                }
                $declared = $parsed['content-length'] ?? null;
                self::check(
                    $declared === null || $length === (int) $declared,
                    'Audio response ended before Content-Length.',
                );
                return [
                    'status' => $status,
                    'bytes' => $length,
                    'sha256' => hash_final($digest),
                    'contentType' => $parsed['content-type'] ?? null,
                    'contentLength' => $declared,
                    'readToEof' => true,
                ];
            } finally {
                fclose($response);
            }
        }
        throw new \RuntimeException('DPoP nonce negotiation did not complete.');
    }

    /**
     * Sends one HTTP/1.1 request and reads the response head: over TLS verified against the
     * certificate authority for an https origin, over plain TCP for an http one. The socket
     * transport stays open to PHP where allow_url_fopen is off, and it needs no cURL extension,
     * which the tooling runtime does not have.
     *
     * @param list<string> $headers
     * @return array{resource,list<string>}|null the stream at the start of the body and the lines of the head; null when no verified connection returned a complete head
     */
    private function exchange(string $method, string $url, array $headers, ?string $body): ?array
    {
        $target = parse_url($url);
        $secure = ($target['scheme'] ?? null) === 'https';
        $timeout = min(180, $this->context->remaining() ?? 180);
        $stream = @stream_socket_client(
            ($secure ? 'tls://' : 'tcp://') . $target['host'] . ':' . ($target['port'] ?? ($secure ? 443 : 80)),
            timeout: $timeout,
            context: stream_context_create([
                'ssl' => ['verify_peer' => true, 'verify_peer_name' => true] + ($this->ca === null ? [] : ['cafile' => $this->ca]),
            ]),
        );
        if ($stream === false) {
            return null;
        }
        stream_set_timeout($stream, (int) $timeout, (int) (($timeout - (int) $timeout) * 1_000_000));
        $request = $method . ' ' . ($target['path'] ?? '/') . (isset($target['query']) ? '?' . $target['query'] : '') . " HTTP/1.1\r\n"
            . implode("\r\n", [
                'Host: ' . $target['host'] . (isset($target['port']) ? ':' . $target['port'] : ''),
                'Connection: close',
                ...$headers,
                ...($body === null ? [] : ['Content-Length: ' . strlen($body)]),
            ]) . "\r\n\r\n" . $body;
        $head = [];
        $line = false;
        if (fwrite($stream, $request) === strlen($request)) {
            while (($line = fgets($stream)) !== false && ($line = rtrim($line, "\r\n")) !== '') {
                $head[] = $line;
            }
        }
        if ($head === [] || $line !== '') {
            fclose($stream);
            return null;
        }
        // A chunked body carries its own framing; PHP's dechunk filter removes it, as the https:// wrapper does.
        if (array_any($head, static fn(string $line): bool => preg_match('/^transfer-encoding:.*\bchunked\b/i', $line) === 1)) {
            stream_filter_append($stream, 'dechunk', STREAM_FILTER_READ);
        }
        return [$stream, $head];
    }

    private static function check(bool $condition, string $message): void
    {
        if (!$condition) {
            throw new \RuntimeException($message);
        }
    }
}
