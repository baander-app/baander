<?php

declare(strict_types=1);

namespace Baander\DevQualification\Tests;

use Baander\DevQualification\Acceptance\MediaClient;
use Baander\DevQualification\Acceptance\MediaProbe;
use Baander\DevQualification\Acceptance\Support;
use Baander\Process\Execution\CompletionPolicy;
use Baander\Process\Execution\EngineExecutor;
use Baander\Process\Execution\ExecutionContext;
use Baander\Process\Execution\ProcessRunner;
use Baander\Process\Execution\ProcessSpec;
use Baander\Process\Execution\RunningProcess;
use PHPUnit\Framework\TestCase;

final class DevelopmentAcceptanceTest extends TestCase
{
    private EngineExecutor $executor;
    private string $root;

    protected function setUp(): void
    {
        $this->executor = new EngineExecutor(new ExecutionContext(getenv()));
        $this->root = Support::temporary('baander-acceptance-test-');
    }
    protected function tearDown(): void
    {
        $this->executor->close();
        Support::removeTree($this->root);
    }

    private function decode(string $value): string
    {
        return (string) base64_decode(strtr($value, '-_', '+/'), true);
    }

    /** Writes a self-signed certificate for 127.0.0.1 to the test root and returns its private key. */
    private function selfSignedCertificate(): \OpenSSLAsymmetricKey
    {
        $configuration = $this->root . '/openssl.cnf';
        file_put_contents($configuration, "[req]\ndistinguished_name=dn\n[dn]\n[v3]\nsubjectAltName=IP:127.0.0.1\n");
        $key = openssl_pkey_new(['private_key_bits' => 2048, 'private_key_type' => OPENSSL_KEYTYPE_RSA]);
        self::assertNotFalse($key);
        $request = openssl_csr_new(['commonName' => '127.0.0.1'], $key, ['config' => $configuration]);
        self::assertNotFalse($request);
        $certificate = openssl_csr_sign($request, null, $key, 1, ['config' => $configuration, 'x509_extensions' => 'v3']);
        self::assertNotFalse($certificate);
        openssl_x509_export_to_file($certificate, $this->root . '/certificate.pem');
        return $key;
    }

    /**
     * Starts the media server fixture, over TLS with the test root's certificate or over plain TCP.
     *
     * @return array{RunningProcess, string} the server and its port
     */
    private function mediaServer(string ...$mode): array
    {
        $server = $this->executor->start(new ProcessSpec(
            [PHP_BINARY, dirname(__DIR__, 3) . '/packages/baander-dev-qualification/tests/Fixtures/media-server.php', $this->root, ...$mode],
            environment: getenv(),
            timeout: 20,
            processGroup: true,
        ));
        $deadline = Support::now() + 5;
        while (!is_file($this->root . '/port') && Support::now() < $deadline) {
            $server->pump();
            usleep(10000);
        }
        self::assertFileExists($this->root . '/port');
        return [$server, trim((string) file_get_contents($this->root . '/port'))];
    }

    public function testDpopProofHasVerifiableEs256SignatureAndBoundClaims(): void
    {
        $client = new MediaClient('https://media.baander.app/', '/unused', $this->executor->context);
        $client->token = 'private-test-token';
        [$header, $claims, $signature] = explode('.', $client->proof('POST', 'https://media.baander.app/api/song?private=query#fragment'));
        $decodedHeader = json_decode($this->decode($header), true, flags: JSON_THROW_ON_ERROR);
        $decodedClaims = json_decode($this->decode($claims), true, flags: JSON_THROW_ON_ERROR);
        self::assertSame(['typ' => 'dpop+jwt', 'alg' => 'ES256', 'jwk' => $client->jwk], $decodedHeader);
        self::assertSame('POST', $decodedClaims['htm']);
        self::assertSame('https://media.baander.app/api/song', $decodedClaims['htu']);
        $tokenDigest = base64_encode(hash('sha256', 'private-test-token', true));
        $expectedAth = rtrim(strtr($tokenDigest, '+/', '-_'), '=');
        self::assertSame($expectedAth, $decodedClaims['ath']);
        self::assertLessThanOrEqual(1, abs(time() - $decodedClaims['iat']));
        $point = "\x04" . $this->decode($client->jwk['x']) . $this->decode($client->jwk['y']);
        $public = hex2bin('3059301306072a8648ce3d020106082a8648ce3d030107034200') . $point;
        $pem = "-----BEGIN PUBLIC KEY-----\n" . chunk_split(base64_encode($public), 64, "\n") . "-----END PUBLIC KEY-----\n";
        $raw = $this->decode($signature);
        self::assertSame(64, strlen($raw));
        $integer = static function (string $value): string {
            $value = ltrim($value, "\0");
            if (ord($value[0]) >= 128) {
                $value = "\0" . $value;
            }
            return "\x02" . chr(strlen($value)) . $value;
        };
        $pair = $integer(substr($raw, 0, 32)) . $integer(substr($raw, 32));
        self::assertSame(
            1,
            openssl_verify($header . '.' . $claims, "\x30" . chr(strlen($pair)) . $pair, $pem, OPENSSL_ALGO_SHA256),
        );
    }

