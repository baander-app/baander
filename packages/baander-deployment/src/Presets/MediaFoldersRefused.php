<?php

declare(strict_types=1);

namespace Baander\Deployment\Presets;

/** A start refused because of its media folders, before it stopped or changed the saved deployment. */
final class MediaFoldersRefused extends \RuntimeException
{
    /** @param array<array-key,string> $problems why, and what to do, by the folders' names */
    public function __construct(public readonly array $problems)
    {
        parent::__construct(MediaFolderNotice::refused($problems, MediaFolderNotice::removalFromConfiguration(...)));
    }
}
