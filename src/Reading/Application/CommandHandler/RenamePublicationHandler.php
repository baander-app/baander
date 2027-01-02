<?php

declare(strict_types=1);

namespace App\Reading\Application\CommandHandler;

use App\Reading\Application\Command\RenamePublicationCommand;
use App\Reading\Application\Exception\InvalidIssueCorrectionException;
use App\Reading\Application\Exception\ReadingNotFoundException;
use App\Reading\Application\Port\PublicationLanguageStoreInterface;
use App\Reading\Application\Service\LanguageRound;
use App\Reading\Domain\Repository\PublicationRepositoryInterface;
use App\Shared\Application\Port\TransactionPortInterface;
use App\Shared\Domain\Service\GivenName;
use Locale;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

final readonly class RenamePublicationHandler
{
    public function __construct(
        private PublicationRepositoryInterface $publications,
        private PublicationLanguageStoreInterface $languages,
        private TransactionPortInterface $transaction,
        private LanguageRound $languageRound,
    ) {
    }

    #[AsMessageHandler]
    public function __invoke(RenamePublicationCommand $command): void
    {
        if ($command->title === null && $command->rightToLeft === null && $command->language === null) {
            throw InvalidIssueCorrectionException::because('nothing');
        }
        $title = $command->title === null ? null : GivenName::of($command->title);
        if ($command->title !== null && $title === null) {
            throw InvalidIssueCorrectionException::because('title');
        }
        $language = $command->language;
        if ($language !== null && $language !== '' && !self::isLanguage($language)) {
            throw InvalidIssueCorrectionException::because('language');
        }
        $found = $this->publications->findByPublicId($command->publication)
            ?? throw ReadingNotFoundException::publication($command->publication);

        $this->transaction->run(function () use ($command, $title, $language, $found): void {
            $this->publications->lockLibrary($found->getLibraryId());
            $publication = $this->publications->find($found->getId())
                ?? throw ReadingNotFoundException::publication($command->publication);
            if ($title !== null) {
                $publication->rename($title);
            }
            if ($command->rightToLeft !== null) {
                $publication->setDirection($command->rightToLeft);
            }
            if ($title !== null || $command->rightToLeft !== null) {
                $this->publications->save($publication);
            }
            if ($language !== null) {
                $this->languages->set($publication->getId(), $language === '' ? null : $language);
            }
        });
        if ($language === '') {
            $this->languageRound->start();
        }
    }

    private static function isLanguage(string $code): bool
    {
        // ICU answers a code that it does not know with the code.
        return preg_match('/^[a-z]{2}$/D', $code) === 1 && Locale::getDisplayLanguage($code, 'en') !== $code;
    }
}
