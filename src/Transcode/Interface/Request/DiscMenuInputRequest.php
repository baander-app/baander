<?php

declare(strict_types=1);

namespace App\Transcode\Interface\Request;

use App\Transcode\Application\DTO\DiscMenu\DiscMenuControl;
use OpenApi\Spec as OA;
use Symfony\Component\Validator\Constraints as Assert;
use Symfony\Component\Validator\Context\ExecutionContextInterface;

/**
 * One member input to a disc menu: a direction or Enter key, a pointer moved to or activating a
 * coded frame position, or a call of the disc's root or title menu. Each kind takes exactly its
 * own fields.
 */
#[OA\Schema(
    type: 'object',
    properties: [
        'kind' => new OA\Schema(
            description: '`key` takes `key`; `pointer` and `activate` take `x` and `y`; `menu` takes `menu`',
            type: 'string',
            enum: self::KINDS,
        ),
        'key' => new OA\Schema(
            description: 'The remote key, for kind `key` only',
            type: 'string',
            nullable: true,
            enum: [...DiscMenuControl::KEYS, null],
            default: null,
        ),
        'x' => new OA\Schema(
            description: 'Coded frame column, for kinds `pointer` and `activate` only',
            type: 'integer',
            nullable: true,
            minimum: 0,
            maximum: DiscMenuControl::MAX_COORDINATE,
            default: null,
        ),
        'y' => new OA\Schema(
            description: 'Coded frame row, for kinds `pointer` and `activate` only',
            type: 'integer',
            nullable: true,
            minimum: 0,
            maximum: DiscMenuControl::MAX_COORDINATE,
            default: null,
        ),
        'menu' => new OA\Schema(
            description: 'The authored menu to call, for kind `menu` only',
            type: 'string',
            nullable: true,
            enum: [...DiscMenuControl::MENUS, null],
            default: null,
        ),
    ],
    required: ['kind'],
    component: 'DiscMenuInputRequest',
)]
final readonly class DiscMenuInputRequest
{
    public const array KINDS = ['key', 'pointer', 'activate', 'menu'];

    public function __construct(
        #[Assert\NotBlank]
        #[Assert\Choice(choices: self::KINDS)]
        public string $kind = '',
        #[Assert\Choice(choices: DiscMenuControl::KEYS)]
        public ?string $key = null,
        #[Assert\Range(min: 0, max: DiscMenuControl::MAX_COORDINATE)]
        public ?int $x = null,
        #[Assert\Range(min: 0, max: DiscMenuControl::MAX_COORDINATE)]
        public ?int $y = null,
        #[Assert\Choice(choices: DiscMenuControl::MENUS)]
        public ?string $menu = null,
    ) {
    }

    #[Assert\Callback]
    public function validateFields(ExecutionContextInterface $context): void
    {
        $expected = match ($this->kind) {
            'key' => ['key'],
            'pointer', 'activate' => ['x', 'y'],
            'menu' => ['menu'],
            default => null,
        };
        if ($expected === null) {
            return;
        }
        foreach (['key', 'x', 'y', 'menu'] as $field) {
            $present = $this->{$field} !== null;
            $wanted = in_array($field, $expected, true);
            if ($wanted && !$present) {
                $context->buildViolation('This value is required for this kind of input.')->atPath($field)->addViolation();
            } elseif (!$wanted && $present) {
                $context->buildViolation('This value is not accepted for this kind of input.')->atPath($field)->addViolation();
            }
        }
    }

    /** The runtime command of a request that passed validation. */
    public function control(): DiscMenuControl
    {
        return match ($this->kind) {
            'key' => DiscMenuControl::key((string) $this->key),
            'pointer' => DiscMenuControl::pointer((int) $this->x, (int) $this->y),
            'activate' => DiscMenuControl::activate((int) $this->x, (int) $this->y),
            default => DiscMenuControl::menu((string) $this->menu),
        };
    }
}
