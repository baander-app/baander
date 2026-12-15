<?php

declare(strict_types=1);

namespace Baander\DevQualification\Fixtures\Worker;

use Baander\Configuration\Suites\EntryPoint;

/** The two-command drill's browser checkpoint hook and the arguments each call passes it. */
final readonly class BrowserHook
{
    /** @var non-empty-list<string> */
    private array $command;

    public function __construct(EntryPoint $hook, string $root)
    {
        $this->command = $hook->argv($root);
    }

    /**
     * The browser joins the drill network and reaches the web through its own loopback at the
     * application origin, so its Origin header matches the websocket and CORS policies the same
     * way the drill's in-container clients do, and the web's network alias keeps that path valid
     * when the web container is replaced.
     *
     * @return non-empty-list<string>
     */
    public function phase(string $phase, string $artifacts, string $runId): array
    {
        return [...$this->command, $phase, $artifacts, OperatorProvisioning::WEB_ORIGIN, $runId, 'web:9501'];
    }

    /**
     * Removes a browser container the drill recorded and keeps its evidence.
     *
     * @return non-empty-list<string>
     */
    public function cleanup(string $artifacts, string $base): array
    {
        return [...$this->command, 'cleanup', $artifacts, $base];
    }
}
