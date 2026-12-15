<?php

declare(strict_types=1);

namespace MohamedFayez\AiAssistant\Confirmation;

use Illuminate\Container\Container;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Log;
use MohamedFayez\AiAssistant\Audit\AuditLogger;
use MohamedFayez\AiAssistant\Confirmation\Exceptions\ConfirmationRefused;
use MohamedFayez\AiAssistant\Contracts\Runtime\AuthContext;
use MohamedFayez\AiAssistant\Contracts\Runtime\TenantResolver;
use MohamedFayez\AiAssistant\Execution\ArgumentValidator;
use MohamedFayez\AiAssistant\Execution\ClaimedWrite;
use MohamedFayez\AiAssistant\Execution\Exceptions\InvalidArguments;
use MohamedFayez\AiAssistant\Execution\Exceptions\NoAuthenticatedUser;
use MohamedFayez\AiAssistant\Execution\ExecutionGateway;
use MohamedFayez\AiAssistant\Execution\ExecutionScope;
use MohamedFayez\AiAssistant\Execution\GuardAuthContext;
use MohamedFayez\AiAssistant\Execution\SubRequestFactory;
use MohamedFayez\AiAssistant\Execution\ToolResult;
use MohamedFayez\AiAssistant\Tools\ToolDefinition;
use MohamedFayez\AiAssistant\Tools\ToolRegistry;

/**
 * Proposals of writes and their confirmation (ADR 0013). A proposal stores the exact payload, bound to
 * the user, guard, tenant, origin and tool; confirm() checks every binding, claims the confirmation
 * atomically (lock: pending -> in_flight), dispatches the host route AT MOST ONCE and stores the outcome.
 * Nothing is ever retried and the model has no way to call confirm().
 *
 * Holds only collaborators and config (no request state): resolve a fresh instance per use.
 */
final class ConfirmationManager
{
    /**
     * @param  array<string, mixed>  $config  The `ai-assistant.confirmations` config.
     * @param  \Closure(): bool  $allowWrites  Reads `tools.allow_writes` live, so a flipped switch is honoured at once.
     */
    public function __construct(
        private ToolRegistry $registry,
        private ConfirmationStore $store,
        private ConfirmationSigner $signer,
        private ArgumentValidator $validator,
        private ExecutionGateway $gateway,
        private ExecutionScope $scope,
        private AuditLogger $audit,
        private TenantResolver $tenants,
        private SubRequestFactory $factory,
        private array $config,
        private \Closure $allowWrites,
        private string $appUrl = 'http://localhost',
        private string $defaultGuard = 'web',
        private string $claimSecret = '',
    ) {}

    // ------------------------------------------------------------------ propose

