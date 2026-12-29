<?php

declare(strict_types=1);

namespace App\Media\Interface\Http;

use App\Transcode\Application\Port\AudioRendition;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\StreamedResponse;

/** Sends an encode while it is written. Its length is not known yet, so it has no byte ranges. */
final class ProgressiveAudioResponse
{
    public static function to(Request $request, AudioRendition $rendition): Response
    {
        $headers = [
            'Content-Type' => $rendition->mimeType(),
            'Accept-Ranges' => 'none',
            'Cache-Control' => 'private, no-store',
        ];

        return $request->isMethod('HEAD') ? new Response('', Response::HTTP_OK, $headers) : new StreamedResponse(
            static function () use ($rendition): void {
                foreach ($rendition->chunks() as $chunk) {
                    echo $chunk;
                    flush();
                }
            },
            Response::HTTP_OK,
            $headers,
        );
    }
}
