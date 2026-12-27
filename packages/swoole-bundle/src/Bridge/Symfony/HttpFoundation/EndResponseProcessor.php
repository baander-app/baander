<?php

declare(strict_types=1);

namespace SwooleBundle\SwooleBundle\Bridge\Symfony\HttpFoundation;

use LogicException;
use Swoole\Http\Response as SwooleResponse;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Symfony\Component\HttpFoundation\Response as HttpFoundationResponse;

final readonly class EndResponseProcessor implements ResponseProcessor
{
    /** @param OpenFileTransfer|null $openFiles sends the responses that hold their file open */
    public function __construct(private ?OpenFileTransfer $openFiles = null) {}

    public function process(HttpFoundationResponse $httpFoundationResponse, SwooleResponse $swooleResponse): void
    {
        if ($httpFoundationResponse instanceof SwooleBinaryFileResponse) {
            $length = $httpFoundationResponse->getLength();
            $file = $httpFoundationResponse->getFile();
            if ($length === 0) {
                $swooleResponse->end();
            } elseif ($file instanceof OpenFile) {
                ($this->openFiles ?? throw new LogicException('Nothing sends open files.'))
                    ->send($httpFoundationResponse, $file, $swooleResponse);
            } else {
                $swooleResponse->sendfile(
                    $file->getRealPath(),
                    $httpFoundationResponse->getOffset(),
                    $length,
                );
            }
        } elseif ($httpFoundationResponse instanceof BinaryFileResponse) {
            $swooleResponse->sendfile($httpFoundationResponse->getFile()->getRealPath());
        } else {
            $content = $httpFoundationResponse->getContent();
            $swooleResponse->end($content !== false ? $content : null);
        }
    }
}
