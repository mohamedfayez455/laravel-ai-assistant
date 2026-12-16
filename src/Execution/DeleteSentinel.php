<?php

declare(strict_types=1);

namespace MohamedFayez\AiAssistant\Execution;

use Illuminate\Contracts\Events\Dispatcher;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Database\Events\QueryExecuted;
use MohamedFayez\AiAssistant\Dynamic\Recording\QueryClassifier;
use MohamedFayez\AiAssistant\Execution\Exceptions\HardDeleteBlocked;
use MohamedFayez\AiAssistant\Review\SoftDeleteProbe;

/**
 * Guards ONE confirmed deletion while it is dispatched (ADR 0015 §5). It is armed for the duration of a destructive
 * dispatch only (try/finally in the strategy, so it is Octane-safe) and acts ONLY while armed:
 *
 *  1. `eloquent.deleting`: the model is not soft-deleting, is being force-deleted, is a subclass of the signed class that
 *     overrides how it deletes, or is the signed class deleted a second time, so it throws HardDeleteBlocked BEFORE any
 *     SQL for that model. Other soft-deleting models (cascades) are allowed and counted.
 *  2. `QueryExecuted`: a SQL DELETE on a table that is not ignored is DETECTED after the fact. It cannot be undone (there
 *     is no package transaction); SQL-level blocking would need `DB::beforeExecuting()`.
 *
 * Listener lifecycle: the dispatcher cannot remove ONE listener, only every listener under a key (`forget()`), which
 * would also remove a host's own listener under the same key. So nothing is ever forgotten: the first time it is armed on
 * a dispatcher instance, the sentinel installs one listener per event under a package-unique wildcard (`**` is matched
 * like `*`, but no host uses it) and leaves it installed; while disarmed those listeners return at once. Installs that
 * never run a destructive tool register nothing. Instance state only (a container singleton, no static state).
 */
final class DeleteSentinel
{
    private const DELETING = 'eloquent.deleting:**';

    private const QUERY = 'Illuminate\\Database\\Events\\QueryExecuted**';

    /** Held strongly on purpose: a WeakReference here crashes PHP 8.0's cycle collector on app teardown. */
    private ?Dispatcher $installedOn = null;

    private bool $armed = false;

    private ?string $signedModel = null;

    /** @var list<string> */
    private array $ignoreTables = [];

    private int $signedDeletes = 0;

    /** @var array<string, int> */
    private array $cascaded = [];

    /** @var ?array{violation: string, table: ?string, model: ?string, blocked: bool} */
    private ?array $violation = null;

    /**
     * @param  \Closure(): Dispatcher  $events  The application's event dispatcher, resolved when armed.
     */
    public function __construct(private \Closure $events, private ?QueryClassifier $classifier = null) {}

    /**
     * @param  list<string>  $ignoreTables  Tables whose DELETE never counts (sessions, cache, jobs...).
     */
    public function arm(string $signedModel, array $ignoreTables): void
    {
        $this->reset();
        $this->armed = true;
        $this->signedModel = ltrim($signedModel, '\\');
        $this->ignoreTables = array_values(array_map('strtolower', $ignoreTables));

        $this->install(($this->events)());
    }

    private function install(Dispatcher $events): void
    {
        if ($this->installedOn === $events) {
            return;
        }

        $events->listen(self::DELETING, function (string $event, array $payload): void {
            $this->onDeleting($payload[0] ?? null);
        });
        $events->listen(self::QUERY, function (string $event, array $payload): void {
            $this->onQuery($payload[0] ?? null);
        });

        $this->installedOn = $events;
    }

    /**
     * Disarms (the installed listeners become no-ops) and returns what the dispatch showed.
     *
     * @return array{violation: ?array{violation: string, table: ?string, model: ?string, blocked: bool}, cascaded: array<string, int>}
     */
    public function disarm(): array
    {
        $state = ['violation' => $this->violation, 'cascaded' => $this->cascaded];

        $this->reset();

        return $state;
    }

    public function armed(): bool
    {
        return $this->armed;
    }

    private function reset(): void
    {
        $this->armed = false;
        $this->signedModel = null;
        $this->ignoreTables = [];
        $this->signedDeletes = 0;
        $this->cascaded = [];
        $this->violation = null;
    }

    /**
     * @throws HardDeleteBlocked
     */
    private function onDeleting(mixed $model): void
    {
        if (! $this->armed || ! $model instanceof Model) {
            return;
        }

        $class = get_class($model);

        if (! in_array(SoftDeletes::class, class_uses_recursive($model), true)) {
            $this->block('non_soft_model', $class);
        }

        if (method_exists($model, 'isForceDeleting') && $model->isForceDeleting()) {
            $this->block('force_delete', $class);
        }

        if ($this->signedModel !== null && $model instanceof $this->signedModel) {
            // Route binding may hand back a subclass of the signed model: it must delete exactly like the signed class.
            if ($class !== $this->signedModel && ! (new SoftDeleteProbe)->sameDeletion($class, $this->signedModel)) {
                $this->block('subclass_override', $class);
            }

            if (++$this->signedDeletes > 1) {
                $this->block('second_delete', $class);
            }

            return;
        }

        $this->cascaded[$class] = ($this->cascaded[$class] ?? 0) + 1;
    }

    private function onQuery(mixed $query): void
    {
        if (! $this->armed || ! $query instanceof QueryExecuted) {
            return;
        }

        $classifier = $this->classifier ?? new QueryClassifier;

        if ($classifier->verb($query->sql) !== QueryClassifier::DELETE) {
            return;
        }

        $tables = array_map('strtolower', $classifier->tables($query->sql));
        $real = array_values(array_diff($tables, $this->ignoreTables));

        // A DELETE whose table cannot be read is not ignorable (fail closed).
        if ($tables !== [] && $real === []) {
            return;
        }

        $this->violation ??= ['violation' => 'sql_delete', 'table' => $real[0] ?? null, 'model' => null, 'blocked' => false];
    }

    /**
     * @throws HardDeleteBlocked
     */
    private function block(string $violation, string $model): void
    {
        $this->violation ??= ['violation' => $violation, 'table' => null, 'model' => $model, 'blocked' => true];

        throw new HardDeleteBlocked($violation, $model);
    }
}
