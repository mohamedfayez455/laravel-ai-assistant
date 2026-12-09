<?php

declare(strict_types=1);

namespace MohamedFayez\AiAssistant\Discovery\Analyzers;

use MohamedFayez\AiAssistant\Discovery\AnalysisContext;
use MohamedFayez\AiAssistant\Discovery\Contracts\Analyzer;
use MohamedFayez\AiAssistant\Discovery\OperationDraft;
use MohamedFayez\AiAssistant\Domain\Citation;
use MohamedFayez\AiAssistant\Domain\Evidence;
use MohamedFayez\AiAssistant\Domain\EvidenceCategory;
use MohamedFayez\AiAssistant\Domain\OperationKind;

/**
 * Classifies the operation as read / write / destructive from the HTTP verbs and
 * the write side-effects detected in the body. Surfaces verb/behaviour
 * contradictions (e.g. a GET route that writes) as conflicts.
 */
final class ReadWriteClassifier implements Analyzer
{
    public function analyze(OperationDraft $draft, AnalysisContext $context): void
    {
        $verbs = $this->verbs($draft);
        $hasDelete = in_array('DELETE', $verbs, true);
        $hasMutating = (bool) array_intersect($verbs, ['POST', 'PUT', 'PATCH', 'DELETE']);
        $onlyRead = $verbs !== [] && array_diff($verbs, ['GET']) === [];

        $citation = new Citation(file: 'route', method: ($draft->routes[0] ?? null)?->handlerKey());

        if ($hasDelete || $draft->hasDestructiveWrite) {
            // DELETE verb, or a delete/forceDelete/destroy/truncate observed on the path.
            $draft->kind = OperationKind::Destructive;
        } elseif ($draft->writesData || $hasMutating) {
            $draft->kind = OperationKind::Write;
        } elseif ($onlyRead) {
            $draft->kind = OperationKind::Read;
        } else {
            $draft->kind = OperationKind::Unknown;
        }

        $draft->addEvidence(Evidence::fact(
            EvidenceCategory::ReadWrite,
            'Classified as '.OperationKind::label($draft->kind).' (verbs: '.implode('|', $verbs).($draft->writesData ? '; writes detected' : '; no writes detected').').',
            [$citation],
        ));

        // Conflict: a read verb that nonetheless performs CONFIRMED writes.
        if ($onlyRead && $draft->writesDataConfirmed) {
            $draft->addEvidence(Evidence::conflict(
                EvidenceCategory::ReadWrite,
                'GET route performs data writes — verb and behaviour disagree. Treat with caution.',
                [$citation],
            ));
        }

        // Only unconfirmed writes (receiver type not established): a note, never a conflict.
        if ($onlyRead && $draft->writesData && ! $draft->writesDataConfirmed) {
            $draft->addEvidence(Evidence::weak(
                EvidenceCategory::ReadWrite,
                'GET route may write data — receiver type unconfirmed.',
                [$citation],
            ));
        }

        // Weak signal: DELETE verb but no deletion observed (may be delegated deeper than one hop).
        if ($hasDelete && ! $draft->writesData) {
            $draft->addEvidence(Evidence::weak(
                EvidenceCategory::ReadWrite,
                'DELETE verb, but no write/delete was observed on the analyzed path (logic may be deeper than one hop).',
                [$citation],
            ));
        }
    }

    /**
     * @return list<string>
     */
    private function verbs(OperationDraft $draft): array
    {
        $verbs = [];

        foreach ($draft->entryPoints as $entry) {
            foreach ($entry->httpMethods as $method) {
                $verbs[$method] = true;
            }
        }

        return array_keys($verbs);
    }
}
