<?php

declare(strict_types=1);

namespace MohamedFayez\AiAssistant\Discovery;

use MohamedFayez\AiAssistant\Analysis\RouteDefinition;
use MohamedFayez\AiAssistant\Domain\EntryPoint;
use MohamedFayez\AiAssistant\Domain\Evidence;
use MohamedFayez\AiAssistant\Domain\OperationKind;
use MohamedFayez\AiAssistant\Domain\Parameter;

/**
 * Mutable working object for one candidate operation while analyzers enrich it.
 * Finalized into an immutable BusinessOperation by the engine.
 */
final class OperationDraft
{
    public string $kind = OperationKind::Unknown;

    public ?string $title = null;

    public ?string $description = null;

    /** @var list<EntryPoint> */
    public array $entryPoints = [];

    /** @var list<RouteDefinition> */
    public array $routes = [];

    /** @var list<Parameter> */
    public array $parameters = [];

    /** @var list<Evidence> */
    public array $evidence = [];

    /** @var list<string> */
    public array $groupingNotes = [];

    /**
     * Primary domain/service method this operation delegates to, when detected
     * (FQCN::method). Used as a strong signal to merge operations.
     */
    public ?string $primaryServiceMethod = null;

    /** Set when deterministic write/persistence was found on the execution path. */
    public bool $writesData = false;

    /** Set only for confirmed writes (receiver known to be a model/builder); weak/uncertain writes leave it false. */
    public bool $writesDataConfirmed = false;

    /** Set when a destructive write (delete/forceDelete/destroy/truncate) was found. */
    public bool $hasDestructiveWrite = false;

    /**
     * Every delete call found on the analyzed path (ControllerBodyAnalyzer), for the soft-delete verdict (ADR 0015).
     *
     * @var list<array{method: string, receiver: string, variable: ?string, class: ?string, file: string, line: int, depth: int, in_action: bool}>
     */
    public array $deleteSites = [];

    /** Soft-delete verdict; only set for kind = destructive (SoftDeleteAnalyzer). */
    public ?SoftDeleteVerdict $softDelete = null;

    /** Runtime observations that matched this operation (only when traces were ingested; never feeds eligibility). */
    public ?DynamicSummary $dynamic = null;

    public function __construct(public string $slug) {}

    public function addEvidence(Evidence $evidence): void
    {
        $this->evidence[] = $evidence;
    }

    public function addParameter(Parameter $parameter): void
    {
        foreach ($this->parameters as $existing) {
            if ($existing->name === $parameter->name) {
                return; // de-dupe by name; first (strongest-source) wins
            }
        }

        $this->parameters[] = $parameter;
    }

    public function addGroupingNote(string $note): void
    {
        if (! in_array($note, $this->groupingNotes, true)) {
            $this->groupingNotes[] = $note;
        }
    }

    /**
     * @return list<Evidence>
     */
    public function evidenceInCategory(string $category): array
    {
        return array_values(array_filter(
            $this->evidence,
            static fn (Evidence $e): bool => $e->category === $category,
        ));
    }

    /**
     * @return list<string>
     */
    public function controllerClasses(): array
    {
        $classes = [];

        foreach ($this->routes as $route) {
            if ($route->controllerClass !== null) {
                $classes[$route->controllerClass] = true;
            }
        }

        return array_keys($classes);
    }
}
