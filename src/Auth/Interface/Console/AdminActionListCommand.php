<?php

declare(strict_types=1);

namespace App\Auth\Interface\Console;

use App\Auth\Application\DTO\AdministratorActionPage;
use App\Auth\Application\Query\AdministratorAction\ListAdministratorActionsQuery;
use App\Auth\Interface\Resource\AdministratorActionResource;
use App\Shared\Interface\Console\AdminCommandSupport;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;
use Throwable;

#[AsCommand(
    name: 'app:admin-action:list',
    description: 'List the recorded actions of administrators, newest first, one page at a time.',
)]
final class AdminActionListCommand extends Command
{
    public function __construct(
        private readonly AdminCommandSupport $support,
    ) {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this
            ->addOption('limit', null, InputOption::VALUE_REQUIRED, sprintf('Actions per page, 1-%d', ListAdministratorActionsQuery::MAX_LIMIT), (string) ListAdministratorActionsQuery::DEFAULT_LIMIT)
            ->addOption('offset', null, InputOption::VALUE_REQUIRED, 'Actions to skip', '0');
        AdminCommandSupport::addJsonOption($this);
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);

        try {
            $offset = AdminCommandSupport::integerOption($input, 'offset') ?? 0;
            $page = $this->support->dispatch(new ListAdministratorActionsQuery(
                AdminCommandSupport::integerOption($input, 'limit') ?? ListAdministratorActionsQuery::DEFAULT_LIMIT,
                $offset,
            ));
        } catch (Throwable $exception) {
            return AdminCommandSupport::fail($io, $exception);
        }
        assert($page instanceof AdministratorActionPage);

        $actions = AdministratorActionResource::collection($page->actions);
        $exitCode = AdminCommandSupport::list(
            $input,
            $io,
            $actions,
            ['When', 'Action', 'By', 'Affected user', 'Subject ID', 'Details'],
            static fn (array $action): array => [
                $action['occurredAt'],
                $action['action'],
                $action['byConsole'] ? 'console' : $action['actor']['name'] ?? 'deleted account',
                $action['affectedUser']['name'] ?? '-',
                $action['subjectId'] ?? '-',
                json_encode($action['details'], JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
            ],
            'No administrator actions are recorded.',
        );

        if (!AdminCommandSupport::wantsJson($input) && $actions !== []) {
            $io->text(sprintf('Actions %d-%d of %d.', $offset + 1, $offset + count($actions), $page->total));
        }

        return $exitCode;
    }
}
