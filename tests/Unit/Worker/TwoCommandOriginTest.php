<?php

declare(strict_types=1);

namespace App\Tests\Unit\Worker;

use App\Auth\Domain\Model\OAuth\SignInGrant;
use App\Auth\Domain\Model\OAuth\TokenStanding;
use App\Auth\Domain\Repository\OAuth\AccessTokenRepositoryInterface;
use App\Auth\Infrastructure\Doctrine\Entity\OAuth\AccessTokenEntity;
use App\Auth\Infrastructure\Doctrine\Entity\OAuth\ClientEntity;
use App\Auth\Infrastructure\Doctrine\Entity\UserEntity;
use App\Auth\Infrastructure\Security\OAuth\AccessTokenSigning;
use App\Auth\Infrastructure\Security\OAuth\DpopAwareBearerTokenValidator;
use App\Auth\Infrastructure\Security\OAuth\HmacAccessTokenSigningKey;
use App\Shared\Application\Http\PublicOrigins;
use App\Shared\Domain\Model\PublicId;
use App\Tests\Fixtures\Auth\AccessTokenTestKey;
use App\Tests\Fixtures\TwoCommand\LocalOrigin;
use App\Tests\Fixtures\WebRuntime\HttpExchange;
use App\Tests\Fixtures\WebRuntime\StreamClient;
use App\Transcode\Infrastructure\Auth\HmacStreamAuthAdapter;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\EntityRepository;
use League\OAuth2\Server\Exception\OAuthServerException;
use Nyholm\Psr7\ServerRequest;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Clock\NativeClock;
use Symfony\Component\Process\Process;

final class TwoCommandOriginTest extends TestCase
{
    public function testRelativeAndSignedAbsoluteUrlsStayOnTheDisposableWebService(): void
    {
        $path = '/api/transcode/video/master.m3u8';
        self::assertSame('http://127.0.0.1:9501' . $path, LocalOrigin::resolve($path));
        $signed = (new HmacStreamAuthAdapter('fixture-secret', new PublicOrigins(LocalOrigin::BASE)))->signUrl($path);
        self::assertSame($signed['url'], LocalOrigin::resolve($signed['url']));
        self::assertSame(['-max_redirects', '0', '-i', $signed['url']], LocalOrigin::ffmpegInput($signed['url']));
    }

    public function testFixtureTokenMatchesTheConfiguredLocalResourceServer(): void
    {
        $user = new UserEntity(new PublicId(), 'Fixture listener', 'listener@baander.app', 'unused');
        $repository = $this->createStub(EntityRepository::class);
        $repository->method('findOneBy')->willReturn($user);
        $manager = $this->createStub(EntityManagerInterface::class);
        $manager->method('getRepository')->willReturn($repository);
        $directory = sys_get_temp_dir() . '/baander-origin-' . bin2hex(random_bytes(6));
        self::assertTrue(mkdir($directory, 0700));
        try {
            $tokenKey = AccessTokenTestKey::create($directory, AccessTokenSigning::Hmac);
            $key = new HmacAccessTokenSigningKey($directory . '/access-token.secret');
        } finally {
            array_map(unlink(...), glob($directory . '/*') ?: []);
            rmdir($directory);
        }
        $client = new StreamClient($manager, 'listener@baander.app', $tokenKey,
            LocalOrigin::BASE . '/api/stream/track', SignInGrant::AuthorizationCode, audience: LocalOrigin::BASE);
        $tokens = $this->createStub(AccessTokenRepositoryInterface::class);
        $tokens->method('standingOf')->willReturn(new TokenStanding(SignInGrant::AuthorizationCode, 0));
        $validator = new DpopAwareBearerTokenValidator($key, $tokens, new NativeClock(), LocalOrigin::BASE);
        $request = new ServerRequest('GET', LocalOrigin::BASE . '/api/stream/track', ['Authorization' => 'Bearer ' . $client->accessToken()]);
        self::assertIsString($validator->validateAuthorization($request)->getAttribute('oauth_dpop_jkt'));
        $foreign = new StreamClient($manager, 'listener@baander.app', $tokenKey, LocalOrigin::BASE . '/api/stream/track', SignInGrant::AuthorizationCode);
        $foreignRequest = $request->withHeader('Authorization', 'Bearer ' . $foreign->accessToken());
        try {
            $validator->validateAuthorization($foreignRequest);
            self::fail('The fixture default audience must not authenticate against the local resource server.');
        } catch (OAuthServerException $error) {
            self::assertStringContainsString('audience', $error->getHint());
        }
    }

