<?php

declare(strict_types=1);

namespace App\Auth\Infrastructure\Security\Passkey;

use App\Auth\Application\Exception\PasskeyChallengeUnavailableException;
use App\Auth\Application\Port\PasskeyChallengeStoreInterface;
use App\Auth\Application\Port\PasskeyRegistrationInterface;
use App\Auth\Application\Port\PasskeyVerifierInterface;
use App\Shared\Application\Http\PublicOrigins;
use App\Shared\Domain\Model\PublicId;
use JsonException;
use Psr\EventDispatcher\EventDispatcherInterface;
use Psr\Log\LoggerInterface;
use Random\RandomException;
use RuntimeException;
use Symfony\Component\DependencyInjection\Attribute\AsAlias;
use Symfony\Component\Serializer\Exception\ExceptionInterface as SerializerExceptionInterface;
use Symfony\Component\Serializer\Normalizer\AbstractObjectNormalizer;
use Symfony\Component\Serializer\Encoder\JsonEncoder;
use Symfony\Component\Serializer\SerializerInterface;
use Symfony\Component\Uid\Uuid as SymfonyUuid;
use Webauthn\AttestationStatement\AndroidKeyAttestationStatementSupport;
use Webauthn\AttestationStatement\AppleAttestationStatementSupport;
use Webauthn\AttestationStatement\AttestationStatementSupportManager;
use Webauthn\AttestationStatement\FidoU2FAttestationStatementSupport;
use Webauthn\AttestationStatement\NoneAttestationStatementSupport;
use Webauthn\AttestationStatement\PackedAttestationStatementSupport;
use Webauthn\AttestationStatement\TPMAttestationStatementSupport;
use Webauthn\AuthenticatorAssertionResponse;
use Webauthn\AuthenticatorAssertionResponseValidator;
use Webauthn\AuthenticatorAttestationResponse;
use Webauthn\AuthenticatorAttestationResponseValidator;
use Webauthn\AuthenticatorSelectionCriteria;
use Webauthn\CeremonyStep\CeremonyStepManagerFactory;
use Webauthn\Counter\CounterChecker;
use Webauthn\CredentialRecord;
use Webauthn\Denormalizer\WebauthnSerializerFactory;
use Webauthn\Exception\AuthenticatorResponseVerificationException;
use Webauthn\PublicKeyCredential;
use Webauthn\PublicKeyCredentialCreationOptions;
use Webauthn\PublicKeyCredentialDescriptor;
use Webauthn\PublicKeyCredentialParameters;
use Webauthn\PublicKeyCredentialRequestOptions;
use Webauthn\PublicKeyCredentialRpEntity;
use Webauthn\PublicKeyCredentialUserEntity;
use Webauthn\Signal\AllAcceptedCredentials;
use Webauthn\Signal\CurrentUserDetails;
use Webauthn\TrustPath\EmptyTrustPath;

/**
 * WebAuthn ceremony handler using web-auth/webauthn-lib directly.
 *
 * Provides challenge generation, registration verification, and authentication
 * verification for passkey (WebAuthn) flows. Uses CeremonyStepManagerFactory
 * from webauthn-lib v5 for proper cryptographic verification.
 *
 * Each challenge is stored for one ceremony: a registration or a step-up for the user who
 * asked for it, or an anonymous login whose challenge key is its only identity. It can be
 * consumed once, from any worker, and only by the ceremony it was issued for.
 *
 * The relying party ID is the host of the public URL (APP_URL). Every ceremony accepts only
 * the public origins whose host is that ID or a subdomain of it, each matched exactly, port
 * included; a browser runs a ceremony for this relying party from no other origin. Sign-in is
 * discoverable: its options name no account and list no credential. Step-up options list the
 * signed-in user's credentials and require user verification.
 */
#[AsAlias(PasskeyRegistrationInterface::class)]
final class PasskeyService implements PasskeyVerifierInterface, PasskeyRegistrationInterface
{
    private const int CHALLENGE_TTL_SECONDS = 300;
    private const string LOGIN_CEREMONY = 'login';

