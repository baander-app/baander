<?php

declare(strict_types=1);

namespace App\Catalog\Interface\Controller;

use App\Activity\Application\Exception\LoveMemberGoneException;
use App\Activity\Application\Port\LoveKind;
use App\Auth\Application\Port\AuthenticatedUserIdentityInterface;
use App\Catalog\Application\Port\MemberLoveInterface;
use App\Library\Application\Port\LibraryReadScopeProviderInterface;
use App\Shared\Domain\Model\PublicId;
use App\Shared\Domain\Model\SearchOptions;
use App\Shared\Domain\Model\Uuid;
use App\Shared\Domain\ValueObject\LibraryReadScope;
use App\Shared\Interface\Controller\ApiResponsesTrait;
use App\Shared\Interface\DTO\PaginatedResponse;
use App\Shared\Interface\Exception\InvalidQueryParameter;
use App\Shared\Interface\Request\QueryParameters;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\Exception\UnauthorizedHttpException;

/**
 * The love endpoints of one kind of item, which the member love controllers share: the list, the
 * state lookup and the set and unset. Each answers for the member the request is authenticated as,
 * and privately, since it holds that member's loves. The state lookup takes the comma-separated
 * public IDs of at most one list page in its `<kind>Ids` parameter, and a change answers the
 * item's public ID as `<kind>PublicId`.
 *
 * @property-read MemberLoveInterface               $loves
 * @property-read LibraryReadScopeProviderInterface $scopes
 * @property-read Security                          $security
 */
trait MemberLoveTrait
{
    use ApiResponsesTrait;

    /** The most items a state lookup names: one page of a list. */
    private const int STATE_ITEMS = 100;

    /**
     * A page of the member's loved items of the kind, which $resources turns into the kind's
     * resources.
     *
     * @param \Closure(list<mixed>, LibraryReadScope): list<array<string, mixed>> $resources
     */
    private function lovedPage(Request $request, LoveKind $kind, \Closure $resources): JsonResponse
    {
        $pagination = QueryParameters::page($request->query);
        $member = $this->member();
        $scope = $this->scopes->current();
        $result = $this->loves->loved($member, $kind, $scope, SearchOptions::create('', $pagination->limit, $pagination->offset));

        return $this->privateResponse($this->paginatedResponse(new PaginatedResponse(
            $resources($result->getItems(), $scope),
            $pagination->page,
            $pagination->lastPage($result->getTotal()),
            $pagination->limit,
            $result->getTotal(),
        )));
    }

    private function loveState(Request $request, LoveKind $kind): JsonResponse
    {
        $member = $this->member();
        $noun = self::noun($kind);
        $parameter = $noun . 'Ids';
        $raw = $request->query->all()[$parameter] ?? '';
        // The public IDs and the commas between them.
        if (!is_string($raw) || strlen($raw) > self::STATE_ITEMS * (PublicId::LENGTH + 1) - 1) {
            throw self::tooManyItems($parameter, $noun);
        }
        $values = $raw === '' ? [] : explode(',', $raw);
        if (count($values) > self::STATE_ITEMS) {
            throw self::tooManyItems($parameter, $noun);
        }
        $ids = [];
        foreach ($values as $value) {
            if (preg_match(PublicId::REGEX, $value) !== 1) {
                throw new InvalidQueryParameter($parameter, "{$parameter} must contain valid {$noun} public IDs.");
            }
            $ids[$value] = PublicId::fromString($value);
        }
        $state = $this->loves->state($member, $kind, $this->scopes->current(), array_values($ids));

        return $this->privateResponse(new JsonResponse(['data' => (object) $state]));
    }

    private function changeLove(LoveKind $kind, string $publicId, bool $loved): JsonResponse
    {
        try {
            $this->loves->set($this->member(), $kind, $this->scopes->current(), PublicId::fromString($publicId), $loved);
        } catch (LoveMemberGoneException) {
            throw new UnauthorizedHttpException('Bearer');
        }

        return $this->privateResponse($this->successResponse([self::noun($kind) . 'PublicId' => $publicId, 'favorited' => $loved]));
    }

    private function member(): Uuid
    {
        $member = $this->security->getUser();
        if (!$member instanceof AuthenticatedUserIdentityInterface) {
            throw new UnauthorizedHttpException('Bearer');
        }

        return Uuid::fromString($member->getId());
    }

    private function privateResponse(JsonResponse $response): JsonResponse
    {
        $response->headers->set('Cache-Control', 'private, no-store');

        return $response;
    }

    private static function tooManyItems(string $parameter, string $noun): InvalidQueryParameter
    {
        return new InvalidQueryParameter($parameter, sprintf('%s must contain at most %d %s public IDs.', $parameter, self::STATE_ITEMS, $noun));
    }

    private static function noun(LoveKind $kind): string
    {
        return lcfirst($kind->name);
    }
}
