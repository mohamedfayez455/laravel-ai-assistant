<?php

declare(strict_types=1);

namespace MohamedFayez\AiAssistant\Discovery\Analyzers;

use MohamedFayez\AiAssistant\Discovery\AnalysisContext;
use MohamedFayez\AiAssistant\Discovery\Contracts\Analyzer;
use MohamedFayez\AiAssistant\Discovery\OperationDraft;
use MohamedFayez\AiAssistant\Domain\Citation;
use MohamedFayez\AiAssistant\Domain\EntryPoint;
use MohamedFayez\AiAssistant\Domain\Evidence;
use MohamedFayez\AiAssistant\Domain\EvidenceCategory;

/**
 * Reads authentication and authorization signals from route middleware.
 *
 * Authentication is reported as authentication ONLY — never as proof of
 * ownership. When entry points of one operation disagree on their auth posture,
 * that contradiction is surfaced as a conflict.
 */
final class MiddlewareAnalyzer implements Analyzer
{
    private const AUTH_MIDDLEWARE = ['auth', 'auth:sanctum', 'auth:api', 'auth:web', 'auth.basic'];

    public function analyze(OperationDraft $draft, AnalysisContext $context): void
    {
        foreach ($draft->entryPoints as $entry) {
            if ($this->hasAuth($entry->middleware)) {
                $draft->addEvidence(Evidence::fact(
                    EvidenceCategory::Authentication,
                    'Route requires authentication (middleware: '.implode(', ', $this->authMiddleware($entry->middleware)).'). Authentication only — not proof of ownership.',
                    [new Citation(file: 'route', method: $entry->handlerKey())],
                ));
            }

            foreach ($entry->middleware as $mw) {
                if (str_starts_with($mw, 'can:')) {
                    $ability = substr($mw, 4);
                    $draft->addEvidence(Evidence::fact(
                        EvidenceCategory::Authorization,
                        "Route authorizes ability '{$ability}' at the HTTP layer (middleware can:{$ability}).",
                        [new Citation(file: 'route', method: $entry->handlerKey())],
                    ));
                }
            }
        }

        if (! $this->anyAuth($draft) && $draft->entryPoints !== []) {
            $draft->addEvidence(Evidence::unknown(
                EvidenceCategory::Authentication,
                'No authentication middleware detected on any entry point.',
            ));
        }

        $this->detectAuthConflict($draft);
    }

    /**
     * Flag entry points of one draft that disagree on authentication. Public so
     * the engine can re-run it after merging drafts (per-draft analysis cannot
     * see a protected/open mismatch that only appears once routes are merged).
     */
    public function detectAuthConflict(OperationDraft $draft): void
    {
        $authState = [];
        $citations = [];
        foreach ($draft->entryPoints as $entry) {
            $authState[$this->entryKey($entry)] = $this->hasAuth($entry->middleware);
            $citations[] = new Citation(file: 'route', method: $entry->handlerKey());
        }

        if (count($authState) < 2) {
            return;
        }

        $values = array_unique(array_values($authState));

        if (count($values) > 1) {
            $protectedKeys = array_keys(array_filter($authState));
            $openKeys = array_keys(array_filter($authState, static fn (bool $v): bool => ! $v));

            $draft->addEvidence(Evidence::conflict(
                EvidenceCategory::Authentication,
                'Merged entry points disagree on authentication: protected ['.implode(', ', $protectedKeys).'] vs open ['.implode(', ', $openKeys).']. Review before treating as one operation.',
                $citations,
            ));
        }
    }

    /**
     * @param  list<string>  $middleware
     */
    private function hasAuth(array $middleware): bool
    {
        return $this->authMiddleware($middleware) !== [];
    }

    /**
     * @param  list<string>  $middleware
     * @return list<string>
     */
    private function authMiddleware(array $middleware): array
    {
        return array_values(array_filter($middleware, function (string $mw): bool {
            foreach (self::AUTH_MIDDLEWARE as $needle) {
                if ($mw === $needle || str_starts_with($mw, 'auth:')) {
                    return true;
                }
            }

            return false;
        }));
    }

    private function anyAuth(OperationDraft $draft): bool
    {
        foreach ($draft->evidenceInCategory(EvidenceCategory::Authentication) as $evidence) {
            if (! $evidence->isUnknown()) {
                return true;
            }
        }

        return false;
    }

    private function entryKey(EntryPoint $entry): string
    {
        return $entry->signature();
    }
}