    /**
     * Records a proposed write. Never executes anything.
     *
     * @param  array<string, mixed>  $args  The model's (or the host's) arguments; validated here, never trusted.
     *
     * @throws ConfirmationRefused invalid_arguments, payload_too_large, too_many_pending, tenant_unresolved, writes_disabled, store_unavailable, recursive, not_found (unknown tool)
     * @throws NoAuthenticatedUser
     */
    public function propose(string $tool, array $args, ?AuthContext $ctx = null, ?string $chatId = null): PendingConfirmation
    {
        $ctx ??= GuardAuthContext::current();
        $user = $ctx->user();
        $userId = (string) $user->getAuthIdentifier();

        if ($this->scope->isActive()) {
            throw $this->refused(ConfirmationRefused::RECURSIVE, null, $userId);
        }

        $this->guardRuntime(null, $userId);

        try {
            $definition = $this->registry->find($tool);
        } catch (\Throwable) {
            $definition = null;
        }

        $guard = $this->guardOf($ctx);

        if ($definition === null || ! $definition->isWrite() || ($definition->authGuards() !== [] && ! in_array($guard, $definition->authGuards(), true))) {
            throw $this->refused(ConfirmationRefused::NOT_FOUND, null, $userId, 'Unknown tool.');
        }

        try {
            $payload = $this->validator->validate($definition->inputSchema, $args, $definition->binding['path_params']);
            $path = $this->factory->path($definition, $payload);
        } catch (InvalidArguments $e) {
            throw $this->refused(ConfirmationRefused::INVALID_ARGUMENTS, null, $userId, $e->getMessage());
        }

        $canonical = PendingConfirmation::canonicalJson($payload);

        if (strlen($canonical) > max(1, (int) ($this->config['max_payload_bytes'] ?? 16384))) {
            throw $this->refused(ConfirmationRefused::PAYLOAD_TOO_LARGE, null, $userId);
        }

        $tenant = $this->tenantOf($ctx, true);
        $now = $this->now();
        $summary = WriteSummary::build($definition, $path, $payload);

        $confirmation = new PendingConfirmation(
            bin2hex(random_bytes(16)),
            $definition->name,
            $definition->slug,
            $definition->hash(),
            $this->registry->manifest()->manifestHash,
            $definition->binding['method'],
            $path,
            $payload,
            ['class' => get_class($user), 'id' => $userId],
            $guard,
            $tenant,
            $this->origin(),
            $chatId,
            $summary['title'],
            $summary['summary'],
            $summary['fields'],
            $now,
            $now + max(1, (int) ($this->config['ttl'] ?? 600)),
        );

        $existing = null;
        $limit = false;
        $failed = false;
        $maxUser = max(1, (int) ($this->config['max_pending_per_user'] ?? 10));
        $maxChat = max(1, (int) ($this->config['max_per_chat'] ?? 2));

        $indexed = $this->store->updateIndex(
            $this->ownerKeyOf($confirmation),
            function (array $entries) use ($confirmation, $now, $maxUser, $maxChat, &$existing, &$limit, &$failed): array {
                $live = [];
                $inChat = 0;

                foreach ($entries as $entry) {
                    $other = $entry['expires_at'] < $now ? null : $this->store->read($entry['id']);

                    if ($other === null || $other->state !== PendingConfirmation::PENDING) {
                        continue;
                    }

                    $live[] = $entry;

                    if ($confirmation->chatId !== null && $other->chatId === $confirmation->chatId) {
                        $inChat++;
                    }

                    // The same change of the same user is never proposed twice while one is pending: in a chat, and
                    // without a chat id (PHP / queue callers) too.
                    if (($confirmation->chatId === null || $other->chatId === $confirmation->chatId)
                        && $other->toolHash === $confirmation->toolHash && $other->payloadSha256() === $confirmation->payloadSha256()) {
                        $existing = $other;
                    }
                }

                if ($existing !== null) {
                    return $live;
                }

                if (count($live) >= $maxUser || $inChat >= $maxChat) {
                    $limit = true;

                    return $live;
                }

                if (! $this->store->write($confirmation, $this->ttl() + $this->retain())) {
                    $failed = true;

                    return $live;
                }

                $live[] = ['id' => $confirmation->id, 'expires_at' => $confirmation->expiresAt];

                return $live;
            },
        );

        if ($existing instanceof PendingConfirmation) {
            return $existing;
        }

        if ($limit) {
            throw $this->refused(ConfirmationRefused::TOO_MANY_PENDING, null, $userId);
        }

        if (! $indexed || $failed) {
            $this->store->forget($confirmation->id);

            throw $this->refused(ConfirmationRefused::STORE_UNAVAILABLE, null, $userId);
        }

        $this->audit->writeProposed([
            'confirmation_id' => $confirmation->id,
            'chat_id' => $chatId,
            'user_id' => $userId,
            'guard' => $guard,
            'tenant' => $tenant,
            'tool' => $definition->name,
            'slug' => $definition->slug,
            'tool_hash' => $confirmation->toolHash,
            'manifest_hash' => $confirmation->manifestHash,
            'method' => $confirmation->method,
            // The route TEMPLATE and the field NAMES; the values only as a keyed digest.
            'uri' => $definition->binding['uri'],
            'fields' => array_column($confirmation->fields, 'name'),
            'payload_hmac' => $this->signer->payloadHmac($confirmation->canonicalPayload()),
            'tests_signed_off' => ($definition->review['write_signoff']['tests'] ?? false) === true,
            'expires_at' => PendingConfirmation::iso($confirmation->expiresAt),
        ], $confirmation->toView());

        return $confirmation;
    }

