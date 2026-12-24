<?php

declare(strict_types=1);

namespace App\Auth\Infrastructure\Security\OAuth;

use App\Auth\Domain\Model\OAuth\TokenId;
use App\Auth\Domain\Model\OAuth\TokenStanding;
use App\Auth\Domain\Repository\OAuth\AccessTokenRepositoryInterface;
use Lcobucci\JWT\Validation\Constraint\LooseValidAt;
use Lcobucci\JWT\Validation\Validator;
use League\OAuth2\Server\Exception\OAuthServerException;
use Psr\Clock\ClockInterface;
use Psr\Http\Message\ServerRequestInterface;

/**
 * Validates the access token of an API request and names what it authorizes.
 *
 * The signing key decides the algorithm: a token signed under another one, or by another
 * key, is refused whatever its header says. An accepted token is also inside its validity
 * (the `iat`, `nbf` and `exp` claims it carries, with no leeway), names the configured
 * issuer in `iss` (RFC 9068 section 4) and in `aud`, and has a stored row that is neither
 * revoked nor expired. Every refusal is the same access-denied error.
 *
 * The validated request carries the token id, client id, user id and scopes as attributes, the
 * DPoP key binding of a bound token, and what storage says about the token.
 */
final class DpopAwareBearerTokenValidator
{
    /**
     * The request attribute carrying the cnf.jkt claim of a DPoP-bound token: the
     * thumbprint of the key the token is bound to. Absent for an unbound token.
     */
    public const string DPOP_JKT_ATTRIBUTE = 'oauth_dpop_jkt';

    /** The request attribute carrying the token's TokenStanding, from the read that found it live. */
    public const string STANDING_ATTRIBUTE = 'oauth_token_standing';

    /** @param string $issuer The issuer identifier, which is also the audience a token must name */
    public function __construct(
        private readonly AccessTokenSigningKey $signingKey,
        private readonly AccessTokenRepositoryInterface $accessTokenRepository,
        private readonly ClockInterface $clock,
        private readonly string $issuer,
    ) {
    }

    /**
     * @throws OAuthServerException when the request carries no access token this server accepts
     */
    public function validateAuthorization(ServerRequestInterface $request): ServerRequestInterface
    {
        if (!$request->hasHeader('Authorization')) {
            throw OAuthServerException::accessDenied('Missing "Authorization" header');
        }
        $jwt = trim((string) preg_replace('/^\s*Bearer\s/i', '', $request->getHeader('Authorization')[0]));
        if ($jwt === '') {
            throw OAuthServerException::accessDenied('Missing "Bearer" token');
        }

        $token = $this->signingKey->verified($jwt);
        if ($token === null || !(new Validator())->validate($token, new LooseValidAt($this->clock))) {
            throw OAuthServerException::accessDenied('Access token could not be verified');
        }
        $claims = $token->claims();

        // The parser gives `aud` as a list for a string and for a list, and leaves any other shape as it is.
        $audiences = $claims->get('aud');
        if (!is_array($audiences) || !array_is_list($audiences)
            || array_any($audiences, static fn (mixed $audience): bool => !is_string($audience))
            || !in_array($this->issuer, $audiences, true)) {
            throw OAuthServerException::accessDenied('Access token audience does not match resource server identifier');
        }

        if ($claims->get('iss') !== $this->issuer) {
            throw OAuthServerException::accessDenied('Access token issuer does not match the authorization server');
        }

        $clientId = $claims->get('client_id');
        if ($clientId !== null && (!is_string($clientId) || $clientId === '')) {
            throw OAuthServerException::accessDenied('Access token client identifier is invalid');
        }

        $tokenId = $claims->get('jti');
        if (!is_string($tokenId) || $tokenId === '') {
            throw OAuthServerException::accessDenied('Access token has no identifier');
        }
        $standing = $this->standingOf($tokenId);
        if ($standing === null) {
            throw OAuthServerException::accessDenied('Access token has been revoked');
        }

        $validatedRequest = $request
            ->withAttribute('oauth_access_token_id', $tokenId)
            ->withAttribute('oauth_client_id', $clientId)
            ->withAttribute('oauth_user_id', $claims->get('sub'))
            ->withAttribute('oauth_scopes', $claims->get('scopes'))
            ->withAttribute(self::STANDING_ATTRIBUTE, $standing);

        $cnf = $claims->get('cnf');
        $jkt = is_array($cnf) ? ($cnf['jkt'] ?? null) : null;

        return is_string($jkt) && $jkt !== ''
            ? $validatedRequest->withAttribute(self::DPOP_JKT_ATTRIBUTE, $jkt)
            : $validatedRequest;
    }

    /** An identifier this server could not have issued names no stored token. */
    private function standingOf(string $tokenId): ?TokenStanding
    {
        try {
            $id = TokenId::fromString($tokenId);
        } catch (\InvalidArgumentException) {
            return null;
        }

        return $this->accessTokenRepository->standingOf($id, $this->clock->now());
    }
}
