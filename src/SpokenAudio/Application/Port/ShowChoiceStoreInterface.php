<?php

declare(strict_types=1);

namespace App\SpokenAudio\Application\Port;

use App\Shared\Domain\Model\PublicId;
use App\Shared\Domain\Model\Uuid;
use App\Shared\Domain\ValueObject\LibraryReadScope;
use App\SpokenAudio\Application\Query\ShowChoice;
use App\SpokenAudio\Domain\ValueObject\ListeningSpeed;

/** Every method needs the open transaction, in the order member, show, choice. */
interface ShowChoiceStoreInterface
{
    /**
     * Holds back a deletion of the show.
     *
     * @return ?Uuid null when the scope does not have the show
     */
    public function holdShow(PublicId $show, LibraryReadScope $scope): ?Uuid;

    public function setOrder(Uuid $member, Uuid $show, bool $oldestFirst): void;

    public function setSpeed(Uuid $member, Uuid $show, ?ListeningSpeed $speed): void;

    /** @param bool $notify whether the member is told about new episodes */
    public function setMessages(Uuid $member, Uuid $show, bool $notify): void;

    public function find(Uuid $member, Uuid $show): ShowChoice;
}