    // --------------------------------------------------------------------- read

    /**
     * One confirmation of this context (any state), or null when there is none for it: unknown, other user /
     * guard / tenant / origin, or not trustworthy. A pending one past its expiry is marked `expired` here.
     *
     * @throws ConfirmationRefused writes_disabled, store_unavailable
     */
    public function find(string $id, ?AuthContext $ctx = null): ?PendingConfirmation
    {
        $ctx ??= GuardAuthContext::current();

        try {
            $userId = $this->userIdOf($ctx);
        } catch (ConfirmationRefused) {
            return null;
        }

        $this->guardRuntime($id, $userId);

        try {
            $confirmation = $this->load($id, $ctx, $userId);
        } catch (ConfirmationRefused) {
            return null;
        }

        return $this->expireIfDue($confirmation, $userId);
    }

    /**
     * The pending confirmations of this context that can still be confirmed, oldest first.
     *
     * @return list<PendingConfirmation>
     *
     * @throws ConfirmationRefused writes_disabled, store_unavailable
     */
    public function pending(?AuthContext $ctx = null): array
    {
        $ctx ??= GuardAuthContext::current();

        try {
            $userId = $this->userIdOf($ctx);
        } catch (ConfirmationRefused) {
            return [];
        }

        $this->guardRuntime(null, $userId);

        try {
            $owner = $this->ownerKeyFor($ctx);
        } catch (\Throwable) {
            return [];
        }

        $now = $this->now();
        $out = [];

        foreach ($this->store->indexEntries($owner) as $entry) {
            if ($entry['expires_at'] < $now) {
                continue;
            }

            $confirmation = $this->store->read($entry['id']);

            if ($confirmation !== null && $confirmation->state === PendingConfirmation::PENDING && $confirmation->expiresAt >= $now && $this->owns($confirmation, $ctx)) {
                $out[] = $confirmation;
            }
        }

        usort($out, static fn (PendingConfirmation $a, PendingConfirmation $b): int => $a->createdAt <=> $b->createdAt);

        return $out;
    }

    // ------------------------------------------------------------------ confirm

