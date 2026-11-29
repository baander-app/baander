<?php

declare(strict_types=1);

namespace App\UserPreference\Infrastructure\Doctrine\Entity;

use App\Shared\Domain\Model\PublicId;
use App\Shared\Domain\Model\Uuid;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;

#[ORM\Entity]
#[ORM\Table(name: 'eq_output_assignments')]
#[ORM\UniqueConstraint(name: 'uniq_eq_output_assignments_public_id', columns: ['public_id'])]
#[ORM\UniqueConstraint(name: 'uniq_eq_output_assignments_user_id_device_public_id_output_key', columns: ['user_id', 'device_public_id', 'output_key'])]
#[ORM\UniqueConstraint(name: 'uniq_eq_output_assignments_user_id_device_public_id_label', columns: ['user_id', 'device_public_id', 'label'])]
#[ORM\Index(name: 'idx_eq_output_assignments_device_public_id_user_id', columns: ['device_public_id', 'user_id'])]
#[ORM\Index(name: 'idx_eq_output_assignments_profile_public_id_user_id', columns: ['profile_public_id', 'user_id'])]
class EqOutputAssignmentEntity
{
    #[ORM\Id]
    #[ORM\Column(type: 'uuid')]
    #[ORM\GeneratedValue(strategy: 'NONE')]
    private Uuid $id;
    #[ORM\Column(name: 'public_id', type: 'text')]
    private string $publicId;
    #[ORM\Column(name: 'user_id', type: 'uuid')]
    private Uuid $userId;
    #[ORM\Column(name: 'device_public_id', type: 'text')]
    private string $devicePublicId;
    #[ORM\Column(name: 'output_key', type: 'text')]
    private string $outputKey;
    #[ORM\Column(type: 'text')]
    private string $label;
    #[ORM\Column(name: 'profile_public_id', type: 'text')]
    private string $profilePublicId;
    #[ORM\Column(type: Types::DATETIME_IMMUTABLE)]
    private \DateTimeImmutable $createdAt;
    #[ORM\Column(type: Types::DATETIME_IMMUTABLE)]
    private \DateTimeImmutable $updatedAt;

    public function __construct(Uuid $userId, PublicId $devicePublicId, string $outputKey, string $label, PublicId $profilePublicId)
    {
        self::validateText($outputKey);
        self::validateText($label);
        $this->id = new Uuid();
        $this->publicId = (new PublicId())->toString();
        $this->userId = $userId;
        $this->devicePublicId = $devicePublicId->toString();
        $this->outputKey = $outputKey;
        $this->label = $label;
        $this->profilePublicId = $profilePublicId->toString();
        $this->createdAt = $this->updatedAt = new \DateTimeImmutable();
    }

    public function update(?string $label, ?PublicId $profilePublicId, ?string $outputKey = null): void
    {
        if ($outputKey !== null) {
            self::validateText($outputKey);
            $this->outputKey = $outputKey;
        }
        if ($label !== null) {
            self::validateText($label);
            $this->label = $label;
        }
        if ($profilePublicId !== null) {
            $this->profilePublicId = $profilePublicId->toString();
        }
        $this->updatedAt = new \DateTimeImmutable();
    }

    /** @return array{publicId:string,devicePublicId:string,outputKey:string,label:string,profilePublicId:string,createdAt:string,updatedAt:string} */
    public function toArray(): array
    {
        return [
            'publicId' => $this->publicId,
            'devicePublicId' => $this->devicePublicId,
            'outputKey' => $this->outputKey,
            'label' => $this->label,
            'profilePublicId' => $this->profilePublicId,
            'createdAt' => $this->createdAt->format(\DATE_ATOM),
            'updatedAt' => $this->updatedAt->format(\DATE_ATOM),
        ];
    }

    private static function validateText(string $value): void
    {
        if (trim($value) === '' || mb_strlen($value) > 255) {
            throw new \InvalidArgumentException('Output keys and labels must contain 1 to 255 characters.');
        }
    }
}
