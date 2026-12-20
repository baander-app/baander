<?php

declare(strict_types=1);

namespace App\Download\Application\Service;

use App\Auth\Application\Port\SignInSessionsInterface;
use App\Catalog\Application\Port\VideoPortInterface;
use App\Catalog\Application\Port\VideoTitleReadInterface;
use App\Download\Application\DTO\TransferFile;
use App\Download\Application\DTO\TransferRefusal;
use App\Download\Application\Port\DownloadFilesInterface;
use App\Download\Application\Port\TransferTokensInterface;
use App\Download\Domain\Model\OfflineDownload;
use App\Download\Domain\Repository\OfflineDownloadRepositoryInterface;
use App\Media\Application\Port\MediaReadScopeProviderInterface;
use App\Shared\Domain\Model\PublicId;
use App\Shared\Domain\Model\Uuid;

/**
 * Decides a transfer request afresh each time, in this order: the token against the download's
 * transfer generation and the chain, so an unknown download and a wrong token look alike; the
 * download's state; whether the chain's session lives; the member's eligibility for the video; and
 * for an Original, whether the library file is the one its checksum was taken of.
 */
final readonly class DownloadTransfer
{
    private const string CONVERTED_TYPE = 'video/mp4';
    private const string CONVERTED_EXTENSION = 'mp4';

    public function __construct(
        private OfflineDownloadRepositoryInterface $downloads,
        private TransferTokensInterface $tokens,
        private SignInSessionsInterface $sessions,
        private DownloadEligibility $eligibility,
        private VideoPortInterface $videos,
        private DownloadOffer $offer,
        private DownloadFilesInterface $files,
        private VideoTitleReadInterface $titles,
        private MediaReadScopeProviderInterface $scopes,
    ) {
    }

    public function file(PublicId $download, string $chain, string $token): TransferFile|TransferRefusal
    {
        $found = $this->downloads->findByPublicId($download);
        if ($found === null || !$this->tokens->verify($found, $chain, $token)) {
            return TransferRefusal::Forbidden;
        }
        $readyAt = $found->getState()->readyAt;
        $sha256 = $found->getState()->sha256;
        if (!$found->getDownloadState()->holdsFile() || $readyAt === null || $sha256 === null) {
            return TransferRefusal::Gone;
        }
        $member = $found->getUserId();
        $video = $this->eligibleVideo($found, $chain);
        if ($video === null) {
            return TransferRefusal::Forbidden;
        }
        $title = $this->titles->titleOf($video[0], $this->scopes->forUser($member)->getLibraries());
        if (!$found->getSelection()->original) {
            [$name, $ascii] = DownloadFileName::of($title, self::CONVERTED_EXTENSION, $download);

            return new TransferFile($this->files->preparedFile($download), self::CONVERTED_TYPE, $sha256, $readyAt, $name, $ascii);
        }
        $source = $this->offer->source($member, $video[1]);
        if ($source === null) {
            return TransferRefusal::Gone;
        }
        if (!$source->pin->matches($found->getState()->sourcePin)) {
            return TransferRefusal::SourceChanged;
        }
        [$name, $ascii] = DownloadFileName::of($title, pathinfo($source->metadata->filename, PATHINFO_EXTENSION), $download);

        return new TransferFile($source->metadata->filePath, $source->metadata->mimeType, $sha256, $readyAt, $name, $ascii);
    }

    /**
     * The download's video while the chain's session lives and the member may still download it;
     * a deleted video takes the access with it.
     *
     * @return ?array{Uuid, PublicId}
     */
    private function eligibleVideo(OfflineDownload $download, string $chain): ?array
    {
        $member = $download->getUserId();
        $video = $download->getVideoId();
        if ($video === null || !$this->sessions->isLive($chain, $member)) {
            return null;
        }
        $publicId = $this->videos->findByUuid($video)?->getPublicId();

        return $publicId === null || $this->eligibility->refusal($member, $publicId) !== null ? null : [$video, $publicId];
    }
}
