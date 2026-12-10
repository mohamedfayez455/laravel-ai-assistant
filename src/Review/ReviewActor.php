<?php

declare(strict_types=1);

namespace MohamedFayez\AiAssistant\Review;

use Illuminate\Contracts\Auth\Authenticatable;

/**
 * Who performed a review action. CLI actors are self-declared (verified = false).
 */
final class ReviewActor
{
    public const SOURCE_CLI = 'cli';

    public const SOURCE_HOST = 'host';

    public const SOURCE_SYSTEM = 'system';

    public function __construct(
        public string $label,
        public string $source,
        public bool $verified,
        public string|int|null $id = null,
    ) {}

    /**
     * The label is `--by`, else AI_ASSISTANT_ACTOR, else the OS user.
     */
    public static function cli(?string $label = null): self
    {
        if ($label === null || trim($label) === '') {
            $env = getenv('AI_ASSISTANT_ACTOR');
            $label = is_string($env) && trim($env) !== '' ? $env : null;
        }

        if ($label === null) {
            $user = function_exists('get_current_user') ? get_current_user() : '';
            $label = $user !== '' ? $user : 'unknown';
        }

        return new self(self::clean($label), self::SOURCE_CLI, false);
    }

    public static function fromUser(Authenticatable $user, ?string $guard = null): self
    {
        $id = $user->getAuthIdentifier();
        $id = is_int($id) || is_string($id) ? $id : null;

        return new self('user:'.($id ?? '?').($guard !== null ? '@'.$guard : ''), self::SOURCE_HOST, true, $id);
    }

    public static function system(string $label): self
    {
        return new self(self::clean($label), self::SOURCE_SYSTEM, false);
    }

    /**
     * @return array{actor: string, actor_source: string, actor_verified: bool}
     */
    public function toArray(): array
    {
        return ['actor' => $this->label, 'actor_source' => $this->source, 'actor_verified' => $this->verified];
    }

    private static function clean(string $label): string
    {
        return mb_substr((string) preg_replace('/[\x00-\x1F\x7F]/', '', $label), 0, 100);
    }
}
