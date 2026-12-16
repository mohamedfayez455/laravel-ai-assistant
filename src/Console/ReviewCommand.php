<?php

declare(strict_types=1);

namespace MohamedFayez\AiAssistant\Console;

use Illuminate\Console\Command;
use MohamedFayez\AiAssistant\Console\Concerns\ReportsWriteFreshness;
use MohamedFayez\AiAssistant\Review\Exceptions\InvalidOverrides;
use MohamedFayez\AiAssistant\Review\Exceptions\ReviewRefused;
use MohamedFayez\AiAssistant\Review\ManifestDiff;
use MohamedFayez\AiAssistant\Review\ReviewActor;
use MohamedFayez\AiAssistant\Review\ReviewItem;
use MohamedFayez\AiAssistant\Review\ReviewManager;
use Symfony\Component\Console\Exception\RuntimeException as SymfonyRuntimeException;

/**
 * `php artisan ai:review <action>` — review what discovery found and what is
 * published: developer overrides, manifest history, diff and rollback.
 * Edits write overrides.json and never republish.
 */
final class ReviewCommand extends Command
{
    use ReportsWriteFreshness;

    protected $signature = 'ai:review
        {action : list|show|enable|disable|edit|force|unforce|accept|reset|move|diff|history|rollback|prune}
        {target? : operation slug, or version number for diff/rollback}
        {--report= : Discovery report (defaults to <storage.reports_path>/discovery.json)}
        {--all : List every operation, not only items needing attention}
        {--status=* : List filter: published|skipped|forced|overridden|stale|orphaned|candidate|write|destructive}
        {--name= : Tool name (edit)}
        {--description= : Tool description (edit)}
        {--param=* : Parameter description as name=description (edit)}
        {--unset=* : Remove name|description|param:<p> (edit)}
        {--reason= : Required for force, and to sign off a write or a deletion (enable)}
        {--destructive : Sign off a kind=destructive operation (enable); required for it}
        {--note= : Free-text note stored with the override}
        {--by= : Actor label (default AI_ASSISTANT_ACTOR or the OS user)}
        {--to= : Move target slug / diff target version}
        {--from= : Diff source version}
        {--pending : Diff the current manifest against what a publish would produce now}
        {--orphaned : With prune: remove orphaned overrides}
        {--allow-drops : With rollback: drop tools that are no longer safe instead of aborting}
        {--yes : Skip confirmation (force, accept, rollback, prune; the typed slug of a destructive sign-off, only with --destructive)}
        {--json : Machine-readable output}';

    protected $description = 'Review discovered tools: list, override, force, diff, roll back.';

    public function handle(): int
    {
        $manager = $this->getLaravel()->make(ReviewManager::class);
        if (is_string($this->option('report')) && $this->option('report') !== '') {
            $manager = $manager->withReport($this->option('report'));
        }

        $action = (string) $this->argument('action');
        $target = $this->argument('target');
        $target = is_string($target) && $target !== '' ? $target : null;
        $actor = ReviewActor::cli(is_string($this->option('by')) ? $this->option('by') : null);

        try {
            switch ($action) {
                case 'list':
                    return $this->list($manager);
                case 'show':
                    return $this->show($manager, $this->need($target, 'an operation slug'));
                case 'enable':
                    return $this->enable($manager, $this->need($target, 'an operation slug'), $actor);
                case 'disable':
                    $manager->disable($this->need($target, 'an operation slug'), $actor, $this->note());

                    return $this->saved();
                case 'edit':
                    $manager->edit($this->need($target, 'an operation slug'), $this->editChanges(), $actor, $this->note());

                    return $this->saved();
                case 'force':
                    return $this->force($manager, $this->need($target, 'an operation slug'), $actor);
                case 'unforce':
                    $manager->revokeForce($this->need($target, 'an operation slug'), $actor);

                    return $this->saved();
                case 'accept':
                    return $this->accept($manager, $this->need($target, 'an operation slug'), $actor);
                case 'reset':
                    $manager->reset($this->need($target, 'an operation slug'), $actor);

                    return $this->saved();
                case 'move':
                    $to = $this->option('to');
                    $old = $this->need($target, 'the old operation slug');
                    $signedWrite = $manager->hasWriteSignoff($old);
                    $signedDestructive = $manager->hasDestructiveSignoff($old);
                    $manager->move($old, $this->need(is_string($to) ? $to : null, '--to=<new slug>'), $actor);
                    $this->line('The moved override stays stale until `ai:review accept`.');

                    if ($signedDestructive) {
                        $this->warn('The destructive sign-off was NOT moved: a new sign-off is needed (`ai:review enable '.$this->need(is_string($to) ? $to : null, '--to=<new slug>').' --reason="..." --destructive`).');
                    }

                    if ($signedWrite) {
                        $this->warn('The write sign-off was NOT moved: a write needs a new sign-off (`ai:review enable '.$this->need(is_string($to) ? $to : null, '--to=<new slug>').' --reason="..."`).');
                    }

                    return $this->saved();
                case 'diff':
                    return $this->diff($manager);
                case 'history':
                    return $this->history($manager, $target);
                case 'rollback':
                    return $this->rollback($manager, $this->version($target), $actor);
                case 'prune':
                    return $this->prune($manager, $actor);
            }
        } catch (InvalidOverrides $e) {
            $this->error('Invalid overrides: '.$e->getMessage());

            return self::FAILURE;
        } catch (ReviewRefused $e) {
            $this->error($e->getMessage());

            return self::FAILURE;
        }

        $this->error('Unknown action "'.$action.'".');

        return self::FAILURE;
    }

