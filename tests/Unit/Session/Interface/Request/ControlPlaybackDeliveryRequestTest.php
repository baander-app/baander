<?php

declare(strict_types=1);

namespace App\Tests\Unit\Session\Interface\Request;

use App\Session\Domain\Model\Playback\PlaybackMedia;
use App\Session\Interface\Request\ControlPlaybackRequest;
use App\Shared\Domain\Model\Uuid;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Validator\Validation;
use App\Shared\Domain\Model\PublicId;

final class ControlPlaybackDeliveryRequestTest extends TestCase
{
    public function testOptionalDeliveryIncarnationIsValidatedAndForwarded(): void
    {
        $validator = Validation::createValidatorBuilder()->enableAttributeMapping()->getValidator();
        $requestId = new Uuid()->toString();
        $incarnation = new Uuid()->toString();
        $request = new ControlPlaybackRequest($requestId, 5, 'pause', incarnationId: $incarnation);
        self::assertCount(0, $validator->validate($request));
        self::assertSame($incarnation, $request->toArray()['incarnationId']);
        self::assertArrayNotHasKey('incarnationId', new ControlPlaybackRequest($requestId, 5, 'pause')->toArray());
        self::assertCount(1, $validator->validate(new ControlPlaybackRequest($requestId, 5, 'pause', incarnationId: 'invalid')));
    }
    public function testSubtitleSelectionAllowsCurrentTrackIdentityButRejectsPaths(): void
    {
        $validator = Validation::createValidatorBuilder()->enableAttributeMapping()->getValidator();
        $video = new PublicId()->toString();
        foreach (['off', 's2', 'x' . str_repeat('a', 32)] as $key) {
            $request = new ControlPlaybackRequest(new Uuid()->toString(), 5, 'subtitle', media: [
                'kind' => 'video', 'publicId' => $video, 'selectedSubtitleKey' => $key,
            ]);
            self::assertCount(0, $validator->validate($request));
            self::assertSame($key, new PlaybackMedia('video', PublicId::fromString($video), selectedSubtitleKey: $key)->selectedSubtitleKey);
        }
        foreach (['../captions.srt', 'x' . str_repeat('a', 31), 'x' . str_repeat('a', 33), 'x' . str_repeat('a', 64)] as $key) {
            $invalid = new ControlPlaybackRequest(new Uuid()->toString(), 5, 'subtitle', media: [
                'kind' => 'video', 'publicId' => $video, 'selectedSubtitleKey' => $key,
            ]);
            self::assertCount(1, $validator->validate($invalid), $key);
            try {
                new PlaybackMedia('video', PublicId::fromString($video), selectedSubtitleKey: $key);
                self::fail('A malformed subtitle key was stored: ' . $key);
            } catch (\InvalidArgumentException) {
                self::addToAssertionCount(1);
            }
        }
    }

}
