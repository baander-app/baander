<?php

declare(strict_types=1);

namespace App\SpokenAudio\Interface\Controller;

use App\Shared\Domain\Model\PublicId;
use App\Shared\Domain\Model\SearchOptions;
use App\Shared\Interface\Attribute\CliCounterpart;
use App\Shared\Interface\Controller\ApiResponsesTrait;
use App\Shared\Interface\Controller\DispatchesMessagesTrait;
use App\Shared\Interface\DTO\ApiError;
use App\Shared\Interface\DTO\PaginatedResponse;
use App\Shared\Interface\DTO\ValidationError;
use App\Shared\Interface\Request\QueryParameters;
use App\SpokenAudio\Application\Command\CorrectBookCommand;
use App\SpokenAudio\Application\Command\JoinBooksCommand;
use App\SpokenAudio\Application\Command\SetBookCoverCommand;
use App\SpokenAudio\Application\Command\SplitBookCommand;
use App\SpokenAudio\Application\Exception\AudiobookNotFoundException;
use App\SpokenAudio\Application\Exception\InvalidBookCorrectionException;
use App\SpokenAudio\Application\Port\AudiobookCatalogReadInterface;
use App\SpokenAudio\Interface\Request\CorrectAudiobookRequest;
use App\SpokenAudio\Interface\Request\JoinAudiobooksRequest;
use App\SpokenAudio\Interface\Request\SplitAudiobookRequest;
use App\SpokenAudio\Interface\Resource\AdministeredAudiobookResource;
use App\SpokenAudio\Interface\Resource\AudiobookReviewResource;
use OpenApi\Spec as OA;
use Symfony\Component\HttpFoundation\File\UploadedFile;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\Attribute\MapRequestPayload;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