    private function list(ReviewManager $manager): int
    {
        $items = $manager->items(array_map('strval', (array) $this->option('status')), (bool) $this->option('all'));

        if ($this->option('json')) {
            $this->line((string) json_encode(array_map(static fn (ReviewItem $i): array => $i->toArray(), $items), JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));

            return self::SUCCESS;
        }

        if ($items === []) {
            $this->info('Nothing needs attention.');

            return self::SUCCESS;
        }

        if (in_array('write', array_map('strval', (array) $this->option('status')), true)) {
            $this->table(['slug', 'write', 'tests', 'published', 'detail'], array_map(static fn (ReviewItem $i): array => [
                $i->slug,
                (string) ($i->write['state'] ?? '-'),
                isset($i->write['tests']) ? ($i->write['tests'] ? 'yes' : 'NO') : '-',
                $i->published ? 'yes' : 'no',
                (string) ($i->write['refusal'] ?? $i->statusDetail ?? ''),
            ], $items));

            return self::SUCCESS;
        }

        if (in_array('destructive', array_map('strval', (array) $this->option('status')), true)) {
            $this->table(['slug', 'destructive', 'verdict', 'tests', 'published', 'detail'], array_map(static fn (ReviewItem $i): array => [
                $i->slug,
                (string) ($i->destructive['state'] ?? '-'),
                (string) ($i->destructive['verdict'] ?? '-'),
                isset($i->destructive['tests']) ? ($i->destructive['tests'] ? 'yes' : 'NO') : '-',
                $i->published ? 'yes' : 'no',
                (string) ($i->destructive['refusal'] ?? $i->statusDetail ?? ''),
            ], $items));

            return self::SUCCESS;
        }

        $this->table(['slug', 'kind', 'read_ok', 'tool', 'published', 'override', 'forced'], array_map(static fn (ReviewItem $i): array => [
            $i->slug,
            $i->kind ?? '-',
            $i->readOk ? 'yes' : 'no',
            $i->toolName ?? '-',
            $i->published ? 'yes' : 'no',
            $i->overrideStatus,
            $i->forced ? 'FORCED' : '',
        ], $items));

        return self::SUCCESS;
    }

