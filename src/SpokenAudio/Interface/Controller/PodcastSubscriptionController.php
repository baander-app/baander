<?php

declare(strict_types=1);

namespace App\SpokenAudio\Interface\Controller;

use App\Auth\Application\Port\AuthenticatedUserIdentityInterface;
use App\Library\Application\Port\LibraryReadScopeProviderInterface;
use App\Shared\Domain\Model\PublicId;
use App\Shared\Domain\Model\Uuid;
use App\Shared\Interface\Controller\ApiResponsesTrait;
use App\Shared\Interface\Controller\DispatchesMessagesTrait;
use App\Shared\Interface\Controller\TranslatorTrait;
use App\Shared\Interface\DTO\ApiError;
use App\SpokenAudio\Application\Command\EndPodcastSubscriptionCommand;
use App\SpokenAudio\Application\Command\SubscribeToPodcastCommand;
use App\SpokenAudio\Application\DTO\Subscribed;
use App\SpokenAudio\Application\Port\SubscriptionsInterface;
use App\SpokenAudio\Domain\ValueObject\FeedRefusal;
use App\SpokenAudio\Domain\ValueObject\SubscriptionRefusal;
use App\SpokenAudio\Interface\Request\SubscribeToPodcastRequest;
use App\SpokenAudio\Interface\Resource\PodcastSubscriptionsResource;
use OpenApi\Spec as OA;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Attribute\MapRequestPayload;
use Symfony\Component\HttpKernel\Exception\TooManyRequestsHttpException;
use Symfony\Component\HttpKernel\Exception\UnauthorizedHttpException;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\RateLimiter\RateLimiterFactoryInterface;
use Symfony\Component\Routing\Attribute\Route;

