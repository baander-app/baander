<?php

declare(strict_types=1);

namespace App\Tests\Integration;

use App\Transcode\Infrastructure\Auth\HmacStreamAuthAdapter;
use App\Transcode\Interface\Security\SignedStreamRequest;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestStack;

final class StreamSigningOriginTest extends KernelTestCase
{
    /** @var array<string, mixed> */
    private array $savedEnv;
    /** @var array<string, mixed> */
    private array $savedServer;

    protected function setUp(): void
    {
        $this->savedEnv = $_ENV;
        $this->savedServer = $_SERVER;
    }

    protected function tearDown(): void
    {
        self::ensureKernelShutdown();
        $_ENV = $this->savedEnv;
        $_SERVER = $this->savedServer;
        parent::tearDown();
    }

    public function testConfiguredSignerUsesTheApplicationOriginWithItsSchemeAndPortOutsideARequest(): void
    {
        $signer = $this->signer('https://media.baander.app:8443', 'http://192.168.1.20:8080');
        $path = '/api/transcode/job/master.m3u8?generation=3';

        $signed = $signer->signUrl($path, 120);

        self::assertStringStartsWith('https://media.baander.app:8443' . $path . '&sig=', $signed['url']);
        $request = Request::create($signed['url']);
        self::assertSame('/api/transcode/job/master.m3u8', $request->getPathInfo());
        self::assertTrue(new SignedStreamRequest($signer)->isValid($request));
    }

    public function testConfiguredSignerUsesTheOriginOfTheRequestOnlyWhenTheServerListsIt(): void
    {
        $signer = $this->signer('https://media.baander.app', 'http://192.168.1.20:8080,https://home.baander.app');
        $requests = self::getContainer()->get(RequestStack::class);
        $path = '/api/transcode/job/master.m3u8?generation=3';

        $origins = [];
        foreach ([
            'https://media.baander.app', 'http://192.168.1.20:8080', 'https://home.baander.app',
            'https://unlisted.baander.app', 'http://192.168.1.20:9090', 'https://192.168.1.20:8080',
        ] as $origin) {
            $requests->push(Request::create($origin . '/api/stream/delivery', 'POST'));
            $signed = $signer->signUrl($path, 120)['url'];
            $requests->pop();
            self::assertTrue(new SignedStreamRequest($signer)->isValid(Request::create($signed)));
            $origins[$origin] = strstr($signed, '/api/', true);
        }

        self::assertSame([
            'https://media.baander.app' => 'https://media.baander.app',
            'http://192.168.1.20:8080' => 'http://192.168.1.20:8080',
            'https://home.baander.app' => 'https://home.baander.app',
            'https://unlisted.baander.app' => 'https://media.baander.app',
            'http://192.168.1.20:9090' => 'https://media.baander.app',
            'https://192.168.1.20:8080' => 'https://media.baander.app',
        ], $origins);
    }

    private function signer(string $url, string $extraOrigins): HmacStreamAuthAdapter
    {
        $_ENV['APP_URL'] = $_SERVER['APP_URL'] = $url;
        $_ENV['AUTH_EXTRA_ORIGINS'] = $_SERVER['AUTH_EXTRA_ORIGINS'] = $extraOrigins;
        self::bootKernel();

        return self::getContainer()->get(HmacStreamAuthAdapter::class);
    }
}
