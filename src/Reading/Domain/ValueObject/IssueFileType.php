<?php

declare(strict_types=1);

namespace App\Reading\Domain\ValueObject;

/** What a file of the library is by the extension of its name; the scan lets no file in whose contents say otherwise. */
enum IssueFileType: string
{
    case Pdf = 'pdf';
    case Cbz = 'cbz';
    case Cbr = 'cbr';
    case Cb7 = 'cb7';
    case Cbt = 'cbt';

    /** @param string $path a file that the scan let in */
    public static function of(string $path): self
    {
        return pathinfo($path, PATHINFO_EXTENSION) |> strtolower(...) |> self::from(...);
    }

    public function kind(): IssueKind
    {
        return $this === self::Pdf ? IssueKind::Magazine : IssueKind::Comic;
    }

    public function mediaType(): string
    {
        return match ($this) {
            self::Pdf => 'application/pdf',
            self::Cbz => 'application/vnd.comicbook+zip',
            self::Cbr => 'application/vnd.comicbook-rar',
            self::Cb7 => 'application/x-cb7',
            self::Cbt => 'application/x-cbt',
        };
    }
}
