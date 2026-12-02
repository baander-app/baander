<?php

declare(strict_types=1);

namespace App\Transcode\Infrastructure\DiscMenu;

use App\Transcode\Application\DTO\DiscMenu\DiscMenuPresentation;

interface DiscMenuPresentationEncoderInterface
{
    /**
     * Joins the cells of one presentation into a browser MP4 at the output path.
     *
     * @param list<string>     $cellPaths cell files in playback order
     * @param string           $listPath  where the cell list is written while the encode runs
     * @param callable(): bool $continue  polled while the encode runs; false stops it
     * @param bool             $transport whether the cells are BDAV transport streams rather than program streams
     *
     * @return bool false when the encode was stopped
     *
     * @throws DiscMenuFailure when the encode fails
     */
    public function encode(
        DiscMenuPresentation $presentation,
        array $cellPaths,
        string $listPath,
        string $outputPath,
        callable $continue,
        bool $transport = false,
    ): bool;
}
