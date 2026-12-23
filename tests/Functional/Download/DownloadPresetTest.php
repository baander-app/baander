<?php

declare(strict_types=1);

namespace App\Tests\Functional\Download;

use App\Auth\Domain\Model\User;
use App\Catalog\Infrastructure\Doctrine\Entity\VideoEntity;
use App\Shared\Domain\Model\PublicId;
use App\Shared\Domain\Model\Uuid;
use App\Tests\Fixtures\Download\StubOfflineEncode;
use App\Tests\Functional\TestCase;
use App\Transcode\Application\Port\OfflineEncodeInterface;
use Doctrine\DBAL\Connection;
use PHPUnit\Framework\Attributes\DataProvider;

final class DownloadPresetTest extends TestCase
{
    use DownloadSources;

    private Connection $connection;

    protected function setUp(): void
    {
        parent::setUp();
        $this->connection = $this->entityManager->getConnection();
        self::getContainer()->set(OfflineEncodeInterface::class, new StubOfflineEncode(['h264', 'hevc']));
    }

    public function testAMemberSavesAPresetForADeviceAndListsIt(): void
    {
        $member = $this->createTestUser();
        $tablet = $this->device($member);

        $response = $this->authenticatedRequest('POST', $this->uri($tablet), $member, [
            'name' => 'Tablet HDR',
            'isDefault' => true,
            'choices' => [
                'resolution' => '4K',
                'videoCodec' => 'hevc',
                'rateMode' => 'quality',
                'rateValue' => 4,
                'audioLanguages' => ['dan', 'eng'],
                'subtitleLanguage' => 'eng',
                'burnInSubtitles' => false,
                'keepHdr' => true,
            ],
        ]);
        $created = $this->assertJsonResponse($response, 201, 'data')['data'];

        self::assertSame($this->uri($tablet) . '/' . $created['id'], $response->headers->get('Location'));
        self::assertSame(
            [
                'device' => $tablet->toString(),
                'name' => 'Tablet HDR',
                'isDefault' => true,
                'choices' => [
                    'resolution' => '4K',
                    'videoCodec' => 'hevc',
                    'rateMode' => 'quality',
                    'rateValue' => 4,
                    'audioLanguages' => ['dan', 'eng'],
                    'subtitleLanguage' => 'eng',
                    'burnInSubtitles' => false,
                    'keepHdr' => true,
                ],
            ],
            self::fields($created, 'device', 'name', 'isDefault', 'choices'),
        );
        self::assertSame([$created], $this->list($member, $tablet));
    }

    public function testTwoPresetsWithTheSameNameOnOneDeviceConflictAndOnTwoDevicesDoNot(): void
    {
        $member = $this->createTestUser();
        $tablet = $this->device($member);
        $laptop = $this->device($member);
        $this->save($member, $tablet, 'Travel');

        $conflict = $this->authenticatedRequest('POST', $this->uri($tablet), $member, $this->body('Travel'));
        $onTheLaptop = $this->save($member, $laptop, 'Travel');

        self::assertSame('name_taken', $this->assertJsonResponse($conflict, 409, 'error')['error']['details']['reason'] ?? null);
        self::assertSame('Travel', $onTheLaptop['name']);
        self::assertSame(['Travel'], array_column($this->list($member, $tablet), 'name'));
    }

    public function testRenamingAPresetToANameTheDeviceHasConflicts(): void
    {
        $member = $this->createTestUser();
        $tablet = $this->device($member);
        $travel = $this->save($member, $tablet, 'Travel');
        $this->save($member, $tablet, 'Home');

        $renamed = $this->assertJsonResponse($this->authenticatedRequest('PATCH', $this->uri($tablet, $travel['id']), $member, ['name' => 'Commute']), 200, 'data')['data'];
        $conflict = $this->authenticatedRequest('PATCH', $this->uri($tablet, $travel['id']), $member, ['name' => 'Home']);

        self::assertSame(['Commute', $travel['choices']], [$renamed['name'], $renamed['choices']]);
        self::assertSame('name_taken', $this->assertJsonResponse($conflict, 409, 'error')['error']['details']['reason'] ?? null);
        self::assertSame(['Commute', 'Home'], array_column($this->list($member, $tablet), 'name'));
    }

