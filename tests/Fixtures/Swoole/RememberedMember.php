<?php

declare(strict_types=1);

namespace App\Tests\Fixtures\Swoole;

use Symfony\Component\Security\Core\Authentication\Token\Storage\TokenStorageInterface;

/** A shared service that keeps the member of a request: the first one for good, and the latest one. */
final class RememberedMember
{
    public ?string $first = null;
    public ?string $latest = null;

    public function __construct(private readonly TokenStorageInterface $tokens)
    {
    }

    public function remember(): void
    {
        $this->latest = $this->tokens->getToken()?->getUserIdentifier();
        $this->first ??= $this->latest;
    }
}
