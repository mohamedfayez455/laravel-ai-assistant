<?php

declare(strict_types=1);

namespace MohamedFayez\AiAssistant\Tools;

/**
 * A tool the package itself handles in-process (not a business operation): not in the manifest and
 * never executed through the gateway. The model sees only name, description and input schema.
 */
final class BuiltinTool
{
    /**
     * @param  array<string, mixed>  $inputSchema  JSON Schema (object, additionalProperties false).
     */
    public function __construct(
        public string $name,
        public string $description,
        public array $inputSchema,
    ) {}

    /**
     * @return array{name: string, description: string, input_schema: array<string, mixed>}
     */
    public function toArray(): array
    {
        return ['name' => $this->name, 'description' => $this->description, 'input_schema' => $this->inputSchema];
    }
}
