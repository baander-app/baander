<?php

declare(strict_types=1);

namespace App\QoL\Domain\Port;

/**
 * Read access to the transcode quality ladder as primitives.
 *
 * QoL publishes this contract for StreamGovernor; Transcode Infrastructure
 * implements it over its own ladder, so QoL never imports Transcode types.
 */
interface QualityLadderPortInterface
{
    /**
     * Names of the tiers the deployment's encoder can produce, shortest frame first.
     *
     * @return list<string>
     */
    public function defaultTierNames(): array;

    /**
     * The tiers of defaultTierNames() as primitives, shortest frame first.
     *
     * @return list<array{name: string, videoBitrate: int}>
     */
    public function defaultTiers(): array;
}
