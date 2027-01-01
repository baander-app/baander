<?php

declare(strict_types=1);

namespace App\Shared\Application\LiveUpdates;

use OpenApi\Spec as OA;

#[OA\Schema(
    type: 'string',
    enum: [LiveFamily::class],
    component: 'LiveFamily',
)]
enum LiveFamily: string
{
    case Catalog = 'catalog';
    case Activity = 'activity';
    /** Bookmarks and highlights in magazines, comics and books. */
    case Marks = 'marks';
    case Playlists = 'playlists';
    case Libraries = 'libraries';
    case Notifications = 'notifications';
    case Account = 'account';
    case Preferences = 'preferences';
    case Devices = 'devices';
    case Downloads = 'downloads';
    case Sessions = 'sessions';
    case Radio = 'radio';
    case Lyrics = 'lyrics';
    case Recommendations = 'recommendations';
    case AdminUsers = 'admin-users';
    case AdminSettings = 'admin-settings';
    case AdminJobs = 'admin-jobs';
    case AdminRuntime = 'admin-runtime';
    case AdminAlerts = 'admin-alerts';
    case AdminSecurity = 'admin-security';
    case AdminMetadata = 'admin-metadata';
    case AdminMedia = 'admin-media';
    case DeploymentDefinitions = 'deployment-definitions';

    /** Only administrators receive this family, and only on a first-party connection. */
    public function isAdministration(): bool
    {
        return str_starts_with($this->value, 'admin-') || $this === self::DeploymentDefinitions;
    }
}