    private function show(ReviewManager $manager, string $slug): int
    {
        $item = $manager->item($slug);

        if ($this->option('json')) {
            $this->line((string) json_encode($item->toArray(), JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));

            return self::SUCCESS;
        }

        $this->info($item->slug.'  kind='.($item->kind ?? 'n/a').'  read_ok='.($item->readOk ? 'yes' : 'no').($item->hasConflict ? '  CONFLICT' : ''));
        $this->line('Published tool: '.($item->tool !== null ? $item->tool->name.' — '.$item->tool->description : '(not published'.($item->skipReason !== null ? ': '.$item->skipReason : '').')'));

        foreach ($item->readReasons as $reason) {
            $this->line('  reason: '.$reason);
        }
        foreach ($item->evidence as $e) {
            $this->line('  '.$e['category'].' ['.$e['strength'].'] '.$e['statement']);
        }

        if ($item->write !== []) {
            $this->writeDetails($item);
        }

        if ($item->destructive !== []) {
            $this->line('Destructive: '.(string) ($item->destructive['state'] ?? '-').' (verdict: '.(string) ($item->destructive['verdict'] ?? '-').')'.($item->hasConflict ? '  CONFLICT' : ''));

            foreach ((array) ($item->destructive['reasons'] ?? []) as $reason) {
                $this->line('  write reason: '.$reason);
            }

            if (($item->destructive['refusal'] ?? null) !== null) {
                $this->line('  cannot be signed off: '.$item->destructive['refusal']);
            }
        }

        $this->line('Override: '.$item->overrideStatus.($item->statusDetail !== null ? ' ('.$item->statusDetail.')' : ''));

        if ($item->override !== null) {
            $this->line((string) json_encode($item->override->toArray(), JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));

            $force = $item->override->forceEnable();
            if ($force !== null) {
                $this->warn('  Force reason (developer assertion — not verified by discovery): '.$force['reason']);
            }

            $signoff = $item->override->writeSignoff();
            if ($signoff !== null) {
                $this->warn('  Write sign-off reason (developer assertion — not verified by discovery): '.$signoff['reason']);
            }

            $signoff = $item->override->destructiveSignoff();
            if ($signoff !== null) {
                $this->warn('  Destructive sign-off reason (developer assertion — not verified by discovery): '.$signoff['reason']);
            }
        }

        foreach ($item->fingerprintDiff as $line) {
            $this->line('  pinned vs current: '.$line);
        }
        foreach ($item->findings as $finding) {
            $this->line('  ! '.$finding->status.': '.$finding->detail);
        }

        return self::SUCCESS;
    }

    private function enable(ReviewManager $manager, string $slug, ReviewActor $actor): int
    {
        $item = $manager->item($slug);

        if ($item->kind === 'destructive') {
            return $this->enableDestructive($manager, $item, $actor);
        }

        if ($this->option('destructive')) {
            throw new ReviewRefused('"'.$slug.'" is not a destructive operation (kind='.($item->kind ?? 'unknown').'): --destructive only applies to kind=destructive.');
        }

        if ($item->kind === 'read' || $item->kind === null) {
            $manager->enable($slug, $actor, $this->note());

            return $this->saved();
        }

        $reason = $this->option('reason');

        if (! is_string($reason) || mb_strlen(trim($reason)) < 20) {
            throw new ReviewRefused('"'.$slug.'" is not a read: writes need --reason="..." (at least 20 characters) to be signed off.');
        }

        // Only a signable write (or one that is already signed) gets the prompt; everything else is refused by the manager, naming the gate.
        if (in_array($item->write['state'] ?? null, ['candidate', 'signed_off'], true)) {
            $this->writeDetails($item);
            $this->warn('Signing off "'.$slug.'" lets the assistant PROPOSE this change; the user still confirms each one. Your reason: '.trim($reason));

            if (! $this->confirmed('Sign off this write?')) {
                $this->line('Aborted.');

                return self::FAILURE;
            }
        }

        $manager->enable($slug, $actor, $this->note(), $reason);

        return $this->saved();
    }

