<?php

declare(strict_types=1);

namespace App\Auth\Interface\Controller;

use App\Auth\Application\DTO\WebSocketIdentity;
use App\Auth\Application\Http\AccessTokenAttributes;
use App\Auth\Application\Exception\WebSocketOriginRejectedException;
use App\Auth\Application\Exception\WebSocketTicketRejectedException;
use App\Auth\Application\Exception\WebSocketTicketUnavailableException;
use App\Auth\Application\Port\AuthenticatedUserIdentityInterface;
use App\Auth\Application\Port\WebSocketTicketIssuerInterface;
use App\Auth\Interface\Resource\WebSocketTicketResource;
use App\Shared\Interface\Controller\ApiResponsesTrait;
use App\Shared\Interface\DTO\ApiError;
use OpenApi\Spec as OA;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Routing\Attribute\Route;

#[OA\Tag(name: 'Auth', description: 'User registration, login, and profile management')]
final readonly class WebSocketTicketController
{
    use ApiResponsesTrait;

    public function __construct(private Security $security, private WebSocketTicketIssuerInterface $tickets) {}

    #[OA\Operation\Post(
        path: '/api/ws/tickets',
        summary: 'Issue a single-use WebSocket handshake ticket',
        parameters: [
            new OA\Parameter(
                name: 'Origin',
                in: 'header',
                required: true,
                schema: new OA\Schema(type: 'string'),
            ),
        ],
        responses: [
            new OA\Response(
                response: '200',
                description: 'A ticket valid for at most thirty seconds',
                content: new OA\MediaType\Json(
                    schema: new OA\Schema(
                        type: 'object',
                        properties: [
                            'data' => new OA\Schema(ref: WebSocketTicketResource::class),
                        ],
                    ),
                ),
            ),
            new OA\Response(
                response: '401',
                description: 'Authentication required',
                content: new OA\MediaType\Json(
                    schema: new OA\Schema(ref: ApiError::class),
                ),
            ),
            new OA\Response(
                response: '403',
                description: 'DPoP proof or Origin refused',
                content: new OA\MediaType\Json(
                    schema: new OA\Schema(ref: ApiError::class),
                ),
            ),
            new OA\Response(
                response: '503',
                description: 'Ticket authorization or storage unavailable',
                content: new OA\MediaType\Json(
                    schema: new OA\Schema(ref: ApiError::class),
                ),
            ),
        ],
    )]
    #[Route('/api/ws/tickets', name: 'auth_websocket_ticket', methods: ['POST'])]
    public function issue(Request $request): JsonResponse
    {
        $user = $this->security->getUser();
        $tokenId = $request->attributes->get(AccessTokenAttributes::TOKEN_ID);
        if (!$user instanceof AuthenticatedUserIdentityInterface || !is_string($tokenId) || $tokenId === '') {
            $response = $this->unauthorized();
        } else {
            try {
                $ticket = $this->tickets->issue(self::identity($user, $tokenId, $request), $request->headers->get('Origin', ''));
                $response = $this->successResponse(WebSocketTicketResource::from($ticket));
            } catch (WebSocketOriginRejectedException) {
                $response = $this->forbidden('WebSocket Origin is not allowed.');
            } catch (WebSocketTicketRejectedException) {
                $response = $this->unauthorized();
            } catch (WebSocketTicketUnavailableException) {
                $response = $this->errorResponse('WebSocket authentication is temporarily unavailable.', 503);
                $response->headers->set('Retry-After', '1');
            }
        }
        $response->headers->set('Cache-Control', 'no-store');

        return $response;
    }

    /** The connection acts with the authority the API authenticator found on this request's token. */
    private static function identity(AuthenticatedUserIdentityInterface $user, string $tokenId, Request $request): WebSocketIdentity
    {
        $firstParty = AccessTokenAttributes::isFirstParty($request->attributes->get(AccessTokenAttributes::FIRST_PARTY));

        return new WebSocketIdentity(
            $user->getId(),
            $tokenId,
            $firstParty,
            $firstParty ? [] : AccessTokenAttributes::scopes($request->attributes->get(AccessTokenAttributes::SCOPES)),
        );
    }
}
