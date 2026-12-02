<?php

declare(strict_types=1);

namespace MohamedFayez\AiAssistant\Support;

/**
 * Precision/recall of discovered operations against a ground-truth set, measured
 * at the operation level by slug. Real counts only — never an invented success
 * rate. "missed" are false negatives (real operations not discovered); "extra"
 * are false positives (discovered but not in ground truth).
 */
final class OperationMetrics
{
    /**
     * @param  list<string>  $matched
     * @param  list<string>  $missed
     * @param  list<string>  $extra
     */
    public function __construct(
        public readonly float $precision,
        public readonly float $recall,
        public readonly array $matched,
        public readonly array $missed,
        public readonly array $extra,
    ) {}

    /**
     * @param  list<string>  $expectedSlugs
     * @param  list<string>  $discoveredSlugs
     */
    public static function compare(array $expectedSlugs, array $discoveredSlugs): self
    {
        $expected = array_values(array_unique($expectedSlugs));
        $discovered = array_values(array_unique($discoveredSlugs));

        $matched = array_values(array_intersect($expected, $discovered));
        $missed = array_values(array_diff($expected, $discovered));
        $extra = array_values(array_diff($discovered, $expected));

        $precision = $discovered === [] ? 0.0 : round(count($matched) / count($discovered), 4);
        $recall = $expected === [] ? 0.0 : round(count($matched) / count($expected), 4);

        return new self($precision, $recall, $matched, $missed, $extra);
    }

    public function f1(): float
    {
        if ($this->precision + $this->recall === 0.0) {
            return 0.0;
        }

        return round(2 * $this->precision * $this->recall / ($this->precision + $this->recall), 4);
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return [
            'precision' => $this->precision,
            'recall' => $this->recall,
            'f1' => $this->f1(),
            'matched' => $this->matched,
            'missed' => $this->missed,
            'extra' => $this->extra,
        ];
    }
}