    /**
     * ADR 0015 §2.C: the developer sees the proof, then types the operation slug. `--yes` skips only the typing, and only
     * together with `--destructive` (which a destructive sign-off always needs).
     */
    private function enableDestructive(ReviewManager $manager, ReviewItem $item, ReviewActor $actor): int
    {
        $slug = $item->slug;
        $reason = $this->option('reason');

        if (! $this->option('destructive') || ! is_string($reason) || trim($reason) === '') {
            throw new ReviewRefused('destructive operations need --destructive and --reason');
        }

        if (mb_strlen(trim($reason)) < 20) {
            throw new ReviewRefused('A destructive sign-off needs a reason of 20-500 characters without control characters (--reason).');
        }

        // Only an operation that can be signed off (or is already) gets the briefing and the prompt; anything else is refused by the manager, naming the gate.
        if (in_array($item->destructive['state'] ?? null, ['candidate', 'signed_off'], true)) {
            $this->destructiveDetails($manager->destructiveBriefing($slug), $item);
            $this->warn('Signing off "'.$slug.'" lets the assistant PROPOSE deleting (archiving) a record; the user still confirms each one with their password. Your reason: '.trim($reason));

            if (! $this->option('yes')) {
                $typed = $this->typedAnswer('Type the operation slug "'.$slug.'" to sign off this deletion');

                if ($typed === false) {
                    return self::FAILURE;
                }

                if (! is_string($typed) || trim($typed) !== $slug) {
                    $this->line('Aborted.');

                    return self::FAILURE;
                }
            }
        }

        $manager->enable($slug, $actor, $this->note(), $reason, true);

        return $this->saved();
    }

    /**
     * The answer to a typed prompt, or false (with an error shown, nothing written) when nobody can answer: no terminal, or
     * the input ended. Never lets Symfony's "Aborted." exception escape.
     *
     * @return string|false|null
     */
    private function typedAnswer(string $question)
    {
        $unavailable = 'A destructive sign-off needs you to type the operation slug, and there is no terminal to answer on. Run it in a terminal, or pass --yes together with --destructive. Nothing was written.';

        if (! $this->input->isInteractive()) {
            $this->error($unavailable);

            return false;
        }

        try {
            $answer = $this->ask($question);
        } catch (SymfonyRuntimeException) {
            $this->error($unavailable);

            return false;
        }

        return is_string($answer) ? $answer : null;
    }

    /**
     * @param  array<string, mixed>  $b  ReviewManager::destructiveBriefing()
     */
    private function destructiveDetails(array $b, ReviewItem $item): void
    {
        $this->line('Destructive: '.$b['slug'].($item->hasConflict ? '  CONFLICT' : ''));

        if (is_array($b['binding'] ?? null)) {
            $this->line('  would run: '.$b['binding']['method'].' '.$b['binding']['uri'].' (path parameters only)');
        }

        $this->line('  model: '.(string) ($b['model'] ?? '?').' (action parameter $'.(string) ($b['param'] ?? '?').')');
        $this->line('  soft-delete chain: '.implode(' -> ', (array) $b['trait_chain']));

        if (is_array($b['site'] ?? null)) {
            $this->line('  delete site: '.$b['site']['file'].':'.$b['site']['line']);
        }

        foreach ((array) $b['cascades'] as $cascade) {
            $this->line('  cascade: '.$cascade);
        }
        foreach ((array) $b['binding_notes'] as $note) {
            $this->line('  binding note: '.$note);
        }
        foreach ((array) $b['unverified'] as $unverified) {
            $this->line('  unverified (outside the indexed code): '.$unverified);
        }
        foreach ($item->evidence as $e) {
            if (in_array($e['category'], ['authentication', 'authorization', 'ownership'], true)) {
                $this->line('  '.$e['category'].' ['.$e['strength'].'] '.$e['statement']);
            }
        }

        $this->line($b['tests'] === true ? '  tests: satisfied by discovered evidence' : '  NO TESTS — your sign-off replaces them');
        $this->line('  admin ability: '.$b['ability'].' ('.($b['ability_defined'] === true ? 'defined' : 'NOT defined').')');

        if ($b['ability_defined'] !== true) {
            $this->warn('  The ability "'.$b['ability'].'" is not defined: nobody can run it until the ability is defined.');
        }

        $this->line('  runtime probe: '.($b['probe'] === null ? 'passed' : 'FAILED: '.$b['probe']));
    }

