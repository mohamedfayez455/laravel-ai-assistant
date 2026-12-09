<?php

declare(strict_types=1);

namespace MohamedFayez\AiAssistant\Discovery;

use Illuminate\Support\Str;
use MohamedFayez\AiAssistant\Analysis\CodebaseIndex;
use MohamedFayez\AiAssistant\Analysis\RouteDefinition;
use MohamedFayez\AiAssistant\Domain\Citation;
use MohamedFayez\AiAssistant\Domain\EntryPoint;
use MohamedFayez\AiAssistant\Domain\Evidence;
use MohamedFayez\AiAssistant\Domain\EvidenceCategory;

/**
 * Phase-1 clustering: turn routes into candidate operations using only concrete
 * evidence. The default, safe merge is "routes that share the exact same
 * controller handler are one operation". Different handlers are kept separate.
 *
 * @phpstan-type SkippedRoute array{route: string, reason: string}
 */
final class OperationClusterer
{
    private const ACTION_ALIASES = [
        'index' => 'list',
        'show' => 'get',
        'store' => 'create',
        'update' => 'update',
        'edit' => 'edit',
        'create' => 'new',
        'destroy' => 'delete',
    ];

    /** @var list<SkippedRoute> */
    private array $skipped = [];

    public function __construct(
        private CodebaseIndex $index,
        private bool $ignoreVendor = true,
    ) {}

    /**
     * @param  list<RouteDefinition>  $routes
     * @return list<OperationDraft>
     */
    public function cluster(array $routes): array
    {
        $this->skipped = [];

        /** @var array<string, OperationDraft> $drafts */
        $drafts = [];

        foreach ($routes as $route) {
            $handler = $route->handlerKey();

            if ($route->isClosure || $handler === null) {
                $this->skip($route, 'Closure route — no controller to analyze.');

                continue;
            }

            if ($this->ignoreVendor && ! $this->index->has($route->controllerClass ?? '')) {
                // Composer metadata tells a missing class apart from one living outside the scan paths.
                $this->skip($route, $this->index->composerKnows($route->controllerClass ?? '') === false
                    ? 'controller class not found (dangling route)'
                    : 'vendor controller outside scan paths');

                continue;
            }

            $drafts[$handler] ??= $this->newDraft($route);
            $draft = $drafts[$handler];
            $draft->routes[] = $route;
            $draft->entryPoints[] = $this->entryPoint($route);
        }

        $this->disambiguateSlugs(array_values($drafts));

        foreach ($drafts as $handler => $draft) {
            $draft->title = $this->headline($draft->slug);
            $draft->description = $this->description($draft->routes[0], $draft->title);
            $this->recordEntryPointEvidence($draft, $handler);
        }

        return array_values($drafts);
    }

    /**
     * Slugs are derived from the controller's short name, so two controllers
     * with the same name in different namespaces (Admin\HomeController vs
     * Site\HomeController) would collide. Qualify colliding slugs with the
     * shortest namespace suffix that makes them unique; fall back to the raw
     * method name (same controller, aliased actions), then to a numeric suffix.
     *
     * @param  list<OperationDraft>  $drafts
     */
    private function disambiguateSlugs(array $drafts): void
    {
        /** @var array<string, list<OperationDraft>> $bySlug */
        $bySlug = [];
        foreach ($drafts as $draft) {
            $bySlug[$draft->slug][] = $draft;
        }

        foreach ($bySlug as $slug => $group) {
            if (count($group) < 2) {
                continue;
            }

            $segments = array_map(
                fn (OperationDraft $d): array => $this->namespaceSegments($d->routes[0]->controllerClass ?? ''),
                $group,
            );
            $segments = $this->stripCommonSegments($segments);
            $maxDepth = max(array_map('count', $segments));
            $qualifiers = null;

            for ($depth = 1; $depth <= $maxDepth; $depth++) {
                $candidates = array_map(
                    static fn (array $s): string => implode('.', array_map(
                        static fn (string $part): string => Str::snake($part),
                        array_slice($s, -$depth),
                    )),
                    $segments,
                );

                if (count(array_unique($candidates)) === count($candidates)) {
                    $qualifiers = $candidates;

                    break;
                }
            }

            foreach ($group as $i => $draft) {
                if ($qualifiers !== null && $qualifiers[$i] !== '') {
                    $draft->slug = $qualifiers[$i].'.'.$slug;
                    $draft->addGroupingNote("Slug qualified with namespace '{$qualifiers[$i]}' — another controller with the same name exists.");
                } else {
                    // Same namespace: distinguish by the raw controller method.
                    $draft->slug = $this->resourceOf($draft->routes[0]).'.'.Str::snake((string) $draft->routes[0]->controllerMethod);
                }
            }
        }

        // Final guarantee: globally unique slugs.
        $seen = [];
        foreach ($drafts as $draft) {
            $base = $draft->slug;
            $n = 2;
            while (isset($seen[$draft->slug])) {
                $draft->slug = $base.'-'.$n++;
            }
            $seen[$draft->slug] = true;
        }
    }

