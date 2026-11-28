<?php

declare(strict_types=1);

namespace App\Catalog\Application\Service\Intro;

use App\Catalog\Application\Command\Intro\RequestSeasonIntroCommand;
use App\Catalog\Application\Command\Intro\SetEpisodeIntroCommand;
use App\Catalog\Application\Command\Intro\UpdateIntroSettingsCommand;
use App\Catalog\Application\Query\Intro\ReadIntroSettingsQuery;
use App\Catalog\Application\Query\Intro\InspectSeasonIntroQuery;
use App\Catalog\Application\Model\IntroDecision;
use App\Catalog\Application\Model\IntroPlacement;
use App\Catalog\Application\Port\IntroDecisionStoreInterface;
use App\Catalog\Application\Port\IntroAnalysisRequestPort;
use App\Catalog\Application\Service\IntroAnalysisInlineRunner;
use App\Shared\Application\Exception\ConflictException;
use App\Shared\Application\Exception\InvalidInputException;
use App\Shared\Application\Exception\NotFoundException;
use App\Shared\Domain\Model\Uuid;
use App\Shared\Domain\Model\PublicId;
use App\Library\Application\Port\LibraryIntroSettingsInterface;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;
use InvalidArgumentException;

final readonly class IntroAdministration
{
    public function __construct(
        private LibraryIntroSettingsInterface $libraries,
        private IntroDecisionStoreInterface $decisions,
        private IntroAnalysisRequestPort $analysis,
        private IntroAnalysisInlineRunner $inline,
    ) {
    }

    /** @return array<string, mixed> */
    #[AsMessageHandler]
    public function settings(ReadIntroSettingsQuery $query): array
    {
        $library = $this->libraries->read($query->library);

        return ['enabled' => $library['enabled'], 'seasons' => $this->decisions->seasons($library['libraryId'])];
    }

    /** @return array<string, mixed> */
    #[AsMessageHandler]
    public function update(UpdateIntroSettingsCommand $command): array
    {
        $library = $this->libraries->update($command->library, $command->enabled);

        return ['enabled' => $library['enabled'], 'seasons' => $this->decisions->seasons($library['libraryId'])];
    }

    /** @return array<string, mixed> */
    #[AsMessageHandler]
    public function inspect(InspectSeasonIntroQuery $query): array
    {
        $library = $this->libraries->read($query->library);
        $season = $this->season($library, $query->seasonId);

        $placements = $this->decisions->seasonPlacements($library['libraryId'], $season);
        $decisions = $this->decisions->findForLinks(array_map(
            static fn (IntroPlacement $placement): Uuid => $placement->linkId,
            $placements,
        ));

        return ['episodes' => array_map(
            fn (IntroPlacement $placement): array => $this->row($placement, $decisions[(string) $placement->linkId] ?? null),
            $placements,
        )];
    }

    /** @return array<string, mixed> */
    #[AsMessageHandler]
    public function request(RequestSeasonIntroCommand $command): array
    {
        $library = $this->libraries->read($command->library);
        $season = $this->season($library, $command->seasonId);
        if (!$library['enabled']) {
            throw new ConflictException('Intro analysis is disabled for this library.');
        }
        if ($command->inline) {
            return ['queued' => false, 'jobId' => $this->inline->run($library['libraryId'], $season)];
        }
        $this->analysis->requestSeason($library['libraryId'], $season);

        return ['queued' => true];
    }

    /** @return array<string, mixed> */
    #[AsMessageHandler]
    public function correct(SetEpisodeIntroCommand $command): array
    {
        $library = $this->libraries->read($command->library);
        $season = $this->season($library, $command->seasonId);
        $episodeId = $this->publicId($command->episodeId);
        $placementId = $this->publicId($command->placementId);
        foreach ($this->decisions->seasonPlacements($library['libraryId'], $season) as $placement) {
            if (!$placement->episodePublicId->equals($episodeId) || !$placement->placementPublicId->equals($placementId)) {
                continue;
            }
            if ($command->noIntro && ($command->startSeconds !== null || $command->endSeconds !== null)) {
                throw new InvalidInputException('A no-intro decision cannot have boundaries.');
            }
            try {
                $decision = new IntroDecision(
                    linkId: $placement->linkId,
                    fileHash: $placement->fileHash,
                    evidenceVersion: 'manual-v1',
                    source: 'manual',
                    outcome: $command->noIntro ? 'no_intro' : 'interval',
                    startMs: $this->milliseconds($command->startSeconds),
                    endMs: $this->milliseconds($command->endSeconds),
                );
                if (!$this->decisions->saveManual($decision)) {
                    throw new ConflictException('The episode file changed. Reload before correcting its intro.');
                }
            } catch (InvalidArgumentException $error) {
                throw new InvalidInputException($error->getMessage(), previous: $error);
            }

            return $this->row($placement, $this->decisions->find($placement->linkId));
        }

        throw new NotFoundException('Episode edition not found in this library and season.');
    }

    /** @param array{libraryId: Uuid, enabled: bool} $library */
    private function season(array $library, string $identifier): Uuid
    {
        return $this->decisions->resolveSeason($library['libraryId'], $this->publicId($identifier))
            ?? throw new NotFoundException('Season not found in this library.');
    }

    private function publicId(string $value): PublicId
    {
        try {
            return PublicId::fromString($value);
        } catch (InvalidArgumentException $error) {
            throw new InvalidInputException($error->getMessage(), previous: $error);
        }
    }

    private function milliseconds(?float $seconds): ?int
    {
        if ($seconds === null) {
            return null;
        }
        if (!is_finite($seconds) || $seconds < 0 || $seconds > 2147483.647) {
            throw new InvalidInputException('Intro boundaries must be finite nonnegative seconds.');
        }

        return (int) round($seconds * 1000);
    }

    /** @return array<string, mixed> */
    private function row(IntroPlacement $placement, ?IntroDecision $decision): array
    {
        if ($decision !== null && $decision->fileHash !== $placement->fileHash) {
            $decision = null;
        }

        return [
            'placementId' => (string) $placement->placementPublicId,
            'episodeId' => (string) $placement->episodePublicId,
            'episodeNumber' => $placement->episodeNumber,
            'episodeTitle' => $placement->episodeTitle,
            'videoFileId' => (string) $placement->videoPublicId,
            'filePath' => $placement->path,
            'startSeconds' => $decision?->startMs === null ? null : $decision->startMs / 1000,
            'endSeconds' => $decision?->endMs === null ? null : $decision->endMs / 1000,
            'source' => $decision?->source,
            'noIntro' => $decision?->outcome === 'no_intro',
        ];
    }
}
