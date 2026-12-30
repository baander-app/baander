<?php

declare(strict_types=1);

namespace App\Auth\Infrastructure\Security\OAuth;

use App\Auth\Application\Http\AccessTokenAttributes;
use App\Auth\Application\TvDeviceClient;
use App\Auth\Domain\Model\OAuth\TokenStanding;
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
use App\Shared\Domain\ValueObject\LibraryReadScope;

/**
 * Authenticates API requests using OAuth 2.0 access tokens.
 *
 * Extracts the token from the Authorization header, validates it with
 * DpopAwareBearerTokenValidator, and creates a Passport with
 * the user loaded from the database by public ID. A disabled account does not authenticate.
 * Whether the user's address is verified is set as a request attribute from that load, so
 * UnverifiedAccountListener can confine an unverified account.
 *
 * The validator's one read of the token also returns its TokenStanding, which every check
 * below uses. A token issued before the user's latest password change does not authenticate:
 * its credential epoch must not be behind the user's. The epoch is set as a request
 * attribute, so approvals made with the token carry it.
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
        private readonly AuthenticationFailureMessage $failureMessage,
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
        $standing = $validatedRequest->getAttribute(DpopAwareBearerTokenValidator::STANDING_ATTRIBUTE);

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

        if (!is_string($accessTokenId) || $accessTokenId === '' || !$standing instanceof TokenStanding) {
            throw new CustomUserMessageAuthenticationException(
                AuthenticationFailureMessage::INVALID_TOKEN,
                ['error_code' => 'AUTH_INVALID_TOKEN'],
            );
        }
        $request->attributes->set(AccessTokenAttributes::TOKEN_ID, $accessTokenId);
        if ($standing->credentialsChanged) {
            $this->logger->info('OAuth2 token issued before a password change refused.', ['access_token_id' => $accessTokenId]);
            throw new CustomUserMessageAuthenticationException(
                AuthenticationFailureMessage::INVALID_TOKEN,
                ['error_code' => 'AUTH_INVALID_TOKEN'],
            );
        }
        $request->attributes->set(AccessTokenAttributes::CREDENTIAL_EPOCH, $standing->credentialEpoch);
        $this->verifyTokenBinding($standing, $accessTokenId, $request);

        // Only the client registered as Baander's own, under its configured public ID, is first-party.
        $firstPartyClient = hash_equals($this->spaClientId, $clientId) && $standing->firstPartyClientId === $clientId;
        $firstParty = $firstPartyClient && $standing->grant->isFirstPartySignIn();
        $request->attributes->set(AccessTokenAttributes::CLIENT_ID, $clientId);
        $request->attributes->set(AccessTokenAttributes::FIRST_PARTY, $firstParty);
        $request->attributes->set(AccessTokenAttributes::SCOPES, $firstPartyClient ? [] : AccessTokenAttributes::scopes($scopes));

        $badge = new UserBadge(
            $userIdentifier,
            function (string $publicId) use ($firstParty, $clientId, $standing, $request): SecurityUser {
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

                $readsAllLibraries = TvDeviceClient::readsAllLibraries(
                    $clientId,
                    $standing->grant,
                    AccessTokenAttributes::scopes($request->attributes->get(AccessTokenAttributes::SCOPES)),
                    $user->hasRole('ROLE_ADMIN'),
                );

                return new SecurityUser(
                    $user->getId()->toString(),
                    $user->getEmail(),
                    $user->getPassword(),
                    match (true) {
                        $firstParty => $user->getRoles(),
                        $readsAllLibraries => ['ROLE_USER', LibraryReadScope::UNRESTRICTED_ROLE],
                        default => ['ROLE_USER'],
                    },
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
     * Enforce the token's client fingerprint binding.
     *
     * A token is bound when its login request sent the X-Baander-Client-Fingerprint
     * header. Every request with a bound token must send the same fingerprint.
     * Tokens issued without a fingerprint are unbound and ignore the header.
     */
    private function verifyTokenBinding(TokenStanding $standing, string $accessTokenId, Request $request): void
    {
        $storedFingerprint = $standing->clientFingerprint;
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