/** Answers and takes addresses that can hold the key of a subscriber, so delegated tokens never reach these routes. */
#[OA\Tag(name: 'Podcasts', description: 'Podcast shows and episodes, and where the member stands in them')]
final readonly class PodcastSubscriptionController
{
    use ApiResponsesTrait;
    use DispatchesMessagesTrait;
    use TranslatorTrait;

    public function __construct(
        private SubscriptionsInterface $subscriptions,
        private LibraryReadScopeProviderInterface $scopes,
        private Security $security,
        private MessageBusInterface $bus,
        private RateLimiterFactoryInterface $podcastSubscribeUserLimiter,
    ) {}

    #[OA\Operation\Get(
        path: '/api/podcasts/subscriptions',
        operationId: 'podcastSubscriptionIndex',
        summary: 'List the podcasts that the member subscribed to, and the libraries that take another one',
        responses: [
            new OA\Response(
                response: '200',
                description: 'The member\'s subscriptions',
                content: new OA\MediaType\Json(
                    schema: new OA\Schema(type: 'object', properties: ['data' => new OA\Schema(ref: PodcastSubscriptionsResource::class)], required: ['data']),
                ),
            ),
            new OA\Response(
                response: '401',
                description: 'Authentication required',
                content: new OA\MediaType\Json(schema: new OA\Schema(ref: ApiError::class)),
            ),
        ],
    )]
    #[Route('/api/podcasts/subscriptions', name: 'podcast_subscription_index', methods: ['GET'])]
    public function index(): JsonResponse
    {
        return $this->json(
            ['data' => PodcastSubscriptionsResource::from(
                $this->subscriptions->of($this->member(), $this->scopes->current()),
                fn (FeedRefusal|SubscriptionRefusal $reason): string => $this->trans('errors.subscription.' . $reason->value, domain: 'spoken_audio'),
            )],
            headers: ['Cache-Control' => 'private, no-store'],
        );
    }

    #[OA\Operation\Post(
        path: '/api/podcasts/subscriptions',
        operationId: 'podcastSubscriptionCreate',
        summary: 'Subscribe to a podcast',
        description: 'The show is there with its newest episodes when this answers, and older ones follow. Everybody who can open the library sees it.',
        requestBody: new OA\RequestBody(
            content: new OA\MediaType\Json(schema: new OA\Schema(ref: SubscribeToPodcastRequest::class)),
            required: true,
        ),
        responses: [
            new OA\Response(response: '200', description: 'The library had the podcast already', content: new OA\MediaType\Json(schema: new OA\Schema(
                type: 'object',
                properties: ['data' => new OA\Schema(type: 'object', properties: ['show' => new OA\Schema(type: 'string', pattern: PublicId::SCHEMA_PATTERN)], required: ['show'])],
                required: ['data'],
            ))),
            new OA\Response(response: '201', description: 'The podcast was added', content: new OA\MediaType\Json(schema: new OA\Schema(
                type: 'object',
                properties: ['data' => new OA\Schema(type: 'object', properties: ['show' => new OA\Schema(type: 'string', pattern: PublicId::SCHEMA_PATTERN)], required: ['show'])],
                required: ['data'],
            ))),
            new OA\Response(
                response: '401',
                description: 'Authentication required',
                content: new OA\MediaType\Json(schema: new OA\Schema(ref: ApiError::class)),
            ),
            new OA\Response(
                response: '404',
                description: 'Library not found',
                content: new OA\MediaType\Json(schema: new OA\Schema(ref: ApiError::class)),
            ),
            new OA\Response(
                response: '422',
                description: 'Refused. `details.reason` is one of no_address, needs_password, not_public, no_answer, refused, not_found, gone, too_large, no_podcast, '
                    . 'guest_account, subscribing_disabled, too_many_subscriptions and library_not_kept.',
                content: new OA\MediaType\Json(schema: new OA\Schema(ref: ApiError::class)),
            ),
            new OA\Response(
                response: '429',
                description: 'More than ten attempts in a minute',
                content: new OA\MediaType\Json(schema: new OA\Schema(ref: ApiError::class)),
            ),
        ],
    )]
    #[Route('/api/podcasts/subscriptions', name: 'podcast_subscription_create', methods: ['POST'])]
    public function create(#[MapRequestPayload] SubscribeToPodcastRequest $payload): JsonResponse
    {
        $allowance = $this->podcastSubscribeUserLimiter->create($this->member()->toString())->consume();
        if (!$allowance->isAccepted()) {
            throw new TooManyRequestsHttpException(max(1, $allowance->getRetryAfter()->getTimestamp() - time()), 'Too many attempts to subscribe. Please try again in a minute.');
        }
        $subscribed = $this->dispatch(new SubscribeToPodcastCommand($this->member(), $this->scopes->current(), PublicId::fromString($payload->library), $payload->address));
        \assert($subscribed instanceof Subscribed);

        return $this->json(['data' => ['show' => $subscribed->show->toString()]], $subscribed->isNew ? Response::HTTP_CREATED : Response::HTTP_OK);
    }

    #[OA\Operation\Delete(
        path: '/api/podcasts/shows/{publicId}/subscription',
        operationId: 'podcastSubscriptionEnd',
        summary: 'End a subscription',
        description: 'Removes the show with its episodes, their files and everybody\'s places in them. The member who subscribed can do it, and every administrator.',
        parameters: [
            new OA\Parameter(name: 'publicId', in: 'path', description: 'Show public ID', required: true, schema: new OA\Schema(type: 'string', pattern: PublicId::SCHEMA_PATTERN)),
        ],
        responses: [
            new OA\Response(response: '204', description: 'The show is gone'),
            new OA\Response(
                response: '401',
                description: 'Authentication required',
                content: new OA\MediaType\Json(schema: new OA\Schema(ref: ApiError::class)),
            ),
            new OA\Response(
                response: '404',
                description: 'Show not found, or it comes from a folder',
                content: new OA\MediaType\Json(schema: new OA\Schema(ref: ApiError::class)),
            ),
            new OA\Response(
                response: '422',
                description: 'Somebody else subscribed; `details.reason` is not_your_subscription',
                content: new OA\MediaType\Json(schema: new OA\Schema(ref: ApiError::class)),
            ),
        ],
    )]
    #[Route('/api/podcasts/shows/{publicId}/subscription', name: 'podcast_subscription_end', requirements: ['publicId' => PublicId::PATTERN], methods: ['DELETE'])]
    public function end(string $publicId): JsonResponse
    {
        $this->dispatch(new EndPodcastSubscriptionCommand($this->member(), $this->scopes->current(), PublicId::fromString($publicId), $this->security->isGranted('ROLE_ADMIN')));

        return $this->noContent();
    }

    private function member(): Uuid
    {
        $user = $this->security->getUser();

        return $user instanceof AuthenticatedUserIdentityInterface ? Uuid::fromString($user->getId()) : throw new UnauthorizedHttpException('Bearer');
    }
}
