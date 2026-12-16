<?php

declare(strict_types=1);

namespace MohamedFayez\AiAssistant;

use Illuminate\Container\Container;
use Illuminate\Contracts\Auth\Access\Gate;
use Illuminate\Contracts\Cache\Factory as CacheFactory;
use Illuminate\Contracts\Events\Dispatcher;
use Illuminate\Routing\Events\RouteMatched;
use Illuminate\Routing\Router;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\ServiceProvider;
use MohamedFayez\AiAssistant\Audit\AuditLogger;
use MohamedFayez\AiAssistant\Chat\Orchestrator;
use MohamedFayez\AiAssistant\Confirmation\ConfirmationManager;
use MohamedFayez\AiAssistant\Confirmation\ConfirmationSigner;
use MohamedFayez\AiAssistant\Confirmation\ConfirmationStore;
use MohamedFayez\AiAssistant\Confirmation\DestructiveAuthorizer;
use MohamedFayez\AiAssistant\Confirmation\DestructiveConfig;
use MohamedFayez\AiAssistant\Confirmation\DestructiveSuspensions;
use MohamedFayez\AiAssistant\Confirmation\DestructiveTargetLoader;
use MohamedFayez\AiAssistant\Confirmation\SessionPasswordConfirmation;
use MohamedFayez\AiAssistant\Console\DiscoverCommand;
use MohamedFayez\AiAssistant\Console\KnowledgeCommand;
use MohamedFayez\AiAssistant\Console\PublishToolsCommand;
use MohamedFayez\AiAssistant\Console\ReviewCommand;
use MohamedFayez\AiAssistant\Console\TracesCommand;
use MohamedFayez\AiAssistant\Console\UsageCommand;
use MohamedFayez\AiAssistant\Contracts\Runtime\DestructiveTargetLabeler;
use MohamedFayez\AiAssistant\Contracts\Runtime\PasswordConfirmationResolver;
use MohamedFayez\AiAssistant\Contracts\Runtime\TenantResolver;
use MohamedFayez\AiAssistant\Discovery\Analyzers\DynamicCorroborationAnalyzer;
use MohamedFayez\AiAssistant\Dynamic\Recording\RecordingGuard;
use MohamedFayez\AiAssistant\Dynamic\Recording\TraceRecorder;
use MohamedFayez\AiAssistant\Dynamic\TraceWriter;
use MohamedFayez\AiAssistant\Execution\ArgumentValidator;
use MohamedFayez\AiAssistant\Execution\DeleteSentinel;
use MohamedFayez\AiAssistant\Execution\ExecutionGateway;
use MohamedFayez\AiAssistant\Execution\ExecutionScope;
use MohamedFayez\AiAssistant\Execution\HttpDispatchStrategy;
use MohamedFayez\AiAssistant\Execution\Redactor;
use MohamedFayez\AiAssistant\Execution\RequestScope;
use MohamedFayez\AiAssistant\Execution\ResponseInterpreter;
use MohamedFayez\AiAssistant\Execution\SubRequestFactory;
use MohamedFayez\AiAssistant\Guardrails\BudgetLedger;
use MohamedFayez\AiAssistant\Guardrails\DayClock;
use MohamedFayez\AiAssistant\Guardrails\GuardrailConfig;
use MohamedFayez\AiAssistant\Guardrails\Guardrails;
use MohamedFayez\AiAssistant\Guardrails\GuardrailStore;
use MohamedFayez\AiAssistant\Guardrails\RateGuard;
use MohamedFayez\AiAssistant\Guardrails\TokenCounter;
use MohamedFayez\AiAssistant\Guardrails\UsageManager;
use MohamedFayez\AiAssistant\Knowledge\KnowledgeManager;
use MohamedFayez\AiAssistant\Knowledge\KnowledgeTool;
use MohamedFayez\AiAssistant\Llm\Anthropic\AnthropicProvider;
use MohamedFayez\AiAssistant\Llm\Contracts\LlmProvider;
use MohamedFayez\AiAssistant\Llm\LlmException;
use MohamedFayez\AiAssistant\Review\FileOverrideRepository;
use MohamedFayez\AiAssistant\Review\FileVersionRepository;
use MohamedFayez\AiAssistant\Review\ReviewJournal;
use MohamedFayez\AiAssistant\Review\ReviewManager;
use MohamedFayez\AiAssistant\Review\SoftDeleteProbe;
use MohamedFayez\AiAssistant\Support\FileLock;
use MohamedFayez\AiAssistant\Support\PackageVersion;
use MohamedFayez\AiAssistant\Tenancy\DefaultTenantResolver;
use MohamedFayez\AiAssistant\Tools\ToolManifest;
use MohamedFayez\AiAssistant\Tools\ToolRanker;
use MohamedFayez\AiAssistant\Tools\ToolRegistry;