    /**
     * OpenSSL reports an EC coordinate without its leading zero bytes, so about one P-256 key in
     * 128 has a coordinate shorter than 32 bytes. A JWK coordinate is the full 32 bytes (RFC 7518),
     * and a key whose point cannot be rebuilt fails every proof. Two thousand keys leave such a
     * defect about one chance in six million to pass unseen.
     */
    public function testDpopKeyCoordinatesAreTheFullThirtyTwoBytes(): void
    {
        for ($i = 0; $i < 2000; ++$i) {
            $jwk = (new MediaClient('https://media.baander.app/', '/unused', $this->executor->context))->jwk;
            self::assertSame([32, 32], [strlen($this->decode($jwk['x'])), strlen($this->decode($jwk['y']))]);
        }
    }

    public function testVerifiedHttpsNegotiatesNonceAndReadsAudioToEof(): void
    {
        $key = $this->selfSignedCertificate();
        openssl_pkey_export_to_file($key, $this->root . '/key.pem');
        $runner = new ProcessRunner();
        $server = $runner->start(new ProcessSpec(
            [PHP_BINARY, dirname(__DIR__, 3) . '/packages/baander-dev-qualification/tests/Fixtures/media-server.php', $this->root],
            environment: getenv(),
            timeout: 20,
            processGroup: true,
        ));
        try {
            $deadline = Support::now() + 5;
            while (!is_file($this->root . '/port') && Support::now() < $deadline) {
                $server->pump();
                usleep(10000);
            }
            self::assertFileExists($this->root . '/port');
            $origin = 'https://127.0.0.1:' . trim((string) file_get_contents($this->root . '/port'));
            $client = new MediaClient($origin, $this->root . '/certificate.pem', $this->executor->context);
            self::assertSame([200, ['authenticated' => true]], $client->request('/nonce', 'POST', []));
            $requestText = (string) file_get_contents($this->root . '/request-1');
            self::assertStringEndsWith('{}', $requestText);
            preg_match('/^DPoP: (.+)$/m', $requestText, $proof);
            $claims = json_decode($this->decode(explode('.', trim($proof[1]))[1]), true, flags: JSON_THROW_ON_ERROR);
            self::assertSame('qualified-nonce', $claims['nonce']);
            $result = $client->request('/audio', destination: $this->root . '/audio.flac');
            self::assertSame(strlen("audio\0bytes"), $result['bytes']);
            self::assertSame(hash('sha256', "audio\0bytes"), $result['sha256']);
            self::assertTrue($result['readToEof']);
            try {
                $client->request('/truncated', destination: $this->root . '/truncated.flac');
                self::fail('Truncated Content-Length was accepted.');
            } catch (\RuntimeException $error) {
                self::assertSame('Audio response ended before Content-Length.', $error->getMessage());
            }
            self::assertSame(0, $runner->wait($server)->exitCode);
        } finally {
            $server->dispose();
        }
    }

    public function testAPlainHttpOriginExchangesOverTcpAndBindsTheProofToItsUrl(): void
    {
        [$server, $port] = $this->mediaServer('plain');
        try {
            $client = new MediaClient('http://127.0.0.1:' . $port, null, $this->executor->context);
            self::assertSame([200, ['authenticated' => true]], $client->request('/nonce?private=query', 'POST', []));
            $requestText = (string) file_get_contents($this->root . '/request-1');
            self::assertStringStartsWith("POST /nonce?private=query HTTP/1.1\r\nHost: 127.0.0.1:" . $port . "\r\n", $requestText);
            preg_match('/^DPoP: (.+)$/m', $requestText, $proof);
            $claims = json_decode($this->decode(explode('.', trim($proof[1]))[1]), true, flags: JSON_THROW_ON_ERROR);
            self::assertSame(['POST', 'http://127.0.0.1:' . $port . '/nonce', 'qualified-nonce'], [$claims['htm'], $claims['htu'], $claims['nonce']]);
        } finally {
            $this->executor->stop($server);
        }
    }

