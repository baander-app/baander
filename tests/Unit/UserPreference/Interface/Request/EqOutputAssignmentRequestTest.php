<?php

declare(strict_types=1);

namespace App\Tests\Unit\UserPreference\Interface\Request;

use App\UserPreference\Interface\Request\CreateEqOutputAssignmentRequest;
use App\UserPreference\Interface\Request\UpdateEqOutputAssignmentRequest;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Validator\Validation;

final class EqOutputAssignmentRequestTest extends TestCase
{
    #[DataProvider('malformedIdentifiers')]
    public function testTrailingNewlineCannotPassIdentifierValidation(object $request, string $property): void
    {
        $validator = Validation::createValidatorBuilder()->enableAttributeMapping()->getValidator();
        $violations = $validator->validate($request);

        self::assertCount(1, $violations);
        self::assertSame($property, $violations[0]->getPropertyPath());
    }

    /** @return iterable<string,array{object,string}> */
    public static function malformedIdentifiers(): iterable
    {
        $id = str_repeat('a', 21);
        yield 'create device' => [new CreateEqOutputAssignmentRequest($id."\n", 'default', 'Headphones', $id), 'devicePublicId'];
        yield 'create profile' => [new CreateEqOutputAssignmentRequest($id, 'default', 'Headphones', $id."\n"), 'profilePublicId'];
        yield 'update profile' => [new UpdateEqOutputAssignmentRequest(profilePublicId: $id."\n"), 'profilePublicId'];
    }

    public function testValidCreateAndPartialUpdateRemainAccepted(): void
    {
        $id = str_repeat('a', 21);
        $validator = Validation::createValidatorBuilder()->enableAttributeMapping()->getValidator();

        self::assertCount(0, $validator->validate(new CreateEqOutputAssignmentRequest($id, 'default', 'Headphones', $id)));
        self::assertCount(0, $validator->validate(new UpdateEqOutputAssignmentRequest(label: 'Speakers')));
        self::assertCount(0, $validator->validate(new UpdateEqOutputAssignmentRequest()));
    }
}
