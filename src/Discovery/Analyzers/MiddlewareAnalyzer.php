<?php

declare(strict_types=1);

namespace MohamedFayez\AiAssistant\Discovery\Analyzers;

use MohamedFayez\AiAssistant\Analysis\CodebaseIndex;
use MohamedFayez\AiAssistant\Discovery\AnalysisContext;
use MohamedFayez\AiAssistant\Discovery\Contracts\Analyzer;
use MohamedFayez\AiAssistant\Discovery\OperationDraft;
use MohamedFayez\AiAssistant\Domain\Citation;
use MohamedFayez\AiAssistant\Domain\EntryPoint;
use MohamedFayez\AiAssistant\Domain\Evidence;
use MohamedFayez\AiAssistant\Domain\EvidenceCategory;
use MohamedFayez\AiAssistant\Domain\EvidenceStrength;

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

    /** Guard names that mean "anyone, logged in or not" when listed in `auth:a,b`. */
    private const GUEST_GUARDS = ['guest', 'guests', 'public', 'anonymous', 'optional'];

    /** Guard names that identify a staff/back-office audience. */
    private const STAFF_GUARDS = ['admin', 'admins', 'staff', 'backoffice', 'dashboard'];

    /** Role names (role:/permission-package middleware) that identify a staff audience. */
    private const STAFF_ROLES = ['admin', 'admins', 'administrator', 'superadmin', 'super-admin', 'super_admin', 'staff', 'backoffice'];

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

            $this->recordGuest($draft, $entry->middleware, [new Citation(file: 'route', method: $entry->handlerKey())], 'Route');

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

            $this->recordControllerMiddleware($draft, $entry, $context->index);
        }

        if (! $this->anyAuth($draft) && $draft->entryPoints !== []) {
            $draft->addEvidence(Evidence::unknown(
                EvidenceCategory::Authentication,
                'No authentication middleware detected on any entry point.',
            ));
        }

        $this->detectAuthConflict($draft, $context->index);
    }

    /**
     * Middleware and authorizeResource() declared by the controller itself
     * (constructor, base controllers, HasMiddleware), applied per action.
     */
    private function recordControllerMiddleware(OperationDraft $draft, EntryPoint $entry, CodebaseIndex $index): void
    {
        foreach ($this->controllerMiddleware($entry, $index) as $item) {
            $citation = new Citation(file: $item['file'], class: $item['class'], method: $item['kind'] === 'resource' ? '__construct' : null, lineStart: $item['line']);
            $short = $this->short($item['class']);

            if ($item['kind'] === 'resource') {
                $ability = explode(',', substr($item['name'], 4))[0];
                $draft->addEvidence(Evidence::strong(
                    EvidenceCategory::Authorization,
                    "Controller {$short} authorizes this action via authorizeResource() (policy ability '{$ability}').",
                    [$citation],
                ));

                continue;
            }

            $this->recordGuest($draft, [$item['name']], [$citation], "Controller {$short}");

            if ($this->hasAuth([$item['name']])) {
                $draft->addEvidence(Evidence::fact(
                    EvidenceCategory::Authentication,
                    "Controller {$short} requires authentication (middleware: {$item['name']}). Authentication only — not proof of ownership.",
                    [$citation],
                ));
            } elseif (str_starts_with($item['name'], 'can:')) {
                $ability = substr($item['name'], 4);
                $draft->addEvidence(Evidence::fact(
                    EvidenceCategory::Authorization,
                    "Controller {$short} authorizes ability '{$ability}' via middleware can:{$ability}.",
                    [$citation],
                ));
            }
        }
    }

    /**
     * @return list<array{name: string, kind: string, file: string, class: string, line: int}>
     */
    private function controllerMiddleware(EntryPoint $entry, ?CodebaseIndex $index): array
    {
        if ($index === null || $entry->controllerClass === null || $entry->controllerMethod === null) {
            return [];
        }

        return (new ControllerMiddleware)->forAction($index, $entry->controllerClass, $entry->controllerMethod);
    }

    /**
     * Route middleware plus authentication middleware the controller declares for this entry's action.
     *
     * @return list<string>
     */
    private function effectiveMiddleware(EntryPoint $entry, ?CodebaseIndex $index): array
    {
        $names = $entry->middleware;

        foreach ($this->controllerMiddleware($entry, $index) as $item) {
            if ($item['kind'] === 'middleware') {
                $names[] = $item['name'];
            }
        }

        return $names;
    }

    /**
     * Flag entry points of one draft that disagree on authentication. Public so
     * the engine can re-run it after merging drafts (per-draft analysis cannot
     * see a protected/open mismatch that only appears once routes are merged).
     */
    public function detectAuthConflict(OperationDraft $draft, ?CodebaseIndex $index = null): void
    {
        $authState = [];
        $citations = [];
        foreach ($draft->entryPoints as $entry) {
            $authState[$this->entryKey($entry)] = $this->hasAuth($this->effectiveMiddleware($entry, $index));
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
     * Middleware that really requires a logged-in caller. A guard list containing a
     * guest-like guard (`auth:guest,customer`) accepts unauthenticated callers, so it is excluded.
     *
     * @param  list<string>  $middleware
     * @return list<string>
     */
    private function authMiddleware(array $middleware): array
    {
        return array_values(array_filter($middleware, function (string $mw): bool {
            if ($this->isGuestLike($mw)) {
                return false;
            }

            foreach (self::AUTH_MIDDLEWARE as $needle) {
                if ($mw === $needle || str_starts_with($mw, 'auth:')) {
                    return true;
                }
            }

            return false;
        }));
    }

    /**
     * `auth:guest,customer`, or an optional-authentication middleware (`auth.optional`, `optional-auth`).
     */
    private function isGuestLike(string $mw): bool
    {
        if (str_starts_with($mw, 'auth:')) {
            foreach (explode(',', substr($mw, 5)) as $guard) {
                if (in_array(strtolower(trim($guard)), self::GUEST_GUARDS, true)) {
                    return true;
                }
            }

            return false;
        }

        return preg_match('/^(auth[._-]optional|optional[._-]auth(entication)?|auth[._-]maybe)(:|$)/i', $mw) === 1;
    }

    /**
     * @param  list<string>  $middleware
     * @param  list<Citation>  $citations
     */
    private function recordGuest(OperationDraft $draft, array $middleware, array $citations, string $subject): void
    {
        foreach ($middleware as $mw) {
            if ($this->isGuestLike($mw)) {
                $draft->addEvidence(Evidence::weak(
                    EvidenceCategory::Authentication,
                    "{$subject} accepts a guest guard or optional authentication as an alternative (middleware: {$mw}) — callers may be unauthenticated.",
                    $citations,
                ));
            }
        }
    }

    /**
     * The staff/admin gate (e.g. `auth:admin`, `role:admin`) shared by EVERY entry point, or null.
     */
    public function staffGate(OperationDraft $draft, ?CodebaseIndex $index = null): ?string
    {
        $first = null;

        foreach ($draft->entryPoints as $entry) {
            $marker = null;
            foreach ($this->effectiveMiddleware($entry, $index) as $mw) {
                if ($this->staffMarker($mw)) {
                    $marker = $mw;
                    break;
                }
            }

            if ($marker === null) {
                return null;
            }

            $first ??= $marker;
        }

        return $first;
    }

    private function staffMarker(string $mw): bool
    {
        $mw = strtolower($mw);

        if (str_starts_with($mw, 'auth:')) {
            foreach (explode(',', substr($mw, 5)) as $guard) {
                if (in_array(trim($guard), self::STAFF_GUARDS, true)) {
                    return true;
                }
            }

            return false;
        }

        [$name, $params] = array_pad(explode(':', $mw, 2), 2, '');

        if (preg_match('/^(is[_-]?)?(admin|staff|superadmin|super[_-]admin)$/', $name) === 1) {
            return true;
        }

        if (in_array($name, ['role', 'roles', 'role_or_permission'], true)) {
            foreach (preg_split('/[|,]/', $params) ?: [] as $role) {
                if (in_array(trim($role), self::STAFF_ROLES, true)) {
                    return true;
                }
            }
        }

        return false;
    }

    /**
     * True when the draft carries real authentication evidence (not the guest note, not a conflict).
     */
    private function anyAuth(OperationDraft $draft): bool
    {
        foreach ($draft->evidenceInCategory(EvidenceCategory::Authentication) as $evidence) {
            if ($evidence->strength === EvidenceStrength::VerifiedFact || $evidence->strength === EvidenceStrength::StrongInference) {
                return true;
            }
        }

        return false;
    }

    private function entryKey(EntryPoint $entry): string
    {
        return $entry->signature();
    }

    private function short(string $fqcn): string
    {
        $parts = explode('\\', $fqcn);

        return end($parts) ?: $fqcn;
    }
}
