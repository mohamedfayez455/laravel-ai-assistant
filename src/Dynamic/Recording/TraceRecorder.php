<?php

declare(strict_types=1);

namespace MohamedFayez\AiAssistant\Dynamic\Recording;

use Illuminate\Auth\Access\Response;
use Illuminate\Contracts\Auth\Access\Gate as GateContract;
use Illuminate\Contracts\Foundation\Application;
use Illuminate\Contracts\Mail\Mailable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Foundation\Http\Events\RequestHandled;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Http\Request;
use Illuminate\Routing\Events\RouteMatched;
use Illuminate\Routing\Route;
use MohamedFayez\AiAssistant\Dynamic\TraceFormat;
use MohamedFayez\AiAssistant\Dynamic\TraceWriter;
use MohamedFayez\AiAssistant\Execution\ExecutionScope;

/**
 * Passive listeners registered on ONE application (every Laravel test creates a new
 * one, so nothing is shared between tests). It only listens: no listener returns a
 * value, mutates the request or runs a query; Gate::after always returns null. Every
 * handler is guarded, and the first failure disables recording for this recorder.
 */
final class TraceRecorder
{
    /** Event classes under these namespaces are framework noise, not business side effects. */
    private const IGNORED_EVENT_PREFIXES = ['Illuminate\\', 'Laravel\\', 'MohamedFayez\\'];

    /** Service accessor => short class name of its fake. */
    private const FAKES = [
        'events' => 'EventFake',
        'Illuminate\\Contracts\\Bus\\Dispatcher' => 'BusFake',
        'mail.manager' => 'MailFake',
        'mailer' => 'MailFake',
        'Illuminate\\Notifications\\ChannelManager' => 'NotificationFake',
        'queue' => 'QueueFake',
    ];

    private Application $app;

    private RecordingGuard $guard;

    private TraceWriter $writer;

    private QueryClassifier $classifier;

    private OwnershipProbe $probe;

    private TestLocator $locator;

    /** @var list<string> */
    private array $ownerColumns;

    /** @var list<array{request: Request, buffer: ObservationBuffer}> */
    private array $stack = [];

    private bool $disabled = false;

    /** @var array<string, bool> */
    private array $connectionOk = [];

    /** @var array<string, string|null> */
    private array $fileHashes = [];

    /**
     * @param  list<string>  $ownerColumns
     */
    public function __construct(
        Application $app,
        RecordingGuard $guard,
        TraceWriter $writer,
        array $ownerColumns,
        ?QueryClassifier $classifier = null,
        ?OwnershipProbe $probe = null,
        ?TestLocator $locator = null,
    ) {
        $this->app = $app;
        $this->guard = $guard;
        $this->writer = $writer;
        $this->ownerColumns = $ownerColumns;
        $this->classifier = $classifier ?? new QueryClassifier;
        $this->probe = $probe ?? new OwnershipProbe;
        $this->locator = $locator ?? new TestLocator;
    }

    public function isDisabled(): bool
    {
        return $this->disabled;
    }

    public function register(): void
    {
        $events = $this->app->make('events');

        $events->listen(RouteMatched::class, function ($event): void {
            $this->guarded(fn () => $this->onRouteMatched($event));
        });
        $events->listen(RequestHandled::class, function ($event): void {
            $this->guarded(fn () => $this->onRequestHandled($event));
        });
        $events->listen(QueryExecuted::class, function ($event): void {
            $this->guarded(fn () => $this->onQuery($event));
        });
        $events->listen('*', function ($name, $payload = []): void {
            $this->guarded(fn () => $this->onAnyEvent($name, $payload));
        });

        foreach ([
            'Illuminate\\Queue\\Events\\JobQueued' => 'job',
            'Illuminate\\Queue\\Events\\JobProcessing' => 'processing',
            'Illuminate\\Mail\\Events\\MessageSending' => 'mail',
            'Illuminate\\Notifications\\Events\\NotificationSending' => 'notification',
        ] as $class => $kind) {
            if (class_exists($class)) {
                $events->listen($class, function ($event) use ($kind): void {
                    $this->guarded(fn () => $this->onSideEffect($kind, $event));
                });
            }
        }

        // Closes buffers left open when Event::fake() swallowed RequestHandled.
        $this->app->terminating(function (): void {
            $this->guarded(fn () => $this->closeAll());
        });

        // A null after-result never changes a decision. The user parameter is untyped so
        // the callback can never raise a TypeError inside the host's authorization.
        $this->app->make(GateContract::class)->after(function ($user = null, $ability = null, $result = null, $arguments = []) {
            $this->guarded(fn () => $this->onGate($ability, $result, $arguments));

            return null;
        });
    }

