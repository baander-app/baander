<?php

declare(strict_types=1);

namespace App\Tests\Unit\Transcode\Interface\Controller;

use App\Shared\Domain\Model\PublicId;
use App\Shared\Domain\Model\Uuid;
use App\Transcode\Application\Port\SubtitleAssetDeliveryPort;
use App\Transcode\Infrastructure\Auth\HmacStreamAuthAdapter;
use App\Transcode\Interface\Controller\SubtitleAssetController;
use App\Transcode\Interface\Security\SignedStreamRequest;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;

final class SubtitleAssetControllerTest extends TestCase
{
    /** @return iterable<string, array{?string}> */
    public static function grantMutations(): iterable
    {
        yield 'valid' => [null];
        yield 'different asset' => ['key'];
        yield 'different placement revision' => ['revision'];
        yield 'different principal' => ['principal'];
        yield 'different format' => ['format'];
        yield 'expired' => ['expiry'];
    }

    #[DataProvider('grantMutations')]
    public function testOnlyTheExactSignedGrantCanQueuePreparation(?string $mutation): void
    {
        $video = new PublicId();
        $principal = new Uuid();
        $query = ['principal' => $principal->toString(), 'revision' => 'revision', 'format' => 'vtt'];
        $signer = new HmacStreamAuthAdapter('subtitle-test-secret');
        $path = '/api/videos/' . $video . '/subtitle-assets/s2';
        $grant = $signer->signUrlUntil($path . '?' . http_build_query($query), $mutation === 'expiry' ? 1 : time() + 600);
        $url = $grant['url'];
        if ($mutation === 'key') {
            $url = str_replace('/s2?', '/s3?', $url);
        } elseif ($mutation === 'revision') {
            $url = str_replace('revision=revision', 'revision=changed', $url);
        } elseif ($mutation === 'principal') {
            $url = str_replace($principal->toString(), new Uuid()->toString(), $url);
        } elseif ($mutation === 'format') {
            $url = str_replace('format=vtt', 'format=ass', $url);
        }
        $assets = $this->createMock(SubtitleAssetDeliveryPort::class);
        $assets->expects($mutation === null ? self::once() : self::never())->method('file')
            ->with($video, $principal, 's2', 'revision', 'vtt')->willReturn(null);
        $controller = new SubtitleAssetController($assets, new SignedStreamRequest($signer), $this->createStub(Security::class));
        if ($mutation !== null) {
            $this->expectException(AccessDeniedHttpException::class);
        }
        $response = $controller->file((string) $video, $mutation === 'key' ? 's3' : 's2', Request::create($url));
        self::assertSame(503, $response->getStatusCode());
        self::assertSame('1', $response->headers->get('Retry-After'));
        $body = json_decode($response->getContent(), true, flags: JSON_THROW_ON_ERROR);
        self::assertSame('subtitle_preparation_pending', $body['error']['details']['reason']);
    }
}
