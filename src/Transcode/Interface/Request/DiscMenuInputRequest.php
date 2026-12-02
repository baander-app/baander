<?php

declare(strict_types=1);

namespace App\Transcode\Interface\Request;

use App\Transcode\Application\DTO\DiscMenu\DiscMenuControl;
use OpenApi\Spec as OA;
use Symfony\Component\Validator\Constraints as Assert;
use Symfony\Component\Validator\Context\ExecutionContextInterface;

/**
 * One member input to a disc menu: a direction or Enter key, a pointer moved to or activating a
 * coded frame position, a call of the disc's root or title menu, the end of the title the
 * session started, or a Blu-ray pop-up menu opened or closed over that title. A menu call from
 * title playback and a pop-up name the title and the viewer's position in it. Each kind takes
 * exactly its own fields.
 */
#[OA\Schema(
    type: 'object',
    properties: [
        'kind' => new OA\Schema(
            description: '`key` takes `key`; `pointer` and `activate` take `x` and `y`; `menu` takes `menu`, and `title` with `seconds` together when called from title playback; `ended` takes `title`; `popup` takes `title` and `seconds`',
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
        'title' => new OA\Schema(
            description: 'The disc title number the session reported in `title.number`: the title that ended for kind `ended`, or the title playing for kind `popup` and when kind `menu` is called from playback',
            type: 'integer',
            nullable: true,
            minimum: DiscMenuControl::MIN_TITLE,
            maximum: DiscMenuControl::MAX_TITLE,
            default: null,
        ),
        'seconds' => new OA\Schema(
            description: 'The viewer\'s position in that title in seconds, for kind `popup` and kind `menu` called from playback',
            type: 'number',
            nullable: true,
            minimum: 0,
            maximum: DiscMenuControl::MAX_SECONDS,
            default: null,
        ),
    ],
    required: ['kind'],
    component: 'DiscMenuInputRequest',
)]
final readonly class DiscMenuInputRequest
{
    public const array KINDS = ['key', 'pointer', 'activate', 'menu', 'ended', 'popup'];

    private const array FIELDS = ['key', 'x', 'y', 'menu', 'title', 'seconds'];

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
        #[Assert\Range(min: DiscMenuControl::MIN_TITLE, max: DiscMenuControl::MAX_TITLE)]
        public ?int $title = null,
        #[Assert\Range(min: 0, max: DiscMenuControl::MAX_SECONDS)]
        public ?float $seconds = null,
    ) {
    }

    #[Assert\Callback]
    public function validateFields(ExecutionContextInterface $context): void
    {
        [$required, $optional] = match ($this->kind) {
            'key' => [['key'], []],
            'pointer', 'activate' => [['x', 'y'], []],
            'menu' => [['menu'], ['title', 'seconds']],
            'ended' => [['title'], []],
            'popup' => [['title', 'seconds'], []],
            default => [null, null],
        };
        if ($required === null) {
            return;
        }
        foreach (self::FIELDS as $field) {
            $present = $this->{$field} !== null;
            if (in_array($field, $required, true) && !$present) {
                $context->buildViolation('This value is required for this kind of input.')->atPath($field)->addViolation();
            } elseif (!in_array($field, [...$required, ...$optional], true) && $present) {
                $context->buildViolation('This value is not accepted for this kind of input.')->atPath($field)->addViolation();
            }
        }
        if ($this->kind === 'menu' && ($this->title === null) !== ($this->seconds === null)) {
            $context->buildViolation('A menu call names the title and the position in it together.')
                ->atPath($this->title === null ? 'title' : 'seconds')
                ->addViolation();
        }
    }

    /** The runtime command of a request that passed validation. */
    public function control(): DiscMenuControl
    {
        return match ($this->kind) {
            'key' => DiscMenuControl::key((string) $this->key),
            'pointer' => DiscMenuControl::pointer((int) $this->x, (int) $this->y),
            'activate' => DiscMenuControl::activate((int) $this->x, (int) $this->y),
            'ended' => DiscMenuControl::ended((int) $this->title),
            'popup' => DiscMenuControl::popup((int) $this->title, (float) $this->seconds),
            default => DiscMenuControl::menu((string) $this->menu, $this->title, $this->seconds),
        };
    }
}
