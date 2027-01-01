<?php

declare(strict_types=1);

namespace App\SpokenAudio\Application\Command;

use App\Shared\Domain\Model\PublicId;
use App\Shared\Domain\Model\Uuid;
use App\Shared\Domain\ValueObject\LibraryReadScope;

/** Has the server subscribe to the podcasts of a list that another program wrote. */
final readonly class BringPodcastListCommand
{
    public function __construct(
        public Uuid $member,
        public LibraryReadScope $scope,
        public PublicId $library,
        #[\SensitiveParameter]
        public string $file,
    ) {}
}
