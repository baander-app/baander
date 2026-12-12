<?php

declare(strict_types=1);

namespace App\Auth\Interface\Controller;

use App\Auth\Application\Command\User\CompleteGuestPasskeySetupCommand;
use App\Auth\Application\Command\User\CompleteGuestPasswordSetupCommand;
use App\Auth\Application\Command\User\StartGuestPasskeySetupCommand;
use App\Auth\Application\DTO\GuestSetupInvitation;
use App\Auth\Application\DTO\GuestSetupSession;
use App\Auth\Application\DTO\VerifiedDpopProof;
use App\Auth\Application\Exception\GuestPasskeySetupRefusedException;
use App\Auth\Application\Exception\GuestSetupRefusedException;
use App\Auth\Application\Exception\PasskeyChallengeUnavailableException;
use App\Auth\Application\Exception\PasswordPolicyException;
use App\Auth\Application\Query\User\InspectGuestSetupTokenQuery;
use App\Auth\Interface\Request\User\GuestPasskeySetupRequest;
use App\Auth\Interface\Request\User\GuestPasswordSetupRequest;
use App\Auth\Interface\Request\User\GuestSetupTokenRequest;
use App\Auth\Interface\Resource\TokenResource;
use App\Auth\Interface\Resource\UserResource;
use App\Shared\Application\Exception\HandlerFailure;
use App\Shared\Application\Http\BaanderHeader;
use App\Shared\Interface\Controller\ApiResponsesTrait;
use App\Shared\Interface\Controller\TranslatorTrait;
use App\Shared\Interface\DTO\ApiError;
use App\Shared\Interface\DTO\OAuthError;
use App\Shared\Interface\DTO\ValidationError;
use OpenApi\Spec as OA;
use Psr\Log\LoggerInterface;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Attribute\MapRequestPayload;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Messenger\Stamp\HandledStamp;
use Symfony\Component\Routing\Attribute\Route;

/**
 * The page a guest's setup link opens. Inspecting the link spends nothing, so a chat app's link
 * preview leaves it working; setting up a passkey or a password spends it and starts the
 * guest's first session, bound to the request's DPoP key.
 *
 * A link that was used, expired or is not valid answers 410 with `details.reason` `used`,
 * `expired` or `invalid`; a link replaced by a newer one, or for a disabled account, is not valid.
 */
#[OA\Tag(name: 'Auth', description: 'User registration, login, and profile management')]
#[Route('/api/auth/guest-setup', name: 'auth_guest_setup_')]
final class GuestSetupController
{
    use ApiResponsesTrait;
    use TranslatorTrait;

    private const string ISSUING_DESCRIPTION = 'Requires a DPoP proof carrying a server-issued nonce, as password login does; a nonce challenge leaves the link unspent for the retry. Spends the link, stores the credential and starts the first session in one transaction, so of two concurrent uses one signs in and the other is refused with `used`. The tokens are bound to the proof key, and the answer carries the next nonce in the DPoP-Nonce header.';

    public function __construct(
        private readonly MessageBusInterface $bus,
        private readonly LoggerInterface $logger,
    ) {
    }