    public function testMarkingASecondDefaultUnmarksTheFirst(): void
    {
        $member = $this->createTestUser();
        $tablet = $this->device($member);
        $laptop = $this->device($member);
        $first = $this->save($member, $tablet, 'First', isDefault: true);
        $second = $this->save($member, $tablet, 'Second', isDefault: true);
        $onTheLaptop = $this->save($member, $laptop, 'Laptop', isDefault: true);

        self::assertSame([[$first['id'], false], [$second['id'], true]], $this->defaults($member, $tablet));

        $this->assertJsonResponse($this->authenticatedRequest('PATCH', $this->uri($tablet, $first['id']), $member, ['isDefault' => true]), 200);

        self::assertSame([[$first['id'], true], [$second['id'], false]], $this->defaults($member, $tablet));
        self::assertSame([[$onTheLaptop['id'], true]], $this->defaults($member, $laptop));

        $this->assertJsonResponse($this->authenticatedRequest('PATCH', $this->uri($tablet, $first['id']), $member, ['isDefault' => false]), 200);

        self::assertSame([[$first['id'], false], [$second['id'], false]], $this->defaults($member, $tablet));
    }

    public function testDeletingAPresetRemovesIt(): void
    {
        $member = $this->createTestUser();
        $tablet = $this->device($member);
        $travel = $this->save($member, $tablet, 'Travel', isDefault: true);
        $home = $this->save($member, $tablet, 'Home');

        $deleted = $this->authenticatedRequest('DELETE', $this->uri($tablet, $travel['id']), $member);
        $again = $this->authenticatedRequest('DELETE', $this->uri($tablet, $travel['id']), $member);

        self::assertSame(204, $deleted->getStatusCode(), (string) $deleted->getContent());
        $this->assertJsonResponse($again, 404);
        self::assertSame([[$home['id'], false]], $this->defaults($member, $tablet));
    }

    public function testThePresetsOfAnotherMembersDeviceAnswer404(): void
    {
        $member = $this->createTestUser();
        $other = $this->createTestUser();
        $theirs = $this->device($other);
        $theirPreset = $this->save($other, $theirs, 'Theirs');
        $mine = $this->device($member);

        $this->assertJsonResponse($this->authenticatedRequest('GET', $this->uri($theirs), $member), 404);
        $this->assertJsonResponse($this->authenticatedRequest('POST', $this->uri($theirs), $member, $this->body('Borrowed')), 404);
        $this->assertJsonResponse($this->authenticatedRequest('PATCH', $this->uri($theirs, $theirPreset['id']), $member, ['name' => 'Mine now']), 404);
        $this->assertJsonResponse($this->authenticatedRequest('DELETE', $this->uri($theirs, $theirPreset['id']), $member), 404);
        $this->assertJsonResponse($this->authenticatedRequest('PATCH', $this->uri($mine, $theirPreset['id']), $member, ['name' => 'Mine now']), 404);
        $this->assertJsonResponse($this->authenticatedRequest('DELETE', $this->uri($mine, $theirPreset['id']), $member), 404);

        self::assertSame([['Theirs']], array_map(static fn (array $preset): array => [$preset['name']], $this->list($other, $theirs)));
    }

    public function testAPresetOfAnotherDeviceOfTheMemberAnswers404OnThisDevicesRoutes(): void
    {
        $member = $this->createTestUser();
        $tablet = $this->device($member);
        $laptop = $this->device($member);
        $travel = $this->save($member, $tablet, 'Travel');

        $this->assertJsonResponse($this->authenticatedRequest('PATCH', $this->uri($laptop, $travel['id']), $member, ['isDefault' => true]), 404);

        self::assertSame([[$travel['id'], false]], $this->defaults($member, $tablet));
        self::assertSame([], $this->list($member, $laptop));
    }