    public function testFixtureUsesDelegatedClientUnlessConfiguredClientIsSupplied(): void
    {
        $user = new UserEntity(new PublicId(), 'Fixture listener', 'listener@baander.app', 'unused');
        $repository = $this->createStub(EntityRepository::class);
        $repository->method('findOneBy')->willReturn($user);
        $tokens = [];
        $manager = $this->createStub(EntityManagerInterface::class);
        $manager->method('getRepository')->willReturn($repository);
        $manager->method('persist')->willReturnCallback(static function (object $entity) use (&$tokens): void {
            if ($entity instanceof AccessTokenEntity) {
                $tokens[] = $entity;
            }
        });
        $directory = sys_get_temp_dir() . '/baander-origin-' . bin2hex(random_bytes(6));
        self::assertTrue(mkdir($directory, 0700));
        try {
            $tokenKey = AccessTokenTestKey::create($directory, AccessTokenSigning::Hmac);
        } finally {
            array_map(unlink(...), glob($directory . '/*') ?: []);
            rmdir($directory);
        }
        $configured = new ClientEntity(
            new PublicId(), 'Baander', '["https://baander.app/callback"]', firstParty: true,
        );
        new StreamClient($manager, 'listener@baander.app', $tokenKey, LocalOrigin::BASE . '/api/stream/track', SignInGrant::AuthorizationCode);
        new StreamClient($manager, 'listener@baander.app', $tokenKey, LocalOrigin::BASE . '/api/stream/track', SignInGrant::Password, client: $configured);
        self::assertCount(2, $tokens);
        self::assertFalse($tokens[0]->getClient()->isFirstParty());
        self::assertNotSame($configured, $tokens[0]->getClient());
        self::assertSame($configured, $tokens[1]->getClient());
    }

    public function testHttpAndDecoderRefuseRedirects(): void
    {
        $directory = sys_get_temp_dir() . '/baander-origin-redirect-' . bin2hex(random_bytes(6));
        mkdir($directory);
        $reservation = stream_socket_server('tcp://127.0.0.1:0', $number, $error);
        self::assertIsResource($reservation);
        $address = stream_socket_get_name($reservation, false);
        fclose($reservation);
        file_put_contents($directory . '/router.php', '<?php if ($_SERVER["REQUEST_URI"] === "/ready") { echo "ready"; } elseif ($_SERVER["REQUEST_URI"] === "/redirect") { header("Location: /target", true, 302); } else { file_put_contents(__DIR__."/followed", "yes"); echo "redirect target"; }');
        $server = new Process([PHP_BINARY, '-S', $address, $directory . '/router.php']);
        $server->start();
        try {
            $deadline = microtime(true) + 3;
            do {
                $socket = @stream_socket_client('tcp://' . $address, $number, $error, .05);
                if (is_resource($socket)) { fclose($socket); break; }
                usleep(10000);
            } while (microtime(true) < $deadline);
            self::assertIsResource($socket);
            $url = 'http://' . $address . '/redirect';
            $response = (new HttpExchange($url, []))->complete(2);
            self::assertSame(302, $response->status());
            $decoder = new Process(['/usr/bin/ffmpeg', '-v', 'error', '-max_redirects', '0', '-i', $url, '-f', 'null', '-'], timeout: 3);
            $decoder->run();
            self::assertFalse($decoder->isSuccessful());
            self::assertFileDoesNotExist($directory . '/followed');
        } finally {
            $server->stop(1);
            foreach (glob($directory . '/*') ?: [] as $file) { unlink($file); }
            rmdir($directory);
        }
    }

    #[DataProvider('foreignUrls')]
    public function testForeignOrAmbiguousUrlsFailBeforeAnyRequest(string $url): void
    {
        $this->expectException(\RuntimeException::class);
        LocalOrigin::resolve($url);
    }

    /** @return iterable<string,array{string}> */
    public static function foreignUrls(): iterable
    {
        yield 'public origin' => ['https://baander.app/api/transcode/video/master.m3u8'];
        yield 'different port' => ['http://127.0.0.1:9502/api/transcode/video/master.m3u8'];
        yield 'different scheme' => ['https://127.0.0.1:9501/api/transcode/video/master.m3u8'];
        yield 'credentials' => ['http://user:secret@127.0.0.1:9501/api/transcode/video/master.m3u8'];
        yield 'protocol relative' => ['//baander.app/api/transcode/video/master.m3u8'];
        yield 'fragment' => ['http://127.0.0.1:9501/api/transcode/video/master.m3u8#other'];
        yield 'relative segment' => ['master.m3u8'];
    }
}
