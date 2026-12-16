<?php

declare(strict_types=1);

namespace MohamedFayez\AiAssistant\Review;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;

/**
 * Lock B of ADR 0015 §2: the soft-delete proof, checked by reflection in the host process against the classes that are
 * actually loaded. Cheap and stateless (nothing is cached). `ReflectionMethod::getFileName()` returns the trait's file
 * for a trait method, so a vendor trait the static walk could not read is checked here too.
 * Autoloading a model class runs no host logic; nothing is instantiated and no query is run.
 */
final class SoftDeleteProbe
{
    public function __construct(private ?string $basePath = null) {}

    /**
     * Why $model cannot be soft-deleted, or null when every check passes.
     */
    public function refusal(string $model): ?string
    {
        $model = ltrim($model, '\\');

        try {
            if (! class_exists($model) || ! is_subclass_of($model, Model::class)) {
                return 'soft-delete probe: '.$model.' is not loadable as an Eloquent model';
            }

            if (! in_array(SoftDeletes::class, class_uses_recursive($model), true)) {
                return 'soft-delete probe: '.$model.' does not use Illuminate\\Database\\Eloquent\\SoftDeletes at runtime';
            }

            $checks = [
                ['delete', Model::class],
                ['performDeleteOnModel', SoftDeletes::class],
                ['runSoftDelete', SoftDeletes::class],
            ];

            foreach ($checks as [$method, $owner]) {
                $file = (new \ReflectionMethod($model, $method))->getFileName();
                $expected = (new \ReflectionMethod($owner, $method))->getFileName();

                if ($file === false || $expected === false || $file !== $expected) {
                    return 'soft-delete probe: '.$model.'::'.$method.'() is overridden ('.$this->relative($file === false ? 'internal' : $file).')';
                }
            }

            if (((new \ReflectionClass($model))->getDefaultProperties()['forceDeleting'] ?? null) !== false) {
                return 'soft-delete probe: '.$model.' forces hard deletes ($forceDeleting)';
            }
        } catch (\Throwable $e) {
            // Fail closed: whatever cannot be inspected is not proven.
            return 'soft-delete probe: '.$model.' could not be inspected ('.get_class($e).')';
        }

        return null;
    }

    /**
     * Whether $subclass deletes exactly like $base: delete(), performDeleteOnModel() and runSoftDelete() resolve to the
     * same files. Fail closed: anything that cannot be inspected is not the same.
     */
    public function sameDeletion(string $subclass, string $base): bool
    {
        try {
            foreach (['delete', 'performDeleteOnModel', 'runSoftDelete'] as $method) {
                $file = (new \ReflectionMethod($subclass, $method))->getFileName();

                if ($file === false || $file !== (new \ReflectionMethod($base, $method))->getFileName()) {
                    return false;
                }
            }
        } catch (\Throwable) {
            return false;
        }

        return true;
    }

    private function relative(string $file): string
    {
        $base = $this->basePath !== null && $this->basePath !== '' ? rtrim($this->basePath, '/').'/' : null;

        if ($base !== null && str_starts_with($file, $base)) {
            return substr($file, strlen($base));
        }

        return basename($file);
    }
}