    /**
     * Confirms the exact payload that was proposed (there is no payload parameter, by design). Dispatches the
     * host route at most once; a repeat returns the stored outcome with `replayed`.
     *
     * @throws ConfirmationRefused
     */
    public function confirm(string $id, ?AuthContext $ctx = null): ConfirmationOutcome
    {
        $ctx ??= GuardAuthContext::current();
        $userId = $this->userIdOf($ctx);

        // 1. Never from inside a tool call or while a chat is running in this process.
        if ($this->scope->isActive() || $this->scope->chatActive()) {
            throw $this->refused(ConfirmationRefused::RECURSIVE, $id, $userId);
        }

        // 2. The runtime switch and the store (no state change: switching back on makes it confirmable again).
        $this->guardRuntime($id, $userId);

        // The kill switch is checked BEFORE the claim: refusing here leaves the confirmation pending.
        if (! $this->gateway->enabled()) {
            throw $this->refused(ConfirmationRefused::EXECUTION_DISABLED, $id, $userId);
        }

        // 3 + 4 + 5 outside the lock (read only): a stranger never touches the lock, a replay never waits for it.
        $confirmation = $this->load($id, $ctx, $userId);
        $early = $this->settled($confirmation, $userId);

        if ($early !== null) {
            return $early;
        }

        try {
            $lock = $this->store->lock($id);
            $locked = $lock->get();
        } catch (\Throwable) {
            throw $this->refused(ConfirmationRefused::STORE_UNAVAILABLE, $id, $userId);
        }

        if (! $locked) {
            throw $this->refused(ConfirmationRefused::IN_PROGRESS, $id, $userId);
        }

        $tool = null;
        $claimed = null;

        try {
            // The compare-and-set: everything is read again under the lock.
            $confirmation = $this->load($id, $ctx, $userId);
            $early = $this->settled($confirmation, $userId);

            if ($early !== null) {
                return $early;
            }

            $now = $this->now();

            // 6. Expiry.
            if ($now > $confirmation->expiresAt) {
                $this->expire($confirmation, $userId);

                throw new ConfirmationRefused(ConfirmationRefused::EXPIRED);
            }

            // 7. The tool is still published, visible and unchanged; the payload still validates.
            $tool = $this->currentTool($confirmation);

            if ($tool === null) {
                $this->write($confirmation->with(['state' => PendingConfirmation::INVALIDATED, 'finishedAt' => $now]), $this->remaining($confirmation));
                $this->unindex($confirmation);

                throw $this->refused(ConfirmationRefused::CONTEXT_CHANGED, $id, $userId);
            }

            // 8. Claim: the persisted in_flight state is the real claim.
            $claimed = $confirmation->with(['state' => PendingConfirmation::IN_FLIGHT, 'claimedAt' => $now]);

            if (! $this->store->write($claimed, $this->remaining($confirmation))) {
                throw $this->refused(ConfirmationRefused::STORE_UNAVAILABLE, $id, $userId);
            }
        } finally {
            try {
                $lock->release();
            } catch (\Throwable) {
            }
        }

        $this->audit->writeConfirmed([
            'confirmation_id' => $id,
            'user_id' => $userId,
            'guard' => $claimed->guard,
            'tool' => $claimed->tool,
            'slug' => $claimed->slug,
            'waited_ms' => max(0, $this->now() - $claimed->createdAt) * 1000,
        ], $claimed->toView());

        // The single dispatch. Whatever happens, the record is never put back to `pending`.
        try {
            $result = $this->gateway->executeWrite(ClaimedWrite::issue($this->claimSecret, $tool, $claimed->payload, $id), $ctx);
        } catch (\Throwable) {
            $result = ToolResult::error('server_error', 'The request failed.')->performed('unknown');
        }

        $performed = in_array($result->meta['performed'] ?? null, PendingConfirmation::PERFORMED, true) ? (string) $result->meta['performed'] : 'unknown';
        $result = $result->performed($performed);

        $done = $claimed->with([
            'state' => PendingConfirmation::COMPLETED,
            'finishedAt' => $this->now(),
            'result' => $result->toArray(),
            'performed' => $performed,
        ]);

        // Only the claimer writes an in_flight record, so no lock is needed here.
        if (! $this->store->write($done, $this->retain())) {
            // The record stays in_flight and reports outcome_unknown later: never re-run.
            $this->logError('could not store the outcome of confirmation '.$id);
        }

        $this->unindex($claimed);

        $this->audit->writeExecuted([
            'confirmation_id' => $id,
            'user_id' => $userId,
            'tool' => $done->tool,
            'slug' => $done->slug,
            'status' => $result->status,
            'http_status' => $result->httpStatus,
            'performed' => $performed,
            'duration_ms' => $result->durationMs,
            'response_bytes' => $result->meta['response_bytes'] ?? 0,
            'truncated' => $result->truncated,
        ], $done->toView());

        return new ConfirmationOutcome($done, $result, $performed, false);
    }

    // ------------------------------------------------------------------- cancel

