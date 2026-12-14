<?php

declare(strict_types=1);

namespace App\Auth\Infrastructure\Security\OAuth;

use App\Auth\Application\Http\AccessTokenAttributes;
use App\Auth\Domain\Model\OAuth\TokenId;
use App\Auth\Domain\Model\OAuth\TokenIssuance;
use App\Auth\Domain\Repository\OAuth\AccessTokenRepositoryInterface;
use App\Auth\Domain\Repository\OAuth\ClientRepositoryInterface;
use App\Auth\Domain\Repository\OAuth\TokenMetadataRepositoryInterface;
use App\Auth\Domain\Repository\UserRepositoryInterface;
use App\Auth\Infrastructure\Security\AuthenticationFailureMessage;
use App\Auth\Infrastructure\Security\SecurityUser;
use App\Shared\Application\Http\BaanderHeader;
use App\Shared\Domain\Model\PublicId;
use League\OAuth2\Server\Exception\OAuthServerException;
use Psr\Log\LoggerInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Bridge\PsrHttpMessage\HttpMessageFactoryInterface;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Security\Core\Authentication\Token\TokenInterface;
use Symfony\Component\Security\Core\Exception\AuthenticationException;
use Symfony\Component\Security\Core\Exception\CustomUserMessageAuthenticationException;
use Symfony\Component\Security\Http\Authenticator\AbstractAuthenticator;
use Symfony\Component\Security\Http\Authenticator\Passport\Badge\UserBadge;
use Symfony\Component\Security\Http\Authenticator\Passport\Passport;
use Symfony\Component\Security\Http\Authenticator\Passport\SelfValidatingPassport;

/**
 * Authenticates API requests using OAuth 2.0 access tokens.
 *
 * Extracts the token from the Authorization header, validates it with
 * DpopAwareBearerTokenValidator, and creates a Passport with
 * the user loaded from the database by public ID. A disabled account does not authenticate.
 * Whether the user's address is verified is set as a request attribute from that load, so
 * UnverifiedAccountListener can confine an unverified account.
 *
 * A token issued before the user's latest password change does not authenticate: its
 * credential epoch, read from storage with the user's, must not be behind. The epoch is
 * set as a request attribute, so approvals made with the token carry it. The same read
 * returns the sign-in grant that started the token's chain.
 *
 * A DPoP-bound token is accepted under the DPoP scheme only (RFC 9449 section 7.1);
 * presented as a Bearer token it is refused like any other invalid token. The
 * proof itself is verified later by the DPoP binding listener.
 *
 * The token's client, whether it is first-party and its scopes are set as request
 * attributes (AccessTokenAttributes). A token is first-party only when its client is
 * the first-party client registered as `auth.spa_client_id` and its chain began with a
 * password or passkey sign-in. Any other token is delegated, reaches only what its
 * scopes cover, and authenticates its user with ROLE_USER alone, so no admin authority
 * travels with it. Tokens of the first-party client carry no scopes: one that a delegated
 * grant issued around the issuance check reaches public routes only.
 */
final class OAuth2Authenticator extends AbstractAuthenticator
{
    public function __construct(
        private readonly DpopAwareBearerTokenValidator $tokenValidator,
        private readonly UserRepositoryInterface $userRepository,
        private readonly HttpMessageFactoryInterface $psrHttpFactory,
        private readonly LoggerInterface $logger,
        private readonly TokenMetadataRepositoryInterface $tokenMetadataRepository,
        private readonly AuthenticationFailureMessage $failureMessage,
        private readonly ClientRepositoryInterface $clientRepository,
        private readonly AccessTokenRepositoryInterface $accessTokenRepository,
        #[Autowire(param: 'auth.spa_client_id')]
        private readonly string $spaClientId,
    ) {
    }

    public function supports(Request $request): bool
    {
        $authHeader = $request->headers->get('Authorization', '');

        return $authHeader !== ''
            && (str_starts_with($authHeader, 'Bearer ') || str_starts_with($authHeader, 'DPoP '));
    }

