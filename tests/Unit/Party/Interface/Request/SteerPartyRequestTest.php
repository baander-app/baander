<?php

declare(strict_types=1);

namespace App\Tests\Unit\Party\Interface\Request;

use App\Party\Domain\ValueObject\PartyAction;
use App\Party\Interface\Request\SteerPartyRequest;
use PHPUnit\Framework\TestCase;

final class SteerPartyRequestTest extends TestCase
{
    /** The constant exists because attributes take only constant expressions; the enum decides what a control is. */
    public function testTheAcceptedActionsAreThePlaybackControls(): void
    {
        $controlCases = array_filter(PartyAction::cases(), static fn (PartyAction $action): bool => $action->isControl());
        $controls = array_map(static fn (PartyAction $action): string => $action->value, $controlCases)
            |> array_values(...);

        self::assertSame($controls, SteerPartyRequest::ACTIONS);
    }
}
