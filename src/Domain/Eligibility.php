<?php

declare(strict_types=1);

namespace MohamedFayez\AiAssistant\Domain;

/**
 * Whether an operation would be eligible to be exposed later as a read or write
 * tool. The MVP exposes nothing; this is advisory output of the analysis so a
 * human can see WHY something is or isn't a safe candidate.
 */
final class Eligibility
{
    /**
     * @param  list<string>  $readReasons
     * @param  list<string>  $writeReasons
     */
    public function __construct(
        public readonly bool $readOk,
        public readonly bool $writeOk,
        public readonly array $readReasons = [],
        public readonly array $writeReasons = [],
    ) {}

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return [
            'read_ok' => $this->readOk,
            'write_ok' => $this->writeOk,
            'read_reasons' => $this->readReasons,
            'write_reasons' => $this->writeReasons,
        ];
    }
}
