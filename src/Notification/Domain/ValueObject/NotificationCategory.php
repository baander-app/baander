<?php

declare(strict_types=1);

namespace App\Notification\Domain\ValueObject;

enum NotificationCategory: string
{
    case Security = 'security';
    case BackgroundJobs = 'background_jobs';
    case MediaChanges = 'media_changes';
    case AdminOperations = 'admin_operations';
    /** Invitations to parties and admissions after a request to join. */
    case Party = 'party';

    /**
     * Whether the channel delivers this category for a user with no stored preference for it: what
     * a new account is seeded with, what the preference list shows, and what delivery applies.
     */
    public function enabledByDefault(NotificationChannel $channel): bool
    {
        return match (true) {
            $channel === NotificationChannel::InApp,
            $this === self::Security && $channel === NotificationChannel::Email,
            $this === self::Party && $channel === NotificationChannel::Push => true,
            default => false,
        };
    }

    public function headerColor(): string
    {
        return match ($this) {
            self::Security => '#1a1a2e',
            self::BackgroundJobs => '#16213e',
            self::MediaChanges => '#0f3460',
            self::AdminOperations => '#1a2744',
            self::Party => '#2a1b3d',
        };
    }

    /**
     * The notification-domain message key of the email header, which takes the `appName` parameter.
     */
    public function headerTitle(): string
    {
        return match ($this) {
            self::Security => 'email.header.security',
            self::BackgroundJobs,
            self::MediaChanges,
            self::AdminOperations,
            self::Party => 'email.header.default',
        };
    }
}
