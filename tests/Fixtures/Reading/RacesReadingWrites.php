<?php

declare(strict_types=1);

namespace App\Tests\Fixtures\Reading;

use App\Reading\Domain\Model\Issue;
use App\Reading\Domain\Model\Publication;
use App\Reading\Domain\ValueObject\IssueDesignation;
use App\Reading\Domain\ValueObject\IssueKind;
use App\Reading\Infrastructure\Doctrine\Repository\PublicationRepository;
use App\Shared\Domain\Model\Uuid;
use App\Tests\Fixtures\Catalog\ArtistImportIdentityRace;
use App\Tests\Fixtures\Party\PartyRaceChild;
use App\Tests\Fixtures\Party\RacesAccountDeletion;
use App\Tests\Support\FixtureTables;
use Doctrine\ORM\EntityManager;

/** A member and two issues of one title, over which writes in Reading race each other and an account deletion. */
trait RacesReadingWrites
{
    use RacesAccountDeletion {
        setUp as private setUpRace;
    }

    private EntityManager $reading;

    /** @var array{id: Uuid, publicId: string, email: string} */
    private array $member;

    private Publication $publication;

    /** @var array{Issue, Issue} in the order of their IDs */
    private array $issues;

    protected function setUp(): void
    {
        $this->setUpRace();
        FixtureTables::copy($this->observer, ['publications', 'publication_issues', 'issue_copies', 'library_file_index', 'reading_positions', 'page_marks', 'publication_loves']);
        foreach (['reading_positions', 'page_marks', 'publication_loves'] as $table) {
            $this->observer->executeStatement(
                "ALTER TABLE {$table} ADD CONSTRAINT fk_{$table}_user_id FOREIGN KEY (user_id) REFERENCES users (id) ON DELETE CASCADE",
            );
        }
        $this->reading = ArtistImportIdentityRace::entityManager($this->writer);
        $this->member = $this->user('Member');
        $publications = new PublicationRepository($this->reading);
        $this->publication = Publication::create(Uuid::v7(), 'sample weekly', 'Sample Weekly');
        $publications->add($this->publication);
        $this->issues = [Issue::create($this->publication, new IssueDesignation(), IssueKind::Magazine), Issue::create($this->publication, new IssueDesignation(), IssueKind::Magazine)];
        self::assertLessThan($this->issues[1]->getId()->toString(), $this->issues[0]->getId()->toString());
        array_walk($this->issues, $publications->addIssue(...));
    }

    /** @return array{process: resource, output: resource, application: string} a child that runs a command of reading-write.php */
    private function startWrite(string $command, string ...$arguments): array
    {
        $child = PartyRaceChild::start('../Reading/reading-write.php', 'reading_write_', $this->schema, $command, ...$arguments);
        $this->children[] = $child;

        return $child;
    }

    /** @return array{process: resource, output: resource, application: string} */
    private function startJoin(Issue $issue, Issue $joined): array
    {
        return $this->startWrite('join', $issue->getPublicId()->toString(), $joined->getPublicId()->toString());
    }
}
