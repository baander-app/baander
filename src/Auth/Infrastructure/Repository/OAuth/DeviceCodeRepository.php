<?php

declare(strict_types=1);

namespace App\Auth\Infrastructure\Repository\OAuth;

use App\Auth\Domain\Model\OAuth\Client;
use App\Auth\Domain\Model\OAuth\ClientState;
use App\Auth\Domain\Model\OAuth\DeviceCode;
use App\Auth\Domain\Model\OAuth\DeviceCodeState;
use App\Auth\Domain\Model\OAuth\TokenId;
use App\Auth\Domain\Model\User;
use App\Auth\Domain\Model\OAuth\ValueObject\Scope;
use App\Auth\Domain\Repository\OAuth\DeviceCodeRepositoryInterface;
use App\Auth\Infrastructure\Doctrine\Entity\OAuth\ClientEntity;
use App\Auth\Infrastructure\Doctrine\Entity\OAuth\DeviceCodeEntity;
use App\Auth\Infrastructure\Doctrine\Entity\UserEntity;
use App\Auth\Infrastructure\Doctrine\UserEntityMapping;
use App\Shared\Domain\Model\Uuid;
use DateTimeImmutable;
use Doctrine\DBAL\ParameterType;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\Serializer\Encoder\JsonEncoder;

/**
 * Pure domain repository for device codes.
 *
 * Callers pass the device code itself; only its SHA-256 hash is written or looked up, so a copy
 * of the table cannot be redeemed. The user code stays plain: it only lets a signed-in user decide
 * on their own account, the device page shows it back, and an unsalted hash of its 34.6 bits falls
 * to an offline search in seconds.
 */
final class DeviceCodeRepository implements DeviceCodeRepositoryInterface
{
    public function __construct(
        private readonly EntityManagerInterface $entityManager,
        private readonly JsonEncoder $jsonEncoder,
    ) {
    }

    public function save(DeviceCode $deviceCode, bool $flush = true): void
    {
        $entity = $this->findEntityOrCreate($deviceCode);
        $this->syncToEntity($deviceCode, $entity);
        $this->entityManager->persist($entity);

        if ($flush) {
            $this->entityManager->flush();
        }
    }

    public function findById(Uuid $id): ?DeviceCode
    {
        $entity = $this->entityManager
            ->getRepository(DeviceCodeEntity::class)
            ->find($id);

        return $entity !== null ? $this->toDomain($entity) : null;
    }

    public function findByDeviceCode(TokenId $deviceCode): ?DeviceCode
    {
        $entity = $this->entityManager
            ->getRepository(DeviceCodeEntity::class)
            ->findOneBy(['deviceCode' => self::hash($deviceCode)]);

        return $entity !== null ? $this->toDomain($entity) : null;
    }

    public function findByUserCode(string $userCode): ?DeviceCode
    {
        $entity = $this->entityManager
            ->getRepository(DeviceCodeEntity::class)
            ->findOneBy(['userCode' => $userCode]);

        return $entity !== null ? $this->toDomain($entity) : null;
    }

    // --- Internal ---

    private function findEntityOrCreate(DeviceCode $deviceCode): DeviceCodeEntity
    {
        $existing = $this->entityManager
            ->getRepository(DeviceCodeEntity::class)
            ->find($deviceCode->getId());

        if ($existing !== null) {
            return $existing;
        }

        $clientEntity = $this->entityManager
            ->getRepository(ClientEntity::class)
            ->find($deviceCode->getClient()->getId());

        $entity = new DeviceCodeEntity(
            self::hash($deviceCode->getDeviceCode()),
            $deviceCode->getUserCode(),
            $clientEntity,
            $deviceCode->getVerificationUri(),
            $deviceCode->getVerificationUriComplete(),
            $deviceCode->getScopes() !== [] ? $deviceCode->getScopeIdentifiers() : null,
            $deviceCode->getExpiresAt(),
            $deviceCode->getInterval(),
            id: $deviceCode->getId(),
            deviceName: $deviceCode->getDeviceName(),
        );

        if ($deviceCode->getUser() !== null) {
            $userEntity = $this->entityManager
                ->getRepository(UserEntity::class)
                ->find($deviceCode->getUser()->getId());

            if ($userEntity !== null) {
                $entity->setUser($userEntity);
            }
        }

        return $entity;
    }

    private function toDomain(DeviceCodeEntity $entity): DeviceCode
    {
        $user = $entity->getUser() !== null
            ? $this->userEntityToDomain($entity->getUser())
            : null;

        return DeviceCode::reconstitute(new DeviceCodeState(
            id: $entity->getId(),
            deviceCode: null,
            userCode: $entity->getUserCode(),
            user: $user,
            client: $this->clientEntityToDomain($entity->getClient()),
            scopes: array_map(
                fn (string $scopeId) => new Scope($scopeId),
                $entity->getScopeIdentifiers() ?? [],
            ),
            verificationUri: $entity->getVerificationUri(),
            verificationUriComplete: $entity->getVerificationUriComplete() !== '' ? $entity->getVerificationUriComplete() : null,
            expiresAt: $entity->getExpiresAt(),
            interval: $entity->getInterval(),
            lastPolledAt: $entity->getLastPolledAt(),
            createdAt: $entity->getCreatedAt(),
            updatedAt: $entity->getUpdatedAt(),
            approved: $entity->isApproved(),
            denied: $entity->isDenied(),
            consumedAt: $entity->getConsumedAt(),
            credentialEpoch: $entity->getCredentialEpoch(),
            deviceName: $entity->getDeviceName(),
        ));
    }