    /**
     * Drop leading and trailing namespace segments shared by every colliding
     * controller (e.g. App\\Modules, Controllers\\Site\\Auth) so qualifiers keep only
     * the segments that distinguish them. Never empties a list.
     *
     * @param  list<list<string>>  $segments
     * @return list<list<string>>
     */
    private function stripCommonSegments(array $segments): array
    {
        foreach ([true, false] as $fromEnd) {
            while (true) {
                $edges = array_map(
                    static fn (array $s): string => $fromEnd ? $s[count($s) - 1] : $s[0],
                    array_filter($segments, static fn (array $s): bool => count($s) > 1),
                );

                if (count($edges) !== count($segments) || count(array_unique($edges)) !== 1) {
                    break;
                }

                $segments = array_map(
                    static fn (array $s): array => $fromEnd ? array_slice($s, 0, -1) : array_slice($s, 1),
                    $segments,
                );
            }
        }

        return $segments;
    }

    /**
     * @return list<string>
     */
    private function namespaceSegments(string $fqcn): array
    {
        $parts = explode('\\', ltrim($fqcn, '\\'));
        array_pop($parts); // drop the class name

        return array_values(array_filter($parts, static fn (string $p): bool => $p !== ''));
    }

    private function headline(string $slug): string
    {
        $words = preg_split('/[\s._-]+/', $slug, -1, PREG_SPLIT_NO_EMPTY) ?: [$slug];

        return implode(' ', array_map(static fn (string $w): string => ucfirst($w), $words));
    }

    /**
     * @return list<SkippedRoute>
     */
    public function skipped(): array
    {
        return $this->skipped;
    }

    private function newDraft(RouteDefinition $route): OperationDraft
    {
        // Title/description are set after slug disambiguation in cluster().
        return new OperationDraft($this->slugFor($route));
    }

    private function recordEntryPointEvidence(OperationDraft $draft, string $handler): void
    {
        $class = $draft->routes[0]->controllerClass;
        $parsed = $class !== null ? $this->index->find($class) : null;
        $method = $draft->routes[0]->controllerMethod;
        $resolved = $class !== null && $method !== null ? $this->index->findMethod($class, $method) : null;
        $citation = $resolved !== null
            ? new Citation(
                file: $resolved->class->file,
                class: $resolved->class->fqcn,
                method: $method,
                lineStart: $resolved->method->getStartLine(),
                lineEnd: $resolved->method->getEndLine(),
            )
            : new Citation(file: $parsed?->file ?? 'unknown', class: $class, method: $method);

        $uris = array_map(static fn (EntryPoint $e): string => $e->signature(), $draft->entryPoints);

        $draft->addEvidence(Evidence::fact(
            EvidenceCategory::EntryPoint,
            count($uris) > 1
                ? count($uris).' routes share handler '.$handler.': '.implode(', ', $uris)
                : 'Route '.($uris[0] ?? '').' handled by '.$handler,
            [$citation],
        ));

        if (count($draft->entryPoints) > 1) {
            $draft->addGroupingNote('Merged '.count($draft->entryPoints).' routes: identical controller handler '.$handler.' (verified fact).');
        }
    }

    private function entryPoint(RouteDefinition $route): EntryPoint
    {
        return new EntryPoint(
            type: 'route',
            httpMethods: $route->httpMethods,
            uri: $route->uri,
            name: $route->name,
            controllerClass: $route->controllerClass,
            controllerMethod: $route->controllerMethod,
            isClosure: $route->isClosure,
            middleware: $route->middleware,
        );
    }

    private function slugFor(RouteDefinition $route): string
    {
        $resource = $this->resourceOf($route);
        $method = $route->controllerMethod ?? 'invoke';

        if ($method === '__invoke') {
            return Str::slug($resource, '-');
        }

        $action = self::ACTION_ALIASES[$method] ?? Str::snake($method);

        return $resource.'.'.$action;
    }

    /** Controller short name without the "Controller" suffix, snake_cased. */
    private function resourceOf(RouteDefinition $route): string
    {
        $class = $route->controllerClass ?? 'operation';
        $pos = strrpos($class, '\\');
        $short = $pos === false ? $class : substr($class, $pos + 1);

        if (str_ends_with($short, 'Controller') && $short !== 'Controller') {
            $short = substr($short, 0, -strlen('Controller'));
        }

        return Str::snake($short !== '' ? $short : 'operation');
    }

    private function description(RouteDefinition $route, ?string $title): string
    {
        // Deterministic, no LLM. Advisory only — never an enforcement signal.
        $verb = implode('|', $route->httpMethods);

        return trim(($title ?? 'Operation').' (candidate; '.$verb.' '.$route->uri.').');
    }

    private function skip(RouteDefinition $route, string $reason): void
    {
        $this->skipped[] = [
            'route' => trim(implode('|', $route->httpMethods).' '.$route->uri),
            'reason' => $reason,
        ];
    }
}
