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

    /** New episodes of the shows that the member chose. */
    case Podcasts = 'podcasts';

    /**
     * Whether the channel delivers this category for a user with no stored preference for it: what
     * a new account is seeded with, what the preference list shows, and what delivery applies.
     */
    public function enabledByDefault(NotificationChannel $channel): bool
    {
        return match (true) {
            $channel === NotificationChannel::InApp,
            $this === self::Security && $channel === NotificationChannel::Email,
            in_array($this, [self::Party, self::Podcasts], true) && $channel === NotificationChannel::Push => true,
            default => false,
        };
    }

    /**
     * Whether a user's choice for the channel changes anything: security and administration are always in the app,
     * nothing raises new albums yet, and webhooks belong to the server.
     */
    public function isOffered(NotificationChannel $channel): bool
    {
        return match ($this) {
            self::AdminOperations, self::MediaChanges => false,
            self::Security => in_array($channel, [NotificationChannel::Email, NotificationChannel::Push], true),
            default => $channel !== NotificationChannel::Webhook,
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
            self::Podcasts => '#3d2a1b',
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
            self::Party,
            self::Podcasts => 'email.header.default',
        };
    }
}
