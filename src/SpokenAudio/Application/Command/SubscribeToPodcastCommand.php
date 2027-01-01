<?php

declare(strict_types=1);

namespace App\SpokenAudio\Application\Command;

use App\Shared\Domain\Model\PublicId;
use App\Shared\Domain\Model\Uuid;
use App\Shared\Domain\ValueObject\LibraryReadScope;

/** Adds the podcast at an address to a library that the server keeps. */
final readonly class SubscribeToPodcastCommand
{
    public function __construct(
        public Uuid $member,
        public LibraryReadScope $scope,
        public PublicId $library,
        #[\SensitiveParameter]
        public string $address,
    ) {}
}
