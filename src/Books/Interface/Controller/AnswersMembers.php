<?php

declare(strict_types=1);

namespace App\Books\Interface\Controller;

use App\Auth\Application\Port\AuthenticatedUserIdentityInterface;
use App\Shared\Domain\Model\SearchOptions;
use App\Shared\Domain\Model\SearchResult;
use App\Shared\Domain\Model\Uuid;
use App\Shared\Interface\Controller\ApiResponsesTrait;
use App\Shared\Interface\Request\PageNumberPagination;
use App\Shared\Interface\Resource\AbstractResource;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpKernel\Exception\UnauthorizedHttpException;

/**
 * What the controllers of books share: who asks, and answers that no cache keeps.
 *
 * @property-read Security $security
 */
trait AnswersMembers
{
    use ApiResponsesTrait;

    private function member(): Uuid
    {
        $member = $this->security->getUser();

        return $member instanceof AuthenticatedUserIdentityInterface
            ? Uuid::fromString($member->getId())
            : throw new UnauthorizedHttpException('Bearer');
    }

    /** @param array<string, mixed> $answer */
    private function answer(array $answer, int $status = JsonResponse::HTTP_OK): JsonResponse
    {
        return $this->json($answer, $status, ['Cache-Control' => 'private, no-store']);
    }

    /** @param class-string<AbstractResource> $resource of the items */
    private function page(SearchOptions $options, SearchResult $result, string $resource): JsonResponse
    {
        $pagination = new PageNumberPagination(intdiv($options->getOffset(), $options->getLimit()) + 1, $options->getLimit());

        return $this->answer($resource::paginate(
            items: $result->getItems(),
            currentPage: $pagination->page,
            lastPage: $pagination->lastPage($result->getTotal()),
            perPage: $pagination->limit,
            total: $result->getTotal(),
        )->toArray());
    }
}
