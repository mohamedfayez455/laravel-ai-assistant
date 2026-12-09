<?php

declare(strict_types=1);

namespace MohamedFayez\AiAssistant\Discovery\Analyzers;

use MohamedFayez\AiAssistant\Analysis\CodebaseIndex;
use MohamedFayez\AiAssistant\Analysis\Parser\ParsedClass;
use MohamedFayez\AiAssistant\Discovery\AdapterConfig;

/**
 * Types for properties the source leaves untyped, taken from `discovery.property_types` (explicit) and
 * `discovery.property_type_resolvers` (a class constant mapped to a class). Config is read as data; nothing is
 * executed. Only classes that exist in the index are returned, so a wrong mapping can only lose a delegation,
 * never invent one.
 */
final class AdapterPropertyTypes
{
    /**
     * @param  array<string, string>  $nativeTypes  Types already known from declarations.
     * @return array<string, string> property name => FQCN (adapter-provided only)
     */
    public static function resolve(ParsedClass $class, AdapterConfig $config, CodebaseIndex $index, array $nativeTypes): array
    {
        $out = [];

        // Resolvers fill only properties that have no declared class type.
        foreach ($config->propertyTypeResolvers as $rule) {
            if (isset($nativeTypes[$rule['property']])) {
                continue;
            }

            $value = $index->constantString($class->fqcn, $rule['constant']);

            if ($value === null || $value === '') {
                continue;
            }

            $split = AdapterConfig::splitMap($rule['map']);
            $target = $split === null
                ? ltrim($value, '\\')
                : ($index->configMap($split[0], $split[1])[$value] ?? null);

            if ($target !== null && $index->has($target)) {
                $out[$rule['property']] = ltrim($target, '\\');
            }
        }

        // Explicit types win over everything: '*' first, then ancestors, the concrete class last.
        if ($config->propertyTypes !== []) {
            $names = array_reverse(array_map(static fn (ParsedClass $c): string => $c->fqcn, $index->lineage($class->fqcn) ?: [$class]));

            foreach (['*', ...$names] as $key) {
                foreach ($config->propertyTypes[$key] ?? [] as $property => $type) {
                    $out[$property] = $type;
                }
            }
        }

        return $out;
    }
}
