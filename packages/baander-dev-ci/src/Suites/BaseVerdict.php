<?php

declare(strict_types=1);

namespace Baander\DevCi\Suites;

/** The green base the finder chose, or why it found none, with the runs it passed over. */
final readonly class BaseVerdict
{
    /** @param list<string> $passedOver */
    private function __construct(public ?CiRun $run, public string $reason, public array $passedOver) {}

    /** @param list<string> $passedOver */
    public static function found(CiRun $run, array $passedOver): self
    {
        return new self($run, $run->describe(), $passedOver);
    }

    /** @param list<string> $passedOver */
    public static function none(string $reason, array $passedOver): self
    {
        return new self(null, $reason, $passedOver);
    }
}
