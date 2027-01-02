<?php

declare(strict_types=1);

namespace App\Reading\Application\Port;

use App\Reading\Application\DTO\TitleToRead;
use App\Shared\Domain\Model\Uuid;

/**
 * The languages of titles, those that the server finds and those that an administrator sets. The aggregate does not
 * have them: an import saves a title that it read a while ago, and would write an old language back.
 */
interface PublicationLanguageStoreInterface
{
    /**
     * A title without a language that nobody set, in whose magazines words have come since they were last counted.
     * A comic has no words, so a title of comics never waits.
     */
    public function next(): ?TitleToRead;

    /** @return list<string> the text of at most `$limit` pages, those of the newest issue first */
    public function pages(Uuid $publication, int $limit): array;

    /**
     * Stores what the pages of a title say, unless an administrator has set its language. It waits for nobody.
     *
     * @param string|null $language null when it is not clear; the title waits again once words come
     *
     * @return bool false when another transaction is writing the title, which waits on then
     */
    public function keep(TitleToRead $title, ?string $language): bool;

    /** @param string|null $language for good; null gives the title back to the server, for which it waits at once */
    public function set(Uuid $publication, ?string $language): void;
}
