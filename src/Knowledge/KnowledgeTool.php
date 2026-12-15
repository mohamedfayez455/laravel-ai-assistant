<?php

declare(strict_types=1);

namespace MohamedFayez\AiAssistant\Knowledge;

use MohamedFayez\AiAssistant\Audit\AuditLogger;
use MohamedFayez\AiAssistant\Contracts\Runtime\AuthContext;
use MohamedFayez\AiAssistant\Execution\ArgumentValidator;
use MohamedFayez\AiAssistant\Execution\Exceptions\InvalidArguments;
use MohamedFayez\AiAssistant\Execution\Exceptions\NoAuthenticatedUser;
use MohamedFayez\AiAssistant\Execution\ToolResult;
use MohamedFayez\AiAssistant\Knowledge\Exceptions\KnowledgeUnavailable;
use MohamedFayez\AiAssistant\Knowledge\Exceptions\TenantUnresolved;
use MohamedFayez\AiAssistant\Tools\BuiltinTool;

/**
 * The built-in, read-only `search_knowledge` chat tool (ADR 0012 section 4). Handled in-process: it
 * never goes through the execution gateway and runs no host code other than Gate abilities.
 * The input schema has no tenant argument; the tenant comes from the TenantResolver only.
 */
final class KnowledgeTool
{
    public const NAME = 'search_knowledge';

    private const HARD_MAX_LIMIT = 10;

    public function __construct(
        private KnowledgeManager $manager,
        private ArgumentValidator $validator,
        private AuditLogger $audit,
    ) {}

    public function spec(): BuiltinTool
    {
        return new BuiltinTool(
            self::NAME,
            "Search the organisation's help and policy documents visible to this user (how-to guides, policies, FAQs). Returns short excerpts with sources. Read-only; it does not access the user's records.",
            [
                'type' => 'object',
                'additionalProperties' => false,
                'required' => ['query'],
                'properties' => [
                    'query' => ['type' => 'string', 'maxLength' => 300],
                    'limit' => ['type' => 'integer'],
                ],
            ],
        );
    }

    public function availableFor(AuthContext $ctx): bool
    {
        return $this->manager->availableFor($ctx);
    }

    /**
     * `meta['sources']` carries the cited excerpts (ref, source, title, heading, chunk_id) and
     * `meta['excerpts']` how many refs were used; neither is shown to the model.
     *
     * @param  mixed  $input
     * @param  int  $refOffset  refs already used earlier in this chat (K numbering continues)
     */
    public function handle($input, AuthContext $ctx, ?string $chatId = null, int $refOffset = 0): ToolResult
    {
        $started = hrtime(true);

        try {
            $args = $this->validator->validate($this->spec()->inputSchema, $input);
        } catch (InvalidArguments $e) {
            $this->auditInvalid($ctx, $chatId);

            return ToolResult::error('invalid_arguments', $e->getMessage())->with($this->elapsed($started));
        }

        $query = trim((string) $args['query']);
        $limit = isset($args['limit']) ? max(1, min((int) $args['limit'], self::HARD_MAX_LIMIT)) : null;

        try {
            $results = $this->manager->searchFor($query, $ctx, $limit, 'chat', $chatId)->withRefOffset($refOffset);
        } catch (NoAuthenticatedUser) {
            return ToolResult::error('unauthenticated')->with($this->elapsed($started));
        } catch (TenantUnresolved) {
            return ToolResult::error('tenant_unresolved', 'Knowledge search is not available for this user.')->with($this->elapsed($started));
        } catch (KnowledgeUnavailable $e) {
            return ToolResult::error($e->status(), 'Knowledge search is not available.')->with($this->elapsed($started));
        }

        $sources = [];
        foreach ($results->hits as $i => $hit) {
            $sources[] = ['ref' => 'K'.($refOffset + $i + 1), 'source' => $hit->source, 'title' => $hit->title, 'heading' => $hit->heading, 'chunk_id' => $hit->chunkId];
        }

        $result = new ToolResult(true, 'ok', 0, $results->toArray());

        return $result->with($this->elapsed($started), ['sources' => $sources, 'excerpts' => count($sources)]);
    }

    private function elapsed(int $started): int
    {
        return (int) round((hrtime(true) - $started) / 1e6);
    }

    private function auditInvalid(AuthContext $ctx, ?string $chatId): void
    {
        try {
            $userId = $ctx->user()->getAuthIdentifier();
        } catch (\Throwable) {
            $userId = null;
        }

        $this->audit->knowledgeSearched([
            'chat_id' => $chatId,
            'user_id' => $userId,
            'guard' => $ctx->guard(),
            'tenant' => null,
            'via' => 'chat',
            'status' => 'invalid_arguments',
            'query_terms' => 0,
            'results' => 0,
            'refs' => [],
            'partitions' => [],
            'duration_ms' => 0,
        ]);
    }
}