    public function authenticate(Request $request): Passport
    {
        $psrRequest = $this->psrHttpFactory->createRequest($request);

        $authHeader = (string) $request->headers->get('Authorization', '');
        $presentedAsDpop = str_starts_with($authHeader, 'DPoP ');
        if ($presentedAsDpop) {
            $psrRequest = $psrRequest->withHeader('Authorization', 'Bearer ' . substr($authHeader, 5));
        }

        try {
            $validatedRequest = $this->tokenValidator->validateAuthorization($psrRequest);
        } catch (OAuthServerException $exception) {
            $this->logger->debug('OAuth2 authentication failed.', ['exception' => $exception]);
            throw new CustomUserMessageAuthenticationException(
                AuthenticationFailureMessage::INVALID_TOKEN,
                ['error_code' => 'AUTH_INVALID_TOKEN'],
            );
        }

        $userIdentifier = $validatedRequest->getAttribute('oauth_user_id');
        $clientId = $validatedRequest->getAttribute('oauth_client_id');
        $scopes = $validatedRequest->getAttribute('oauth_scopes', []);
        $accessTokenId = $validatedRequest->getAttribute('oauth_access_token_id');
        $dpopJkt = $validatedRequest->getAttribute(DpopAwareBearerTokenValidator::DPOP_JKT_ATTRIBUTE);

        if (!is_string($userIdentifier) || $userIdentifier === '') {
            throw new CustomUserMessageAuthenticationException(
                AuthenticationFailureMessage::INVALID_TOKEN,
                ['error_code' => 'AUTH_INVALID_TOKEN'],
            );
        }

        try {
            PublicId::fromString($userIdentifier);
            if (!is_string($clientId)) {
                throw new \InvalidArgumentException('Missing client identity.');
            }
            PublicId::fromString($clientId);
        } catch (\InvalidArgumentException) {
            throw new CustomUserMessageAuthenticationException(
                AuthenticationFailureMessage::INVALID_TOKEN,
                ['error_code' => 'AUTH_INVALID_TOKEN'],
            );
        }

        if ($dpopJkt !== null && !$presentedAsDpop) {
            // The thumbprint names the bound key; the token itself is never logged.
            $this->logger->info('DPoP-bound token presented under the Bearer scheme refused.', [
                'access_token_id' => $accessTokenId,
                'jkt' => $dpopJkt,
            ]);

            throw new CustomUserMessageAuthenticationException(
                AuthenticationFailureMessage::INVALID_TOKEN,
                ['error_code' => 'AUTH_INVALID_TOKEN'],
            );
        }

        if (!is_string($accessTokenId) || $accessTokenId === '') {
            throw new CustomUserMessageAuthenticationException(
                AuthenticationFailureMessage::INVALID_TOKEN,
                ['error_code' => 'AUTH_INVALID_TOKEN'],
            );
        }
        $request->attributes->set(AccessTokenAttributes::TOKEN_ID, $accessTokenId);
        $issuance = $this->currentIssuance($accessTokenId);
        $request->attributes->set(AccessTokenAttributes::CREDENTIAL_EPOCH, $issuance->credentialEpoch);

        // Enforce the client fingerprint binding of tokens issued with a fingerprint.
        $this->verifyTokenBinding($accessTokenId, $request);

        $firstPartyClient = $this->isFirstPartyClient($clientId);
        $firstParty = $firstPartyClient && $issuance->grant->isFirstPartySignIn();
        $request->attributes->set(AccessTokenAttributes::CLIENT_ID, $clientId);
        $request->attributes->set(AccessTokenAttributes::FIRST_PARTY, $firstParty);
        $request->attributes->set(AccessTokenAttributes::SCOPES, $firstPartyClient ? [] : AccessTokenAttributes::scopes($scopes));

        $badge = new UserBadge(
            $userIdentifier,
            function (string $publicId) use ($firstParty, $request): SecurityUser {
                $user = $this->userRepository->findByPublicId(PublicId::fromString($publicId));

                if ($user === null) {
                    $this->logger->warning('OAuth2 authenticated user not found in database.', ['public_id' => $publicId]);
                    throw new CustomUserMessageAuthenticationException(
                        AuthenticationFailureMessage::INVALID_TOKEN,
                        ['error_code' => 'AUTH_INVALID_TOKEN'],
                    );
                }

                // Disabling revokes the account's tokens; this also refuses any token
                // issued past that revocation, such as by a refresh racing the disable, and
                // every token of a guest from its expiry until the sweep disables it.
                if ($user->isAccessEndedAt(new \DateTimeImmutable())) {
                    $this->logger->info('OAuth2 token of a disabled account or an expired guest refused.', ['public_id' => $publicId]);
                    throw new CustomUserMessageAuthenticationException(
                        AuthenticationFailureMessage::INVALID_TOKEN,
                        ['error_code' => 'AUTH_INVALID_TOKEN'],
                    );
                }
                $request->attributes->set(AccessTokenAttributes::EMAIL_VERIFIED, $user->isEmailVerified());

                return new SecurityUser(
                    $user->getId()->toString(),
                    $user->getEmail(),
                    $user->getPassword(),
                    $firstParty ? $user->getRoles() : ['ROLE_USER'],
                );
            },
        );

        return new SelfValidatingPassport($badge);
    }