    /** @return iterable<string, array{array<string, mixed>}> */
    public static function unknownChoices(): iterable
    {
        yield 'a resolution the ladder does not have' => [['resolution' => '2160p']];
        yield 'a codec the server does not know' => [['videoCodec' => 'vp9']];
        yield 'a quality level above the highest' => [['rateMode' => 'quality', 'rateValue' => 6]];
    }

    /** @param array<string, mixed> $choices */
    #[DataProvider('unknownChoices')]
    public function testAPresetNamingAChoiceNoDownloadHasIsRefused(array $choices): void
    {
        $member = $this->createTestUser();
        $tablet = $this->device($member);

        $this->assertJsonResponse($this->authenticatedRequest('POST', $this->uri($tablet), $member, $this->body('Odd', $choices)), 400);

        self::assertSame([], $this->list($member, $tablet));
    }

    public function testForgettingTheDeviceRemovesItsPresets(): void
    {
        $member = $this->createTestUser();
        $tablet = $this->device($member);
        $laptop = $this->device($member);
        $this->save($member, $tablet, 'Travel');
        $kept = $this->save($member, $laptop, 'Desk');

        $this->assertJsonResponse($this->authenticatedRequest('DELETE', '/api/devices/' . $tablet->toString(), $member), 200);

        $this->assertJsonResponse($this->authenticatedRequest('GET', $this->uri($tablet), $member), 404);
        self::assertSame([$kept['id']], $this->connection->fetchFirstColumn('SELECT public_id FROM download_presets WHERE user_id = ?', [$member->getId()->toString()]));
    }

    public function testStartingFromA4KPresetOnA1080pSourceStartsA1080pDownload(): void
    {
        $library = $this->library();
        $member = $this->viewer($library);
        $video = $this->video($library);
        $tablet = $this->device($member);
        $preset = $this->save($member, $tablet, 'Big screen', ['resolution' => '4K', 'rateMode' => 'bitrate', 'rateValue' => 8_000_000]);

        $response = $this->authenticatedRequest('POST', '/api/downloads', $member, $this->start($video, $tablet, $preset['id']));
        $download = $this->assertJsonResponse($response, 201, 'data')['data'];

        self::assertSame('/api/downloads/' . $download['id'], $response->headers->get('Location'));
        self::assertSame(['queued', 'slot', $tablet->toString()], [$download['state'], $download['reason'], $download['device']]);
        self::assertSame(
            ['original' => false, 'resolution' => '1080p', 'videoCodec' => 'h264', 'rateMode' => 'bitrate', 'rateValue' => 8_000_000, 'audioStreams' => [1], 'subtitles' => [], 'burnInSubtitle' => null, 'keepHdr' => false],
            $download['selection'],
        );
    }

    public function testStartingFromAPresetTakesTheTracksOfItsLanguagesThatTheItemHas(): void
    {
        $library = $this->library();
        $member = $this->viewer($library);
        $video = $this->video(
            $library,
            audio: [
                ['streamIndex' => 1, 'codec' => 'aac', 'channels' => 2, 'language' => 'ger', 'title' => 'Deutsch', 'isDefault' => true],
                ['streamIndex' => 2, 'codec' => 'aac', 'channels' => 2, 'language' => 'eng', 'title' => 'English', 'isDefault' => false],
            ],
            subtitles: [
                ['index' => 3, 'language' => 'eng', 'codec' => 'hdmv_pgs_subtitle'],
                ['index' => 4, 'language' => 'eng', 'codec' => 'subrip'],
            ],
        );
        $tablet = $this->device($member);
        $preset = $this->save($member, $tablet, 'Danish first', ['audioLanguages' => ['dan', 'eng'], 'subtitleLanguage' => 'eng']);
        $burnedIn = $this->save($member, $tablet, 'Burned in', ['subtitleLanguage' => 'eng', 'burnInSubtitles' => true]);
        $german = $this->save($member, $tablet, 'German subtitles', ['subtitleLanguage' => 'ger']);

        $selections = array_map(
            fn (array $saved): array => $this->assertJsonResponse($this->authenticatedRequest('POST', '/api/downloads', $member, $this->start($video, $tablet, $saved['id'])), 201, 'data')['data']['selection'],
            [$preset, $burnedIn, $german],
        );

        self::assertSame([2], $selections[0]['audioStreams']);
        self::assertSame([[['s4'], null], [[], 's3'], [[], null]], array_map(static fn (array $selection): array => [$selection['subtitles'], $selection['burnInSubtitle']], $selections));
    }

