<?php

declare(strict_types=1);

namespace App\Tests\Unit\Catalog\Domain\Model;

use App\Catalog\Domain\Model\PersonalMovieCollection;
use App\Shared\Domain\Model\PublicId;
use App\Shared\Domain\Model\Uuid;
use PHPUnit\Framework\TestCase;

final class PersonalMovieCollectionTest extends TestCase
{
    public function testVisibleReorderPreservesHiddenSlots(): void
    {
        $collection = PersonalMovieCollection::create(Uuid::v7(), 'Friday Picks');
        $first = new PublicId();
        $hidden = new PublicId();
        $last = new PublicId();
        $collection->add($first);
        $collection->add($hidden);
        $collection->add($last);
        $collection->reorder([$last, $first], [$first, $last]);

        self::assertSame([$last->toString(), $hidden->toString(), $first->toString()], $collection->movieIds());
    }

    public function testMembershipIsUniqueAndRemovingItLeavesOtherEntries(): void
    {
        $collection = PersonalMovieCollection::create(Uuid::v7(), 'Friday Picks');
        $first = new PublicId();
        $second = new PublicId();
        $collection->add($first);
        $collection->add($first);
        $collection->add($second);
        $collection->remove($first);

        self::assertSame([$second->toString()], $collection->movieIds());
    }

    public function testReorderRejectsAnIncompleteVisibleSet(): void
    {
        $collection = PersonalMovieCollection::create(Uuid::v7(), 'Friday Picks');
        $first = new PublicId();
        $second = new PublicId();
        $collection->add($first);
        $collection->add($second);

        $this->expectException(\InvalidArgumentException::class);
        $collection->reorder([$first], [$first, $second]);
    }
}