    #[OA\Operation\Post(
        path: '/api/auth/guest-setup/inspect',
        summary: 'Show what a guest setup link sets up',
        description: 'Spends nothing.',
        requestBody: new OA\RequestBody(required: true, content: new OA\MediaType\Json(schema: new OA\Schema(ref: GuestSetupTokenRequest::class))),
        responses: [
            new OA\Response(
                response: '200',
                description: 'The link sets up this guest account',
                content: new OA\MediaType\Json(
                    schema: new OA\Schema(
                        type: 'object',
                        properties: [
                            'data' => new OA\Schema(
                                type: 'object',
                                properties: [
                                    'name' => new OA\Schema(description: 'The guest account\'s display name', type: 'string'),
                                    'expiresAt' => new OA\Schema(description: 'When the link stops working', type: 'string', format: 'date-time'),
                                ],
                                required: ['name', 'expiresAt'],
                            ),
                        ],
                    ),
                ),
            ),
            new OA\Response(
                response: '410',
                description: 'The link was used (`details.reason` `used`), expired (`expired`), or is not valid (`invalid`): unknown, replaced by a newer link, or for a disabled account',
                content: new OA\MediaType\Json(schema: new OA\Schema(ref: ApiError::class)),
            ),
            new OA\Response(
                response: '422',
                description: 'Validation error',
                content: new OA\MediaType\Json(schema: new OA\Schema(ref: ValidationError::class)),
            ),
        ],
        security: [],
    )]
    #[Route('/inspect', name: 'inspect', methods: ['POST'])]
    public function inspect(#[MapRequestPayload] GuestSetupTokenRequest $payload): JsonResponse
    {
        try {
            $invitation = $this->bus->dispatch(new InspectGuestSetupTokenQuery($payload->token))->last(HandledStamp::class)?->getResult();
        } catch (\Throwable $failure) {
            return $this->refusal($failure);
        }
        assert($invitation instanceof GuestSetupInvitation);

        return $this->successResponse([
            'name' => $invitation->name,
            'expiresAt' => $invitation->linkExpiresAt->format(\DateTimeInterface::ATOM),
        ]);
    }

    #[OA\Operation\Post(
        path: '/api/auth/guest-setup/passkey/options',
        summary: 'Start a guest\'s passkey setup',
        description: 'Returns the options for navigator.credentials.create(); spends nothing.',
        requestBody: new OA\RequestBody(required: true, content: new OA\MediaType\Json(schema: new OA\Schema(ref: GuestSetupTokenRequest::class))),
        responses: [
            new OA\Response(
                response: '200',
                description: 'Registration options',
                content: new OA\MediaType\Json(
                    schema: new OA\Schema(
                        type: 'object',
                        properties: [
                            'data' => new OA\Schema(
                                type: 'object',
                                properties: [
                                    'challengeKey' => new OA\Schema(description: 'Send it back with the attestation', type: 'string'),
                                    'options' => new OA\Schema(description: 'PublicKeyCredentialCreationOptions', type: 'object'),
                                ],
                                required: ['challengeKey', 'options'],
                            ),
                        ],
                    ),
                ),
            ),
            new OA\Response(
                response: '410',
                description: 'The link was used (`details.reason` `used`), expired (`expired`), or is not valid (`invalid`): unknown, replaced by a newer link, or for a disabled account',
                content: new OA\MediaType\Json(schema: new OA\Schema(ref: ApiError::class)),
            ),
            new OA\Response(
                response: '422',
                description: 'Validation error',
                content: new OA\MediaType\Json(schema: new OA\Schema(ref: ValidationError::class)),
            ),
            new OA\Response(
                response: '503',
                description: 'The passkey challenge store is unavailable; retry after the Retry-After delay.',
                headers: [
                    new OA\Header(header: 'Retry-After', description: 'Seconds to wait before retrying', schema: new OA\Schema(type: 'integer', example: 1)),
                ],
                content: new OA\MediaType\Json(schema: new OA\Schema(ref: ApiError::class)),
            ),
        ],
        security: [],
    )]
    #[Route('/passkey/options', name: 'passkey_options', methods: ['POST'])]
    public function passkeyOptions(#[MapRequestPayload] GuestSetupTokenRequest $payload): JsonResponse
    {
        try {
            $options = $this->bus->dispatch(new StartGuestPasskeySetupCommand($payload->token))->last(HandledStamp::class)?->getResult();
        } catch (\Throwable $failure) {
            return $this->refusal($failure);
        }
        assert(is_array($options));

        return $this->successResponse($options);
    }

    #[OA\Operation\Post(
        path: '/api/auth/guest-setup/passkey',
        summary: 'Set up a guest account with a passkey',
        description: self::ISSUING_DESCRIPTION,
        requestBody: new OA\RequestBody(required: true, content: new OA\MediaType\Json(schema: new OA\Schema(ref: GuestPasskeySetupRequest::class))),
        responses: [
            new OA\Response(
                response: '200',
                description: 'The guest is set up and signed in',
                headers: [
                    new OA\Header(header: 'DPoP-Nonce', description: 'The nonce for the next DPoP proof', schema: new OA\Schema(type: 'string')),
                ],
                content: new OA\MediaType\Json(
                    schema: new OA\Schema(
                        type: 'object',
                        properties: [
                            'data' => new OA\Schema(
                                allOf: [
                                    new OA\Schema(ref: TokenResource::class),
                                    new OA\Schema(type: 'object', properties: ['user' => new OA\Schema(ref: UserResource::class)], required: ['user']),
                                ],
                            ),
                        ],
                    ),
                ),
            ),
            new OA\Response(
                response: '400',
                description: 'DPoP nonce challenge (use_dpop_nonce) with a DPoP-Nonce header, or an invalid proof; a missing proof returns an ApiError. Or the challenge is unknown, spent or issued for another account (`details.reason` `invalid_challenge`), or the ceremony was refused (`details.reason` `passkey_registration_failed`); why it was refused is logged, not returned.',
                content: new OA\MediaType\Json(schema: new OA\Schema(oneOf: [new OA\Schema(ref: OAuthError::class), new OA\Schema(ref: ApiError::class)])),
            ),
            new OA\Response(
                response: '410',
                description: 'The link was used (`details.reason` `used`), expired (`expired`), or is not valid (`invalid`): unknown, replaced by a newer link, or for a disabled account',
                content: new OA\MediaType\Json(schema: new OA\Schema(ref: ApiError::class)),
            ),
            new OA\Response(
                response: '422',
                description: 'Validation error',
                content: new OA\MediaType\Json(schema: new OA\Schema(ref: ValidationError::class)),
            ),
            new OA\Response(
                response: '503',
                description: 'The passkey challenge store is unavailable; retry after the Retry-After delay.',
                headers: [
                    new OA\Header(header: 'Retry-After', description: 'Seconds to wait before retrying', schema: new OA\Schema(type: 'integer', example: 1)),
                ],
                content: new OA\MediaType\Json(schema: new OA\Schema(ref: ApiError::class)),
            ),
        ],
        security: [],
    )]
    #[Route('/passkey', name: 'passkey', methods: ['POST'])]
    public function passkey(#[MapRequestPayload] GuestPasskeySetupRequest $payload, Request $request): JsonResponse
    {
        $proof = self::proof($request);

        return $this->startSession($proof, new CompleteGuestPasskeySetupCommand(
            token: $payload->token,
            challengeKey: $payload->challengeKey,
            response: $payload->response,
            name: trim($payload->name),
            dpopJkt: $proof->jkt,
            ipAddress: $request->getClientIp(),
            userAgent: $request->headers->get('User-Agent'),
            clientFingerprint: $request->headers->get(BaanderHeader::ClientFingerprint->value),
        ));
    }

    #[OA\Operation\Post(
        path: '/api/auth/guest-setup/password',
        summary: 'Set up a guest account with a password',
        description: self::ISSUING_DESCRIPTION . ' The address is held as pending and sent a verification link; the guest signs in with it once the link is used. The answer is the same whether or not another account uses the address.',
        requestBody: new OA\RequestBody(required: true, content: new OA\MediaType\Json(schema: new OA\Schema(ref: GuestPasswordSetupRequest::class))),
        responses: [
            new OA\Response(
                response: '200',
                description: 'The guest is set up and signed in',
                headers: [
                    new OA\Header(header: 'DPoP-Nonce', description: 'The nonce for the next DPoP proof', schema: new OA\Schema(type: 'string')),
                ],
                content: new OA\MediaType\Json(
                    schema: new OA\Schema(
                        type: 'object',
                        properties: [
                            'data' => new OA\Schema(
                                allOf: [
                                    new OA\Schema(ref: TokenResource::class),
                                    new OA\Schema(type: 'object', properties: ['user' => new OA\Schema(ref: UserResource::class)], required: ['user']),
                                ],
                            ),
                        ],
                    ),
                ),
            ),
            new OA\Response(
                response: '400',
                description: 'DPoP nonce challenge (use_dpop_nonce) with a DPoP-Nonce header, or an invalid proof; a missing proof returns an ApiError.',
                content: new OA\MediaType\Json(schema: new OA\Schema(oneOf: [new OA\Schema(ref: OAuthError::class), new OA\Schema(ref: ApiError::class)])),
            ),
            new OA\Response(
                response: '410',
                description: 'The link was used (`details.reason` `used`), expired (`expired`), or is not valid (`invalid`): unknown, replaced by a newer link, or for a disabled account',
                content: new OA\MediaType\Json(schema: new OA\Schema(ref: ApiError::class)),
            ),
            new OA\Response(
                response: '422',
                description: 'Validation error',
                content: new OA\MediaType\Json(schema: new OA\Schema(ref: ValidationError::class)),
            ),
        ],
        security: [],
    )]
    #[Route('/password', name: 'password', methods: ['POST'])]
    public function password(#[MapRequestPayload] GuestPasswordSetupRequest $payload, Request $request): JsonResponse
    {
        $proof = self::proof($request);

        return $this->startSession($proof, new CompleteGuestPasswordSetupCommand(
            token: $payload->token,
            email: $payload->email,
            password: $payload->password,
            dpopJkt: $proof->jkt,
            ipAddress: $request->getClientIp(),
            userAgent: $request->headers->get('User-Agent'),
            clientFingerprint: $request->headers->get(BaanderHeader::ClientFingerprint->value),
        ));
    }

    private function startSession(VerifiedDpopProof $proof, object $command): JsonResponse
    {
        try {
            $session = $this->bus->dispatch($command)->last(HandledStamp::class)?->getResult();
        } catch (\Throwable $failure) {
            return $this->refusal($failure);
        }
        assert($session instanceof GuestSetupSession);

        $response = $this->successResponse([
            ...TokenResource::from($session->tokens),
            'user' => UserResource::from($session->user),
        ]);
        $response->headers->set('DPoP-Nonce', $proof->nextNonce);
        $response->headers->set('Cache-Control', 'no-store');

        return $response;
    }

    /** GuestSetupDpopListener stores the proof before the controller runs; a route it does not cover has none. */
    private static function proof(Request $request): VerifiedDpopProof
    {
        $proof = $request->attributes->get(VerifiedDpopProof::class);
        if (!$proof instanceof VerifiedDpopProof) {
            throw new \LogicException('A guest setup route that starts a session ran without a verified DPoP proof.');
        }

        return $proof;
    }

    /** The answers for the refusals the setup handlers report; anything else reaches ExceptionSubscriber. */
    private function refusal(\Throwable $failure): JsonResponse
    {
        $cause = HandlerFailure::cause($failure);

        return match (true) {
            $cause instanceof GuestSetupRefusedException => $this->errorResponse(
                $this->trans('errors.guest_setup_' . $cause->refusal->value, domain: 'auth'),
                Response::HTTP_GONE,
                ['reason' => $cause->refusal->value],
            ),
            $cause instanceof GuestPasskeySetupRefusedException => $this->passkeyRefused($cause),
            $cause instanceof PasskeyChallengeUnavailableException => $this->passkeyUnavailable(),
            $cause instanceof PasswordPolicyException => $this->errorResponse($cause->getMessage(), Response::HTTP_UNPROCESSABLE_ENTITY),
            default => throw $failure,
        };
    }

    private function passkeyRefused(GuestPasskeySetupRefusedException $refused): JsonResponse
    {
        $this->logger->info('Guest passkey setup refused.', ['exception' => $refused->getPrevious() ?? $refused]);

        return $this->errorResponse(
            $this->trans('errors.' . $refused->reason, domain: 'auth'),
            details: ['reason' => $refused->reason],
        );
    }

    private function passkeyUnavailable(): JsonResponse
    {
        $response = $this->errorResponse($this->trans('errors.passkey_unavailable', domain: 'auth'), Response::HTTP_SERVICE_UNAVAILABLE);
        $response->headers->set('Retry-After', (string) PasskeyChallengeUnavailableException::RETRY_AFTER_SECONDS);
        $response->headers->set('Cache-Control', 'no-store');

        return $response;
    }




}
