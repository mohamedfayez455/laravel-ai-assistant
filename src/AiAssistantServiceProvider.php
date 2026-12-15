<?php

declare(strict_types=1);

namespace MohamedFayez\AiAssistant;

use Illuminate\Container\Container;
use Illuminate\Contracts\Events\Dispatcher;
use Illuminate\Routing\Events\RouteMatched;
use Illuminate\Routing\Router;
use Illuminate\Support\ServiceProvider;
use MohamedFayez\AiAssistant\Audit\AuditLogger;
use MohamedFayez\AiAssistant\Chat\Orchestrator;
use MohamedFayez\AiAssistant\Console\DiscoverCommand;
use MohamedFayez\AiAssistant\Console\KnowledgeCommand;
use MohamedFayez\AiAssistant\Console\PublishToolsCommand;
use MohamedFayez\AiAssistant\Console\ReviewCommand;
use MohamedFayez\AiAssistant\Console\TracesCommand;
use MohamedFayez\AiAssistant\Contracts\Runtime\TenantResolver;
use MohamedFayez\AiAssistant\Dynamic\Recording\RecordingGuard;
use MohamedFayez\AiAssistant\Dynamic\Recording\TraceRecorder;
use MohamedFayez\AiAssistant\Dynamic\TraceWriter;
use MohamedFayez\AiAssistant\Execution\ArgumentValidator;
use MohamedFayez\AiAssistant\Execution\ExecutionGateway;
use MohamedFayez\AiAssistant\Execution\ExecutionScope;
use MohamedFayez\AiAssistant\Execution\HttpDispatchStrategy;
use MohamedFayez\AiAssistant\Execution\Redactor;
use MohamedFayez\AiAssistant\Execution\RequestScope;
use MohamedFayez\AiAssistant\Execution\ResponseInterpreter;
use MohamedFayez\AiAssistant\Execution\SubRequestFactory;
use MohamedFayez\AiAssistant\Knowledge\KnowledgeManager;
use MohamedFayez\AiAssistant\Knowledge\KnowledgeTool;
use MohamedFayez\AiAssistant\Llm\Anthropic\AnthropicProvider;
use MohamedFayez\AiAssistant\Llm\Contracts\LlmProvider;
use MohamedFayez\AiAssistant\Llm\LlmException;
use MohamedFayez\AiAssistant\Review\FileOverrideRepository;
use MohamedFayez\AiAssistant\Review\FileVersionRepository;
use MohamedFayez\AiAssistant\Review\ReviewJournal;
use MohamedFayez\AiAssistant\Review\ReviewManager;
use MohamedFayez\AiAssistant\Support\FileLock;
use MohamedFayez\AiAssistant\Support\PackageVersion;
use MohamedFayez\AiAssistant\Tenancy\DefaultTenantResolver;
use MohamedFayez\AiAssistant\Tools\ToolManifest;
use MohamedFayez\AiAssistant\Tools\ToolRegistry;

final class AiAssistantServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->mergeConfigFrom(__DIR__.'/../config/ai-assistant.php', 'ai-assistant');

        // Per-process execution state. Everything else is bound NON-shared (Octane-safe);
        // only the immutable manifest is memoized (by path + mtime).
        $this->app->singleton(ExecutionScope::class);

        $this->app->bind(Redactor::class, fn (Container $app): Redactor => new Redactor(
            array_map('strval', (array) $app['config']->get('ai-assistant.execution.redact_keys', [])),
        ));

        $this->app->bind(ToolRegistry::class, fn (Container $app): ToolRegistry => new ToolRegistry(
            (string) $app['config']->get('ai-assistant.tools.manifest_path'),
            array_map('strval', (array) $app['config']->get('ai-assistant.tools.exclude', [])),
            ToolManifest::configuredKey(),
            (bool) $app['config']->get('ai-assistant.tools.allow_forced_reads', true),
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
            ]);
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
