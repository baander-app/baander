<?php

declare(strict_types=1);

namespace App\Tests\Functional\Controller;

use App\Auth\Domain\Model\User;
use App\Shared\Domain\Model\Uuid;
use App\Tests\Functional\TestCase;
use PHPUnit\Framework\Attributes\DataProvider;
use Doctrine\DBAL\Exception\ForeignKeyConstraintViolationException;

final class EqOutputAssignmentControllerTest extends TestCase
{
    public function testRegisterListUpdateAndDelete(): void
    {
        $user = $this->createTestUser();
        [$device, $profile] = $this->fixtures($user);
        $assignment = $this->createAssignment($user, $device, $profile);
        $id = $assignment['publicId'];
        $this->assertSame($device, $assignment['devicePublicId']);
        $list = $this->assertJsonResponse($this->authenticatedRequest('GET', '/api/user/eq-output-assignments/', $user), 200);
        $this->assertSame([$assignment], $list['data']['assignments']);
        $updated = $this->assertJsonResponse($this->authenticatedRequest('PUT', '/api/user/eq-output-assignments/' . $id, $user, ['label' => 'Desk speakers', 'outputKey' => 'rotated-token']), 200);
        $this->assertSame('Desk speakers', $updated['data']['label']);
        $this->assertSame('rotated-token', $updated['data']['outputKey']);
        $this->assertSame($profile, $updated['data']['profilePublicId']);
        $this->assertJsonResponse($this->authenticatedRequest('DELETE', '/api/user/eq-output-assignments/' . $id, $user), 200);
        $this->assertJsonResponse($this->authenticatedRequest('GET', '/api/user/eq-output-assignments/' . $id, $user), 404);
    }

    public function testForeignAccountsCannotReadOrChangeAssignments(): void
    {
        $user = $this->createTestUser();
        $other = $this->createAdminUser();
        [$device, $profile] = $this->fixtures($user);
        $id = $this->createAssignment($user, $device, $profile)['publicId'];
        $list = $this->assertJsonResponse($this->authenticatedRequest('GET', '/api/user/eq-output-assignments/', $other), 200);
        $this->assertSame([], $list['data']['assignments']);
        foreach (['GET', 'PUT', 'DELETE'] as $method) {
            $this->assertJsonResponse($this->authenticatedRequest($method, '/api/user/eq-output-assignments/' . $id, $other, $method === 'PUT' ? ['label' => 'Stolen'] : []), 404);
        }
        $this->assertJsonResponse($this->anonymousRequest('GET', '/api/user/eq-output-assignments/'), 401);
    }

    public function testForeignDeviceAndProfileAreRejected(): void
    {
        $owner = $this->createTestUser();
        $other = $this->createTestUser();
        [$device, $profile] = $this->fixtures($owner);
        [$otherDevice, $otherProfile] = $this->fixtures($other);
        foreach ([[$otherDevice, $profile], [$device, $otherProfile]] as [$d, $p]) {
            $this->assertJsonResponse($this->authenticatedRequest('POST', '/api/user/eq-output-assignments/', $owner, ['devicePublicId' => $d, 'profilePublicId' => $p, 'outputKey' => 'default', 'label' => 'Headphones']), 404);
        }
        $id = $this->createAssignment($owner, $device, $profile)['publicId'];
        $this->assertJsonResponse($this->authenticatedRequest('PUT', '/api/user/eq-output-assignments/' . $id, $owner, ['profilePublicId' => $otherProfile]), 404);
    }

    #[DataProvider('conflicts')]
    public function testDuplicateDeviceOutputKeyOrLabelConflicts(string $outputKey, string $label): void
    {
        $user = $this->createTestUser();
        [$device, $profile] = $this->fixtures($user);
        $this->createAssignment($user, $device, $profile);
        $this->assertJsonResponse($this->authenticatedRequest('POST', '/api/user/eq-output-assignments/', $user, ['devicePublicId' => $device, 'profilePublicId' => $profile, 'outputKey' => $outputKey, 'label' => $label]), 409);
    }

    /** @return iterable<string,array{string,string}> */
    public static function conflicts(): iterable
    {
        yield 'same key' => ['default', 'Speakers'];
        yield 'same label' => ['second', 'Headphones'];
    }

