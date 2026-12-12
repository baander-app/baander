<?php

declare(strict_types=1);

namespace App\Auth\Infrastructure\Security\OAuth;

use App\Auth\Application\DTO\VerifiedDpopProof;
use App\Auth\Application\Exception\DpopStoreUnavailableException;
use Symfony\Component\EventDispatcher\Attribute\AsEventListener;
use Symfony\Component\HttpKernel\Event\RequestEvent;
use Symfony\Component\HttpKernel\KernelEvents;

/**
 * Requires a nonce-bearing DPoP proof (RFC 9449) on the guest setup routes that start a
 * session, with the answers password and passkey login give: an API error for a missing proof,
 * a `use_dpop_nonce` challenge with a fresh nonce for a stale or invalid one. A valid proof is
 * stored on the request as a VerifiedDpopProof, before the setup link is checked, so a nonce
 * challenge leaves the link unspent for the retry.
 *
 * While the nonce or jti store is unavailable the request is answered 503 with Retry-After.
 *
 * Priority 6, as TokenEndpointDpopListener: after routing, the rate limits and the firewall.
 */
final readonly class GuestSetupDpopListener
{
    public const array ROUTES = ['auth_guest_setup_passkey', 'auth_guest_setup_password'];

    public function __construct(
        private DpopTokenRequestVerifier $verifier,
    ) {
    }

    #[AsEventListener(event: KernelEvents::REQUEST, priority: 6)]
    public function onKernelRequest(RequestEvent $event): void
    {
        $request = $event->getRequest();
        if (!$event->isMainRequest() || !in_array($request->attributes->get('_route'), self::ROUTES, true)) {
            return;
        }

        try {
            $result = $this->verifier->verify($request);
            if (!is_string($result)) {
                $event->setResponse($result);

                return;
            }

            $request->attributes->set(VerifiedDpopProof::class, new VerifiedDpopProof($result, $this->verifier->issueNonce()));
        } catch (DpopStoreUnavailableException) {
            $event->setResponse(DpopStoreUnavailableResponse::create());
        }
    }
}
