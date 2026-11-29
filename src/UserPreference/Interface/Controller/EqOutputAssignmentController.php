<?php

declare(strict_types=1);

namespace App\UserPreference\Interface\Controller;

use App\Auth\Application\Port\AuthenticatedUserIdentityInterface;
use App\Shared\Domain\Model\PublicId;
use App\Shared\Domain\Model\Uuid;
use App\Shared\Interface\Controller\ApiResponsesTrait;
use App\UserPreference\Application\Exception\EqOutputAssignmentConflict;
use App\UserPreference\Application\Exception\EqOutputAssignmentNotFound;
use App\UserPreference\Application\Port\EqOutputAssignmentPortInterface;
use App\UserPreference\Interface\Request\CreateEqOutputAssignmentRequest;
use App\UserPreference\Interface\Request\UpdateEqOutputAssignmentRequest;
use App\UserPreference\Interface\Resource\EqOutputAssignmentResource;
use OpenApi\Spec as OA;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpKernel\Attribute\AsController;
use Symfony\Component\HttpKernel\Attribute\MapRequestPayload;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

#[AsController]
#[OA\Tag(name: 'EQ Output Assignments', description: 'Playback device output profile assignments')]
#[Route('/api/user/eq-output-assignments', name: 'eq_output_assignments_')]
#[IsGranted('IS_AUTHENTICATED_FULLY')]
final readonly class EqOutputAssignmentController
{
    use ApiResponsesTrait;

    public function __construct(private EqOutputAssignmentPortInterface $assignments, private Security $security) {}

    #[OA\Operation\Get(path: '/api/user/eq-output-assignments/', summary: 'List output assignments', responses: [new OA\Response(response: '200', description: 'Account assignments', content: new OA\MediaType\Json(schema: new OA\Schema(type: 'object', properties: ['data' => new OA\Schema(type: 'object', properties: ['assignments' => new OA\Schema(type: 'array', items: new OA\Schema(ref: EqOutputAssignmentResource::class))], required: ['assignments'])], required: ['data']))), new OA\Response(response: '401', description: 'Not authenticated')])]
    #[Route('/', name: 'index', methods: ['GET'])]
    public function index(): JsonResponse
    {
        return $this->successResponse(['assignments' => $this->assignments->listAssignments($this->userId())]);
    }

    #[OA\Operation\Post(path: '/api/user/eq-output-assignments/', summary: 'Assign a profile to an output', requestBody: new OA\RequestBody(required: true, content: new OA\MediaType\Json(schema: new OA\Schema(ref: CreateEqOutputAssignmentRequest::class))), responses: [new OA\Response(response: '201', description: 'Assignment created', content: new OA\MediaType\Json(schema: new OA\Schema(type: 'object', properties: ['data' => new OA\Schema(ref: EqOutputAssignmentResource::class)], required: ['data']))), new OA\Response(response: '401', description: 'Not authenticated'), new OA\Response(response: '404', description: 'Device or profile not found'), new OA\Response(response: '409', description: 'Duplicate output key or label'), new OA\Response(response: '422', description: 'Invalid input')])]
    #[Route('/', name: 'create', methods: ['POST'])]
    public function create(#[MapRequestPayload] CreateEqOutputAssignmentRequest $dto): JsonResponse
    {
        return $this->respond(fn(): array => $this->assignments->createAssignment($this->userId(), PublicId::fromString($dto->devicePublicId), $dto->outputKey, $dto->label, PublicId::fromString($dto->profilePublicId)), 201);
    }

    #[OA\Operation\Get(path: '/api/user/eq-output-assignments/{id}', summary: 'Read an output assignment', responses: [new OA\Response(response: '200', description: 'Assignment', content: new OA\MediaType\Json(schema: new OA\Schema(type: 'object', properties: ['data' => new OA\Schema(ref: EqOutputAssignmentResource::class)], required: ['data']))), new OA\Response(response: '401', description: 'Not authenticated'), new OA\Response(response: '404', description: 'Assignment not found')])]
    #[Route('/{id}', name: 'show', methods: ['GET'])]
    public function show(string $id): JsonResponse
    {
        return $this->respond(fn(): array => $this->assignments->getAssignment($this->userId(), PublicId::fromString($id)));
    }

    #[OA\Operation\Put(path: '/api/user/eq-output-assignments/{id}', summary: 'Update an output assignment', requestBody: new OA\RequestBody(required: true, content: new OA\MediaType\Json(schema: new OA\Schema(ref: UpdateEqOutputAssignmentRequest::class))), responses: [new OA\Response(response: '200', description: 'Assignment updated', content: new OA\MediaType\Json(schema: new OA\Schema(type: 'object', properties: ['data' => new OA\Schema(ref: EqOutputAssignmentResource::class)], required: ['data']))), new OA\Response(response: '401', description: 'Not authenticated'), new OA\Response(response: '404', description: 'Assignment or profile not found'), new OA\Response(response: '409', description: 'Duplicate output label'), new OA\Response(response: '422', description: 'Invalid input')])]
    #[Route('/{id}', name: 'update', methods: ['PUT'])]
    public function update(string $id, #[MapRequestPayload] UpdateEqOutputAssignmentRequest $dto): JsonResponse
    {
        return $this->respond(fn(): array => $this->assignments->updateAssignment($this->userId(), PublicId::fromString($id), $dto->label, $dto->profilePublicId === null ? null : PublicId::fromString($dto->profilePublicId), $dto->outputKey));
    }

    #[OA\Operation\Delete(path: '/api/user/eq-output-assignments/{id}', summary: 'Delete an output assignment', responses: [new OA\Response(response: '200', description: 'Assignment deleted', content: new OA\MediaType\Json(schema: new OA\Schema(type: 'object', properties: ['data' => new OA\Schema(type: 'object', properties: ['deleted' => new OA\Schema(type: 'boolean')], required: ['deleted'])], required: ['data']))), new OA\Response(response: '401', description: 'Not authenticated'), new OA\Response(response: '404', description: 'Assignment not found')])]
    #[Route('/{id}', name: 'delete', methods: ['DELETE'])]
    public function delete(string $id): JsonResponse
    {
        return $this->respond(function () use ($id): array {
            $this->assignments->deleteAssignment($this->userId(), PublicId::fromString($id));
            return ['deleted' => true];
        });
    }

    /** @param callable(): array<string, mixed> $operation */
    private function respond(callable $operation, int $status = 200): JsonResponse
    {
        try {
            return $this->successResponse($operation(), $status);
        } catch (EqOutputAssignmentNotFound|\InvalidArgumentException) {
            return $this->notFound();
        } catch (EqOutputAssignmentConflict $exception) {
            return $this->errorResponse($exception->getMessage(), 409);
        }
    }

    private function userId(): Uuid
    {
        $user = $this->security->getUser();
        if (!$user instanceof AuthenticatedUserIdentityInterface) {
            throw new \LogicException('An authenticated account is required.');
        }
        return Uuid::fromString($user->getId());
    }
}
