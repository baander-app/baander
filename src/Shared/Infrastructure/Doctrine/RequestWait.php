<?php

declare(strict_types=1);

namespace App\Shared\Infrastructure\Doctrine;

use LogicException;
use Psr\Log\LoggerInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\HttpFoundation\RequestStack;
use Throwable;

/**
 * Called before a wait for anything but the database: another server, a process, a media worker, a pause. A
 * request of the web server gives its connection back then, because a web worker has few and the other
 * members need them. A transaction keeps its connection, and so does all work outside a request. Entities are
 * detached by it, so what a request has changed has to be saved before it waits; the tests refuse anything else.
 */
final readonly class RequestWait
{
    private const int CALLER_DEPTH = 25;
    private const string UNSAVED = 'A request waits with changed entities that nobody has saved, and they are lost.';

    public function __construct(
        private RequestStack $requests,
        private PooledDatabase $database,
        private LoggerInterface $logger,
        #[Autowire(param: 'app.request_wait.refuses_unsaved_changes')]
        private bool $refusesUnsavedChanges = false,
    ) {}

    public function begins(): void
    {
        if ($this->requests->getCurrentRequest() === null) {
            return;
        }
        if ($this->database->isInTransaction()) {
            $this->logger->debug('A request waits inside a transaction and keeps its database connection.', ['caller' => self::caller()]);

            return;
        }
        $this->reportUnsavedChanges();
        $this->database->release();
    }

    /** Never fails a request outside the tests, where it would only lose what is lost anyway. */
    private function reportUnsavedChanges(): void
    {
        if ($this->refusesUnsavedChanges) {
            if ($this->database->hasUnsavedChanges(computesAll: true)) {
                throw new LogicException(self::UNSAVED . ' ' . self::caller());
            }

            return;
        }
        try {
            if ($this->database->hasUnsavedChanges(computesAll: false)) {
                $this->logger->error(self::UNSAVED, ['caller' => self::caller()]);
            }
        } catch (Throwable $failure) {
            $this->logger->error('It is unknown whether a request waits with unsaved entities.', ['caller' => self::caller(), 'exception' => $failure]);
        }
    }

    /** The nearest caller that is no part of the shared infrastructure, where the sleepers and HTTP clients are. */
    private static function caller(): string
    {
        foreach (debug_backtrace(DEBUG_BACKTRACE_IGNORE_ARGS, self::CALLER_DEPTH) as $frame) {
            $class = $frame['class'] ?? '';
            if (str_starts_with($class, 'App\\') && !str_starts_with($class, 'App\\Shared\\Infrastructure\\')) {
                return $class . '::' . $frame['function'];
            }
        }

        return 'unknown';
    }
}
