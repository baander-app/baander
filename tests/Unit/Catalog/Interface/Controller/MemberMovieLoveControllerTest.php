<?php

declare(strict_types=1);

namespace App\Tests\Unit\Catalog\Interface\Controller;

use App\Activity\Application\Port\LoveKind;
use App\Catalog\Application\Port\MemberLoveInterface;
use App\Catalog\Interface\Controller\MemberMovieLoveController;
use App\Library\Application\Port\LibraryReadScopeProviderInterface;
use Symfony\Bundle\SecurityBundle\Security;

final class MemberMovieLoveControllerTest extends MemberLoveControllerTestCase
{
    protected static function kind(): LoveKind
    {
        return LoveKind::Movie;
    }

    protected function controller(MemberLoveInterface $loves, LibraryReadScopeProviderInterface $scopes, Security $security): MemberMovieLoveController
    {
        return new MemberMovieLoveController($loves, $scopes, $security);
    }
}