    /**
     * Cancels a pending confirmation of this context. Repeating it is harmless.
     *
     * @param  string  $via  `php` or `http` (audit only)
     *
     * @throws ConfirmationRefused not_found, in_progress / already_confirmed (once dispatched)
     */
    public function cancel(string $id, ?AuthContext $ctx = null, string $via = 'php'): PendingConfirmation
    {
        $ctx ??= GuardAuthContext::current();
        $userId = $this->userIdOf($ctx);
        $this->guardRuntime($id, $userId);
        $this->load($id, $ctx, $userId);

        try {
            $lock = $this->store->lock($id);
            $locked = $lock->get();
        } catch (\Throwable) {
            throw $this->refused(ConfirmationRefused::STORE_UNAVAILABLE, $id, $userId);
        }

        if (! $locked) {
            throw $this->refused(ConfirmationRefused::IN_PROGRESS, $id, $userId);
        }

        try {
            $confirmation = $this->load($id, $ctx, $userId);

            switch ($confirmation->state) {
                case PendingConfirmation::IN_FLIGHT:
                    throw $this->refused(ConfirmationRefused::IN_PROGRESS, $id, $userId);
                case PendingConfirmation::COMPLETED:
                    throw new ConfirmationRefused(ConfirmationRefused::ALREADY_CONFIRMED);
                case PendingConfirmation::PENDING:
                    if ($this->now() > $confirmation->expiresAt) {
                        return $this->expire($confirmation, $userId);
                    }

                    $cancelled = $confirmation->with(['state' => PendingConfirmation::CANCELLED, 'finishedAt' => $this->now()]);

                    if (! $this->store->write($cancelled, $this->remaining($confirmation))) {
                        throw $this->refused(ConfirmationRefused::STORE_UNAVAILABLE, $id, $userId);
                    }

                    $this->unindex($confirmation);
                    $this->audit->writeCancelled(['confirmation_id' => $id, 'user_id' => $userId, 'via' => $via], $cancelled->toView());

                    return $cancelled;
                default:
                    // cancelled / expired / invalidated: already settled, same answer.
                    return $confirmation;
            }
        } finally {
            try {
                $lock->release();
            } catch (\Throwable) {
            }
        }
    }

    // ------------------------------------------------------------------ helpers

    /**
     * Steps 3 and 4: the record of $id if it is trustworthy and belongs to this context, else not_found.
     *
     * @throws ConfirmationRefused
     */
    private function load(string $id, AuthContext $ctx, string $userId): PendingConfirmation
    {
        $tampered = false;
        $confirmation = ConfirmationStore::validId($id) ? $this->store->read($id, $tampered) : null;

        if ($confirmation === null) {
            throw $this->refused(ConfirmationRefused::NOT_FOUND, ConfirmationStore::validId($id) ? $id : null, $userId, null, $tampered ? 'tampered' : 'not_found');
        }

        if (! $this->owns($confirmation, $ctx)) {
            // Indistinguishable from a missing id, so existence is not revealed.
            throw $this->refused(ConfirmationRefused::NOT_FOUND, $id, $userId, null, 'wrong_owner');
        }

        return $confirmation;
    }

    /**
     * Step 5: a completed confirmation replays its stored outcome; the other settled states refuse.
     * null = pending, go on.
     *
     * @throws ConfirmationRefused
     */
    private function settled(PendingConfirmation $c, string $userId): ?ConfirmationOutcome
    {
        switch ($c->state) {
            case PendingConfirmation::COMPLETED:
                $result = ToolResult::fromArray($c->result ?? ['ok' => false, 'status' => 'server_error']);
                $performed = $c->performed ?? 'unknown';

                return new ConfirmationOutcome($c, $result->performed($performed), $performed, true);
            case PendingConfirmation::IN_FLIGHT:
                $timeout = max(1, (int) ($this->config['in_flight_timeout'] ?? 120));

                if ($this->now() - (int) $c->claimedAt >= $timeout) {
                    throw $this->refused(ConfirmationRefused::OUTCOME_UNKNOWN, $c->id, $userId);
                }

                throw $this->refused(ConfirmationRefused::IN_PROGRESS, $c->id, $userId);
            case PendingConfirmation::CANCELLED:
                throw new ConfirmationRefused(ConfirmationRefused::CANCELLED);
            case PendingConfirmation::EXPIRED:
                throw new ConfirmationRefused(ConfirmationRefused::EXPIRED);
            case PendingConfirmation::INVALIDATED:
                throw new ConfirmationRefused(ConfirmationRefused::INVALIDATED);
        }

        return null;
    }

