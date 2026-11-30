<?php

declare(strict_types=1);

namespace App\Tests\Unit\Catalog\Interface\Request;

use App\Catalog\Interface\Request\MovieSearchParameters;
use App\Shared\Interface\Exception\InvalidQueryParameter;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\InputBag;

final class MovieSearchParametersTest extends TestCase
{
    public function testCombinesCatalogCriteriaWithoutLosingPagingOrTitle(): void
    {
        $options = MovieSearchParameters::options(new InputBag([
            'q' => 'Galaxy', 'page' => '2', 'limit' => '10', 'genre' => 'science-fiction',
            'year' => '2025', 'watched' => 'unwatched', 'sort' => 'rating_desc',
        ]));
        self::assertSame('Galaxy', $options->getQuery());
        self::assertSame(10, $options->getOffset());
        self::assertSame('rating', $options->getSortField());
        self::assertSame('desc', $options->getSortOrder());
        self::assertSame([
            ['field' => 'genre', 'operator' => '=', 'value' => 'science-fiction'],
            ['field' => 'year', 'operator' => '=', 'value' => 2025],
            ['field' => 'watched', 'operator' => '=', 'value' => false],
        ], $options->getFilters());
    }

    public function testOmittedCriteriaRetainSearchRelevanceAndDefaultPaging(): void
    {
        $options = MovieSearchParameters::options(new InputBag(['q' => 'Galaxy']));
        self::assertFalse($options->hasSort());
        self::assertSame([], $options->getFilters());
        self::assertSame(50, $options->getLimit());
    }

    public function testUnknownSortIsRefusedBeforeAQueryCanRun(): void
    {
        $this->expectException(InvalidQueryParameter::class);
        MovieSearchParameters::options(new InputBag(['sort' => 'rating;delete']));
    }
}