    private readonly string $relyingPartyId;
    private readonly SerializerInterface $serializer;
    private readonly AuthenticatorAttestationResponseValidator $attestationValidator;
    private readonly AuthenticatorAssertionResponseValidator $assertionValidator;

    /** @var list<int> The identifiers the algorithm manager verifies, which are those registration offers */
    private readonly array $supportedAlgorithmIds;

    /**
     * @param list<int> $supportedAlgorithmIds COSE algorithm identifiers in order of preference
     *     (`auth.passkey.algorithms`). One without a verifier is not offered; PasskeyAlgorithmsPass
     *     refuses a container configured with one.
     */
    public function __construct(
        PublicOrigins $publicOrigins,
        private readonly string $appName,
        private readonly int $timeout,
        private readonly string $authenticatorAttachment,
        private readonly string $userVerification,
        private readonly string $residentKey,
        private readonly string $attestation,
        private readonly CounterChecker $counterChecker,
        private readonly EventDispatcherInterface $eventDispatcher,
        private readonly LoggerInterface $logger,
        private readonly PasskeyChallengeStoreInterface $challenges,
        array $supportedAlgorithmIds,
        private readonly JsonEncoder $jsonEncoder,
    ) {
        $this->relyingPartyId = (string) parse_url($publicOrigins->primary, PHP_URL_HOST);

        $algorithmManager = PasskeyAlgorithms::manager($supportedAlgorithmIds);
        $this->supportedAlgorithmIds = iterator_to_array($algorithmManager->list(), false);

        // With the preference `none` a client answers with `none`, or with `packed` when it
        // passes a self attestation through unchanged. The device formats are parsed only when
        // attestation is requested; otherwise such a statement is refused by its name, before
        // that format's parser reads it.
        $attestationStatementSupportManager = new AttestationStatementSupportManager();
        $attestationStatementSupportManager->add(NoneAttestationStatementSupport::create());
        $attestationStatementSupportManager->add(PackedAttestationStatementSupport::create($algorithmManager));
        if ($this->attestation !== 'none') {
            $attestationStatementSupportManager->add(FidoU2FAttestationStatementSupport::create());
            $attestationStatementSupportManager->add(AndroidKeyAttestationStatementSupport::create());
            $attestationStatementSupportManager->add(AppleAttestationStatementSupport::create());
            $attestationStatementSupportManager->add(TPMAttestationStatementSupport::create());
        }

        $csmFactory = new CeremonyStepManagerFactory();
        $csmFactory->setAllowedOrigins(self::ceremonyOrigins($publicOrigins, $this->relyingPartyId));
        $csmFactory->setCounterChecker($this->counterChecker);
        $csmFactory->setAlgorithmManager($algorithmManager);
        $csmFactory->setAttestationStatementSupportManager($attestationStatementSupportManager);

        $this->attestationValidator = AuthenticatorAttestationResponseValidator::create(
            $csmFactory->creationCeremony(),
        );
        $this->attestationValidator->setEventDispatcher($this->eventDispatcher);
        $this->attestationValidator->setLogger($this->logger);

        $this->assertionValidator = AuthenticatorAssertionResponseValidator::create(
            $csmFactory->requestCeremony(),
        );
        $this->assertionValidator->setEventDispatcher($this->eventDispatcher);
        $this->assertionValidator->setLogger($this->logger);

        $this->serializer = new WebauthnSerializerFactory(
            $attestationStatementSupportManager,
        )->create();
    }

    /**
     * The public origins on the relying party ID or under it.
     *
     * @return list<string>
     */
    private static function ceremonyOrigins(PublicOrigins $publicOrigins, string $relyingPartyId): array
    {
        $onRelyingParty = static function (string $origin) use ($relyingPartyId): bool {
            $host = (string) parse_url($origin, PHP_URL_HOST);

            return $host === $relyingPartyId || str_ends_with($host, '.' . $relyingPartyId);
        };

        return $publicOrigins->all
            |> (static fn (array $origins): array => array_filter($origins, $onRelyingParty))
            |> array_values(...);
    }

