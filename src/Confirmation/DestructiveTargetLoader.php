<?php

declare(strict_types=1);

namespace MohamedFayez\AiAssistant\Confirmation;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Request;
use Illuminate\Routing\Router;
use MohamedFayez\AiAssistant\Confirmation\Exceptions\ConfirmationRefused;
use MohamedFayez\AiAssistant\Contracts\Runtime\AuthContext;
use MohamedFayez\AiAssistant\Contracts\Runtime\DestructiveTargetLabeler;
use MohamedFayez\AiAssistant\Execution\ExecutionScope;
use MohamedFayez\AiAssistant\Execution\RequestScope;
use MohamedFayez\AiAssistant\Tools\ToolDefinition;

/**
 * ADR 0015 §4: the label of the record a deletion targets, when the host bound a DestructiveTargetLabeler. The record is
 * loaded by the package through the route's own binding (explicit binders, implicit binding, scoped bindings and the
 * model's resolveRouteBinding()), as the context user, on a copy of the route that is thrown away; no middleware runs.
 * A record the route would not find is refused with the same `not_found` the route itself would answer.
 */
final class DestructiveTargetLoader
{
    public const MAX_LABEL = 80;

    public function __construct(
        private Router $router,
        private RequestScope $requests,
        private ?DestructiveTargetLabeler $labeler,
        private string $appUrl,
    ) {}

    public function enabled(): bool
    {
        return $this->labeler !== null;
    }

    /**
     * @throws ConfirmationRefused not_found when the record cannot be loaded or labelled
     */
    public function label(ToolDefinition $tool, string $path, AuthContext $ctx): ?string
    {
        if ($this->labeler === null) {
            return null;
        }

        try {
            $user = $ctx->user();
            $record = $this->requests->run(fn (): mixed => $this->load($tool, $path), $ctx);

            if (! $record instanceof Model || ! $this->isTargetModel($record, (string) ($tool->binding['soft_delete']['model'] ?? ''))) {
                throw new \UnexpectedValueException('not the bound model');
            }

            $label = $this->labeler->label($record, $user);
        } catch (\Throwable) {
            throw new ConfirmationRefused(ConfirmationRefused::NOT_FOUND, 'Record not found.');
        }

        return self::clean($label);
    }

    /**
     * Control characters out, whitespace collapsed, capped, never empty (null).
     */
    public static function clean(mixed $label): ?string
    {
        if (! is_string($label)) {
            return null;
        }

        $text = (string) preg_replace('/[\p{Cc}\p{Cf}\p{Zl}\p{Zp}\s]+/u', ' ', mb_scrub($label, 'UTF-8'));
        $text = trim($text);

        if ($text === '') {
            return null;
        }

        return mb_strlen($text, 'UTF-8') > self::MAX_LABEL ? rtrim(mb_substr($text, 0, self::MAX_LABEL - 1, 'UTF-8')).'…' : $text;
    }

    private function isTargetModel(Model $record, string $model): bool
    {
        return $model !== '' && $record instanceof $model;
    }

    private function load(ToolDefinition $tool, string $path): mixed
    {
        $request = Request::create(rtrim($this->appUrl, '/').'/'.ltrim($path, '/'), 'DELETE');
        $matched = $this->router->getRoutes()->match($request);

        if (! ExecutionScope::routeIs($matched, ['action' => $tool->binding['action'], 'uri' => $tool->binding['uri']])) {
            throw new \UnexpectedValueException('route mismatch');
        }

        // A copy: the shared route keeps no parameters (or models) from this lookup.
        $route = clone $matched;
        $route->bind($request);
        $this->router->substituteBindings($route);
        $this->router->substituteImplicitBindings($route);

        return $route->parameter((string) ($tool->binding['soft_delete']['placeholder'] ?? ''));
    }
}
