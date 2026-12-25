<?php

declare(strict_types=1);

namespace App\Auth\Infrastructure\Doctrine;

use App\Shared\Infrastructure\Doctrine\EventListener\ForeignKeyDeclaration;
use App\Shared\Infrastructure\Doctrine\EventListener\ForeignKeyDeclarationProviderInterface;

/** Constraints on owners mapped as a scalar user ID. */
final class AuthForeignKeys implements ForeignKeyDeclarationProviderInterface
{
    public function foreignKeys(): iterable
    {
        yield new ForeignKeyDeclaration('fk_oauth_clients_user_id', 'oauth_clients', 'user_id', 'users', 'id', 'CASCADE');
        yield new ForeignKeyDeclaration('fk_app_keys_user_id', 'app_keys', 'user_id', 'users', 'id', 'CASCADE');
        yield new ForeignKeyDeclaration('fk_subsonic_credentials_user_id', 'subsonic_credentials', 'user_id', 'users', 'id', 'CASCADE');
    }
}
