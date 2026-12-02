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
        private readonly CodebaseIndex $index,
        private readonly bool $ignoreVendor = true,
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
                $this->skip($route, 'Controller not found in scan paths (vendor/framework or outside app).');

                continue;
            }

            $drafts[$handler] ??= $this->newDraft($route);
            $draft = $drafts[$handler];
            $draft->routes[] = $route;
            $draft->entryPoints[] = $this->entryPoint($route);
        }

        foreach ($drafts as $handler => $draft) {
            $this->recordEntryPointEvidence($draft, $handler);
        }

        return array_values($drafts);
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
        $slug = $this->slugFor($route);
        $draft = new OperationDraft($slug);
        $draft->title = Str::headline(str_replace(['.', '-', '_'], ' ', $slug));
        $draft->description = $this->description($route, $draft->title);

        return $draft;
    }

    private function recordEntryPointEvidence(OperationDraft $draft, string $handler): void
    {
        $class = $draft->routes[0]->controllerClass;
        $parsed = $class !== null ? $this->index->find($class) : null;
        $method = $draft->routes[0]->controllerMethod;
        $citation = $parsed !== null
            ? new Citation(
                file: $parsed->file,
                class: $parsed->fqcn,
                method: $method,
                lineStart: $method !== null ? $parsed->method($method)?->getStartLine() : null,
                lineEnd: $method !== null ? $parsed->method($method)?->getEndLine() : null,
            )
            : new Citation(file: 'unknown', class: $class, method: $method);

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
        $short = Str::of($route->controllerClass ?? 'operation')
            ->afterLast('\\')
            ->replaceLast('Controller', '')
            ->toString();
        $resource = Str::snake($short !== '' ? $short : 'operation');

        $method = $route->controllerMethod ?? 'invoke';

        if ($method === '__invoke') {
            return Str::slug(Str::snake($short !== '' ? $short : 'operation'), '-');
        }

        $action = self::ACTION_ALIASES[$method] ?? Str::snake($method);

        return $resource.'.'.$action;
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