    private function guarded(callable $fn): void
    {
        if ($this->disabled) {
            return;
        }

        try {
            $fn();
        } catch (\Throwable $e) {
            $this->disable('recorder error: '.get_class($e));
        }
    }

    private function disable(string $reason): void
    {
        if ($this->disabled) {
            return;
        }

        $this->disabled = true;
        $this->stack = [];

        try {
            $this->writer->append(['type' => 'refused', 'reason' => substr($reason, 0, 300)]);
        } catch (\Throwable) {
            // Best effort.
        }

        if (defined('STDERR')) {
            @fwrite(STDERR, "[ai-assistant] trace recording disabled: {$reason}\n");
        }
    }

    private function onRouteMatched(RouteMatched $event): void
    {
        $route = $event->route;
        [$action, $class, $method] = $this->actionOf($route);

        $middleware = $this->gatheredMiddleware($route);

        $test = $this->locator->locate(
            debug_backtrace(DEBUG_BACKTRACE_PROVIDE_OBJECT),
            array_values(array_filter([$this->basePath(), (string) getcwd()])),
        );

        $scope = $this->app->make(ExecutionScope::class);

        $this->stack[] = [
            'request' => $event->request,
            'buffer' => new ObservationBuffer(
                $test,
                [
                    'methods' => array_values(array_filter($route->methods(), static fn ($m): bool => $m !== 'HEAD')),
                    'uri' => $route->uri(),
                    'name' => $route->getName(),
                    'action' => $action,
                    'middleware' => $middleware,
                    'action_file_sha256' => $class !== null ? $this->classFileHash($class) : $this->closureFileHash($route),
                    'form_requests' => $class !== null && $method !== null ? $this->formRequests($class, $method) : [],
                ],
                $scope->depth() > 0,
                $this->guardsOf($middleware),
                $class,
                $method,
            ),
        ];
    }

    private function onRequestHandled(RequestHandled $event): void
    {
        $status = null;
        if (is_object($event->response) && method_exists($event->response, 'getStatusCode')) {
            $status = (int) $event->response->getStatusCode();
        }

        for ($i = count($this->stack) - 1; $i >= 0; $i--) {
            if ($this->stack[$i]['request'] === $event->request) {
                // Anything opened above it (a sub-request that never reported back) closes without a status.
                while (count($this->stack) - 1 > $i) {
                    $this->finish(array_pop($this->stack), null);
                }
                $this->finish(array_pop($this->stack), $status);

                return;
            }
        }
    }

    private function closeAll(): void
    {
        while ($this->stack !== []) {
            $this->finish(array_pop($this->stack), null);
        }
    }

    /**
     * @param  array{request: Request, buffer: ObservationBuffer}  $entry
     */
    private function finish(array $entry, ?int $status): void
    {
        $buffer = $entry['buffer'];
        $route = $entry['request']->route();

        $models = [];
        if ($route instanceof Route) {
            foreach ($route->parameters() as $name => $value) {
                if ($value instanceof Model) {
                    $models[(string) $name] = $value;
                }
            }
        }

        [$authenticated, $guardName, $user] = $this->actor($buffer->guards());

        $bound = [];
        foreach ($models as $name => $model) {
            $probe = $this->probe->probe($model, $user, $this->ownerColumns);
            $bound[] = [
                'param' => $name,
                'model' => get_class($model),
                'owner_column' => $probe['owner_column'],
                'owned_by_actor' => $probe['owned_by_actor'],
            ];
        }

        $buffer->finalize(
            $status,
            ['authenticated' => $authenticated, 'guard' => $guardName],
            $bound,
            $models,
            $route instanceof Route && $this->middlewareAltered($route),
            $this->activeFakes(),
        );

        $record = $buffer->toRecord();
        if ($record !== null) {
            $this->writer->append($record);
        }
    }