final class AiAssistantServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->mergeConfigFrom(__DIR__.'/../config/ai-assistant.php', 'ai-assistant');

        // Per-process execution state. Everything else is bound NON-shared (Octane-safe);
        // only the immutable manifest is memoized (by path + mtime).
        $this->app->singleton(ExecutionScope::class);

        // The proof behind ClaimedWrite: captured only by the closures that build the confirmation manager, the
        // gateway and the HTTP strategy of this application instance (not static, not configuration).
        $claimSecret = random_bytes(32);

        $this->app->bind(Redactor::class, fn (Container $app): Redactor => new Redactor(
            array_map('strval', (array) $app['config']->get('ai-assistant.execution.redact_keys', [])),
        ));

        $this->app->bind(ToolRegistry::class, fn (Container $app): ToolRegistry => new ToolRegistry(
            (string) $app['config']->get('ai-assistant.tools.manifest_path'),
            array_map('strval', (array) $app['config']->get('ai-assistant.tools.exclude', [])),
            ToolManifest::configuredKey(),
            (bool) $app['config']->get('ai-assistant.tools.allow_forced_reads', true),
            (bool) $app['config']->get('ai-assistant.tools.allow_writes', false),
            // Lazy: the cache is only resolved when a write tool is looked at with allow_writes on.
            static fn (): bool => $app->make(ConfirmationStore::class)->usable(),
            (bool) $app['config']->get('ai-assistant.tools.allow_destructive', false),
            (bool) $app['config']->get('ai-assistant.audit.enabled', true),
            // Lazy: the Gate, the cache and the probe are only touched for a destructive tool with allow_destructive on.
            static fn (): DestructiveAuthorizer => $app->make(DestructiveAuthorizer::class),
        ));

        // The destructive tier (ADR 0015). Non-shared, collaborators and live config readers only.
        $this->app->bind(DestructiveSuspensions::class, fn (Container $app): DestructiveSuspensions => new DestructiveSuspensions($app->make(ConfirmationStore::class)));

        $this->app->bind(DestructiveAuthorizer::class, fn (Container $app): DestructiveAuthorizer => new DestructiveAuthorizer(
            $app->make(Gate::class),
            static fn (): DestructiveConfig => new DestructiveConfig((array) $app['config']->get('ai-assistant.destructive', [])),
            static fn (): bool => (bool) $app['config']->get('ai-assistant.tools.allow_destructive', false) && (bool) $app['config']->get('ai-assistant.audit.enabled', true),
            $app->make(DestructiveSuspensions::class),
            new SoftDeleteProbe(base_path()),
        ));

        // The default password-confirmation resolver is Laravel's session; a host with token users binds its own.
        $this->app->bindIf(PasswordConfirmationResolver::class, fn (Container $app): PasswordConfirmationResolver => new SessionPasswordConfirmation(
            static fn (): DestructiveConfig => new DestructiveConfig((array) $app['config']->get('ai-assistant.destructive', [])),
            $app,
        ));

        // A container singleton with instance state only: armed for the duration of one destructive dispatch, no listener otherwise.
        $this->app->singleton(DeleteSentinel::class, fn (Container $app): DeleteSentinel => new DeleteSentinel(static fn () => $app->make(Dispatcher::class)));

        $this->app->bind(ConfirmationStore::class, fn (Container $app): ConfirmationStore => new ConfirmationStore(
            $app->make(CacheFactory::class),
            new ConfirmationSigner(ToolManifest::configuredKey()),
            (array) $app['config']->get('ai-assistant.confirmations', []),
            method_exists($app, 'environment') && $app->environment('testing'),
        ));

        // Non-shared: holds only collaborators and config, never request state.
        $this->app->bind(ConfirmationManager::class, fn (Container $app): ConfirmationManager => new ConfirmationManager(
            $app->make(ToolRegistry::class),
            $app->make(ConfirmationStore::class),
            new ConfirmationSigner(ToolManifest::configuredKey()),
            new ArgumentValidator,
            $app->make(ExecutionGateway::class),
            $app->make(ExecutionScope::class),
            $app->make(AuditLogger::class),
            $app->make(TenantResolver::class),
            new SubRequestFactory,
            (array) $app['config']->get('ai-assistant.confirmations', []),
            static fn (): bool => (bool) $app['config']->get('ai-assistant.tools.allow_writes', false),
            (string) $app['config']->get('app.url'),
            (string) $app['config']->get('auth.defaults.guard', 'web'),
            $claimSecret,
            $app->make(DestructiveAuthorizer::class),
            $app->make(PasswordConfirmationResolver::class),
            new DestructiveTargetLoader(
                $app->make(Router::class),
                new RequestScope($app),
                $app->bound(DestructiveTargetLabeler::class) ? $app->make(DestructiveTargetLabeler::class) : null,
                (string) $app['config']->get('app.url'),
            ),
        ));

        $this->app->bind(ReviewManager::class, function (Container $app): ReviewManager {
            $config = $app['config'];
            $manifestPath = (string) $config->get('ai-assistant.tools.manifest_path');
            $history = is_string($h = $config->get('ai-assistant.review.history_path')) && $h !== '' ? $h : dirname($manifestPath).'/history';
            $lock = new FileLock(is_string($l = $config->get('ai-assistant.review.lock_path')) && $l !== '' ? $l : storage_path('ai-assistant/review.lock'));
            $key = ToolManifest::configuredKey();

            return new ReviewManager(
                new FileOverrideRepository((string) $config->get('ai-assistant.review.overrides_path'), $lock),
                new FileVersionRepository($history, $key, (int) $config->get('ai-assistant.review.history_keep', 100)),
                new ReviewJournal(rtrim($history, '/').'/journal.jsonl'),
                $app->make(AuditLogger::class),
                $lock,
                $app->make(Router::class),
                (array) $config->get('ai-assistant.tools', []),
                $manifestPath,
                rtrim((string) $config->get('ai-assistant.storage.reports_path'), '/').'/discovery.json',
                $key,
                PackageVersion::get(),
                base_path(),
                (bool) $config->get('ai-assistant.audit.enabled', true),
                (array) $config->get('ai-assistant.destructive', []),
                // Display only (ai:review): the runtime checks Gate::has() itself on every call.
                static fn (string $ability): bool => $app->make(Gate::class)->has($ability),
                $app->make(DestructiveSuspensions::class),
            );
        });

        $this->app->bind(HttpDispatchStrategy::class, fn (Container $app): HttpDispatchStrategy => new HttpDispatchStrategy(
            $app,
            new SubRequestFactory(
                array_map('strval', (array) $app['config']->get('ai-assistant.execution.forward_headers', [])),
                is_string($remote = $app['config']->get('ai-assistant.execution.remote_addr')) && $remote !== '' ? $remote : null,
            ),
            new RequestScope($app),
            $app->make(ExecutionScope::class),
            new ResponseInterpreter(
                $app->make(Redactor::class),
                (int) $app['config']->get('ai-assistant.execution.max_response_bytes', 32768),
            ),
            $claimSecret,
            static fn (): bool => (bool) $app['config']->get('ai-assistant.tools.allow_writes', false),
            static fn (): bool => self::destructiveOn($app),
            $app->make(DeleteSentinel::class),
            static fn (): array => (array) $app['config']->get('ai-assistant.dynamic.ignore_write_tables', DynamicCorroborationAnalyzer::DEFAULT_IGNORE_WRITE_TABLES),
        ));

        $this->app->bind(AuditLogger::class, fn (Container $app): AuditLogger => new AuditLogger(
            (bool) $app['config']->get('ai-assistant.audit.enabled', true),
            $app['config']->get('ai-assistant.audit.channel'),
            $app->make(Dispatcher::class),
        ));

        $this->app->bind(ExecutionGateway::class, fn (Container $app): ExecutionGateway => new ExecutionGateway(
            $app->make(ToolRegistry::class),
            new ArgumentValidator,
            [$app->make(HttpDispatchStrategy::class)],
            $app->make(ExecutionScope::class),
            $app->make(AuditLogger::class),
            (bool) $app['config']->get('ai-assistant.execution.enabled', true),
            $claimSecret,
            static fn (): bool => (bool) $app['config']->get('ai-assistant.tools.allow_writes', false),
            static fn (): bool => self::destructiveOn($app),
        ));

        $this->app->bind(LlmProvider::class, function (Container $app): LlmProvider {
            $provider = (string) $app['config']->get('ai-assistant.llm.provider', 'anthropic');

            if ($provider !== 'anthropic') {
                throw LlmException::notConfigured('Unsupported LLM provider "'.$provider.'".');
            }

            return new AnthropicProvider((array) $app['config']->get('ai-assistant.llm.anthropic', []));
        });

        $this->app->bind(Orchestrator::class, fn (Container $app): Orchestrator => new Orchestrator(
            $app->make(LlmProvider::class),
            $app->make(ToolRegistry::class),
            $app->make(ExecutionGateway::class),
            $app->make(ExecutionScope::class),
            $app->make(Redactor::class),
            $app->make(AuditLogger::class),
            (array) $app['config']->get('ai-assistant.chat', []) + ['max_tokens' => (int) $app['config']->get('ai-assistant.llm.anthropic.max_tokens', 1024)],
            $app->make(KnowledgeTool::class),
            // Lazy: a read-only chat never builds the confirmation machinery.
            static fn (): ConfirmationManager => $app->make(ConfirmationManager::class),
            $app->make(Guardrails::class),
            // Defaults live in ToolRanker: mergeConfigFrom is shallow, so an old published config lacks the ranking keys.
            new ToolRanker((array) $app['config']->get('ai-assistant.tools.ranking', [])),
        ));

        // Guardrails (ADR 0014): all non-shared, collaborators and config only. The cache is resolved only when a counter is used.
        $this->app->bind(GuardrailConfig::class, fn (Container $app): GuardrailConfig => new GuardrailConfig(
            (array) $app['config']->get('ai-assistant.guardrails', []),
            (array) $app['config']->get('ai-assistant.budgets', []),
        ));

        $this->app->bind(DayClock::class, fn (Container $app): DayClock => new DayClock($app->make(GuardrailConfig::class)->timezone()));

        $this->app->bind(TokenCounter::class, fn (Container $app): TokenCounter => new TokenCounter($app->make(GuardrailConfig::class)));

        $this->app->bind(GuardrailStore::class, fn (Container $app): GuardrailStore => new GuardrailStore(
            $app->make(CacheFactory::class),
            $app->make(GuardrailConfig::class),
            method_exists($app, 'environment') && $app->environment('testing'),
        ));

        $this->app->bind(BudgetLedger::class, fn (Container $app): BudgetLedger => new BudgetLedger(
            $app->make(GuardrailStore::class),
            $app->make(GuardrailConfig::class),
            $app->make(DayClock::class),
            $app->make(TenantResolver::class),
        ));

        $this->app->bind(RateGuard::class, fn (Container $app): RateGuard => new RateGuard(
            $app->make(GuardrailStore::class),
            $app->make(GuardrailConfig::class),
        ));

        $this->app->bind(Guardrails::class, fn (Container $app): Guardrails => new Guardrails(
            $app->make(GuardrailConfig::class),
            $app->make(GuardrailStore::class),
            $app->make(BudgetLedger::class),
            $app->make(RateGuard::class),
            $app->make(DayClock::class),
            $app->make(TokenCounter::class),
            $app->make(AuditLogger::class),
        ));

        $this->app->bind(UsageManager::class, fn (Container $app): UsageManager => new UsageManager(
            $app->make(BudgetLedger::class),
            $app->make(GuardrailStore::class),
            $app->make(GuardrailConfig::class),
            $app->make(DayClock::class),
            $app->make(AuditLogger::class),
        ));

        // Single-tenant by default; the host binds its own TenantResolver to scope knowledge per tenant.
        $this->app->bindIf(TenantResolver::class, fn (): TenantResolver => new DefaultTenantResolver);

        $this->app->bind(KnowledgeTool::class, fn (Container $app): KnowledgeTool => new KnowledgeTool(
            $app->make(KnowledgeManager::class),
            new ArgumentValidator,
            $app->make(AuditLogger::class),
        ));

        $this->app->bind(KnowledgeManager::class, fn (Container $app): KnowledgeManager => new KnowledgeManager(
            $app,
            $app->make(TenantResolver::class),
            $app->make(AuditLogger::class),
            base_path(),
        ));

        // Holds only the container: the facade caches this instance, and everything
        // per-request (auth, config, provider, orchestrator) is resolved on each call.
        $this->app->bind(Assistant::class, fn (Container $app): Assistant => new Assistant($app));
    }

    /**
     * `tools.allow_destructive` AND `audit.enabled`, read live (the tier needs its audit trail).
     */
    private static function destructiveOn(Container $app): bool
    {
        return (bool) $app['config']->get('ai-assistant.tools.allow_destructive', false) && (bool) $app['config']->get('ai-assistant.audit.enabled', true);
    }

    public function boot(): void
    {
        // Backstop for the gateway's pre-dispatch route check; a no-op outside a dispatch.
        $this->app->make(Dispatcher::class)->listen(
            RouteMatched::class,
            fn (RouteMatched $event) => $this->app->make(ExecutionScope::class)->onRouteMatched($event),
        );

        $this->registerTraceRecorder();

        if ((bool) $this->app['config']->get('ai-assistant.http.enabled', false)) {
            $this->loadRoutesFrom(__DIR__.'/../routes/ai-assistant.php');
            $this->warnAboutCsrf();
        }

        if ($this->app->runningInConsole()) {
            $this->publishes([
                __DIR__.'/../config/ai-assistant.php' => $this->app->configPath('ai-assistant.php'),
            ], 'ai-assistant-config');

            $this->commands([
                DiscoverCommand::class,
                KnowledgeCommand::class,
                PublishToolsCommand::class,
                ReviewCommand::class,
                TracesCommand::class,
                UsageCommand::class,
            ]);
        }
    }

    /**
     * With writes on, the confirm endpoint's `X-Requested-With` check is the second CSRF defence; say so when it is off.
     */
    private function warnAboutCsrf(): void
    {
        try {
            $config = $this->app['config'];

            if (! (bool) $config->get('ai-assistant.tools.allow_writes', false) || (bool) $config->get('ai-assistant.confirmations.require_ajax_header', true)) {
                return;
            }

            Log::warning((bool) $config->get('ai-assistant.confirmations.i_understand_csrf_risk', false)
                ? 'ai_assistant.confirmations: the X-Requested-With check is OFF; ai-assistant.http.middleware must include CSRF protection for cookie-authenticated users.'
                : 'ai_assistant.confirmations: require_ajax_header=false is ignored without confirmations.i_understand_csrf_risk=true; the header is still required.');
        } catch (\Throwable) {
            // A log failure must not break boot.
        }
    }

    /**
     * Passive trace recording during the host's own test run. Off by default; when on,
     * RecordingGuard must allow it. Never fails a host test: any error means "no recording".
     */
    private function registerTraceRecorder(): void
    {
        try {
            $config = $this->app['config'];

            if (! (bool) $config->get('ai-assistant.dynamic.record', false)) {
                return;
            }

            if ((new RecordingGuard)->refusal($this->app) !== null) {
                return;
            }

            $columns = array_map('strval', (array) $config->get('ai-assistant.dynamic.owner_columns', ['user_id']));
            foreach ((array) $config->get('ai-assistant.discovery.owner_columns', []) as $key => $value) {
                $name = is_string($key) ? $key : (is_string($value) ? $value : '');
                if ($name !== '' && ! str_contains($name, '.')) {
                    $columns[] = $name;
                }
            }

            (new TraceRecorder(
                $this->app,
                new RecordingGuard,
                new TraceWriter(
                    (string) $config->get('ai-assistant.dynamic.trace_path'),
                    (int) $config->get('ai-assistant.dynamic.max_file_bytes', 52428800),
                    TraceRecorder::header($this->app, PackageVersion::get()),
                ),
                array_values(array_unique($columns)),
            ))->register();
        } catch (\Throwable) {
            // Recording is supplementary: never let it break the host's test.
        }
    }
}
