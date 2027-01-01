<?php

declare(strict_types=1);

namespace App\SpokenAudio\Interface\Console;

use App\Shared\Domain\Model\PublicId;
use App\Shared\Interface\Console\AdminCommandSupport;
use App\Shared\Interface\Console\TerminalText;
use App\SpokenAudio\Application\Exception\PodcastNotFoundException;
use App\SpokenAudio\Application\Port\PodcastCatalogReadInterface;
use App\SpokenAudio\Interface\Resource\AdministeredPodcastEpisodeResource;
use App\SpokenAudio\Interface\Resource\AdministeredPodcastShowResource;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;

/** What the `app:podcast:*` commands share: printing a show and an episode. */
final class PodcastConsole
{
    /**
     * Prints a show, or with `--json` the API's `data` object.
     *
     * @throws PodcastNotFoundException
     */
    public static function show(InputInterface $input, SymfonyStyle $io, PodcastCatalogReadInterface $catalog, PublicId $id): int
    {
        $data = AdministeredPodcastShowResource::from($catalog->show($id) ?? throw PodcastNotFoundException::show($id));
        if (AdminCommandSupport::wantsJson($input)) {
            return AdminCommandSupport::json($io, $data);
        }
        $io->definitionList(
            ['Title' => TerminalText::literal($data['title'])],
            ['Author' => TerminalText::literal($data['author'] ?? '-')],
            ['Folder' => TerminalText::literal($data['folder'] ?? '-')],
            ['Feed' => TerminalText::literal($data['feedUrl'] ?? '-')],
            ['Last read' => TerminalText::literal($data['feed']['readAt'] ?? '-')],
            ['Next reading' => TerminalText::literal($data['feed']['nextReadAt'] ?? '-')],
            ['Not reached since' => TerminalText::literal($data['feed'] === null || $data['feed']['failingSince'] === null ? '-' : "{$data['feed']['failingSince']} ({$data['feed']['failure']})")],
            ['Episodes' => TerminalText::literal((string) $data['episodeCount'])],
            ['Corrected' => TerminalText::literal(implode(', ', $data['corrected']) ?: '-')],
            ['Public ID' => TerminalText::literal($data['publicId'])],
        );

        return Command::SUCCESS;
    }

    /**
     * Prints an episode, or with `--json` the API's `data` object.
     *
     * @throws PodcastNotFoundException
     */
    public static function episode(InputInterface $input, SymfonyStyle $io, PodcastCatalogReadInterface $catalog, PublicId $id): int
    {
        $data = AdministeredPodcastEpisodeResource::from($catalog->episode($id) ?? throw PodcastNotFoundException::episode($id));
        if (AdminCommandSupport::wantsJson($input)) {
            return AdminCommandSupport::json($io, $data);
        }
        $io->definitionList(
            ['Title' => TerminalText::literal($data['title'])],
            ['Show' => TerminalText::literal($data['show']['title'])],
            ['Date' => TerminalText::literal(self::date($data))],
            ['Season' => TerminalText::literal((string) ($data['season'] ?? '-'))],
            ['Number' => TerminalText::literal((string) ($data['number'] ?? '-'))],
            ['Length' => TerminalText::literal(self::length($data))],
            ['File' => TerminalText::literal($data['path'])],
            ['Condition' => TerminalText::literal($data['condition'])],
            ['File is there' => AdminCommandSupport::yesNo($data['available'])],
            ['ID in the feed' => TerminalText::literal($data['guid'] ?? '-')],
            ['Corrected' => TerminalText::literal(implode(', ', $data['corrected']) ?: '-')],
            ['Public ID' => TerminalText::literal($data['publicId'])],
        );

        return Command::SUCCESS;
    }

    /** @param array<string, mixed> $episode an AdministeredPodcastEpisodeResource */
    public static function length(array $episode): string
    {
        return $episode['durationMs'] === null ? '-' : AudiobookConsole::duration($episode['durationMs']);
    }

    /** @param array<string, mixed> $episode an AdministeredPodcastEpisodeResource */
    public static function date(array $episode): string
    {
        return ($episode['publishedOn'] ?? $episode['year']) . ($episode['dateSource'] === 'file' ? ' (time of the file)' : '');
    }
}
