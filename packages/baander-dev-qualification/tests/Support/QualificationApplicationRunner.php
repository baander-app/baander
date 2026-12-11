<?php

declare(strict_types=1);

namespace Baander\DevQualification\Tests\Support;

use Baander\DevQualification\Fixtures\Qualification\Dataset;
use Baander\Process\Execution\CommandExecutor;
use Baander\Process\Execution\CompletionPolicy;
use Baander\Process\Execution\ProcessResult;
use Baander\Process\Execution\ProcessSpec;
use Baander\Process\Execution\RunningProcess;

/**
 * A deployment for the qualification's application helper: the Docker commands it runs and, through
 * `exchange`, the HTTP requests it sends to the deployment's origin. Both record what they receive.
 */
final class QualificationApplicationRunner implements CommandExecutor
{
    public const string ACCESS_TOKEN = 'fixture-access-token';
    public const string NONCE = 'fixture-dpop-nonce';
    /** @var list<ProcessSpec> */
    public array $calls = [];
    /** @var list<array{method:string,url:string,headers:list<string>,body:?string}> */
    public array $requests = [];
    /** @var array<string,array{int,string}> A response per request, keyed by method and path, that replaces the deployment's answer. */
    public array $responses = [];
    public bool $wrongVolume = false;
    public bool $missingCatalog = false;
    public bool $fail = false;
    public bool $changedLibrary = false;
    public bool $missingQueues = false;
    /** Whether answers carry the server's DPoP nonce, without which a refused proof cannot be retried. */
    public bool $nonceHeader = true;
    private int $user = 0;
    /** @var list<array<string,string>> */
    private array $libraries = [];

    public function run(ProcessSpec $command, CompletionPolicy $policy = new CompletionPolicy()): ProcessResult
    {
        $this->calls[] = $command;
        $args = $command->argv;
        $output = '{}';
        if (in_array('ps', $args, true)) {
            $output = str_repeat(in_array('web', $args, true) ? 'a' : 'b', 64);
        } elseif (in_array('inspect', $args, true)) {
            $web = in_array(str_repeat('a', 64), $args, true);
            $output = json_encode([['Id' => str_repeat($web ? 'a' : 'b', 64), 'Image' => 'sha256:' . str_repeat($web ? 'a' : 'b', 64), 'State' => ['Running' => true], 'Config' => ['Labels' => ['org.baander.preset.owner' => 'fixture-owner']], 'Mounts' => [['Type' => 'volume', 'Name' => $this->wrongVolume ? 'wrong-volume' : 'fixture-media', 'Destination' => '/storage/media', 'RW' => false]]]], JSON_THROW_ON_ERROR);
        } elseif (in_array('app:user:create', $args, true)) {
            $output = json_encode(['publicId' => str_repeat('B', 21), 'email' => $args[array_search('--', $args, true) + 1], 'roles' => ['ROLE_SUPER_ADMIN']], JSON_THROW_ON_ERROR);
        } elseif (in_array('psql', $args, true)) {
            $output = $this->query($command->stdin ?? '');
        }
        if (in_array('EVAL', $args, true)) {
            $output = $this->missingQueues ? '{"now":1796980223123,"queues":{}}' : json_encode(['now' => 1_796_980_223_123, 'queues' => [
                'messages' => ['state' => 'known', 'lag' => 0, 'pending' => 0, 'due' => 0, 'future' => 0, 'firstUnread' => '1796980221123-0'],
                'scheduler_occurrences' => ['state' => 'uninitialized', 'due' => 1, 'future' => 0, 'dueScore' => '1796980220123'],
            ]], JSON_THROW_ON_ERROR);
        }
        return new ProcessResult($this->fail ? 1 : 0, null, false, false, $output, $this->fail ? 'private-secret' : '', .01);
    }