    /**
     * The registration challenge issued to this user, spent by this call.
     *
     * @param string $userId User public ID the options were created for
     *
     * @throws RuntimeException If no such challenge is stored for this user
     * @throws PasskeyChallengeUnavailableException
     */
    public function consumeRegistrationChallenge(string $userId, string $challengeKey): PublicKeyCredentialCreationOptions
    {
        return $this->serializer->deserialize(
            $this->takeChallenge(self::registrationCeremony($userId), $challengeKey),
            PublicKeyCredentialCreationOptions::class,
            'json',
        );
    }

    public function consumeLoginChallenge(string $challengeKey): PublicKeyCredentialRequestOptions
    {
        return $this->serializer->deserialize(
            $this->takeChallenge(self::LOGIN_CEREMONY, $challengeKey),
            PublicKeyCredentialRequestOptions::class,
            'json',
        );
    }

    public function consumeStepUpChallenge(string $userId, string $challengeKey): ?PublicKeyCredentialRequestOptions
    {
        $options = $this->challenges->take(self::stepUpCeremony($userId), $challengeKey);

        return $options === null
            ? null
            : $this->serializer->deserialize($options, PublicKeyCredentialRequestOptions::class, 'json');
    }

    /**
     * Stores the options under a fresh challenge key and returns them for the client.
     *
     * @return array{challengeKey: string, options: array<string, mixed>}
     *
     * @throws PasskeyChallengeUnavailableException
     */
    private function issueChallenge(
        string $ceremony,
        PublicKeyCredentialCreationOptions|PublicKeyCredentialRequestOptions $options,
    ): array {
        $challengeKey = SymfonyUuid::v4()->toRfc4122();
        $optionsJson = $this->serializer->serialize(
            $options,
            'json',
            [AbstractObjectNormalizer::SKIP_NULL_VALUES => true],
        );
        $this->challenges->put($ceremony, $challengeKey, $optionsJson, self::CHALLENGE_TTL_SECONDS);

        return [
            'challengeKey' => $challengeKey,
            'options' => $this->jsonEncoder->decode($optionsJson, 'json'),
        ];
    }

    private function takeChallenge(string $ceremony, string $challengeKey): string
    {
        return $this->challenges->take($ceremony, $challengeKey)
            ?? throw new RuntimeException('Challenge not found or has expired.');
    }

    private static function registrationCeremony(string $userId): string
    {
        return 'registration:' . PublicId::fromString($userId)->toString();
    }

    private static function stepUpCeremony(string $userId): string
    {
        return 'step-up:' . PublicId::fromString($userId)->toString();
    }

    /**
     * Create WebAuthn registration options for navigator.credentials.create().
     *
     * @param string   $userId                User public ID (used as the user handle)
     * @param string   $username              The user's display name / email
     * @param string[] $existingCredentialIds Base64url-encoded credential IDs to exclude
     *
     * @return array{challengeKey: string, options: array<string, mixed>}
     *
     * @throws RandomException
     * @throws SerializerExceptionInterface
     * @throws JsonException
     * @throws PasskeyChallengeUnavailableException
     */
    public function createRegistrationOptions(string $userId, string $username, array $existingCredentialIds = []): array
    {
        PublicId::fromString($userId);
        $excludeCredentials = array_map(self::credentialDescriptor(...), $existingCredentialIds);

        $pubKeyCredParams = array_map(
            static fn (int $alg): PublicKeyCredentialParameters => PublicKeyCredentialParameters::create('public-key', $alg),
            $this->supportedAlgorithmIds,
        );

        $options = PublicKeyCredentialCreationOptions::create(
            PublicKeyCredentialRpEntity::create(
                name: $this->appName,
                id: $this->relyingPartyId,
            ),
            PublicKeyCredentialUserEntity::create(
                name: $username,
                id: $userId,
                displayName: $username,
            ),
            random_bytes(32),
            pubKeyCredParams: $pubKeyCredParams,
            authenticatorSelection: AuthenticatorSelectionCriteria::create(
                authenticatorAttachment: $this->authenticatorAttachment !== ''
                    ? $this->authenticatorAttachment
                    : null,
                userVerification: $this->userVerification,
                residentKey: $this->residentKey,
            ),
            attestation: $this->attestation,
            excludeCredentials: $excludeCredentials,
            timeout: $this->timeout,
        );

        return $this->issueChallenge(self::registrationCeremony($userId), $options);
    }