    public function testAnHttpsOriginWithoutACertificateAuthorityVerifiesThePeerAgainstTheSystemStore(): void
    {
        openssl_pkey_export_to_file($this->selfSignedCertificate(), $this->root . '/key.pem');
        [$server, $port] = $this->mediaServer();
        try {
            $origin = 'https://127.0.0.1:' . $port;
            $trusting = new MediaClient($origin, $this->root . '/certificate.pem', $this->executor->context);
            self::assertSame([200, ['authenticated' => true]], $trusting->request('/nonce', 'POST', []), 'The server answers a client that trusts its certificate.');
            $system = new MediaClient($origin, null, $this->executor->context);
            try {
                $system->request('/nonce', 'POST', []);
                self::fail('A self-signed certificate passed the system trust store.');
            } catch (\RuntimeException $error) {
                self::assertSame('POST /nonce received no complete response from ' . $origin . '.', $error->getMessage());
            }
            self::assertFileDoesNotExist($this->root . '/request-2', 'The refused handshake carried no request.');
        } finally {
            $this->executor->stop($server);
        }
    }

    public function testAnOriginMustBeHttpOrHttps(): void
    {
        $this->expectExceptionMessage('The deployment origin must be an HTTP or HTTPS origin.');
        new MediaClient('ftp://media.baander.app', null, $this->executor->context);
    }

    public function testAudioOracleRequiresTheCompleteNonSilentEightSecondTone(): void
    {
        $fixture = $this->root . '/tone.flac';
        $this->executor->run(new ProcessSpec([
            'ffmpeg',
            '-v',
            'error',
            '-f',
            'lavfi',
            '-i',
            'sine=frequency=440:sample_rate=48000:duration=8',
            '-c:a',
            'flac',
            $fixture,
        ], processGroup: true), new CompletionPolicy([0]));
        $result = new MediaProbe($this->executor, $this->executor->context)->decodedAudio($fixture);
        self::assertSame('flac', $result['codec']);
        self::assertSame(64000, $result['decodedSamples']);
        self::assertTrue($result['nonSilent']);
        $short = $this->root . '/short.flac';
        $this->executor->run(new ProcessSpec([
            'ffmpeg',
            '-v',
            'error',
            '-f',
            'lavfi',
            '-i',
            'sine=frequency=440:sample_rate=48000:duration=1',
            '-c:a',
            'flac',
            $short,
        ], processGroup: true), new CompletionPolicy([0]));
        $this->expectExceptionMessage('Audio did not decode the complete eight second tone:');
        new MediaProbe($this->executor, $this->executor->context)->decodedAudio($short);
    }

    public function testMediaProbeRejectsSymlinkedFixtureBeforeAnyWrite(): void
    {
        file_put_contents($this->root . '/disposable-qualification', 'owned');
        mkdir($this->root . '/media');
        file_put_contents($this->root . '/outside.flac', 'unchanged');
        symlink($this->root . '/outside.flac', $this->root . '/media/workflow-qualification-tone.flac');
        try {
            new MediaProbe($this->executor, $this->executor->context)->qualify(['workspace' => $this->root, 'state-root' => $this->root . '/state', 'instance' => 'persistent']);
            self::fail('Symlinked source fixture was accepted.');
        } catch (\RuntimeException $error) {
            $message = $error->getMessage();
            self::assertStringContainsString('symlink', strtolower($message));
            self::assertSame('unchanged', file_get_contents($this->root . '/outside.flac'));
        }
    }

    public function testExistingWorkspaceIsRejectedBeforeDockerOrStateMutation(): void
    {
        $state = $this->root . '/state';
        $result = $this->executor->run(new ProcessSpec([
            PHP_BINARY,
            dirname(__DIR__, 3) . '/scripts/dev_environment_acceptance.php',
            '--workspace',
            $this->root,
            '--state-root',
            $state,
        ], processGroup: true), new CompletionPolicy(null));
        self::assertSame(1, $result->exitCode);
        self::assertStringContainsString('Select a new workspace', $result->stderr);
        self::assertDirectoryDoesNotExist($state);
    }
}
