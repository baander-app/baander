<?php

declare(strict_types=1);

namespace App\Tests\Functional\Catalog\Interface\Controller;

use App\Catalog\Application\Port\MovieDiscoveryReadInterface;
use App\Shared\Domain\Model\SearchOptions;
use App\Shared\Domain\Model\SearchResult;
use App\Shared\Domain\ValueObject\LibraryReadScope;
use App\Tests\Functional\TestCase;
use PHPUnit\Framework\MockObject\MockObject;

final class MovieDiscoveryControllerTest extends TestCase
{
    private MovieDiscoveryReadInterface&MockObject $movies;

    protected function setUp(): void
    {
        parent::setUp();
        $this->movies = $this->createMock(MovieDiscoveryReadInterface::class);
        static::getContainer()->set(MovieDiscoveryReadInterface::class, $this->movies);
    }

    public function testDiscoveryHasACompleteEmptyStateAndPrivateCaching(): void
    {
        $member = $this->createTestUser();
        $empty = ['featured' => null, 'recentlyAdded' => [], 'genres' => [], 'franchises' => []];
        $this->movies->expects(self::once())->method('discovery')->with(self::isInstanceOf(LibraryReadScope::class), $member->getId())->willReturn($empty);
        $response = $this->authenticatedRequest('GET', '/api/movies/discovery', $member);
        self::assertSame($empty, $this->assertJsonResponse($response, 200)['data']);
        self::assertStringContainsString('no-store', (string) $response->headers->get('Cache-Control'));
    }

    public function testFranchiseListHonorsQueryAndPage(): void
    {
        $member = $this->createTestUser();
        $franchise = ['collectionId' => 42, 'name' => 'Night Signal', 'count' => 2, 'posterUrl' => null];
        $this->movies->expects(self::once())->method('franchises')->willReturnCallback(static function (SearchOptions $options): SearchResult {
            self::assertSame('Night', $options->getQuery());
            self::assertSame(2, $options->getOffset());
            self::assertSame(2, $options->getLimit());

            return SearchResult::create([['collectionId' => 42, 'name' => 'Night Signal', 'count' => 2, 'posterUrl' => null]], 3);
        });
        $data = $this->assertJsonResponse($this->authenticatedRequest('GET', '/api/movies/franchises?q=Night&page=2&limit=2', $member), 200);
        self::assertEquals([$franchise], $data['data']);
        self::assertSame(3, $data['meta']['total']);
    }

    public function testUnknownFranchiseReturnsNotFound(): void
    {
        $member = $this->createTestUser();
        $this->movies->expects(self::once())->method('franchise')->willReturn(null);
        $this->assertJsonResponse($this->authenticatedRequest('GET', '/api/movies/franchises/42', $member), 404, 'error');
    }
}