    /**
     * Verify a WebAuthn registration (attestation) response.
     *
     * @param array<string, mixed>                $response         The JSON from navigator.credentials.create()
     * @param PublicKeyCredentialCreationOptions  $expectedOptions  The stored creation options (including challenge)
     *
     * @throws RuntimeException
     * @throws SerializerExceptionInterface
     * @throws AuthenticatorResponseVerificationException
     */
    public function verifyRegistrationResponse(
        array $response,
        PublicKeyCredentialCreationOptions $expectedOptions,
    ): CredentialRecord {
        $publicKeyCredential = $this->serializer->deserialize(
            $this->jsonEncoder->encode($response, 'json'),
            PublicKeyCredential::class,
            'json',
        );

        $attestationResponse = $publicKeyCredential->response;

        if (!$attestationResponse instanceof AuthenticatorAttestationResponse) {
            throw new RuntimeException('Expected an authenticator attestation response.');
        }

        return $this->attestationValidator->check(
            $attestationResponse,
            $expectedOptions,
            $this->relyingPartyId,
        );
    }

    /**
     * Create WebAuthn authentication options for navigator.credentials.get(): an empty
     * allowCredentials, so the authenticator offers the user's discoverable credentials.
     *
     * @return array{challengeKey: string, options: array<string, mixed>}
     *
     * @throws RandomException
     * @throws SerializerExceptionInterface
     * @throws JsonException
     * @throws PasskeyChallengeUnavailableException
     */
    public function createAuthenticationOptions(): array
    {
        $options = PublicKeyCredentialRequestOptions::create(
            random_bytes(32),
            rpId: $this->relyingPartyId,
            allowCredentials: [],
            userVerification: $this->userVerification,
            timeout: $this->timeout,
        );

        return $this->issueChallenge(self::LOGIN_CEREMONY, $options);
    }

    /**
     * Create WebAuthn options for navigator.credentials.get() that confirm one sensitive change
     * of the signed-in user: they list the user's credentials and require user verification,
     * and only that user's step-up can spend the challenge.
     *
     * @param string   $userId        User public ID
     * @param string[] $credentialIds Base64url-encoded IDs of the user's credentials
     *
     * @return array{challengeKey: string, options: array<string, mixed>}
     *
     * @throws RandomException
     * @throws SerializerExceptionInterface
     * @throws JsonException
     * @throws PasskeyChallengeUnavailableException
     */
    public function createStepUpOptions(string $userId, array $credentialIds): array
    {
        $options = PublicKeyCredentialRequestOptions::create(
            random_bytes(32),
            rpId: $this->relyingPartyId,
            allowCredentials: array_map(self::credentialDescriptor(...), $credentialIds),
            userVerification: PublicKeyCredentialRequestOptions::USER_VERIFICATION_REQUIREMENT_REQUIRED,
            timeout: $this->timeout,
        );

        return $this->issueChallenge(self::stepUpCeremony($userId), $options);
    }

    /**
     * Verify a WebAuthn authentication (assertion) response.
     *
     * @param array<string, mixed>               $response          The JSON from navigator.credentials.get()
     * @param PublicKeyCredentialRequestOptions  $expectedOptions   The stored request options
     * @param CredentialRecord                    $storedCredential  The stored credential record
     *
     * @throws RuntimeException
     * @throws SerializerExceptionInterface
     * @throws AuthenticatorResponseVerificationException
     */
    public function verifyAuthenticationResponse(
        array $response,
        PublicKeyCredentialRequestOptions $expectedOptions,
        CredentialRecord $storedCredential,
        bool $requireUserVerification,
        ?string $userHandle = null,
    ): CredentialRecord {
        PublicId::fromString($storedCredential->userHandle);
        $publicKeyCredential = $this->serializer->deserialize(
            $this->jsonEncoder->encode($response, 'json'),
            PublicKeyCredential::class,
            'json',
        );

        $assertionResponse = $publicKeyCredential->response;

        if (!$assertionResponse instanceof AuthenticatorAssertionResponse) {
            throw new RuntimeException('Expected an authenticator assertion response.');
        }

        // An authenticator may leave the user handle out when the options list its credential;
        // a ceremony started for a known user checks the credential against that user instead.
        $assertedUserHandle = $assertionResponse->userHandle;

        $verified = $this->assertionValidator->check(
            $storedCredential,
            $assertionResponse,
            $expectedOptions,
            $this->relyingPartyId,
            $userHandle ?? ($assertedUserHandle !== '' ? $assertedUserHandle : null),
        );

        // Checked only once the signature holds, so a failed check tells nobody
        // whether the account has TOTP on.
        if ($requireUserVerification && !$assertionResponse->authenticatorData->isUserVerified()) {
            throw new RuntimeException('This account requires user verification on the passkey.');
        }

        return $verified;
    }

