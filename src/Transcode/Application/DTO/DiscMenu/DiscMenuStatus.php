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

    /** Open sessions hold a runtime or wait for one; the others are final. */
    public function isOpen(): bool
    {
        return $this === self::Preparing || $this === self::Menu;
    }
}
