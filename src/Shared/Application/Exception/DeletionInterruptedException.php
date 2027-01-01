<?php

declare(strict_types=1);

namespace App\Shared\Application\Exception;

use Symfony\Contracts\Translation\TranslatableInterface;
use Symfony\Contracts\Translation\TranslatorInterface;
use Throwable;

/** A deletion in parts ended before its last one, because other transactions were in its way all the time. */
final class DeletionInterruptedException extends ConflictException implements TranslatableInterface
{
    private function __construct(private readonly string $title, Throwable $inTheWay)
    {
        parent::__construct(
            sprintf('"%s" is not deleted yet, because it was in use all the time. Some of its titles may be gone already. Delete it again to go on.', $title),
            ['reason' => 'deletion_interrupted'],
            $inTheWay,
        );
    }

    /**
     * Runs a deletion in parts.
     *
     * @param string           $title    of what it deletes
     * @param callable(): void $deletion
     * @param-immediately-invoked-callable $deletion
     *
     * @throws self
     */
    public static function guard(string $title, callable $deletion): void
    {
        try {
            $deletion();
        } catch (LockWaitFault|QueryTimeFault|TransactionDeadlockException $inTheWay) {
            throw new self($title, $inTheWay);
        }
    }

    public function trans(TranslatorInterface $translator, ?string $locale = null): string
    {
        return $translator->trans('errors.deletion_interrupted', ['title' => $this->title], 'messages', $locale);
    }
}