    /**
     * Serialize a CredentialRecord to a storable array for the JSON data column.
     *
     * @return array<string, mixed>
     */
    public function credentialRecordToArray(CredentialRecord $record): array
    {
        return [
            'publicKeyCredentialId' => base64_encode($record->publicKeyCredentialId),
            'type' => $record->type,
            'transports' => $record->transports,
            'attestationType' => $record->attestationType,
            'aaguid' => $record->aaguid->toRfc4122(),
            'credentialPublicKey' => base64_encode($record->credentialPublicKey),
            'userHandle' => $record->userHandle,
        ];
    }

    /**
     * Reconstruct a CredentialRecord from stored array data.
     *
     * @param array<string, mixed> $data    The stored credential data array
     * @param int                  $counter The current sign counter from the passkey
     */
    public function credentialRecordFromArray(array $data, int $counter): CredentialRecord
    {
        return new CredentialRecord(
            publicKeyCredentialId: base64_decode($data['publicKeyCredentialId'], true),
            type: $data['type'],
            transports: $data['transports'],
            attestationType: $data['attestationType'],
            trustPath: EmptyTrustPath::create(),
            aaguid: SymfonyUuid::fromString($data['aaguid']),
            credentialPublicKey: base64_decode($data['credentialPublicKey'], true),
            userHandle: $data['userHandle'],
            counter: $counter,
        );
    }

    /**
     * Create an AllAcceptedCredentials signal.
     *
     * @param string[] $credentialIds Base64url-encoded credential IDs still valid
     *
     * @throws SerializerExceptionInterface
     */
    public function createAllAcceptedCredentialsSignal(string $userId, string $username, array $credentialIds): string
    {
        PublicId::fromString($userId);
        $credentials = array_map(self::credentialDescriptor(...), $credentialIds);

        $signal = new AllAcceptedCredentials(
            PublicKeyCredentialRpEntity::create(name: $this->appName, id: $this->relyingPartyId),
            PublicKeyCredentialUserEntity::create(name: $username, id: $userId, displayName: $username),
            $credentials,
        );

        return $this->serializeSignal($signal);
    }

    /**
     * @throws SerializerExceptionInterface
     */
    public function createCurrentUserDetailsSignal(string $userId, string $username, string $displayName): string
    {
        PublicId::fromString($userId);
        $signal = new CurrentUserDetails(
            PublicKeyCredentialRpEntity::create(name: $this->appName, id: $this->relyingPartyId),
            PublicKeyCredentialUserEntity::create(name: $username, id: $userId, displayName: $displayName),
        );

        return $this->serializeSignal($signal);
    }

    /**
     * @throws SerializerExceptionInterface
     */
    private function serializeSignal(object $signal): string
    {
        return $this->serializer->serialize(
            $signal,
            'json',
            [AbstractObjectNormalizer::SKIP_NULL_VALUES => true],
        );
    }

    private static function credentialDescriptor(string $credentialId): PublicKeyCredentialDescriptor
    {
        return new PublicKeyCredentialDescriptor(
            PublicKeyCredentialDescriptor::CREDENTIAL_TYPE_PUBLIC_KEY,
            self::base64UrlDecode($credentialId),
        );
    }

    private static function base64UrlDecode(string $data): string
    {
        $padded = str_pad(strtr($data, '-_', '+/'), strlen($data) % 4, '=');

        return base64_decode($padded, true);
    }
}
