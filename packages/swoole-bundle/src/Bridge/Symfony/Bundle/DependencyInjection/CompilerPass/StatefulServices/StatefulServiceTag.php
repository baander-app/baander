<?php

declare(strict_types=1);

namespace SwooleBundle\SwooleBundle\Bridge\Symfony\Bundle\DependencyInjection\CompilerPass\StatefulServices;

final class StatefulServiceTag
{
    /**
     * @param array{limit?: int|string, resetter?: string, initializer?: string, prerequisite?: string, reset_on_each_request?: bool} $tag
     */
    public function __construct(private array $tag) {}

    public function getLimit(): int|string|null
    {
        return $this->tag['limit'] ?? null;
    }

    public function getResetter(): ?string
    {
        return $this->tag['resetter'] ?? null;
    }

    public function getInitializer(): ?string
    {
        return $this->tag['initializer'] ?? null;
    }

    /** The pooled service that a coroutine takes an instance of first. */
    public function getPrerequisite(): ?string
    {
        return $this->tag['prerequisite'] ?? null;
    }

    public function getResetOnEachRequest(): ?bool
    {
        return $this->tag['reset_on_each_request'] ?? null;
    }
}
