<?php

declare(strict_types=1);

namespace App\SpokenAudio\Interface\Controller;

use App\Auth\Application\Port\AuthenticatedUserIdentityInterface;
use App\Library\Application\Port\LibraryReadScopeProviderInterface;
use App\Shared\Domain\Model\PublicId;
use App\Shared\Domain\Model\Uuid;
use App\Shared\Interface\Controller\ApiResponsesTrait;
use App\Shared\Interface\Controller\DispatchesMessagesTrait;
use App\Shared\Interface\DTO\ApiError;
use App\Shared\Interface\Exception\InvalidQueryParameter;
use App\SpokenAudio\Application\Command\BringPodcastListCommand;
use App\SpokenAudio\Application\Command\EndPodcastListCommand;
use App\SpokenAudio\Application\DTO\BroughtList;
use App\SpokenAudio\Application\DTO\ListedPodcast;
use App\SpokenAudio\Application\Port\PodcastListFormatInterface;
use App\SpokenAudio\Application\Port\SubscriptionsInterface;
use App\SpokenAudio\Application\Query\Subscription;
use App\SpokenAudio\Interface\Resource\BroughtPodcastListResource;
use OpenApi\Spec as OA;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\HttpFoundation\HeaderUtils;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\TooManyRequestsHttpException;
use Symfony\Component\HttpKernel\Exception\UnauthorizedHttpException;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\RateLimiter\RateLimiterFactoryInterface;
use Symfony\Component\Routing\Attribute\Route;

/** A list holds addresses with the key of a subscriber, so delegated tokens never reach these routes. */
#[OA\Tag(name: 'Podcasts', description: 'Podcast shows and episodes, and where the member stands in them')]
final readonly class PodcastListController
{
    use ApiResponsesTrait;
    use DispatchesMessagesTrait;

    private const string PATH = '/api/podcasts/subscriptions/list';

    public function __construct(
        private SubscriptionsInterface $subscriptions,
        private PodcastListFormatInterface $format,
        private LibraryReadScopeProviderInterface $scopes,
        private Security $security,
        private MessageBusInterface $bus,
        private RateLimiterFactoryInterface $podcastSubscribeUserLimiter,
    ) {}

    #[OA\Operation\Get(
        path: self::PATH,
        operationId: 'podcastListSave',
        summary: 'Save the member\'s own subscriptions for another app',
        description: 'An OPML file with the names and addresses. An address can hold the key of the member.',
        responses: [
            new OA\Response(response: '200', description: 'The list', content: new OA\MediaType(mediaType: 'text/x-opml', schema: new OA\Schema(type: 'string', format: 'binary'))),
            new OA\Response(
                response: '401',
                description: 'Authentication required',
                content: new OA\MediaType\Json(schema: new OA\Schema(ref: ApiError::class)),
            ),
        ],
    )]
    #[Route(self::PATH, name: 'podcast_list_save', methods: ['GET'])]
    public function save(): Response
    {
        $subscriptions = $this->subscriptions->of($this->member(), $this->scopes->current())->subscriptions;
        $list = array_map(static fn (Subscription $subscription): ListedPodcast => new ListedPodcast($subscription->title, $subscription->address), $subscriptions);

        return new Response($this->format->write($list), headers: [
            'Content-Type' => 'text/x-opml; charset=UTF-8',
            'Content-Disposition' => HeaderUtils::makeDisposition(HeaderUtils::DISPOSITION_ATTACHMENT, 'podcasts.opml'),
            'Cache-Control' => 'private, no-store',
        ]);
    }

    #[OA\Operation\Post(
        path: self::PATH,
        operationId: 'podcastListBring',
        summary: 'Subscribe to the podcasts of a list from another app',
        description: 'Takes an OPML file of up to 4 MiB and 1,000 podcasts. The server subscribes to them in the background, one after the other, and the subscriptions say how far it is.',
        parameters: [
            new OA\Parameter(name: 'library', in: 'query', description: 'Public ID of a library that the server keeps itself', required: true, schema: new OA\Schema(type: 'string', pattern: PublicId::SCHEMA_PATTERN)),
        ],
        requestBody: new OA\RequestBody(
            content: new OA\MediaType(mediaType: 'application/octet-stream', schema: new OA\Schema(type: 'string', format: 'binary')),
            required: true,
        ),
        responses: [
            new OA\Response(response: '202', description: 'The list was read', content: new OA\MediaType\Json(schema: new OA\Schema(
                type: 'object',
                properties: ['data' => new OA\Schema(ref: BroughtPodcastListResource::class)],
                required: ['data'],
            ))),
            new OA\Response(
                response: '400',
                description: 'library is missing or no public ID',
                content: new OA\MediaType\Json(schema: new OA\Schema(ref: ApiError::class)),
            ),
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
                description: 'Refused. `details.reason` is one of no_list, list_too_large, list_too_long, too_many_awaited, guest_account, subscribing_disabled and library_not_kept.',
                content: new OA\MediaType\Json(schema: new OA\Schema(ref: ApiError::class)),
            ),
            new OA\Response(
                response: '429',
                description: 'More than ten attempts to subscribe in a minute',
                content: new OA\MediaType\Json(schema: new OA\Schema(ref: ApiError::class)),
            ),
        ],
    )]
    #[Route(self::PATH, name: 'podcast_list_bring', methods: ['POST'])]
    public function bring(Request $request): JsonResponse
    {
        $allowance = $this->podcastSubscribeUserLimiter->create($this->member()->toString())->consume();
        if (!$allowance->isAccepted()) {
            throw new TooManyRequestsHttpException(max(1, $allowance->getRetryAfter()->getTimestamp() - time()), 'Too many attempts to subscribe. Please try again in a minute.');
        }
        $library = $request->query->getString('library');
        if (preg_match(PublicId::REGEX, $library) !== 1) {
            throw new InvalidQueryParameter('library', 'library must be the public ID of a library.');
        }
        $brought = $this->dispatch(new BringPodcastListCommand($this->member(), $this->scopes->current(), PublicId::fromString($library), $request->getContent()));
        \assert($brought instanceof BroughtList);

        return $this->json(['data' => BroughtPodcastListResource::from($brought)], Response::HTTP_ACCEPTED);
    }

    #[OA\Operation\Delete(
        path: self::PATH . '/{part}',
        operationId: 'podcastListEnd',
        summary: 'Stop what is still to come of a list, or remove the note about what could not be added',
        parameters: [
            new OA\Parameter(name: 'part', in: 'path', required: true, schema: new OA\Schema(type: 'string', enum: ['waiting', 'refused'])),
        ],
        responses: [
            new OA\Response(response: '204', description: 'None of them is left'),
            new OA\Response(
                response: '401',
                description: 'Authentication required',
                content: new OA\MediaType\Json(schema: new OA\Schema(ref: ApiError::class)),
            ),
        ],
    )]
    #[Route(self::PATH . '/{part}', name: 'podcast_list_end', requirements: ['part' => 'waiting|refused'], methods: ['DELETE'])]
    public function end(string $part): JsonResponse
    {
        $this->dispatch($part === 'waiting' ? EndPodcastListCommand::stop($this->member()) : EndPodcastListCommand::removeNote($this->member()));

        return $this->noContent();
    }

    private function member(): Uuid
    {
        $user = $this->security->getUser();

        return $user instanceof AuthenticatedUserIdentityInterface ? Uuid::fromString($user->getId()) : throw new UnauthorizedHttpException('Bearer');
    }
}
