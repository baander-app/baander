<?php

declare(strict_types=1);

namespace App\Scheduler\Interface\Console;

use App\Scheduler\Application\Port\ScheduledJobAdministrationInterface;
use App\Scheduler\Interface\Resource\ScheduledJobResource;
use App\Shared\Application\Exception\InvalidInputException;
use App\Shared\Application\Exception\NotFoundException;
use App\Shared\Domain\Model\PublicId;
use App\Shared\Domain\Model\Uuid;
use App\Shared\Interface\Console\AdminCommandSupport;
use App\Shared\Interface\Console\TerminalText;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;
use Throwable;

/** What the app:scheduler:* commands share: the job argument, the not-found outcome and the job's rendering. */
final class ScheduledJobConsole
{
    public const string ID_ARGUMENT = 'id';

    public static function addIdArgument(Command $command): void
    {
        $command->addArgument(self::ID_ARGUMENT, InputArgument::REQUIRED, 'Public ID of the scheduled job, as app:scheduler:list prints it');
    }

    /** @throws InvalidInputException when the argument is not a public ID */
    public static function id(InputInterface $input, ScheduledJobAdministrationInterface $jobs): Uuid
    {
        try { $publicId = PublicId::fromString((string) $input->getArgument(self::ID_ARGUMENT)); }
        catch (\InvalidArgumentException) { throw new InvalidInputException('The job identity must be a public ID.'); }
        return ($jobs->getByPublicId($publicId) ?? throw self::notFound())->getId();
    }

    /** The outcome the admin API reports as 404 for the same job. */
    public static function notFound(): NotFoundException
    {
        return new NotFoundException('Scheduled job not found.');
    }

    /**
     * Prints a job's fields.
     *
     * @param array<string, mixed> $job a ScheduledJobResource
     */
    public static function show(SymfonyStyle $io, array $job): void
    {
        $parameters = json_encode($job['parameters'] === [] ? new \stdClass() : $job['parameters'], JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        $io->definitionList(
            ['ID' => TerminalText::literal($job['publicId'])],
            ['Name' => TerminalText::literal($job['name'])],
            ['Description' => TerminalText::literal($job['description'] ?? '-')],
            ['Expression' => TerminalText::literal($job['expression'])],
            ['Type' => TerminalText::literal($job['jobType'])],
            ['Command' => TerminalText::literal($job['command'])],
            ['Parameters' => TerminalText::literal($parameters)],
            ['Status' => TerminalText::literal($job['status'])],
            ['Last run' => TerminalText::literal($job['lastRunAt'] ?? '-')],
            ['Next run' => TerminalText::literal($job['nextRunAt'] ?? '-')],
            ['Last result' => TerminalText::literal($job['lastResult'] ?? '-')],
            ['Runs' => TerminalText::literal((string) $job['runCount'])],
            ['Last failure' => TerminalText::literal($job['lastFailureAt'] ?? '-')],
            ['Last error' => TerminalText::literal($job['lastError'] ?? '-')],
            ['Created' => TerminalText::literal($job['createdAt'])],
            ['Updated' => TerminalText::literal($job['updatedAt'])],
        );
    }

    /**
     * Runs a status change on one job and reports it, like the scheduler page's row actions, or
     * with `--json` prints the changed job as the API returns it.
     *
     * @param \Closure(Uuid): ?object $change the administration port's action; null when the job does not exist
     * @param string                  $done   the action in the past tense, such as "Paused"
     */
    public static function changeStatus(InputInterface $input, SymfonyStyle $io, \Closure $change, string $done, ScheduledJobAdministrationInterface $jobs): int
    {
        try {
            $job = ScheduledJobResource::from($change(self::id($input, $jobs)) ?? throw self::notFound());
        } catch (Throwable $failure) {
            return AdminCommandSupport::fail($io, $failure);
        }

        if (AdminCommandSupport::wantsJson($input)) {
            return AdminCommandSupport::json($io, $job);
        }

        sprintf('%s scheduled job "%s". Its status is %s.', $done, $job['name'], $job['status']) |> TerminalText::clean(...) |> $io->success(...);

        return Command::SUCCESS;
    }
}
