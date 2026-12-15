<?php

declare(strict_types=1);

namespace Baander\DevQualification\Acceptance;

use Baander\Configuration\Suites\SuiteFile;
use Baander\DevEnvironment\Host\HostSetup;
use Baander\DevEnvironment\Host\ProcessEnvironment;
use Baander\DevEnvironment\State\InstanceStateStore;
use Baander\Process\Execution\EngineExecutor;
use Baander\Process\Execution\ExecutionContext;
use Baander\Process\Execution\ProcessSpec;
use Closure;
use Throwable;

/**
 * The read-only host check of the development workflow: NetworkManager owns DNS, port 443 is
 * free, mkcert and the user systemd manager answer, and both development names resolve only to
 * 127.0.0.1. Any failure, the PHP requirements included, exits with EX_CONFIG.
 */
final class HostCheck
{
    public const int BLOCKED = 78;
    private const array NAMES = ['baander.test', 'host-check.baander.test'];

    /** @param Closure():void $requirements checks the host PHP before anything else runs */
    public static function main(Closure $requirements): int
    {
        $temporary = null;
        $executor = null;
        try {
            $requirements();
            $temporary = Support::temporary('baander-host-check-');
            $executor = new EngineExecutor(ExecutionContext::bounded(SuiteFile::load()->seconds('dev-environment-host'), ProcessEnvironment::clean()));
            new HostSetup(new InstanceStateStore($temporary), $executor)->inspect();
            $executor->run(new ProcessSpec(['systemctl', '--user', 'show-environment'], processGroup: true));
            foreach (self::NAMES as $name) {
                Support::check(self::resolved($name) === ['127.0.0.1'], $name . ' must resolve only to loopback for this development workflow.');
            }
            echo "PASS: host DNS ownership, wildcard loopback resolution, port availability, mkcert and user systemd prerequisites\n";
            echo "This read-only check does not establish application readiness or certificate trust.\n";
            return 0;
        } catch (Throwable $error) {
            fwrite(STDERR, 'HOST PREREQUISITE BLOCKED: ' . $error->getMessage() . "\n");
            return self::BLOCKED;
        } finally {
            $executor?->close();
            if ($temporary !== null) {
                Support::removeTree($temporary);
            }
        }
    }

    /**
     * The distinct addresses the resolver gives a name for TCP port 443.
     *
     * @return list<string>
     */
    private static function resolved(string $name): array
    {
        $addresses = socket_addrinfo_lookup($name, '443', ['ai_socktype' => SOCK_STREAM]);
        Support::check($addresses !== false, $name . ' must resolve only to loopback for this development workflow.');
        $resolved = [];
        foreach ($addresses as $address) {
            $info = socket_addrinfo_explain($address);
            $resolved[] = $info['ai_addr']['sin_addr'] ?? $info['ai_addr']['sin6_addr'] ?? '';
        }
        return $resolved |> array_unique(...) |> array_values(...);
    }
}
