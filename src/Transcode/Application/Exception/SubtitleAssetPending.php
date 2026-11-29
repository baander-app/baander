<?php

declare(strict_types=1);

namespace App\Transcode\Application\Exception;

/** The authorized asset has a preparation in progress. */
final class SubtitleAssetPending extends \RuntimeException {}