    /**
     * Step 7: the tool as it is published NOW, if it is visible, unchanged since the proposal and the stored
     * payload still validates against its schema; otherwise null.
     */
    private function currentTool(PendingConfirmation $c): ?ToolDefinition
    {
        try {
            $tool = $this->registry->find($c->tool);

            if ($tool === null || ! $tool->isWrite() || ! hash_equals($c->toolHash, $tool->hash())) {
                return null;
            }

            $payload = $this->validator->validate($tool->inputSchema, $c->payload, $tool->binding['path_params']);

            if (PendingConfirmation::canonicalJson($payload) !== $c->canonicalPayload()
                || $this->factory->path($tool, $payload) !== $c->path
                || $tool->binding['method'] !== $c->method) {
                return null;
            }

            return $tool;
        } catch (\Throwable) {
            return null;
        }
    }

    /**
     * Marks a pending confirmation past its expiry as `expired`, once (the lock decides who audits it).
     */
    private function expireIfDue(PendingConfirmation $c, string $userId): PendingConfirmation
    {
        if ($c->state !== PendingConfirmation::PENDING || $this->now() <= $c->expiresAt) {
            return $c;
        }

        try {
            $lock = $this->store->lock($c->id);

            if (! $lock->get()) {
                return $c->with(['state' => PendingConfirmation::EXPIRED]);
            }
        } catch (\Throwable) {
            return $c->with(['state' => PendingConfirmation::EXPIRED]);
        }

        try {
            $fresh = $this->store->read($c->id);

            return $fresh !== null && $fresh->state === PendingConfirmation::PENDING ? $this->expire($fresh, $userId) : ($fresh ?? $c);
        } finally {
            try {
                $lock->release();
            } catch (\Throwable) {
            }
        }
    }

    /**
     * pending -> expired (caller holds the lock and has checked the state).
     */
    private function expire(PendingConfirmation $c, string $userId): PendingConfirmation
    {
        $expired = $c->with(['state' => PendingConfirmation::EXPIRED, 'finishedAt' => $this->now()]);
        $this->write($expired, $this->remaining($c));
        $this->unindex($c);
        $this->audit->writeExpired([
            'confirmation_id' => $c->id,
            'user_id' => $c->user['id'],
            'expired_at' => PendingConfirmation::iso($c->expiresAt),
        ], $expired->toView());

        return $expired;
    }

    /**
     * Steps 2: the runtime switch and the store.
     *
     * @throws ConfirmationRefused
     */
    private function guardRuntime(?string $id, string $userId): void
    {
        if (! ($this->allowWrites)()) {
            throw $this->refused(ConfirmationRefused::WRITES_DISABLED, $id, $userId);
        }

        if (! $this->store->usable()) {
            throw $this->refused(ConfirmationRefused::STORE_UNAVAILABLE, $id, $userId);
        }
    }

    /**
     * Audits a refusal (field: reason only) and builds the exception to throw.
     */
    private function refused(string $status, ?string $id, ?string $userId, ?string $message = null, ?string $reason = null): ConfirmationRefused
    {
        $audited = [
            ConfirmationRefused::NOT_FOUND, ConfirmationRefused::CONTEXT_CHANGED, ConfirmationRefused::WRITES_DISABLED,
            ConfirmationRefused::STORE_UNAVAILABLE, ConfirmationRefused::EXECUTION_DISABLED, ConfirmationRefused::TOO_MANY_PENDING, ConfirmationRefused::PAYLOAD_TOO_LARGE,
            ConfirmationRefused::INVALID_ARGUMENTS, ConfirmationRefused::IN_PROGRESS, ConfirmationRefused::OUTCOME_UNKNOWN,
            ConfirmationRefused::RECURSIVE,
        ];

        if (in_array($status, $audited, true)) {
            $this->audit->writeRefused(['confirmation_id' => $id, 'user_id' => $userId, 'reason' => $reason ?? $status]);
        }

        return new ConfirmationRefused($status, $message ?? '');
    }

