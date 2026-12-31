<?php

declare(strict_types=1);

namespace App\Tests\Unit\Transcode\Infrastructure\PagePicture;

use App\Transcode\Application\Port\BookPreparationInterface;
use App\Transcode\Application\Port\Document\DocumentOutcome;
use Closure;

/** Leaves a book of one section, unless its outcome is another one. */
final class ScriptedBookPreparation implements BookPreparationInterface
{
    /** @var list<string> the file of every run */
    public array $runs = [];

    public DocumentOutcome $outcome = DocumentOutcome::Done;

    /** @var (Closure(): mixed)|null called while the book is prepared */
    public ?Closure $meanwhile = null;

    #[\Override]
    public function prepare(string $path, string $directory, callable $follow): ?DocumentOutcome
    {
        $this->runs[] = $path;
        mkdir($directory . '/' . self::PREPARED);
        file_put_contents($directory . '/' . self::PREPARED . '/1.xhtml', 'section');
        $this->meanwhile?->__invoke();

        return $follow() ? $this->outcome : null;
    }
}