    private function onQuery(QueryExecuted $event): void
    {
        $name = (string) $event->connectionName;
        if (! isset($this->connectionOk[$name])) {
            $this->connectionOk[$name] = $this->guard->isTestConnection($this->app, $name);
        }
        if (! $this->connectionOk[$name]) {
            $label = preg_match('/^[A-Za-z0-9_.-]{1,64}$/D', $name) === 1 ? $name : '?';
            $this->disable("query on connection '{$label}' is not a test database");

            return;
        }

        if ($this->stack === []) {
            return;
        }

        $buffer = $this->stack[count($this->stack) - 1]['buffer'];
        $actorKey = null;
        if ($event->bindings !== []) {
            $user = $this->actor($buffer->guards())[2];
            $actorKey = is_object($user) && method_exists($user, 'getAuthIdentifier') ? $user->getAuthIdentifier() : null;
        }

        $query = $this->classifier->classify((string) $event->sql, (array) $event->bindings, $actorKey, $this->ownerColumns);
        $inAction = in_array($query['verb'], ['insert', 'update', 'delete'], true) ? $this->inAction($buffer) : null;

        $buffer->addQuery($query['verb'], $query['tables'], $name, $query['actor_bound'], $inAction);
    }

    /**
     * Whether the running write belongs to the route's controller action: true/false,
     * or null for closures (no controller to look for).
     */
    private function inAction(ObservationBuffer $buffer): ?bool
    {
        $class = $buffer->controllerClass();
        $method = $buffer->controllerMethod();
        if ($class === null || $method === null) {
            return null;
        }

        foreach (debug_backtrace(DEBUG_BACKTRACE_PROVIDE_OBJECT) as $frame) {
            if (($frame['function'] ?? null) === $method && isset($frame['object']) && is_object($frame['object']) && get_class($frame['object']) === $class) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param  mixed  $ability
     * @param  mixed  $result
     * @param  mixed  $arguments
     */
    private function onGate($ability, $result, $arguments): void
    {
        if ($this->stack === [] || ! is_string($ability)) {
            return;
        }

        $classes = [];
        $models = [];
        foreach ((array) $arguments as $argument) {
            if ($argument instanceof Model) {
                $classes[] = get_class($argument);
                $models[] = $argument;
            } elseif (is_string($argument) && is_subclass_of($argument, Model::class)) {
                $classes[] = $argument;
            }
        }

        $policy = null;
        $policyFile = null;
        if ($classes !== []) {
            $policy = $this->usedPolicyFor(((array) $arguments)[0] ?? $classes[0]);
            $policyFile = $policy !== null ? $this->classFileHash($policy) : null;
        }

        $allowed = $result instanceof Response ? $result->allowed() : (bool) $result;

        $this->stack[count($this->stack) - 1]['buffer']->addGate($ability, $policy, $policyFile, $classes, $models, $allowed);
    }

    /**
     * The policy class the host's own check used for this argument: a registered or conventionally
     * named policy that the container has already resolved. Never instantiates anything (the
     * recorder must not run policy constructors the host did not run), so an unused policy is not
     * attributed and only the ability is recorded.
     *
     * @param  mixed  $argument
     */
    private function usedPolicyFor($argument): ?string
    {
        $model = is_object($argument) ? get_class($argument) : (is_string($argument) ? ltrim($argument, '\\') : null);
        if ($model === null || ! class_exists($model)) {
            return null;
        }

        $candidates = [];
        $gate = $this->app->make(GateContract::class);
        if (method_exists($gate, 'policies')) {
            foreach ((array) $gate->policies() as $expected => $policy) {
                if (is_string($policy) && ($expected === $model || is_subclass_of($model, (string) $expected))) {
                    $candidates[] = $policy;
                }
            }
        }

        $segments = explode('\\', str_replace('/', '\\', dirname(str_replace('\\', '/', $model))));
        for ($i = count($segments); $i >= 1; $i--) {
            $candidates[] = implode('\\', array_slice($segments, 0, $i)).'\\Policies\\'.substr(strrchr('\\'.$model, '\\'), 1).'Policy';
        }

        foreach ($candidates as $candidate) {
            $candidate = ltrim($candidate, '\\');
            if (class_exists($candidate) && $this->app->resolved($candidate)) {
                return $candidate;
            }
        }

        return null;
    }

    /**
     * @param  mixed  $name
     * @param  mixed  $payload
     */
    private function onAnyEvent($name, $payload): void
    {
        if ($this->stack === [] || ! is_string($name) || ! is_array($payload)) {
            return;
        }

        $event = $payload[0] ?? null;
        if (! is_object($event) || get_class($event) !== $name) {
            return;
        }

        foreach (self::IGNORED_EVENT_PREFIXES as $prefix) {
            if (str_starts_with($name, $prefix)) {
                return;
            }
        }

        $this->stack[count($this->stack) - 1]['buffer']->addEvent($name);
    }

    private function onSideEffect(string $kind, object $event): void
    {
        if ($this->stack === []) {
            return;
        }

        $buffer = $this->stack[count($this->stack) - 1]['buffer'];

        switch ($kind) {
            case 'job':
                $job = $event->job ?? null;
                $class = is_object($job) ? get_class($job) : (is_string($job) ? $job : null);
                if ($class !== null) {
                    $buffer->addJob($class);
                }
                break;

            case 'processing':
                $job = $event->job ?? null;
                if (is_object($job) && method_exists($job, 'resolveName')) {
                    $buffer->addJob((string) $job->resolveName());
                }
                break;

            case 'mail':
                $mailable = is_array($event->data ?? null) ? ($event->data['__laravel_mailable'] ?? null) : null;
                if (! is_string($mailable)) {
                    // Laravel < 11 does not put the mailable class in the event data: it is the
                    // object whose send() is on the stack while the event fires.
                    $mailable = $this->sendingMailable();
                }
                if (is_string($mailable)) {
                    $buffer->addMail($mailable);
                }
                break;

            case 'notification':
                $notification = $event->notification ?? null;
                $channel = $event->channel ?? null;
                if (is_object($notification)) {
                    $name = get_class($notification);
                    if (is_string($channel) && preg_match('/^[A-Za-z0-9_\\\\.\-]{1,128}$/D', $channel) === 1) {
                        $name .= ':'.$channel;
                    }
                    $buffer->addNotification($name);
                }
                break;
        }
    }

    private function sendingMailable(): ?string
    {
        foreach (debug_backtrace(DEBUG_BACKTRACE_PROVIDE_OBJECT | DEBUG_BACKTRACE_IGNORE_ARGS, 25) as $frame) {
            $object = $frame['object'] ?? null;
            if (is_object($object) && $object instanceof Mailable) {
                return get_class($object);
            }
        }

        return null;
    }

    /**
     * @return array{0: string|null, 1: string|null, 2: string|null} action ("Closure" / "Class@method"), class, method
     */
    private function actionOf(Route $route): array
    {
        $action = $route->getActionName();

        if ($action === 'Closure' || $action === '') {
            return ['Closure', null, null];
        }

        if (str_contains($action, '@')) {
            [$class, $method] = explode('@', $action, 2);
            $class = ltrim($class, '\\');

            return [$class.'@'.$method, $class, $method];
        }

        $class = ltrim($action, '\\');

        return class_exists($class) ? [$class.'@__invoke', $class, '__invoke'] : ['Closure', null, null];
    }

    /**
     * Same accessor as RuntimeRouteProvider, so the middleware lists compare equal.
     *
     * @return list<string>
     */
    private function gatheredMiddleware(Route $route): array
    {
        try {
            $middleware = $route->gatherMiddleware();
        } catch (\Throwable) {
            $middleware = $route->middleware();
        }

        return array_values(array_unique(array_filter($middleware, static fn ($m): bool => is_string($m))));
    }

    /**
     * @param  list<string>  $middleware
     * @return list<string>
     */
    private function guardsOf(array $middleware): array
    {
        $guards = [];
        foreach ($middleware as $name) {
            if (preg_match('/^(?:auth|[A-Za-z0-9_\\\\]*Authenticate):(.+)$/D', $name, $m) === 1) {
                foreach (explode(',', $m[1]) as $guard) {
                    $guards[] = trim($guard);
                }
            }
        }

        return array_values(array_unique(array_filter($guards, static fn ($g): bool => $g !== '')));
    }

    /**
     * Never resolves a user: only a user the request already loaded counts.
     *
     * @param  list<string>  $guards
     * @return array{0: bool, 1: string|null, 2: object|null}
     */
    private function actor(array $guards): array
    {
        $first = null;
        $auth = $this->app->make('auth');

        foreach ($guards === [] ? [null] : $guards as $name) {
            try {
                $guard = $auth->guard($name);
            } catch (\Throwable) {
                continue;
            }

            $label = $name ?? (string) $this->app->make('config')->get('auth.defaults.guard', '');
            $first = $first ?? $label;

            if (method_exists($guard, 'hasUser') && $guard->hasUser()) {
                $user = $guard->user();

                return [true, $label, is_object($user) ? $user : null];
            }
        }

        return [false, $first, null];
    }

    private function middlewareAltered(Route $route): bool
    {
        if ($this->app->bound('middleware.disable') && $this->app->make('middleware.disable') === true) {
            return true;
        }

        try {
            $resolved = $this->app->make('router')->gatherRouteMiddleware($route);
        } catch (\Throwable) {
            return false;
        }

        foreach (is_object($resolved) && method_exists($resolved, 'all') ? $resolved->all() : (array) $resolved as $middleware) {
            if (! is_string($middleware)) {
                continue;
            }
            $class = explode(':', $middleware, 2)[0];
            // withoutMiddleware([X]) binds an anonymous pass-through that is NOT an X.
            if ($this->app->bound($class)) {
                $instance = $this->app->make($class);
                if (is_object($instance) && ! $instance instanceof $class) {
                    return true;
                }
            }
        }

        return false;
    }

    /**
     * @return list<string>
     */
    private function activeFakes(): array
    {
        $fakes = [];
        foreach (self::FAKES as $accessor => $short) {
            if (! $this->app->resolved($accessor)) {
                continue;
            }
            $root = $this->app->make($accessor);
            if (is_object($root) && (new \ReflectionClass($root))->getShortName() === $short) {
                $fakes[$short] = true;
            }
        }

        return array_keys($fakes);
    }

    /** Closure routes: the hash of the file that defines the closure (normally the route file). */
    private function closureFileHash(Route $route): ?string
    {
        try {
            $uses = $route->getAction('uses');
            $file = $uses instanceof \Closure ? (new \ReflectionFunction($uses))->getFileName() : null;
        } catch (\Throwable) {
            return null;
        }

        return is_string($file) && is_file($file) ? (hash_file('sha256', $file) ?: null) : null;
    }

    /**
     * FormRequest classes type-hinted by the action method (reflection only, nothing is built).
     *
     * @return list<array{class: string, sha256: string}>
     */
    private function formRequests(string $class, string $method): array
    {
        $found = [];
        try {
            if (! class_exists($class) || ! method_exists($class, $method)) {
                return [];
            }
            foreach ((new \ReflectionMethod($class, $method))->getParameters() as $parameter) {
                $type = $parameter->getType();
                if ($type instanceof \ReflectionNamedType && ! $type->isBuiltin()
                    && is_subclass_of($type->getName(), FormRequest::class)) {
                    $hash = $this->classFileHash($type->getName());
                    if ($hash !== null) {
                        $found[$type->getName()] = ['class' => $type->getName(), 'sha256' => $hash];
                    }
                }
            }
        } catch (\Throwable) {
            return [];
        }

        return array_values($found);
    }

    private function classFileHash(string $class): ?string
    {
        if (array_key_exists($class, $this->fileHashes)) {
            return $this->fileHashes[$class];
        }

        $hash = null;
        try {
            if (class_exists($class)) {
                $file = (new \ReflectionClass($class))->getFileName();
                $hash = is_string($file) && is_file($file) ? (hash_file('sha256', $file) ?: null) : null;
            }
        } catch (\Throwable) {
            $hash = null;
        }

        return $this->fileHashes[$class] = $hash;
    }

    private function basePath(): string
    {
        return method_exists($this->app, 'basePath') ? (string) $this->app->basePath() : '';
    }

    /**
     * The header written once per file.
     *
     * @return array<string, mixed>
     */
    public static function header(Application $app, string $packageVersion): array
    {
        $config = $app->make('config');
        $name = (string) $config->get('database.default', '');
        $connection = $config->get('database.connections.'.$name);

        return [
            'schema_version' => TraceFormat::SCHEMA_VERSION,
            'package_version' => $packageVersion,
            'created_at' => date('c'),
            'php' => PHP_VERSION,
            'laravel' => (string) $app->version(),
            'env' => (string) $app->environment(),
            'runner' => class_exists('Pest\\TestSuite', false) ? 'pest' : 'phpunit',
            'db' => [
                'default' => $name,
                'driver' => is_array($connection) ? (string) ($connection['driver'] ?? '') : '',
                'test_database' => (new RecordingGuard)->isTestConnection($app, $name),
            ],
        ];
    }
}
