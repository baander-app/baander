<?php

declare(strict_types=1);

namespace App\Tests\Unit\Notification\Application\Service;

use App\Auth\Application\Port\EmailReachInterface;
use App\Notification\Application\Service\OfferedChoices;
use App\Notification\Domain\ValueObject\NotificationCategory;
use App\Notification\Domain\ValueObject\NotificationChannel;
use App\Shared\Application\Port\SystemSettingsPortInterface;
use App\Shared\Domain\Model\Uuid;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;

final class OfferedChoicesTest extends TestCase
{
    #[TestWith(['smtp://mail.baander.app', true, true])]
    #[TestWith(['smtp://mail.baander.app', false, false])]
    #[TestWith(['null://null', true, false])]
    #[TestWith([null, true, false])]
    public function testEmailIsOfferedWhereAnEmailArrives(?string $mailer, bool $isReachable, bool $isOffered): void
    {
        $reach = $this->createStub(EmailReachInterface::class);
        $reach->method('isReachable')->willReturn($isReachable);

        $choices = new OfferedChoices($reach, $this->createStub(SystemSettingsPortInterface::class), $mailer)->of(Uuid::generate());

        self::assertSame($isOffered, $choices(NotificationCategory::Podcasts, NotificationChannel::Email));
        self::assertTrue($choices(NotificationCategory::Podcasts, NotificationChannel::InApp));
    }
}