    private function syncToEntity(DeviceCode $deviceCode, DeviceCodeEntity $entity): void
    {
        if ($deviceCode->isApproved() && !$entity->isApproved()) {
            $entity->approve();
        }

        if ($deviceCode->isDenied() && !$entity->isDenied()) {
            $entity->deny();
        }

        if ($deviceCode->isConsumed() && $entity->getConsumedAt() === null) {
            $entity->consume();
        }

        $lastPolledAt = $deviceCode->getLastPolledAt();
        if ($lastPolledAt !== null && $lastPolledAt != $entity->getLastPolledAt()) {
            $entity->setLastPolledAt($lastPolledAt);
        }

        if ($deviceCode->getInterval() !== $entity->getInterval()) {
            $entity->setInterval($deviceCode->getInterval());
        }

        if ($deviceCode->getUser() !== null) {
            $userEntity = $this->entityManager
                ->getRepository(UserEntity::class)
                ->find($deviceCode->getUser()->getId());

            if ($userEntity !== null) {
                $entity->setUser($userEntity);
            }
        }
    }

    public function approve(DeviceCode $deviceCode): bool
    {
        $user = $deviceCode->getUser() ?? throw new \LogicException('An approved device code names its user.');
        $epoch = $deviceCode->getCredentialEpoch() ?? throw new \LogicException('An approved device code carries the approving credential epoch.');

        // One conditional UPDATE decides between concurrent approvals of the same code, so
        // the device receives tokens for exactly the user whose approval was confirmed.
        $approved = $this->entityManager->getConnection()->executeStatement(
            <<<'SQL'
                UPDATE oauth_device_codes
                SET approved = TRUE, user_id = :user_id, credential_epoch = :epoch, updated_at = NOW()
                WHERE id = :id
                  AND approved = FALSE
                  AND denied = FALSE
                  AND user_id IS NULL
                  AND (expires_at IS NULL OR expires_at > clock_timestamp())
                SQL,
            ['id' => $deviceCode->getId()->toString(), 'user_id' => $user->getId()->toString(), 'epoch' => $epoch],
            ['epoch' => ParameterType::INTEGER],
        );
        if ($approved !== 1) {
            return false;
        }

        $entity = $this->entityManager->getRepository(DeviceCodeEntity::class)->find($deviceCode->getId());
        if ($entity !== null) {
            $this->entityManager->refresh($entity);
        }

        return true;
    }

    public function redeem(DeviceCode $deviceCode): bool
    {
        // One conditional UPDATE decides between concurrent polls of the same approved code.
        $redeemed = $this->entityManager->getConnection()->executeStatement(
            <<<'SQL'
                UPDATE oauth_device_codes
                SET consumed_at = NOW(), updated_at = NOW()
                WHERE id = :id
                  AND approved = TRUE
                  AND denied = FALSE
                  AND consumed_at IS NULL
                  AND (expires_at IS NULL OR expires_at > clock_timestamp())
                SQL,
            ['id' => $deviceCode->getId()->toString()],
        );
        if ($redeemed !== 1) {
            return false;
        }

        $deviceCode->consume();
        $entity = $this->entityManager->getRepository(DeviceCodeEntity::class)->find($deviceCode->getId());
        if ($entity !== null) {
            $this->entityManager->refresh($entity);
        }

        return true;
    }

    public function deleteExpiredBefore(DateTimeImmutable $cutoff): int
    {
        // As for authorization codes, the daily purge scans the small table rather
        // than maintaining an expires_at index; codes without an expiry stay.
        return (int) $this->entityManager->getConnection()->executeStatement(
            'DELETE FROM oauth_device_codes WHERE expires_at < :cutoff',
            ['cutoff' => $cutoff->format('Y-m-d H:i:s.uP')],
        );
    }

    private function userEntityToDomain(UserEntity $entity): User
    {
        return UserEntityMapping::toDomain($entity);
    }

    private function clientEntityToDomain(ClientEntity $entity): Client
    {
        return Client::reconstitute(new ClientState(
            id: $entity->getId(),
            publicId: $entity->getPublicId(),
            name: $entity->getName(),
            secretHash: $entity->getSecretHash(),
            authMethod: $entity->getTokenEndpointAuthMethod(),
            keySource: $entity->getKeySource(),
            redirectUris: $this->parseRedirectUris($entity->getRedirect()),
            personalAccessClient: $entity->isPersonalAccessClient(),
            passwordClient: $entity->isPasswordClient(),
            deviceClient: $entity->isDeviceClient(),
            confidential: $entity->isConfidential(),
            firstParty: $entity->isFirstParty(),
            userId: $entity->getUserId(),
            createdAt: $entity->getCreatedAt(),
            updatedAt: $entity->getUpdatedAt(),
            revoked: $entity->isRevoked(),
        ));
    }

    /**
     * @return string[]
     */
    private function parseRedirectUris(string $redirect): array
    {
        $uris = $this->jsonEncoder->decode($redirect, 'json');

        if (is_array($uris)) {
            return $uris;
        }

        return array_map('trim', explode(',', $redirect)) |> array_filter(...);
    }

    /**
     * Device codes are stored as the hex SHA-256 digest of the code. A device code is 80 random
     * characters, so an unsalted fast hash cannot be reversed or brute-forced.
     */
    private static function hash(TokenId $deviceCode): string
    {
        return hash('sha256', $deviceCode->toString());
    }
}