    private function writeDetails(ReviewItem $item): void
    {
        $w = $item->write;

        $this->line('Write: '.(string) ($w['state'] ?? '-').($item->hasConflict ? '  CONFLICT' : ''));

        if (is_array($w['binding'] ?? null)) {
            $this->line('  would run: '.$w['binding']['method'].' '.$w['binding']['uri'].' with body fields ['.implode(', ', $w['binding']['body_params']).']');
        }

        foreach ((array) ($w['reasons'] ?? []) as $reason) {
            $this->line('  write reason: '.$reason);
        }
        foreach ($item->evidence as $e) {
            if (in_array($e['category'], ['authentication', 'authorization', 'ownership'], true)) {
                $this->line('  '.$e['category'].' ['.$e['strength'].'] '.$e['statement']);
            }
        }

        $this->line(($w['tests'] ?? false) === true ? '  tests: satisfied by discovered evidence' : '  NO TESTS — your sign-off replaces them');

        if (($w['refusal'] ?? null) !== null) {
            $this->line('  cannot be signed off: '.$w['refusal']);
        }
    }

    private function force(ReviewManager $manager, string $slug, ReviewActor $actor): int
    {
        $reason = $this->option('reason');

        if (! is_string($reason) || trim($reason) === '') {
            $this->error('A force needs --reason="..." (at least 20 characters).');

            return self::FAILURE;
        }

        $item = $manager->item($slug);
        $this->warn('Forcing "'.$slug.'" publishes it WITHOUT discovery evidence that it is safe. Discovery found:');
        foreach ($item->readReasons as $r) {
            $this->line('  reason: '.$r);
        }
        foreach ($item->evidence as $e) {
            $this->line('  '.$e['category'].' ['.$e['strength'].'] '.$e['statement']);
        }

        if (! $this->confirmed('Force-enable this read?')) {
            $this->line('Aborted.');

            return self::FAILURE;
        }

        $manager->forceEnable($slug, $reason, $actor);

        return $this->saved();
    }

    private function accept(ReviewManager $manager, string $slug, ReviewActor $actor): int
    {
        $item = $manager->item($slug);

        foreach ($item->fingerprintDiff as $line) {
            $this->line('  changed: '.$line);
        }
        foreach ($item->droppedParameters as $name) {
            $this->line('  parameter description dropped: '.$name);
        }

        if ($item->write !== []) {
            $this->line('  (write sign-off: the route and the write evidence digest are re-pinned; your reason is kept)');
        }

        if ($item->destructive !== []) {
            $this->line('  (destructive sign-off: the route, the soft-delete proof digest and the model are re-pinned; your reason is kept)');
        }

        if (! $this->confirmed('Accept the current route for "'.$slug.'"?')) {
            $this->line('Aborted.');

            return self::FAILURE;
        }

        $manager->accept($slug, $actor);

        return $this->saved();
    }

    private function diff(ReviewManager $manager): int
    {
        $from = $this->option('from');
        $to = $this->option('to');

        $diff = $this->option('pending')
            ? $manager->pendingDiff()
            : $manager->diff(is_string($from) && $from !== '' ? $this->version($from) : null, is_string($to) && $to !== '' ? $this->version($to) : null);

        return $this->printDiff($diff);
    }

    private function printDiff(ManifestDiff $diff): int
    {
        if ($this->option('json')) {
            $this->line((string) json_encode($diff->toArray(), JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));

            return self::SUCCESS;
        }

        if ($diff->isEmpty()) {
            $this->info('No differences.');

            return self::SUCCESS;
        }

        foreach ($diff->toLines() as $line) {
            $this->line($line);
        }

        return self::SUCCESS;
    }

    private function history(ReviewManager $manager, ?string $slug): int
    {
        if ($slug !== null) {
            $entries = $manager->history($slug);

            if ($this->option('json')) {
                $this->line((string) json_encode($entries, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));

                return self::SUCCESS;
            }

            foreach ($entries as $e) {
                $this->line(($e['at'] ?? '?').'  '.($e['action'] ?? '?').'  '.($e['actor'] ?? '?').'  '.json_encode($e['changes'] ?? [], JSON_UNESCAPED_SLASHES));
            }

            return self::SUCCESS;
        }

        $actors = [];
        foreach ($manager->history(null, 1000) as $e) {
            if (($e['type'] ?? null) === 'tools_published' && ($e['unchanged'] ?? false) === false && isset($e['version'])) {
                $actors[$e['version']] = [$e['actor'] ?? '?', $e['action'] ?? '?'];
            }
        }

        $versions = $manager->versions();

        if ($this->option('json')) {
            $this->line((string) json_encode(array_map(static fn ($v): array => $v->toArray(), $versions), JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));

            return self::SUCCESS;
        }

        $this->table(['version', 'date', 'hash', 'tools', 'actor', 'action'], array_map(static fn ($v): array => [
            'v'.$v->number, $v->generatedAt, substr($v->hash, 0, 12), $v->tools,
            $actors[$v->number][0] ?? '-', ($actors[$v->number][1] ?? '-').($v->rolledBackFrom !== null ? ' of v'.$v->rolledBackFrom : ''),
        ], $versions));

        return self::SUCCESS;
    }

