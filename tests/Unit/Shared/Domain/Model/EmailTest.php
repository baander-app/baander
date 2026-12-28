<?php

declare(strict_types=1);

namespace App\Tests\Unit\Shared\Domain\Model;

use App\Shared\Domain\Model\Email;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;

final class EmailTest extends TestCase
{
    public function testFromStringWithValidEmail(): void
    {
        $email = Email::fromString('user@baander.app');

        $this->assertSame('user@baander.app', $email->toString());
    }

    public function testEqualsReturnsTrueForSameEmail(): void
    {
        $a = Email::fromString('user@baander.app');
        $b = Email::fromString('user@baander.app');

        $this->assertTrue($a->equals($b));
    }

    public function testEqualsReturnsFalseForDifferentEmail(): void
    {
        $a = Email::fromString('user@baander.app');
        $b = Email::fromString('other@baander.app');

        $this->assertFalse($a->equals($b));
    }

    public function testToStringReturnsLowercaseEmail(): void
    {
        $email = Email::fromString('user@baander.app');

        $this->assertSame('user@baander.app', (string) $email);
    }

    public function testJsonSerializeReturnsLowercaseEmail(): void
    {
        $email = Email::fromString('user@baander.app');

        $this->assertSame('user@baander.app', $email->jsonSerialize());
    }

    public function testFromStringNormalizesCaseToLowerCase(): void
    {
        $email = Email::fromString('Foo@Bar.COM');

        $this->assertSame('foo@bar.com', $email->toString());
    }

    public function testDomainReturnsDomainPart(): void
    {
        $email = Email::fromString('user@baander.app');

        $this->assertSame('baander.app', $email->domain());
    }

    #[TestWith(["\"a\\\r\\\nb\"@baander.app"], 'line break behind backslashes')]
    #[TestWith(["\"a\\\nb\"@baander.app"], 'line feed behind a backslash')]
    #[TestWith(["\"a\\\x00b\"@baander.app"], 'null byte behind a backslash')]
    #[TestWith(["\"a\x7Fb\"@baander.app"], 'delete character')]
    #[TestWith(["\"a\r\nb\"@baander.app"], 'bare line break')]
    public function testControlCharactersAreRefused(string $address): void
    {
        $this->expectException(\InvalidArgumentException::class);

        Email::fromString($address);
    }

    public function testFromStringWithEmptyStringThrows(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('"" is not a valid email address.');

        Email::fromString('');
    }

    public function testFromStringWithInvalidEmailThrows(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('"not-an-email" is not a valid email address.');

        Email::fromString('not-an-email');
    }

    public function testFromStringWithOnlyDomainThrows(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('"@domain" is not a valid email address.');

        Email::fromString('@domain');
    }

    public function testFromStringWithOnlyLocalPartThrows(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('"user@" is not a valid email address.');

        Email::fromString('user@');
    }
}
