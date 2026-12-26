<?php

declare(strict_types=1);

namespace App\Auth\Infrastructure\Security\OAuth;

use App\Auth\Application\DTO\VerifiedDpopProof;
use App\Auth\Application\Exception\DpopStoreUnavailableException;
use Symfony\Component\EventDispatcher\Attribute\AsEventListener;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Event\RequestEvent;
use Symfony\Component\HttpKernel\KernelEvents;

/**
 * Requires a nonce-bearing DPoP proof (RFC 9449) on every OAuth token endpoint request,
 * and checks the same way a proof sent to the pushed authorization request endpoint.
 *
 * A pushed authorization request may bind its key through the dpop_jkt parameter
 * instead (RFC 9449 section 10.1), so one without a DPoP header passes on without a
 * VerifiedDpopProof; one with the header gets every check below.
 *
 * A missing, stale or invalid proof is answered here, before any grant runs, with
 * an OAuth error: `use_dpop_nonce` when the proof lacks a fresh server nonce,
 * `invalid_dpop_proof` when the proof is missing or invalid. Each answer carries
 * a fresh nonce in the DPoP-Nonce header. A valid proof is stored on the request
 * as a VerifiedDpopProof; the token endpoint binds the issued tokens to its key
 * and returns its next nonce with the answer, success or OAuth error alike,
 * because a device polls repeatedly and each nonce is accepted once.
 *
 * While the nonce or jti store is unavailable nothing is decided: the request is
 * answered 503 with Retry-After and no nonce, before any grant runs.
 *
 * Priority 6 runs after routing (32), the auth rate limits (10), the firewall (8)
 * and the generic API limit (7).
 */
final readonly class TokenEndpointDpopListener
{
    public const string TOKEN_ROUTE = 'oauth_token';
    public const string PAR_ROUTE = 'oauth_par';

    public function __construct(
        private DpopTokenRequestVerifier $verifier,
    ) {
    }

    #[AsEventListener(event: KernelEvents::REQUEST, priority: 6)]
    public function onKernelRequest(RequestEvent $event): void
    {
        $request = $event->getRequest();
        $route = $request->attributes->get('_route');
        if (!$event->isMainRequest() || !in_array($route, [self::TOKEN_ROUTE, self::PAR_ROUTE], true)) {
            return;
        }
        if ($route === self::PAR_ROUTE && !$request->headers->has('DPoP')) {
            return;
        }

        try {
            $result = $this->verifier->inspect($request);
            if ($result instanceof DpopProofRejection) {
                $event->setResponse(new JsonResponse(
                    [
                        'error' => $result->oauthError(),
                        'error_description' => $result->description,
                        ...($result->fault === null ? [] : ['reason' => $result->fault->value]),
                    ],
                    Response::HTTP_BAD_REQUEST,
                    [
                        'DPoP-Nonce' => $this->verifier->issueNonce(),
                        'Cache-Control' => 'no-store',
                        'Pragma' => 'no-cache',
                    ],
                ));

                return;
            }

            $request->attributes->set(VerifiedDpopProof::class, new VerifiedDpopProof($result, $this->verifier->issueNonce()));
        } catch (DpopStoreUnavailableException) {
            $event->setResponse(DpopStoreUnavailableResponse::create());
        }
    }
}
