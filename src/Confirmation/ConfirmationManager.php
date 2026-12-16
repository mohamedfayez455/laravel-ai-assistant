<?php

declare(strict_types=1);

namespace MohamedFayez\AiAssistant\Confirmation;

use Illuminate\Container\Container;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Route;
use MohamedFayez\AiAssistant\Audit\AuditLogger;
use MohamedFayez\AiAssistant\Confirmation\Exceptions\ConfirmationRefused;
use MohamedFayez\AiAssistant\Contracts\Runtime\AuthContext;
use MohamedFayez\AiAssistant\Contracts\Runtime\PasswordConfirmationResolver;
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
        private ?DestructiveAuthorizer $destructive = null,
        private ?PasswordConfirmationResolver $passwords = null,
        private ?DestructiveTargetLoader $targets = null,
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

        if ($definition === null) {
            // A destructive tool that is switched off, suspended or not admitted for this user says why (ADR 0015 §3).
            $this->refuseHiddenDestructive($tool, $ctx, $guard, $userId);
        }

        if ($definition === null || ! $definition->isWrite() || ($definition->authGuards() !== [] && ! in_array($guard, $definition->authGuards(), true))) {
            throw $this->refused(ConfirmationRefused::NOT_FOUND, null, $userId, 'Unknown tool.');
        }

        $destructive = $definition->isDestructive();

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
        $target = null;
        $ability = null;
        $ttl = $this->ttl();

        if ($destructive) {
            $soft = (array) ($definition->binding['soft_delete'] ?? []);
            // The payload is keyed by the route placeholder (`user_address`), not by the action's PHP parameter (`$userAddress`).
            $key = $payload[(string) ($soft['placeholder'] ?? '')] ?? null;

            if (! is_scalar($key) || (string) $key === '') {
                throw $this->refused(ConfirmationRefused::INVALID_ARGUMENTS, null, $userId, 'The record to delete is missing.');
            }

            $target = ['model' => (string) $soft['model'], 'param' => (string) $soft['placeholder'], 'key' => (string) $key];
            $this->requireAdmin($ctx, $definition->name, $definition->slug, $target, null, $userId);
            $ability = $this->destructive?->config()->ability();
            $ttl = min($ttl, (int) $this->destructive?->config()->ttl());

            // The admin gate above answered first: a user it refuses learns nothing about the record from this lookup.
            $label = $this->targets?->label($definition, $path, $ctx);

            if ($label !== null) {
                $target['label'] = $label;
            }

            $summary = WriteSummary::destructive($definition, $path, $target['key'], $label);
        } else {
            $summary = WriteSummary::build($definition, $path, $payload);
        }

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
            $now + max(1, $ttl),
            PendingConfirmation::PENDING,
            null,
            null,
            null,
            null,
            false,
            null,
            null,
            $destructive ? PendingConfirmation::KIND_DESTRUCTIVE : PendingConfirmation::KIND_WRITE,
            $target,
            $ability,
        );

        $existing = null;
        $limit = false;
        $failed = false;
        $maxUser = max(1, (int) ($this->config['max_pending_per_user'] ?? 10));
        $maxChat = max(1, (int) ($this->config['max_per_chat'] ?? 2));
        $maxDestructiveUser = $destructive ? $this->destructive->config()->maxPendingPerUser() : 0;
        $maxDestructiveChat = $destructive ? $this->destructive->config()->maxPerChat() : 0;

        $indexed = $this->store->updateIndex(
            $this->ownerKeyOf($confirmation),
            function (array $entries) use ($confirmation, $now, $maxUser, $maxChat, $destructive, $maxDestructiveUser, $maxDestructiveChat, &$existing, &$limit, &$failed): array {
                $live = [];
                $inChat = 0;
                $destructiveUser = 0;
                $destructiveChat = 0;

                foreach ($entries as $entry) {
                    $other = $entry['expires_at'] < $now ? null : $this->store->read($entry['id']);

                    if ($other === null || $other->state !== PendingConfirmation::PENDING) {
                        continue;
                    }

                    $live[] = $entry;

                    if ($confirmation->chatId !== null && $other->chatId === $confirmation->chatId) {
                        $inChat++;
                    }

                    if ($other->isDestructive()) {
                        $destructiveUser++;

                        if ($confirmation->chatId !== null && $other->chatId === $confirmation->chatId) {
                            $destructiveChat++;
                        }
                    }

                    // The same change of the same user is never proposed twice while one is pending: in a chat, and
                    // without a chat id (PHP / queue callers) too. A deletion is deduplicated across chats, always.
                    if (($destructive || $confirmation->chatId === null || $other->chatId === $confirmation->chatId)
                        && $other->toolHash === $confirmation->toolHash && $other->payloadSha256() === $confirmation->payloadSha256()) {
                        $existing = $other;
                    }
                }

                if ($existing !== null) {
                    return $live;
                }

                if (count($live) >= $maxUser || $inChat >= $maxChat
                    || ($destructive && ($destructiveUser >= $maxDestructiveUser || ($confirmation->chatId !== null && $destructiveChat >= $maxDestructiveChat)))) {
                    $limit = true;

                    return $live;
                }

                if (! $this->store->write($confirmation, $this->ttlOf($confirmation) + $this->retain())) {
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
            'tests_signed_off' => ($definition->review[$destructive ? 'destructive_signoff' : 'write_signoff']['tests'] ?? false) === true,
            'expires_at' => PendingConfirmation::iso($confirmation->expiresAt),
        ] + $this->destructiveFields($confirmation, true), $this->view($confirmation));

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

        // Destructive records: the switches, then (unless it already expired, which answers 410 below) the admin gate and
        // the password freshness. All read only: a 423 leaves the record pending and never touches the lock.
        if ($confirmation->isDestructive()) {
            $this->guardDestructiveRuntime($id, $userId);

            if ($this->now() <= $confirmation->expiresAt) {
                $this->destructiveChecks($confirmation, $ctx, $userId);
            }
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
        $passwordAge = null;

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

            // Destructive: everything of the switches, the admin gate and the password is read again under the lock.
            if ($confirmation->isDestructive()) {
                $this->guardDestructiveRuntime($id, $userId);
                $passwordAge = $this->destructiveChecks($confirmation, $ctx, $userId);
            }

            // 7. The tool is still published, visible and unchanged; the payload still validates.
            $tool = $this->currentTool($confirmation);

            if ($tool === null) {
                $this->write($confirmation->with(['state' => PendingConfirmation::INVALIDATED, 'finishedAt' => $now]), $this->remaining($confirmation));
                $this->unindex($confirmation);

                throw $this->refused(ConfirmationRefused::CONTEXT_CHANGED, $id, $userId, null, $confirmation->isDestructive() ? $this->invalidationReason($confirmation) : null);
            }

            // Destructive: at most N confirms per user and hour, counted here (just before the claim) so a 423 retry does not use it up.
            if ($confirmation->isDestructive()) {
                $this->countDestructiveConfirm($confirmation, $id, $userId);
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
        ] + $this->destructiveFields($claimed, true, ['password_confirmed_age_s' => $passwordAge]), $this->view($claimed));

        // The single dispatch. Whatever happens, the record is never put back to `pending`.
        try {
            $result = $this->gateway->executeWrite(ClaimedWrite::issue($this->claimSecret, $tool, $claimed->payload, $id), $ctx);
        } catch (\Throwable) {
            $result = ToolResult::error('server_error', 'The request failed.')->performed('unknown');
        }

        $performed = in_array($result->meta['performed'] ?? null, PendingConfirmation::PERFORMED, true) ? (string) $result->meta['performed'] : 'unknown';
        $result = $result->performed($performed);

        // The delete sentinel tripped (a hard delete was blocked or a SQL DELETE was seen): audit it and suspend the tool.
        if ($claimed->isDestructive() && is_array($result->meta['destructive_violation'] ?? null)) {
            $this->violated($claimed, $result->meta['destructive_violation'], $userId);
        }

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
        ] + $this->destructiveFields($done, true, ['cascaded' => $result->meta['destructive_cascaded'] ?? []], false), $this->view($done));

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
                    $this->audit->writeCancelled(['confirmation_id' => $id, 'user_id' => $userId, 'via' => $via] + $this->destructiveFields($cancelled, false), $this->view($cancelled));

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

            if ($tool === null || ! $tool->isWrite() || $tool->isDestructive() !== $c->isDestructive() || ! hash_equals($c->toolHash, $tool->hash())) {
                return null;
            }

            if ($c->isDestructive() && ($c->target === null || ($tool->binding['soft_delete']['model'] ?? null) !== $c->target['model']
                || ($tool->binding['soft_delete']['placeholder'] ?? null) !== $c->target['param'] || (string) ($c->payload[$c->target['param']] ?? '') !== $c->target['key'])) {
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
        ] + $this->destructiveFields($expired, false), $this->view($expired));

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
    private function refused(string $status, ?string $id, ?string $userId, ?string $message = null, ?string $reason = null, array $details = []): ConfirmationRefused
    {
        $audited = [
            ConfirmationRefused::NOT_FOUND, ConfirmationRefused::CONTEXT_CHANGED, ConfirmationRefused::WRITES_DISABLED,
            ConfirmationRefused::STORE_UNAVAILABLE, ConfirmationRefused::EXECUTION_DISABLED, ConfirmationRefused::TOO_MANY_PENDING, ConfirmationRefused::PAYLOAD_TOO_LARGE,
            ConfirmationRefused::INVALID_ARGUMENTS, ConfirmationRefused::IN_PROGRESS, ConfirmationRefused::OUTCOME_UNKNOWN,
            ConfirmationRefused::RECURSIVE,
            ConfirmationRefused::DESTRUCTIVE_DISABLED, ConfirmationRefused::DESTRUCTIVE_FORBIDDEN, ConfirmationRefused::PASSWORD_CONFIRMATION_REQUIRED,
            ConfirmationRefused::PASSWORD_CONFIRMATION_UNAVAILABLE, ConfirmationRefused::TOO_MANY_DESTRUCTIVE,
        ];

        if (in_array($status, $audited, true)) {
            $this->audit->writeRefused(['confirmation_id' => $id, 'user_id' => $userId, 'reason' => $reason ?? $status]);
        }

        return new ConfirmationRefused($status, $message ?? '', $details);
    }

    // ------------------------------------------------------- destructive tier (ADR 0015)

    /**
     * Is the user's password confirmation fresh right now? For the `password_confirmed` key of the public shape; false for
     * a write, a context without a resolver, or anything that cannot be told. Never throws.
     */
    public function passwordConfirmed(PendingConfirmation $c, ?AuthContext $ctx = null): bool
    {
        if (! $c->isDestructive() || $c->state !== PendingConfirmation::PENDING || $this->passwords === null || $this->destructive === null) {
            return false;
        }

        try {
            $ctx ??= GuardAuthContext::current();

            return $this->passwords->supports($ctx) && $this->passwordAge($ctx) !== null;
        } catch (\Throwable) {
            return false;
        }
    }

    /**
     * The 503 of a destructive confirmation while the tier is switched off (record stays pending).
     *
     * @throws ConfirmationRefused
     */
    private function guardDestructiveRuntime(string $id, string $userId): void
    {
        if ($this->destructive === null || ! $this->destructive->enabled()) {
            throw $this->refused(ConfirmationRefused::DESTRUCTIVE_DISABLED, $id, $userId);
        }
    }

    /**
     * Steps 7 and 8 of ADR 0015 §4, in this order: the admin gate (403), then the password (403 unavailable / 423).
     * Returns how many seconds ago the password was confirmed. Changes nothing.
     *
     * @throws ConfirmationRefused
     */
    private function destructiveChecks(PendingConfirmation $c, AuthContext $ctx, string $userId): int
    {
        $this->requireAdmin($ctx, $c->tool, $c->slug, $c->target ?? ['model' => '', 'param' => '', 'key' => ''], $c->id, $userId);

        if ($this->passwords === null || ! $this->passwords->supports($ctx)) {
            throw $this->refused(ConfirmationRefused::PASSWORD_CONFIRMATION_UNAVAILABLE, $c->id, $userId);
        }

        $age = $this->passwordAge($ctx);

        if ($age === null) {
            throw $this->refused(
                ConfirmationRefused::PASSWORD_CONFIRMATION_REQUIRED,
                $c->id,
                $userId,
                null,
                null,
                [
                    'confirmation_id' => $c->id,
                    'password_timeout' => $this->destructive->config()->passwordTimeout(),
                    'password_confirm_url' => $this->passwordConfirmUrl(),
                ],
            );
        }

        return $age;
    }

    /**
     * Age in seconds of the password confirmation, or null when there is none inside the window.
     */
    private function passwordAge(AuthContext $ctx): ?int
    {
        try {
            $at = $this->passwords?->confirmedAt($ctx);
        } catch (\Throwable) {
            $at = null;
        }

        if ($at === null) {
            return null;
        }

        $age = max(0, $this->now() - $at);

        return $age > $this->destructive->config()->passwordTimeout() ? null : $age;
    }

    private function passwordConfirmUrl(): ?string
    {
        try {
            $name = $this->destructive->config()->passwordConfirmRoute();

            return Route::has($name) ? route($name) : null;
        } catch (\Throwable) {
            return null;
        }
    }

    /**
     * The host's Gate ability: defined (Gate::has first, so a Gate::before hook cannot grant an undefined one) and allowing
     * this user. 403 destructive_forbidden otherwise.
     *
     * @param  array{model: string, param: string, key: string}  $target
     *
     * @throws ConfirmationRefused
     */
    private function requireAdmin(AuthContext $ctx, string $tool, string $slug, array $target, ?string $id, string $userId): void
    {
        $refusal = $this->destructive === null
            ? DestructiveAuthorizer::ABILITY_UNDEFINED
            : $this->destructive->intentRefusal($ctx, new DestructiveIntent($tool, $slug, $target['model'], $target['param'], $target['key'] === '' ? null : $target['key']));

        if ($refusal !== null) {
            throw $this->refused(ConfirmationRefused::DESTRUCTIVE_FORBIDDEN, $id, $userId, null, $refusal);
        }
    }

    /**
     * propose(): a destructive tool that registry->find() hid says why. Returns normally when the name is not (visibly)
     * a destructive tool, so the caller answers `not_found`.
     *
     * @throws ConfirmationRefused
     */
    private function refuseHiddenDestructive(string $name, AuthContext $ctx, string $guard, string $userId): void
    {
        try {
            $raw = $this->registry->lookup($name);
        } catch (\Throwable) {
            return;
        }

        if ($raw === null || ! $raw->isDestructive() || ($raw->authGuards() !== [] && ! in_array($guard, $raw->authGuards(), true))) {
            return;
        }

        if ($this->destructive === null || ! $this->destructive->enabled()) {
            throw $this->refused(ConfirmationRefused::DESTRUCTIVE_DISABLED, null, $userId);
        }

        $why = $this->destructive->toolRefusal($raw);

        if ($why === DestructiveAuthorizer::ABILITY_UNDEFINED) {
            throw $this->refused(ConfirmationRefused::DESTRUCTIVE_FORBIDDEN, null, $userId, null, $why);
        }

        if ($why !== null) {
            throw $this->refused(ConfirmationRefused::CONTEXT_CHANGED, null, $userId, null, $why);
        }
    }

    /**
     * Why a destructive confirmation was invalidated at confirm time: suspended, probe failed, or the tool simply changed.
     */
    private function invalidationReason(PendingConfirmation $c): string
    {
        try {
            $raw = $this->registry->lookup($c->tool);
            $why = $raw !== null && $raw->isDestructive() && $this->destructive !== null ? $this->destructive->toolRefusal($raw) : null;
        } catch (\Throwable) {
            $why = null;
        }

        return in_array($why, [DestructiveAuthorizer::SUSPENDED, DestructiveAuthorizer::PROBE_FAILED], true) ? $why : ConfirmationRefused::CONTEXT_CHANGED;
    }

    /**
     * @throws ConfirmationRefused too_many_destructive (nothing was claimed), store_unavailable
     */
    private function countDestructiveConfirm(PendingConfirmation $c, string $id, string $userId): void
    {
        try {
            $hits = $this->store->hitDestructiveRate($this->ownerKeyOf($c), 3600);
        } catch (\Throwable) {
            throw $this->refused(ConfirmationRefused::STORE_UNAVAILABLE, $id, $userId);
        }

        if ($hits > $this->destructive->config()->confirmsPerHour()) {
            throw $this->refused(ConfirmationRefused::TOO_MANY_DESTRUCTIVE, $id, $userId);
        }
    }

    /**
     * The sentinel tripped during the dispatch of a confirmed deletion: write `destructive_blocked` and suspend the tool until
     * a developer signs it off again.
     *
     * @param  array<string, mixed>  $violation  violation, table, model, blocked
     */
    private function violated(PendingConfirmation $c, array $violation, string $userId): void
    {
        $suspended = false;

        try {
            $suspended = $this->destructive !== null && $this->destructive->suspensions()->suspend($c->slug, (string) ($violation['violation'] ?? 'unknown'));
        } catch (\Throwable) {
        }

        $this->audit->destructiveBlocked([
            'confirmation_id' => $c->id,
            'user_id' => $userId,
            'tool' => $c->tool,
            'slug' => $c->slug,
            'model' => $c->target['model'] ?? null,
            'violation' => $violation['violation'] ?? null,
            'table' => $violation['table'] ?? null,
            // The model class that was blocked (a hook's or cascade's), null for a SQL DELETE.
            'offender' => $violation['model'] ?? null,
            'blocked' => ($violation['blocked'] ?? false) === true,
            'suspended' => $suspended,
        ], $this->view($c));
    }

    /**
     * The audit fields only a destructive record adds (a write's lines stay byte-identical).
     *
     * @param  array<string, mixed>  $extra  Added after the standard ones.
     * @param  bool  $target  model, target_key (unless destructive.log_target_key is off), ability
     * @return array<string, mixed>
     */
    private function destructiveFields(PendingConfirmation $c, bool $target, array $extra = [], bool $ability = true): array
    {
        if (! $c->isDestructive() || $c->target === null) {
            return [];
        }

        $out = ['kind' => PendingConfirmation::KIND_DESTRUCTIVE];

        if ($target) {
            $out['model'] = $c->target['model'];

            if ($this->logTargetKey()) {
                $out['target_key'] = $c->target['key'];
            }

            if ($ability) {
                $out['ability'] = $c->ability;
            }
        }

        return $out + $extra;
    }

    private function logTargetKey(): bool
    {
        return $this->destructive === null || $this->destructive->config()->logTargetKey();
    }

    private function view(PendingConfirmation $c): ConfirmationView
    {
        $keyless = $c->isDestructive() && ! $this->logTargetKey();

        // Keyless views carry a keyed digest instead of the payload's bare sha256 (the payload is just the key).
        return $c->toView($this->logTargetKey(), $keyless && ! $c->redacted ? $this->signer->payloadHmac($c->canonicalPayload()) : ($keyless ? $c->payloadHmac : null));
    }

    private function ttlOf(PendingConfirmation $c): int
    {
        return max(1, $c->expiresAt - $c->createdAt);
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
