<?php

declare(strict_types=1);

namespace App\Tests\Unit\Auth\Application\Service;

use App\Auth\Application\Service\WebSocketOriginPolicy;
use App\Shared\Application\Http\PublicOrigins;
use PHPUnit\Framework\TestCase;

final class WebSocketOriginPolicyTest extends TestCase
{
    public function testDefaultUsesSerializedApplicationOriginRatherThanItsPathOrDefaultPort(): void
    {
        $policy = new WebSocketOriginPolicy(new PublicOrigins('https://BAANDER.app:443/application/path'));
        self::assertSame(['https://baander.app'], $policy->allowedOrigins());
        self::assertTrue($policy->allows('https://baander.app'));
        foreach (['', 'null', 'https://foreign.baander.app', 'https://baander.app/', 'https://baander.app:443', 'https://baander.app/path', 'https://baander.app#', "https://baander.app\n", 'https://user@baander.app'] as $origin) {
            self::assertFalse($policy->allows($origin), $origin);
        }
    }

    public function testEveryPublicOriginMayOpenTheSocket(): void
    {
        $policy = new WebSocketOriginPolicy(new PublicOrigins('https://baander.app', ['http://192.168.1.10:9501', 'https://home.baander.app/']));
        self::assertSame(['https://baander.app', 'http://192.168.1.10:9501', 'https://home.baander.app'], $policy->allowedOrigins());
        self::assertTrue($policy->allows('http://192.168.1.10:9501'));
        self::assertFalse($policy->allows('https://192.168.1.10:9501'));
        self::assertFalse($policy->allows('http://192.168.1.10'));
    }

    public function testAConfiguredListReplacesThePublicOrigins(): void
    {
        $origins = new PublicOrigins('https://baander.app', ['http://192.168.1.10:9501']);
        $listed = new WebSocketOriginPolicy($origins, ['https://home.baander.app']);
        self::assertTrue($listed->allows('https://home.baander.app'));
        self::assertFalse($listed->allows('https://baander.app'));
        self::assertFalse(new WebSocketOriginPolicy($origins, [])->allows('https://baander.app'));
    }

    public function testExplicitPortAndIpv6AreSerializedWithoutLosingThePort(): void
    {
        $policy = new WebSocketOriginPolicy(new PublicOrigins('https://[::1]:8443/application'));
        self::assertTrue($policy->allows('https://[::1]:8443'));
        self::assertFalse($policy->allows('https://[::1]'));
    }

    public function testConfiguredOriginMustNotContainCredentialsOrAPath(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        new WebSocketOriginPolicy(new PublicOrigins('https://baander.app'), ['https://baander.app/path']);
    }
}
