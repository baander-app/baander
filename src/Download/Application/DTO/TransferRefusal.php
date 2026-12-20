<?php

declare(strict_types=1);

namespace App\Download\Application\DTO;

/** Why a transfer request is refused. */
enum TransferRefusal
{
    /** The token, the session or the member's access no longer allows the transfer. */
    case Forbidden;

    /** The server no longer keeps the file. */
    case Gone;

    /** An Original's library file changed since the download was prepared. */
    case SourceChanged;
}