    #[DataProvider('deletedParents')]
    public function testDeletingParentRemovesAssignment(string $parent): void
    {
        $user = $this->createTestUser();
        [$device, $profile] = $this->fixtures($user);
        $this->createAssignment($user, $device, $profile);
        $path = $parent === 'device' ? '/api/devices/' . $device : '/api/user/eq-profiles/' . $profile;
        $this->assertJsonResponse($this->authenticatedRequest('DELETE', $path, $user), 200);
        $list = $this->assertJsonResponse($this->authenticatedRequest('GET', '/api/user/eq-output-assignments/', $user), 200);
        $this->assertSame([], $list['data']['assignments']);
    }

    /** @return iterable<string,array{string}> */
    public static function deletedParents(): iterable
    {
        yield 'device' => ['device'];
        yield 'profile' => ['profile'];
    }

    #[DataProvider('foreignReferences')]
    public function testDatabaseRejectsCrossAccountReference(string $column): void
    {
        $owner = $this->createTestUser();
        $other = $this->createTestUser();
        [$device, $profile] = $this->fixtures($owner);
        [$otherDevice, $otherProfile] = $this->fixtures($other);
        $assignment = $this->createAssignment($owner, $device, $profile);
        $this->expectException(ForeignKeyConstraintViolationException::class);
        $replacement = $column === 'device_public_id' ? $otherDevice : $otherProfile;
        $this->entityManager->getConnection()->executeStatement('UPDATE eq_output_assignments SET '.$column.' = ? WHERE public_id = ?', [$replacement, $assignment['publicId']]);
    }

    /** @return iterable<string,array{string}> */
    public static function foreignReferences(): iterable
    {
        yield 'device' => ['device_public_id'];
        yield 'profile' => ['profile_public_id'];
    }

    public function testSameLabelAndOutputKeyAreIndependentAcrossDevices(): void
    {
        $user = $this->createTestUser();
        [$device, $profile] = $this->fixtures($user);
        $this->createAssignment($user, $device, $profile);
        $this->assertJsonResponse($this->authenticatedRequest('POST', '/api/devices', $user, ['deviceId' => new Uuid()->toString(), 'name' => 'Laptop']), 200);
        $devices = $this->assertJsonResponse($this->authenticatedRequest('GET', '/api/devices', $user), 200);
        foreach ($devices['data'] as $candidate) {
            if ($candidate['publicId'] !== $device) {
                $this->createAssignment($user, $candidate['publicId'], $profile);
            }
        }
        $list = $this->assertJsonResponse($this->authenticatedRequest('GET', '/api/user/eq-output-assignments/', $user), 200);
        $this->assertCount(2, $list['data']['assignments']);
    }

    public function testRenameCannotReuseAnExistingOutputLabel(): void
    {
        $user = $this->createTestUser();
        [$device, $profile] = $this->fixtures($user);
        $this->createAssignment($user, $device, $profile);
        $second = $this->assertJsonResponse($this->authenticatedRequest('POST', '/api/user/eq-output-assignments/', $user, ['devicePublicId' => $device, 'profilePublicId' => $profile, 'outputKey' => 'second', 'label' => 'Speakers']), 201);
        $this->assertJsonResponse($this->authenticatedRequest('PUT', '/api/user/eq-output-assignments/' . $second['data']['publicId'], $user, ['label' => 'Headphones']), 409);
    }

    /** @return array{string,string} */
    private function fixtures(User $user): array
    {
        $this->assertJsonResponse($this->authenticatedRequest('POST', '/api/devices', $user, ['deviceId' => new Uuid()->toString(), 'name' => 'Desktop']), 200);
        $devices = $this->assertJsonResponse($this->authenticatedRequest('GET', '/api/devices', $user), 200);
        $profile = $this->assertJsonResponse($this->authenticatedRequest('POST', '/api/user/eq-profiles/', $user, ['name' => 'Headphones', 'icon' => 'headphones']), 201);
        return [$devices['data'][0]['publicId'], $profile['data']['publicId']];
    }

    /** @return array<string,mixed> */
    private function createAssignment(User $user, string $device, string $profile): array
    {
        $response = $this->assertJsonResponse($this->authenticatedRequest('POST', '/api/user/eq-output-assignments/', $user, ['devicePublicId' => $device, 'profilePublicId' => $profile, 'outputKey' => 'default', 'label' => 'Headphones']), 201);
        return $response['data'];
    }
}
