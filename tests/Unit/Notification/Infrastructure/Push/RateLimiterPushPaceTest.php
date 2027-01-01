<?php

declare(strict_types=1);

namespace App\Tests\Unit\Notification\Infrastructure\Push;

use App\Notification\Domain\ValueObject\NotificationCategory;
use App\Notification\Infrastructure\Push\RateLimiterPushPace;
use App\Shared\Domain\Model\Uuid;
use PHPUnit\Framework\TestCase;
use Symfony\Component\RateLimiter\RateLimiterFactory;
use Symfony\Component\RateLimiter\Storage\InMemoryStorage;

final class RateLimiterPushPaceTest extends TestCase
{
    public function testEachMemberGetsSoManyOfWhatOthersRaiseAndEverythingElse(): void
    {
        $pace = new RateLimiterPushPace(new RateLimiterFactory(['id' => 'push', 'policy' => 'sliding_window', 'limit' => 2, 'interval' => '10 minutes'], new InMemoryStorage()));
        [$ghita, $ove] = [Uuid::generate(), Uuid::generate()];
        $asked = static fn (Uuid $member, NotificationCategory $category): array => array_map(static fn (): bool => $pace->allows($member, $category), range(1, 3));

        self::assertSame([true, true, false], $asked($ghita, NotificationCategory::Party));
        self::assertSame([true, true, false], $asked($ove, NotificationCategory::Party));
        foreach ([NotificationCategory::Podcasts, NotificationCategory::Security, NotificationCategory::BackgroundJobs] as $raisedByTheServer) {
            self::assertSame([true, true, true], $asked($ghita, $raisedByTheServer));
        }
    }
}
