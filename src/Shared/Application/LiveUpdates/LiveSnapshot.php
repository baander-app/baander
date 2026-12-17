<?php

declare(strict_types=1);

namespace App\Shared\Application\LiveUpdates;

use Symfony\Component\DependencyInjection\Attribute\Exclude;

#[Exclude]
final readonly class LiveSnapshot
{
    /**
     * @param list<LiveFamily> $families
     * @param array<string, string> $revisions
     */
    public function __construct(
        public array $families,
        public string $authorizationFingerprint,
        public array $revisions,
        public LivePipelineHealth $health,
    ) {}

    /** The snapshot without the administration families and the revisions of their scopes. */
    public function withoutAdministration(): self
    {
        return new self(
            array_values(array_filter($this->families, static fn(LiveFamily $family): bool => !$family->isAdministration())),
            $this->authorizationFingerprint,
            array_filter($this->revisions, self::isOrdinaryScope(...), ARRAY_FILTER_USE_KEY),
            $this->health,
        );
    }

    /** A scope key starts with its family's value. */
    private static function isOrdinaryScope(string $scope): bool
    {
        return LiveFamily::tryFrom(explode(':', $scope, 2)[0])?->isAdministration() !== true;
    }
}
