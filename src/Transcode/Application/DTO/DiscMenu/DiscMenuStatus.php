<?php

declare(strict_types=1);

namespace App\Transcode\Application\DTO\DiscMenu;

enum DiscMenuStatus: string
{
    case Preparing = 'preparing';
    case Menu = 'menu';
    case Content = 'content';
    case Failed = 'failed';
    case Closed = 'closed';

    /**
     * Open sessions hold a runtime or wait for one; the others are final. A session in content
     * keeps its runtime while the player plays the started title, so the disc can take the
     * viewer back to its menu or run the title's post commands when it ends.
     */
    public function isOpen(): bool
    {
        return $this === self::Preparing || $this === self::Menu || $this === self::Content;
    }
}