#[OA\Tag(name: 'Admin - Audiobooks', description: 'Corrections of audiobooks')]
#[Route('/api/admin/audiobooks', name: 'admin_audiobook_', requirements: ['publicId' => PublicId::PATTERN])]
#[IsGranted('ROLE_ADMIN')]
final readonly class AudiobookAdministrationController
{
    use ApiResponsesTrait;
    use DispatchesMessagesTrait;

    public function __construct(
        private AudiobookCatalogReadInterface $catalog,
        private MessageBusInterface $bus,
    ) {}

    #[OA\Operation\Get(
        path: '/api/admin/audiobooks/{publicId}',
        operationId: 'adminAudiobookShow',
        summary: 'Show an audiobook with its files and what was corrected',
        description: 'Also answers a book none of whose files is there.',
        parameters: [
            new OA\Parameter(name: 'publicId', in: 'path', description: 'Audiobook public ID', required: true, schema: new OA\Schema(type: 'string', pattern: PublicId::SCHEMA_PATTERN)),
        ],
        responses: [
            new OA\Response(
                response: '200',
                description: 'The audiobook',
                content: new OA\MediaType\Json(
                    schema: new OA\Schema(type: 'object', properties: ['data' => new OA\Schema(ref: AdministeredAudiobookResource::class)], required: ['data']),
                ),
            ),
            new OA\Response(
                response: '401',
                description: 'Authentication required',
                content: new OA\MediaType\Json(schema: new OA\Schema(ref: ApiError::class)),
            ),
            new OA\Response(
                response: '403',
                description: 'Administrator role required',
                content: new OA\MediaType\Json(schema: new OA\Schema(ref: ApiError::class)),
            ),
            new OA\Response(
                response: '404',
                description: 'Audiobook not found',
                content: new OA\MediaType\Json(schema: new OA\Schema(ref: ApiError::class)),
            ),
        ],
    )]
    #[Route('/{publicId}', name: 'show', methods: ['GET'])]
    #[CliCounterpart('app:audiobook:list')]
    public function show(string $publicId): JsonResponse
    {
        return PublicId::fromString($publicId) |> $this->book(...);
    }

    #[OA\Operation\Patch(
        path: '/api/admin/audiobooks/{publicId}',
        operationId: 'adminAudiobookCorrect',
        summary: 'Correct what an audiobook is',
        description: 'Corrected fields survive a rescan, whatever tags, folders and other files say.',
        parameters: [
            new OA\Parameter(name: 'publicId', in: 'path', description: 'Audiobook public ID', required: true, schema: new OA\Schema(type: 'string', pattern: PublicId::SCHEMA_PATTERN)),
        ],
        requestBody: new OA\RequestBody(
            required: true,
            content: new OA\MediaType\Json(schema: new OA\Schema(ref: CorrectAudiobookRequest::class)),
        ),
        responses: [
            new OA\Response(
                response: '200',
                description: 'The corrected audiobook',
                content: new OA\MediaType\Json(
                    schema: new OA\Schema(type: 'object', properties: ['data' => new OA\Schema(ref: AdministeredAudiobookResource::class)], required: ['data']),
                ),
            ),
            new OA\Response(
                response: '401',
                description: 'Authentication required',
                content: new OA\MediaType\Json(schema: new OA\Schema(ref: ApiError::class)),
            ),
            new OA\Response(
                response: '403',
                description: 'Administrator role required',
                content: new OA\MediaType\Json(schema: new OA\Schema(ref: ApiError::class)),
            ),
            new OA\Response(
                response: '404',
                description: 'Audiobook not found',
                content: new OA\MediaType\Json(schema: new OA\Schema(ref: ApiError::class)),
            ),
            new OA\Response(
                response: '422',
                description: 'No field, an empty title, an impossible year, or a place without a series',
                content: new OA\MediaType\Json(schema: new OA\Schema(ref: ValidationError::class)),
            ),
        ],
    )]
    #[Route('/{publicId}', name: 'correct', methods: ['PATCH'])]
    #[CliCounterpart('app:audiobook:correct')]
    public function correct(#[MapRequestPayload] CorrectAudiobookRequest $payload, Request $request, string $publicId): JsonResponse
    {
        $id = PublicId::fromString($publicId);
        $this->dispatch(new CorrectBookCommand($id, $payload->change($request)));

        return $this->book($id);
    }

    #[OA\Operation\Post(
        path: '/api/admin/audiobooks/{publicId}/join',
        operationId: 'adminAudiobookJoin',
        summary: 'Join another audiobook into this one',
        description: 'The files of the other book move, and that book is removed. They stay together, whatever folder they are in.',
        parameters: [
            new OA\Parameter(name: 'publicId', in: 'path', description: 'Audiobook public ID', required: true, schema: new OA\Schema(type: 'string', pattern: PublicId::SCHEMA_PATTERN)),
        ],
        requestBody: new OA\RequestBody(
            required: true,
            content: new OA\MediaType\Json(schema: new OA\Schema(ref: JoinAudiobooksRequest::class)),
        ),
        responses: [
            new OA\Response(
                response: '200',
                description: 'The audiobook with the files of both',
                content: new OA\MediaType\Json(
                    schema: new OA\Schema(type: 'object', properties: ['data' => new OA\Schema(ref: AdministeredAudiobookResource::class)], required: ['data']),
                ),
            ),
            new OA\Response(
                response: '401',
                description: 'Authentication required',
                content: new OA\MediaType\Json(schema: new OA\Schema(ref: ApiError::class)),
            ),
            new OA\Response(
                response: '403',
                description: 'Administrator role required',
                content: new OA\MediaType\Json(schema: new OA\Schema(ref: ApiError::class)),
            ),
            new OA\Response(
                response: '404',
                description: 'Audiobook not found',
                content: new OA\MediaType\Json(schema: new OA\Schema(ref: ApiError::class)),
            ),
            new OA\Response(
                response: '422',
                description: 'The same book, or one of another library',
                content: new OA\MediaType\Json(schema: new OA\Schema(ref: ValidationError::class)),
            ),
        ],
    )]
    #[Route('/{publicId}/join', name: 'join', methods: ['POST'])]
    #[CliCounterpart('app:audiobook:join')]
    public function join(#[MapRequestPayload] JoinAudiobooksRequest $payload, string $publicId): JsonResponse
    {
        $id = PublicId::fromString($publicId);
        $this->dispatch(new JoinBooksCommand($id, PublicId::fromString($payload->audiobook)));

        return $this->book($id);
    }

    #[OA\Operation\Post(
        path: '/api/admin/audiobooks/{publicId}/split',
        operationId: 'adminAudiobookSplit',
        summary: 'Make some files of this audiobook a book of their own',
        description: 'The files stay apart, also when their folder and their tags say that they are one book.',
        parameters: [
            new OA\Parameter(name: 'publicId', in: 'path', description: 'Audiobook public ID', required: true, schema: new OA\Schema(type: 'string', pattern: PublicId::SCHEMA_PATTERN)),
        ],
        requestBody: new OA\RequestBody(
            required: true,
            content: new OA\MediaType\Json(schema: new OA\Schema(ref: SplitAudiobookRequest::class)),
        ),
        responses: [
            new OA\Response(
                response: '200',
                description: 'The new audiobook',
                content: new OA\MediaType\Json(
                    schema: new OA\Schema(type: 'object', properties: ['data' => new OA\Schema(ref: AdministeredAudiobookResource::class)], required: ['data']),
                ),
            ),
            new OA\Response(
                response: '401',
                description: 'Authentication required',
                content: new OA\MediaType\Json(schema: new OA\Schema(ref: ApiError::class)),
            ),
            new OA\Response(
                response: '403',
                description: 'Administrator role required',
                content: new OA\MediaType\Json(schema: new OA\Schema(ref: ApiError::class)),
            ),
            new OA\Response(
                response: '404',
                description: 'Audiobook not found, or it has no such file',
                content: new OA\MediaType\Json(schema: new OA\Schema(ref: ApiError::class)),
            ),
            new OA\Response(
                response: '409',
                description: 'No file that plays would stay in the audiobook',
                content: new OA\MediaType\Json(schema: new OA\Schema(ref: ApiError::class)),
            ),
            new OA\Response(
                response: '422',
                description: 'No files, or an invalid file ID',
                content: new OA\MediaType\Json(schema: new OA\Schema(ref: ValidationError::class)),
            ),
        ],
    )]
    #[Route('/{publicId}/split', name: 'split', methods: ['POST'])]
    #[CliCounterpart('app:audiobook:split')]
    public function split(#[MapRequestPayload] SplitAudiobookRequest $payload, string $publicId): JsonResponse
    {
        $split = $this->dispatch(new SplitBookCommand(
            PublicId::fromString($publicId),
            array_map(PublicId::fromString(...), $payload->files),
        ));
        assert($split instanceof PublicId);

        return $this->book($split);
    }

    #[OA\Operation\Post(
        path: '/api/admin/audiobooks/{publicId}/cover',
        operationId: 'adminAudiobookCoverSet',
        summary: 'Choose the cover of an audiobook',
        description: 'The picture survives a rescan, whatever pictures the files hold.',
        parameters: [
            new OA\Parameter(name: 'publicId', in: 'path', description: 'Audiobook public ID', required: true, schema: new OA\Schema(type: 'string', pattern: PublicId::SCHEMA_PATTERN)),
        ],
        requestBody: new OA\RequestBody(
            required: true,
            content: new OA\MediaType(
                mediaType: 'multipart/form-data',
                schema: new OA\Schema(
                    type: 'object',
                    properties: ['cover' => new OA\Schema(description: 'Image file (jpeg, png, or webp, max 10 MB)', type: 'string', format: 'binary')],
                    required: ['cover'],
                ),
            ),
        ),
        responses: [
            new OA\Response(
                response: '200',
                description: 'The audiobook with its new cover',
                content: new OA\MediaType\Json(
                    schema: new OA\Schema(type: 'object', properties: ['data' => new OA\Schema(ref: AdministeredAudiobookResource::class)], required: ['data']),
                ),
            ),
            new OA\Response(
                response: '401',
                description: 'Authentication required',
                content: new OA\MediaType\Json(schema: new OA\Schema(ref: ApiError::class)),
            ),
            new OA\Response(
                response: '403',
                description: 'Administrator role required',
                content: new OA\MediaType\Json(schema: new OA\Schema(ref: ApiError::class)),
            ),
            new OA\Response(
                response: '404',
                description: 'Audiobook not found',
                content: new OA\MediaType\Json(schema: new OA\Schema(ref: ApiError::class)),
            ),
            new OA\Response(
                response: '422',
                description: 'No file, one that is too large, or no picture',
                content: new OA\MediaType\Json(schema: new OA\Schema(ref: ValidationError::class)),
            ),
        ],
    )]
    #[Route('/{publicId}/cover', name: 'cover_set', methods: ['POST'])]
    #[CliCounterpart('app:audiobook:cover:set')]
    public function setCover(Request $request, string $publicId): JsonResponse
    {
        $id = PublicId::fromString($publicId);
        $file = $request->files->get('cover');
        if (!$file instanceof UploadedFile || !$file->isValid()) {
            throw InvalidBookCorrectionException::because('cover');
        }
        $this->dispatch(new SetBookCoverCommand($id, $file->getPathname()));

        return $this->book($id);
    }

    #[OA\Operation\Get(
        path: '/api/admin/audiobooks/review',
        operationId: 'adminAudiobookReview',
        summary: 'List files that cannot be played, and books whose author nothing names',
        parameters: [
            new OA\Parameter(name: 'page', in: 'query', schema: new OA\Schema(type: 'integer', minimum: 1, default: 1)),
            new OA\Parameter(name: 'limit', in: 'query', schema: new OA\Schema(type: 'integer', minimum: 1, maximum: 100, default: 50)),
        ],
        responses: [
            new OA\Response(
                response: '200',
                description: 'What to look at, by the title of the book',
                content: new OA\MediaType\Json(
                    schema: new OA\Schema(
                        allOf: [
                            new OA\Schema(ref: PaginatedResponse::class),
                            new OA\Schema(
                                type: 'object',
                                properties: ['data' => new OA\Schema(type: 'array', items: new OA\Schema(ref: AudiobookReviewResource::class))],
                                required: ['data'],
                            ),
                        ],
                    ),
                ),
            ),
            new OA\Response(
                response: '400',
                description: 'Invalid page or limit',
                content: new OA\MediaType\Json(schema: new OA\Schema(ref: ApiError::class)),
            ),
            new OA\Response(
                response: '401',
                description: 'Authentication required',
                content: new OA\MediaType\Json(schema: new OA\Schema(ref: ApiError::class)),
            ),
            new OA\Response(
                response: '403',
                description: 'Administrator role required',
                content: new OA\MediaType\Json(schema: new OA\Schema(ref: ApiError::class)),
            ),
        ],
    )]
    #[Route('/review', name: 'review', methods: ['GET'])]
    #[CliCounterpart('app:audiobook:review')]
    public function review(Request $request): JsonResponse
    {
        $pagination = QueryParameters::page($request->query);
        $reviews = $this->catalog->reviews(SearchOptions::create('', $pagination->limit, $pagination->offset));

        return $this->answer(AudiobookReviewResource::paginate(
            items: $reviews->getItems(),
            currentPage: $pagination->page,
            lastPage: $pagination->lastPage($reviews->getTotal()),
            perPage: $pagination->limit,
            total: $reviews->getTotal(),
        )->toArray());
    }

    private function book(PublicId $id): JsonResponse
    {
        $book = $this->catalog->book($id) ?? throw AudiobookNotFoundException::book($id);

        return $this->answer(['data' => AdministeredAudiobookResource::from($book)]);
    }

    /** @param array<string, mixed> $answer */
    private function answer(array $answer): JsonResponse
    {
        return $this->json($answer, headers: ['Cache-Control' => 'private, no-store']);
    }
}