    public function testStartingFromAnHevcPresetOnADeviceThatNoLongerDecodesHevcAnswers409(): void
    {
        $library = $this->library();
        $member = $this->viewer($library);
        $video = $this->video($library);
        $tablet = $this->device($member);
        $preset = $this->save($member, $tablet, 'Small files', ['videoCodec' => 'hevc']);

        $response = $this->authenticatedRequest('POST', '/api/downloads', $member, $this->start($video, $tablet, $preset['id'], ['videoCodecs' => ['h264']]));

        self::assertSame('device_cannot_decode', $this->assertJsonResponse($response, 409, 'error')['error']['details']['reason'] ?? null);
        self::assertSame(0, $this->countDownloads($member));
    }

    public function testStartingFromAQualityPresetQueuesAtOnceAndMeasuresItsSamplesFirst(): void
    {
        $library = $this->library();
        $member = $this->viewer($library);
        $video = $this->video($library);
        $tablet = $this->device($member);
        $preset = $this->save($member, $tablet, 'Good enough', ['rateMode' => 'quality', 'rateValue' => 3]);
        $body = $this->start($video, $tablet, $preset['id']);

        $download = $this->assertJsonResponse($this->authenticatedRequest('POST', '/api/downloads', $member, $body), 201, 'data')['data'];
        $repeat = $this->assertJsonResponse($this->authenticatedRequest('POST', '/api/downloads', $member, $body), 200, 'data')['data'];

        self::assertSame(['queued', 'slot', null, 'quality', 3], [$download['state'], $download['reason'], $download['estimate'], $download['selection']['rateMode'], $download['selection']['rateValue']]);
        self::assertSame($download, $repeat);
        self::assertSame(1, $this->countDownloads($member));
    }

    public function testStartingFromAPresetOfAnotherDeviceOrMemberAnswers422(): void
    {
        $library = $this->library();
        $member = $this->viewer($library);
        $video = $this->video($library);
        $tablet = $this->device($member);
        $laptop = $this->device($member);
        $other = $this->createTestUser();
        $onTheLaptop = $this->save($member, $laptop, 'Desk');
        $theirs = $this->save($other, $this->device($other), 'Theirs');

        foreach ([$onTheLaptop['id'], $theirs['id'], new PublicId()->toString()] as $preset) {
            $response = $this->authenticatedRequest('POST', '/api/downloads', $member, $this->start($video, $tablet, $preset));

            self::assertSame('unknown_preset', $this->assertJsonResponse($response, 422, 'error')['error']['details']['reason'] ?? null, $preset);
        }
        self::assertSame(0, $this->countDownloads($member));
    }

    public function testAMemberWhoseDownloadsAreOffIsRefusedAStartFromAPreset(): void
    {
        $library = $this->library();
        $member = $this->viewer($library);
        $video = $this->video($library);
        $tablet = $this->device($member);
        $preset = $this->save($member, $tablet, 'Travel');
        $uri = '/api/admin/users/' . $member->getPublicId()->toString() . '/settings/download.allowed';
        $this->assertJsonResponse($this->authenticatedRequest('PUT', $uri, $this->createSuperAdminUser(), ['value' => false]), 200);

        $response = $this->authenticatedRequest('POST', '/api/downloads', $member, $this->start($video, $tablet, $preset['id']));

        self::assertSame('downloads_disabled', $this->assertJsonResponse($response, 403, 'error')['error']['details']['reason'] ?? null);
    }

