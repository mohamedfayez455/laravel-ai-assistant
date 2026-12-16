<?php

declare(strict_types=1);

namespace MohamedFayez\AiAssistant\Confirmation;

/**
 * What the host's destructive Gate ability is asked about: `fn (User $u, DestructiveIntent $i) => $u->is_admin`. A
 * callback that takes only the user works as well. Read-only (PHP 8.0 has no readonly properties, so the values are
 * private and exposed through __get; writing throws): `tool`, `slug`, `model`, `param` and `key`. `key` is null when
 * the question is "may this user be offered this tool at all" (nothing was proposed yet), the path value of the record
 * otherwise.
 *
 * @property-read string $tool
 * @property-read string $slug
 * @property-read string $model
 * @property-read string $param
 * @property-read ?string $key
 */
final class DestructiveIntent
{
    private const FIELDS = ['tool', 'slug', 'model', 'param', 'key'];

    /** @var array<string, ?string> */
    private array $values;

    public function __construct(string $tool, string $slug, string $model, string $param, ?string $key)
    {
        $this->values = ['tool' => $tool, 'slug' => $slug, 'model' => $model, 'param' => $param, 'key' => $key];
    }

    public function __get(string $name): ?string
    {
        if (! in_array($name, self::FIELDS, true)) {
            throw new \LogicException('Unknown property '.$name);
        }

        return $this->values[$name];
    }

    public function __isset(string $name): bool
    {
        return isset($this->values[$name]);
    }

    public function __set(string $name, mixed $value): void
    {
        throw new \LogicException('DestructiveIntent is read-only.');
    }
}
