<?php

declare(strict_types=1);

namespace App\Auth\Infrastructure\Mail;

use App\Auth\Application\Port\PasswordResetDeliveryInterface;
use App\Auth\Domain\Model\User;
use App\Shared\Domain\Model\Email;
use App\Shared\Domain\Model\Uuid;

/**
 * Emails the password reset link, APP_URL/reset-password#token=…, after the response has
 * been sent (AfterResponseMailer). The fragment keeps the token out of access logs and
 * Referer headers.
 */
final readonly class MailerPasswordResetDelivery implements PasswordResetDeliveryInterface
{
    public function __construct(
        private AfterResponseMailer $mailer,
        private string $appUrl,
    ) {
    }

    public function deliver(User $user, string $token, \DateTimeImmutable $expiresAt): void
    {
        $address = $user->getEmail() ?? throw new \LogicException('A password reset goes to an account found by its address.');
        $this->send($user->getId(), $address, $user->getName(), $token, $expiresAt);
    }

    public function rehearse(Email $address, \DateTimeImmutable $expiresAt): void
    {
        $this->send(Uuid::generate(), $address->toString(), 'Nobody', bin2hex(random_bytes(32)), $expiresAt, isRehearsal: true);
    }

    private function send(Uuid $userId, string $address, string $name, string $token, \DateTimeImmutable $expiresAt, bool $isRehearsal = false): void
    {
        $this->mailer->send(new CredentialEmail(
            userId: $userId->toString(),
            address: $address,
            name: $name,
            template: 'email/auth/password_reset',
            subjectKey: 'password_reset_email.subject',
            context: [
                'link' => sprintf('%s/reset-password#token=%s', rtrim($this->appUrl, '/'), rawurlencode($token)),
                'validMinutes' => max(1, (int) ceil(($expiresAt->getTimestamp() - time()) / 60)),
            ],
            failureMessage: 'Password reset email could not be sent.',
            logChannel: 'auth.password_reset',
            isRehearsal: $isRehearsal,
        ));
    }
}