    public function onAuthenticationSuccess(Request $request, TokenInterface $token, string $firewallName): ?Response
    {
        return null;
    }

    /**
     * The token's sign-in grant and credential epoch, when the user's credentials have not
     * changed since it was issued; otherwise the token is refused.
     */
    private function currentIssuance(string $accessTokenId): TokenIssuance
    {
        try {
            $issuance = $this->accessTokenRepository->currentIssuance(TokenId::fromString($accessTokenId));
        } catch (\InvalidArgumentException) {
            $issuance = null;
        }
        if ($issuance === null) {
            $this->logger->info('OAuth2 token issued before a password change refused.', ['access_token_id' => $accessTokenId]);
            throw new CustomUserMessageAuthenticationException(
                AuthenticationFailureMessage::INVALID_TOKEN,
                ['error_code' => 'AUTH_INVALID_TOKEN'],
            );
        }

        return $issuance;
    }

    /** Only the client registered as Baander's own, under its configured public ID, is first-party. */
    private function isFirstPartyClient(string $clientId): bool
    {
        if (!hash_equals($this->spaClientId, $clientId)) {
            return false;
        }

        return $this->clientRepository->isFirstPartyClient(PublicId::fromString($clientId));
    }

    /**
     * Enforce the token's client fingerprint binding.
     *
     * A token is bound when its login request sent the X-Baander-Client-Fingerprint
     * header. Every request with a bound token must send the same fingerprint.
     * Tokens issued without a fingerprint are unbound and ignore the header.
     */
    private function verifyTokenBinding(?string $accessTokenId, Request $request): void
    {
        if ($accessTokenId === null || trim($accessTokenId) === '') {
            return;
        }

        try {
            // The JWT jti is the access token's public identifier.
            $metadata = $this->tokenMetadataRepository->findByTokenId(TokenId::fromString($accessTokenId));
        } catch (\Throwable $e) {
            $this->logger->warning('Failed to load token metadata for binding check.', [
                'exception' => $e,
            ]);

            throw new CustomUserMessageAuthenticationException(
                AuthenticationFailureMessage::INVALID_TOKEN,
                ['error_code' => 'AUTH_INVALID_TOKEN'],
            );
        }

        $storedFingerprint = $metadata?->getClientFingerprint();
        if ($storedFingerprint === null || $storedFingerprint === '') {
            return;
        }

        $requestFingerprint = (string) $request->headers->get(BaanderHeader::ClientFingerprint->value, '');
        if (!hash_equals($storedFingerprint, $requestFingerprint)) {
            $this->logger->warning('Token client fingerprint mismatch.', [
                'access_token_id' => $accessTokenId,
            ]);

            throw new CustomUserMessageAuthenticationException(
                AuthenticationFailureMessage::INVALID_TOKEN,
                ['error_code' => 'AUTH_INVALID_TOKEN'],
            );
        }
    }

    public function onAuthenticationFailure(Request $request, AuthenticationException $exception): Response
    {
        $messageData = $exception instanceof CustomUserMessageAuthenticationException
            ? $exception->getMessageData()
            : [];

        $errorCode = $messageData['error_code'] ?? 'AUTH_INVALID_TOKEN';

        return new JsonResponse([
            'error' => [
                'message' => $this->failureMessage->of($exception, $request),
                'code' => $errorCode,
            ],
        ], Response::HTTP_UNAUTHORIZED);
    }
}
