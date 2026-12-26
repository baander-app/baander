<?php

declare(strict_types=1);

namespace App\Tests\Functional;

use App\Auth\Application\DTO\RecordedAdministratorAction;
use App\Auth\Application\Port\AdministratorActionLogInterface;

trait ReadsAdministratorActions
{
    /**
     * The stored administrator actions, newest first.
     *
     * @return list<array{action: string, actor: ?string, affected: ?string, subject: ?string, details: array<string, mixed>}> with public IDs, `console` for an action on the command line, and the details in key order
     */
    private function administratorActions(): array
    {
        $log = static::getContainer()->get(AdministratorActionLogInterface::class);
        self::assertInstanceOf(AdministratorActionLogInterface::class, $log);

        return array_map(static function (RecordedAdministratorAction $recorded): array {
            $details = $recorded->details;
            ksort($details);

            return [
                'action' => $recorded->action->value,
                'actor' => $recorded->byConsole ? 'console' : $recorded->actor?->publicId->toString(),
                'affected' => $recorded->affectedUser?->publicId->toString(),
                'subject' => $recorded->subject?->toString(),
                'details' => $details,
            ];
        }, $log->page(100, 0)->actions);
    }
}
