<?php

declare(strict_types=1);

namespace App\Media\Interface\Controller;

use App\Media\Interface\Resource\ReceiverGrantResource;
use App\Session\Application\Port\ReceiverPlaybackGrantInterface;
use App\Shared\Interface\Controller\ApiResponsesTrait;
use App\Shared\Interface\DTO\ApiError;
use OpenApi\Spec as OA;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Routing\Attribute\Route;

#[OA\Tag(name: 'Media', description: 'Media file and streaming endpoints')]
final readonly class ReceiverGrantRenewalController
{
    use ApiResponsesTrait;

    public function __construct(private ReceiverPlaybackGrantInterface $grants) {}

    #[OA\Operation\Post(
        path: '/api/receiver-grants/{grantId}/renew-with-token',
        summary: 'Renew a receiver grant with its narrow receiver renewal credential',
        responses: [
            new OA\Response(
                response: '200',
                description: 'Renewed receiver grant',
                content: new OA\MediaType\Json(schema: new OA\Schema(type: 'object', properties: ['data' => new OA\Schema(ref: ReceiverGrantResource::class)])),
            ),
            new OA\Response(response: '409', description: 'Receiver renewal refused', content: new OA\MediaType\Json(schema: new OA\Schema(ref: ApiError::class))),
        ],
    )]
    #[Route('/api/receiver-grants/{grantId}/renew-with-token', name: 'receiver_grant_renew_token', methods: ['POST'])]
    public function renew(string $grantId, Request $request): JsonResponse
    {
        try {
            $grant = $this->grants->renewWithToken($grantId, $request->headers->get('X-Baander-Receiver-Credential', ''));
        } catch (\InvalidArgumentException $error) {
            return $this->errorResponse($error->getMessage());
        }

        return new JsonResponse(['data' => ReceiverGrantResource::from($grant)], 200, ['Cache-Control' => 'private, no-store']);
    }
}
