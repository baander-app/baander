<?php

declare(strict_types=1);

namespace App\Auth\Infrastructure\Security\OAuth;

use App\Auth\Domain\Model\OAuth\ValueObject\DpopProofFault;
use App\Shared\Application\Exception\RefusalReasonInterface;
use Symfony\Component\Security\Core\Exception\AccessDeniedException;

/** The proof of a signed-in request was refused for a fault that the client can explain to its user. */
final class DpopProofRefusedException extends AccessDeniedException implements RefusalReasonInterface
{
    public function __construct(string $message, private readonly DpopProofFault $fault)
    {
        parent::__construct($message);
    }

    #[\Override]
    public function refusalReason(): string
    {
        return $this->fault->value;
    }
}
