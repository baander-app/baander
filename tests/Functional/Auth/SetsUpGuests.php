<?php

declare(strict_types=1);

namespace App\Tests\Functional\Auth;

use App\Auth\Application\Command\User\CreateGuestAccountCommand;
use App\Auth\Application\DTO\GuestSetupLink;
use App\Auth\Domain\Model\GuestAccountExpiry;
use App\Auth\Domain\Model\User;
use App\Tests\Fixtures\Auth\FirstPartyOAuthClient;
use App\Tests\Fixtures\Auth\SignedDpopProof;
use App\Tests\Fixtures\Auth\WebAuthnTestCredential;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Messenger\Stamp\HandledStamp;

/**
 * Creates guest accounts and drives the setup page's requests: the token from the link's
 * fragment, the passkey ceremony and the password form, each with a nonce-bearing DPoP proof
 * where the request starts a session.
 */
trait SetsUpGuests
{
    /** @param list<string> $libraries */
    private function createGuest(GuestAccountExpiry $expiry = GuestAccountExpiry::Week, array $libraries = []): GuestSetupLink
    {
        $bus = static::getContainer()->get(MessageBusInterface::class);
        self::assertInstanceOf(MessageBusInterface::class, $bus);
        $link = $bus->dispatch(new CreateGuestAccountCommand('Party guest', $expiry, $libraries))
            ->last(HandledStamp::class)?->getResult();
        self::assertInstanceOf(GuestSetupLink::class, $link);

        return $link;
    }

    private static function setupToken(string $url): string
    {
        $fragment = parse_url($url, PHP_URL_FRAGMENT);
        self::assertIsString($fragment, $url);
        parse_str($fragment, $parameters);
        self::assertIsString($parameters['token'] ?? null, $url);

        return $parameters['token'];
    }

    private function inspectSetupToken(string $token): Response
    {
        return $this->setupRequest('/api/auth/guest-setup/inspect', ['token' => $token]);
    }

    private function guestPasskeyOptions(string $token): Response
    {
        return $this->setupRequest('/api/auth/guest-setup/passkey/options', ['token' => $token]);
    }

    /** Runs the passkey ceremony the setup page runs and sends its result with the token. */
    private function setUpGuestPasskey(User $guest, string $token): Response
    {
        $options = $this->assertJsonResponse($this->guestPasskeyOptions($token), 200, 'data')['data'];
        $relyingPartyId = $options['options']['rp']['id'];
        $credential = new WebAuthnTestCredential($guest->getPublicId()->toString(), $relyingPartyId);

        return $this->setupRequest('/api/auth/guest-setup/passkey', [
            'token' => $token,
            'challengeKey' => $options['challengeKey'],
            'response' => $credential->attest($options['options']['challenge'], 'https://' . $relyingPartyId),
            'name' => 'Guest phone',
        ], proof: true);
    }

    /** @param array<string, mixed> $fields the form's fields besides the token */
    private function setUpGuestPassword(string $token, array $fields): Response
    {
        return $this->setupRequest('/api/auth/guest-setup/password', ['token' => $token, ...$fields], proof: true);
    }

    /** @param array<string, mixed> $content */
    private function setupRequest(string $path, array $content, bool $proof = false): Response
    {
        $server = ['REMOTE_ADDR' => '198.51.100.190', 'CONTENT_TYPE' => 'application/json'];
        if ($proof) {
            // A setup signs the guest in on the first-party client, which `app:auth:setup-clients` seeds.
            FirstPartyOAuthClient::entity(static::getContainer(), $this->entityManager);
            $server['HTTP_DPOP'] = new SignedDpopProof()->createWithNonce('POST', 'http://localhost' . $path, $this->dpopNonce());
        }
        $this->client->request('POST', $path, [], [], $server, json_encode($content, JSON_THROW_ON_ERROR));

        return $this->client->getResponse();
    }

    /** A proof without a nonce is answered with a fresh one; nonces work at either endpoint. */
    private function dpopNonce(): string
    {
        $this->client->request('POST', '/api/auth/refresh', [], [], [
            'CONTENT_TYPE' => 'application/json',
            'HTTP_DPOP' => new SignedDpopProof()->create('POST', 'http://localhost/api/auth/refresh', 'no-access-token'),
        ], json_encode(['refreshToken' => 'nonce-probe-' . bin2hex(random_bytes(8))], JSON_THROW_ON_ERROR));
        $nonce = $this->client->getResponse()->headers->get('DPoP-Nonce');
        self::assertIsString($nonce, (string) $this->client->getResponse()->getContent());

        return $nonce;
    }

    private static function assertSetupRefused(Response $response, string $reason): void
    {
        self::assertSame(410, $response->getStatusCode(), (string) $response->getContent());
        $body = json_decode((string) $response->getContent(), true, flags: JSON_THROW_ON_ERROR);
        self::assertSame($reason, $body['error']['details']['reason'] ?? null, (string) $response->getContent());
    }
}
