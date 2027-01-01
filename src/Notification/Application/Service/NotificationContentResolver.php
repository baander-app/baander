<?php

declare(strict_types=1);

namespace App\Notification\Application\Service;

use App\Notification\Application\DTO\TranslatableParameter;
use App\Notification\Domain\ValueObject\NotificationCategory;

final class NotificationContentResolver
{
    /**
     * Resolves translation keys and parameters from event data. A value the
     * event lacks becomes a TranslatableParameter, so each reader gets it in
     * their own language.
     *
     * @param array<string, mixed> $payload The event's toPayload() output
     * @return array{
     *     titleKey: string,
     *     bodyKey: string,
     *     parameters: array{title: array<string, mixed>, body: array<string, mixed>},
     * }
     */
    public function resolve(NotificationCategory $category, string $eventName, array $payload): array
    {
        return match ($eventName) {
            // Security
            'user.password_changed' => [
                'titleKey' => 'user.password_changed.title',
                'bodyKey' => 'user.password_changed.body',
                'parameters' => ['title' => [], 'body' => []],
            ],
            'user.passkey_registered' => [
                'titleKey' => 'user.passkey_registered.title',
                'bodyKey' => 'user.passkey_registered.body',
                'parameters' => [
                    'title' => [],
                    'body' => ['name' => $payload['name'] ?? new TranslatableParameter('parameter.unknown_passkey_name')],
                ],
            ],
            'user.passkey_deleted' => [
                'titleKey' => 'user.passkey_deleted.title',
                'bodyKey' => 'user.passkey_deleted.body',
                'parameters' => ['title' => [], 'body' => []],
            ],
            'token.revoked' => [
                'titleKey' => 'token.revoked.title',
                'bodyKey' => 'token.revoked.body',
                'parameters' => [
                    'title' => [],
                    'body' => ['tokenType' => $payload['token_type'] ?? new TranslatableParameter('parameter.unknown_token_type')],
                ],
            ],
            'device_code.approved' => [
                'titleKey' => 'device_code.approved.title',
                'bodyKey' => 'device_code.approved.body',
                'parameters' => ['title' => [], 'body' => []],
            ],
            'user.registered' => [
                'titleKey' => 'user.registered.title',
                'bodyKey' => 'user.registered.body',
                'parameters' => [
                    'title' => [],
                    'body' => ['name' => $payload['name'] ?? new TranslatableParameter('parameter.unknown_user_name')],
                ],
            ],

            // Background Jobs
            'library.scan_completed' => [
                'titleKey' => 'library.scan_completed.title',
                // A scan of a library that the server keeps asks for new episodes, and counts no files.
                'bodyKey' => ($payload['kept'] ?? false) ? 'library.scan_completed.kept_body' : 'library.scan_completed.body',
                'parameters' => [
                    'title' => [],
                    'body' => [
                        'filesDiscovered' => $payload['files_discovered'] ?? 0,
                        'filesProcessed' => $payload['files_processed'] ?? 0,
                        'pdfFilesLeftOut' => $payload['pdf_files_left_out'] ?? 0,
                    ],
                ],
            ],

            // Media Changes
            'album.created' => [
                'titleKey' => 'album.created.title',
                'bodyKey' => 'album.created.body',
                'parameters' => ['title' => [], 'body' => []],
            ],

            // Party: an invitation by name, or the admission of a request to join
            'party.invited' => self::partyInvitation($payload),

            'podcast.new_episodes' => [
                'titleKey' => 'podcast.new_episodes.title',
                'bodyKey' => 'podcast.new_episodes.body',
                'parameters' => [
                    'title' => ['show' => $payload['show_title']],
                    'body' => ['episode' => $payload['episode_title'], 'count' => $payload['count']],
                ],
            ],

            default => [
                'titleKey' => "{$eventName}.title",
                'bodyKey' => "{$eventName}.body",
                'parameters' => ['title' => [], 'body' => []],
            ],
        };
    }

    /**
     * @param array<string, mixed> $payload
     *
     * @return array{titleKey: string, bodyKey: string, parameters: array{title: array<string, mixed>, body: array<string, mixed>}}
     */
    private static function partyInvitation(array $payload): array
    {
        $key = ($payload['admitted'] ?? false) === true ? 'party.admitted' : 'party.invited';
        $parameters = [
            'host' => $payload['host_name'] ?? new TranslatableParameter('parameter.unknown_host_name'),
            'kind' => $payload['kind'] ?? 'watch_party',
        ];

        return [
            'titleKey' => $key . '.title',
            'bodyKey' => $key . '.body',
            'parameters' => ['title' => $parameters, 'body' => $parameters],
        ];
    }
}
