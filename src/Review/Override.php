<?php

declare(strict_types=1);

namespace MohamedFayez\AiAssistant\Review;

/**
 * The developer's override for one operation slug. Immutable: withX() returns
 * a copy. Validation lives in OverrideSet (it is the only way to build one from
 * untrusted data).
 */
final class Override
{
    /** @var array<string, mixed> overrides.json shape of this entry */
    private array $data;

    /**
     * @param  array<string, mixed>  $data
     */
    public function __construct(public string $slug, array $data = [])
    {
        $this->data = $data;
    }

    public function enabled(): ?bool
    {
        return isset($this->data['enabled']) ? (bool) $this->data['enabled'] : null;
    }

    public function name(): ?string
    {
        return $this->data['name'] ?? null;
    }

    public function description(): ?string
    {
        return $this->data['description'] ?? null;
    }

    /**
     * @return array<string, string> parameter => description
     */
    public function parameters(): array
    {
        $out = [];
        foreach ((array) ($this->data['parameters'] ?? []) as $name => $p) {
            $out[(string) $name] = (string) $p['description'];
        }

        return $out;
    }

    /**
     * @return ?array{reason: string, evidence_digest: string}
     */
    public function forceEnable(): ?array
    {
        return $this->data['force_enable'] ?? null;
    }

    /**
     * @return ?array{reason: string, evidence_digest: string}
     */
    public function writeSignoff(): ?array
    {
        return $this->data['write_signoff'] ?? null;
    }

    /**
     * @return ?array{reason: string, evidence_digest: string, model: string}
     */
    public function destructiveSignoff(): ?array
    {
        return $this->data['destructive_signoff'] ?? null;
    }

    /**
     * @return ?array<string, mixed>
     */
    public function fingerprint(): ?array
    {
        return $this->data['fingerprint'] ?? null;
    }

    public function reviewedBy(): ?string
    {
        return $this->data['reviewed_by'] ?? null;
    }

    public function reviewedAt(): ?string
    {
        return $this->data['reviewed_at'] ?? null;
    }

    public function note(): ?string
    {
        return $this->data['note'] ?? null;
    }

    /**
     * A plain `enabled: false` needs no fingerprint and always applies.
     */
    public function isPlainDisable(): bool
    {
        return $this->enabled() === false && ! $this->hasSuspendable();
    }

    /**
     * Does it hold anything that widens or edits (and so is suspended while stale)?
     */
    public function hasSuspendable(): bool
    {
        return $this->enabled() === true || $this->name() !== null || $this->description() !== null
            || $this->parameters() !== [] || $this->forceEnable() !== null || $this->writeSignoff() !== null || $this->destructiveSignoff() !== null;
    }

    /**
     * Nothing left that changes behaviour (fingerprint and audit fields aside).
     */
    public function isEmpty(): bool
    {
        return $this->enabled() === null && ! $this->hasSuspendable();
    }

    /**
     * @return list<string> the fields it sets
     */
    public function fields(): array
    {
        $fields = [];
        foreach (['enabled', 'name', 'description', 'parameters', 'force_enable', 'write_signoff', 'destructive_signoff'] as $field) {
            if (isset($this->data[$field]) && $this->data[$field] !== []) {
                $fields[] = $field;
            }
        }

        return $fields;
    }

    public function withEnabled(?bool $enabled): self
    {
        return $this->set('enabled', $enabled);
    }

    public function withName(?string $name): self
    {
        return $this->set('name', $name);
    }

    public function withDescription(?string $description): self
    {
        return $this->set('description', $description);
    }

    /**
     * @param  array<string, string>  $parameters  Replaces all parameter descriptions.
     */
    public function withParameters(array $parameters): self
    {
        $map = [];
        foreach ($parameters as $name => $description) {
            $map[(string) $name] = ['description' => $description];
        }

        return $this->set('parameters', $map === [] ? null : $map);
    }

    /**
     * @param  ?array{reason: string, evidence_digest: string}  $force
     */
    public function withForce(?array $force): self
    {
        return $this->set('force_enable', $force);
    }

    /**
     * @param  ?array{reason: string, evidence_digest: string}  $signoff
     */
    public function withWriteSignoff(?array $signoff): self
    {
        return $this->set('write_signoff', $signoff);
    }

    /**
     * @param  ?array{reason: string, evidence_digest: string, model: string}  $signoff
     */
    public function withDestructiveSignoff(?array $signoff): self
    {
        return $this->set('destructive_signoff', $signoff);
    }

    /**
     * @param  ?array<string, mixed>  $fingerprint
     */
    public function withFingerprint(?array $fingerprint): self
    {
        return $this->set('fingerprint', $fingerprint);
    }

    public function withReview(?string $by, ?string $at, ?string $note): self
    {
        return $this->set('reviewed_by', $by)->set('reviewed_at', $at)->set('note', $note);
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return Canonical::sort($this->data);
    }

    /**
     * @param  mixed  $value
     */
    private function set(string $key, $value): self
    {
        $copy = clone $this;

        if ($value === null) {
            unset($copy->data[$key]);
        } else {
            $copy->data[$key] = $value;
        }

        return $copy;
    }
}
