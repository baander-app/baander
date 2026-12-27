<?php

declare(strict_types=1);

namespace Baander\Deployment\Presets;

/** What a start learned about its media folders; each text says why and what to do. */
final readonly class MediaFolderFindings
{
    /**
     * @param array<array-key,string> $refused folders, by name, for which nothing may be started
     * @param array<array-key,string> $unreadable saved folders, by name, that the start leaves out
     * @param array<array-key,string> $warnings saved folders, by name, that hold more than media
     */
    public function __construct(public array $refused = [], public array $unreadable = [], public array $warnings = []) {}
}