    private function rollback(ReviewManager $manager, int $version, ReviewActor $actor): int
    {
        if (! $this->confirmed('Roll back to v'.$version.' (as a new version)?')) {
            $this->line('Aborted.');

            return self::FAILURE;
        }

        $result = $manager->rollback($version, $actor, (bool) $this->option('allow-drops'));

        foreach ($result->dropped as $d) {
            $this->warn('  dropped '.$d['slug'].': '.$d['reason']);
        }

        $this->info($result->unchanged
            ? 'Already current (v'.$result->version.'); nothing written.'
            : 'Rolled back to v'.$version.' as v'.$result->version.'.');

        $this->reportWriteFreshness($result->manifest, rtrim((string) config('ai-assistant.storage.reports_path'), '/').'/discovery.json');

        return self::SUCCESS;
    }

    private function prune(ReviewManager $manager, ReviewActor $actor): int
    {
        if (! $this->option('orphaned')) {
            $this->error('Nothing to prune: pass --orphaned.');

            return self::FAILURE;
        }

        if (! $this->confirmed('Remove every orphaned override?')) {
            $this->line('Aborted.');

            return self::FAILURE;
        }

        $removed = $manager->pruneOrphaned($actor);
        $this->info($removed === [] ? 'No orphaned overrides.' : 'Removed: '.implode(', ', $removed));

        return self::SUCCESS;
    }

    /**
     * @return array{name?: ?string, description?: ?string, parameters?: array<string, ?string>}
     *
     * @throws ReviewRefused
     */
    private function editChanges(): array
    {
        $changes = [];
        $name = $this->option('name');
        $description = $this->option('description');

        if (is_string($name)) {
            $changes['name'] = $name;
        }

        if (is_string($description)) {
            $changes['description'] = $description;
        }

        foreach ((array) $this->option('param') as $param) {
            $pair = explode('=', (string) $param, 2);

            if (count($pair) !== 2 || $pair[0] === '') {
                throw new ReviewRefused('--param expects name=description.');
            }

            $changes['parameters'][$pair[0]] = $pair[1];
        }

        foreach ((array) $this->option('unset') as $unset) {
            $unset = (string) $unset;

            if ($unset === 'name' || $unset === 'description') {
                $changes[$unset] = null;
            } elseif (str_starts_with($unset, 'param:') && strlen($unset) > 6) {
                $changes['parameters'][substr($unset, 6)] = null;
            } else {
                throw new ReviewRefused('--unset expects name, description or param:<p>.');
            }
        }

        return $changes;
    }

    /**
     * @throws ReviewRefused
     */
    private function need(?string $value, string $what): string
    {
        if ($value === null || $value === '') {
            throw new ReviewRefused('This action needs '.$what.'.');
        }

        return $value;
    }

    /**
     * @throws ReviewRefused
     */
    private function version(?string $value): int
    {
        $value = $this->need($value, 'a version number');
        $value = ltrim($value, 'vV');

        if (! ctype_digit($value) || (int) $value < 1) {
            throw new ReviewRefused('"'.$value.'" is not a version number.');
        }

        return (int) $value;
    }

    private function note(): ?string
    {
        $note = $this->option('note');

        return is_string($note) && $note !== '' ? $note : null;
    }

    private function confirmed(string $question): bool
    {
        return (bool) $this->option('yes') || $this->confirm($question, false);
    }

    private function saved(): int
    {
        $this->info('Saved. Run `php artisan ai:publish-tools` to apply.');

        return self::SUCCESS;
    }
}