    /**
     * Answers one request as the deployment's web server would. A sign-in whose proof lacks the
     * server's DPoP nonce is asked to retry with it, as the server asks.
     *
     * @param list<string> $headers
     * @return array{resource, list<string>}
     */
    public function exchange(string $method, string $url, array $headers, ?string $body): array
    {
        $this->requests[] = ['method' => $method, 'url' => $url, 'headers' => $headers, 'body' => $body];
        $path = (string) parse_url($url, PHP_URL_PATH);
        $payload = $body === null ? [] : json_decode($body, true, flags: JSON_THROW_ON_ERROR);
        [$status, $document] = $this->responses[$method . ' ' . $path] ?? match (true) {
            $method === 'POST' && $path === '/api/auth/login' => self::proofNonce($headers) === self::NONCE
                ? [200, ['data' => ['accessToken' => self::ACCESS_TOKEN, 'user' => ['email' => $payload['email']]]]]
                : [401, ['error' => 'use_dpop_nonce']],
            $method === 'POST' && $path === '/api/admin/users' => [201, ['data' => ['publicId' => str_repeat('U', 20) . ++$this->user, 'email' => $payload['email'], 'name' => $payload['name'], 'roles' => $payload['roles']]]],
            $method === 'POST' && $path === '/api/libraries' => [201, ['data' => $this->library($payload)]],
            $method === 'PUT' && preg_match('~^/api/admin/users/[^/]+/libraries/([^/]+)$~D', $path, $grant) === 1 => [200, ['data' => ['libraryId' => $grant[1], 'granted' => true]]],
            $method === 'POST' && preg_match('~^/api/libraries/([^/]+)/scan$~D', $path, $scan) === 1 => [202, ['data' => ['publicId' => $scan[1], 'scanStatus' => 'pending']]],
            $method === 'POST' && $path === '/api/admin/metadata/trigger-sync' => [200, ['data' => ['jobsDispatched' => 5]]],
            default => [404, ['error' => ['message' => 'Not found']]],
        };
        $content = is_string($document) ? $document : json_encode($document, JSON_THROW_ON_ERROR);
        $stream = fopen('php://memory', 'w+b');
        if ($stream === false) {
            throw new \RuntimeException('Cannot open the response body.');
        }
        fwrite($stream, $content);
        rewind($stream);
        return [$stream, ['HTTP/1.1 ' . $status . ' Fixture', 'Content-Type: application/json', ...($this->nonceHeader ? ['DPoP-Nonce: ' . self::NONCE] : [])]];
    }

    /** @return list<string> the HTTP requests as method and path, in the order sent */
    public function routes(): array
    {
        return array_map(static fn(array $request): string => $request['method'] . ' ' . parse_url($request['url'], PHP_URL_PATH), $this->requests);
    }

    /**
     * @param array<string,mixed> $payload
     * @return array<string,string>
     */
    private function library(array $payload): array
    {
        $index = count($this->libraries);
        // Generated public IDs may begin with a dash; the first library's does.
        $library = ['id' => sprintf('00000000-0000-4000-8000-%012d', $index), 'publicId' => ($index === 0 ? '-' : 'L') . str_repeat('L', 19) . $index, 'path' => $payload['path'], 'type' => $payload['type']];
        $this->libraries[] = $library;
        return $library;
    }

    /** @param list<string> $headers */
    private static function proofNonce(array $headers): ?string
    {
        $proof = array_find($headers, static fn(string $header): bool => str_starts_with($header, 'DPoP: '));
        if ($proof === null) {
            return null;
        }
        $claims = explode('.', substr($proof, 6))[1] ?? '';
        $encoded = base64_decode(strtr($claims, '-_', '+/'), true);
        $decoded = json_decode((string) $encoded, true);
        return is_array($decoded) && is_string($decoded['nonce'] ?? null) ? $decoded['nonce'] : null;
    }

    private function query(string $sql): string
    {
        if (str_contains($sql, 'FROM oauth_clients')) {
            return '[{"clientId":"baander_dev_spa_00001","firstParty":true,"passwordClient":true,"revoked":false}]';
        }
        if (str_contains($sql, 'statement_timestamp()')) {
            return '[{"epochSeconds":1796980223.5}]';
        }
        if (str_contains($sql, 'FROM job_monitors')) {
            $jobs = array_map(static fn(int $index): array => ['jobId' => 'library-sync-' . $index, 'status' => 'finished'], range(1, 3));
            return json_encode($jobs, JSON_THROW_ON_ERROR);
        }
        if (str_contains($sql, 'playback_catalog')) {
            $rows = [];
            if (!$this->missingCatalog) {
                foreach (array_merge(array_slice(Dataset::plan('fixture-run')['files'], 0, 2), array_slice(Dataset::plan('fixture-run')['files'], 2000, 8)) as $file) {
                    $rows[] = ['path' => '/storage/media/' . $file['path'], 'title' => $file['title'], 'songPublicId' => $file['kind'] === 'song' ? str_repeat('S', 21) : null, 'albumPublicId' => $file['kind'] === 'song' ? str_repeat('A', 21) : null, 'moviePublicId' => $file['kind'] !== 'song' ? str_repeat('M', 21) : null, 'videoPublicId' => $file['kind'] !== 'song' ? str_repeat('V', 21) : null];
                }
            }
            return json_encode($rows, JSON_THROW_ON_ERROR);
        }
        $libraries = $this->libraries;
        if ($this->changedLibrary) {
            $libraries[0]['path'] = '/storage/media/another-run/music';
        }
        return json_encode($libraries, JSON_THROW_ON_ERROR);
    }

    public function start(ProcessSpec $command): RunningProcess
    {
        throw new \LogicException('Unexpected start');
    }
    public function wait(RunningProcess $process, CompletionPolicy $policy = new CompletionPolicy()): ProcessResult
    {
        throw new \LogicException('Unexpected wait');
    }
    public function stop(RunningProcess $process, int $signal = 15): ProcessResult
    {
        throw new \LogicException('Unexpected stop');
    }
}
