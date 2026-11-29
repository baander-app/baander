<?php

declare(strict_types=1);

namespace App\Shared\Interface\Validator;

use Symfony\Component\Validator\Constraint;
use Symfony\Component\Validator\ConstraintValidator;
use Symfony\Component\Validator\Exception\UnexpectedTypeException;

final class EqSettingsValidator extends ConstraintValidator
{
    public function validate(mixed $value, Constraint $constraint): void
    {
        if (!$constraint instanceof EqSettings) {
            throw new UnexpectedTypeException($constraint, EqSettings::class);
        }
        if ($value === null) {
            return;
        }
        if (!is_array($value)) {
            $this->context->buildViolation('Equalizer settings must be an object.')->addViolation();

            return;
        }
        $versioned = array_key_exists('schemaVersion', $value);
        if (!$versioned && !$constraint->allowLegacy) {
            $this->context->buildViolation('A versioned equalizer snapshot is required.')->addViolation();

            return;
        }
        $this->context->getValidator()->inContext($this->context)->validate($value, EqSettings::structure($versioned));
    }
}