    public function testACreateNamesASelectionOrAPresetButNotBoth(): void
    {
        $library = $this->library();
        $member = $this->viewer($library);
        $video = $this->video($library);
        $tablet = $this->device($member);
        $preset = $this->save($member, $tablet, 'Travel');
        $selection = ['resolution' => 'source', 'videoCodec' => 'h264', 'audioStreams' => [1], 'rateMode' => 'quality', 'rateValue' => 3];

        $both = $this->authenticatedRequest('POST', '/api/downloads', $member, [...$this->start($video, $tablet, $preset['id']), 'selection' => $selection]);
        $neither = $this->start($video, $tablet, $preset['id']);
        unset($neither['presetId']);

        $this->assertJsonResponse($both, 422);
        $this->assertJsonResponse($this->authenticatedRequest('POST', '/api/downloads', $member, $neither), 422);
        self::assertSame(0, $this->countDownloads($member));
    }

    /**
     * @param array<string, mixed> $choices
     * @return array<string, mixed>
     */
    private function save(User $member, PublicId $device, string $name, array $choices = [], bool $isDefault = false): array
    {
        return $this->assertJsonResponse($this->authenticatedRequest('POST', $this->uri($device), $member, $this->body($name, $choices, $isDefault)), 201, 'data')['data'];
    }

    /**
     * @param array<string, mixed> $choices
     * @return array<string, mixed>
     */
    private function body(string $name, array $choices = [], bool $isDefault = false): array
    {
        return [
            'name' => $name,
            'isDefault' => $isDefault,
            'choices' => [
                'resolution' => '1080p',
                'videoCodec' => 'h264',
                'rateMode' => 'bitrate',
                'rateValue' => 4_000_000,
                'audioLanguages' => ['eng'],
                'subtitleLanguage' => null,
                'burnInSubtitles' => false,
                'keepHdr' => false,
                ...$choices,
            ],
        ];
    }

    /**
     * @param array<string, mixed> $capabilities
     * @return array<string, mixed>
     */
    private function start(VideoEntity $video, PublicId $device, string $preset, array $capabilities = []): array
    {
        return [
            'requestId' => Uuid::v4()->toString(),
            'video' => $video->getPublicId()->toString(),
            'deviceId' => $device->toString(),
            'device' => ['containers' => ['mp4'], 'videoCodecs' => ['h264', 'hevc'], 'audioCodecs' => ['aac'], 'screenClass' => 'tablet', ...$capabilities],
            'presetId' => $preset,
        ];
    }

    /** @return list<array<string, mixed>> */
    private function list(User $member, PublicId $device): array
    {
        return $this->assertJsonResponse($this->authenticatedRequest('GET', $this->uri($device), $member), 200, 'data')['data'];
    }

    /** @return list<array{string, bool}> each preset's ID and whether it is the default, oldest first */
    private function defaults(User $member, PublicId $device): array
    {
        return array_map(static fn (array $preset): array => [$preset['id'], $preset['isDefault']], $this->list($member, $device));
    }

    private function uri(PublicId $device, ?string $preset = null): string
    {
        return '/api/devices/' . $device->toString() . '/download-presets' . ($preset === null ? '' : '/' . $preset);
    }

    /**
     * @param array<string, mixed> $row
     * @return array<string, mixed> the row's fields of those names, in the row's order
     */
    private static function fields(array $row, string ...$names): array
    {
        return array_filter($row, static fn (string $name): bool => in_array($name, $names, true), ARRAY_FILTER_USE_KEY);
    }

    private function countDownloads(User $member): int
    {
        return (int) $this->connection->fetchOne('SELECT COUNT(*) FROM offline_downloads WHERE user_id = ?', [$member->getId()->toString()]);
    }
}
