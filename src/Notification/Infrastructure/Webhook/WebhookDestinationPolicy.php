<?php

declare(strict_types=1);

namespace App\Notification\Infrastructure\Webhook;

use App\Notification\Application\Exception\WebhookDestinationUncheckedException;
use App\Notification\Application\Port\WebhookDestinationPortInterface;
use App\Shared\Infrastructure\Http\DnsLookupUnavailable;
use Baander\HttpClient\AddressClassifier;
use Symfony\Component\HttpFoundation\IpUtils;

final class WebhookDestinationPolicy implements WebhookDestinationPortInterface
{
    private const float DNS_SECONDS = 10.0;
    private const array LAN_RANGES = ['10.0.0.0/8', '172.16.0.0/12', '192.168.0.0/16', 'fc00::/7'];

    /**
     * @param list<string> $lanAllowlist IP addresses or CIDRs, configured by the operator
     * @param ?\Closure(string, float): list<string> $dnsResolver DNS lookup only, until the deadline in seconds of
     *                                                            hrtime(); every result is validated below.
     *                                                            Without one no name resolves.
     */
    public function __construct(
        private readonly array $lanAllowlist = [],
        private readonly ?\Closure $dnsResolver = null,
    ) {
    }

    public function resolve(string $url): ?array
    {
        if (filter_var($url, FILTER_VALIDATE_URL) === false) {
            return null;
        }
        $parsed = parse_url($url);
        if ($parsed === false || !in_array(strtolower($parsed['scheme'] ?? ''), ['http', 'https'], true) ||
            isset($parsed['user']) || isset($parsed['pass']) || isset($parsed['fragment'])) {
            return null;
        }
        $host = trim($parsed['host'] ?? '', '[]');
        if ($host === '') {
            return null;
        }
        $ips = $this->resolveHost($host);
        if ($ips === [] || !array_all($ips, $this->admits(...))) {
            return null;
        }

        return ['host' => $host, 'ips' => $ips];
    }

    /** An IPv6 address that carries an IPv4 address is judged, and allowlisted, by that IPv4 address. */
    private function admits(string $ip): bool
    {
        $destinations = AddressClassifier::destinations($ip);

        return $destinations !== [] && array_all($destinations, $this->admitsDestination(...));
    }

    /** The allowlist opens only LAN ranges, never loopback, link-local, or metadata endpoints. */
    private function admitsDestination(string $address): bool
    {
        return AddressClassifier::isPublic($address) || (
            IpUtils::checkIp($address, self::LAN_RANGES) &&
            IpUtils::checkIp($address, array_filter($this->lanAllowlist) |> array_values(...))
        );
    }

    /** @return list<string> */
    private function resolveHost(string $host): array
    {
        if (filter_var($host, FILTER_VALIDATE_IP) !== false) {
            return [$host];
        }
        try {
            $ips = $this->dnsResolver === null ? [] : ($this->dnsResolver)($host, hrtime(true) / 1e9 + self::DNS_SECONDS);
        } catch (DnsLookupUnavailable $unavailable) {
            throw new WebhookDestinationUncheckedException('The webhook destination could not be looked up.', previous: $unavailable);
        } catch (\RuntimeException) {
            return [];
        }

        return array_unique($ips) |> array_values(...);
    }
}
