<?php

declare(strict_types=1);

namespace App\Reading\Application\Port;

use App\Reading\Application\DTO\PageToRecognize;
use App\Shared\Domain\Model\Uuid;

/**
 * The words that were recognized on the pages of magazines without text, and which pages still wait for it; those
 * of a comic never do. Every change needs hold() before it, in the same transaction.
 */
interface PageRecognitionStoreInterface
{
    /**
     * The next page that waits: of the issue that the given copy belongs to while it has one, which takes one look
     * at that issue, and otherwise of the newest issue, for which all of them are compared.
     */
    public function next(?Uuid $copy = null): ?PageToRecognize;

    /**
     * Locks the copy of the page until the end of the transaction. The caller holds the lock of the library's
     * publications.
     *
     * @return bool false when the copy is gone or has other contents by now
     */
    public function hold(PageToRecognize $page): bool;

    /**
     * Stores what was recognized on a page, which does not wait any more.
     *
     * @param string                                                                           $text  for the search; empty for a page without words
     * @param list<array{text: string, box: array{int, int, int, int}, line: int, block: int}> $words as Transcode's PageWordsInterface describes them
     */
    public function keep(PageToRecognize $page, string $text, array $words): void;

    /** Lets the file wait a day after a failure that is not in the page. */
    public function putOff(PageToRecognize $page): void;

    /** Lets the file wait a day because its page ran out of time or memory, and passes the page over when that happened `$attempts` times. */
    public function putOffPage(PageToRecognize $page, int $attempts): void;

    /**
     * How much there is to do.
     *
     * @return array{waitingIssues: int, putOffIssues: int, recognizedPages: int} the issues that are put off wait for another day
     */
    public function progress(): array;
}
