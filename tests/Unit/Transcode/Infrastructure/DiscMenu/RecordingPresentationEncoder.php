<?php

declare(strict_types=1);

namespace App\Tests\Unit\Transcode\Infrastructure\DiscMenu;

use App\Transcode\Application\DTO\DiscMenu\DiscMenuPresentation;
use App\Transcode\Infrastructure\DiscMenu\DiscMenuPresentationEncoderInterface;

/** Records each encode with the cell bytes it received and writes a placeholder video. */
final class RecordingPresentationEncoder implements DiscMenuPresentationEncoderInterface
{
    /** @var list<array{sequence: int, cells: list<string>, output: string, transport: bool}> */
    public array $encodes = [];

    /** Called as each encode starts. */
    public ?\Closure $onEncode = null;

    public function encode(
        DiscMenuPresentation $presentation,
        array $cellPaths,
        string $listPath,
        string $outputPath,
        callable $continue,
        bool $transport = false,
    ): bool {
        if ($this->onEncode !== null) {
            ($this->onEncode)();
        }
        $this->encodes[] = [
            'sequence' => $presentation->sequence,
            'cells' => array_map(static fn (string $path): string => (string) file_get_contents($path), $cellPaths),
            'output' => $outputPath,
            'transport' => $transport,
        ];
        if (!$continue()) {
            return false;
        }
        file_put_contents($outputPath, 'mp4');

        return true;
    }
}
