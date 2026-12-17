<?php

declare(strict_types=1);

namespace App\Tests\Unit\Catalog\Interface\Controller;

use App\Activity\Application\Port\LoveKind;
use App\Catalog\Application\Port\MemberLoveInterface;
use App\Catalog\Application\Port\SongAvailabilityPortInterface;
use App\Catalog\Application\Port\SongPortInterface;
use App\Catalog\Interface\Controller\MemberSongLoveController;
use App\Library\Application\Port\LibraryReadScopeProviderInterface;
use Symfony\Bundle\SecurityBundle\Security;

final class MemberSongLoveControllerTest extends MemberLoveControllerTestCase
{
    protected static function kind(): LoveKind
    {
        return LoveKind::Song;
    }

    protected function controller(MemberLoveInterface $loves, LibraryReadScopeProviderInterface $scopes, Security $security): MemberSongLoveController
    {
        return new MemberSongLoveController(
            $loves,
            $scopes,
            $security,
            $this->createStub(SongPortInterface::class),
            $this->createStub(SongAvailabilityPortInterface::class),
        );
    }
}
