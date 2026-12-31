<?php

declare(strict_types=1);

namespace App\Tests\Fixtures\Books;

use App\Books\Application\CommandHandler\MemberBookWrite;
use App\Books\Application\Port\BookFileResolverInterface;
use App\Books\Application\Port\BookTextsInterface;
use App\Books\Application\Port\ResolvedBookFile;
use App\Books\Application\Service\BookPlaces;
use App\Books\Domain\Service\BookText;
use App\Books\Domain\ValueObject\BookCondition;
use App\Books\Domain\ValueObject\BookLayout;
use App\Books\Domain\ValueObject\Section;
use App\Books\Domain\ValueObject\SectionText;
use App\Books\Infrastructure\Doctrine\BookMarkStore;
use App\Books\Infrastructure\Doctrine\BookPositionStore;
use App\Shared\Application\Port\TransactionPortInterface;
use App\Shared\Domain\Model\PublicId;
use App\Shared\Domain\Model\Uuid;
use App\Shared\Domain\ValueObject\LibraryReadScope;
use App\Transcode\Application\Port\Document\PreparedBooksInterface;
use Closure;
use Doctrine\ORM\EntityManagerInterface;

/** Answers a file with one section for every book. A write asks for it once it holds the member and the book. */
final readonly class ReadableBookFiles implements BookFileResolverInterface, BookTextsInterface
{
    private const string TEXT = 'Den første aften kom færgen sent. Fyret blinkede to gange, og så var der stille på øen.';

    /** @param Closure(): void|null $asked runs between the locks and the write */
    private function __construct(private ?Closure $asked = null)
    {
    }

    /** @param Closure(): void|null $betweenLockAndWrite */
    public static function memberWrite(EntityManagerInterface $manager, TransactionPortInterface $transaction, ?Closure $betweenLockAndWrite = null): MemberBookWrite
    {
        return new MemberBookWrite(new BookPositionStore($manager), new BookMarkStore($manager), new self($betweenLockAndWrite), $transaction);
    }

    public static function places(): BookPlaces
    {
        return new BookPlaces(new self());
    }

    /** That of the text, which a stored mark names to stand where it was set. */
    public static function numbering(): string
    {
        return BookText::numbering([new SectionText(self::TEXT)]);
    }

    #[\Override]
    public function best(PublicId $book, LibraryReadScope $scope): ResolvedBookFile
    {
        if ($this->asked !== null) {
            ($this->asked)();
        }

        return new ResolvedBookFile(
            Uuid::v7(),
            Uuid::v7(),
            '/media/fyr.epub',
            'fyr.epub',
            'hash',
            1000,
            1_798_500_000,
            'hash',
            BookCondition::Readable,
            new BookLayout([new Section(mb_strlen(self::TEXT))]),
            self::numbering(),
            PreparedBooksInterface::VERSION,
        );
    }

    #[\Override]
    public function bestOf(array $books): never
    {
        throw new \LogicException('A write asks for one book.');
    }

    #[\Override]
    public function of(Uuid $file, ?array $sections = null): array
    {
        return [1 => new SectionText(self::TEXT)];
    }
}