    private function write(PendingConfirmation $c, int $ttl): void
    {
        if (! $this->store->write($c, $ttl)) {
            $this->logError('could not update confirmation '.$c->id);
        }
    }

    private function unindex(PendingConfirmation $c): void
    {
        $this->store->updateIndex($this->ownerKeyOf($c), static fn (array $entries): array => array_values(array_filter(
            $entries,
            static fn (array $e): bool => $e['id'] !== $c->id,
        )));
    }

    private function logError(string $message): void
    {
        try {
            Log::error('ai_assistant.confirmation: '.$message);
        } catch (\Throwable) {
        }
    }

    private function ownerKeyOf(PendingConfirmation $c): string
    {
        return $this->store->ownerKey($c->user['class'], $c->user['id'], $c->guard, $c->tenant);
    }

    private function ownerKeyFor(AuthContext $ctx): string
    {
        $user = $ctx->user();

        return $this->store->ownerKey(get_class($user), (string) $user->getAuthIdentifier(), $this->guardOf($ctx), $this->tenantOf($ctx, false));
    }

    /**
     * Step 4: user class + id, guard, tenant and origin equal the bound values.
     */
    private function owns(PendingConfirmation $c, AuthContext $ctx): bool
    {
        try {
            $user = $ctx->user();

            return $c->user['class'] === get_class($user)
                && $c->user['id'] === (string) $user->getAuthIdentifier()
                && $c->guard === $this->guardOf($ctx)
                && $c->tenant === $this->tenantOf($ctx, false)
                && $c->origin === $this->origin();
        } catch (\Throwable) {
            return false;
        }
    }

    private function guardOf(AuthContext $ctx): string
    {
        return $ctx->guard() ?? $this->defaultGuard;
    }

    /**
     * @throws ConfirmationRefused tenant_unresolved when $strict
     */
    private function tenantOf(AuthContext $ctx, bool $strict): ?string
    {
        try {
            $tenant = $this->tenants->resolve($ctx);

            if ($tenant !== null && (! is_string($tenant) || $tenant === '')) {
                throw new \UnexpectedValueException('invalid tenant');
            }

            return $tenant;
        } catch (\Throwable $e) {
            if ($e instanceof ConfirmationRefused) {
                throw $e;
            }

            if ($strict) {
                throw new ConfirmationRefused(ConfirmationRefused::TENANT_UNRESOLVED);
            }

            // Never equal to a bound tenant (those are null or non-empty strings).
            return '';
        }
    }

    /**
     * Scheme + host of the outer HTTP request, else of app.url (console, queue).
     */
    private function origin(): string
    {
        $app = function_exists('app') ? app() : Container::getInstance();
        $outer = null;

        // An application that cannot tell is treated as console: a request only counts once the router matched it.
        $console = ! method_exists($app, 'runningInConsole') || $app->runningInConsole();

        if ($app->bound('request')) {
            $request = $app->make('request');

            if ($request instanceof Request && ! ($console && $request->route() === null)) {
                $outer = $request;
            }
        }

        return $this->factory->origin($outer, $this->appUrl);
    }

    private function userIdOf(AuthContext $ctx): string
    {
        try {
            return (string) $ctx->user()->getAuthIdentifier();
        } catch (NoAuthenticatedUser) {
            throw new ConfirmationRefused(ConfirmationRefused::NOT_FOUND);
        }
    }

    private function now(): int
    {
        return Carbon::now()->getTimestamp();
    }

    private function ttl(): int
    {
        return max(1, (int) ($this->config['ttl'] ?? 600));
    }

    private function retain(): int
    {
        return max(1, (int) ($this->config['retain'] ?? 86400));
    }

    /**
     * Seconds the cache should still keep a record: until its expiry plus the retention.
     */
    private function remaining(PendingConfirmation $c): int
    {
        return max(1, $c->expiresAt + $this->retain() - $this->now());
    }
}
