<?php

declare(strict_types=1);

namespace MohamedFayez\AiAssistant\Console;

use Illuminate\Console\Command;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Auth;
use MohamedFayez\AiAssistant\Execution\GuardAuthContext;
use MohamedFayez\AiAssistant\Guardrails\Exceptions\StoreFailure;
use MohamedFayez\AiAssistant\Guardrails\Exceptions\TenantUnresolved;
use MohamedFayez\AiAssistant\Guardrails\GuardrailConfig;
use MohamedFayez\AiAssistant\Guardrails\GuardrailStore;
use MohamedFayez\AiAssistant\Guardrails\ScopeUsage;
use MohamedFayez\AiAssistant\Guardrails\UsageManager;
use Symfony\Component\Console\Formatter\OutputFormatter;
use Symfony\Component\Console\Output\OutputInterface;

/**
 * `php artisan ai:usage [status|reset]` (ADR 0014 section 9): today's token usage per scope and the guardrail
 * configuration, and a confirmed, audited reset of one scope. A thin wrapper over UsageManager. Exit codes are 0 and 1
 * only. Operator tool: it shows only the scope that was asked for (plus, for `--user`, that user's own tenant and the
 * global scope).
 */
final class UsageCommand extends Command
{
    protected $signature = 'ai:usage
        {action=status : status|reset}
        {--user= : A user id (status shows that user, their tenant and the global scope)}
        {--model= : Eloquent model class of --user (default: the guard provider\'s model)}
        {--guard= : Guard of --user (default guard)}
        {--tenant= : A tenant key}
        {--global : The application-wide scope (the default of status)}
        {--yes : reset: do not ask for confirmation}
        {--force : reset: same as --yes}
        {--json : Print machine-readable JSON}';

    protected $description = 'Show or reset the assistant\'s daily token usage per user, tenant and application.';

    public function handle(): int
    {
        $action = (string) $this->argument('action');

        if (! in_array($action, ['status', 'reset'], true)) {
            $this->error('Unknown action '.$this->plain($action)." (use 'status' or 'reset').");

            return self::FAILURE;
        }

        $targets = (($this->option('user') ?? '') !== '' ? 1 : 0) + (($this->option('tenant') ?? '') !== '' ? 1 : 0) + ($this->option('global') ? 1 : 0);

        if ($targets > 1) {
            $this->error('Choose one of --user, --tenant or --global.');

            return self::FAILURE;
        }

        if ($action === 'reset' && $targets === 0) {
            $this->error('Say what to reset: --user=ID, --tenant=KEY or --global.');

            return self::FAILURE;
        }

        $manager = $this->getLaravel()->make(UsageManager::class);

        try {
            return $action === 'status' ? $this->status($manager) : $this->reset($manager);
        } catch (StoreFailure $e) {
            return $this->failed($e->getMessage());
        } catch (TenantUnresolved) {
            return $this->failed('The tenant of this user could not be resolved.');
        } catch (\InvalidArgumentException $e) {
            return $this->failed($e->getMessage());
        }
    }

    private function status(UsageManager $manager): int
    {
        $config = $this->getLaravel()->make(GuardrailConfig::class);
        $store = $this->getLaravel()->make(GuardrailStore::class);
        $warnings = $config->warnings();
        $storeNote = $config->storeBacked() ? $store->warning() : null;
        if ($storeNote !== null) {
            $warnings[] = $storeNote;
        }

        $scopes = [];
        $user = $this->option('user');
        $tenant = $this->option('tenant');

        if (is_string($user) && $user !== '') {
            $who = $this->user($user);

            if ($who === null) {
                return self::FAILURE;
            }

            $report = $manager->forUser(GuardAuthContext::for($who, $this->guardOption()));
            $scopes = array_filter(['user' => $report->user, 'tenant' => $report->tenant, 'global' => $report->global]);
        } elseif (is_string($tenant) && $tenant !== '') {
            $scopes = ['tenant' => $manager->forTenant($tenant)];
        } else {
            $scopes = ['global' => $manager->global()];
        }

        if ($this->option('json')) {
            $this->json([
                'scopes' => array_map(static fn (ScopeUsage $s): array => $s->toArray(), $scopes),
                'config' => $this->summary($config),
                'warnings' => $warnings,
            ]);

            return self::SUCCESS;
        }

        $this->printSummary($config);
        $this->table(['Scope', 'Day', 'Used', 'Limit', 'Remaining', 'Exhausted', 'Resets at'], array_map(fn (ScopeUsage $s): array => [
            $s->scope, $s->day, $s->used, $s->limit === 0 ? 'unlimited' : $s->limit, $s->remaining ?? '-', $s->exhausted ? 'yes' : 'no', $s->resetsAt,
        ], array_values($scopes)));

        foreach ($scopes as $s) {
            if ($s->estimatedCost !== null) {
                $this->line(ucfirst($s->scope).' estimated cost: '.number_format($s->estimatedCost, 4).' '.$this->plain((string) $s->currency).' (display only; budgets count tokens).');
            }
        }

        foreach ($warnings as $warning) {
            $this->warn($this->plain($warning));
        }

        return self::SUCCESS;
    }

    private function reset(UsageManager $manager): int
    {
        $user = $this->option('user');
        $tenant = $this->option('tenant');
        $label = 'the application-wide scope';
        $who = null;

        if (is_string($user) && $user !== '') {
            $who = $this->user($user);

            if ($who === null) {
                return self::FAILURE;
            }

            $label = 'user '.$this->plain($user);
        } elseif (is_string($tenant) && $tenant !== '') {
            $label = 'tenant '.$this->plain($tenant);
        }

        if (! $this->option('yes') && ! $this->option('force') && ! $this->confirm('Reset today\'s usage counter of '.$label.'?', false)) {
            // Also what --no-interaction does: nothing is reset without an explicit yes.
            $this->error('Aborted: nothing was reset (pass --yes to skip the confirmation).');

            return self::FAILURE;
        }

        if ($who !== null) {
            $after = $manager->resetUser($who, 'console');
        } elseif (is_string($tenant) && $tenant !== '') {
            $after = $manager->resetTenant($tenant, 'console');
        } else {
            $after = $manager->resetGlobal('console');
        }

        if ($this->option('json')) {
            $this->json(['reset' => true, 'scope' => $after->toArray()]);
        } else {
            $this->line('Reset the usage counter of '.$label.' for '.$after->day.' (now '.$after->used.' tokens used).');
        }

        return self::SUCCESS;
    }

    /**
     * @return array<string, mixed>
     */
    private function summary(GuardrailConfig $config): array
    {
        return [
            'per_user_daily' => $config->perUserDaily(),
            'per_tenant_daily' => $config->perTenantDaily(),
            'global_daily' => $config->globalDaily(),
            'timezone' => $config->timezone(),
            'store' => $config->storeName(),
            'on_store_failure' => $config->onStoreFailure(),
            'chats_per_minute' => $config->chatsPerMinute(),
            'tool_calls_per_minute' => $config->toolCallsPerMinute(),
            'max_identical_tool_calls' => $config->maxIdenticalToolCalls(),
            'max_consecutive_tool_errors' => $config->maxConsecutiveToolErrors(),
        ];
    }

    private function printSummary(GuardrailConfig $config): void
    {
        $limit = static fn (int $n): string => $n === 0 ? 'unlimited' : (string) $n;

        $this->line('Budgets (tokens per day): user '.$limit($config->perUserDaily()).', tenant '.$limit($config->perTenantDaily()).', global '.$limit($config->globalDaily()).'; day boundary '.$this->plain($config->timezone()).'.');
        $this->line('Counter store: '.($config->storeName() === null ? 'default cache store' : $this->plain($config->storeName())).'; on store failure: '.$config->onStoreFailure().'.');
        $this->line('Rate limits per user per minute: chats '.$limit($config->chatsPerMinute()).', tool calls '.$limit($config->toolCallsPerMinute()).'.');
    }

    /**
     * The user for --user: through --model (an Eloquent class) or the guard's user provider.
     */
    private function user(string $id): ?Authenticatable
    {
        $model = $this->option('model');

        if (is_string($model) && $model !== '') {
            if (! class_exists($model) || ! is_subclass_of($model, Model::class) || ! is_subclass_of($model, Authenticatable::class)) {
                $this->error('--model must be an Eloquent model class that is authenticatable.');

                return null;
            }

            try {
                $user = $model::query()->find($id);
            } catch (\Throwable) {
                $user = null;
            }
        } else {
            $guard = $this->guardOption() ?? (string) config('auth.defaults.guard');
            $provider = config('auth.guards.'.$guard.'.provider');

            if (! is_string($provider) || $provider === '') {
                $this->error('Guard '.$this->plain($guard).' has no user provider: pass --model or choose another --guard.');

                return null;
            }

            if (! is_string(config('auth.providers.'.$provider.'.model'))) {
                $this->error('The user provider of guard '.$this->plain($guard).' is not Eloquent: pass --model.');

                return null;
            }

            try {
                $user = Auth::createUserProvider($provider)?->retrieveById($id);
            } catch (\Throwable) {
                $user = null;
            }
        }

        if (! $user instanceof Authenticatable) {
            $this->error('No user with id '.$this->plain($id).' was found.');

            return null;
        }

        return $user;
    }

    private function guardOption(): ?string
    {
        $guard = $this->option('guard');

        return is_string($guard) && $guard !== '' ? $guard : null;
    }

    private function failed(string $message): int
    {
        if ($this->option('json')) {
            $this->json(['error' => $message]);
        } else {
            $this->error($this->plain($message));
        }

        return self::FAILURE;
    }

    /**
     * Raw output: the formatter must not interpret text such as `<error>` inside JSON.
     *
     * @param  array<string, mixed>  $data
     */
    private function json(array $data): void
    {
        $this->getOutput()->writeln(
            (string) json_encode($data, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE),
            OutputInterface::OUTPUT_RAW,
        );
    }

    /**
     * Input-derived text for the terminal: control characters become spaces and formatter tags are escaped.
     */
    private function plain(string $text): string
    {
        return OutputFormatter::escape((string) preg_replace('/[\x00-\x1F\x7F]+/', ' ', $text));
    }
}
