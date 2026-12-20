<?php

declare(strict_types=1);

namespace App\Session\Interface\Controller;

use App\Auth\Application\Port\AuthenticatedUserIdentityInterface;
use App\Session\Application\Port\CompanionAssociationInterface;
use App\Session\Interface\Request\CompanionChannelRequest;
use App\Session\Interface\Request\RegisterCompanionRequest;
use App\Shared\Domain\Model\Uuid;
use App\Shared\Interface\Controller\ApiResponsesTrait;
use App\Shared\Interface\DTO\ApiError;
use OpenApi\Spec as OA;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\Attribute\MapRequestPayload;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Core\Exception\AccessDeniedException;
use Symfony\Bundle\SecurityBundle\Security;

#[OA\Tag(name: 'Session', description: 'Listening session management')]
#[Route('/api/companions', name: 'companion_')]
final readonly class CompanionController
{
    use ApiResponsesTrait;

    public function __construct(
        private Security $security,
        private CompanionAssociationInterface $companions,
        private string $applicationUrl,
    ) {}

    #[OA\Operation\Post(
        path: '/api/companions/pairing-codes',
        summary: 'Create a one-use companion pairing code',
        responses: [
            new OA\Response(
                response: '200',
                description: 'Pairing code',
                content: new OA\MediaType\Json(schema: new OA\Schema(
                    type: 'object',
                    properties: ['data' => new OA\Schema(type: 'object', properties: [
                        'code' => new OA\Schema(type: 'string'),
                        'expiresAt' => new OA\Schema(type: 'string', format: 'date-time'),
                    ])],
                )),
            ),
            new OA\Response(response: '401', description: 'Not authenticated'),
        ],
    )]
    #[Route('/pairing-codes', name: 'pairing_code_create', methods: ['POST'])]
    public function pairingCode(): JsonResponse
    {
        $owner = $this->getCurrentSecurityUser();
        if ($owner === null) {
            return $this->unauthorized();
        }

        return $this->successResponse($this->companions->createPairingCode(Uuid::fromString($owner->getId())));
    }

    #[OA\Operation\Get(
        path: '/api/companions',
        summary: 'List paired companions',
        responses: [new OA\Response(
            response: '200',
            description: 'Paired companions',
            content: new OA\MediaType\Json(schema: new OA\Schema(
                type: 'object',
                properties: ['data' => new OA\Schema(type: 'array', items: new OA\Schema(type: 'object', properties: [
                    'id' => new OA\Schema(type: 'string', format: 'uuid'),
                    'name' => new OA\Schema(type: 'string'),
                    'device_id' => new OA\Schema(type: 'string', format: 'uuid'),
                    'created_at' => new OA\Schema(type: 'string', format: 'date-time'),
                    'last_seen_at' => new OA\Schema(type: 'string', format: 'date-time', nullable: true),
                ]))],
            )),
        )],
    )]
    #[Route('', name: 'index', methods: ['GET'])]
    public function index(): JsonResponse
    {
        $owner = $this->getCurrentSecurityUser();
        if ($owner === null) {
            return $this->unauthorized();
        }

        return $this->successResponse($this->companions->list(Uuid::fromString($owner->getId())));
    }

    #[OA\Operation\Delete(
        path: '/api/companions/{companionId}',
        summary: 'Unpair and revoke a companion',
        responses: [new OA\Response(response: '204', description: 'Companion revoked')],
    )]
    #[Route('/{companionId}', name: 'revoke', methods: ['DELETE'])]
    public function revoke(string $companionId): JsonResponse
    {
        $owner = $this->getCurrentSecurityUser();
        if ($owner === null) {
            return $this->unauthorized();
        }
        try {
            $this->companions->revoke(Uuid::fromString($owner->getId()), Uuid::fromString($companionId)->toString());
        } catch (\InvalidArgumentException $error) {
            return $this->errorResponse($error->getMessage());
        }

        return $this->noContent();
    }

    #[OA\Operation\Post(
        path: '/api/companions/register',
        summary: 'Pair a companion with a one-use pairing code',
        requestBody: new OA\RequestBody(required: true, content: new OA\MediaType\Json(schema: new OA\Schema(ref: RegisterCompanionRequest::class))),
        responses: [
            new OA\Response(
                response: '200',
                description: 'Paired companion credential',
                content: new OA\MediaType\Json(schema: new OA\Schema(
                    type: 'object',
                    properties: ['data' => new OA\Schema(type: 'object', properties: [
                        'id' => new OA\Schema(type: 'string', format: 'uuid'),
                        'credential' => new OA\Schema(type: 'string'),
                        'deviceId' => new OA\Schema(type: 'string', format: 'uuid'),
                        'name' => new OA\Schema(type: 'string'),
                    ])],
                )),
            ),
            new OA\Response(response: '409', description: 'Pairing code invalid or expired', content: new OA\MediaType\Json(schema: new OA\Schema(ref: ApiError::class))),
        ],
    )]
    #[Route('/register', name: 'register', methods: ['POST'])]
    public function register(#[MapRequestPayload] RegisterCompanionRequest $input): JsonResponse
    {
        return $this->successResponse($this->companions->register($input->code, $input->name));
    }

    #[OA\Operation\Post(
        path: '/api/companions/channel',
        summary: 'Issue a dedicated channel ticket for a paired companion',
        requestBody: new OA\RequestBody(required: true, content: new OA\MediaType\Json(schema: new OA\Schema(ref: CompanionChannelRequest::class))),
        responses: [
            new OA\Response(
                response: '200',
                description: 'Companion channel ticket',
                content: new OA\MediaType\Json(schema: new OA\Schema(
                    type: 'object',
                    properties: ['data' => new OA\Schema(type: 'object', properties: [
                        'ticket' => new OA\Schema(type: 'string'),
                        'expiresAt' => new OA\Schema(type: 'string', format: 'date-time'),
                        'url' => new OA\Schema(type: 'string'),
                    ])],
                )),
            ),
            new OA\Response(response: '409', description: 'Companion authority invalid', content: new OA\MediaType\Json(schema: new OA\Schema(ref: ApiError::class))),
        ],
    )]
    #[Route('/channel', name: 'channel_ticket', methods: ['POST'])]
    public function channel(#[MapRequestPayload] CompanionChannelRequest $input, Request $request): JsonResponse
    {
        $credential = $request->headers->get('X-Baander-Companion-Credential', '');

        return $this->successResponse($this->companions->channelTicket(
            $input->companionId,
            $credential,
            $this->origin(),
        ));
    }

    private function origin(): string
    {
        $parts = parse_url($this->applicationUrl);
        if (!is_array($parts) || !isset($parts['scheme'], $parts['host'])) {
            throw new \LogicException('Application URL must have an HTTP or HTTPS origin.');
        }
        $scheme = strtolower($parts['scheme']);
        $port = $parts['port'] ?? null;
        $suffix = $port === null || ($scheme === 'https' && $port === 443) || ($scheme === 'http' && $port === 80) ? '' : ':' . $port;

        return $scheme . '://' . strtolower($parts['host']) . $suffix;
    }

    private function getCurrentSecurityUser(): ?AuthenticatedUserIdentityInterface
    {
        $user = $this->security->getUser();

        return $user instanceof AuthenticatedUserIdentityInterface ? $user : null;
    }
}
