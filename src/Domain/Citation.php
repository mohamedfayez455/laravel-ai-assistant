<?php

declare(strict_types=1);

namespace MohamedFayez\AiAssistant\Domain;

/**
 * A pointer to the exact place in the host codebase that an inference is
 * grounded in. Every non-Unknown evidence item should carry at least one.
 */
final class Citation
{
    /**
     * @param  string  $file  Project-relative file path.
     * @param  string|null  $class  Fully-qualified class name, when applicable.
     * @param  string|null  $method  Method/function name, when applicable.
     * @param  int|null  $lineStart  1-based start line, when available.
     * @param  int|null  $lineEnd  1-based end line, when available.
     */
    public function __construct(
        public readonly string $file,
        public readonly ?string $class = null,
        public readonly ?string $method = null,
        public readonly ?int $lineStart = null,
        public readonly ?int $lineEnd = null,
    ) {}

    public function label(): string
    {
        $label = $this->file;

        if ($this->method !== null) {
            $label .= '::'.$this->method.'()';
        }

        if ($this->lineStart !== null) {
            $label .= $this->lineEnd !== null && $this->lineEnd !== $this->lineStart
                ? ' L'.$this->lineStart.'-'.$this->lineEnd
                : ' L'.$this->lineStart;
        }

        return $label;
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return [
            'file' => $this->file,
            'class' => $this->class,
            'method' => $this->method,
            'line_start' => $this->lineStart,
            'line_end' => $this->lineEnd,
        ];
    }
}
