<?php

declare(strict_types=1);

namespace MohamedFayez\AiAssistant\Execution;

use Illuminate\Http\Request;
use MohamedFayez\AiAssistant\Contracts\Runtime\AuthContext;
use MohamedFayez\AiAssistant\Execution\Exceptions\InvalidArguments;
use MohamedFayez\AiAssistant\Tools\ToolDefinition;

/**
 * Builds the in-process GET sub-request for a tool call.
 *
 * Nothing here uses route() / URL::to(): their generator deliberately leaves
 * `/ ? # & %` unencoded in parameters, which would allow path/query smuggling.
 * The path is assembled by hand with rawurlencode(); the method is always GET;
 * headers are built from an allow-list, never copied wholesale.
 */
final class SubRequestFactory
{
    public const USER_AGENT = 'laravel-ai-assistant';

    /** Headers that can never be forwarded or set, whatever the configuration says. */
    private const FORBIDDEN_HEADERS = [
        'host', 'cookie', 'forwarded', 'x-real-ip', 'x-client-ip', 'content-length', 'content-type',
        'transfer-encoding', 'connection', 'upgrade', 'te', 'trailer', 'expect', 'x-http-method-override',
        'x-original-url', 'x-rewrite-url', 'accept', 'x-requested-with', 'user-agent',
        // Writes: set by the package alone (the CSRF token comes from the shared session, the key is the confirmation id).
        'x-csrf-token', 'x-xsrf-token', 'idempotency-key',
    ];

    /**
     * @param  list<string>  $forwardHeaders  Headers copied from the outer request (config execution.forward_headers).
     */
    public function __construct(
        private array $forwardHeaders = ['Authorization', 'Accept-Language'],
        private ?string $remoteAddr = null,
    ) {}

    /**
     * @param  array<string, mixed>  $args  Already validated.
     * @param  Request|null  $outer  The real outer HTTP request; null in CLI / queue context.
     * @param  string  $appUrl  config('app.url'), used when there is no outer request.
     * @param  bool  $forwardOuterHeaders  false when the context user is not the outer request's user:
     *                                     the outer credentials (Authorization...) must not be forwarded.
     */
    public function make(ToolDefinition $tool, array $args, AuthContext $ctx, ?Request $outer, string $appUrl, bool $forwardOuterHeaders = true): Request
    {
        $uri = $this->origin($outer, $appUrl).'/'.$this->path($tool, $args);
        $query = $this->query($tool, $args);

        if ($query !== '') {
            $uri .= '?'.$query;
        }

        return Request::create($uri, 'GET', [], [], [], $this->server($outer, $ctx, $forwardOuterHeaders));
    }

    /**
     * The in-process sub-request of a confirmed WRITE (or, for a destructive tool, a body-less DELETE): the bound method as the real method (never `_method`),
     * a JSON body holding ONLY the tool's body parameters (so extra fields can never reach the host), the
     * confirmation id as `Idempotency-Key`. The CSRF token is added by the strategy, inside RequestScope.
     *
     * @param  array<string, mixed>  $args  Already validated.
     *
     * @throws InvalidArguments
     */
    public function makeWrite(ToolDefinition $tool, array $args, AuthContext $ctx, ?Request $outer, string $appUrl, bool $forwardOuterHeaders, string $idempotencyKey): Request
    {
        $method = $tool->binding['method'];

        // A deletion (ADR 0015 §5): the real DELETE method and NO body at all (no content type, empty content).
        if ($tool->isDestructive()) {
            if ($method !== 'DELETE') {
                throw new InvalidArguments('This tool does not delete.');
            }

            $server = $this->server($outer, $ctx, $forwardOuterHeaders);
            $server['HTTP_IDEMPOTENCY_KEY'] = $idempotencyKey;

            $request = Request::create($this->origin($outer, $appUrl).'/'.$this->path($tool, $args), 'DELETE', [], [], [], $server, null);

            // Symfony adds a form content type to a DELETE it creates; there is no body, so there is no content type either.
            $request->headers->remove('Content-Type');
            $request->server->remove('CONTENT_TYPE');

            return $request;
        }

        if (! in_array($method, ['POST', 'PUT', 'PATCH'], true)) {
            throw new InvalidArguments('This tool does not write.');
        }

        $body = [];
        foreach ($tool->binding['body_params'] ?? [] as $name) {
            if (str_starts_with((string) $name, '_')) {
                throw new InvalidArguments('Argument "'.$name.'" is not allowed.');
            }

            if (array_key_exists($name, $args) && $args[$name] !== null) {
                if (! is_scalar($args[$name])) {
                    throw new InvalidArguments('Argument "'.$name.'" must be a scalar value.');
                }

                $body[$name] = $args[$name];
            }
        }

        try {
            $json = $body === [] ? '{}' : json_encode($body, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        } catch (\JsonException) {
            throw new InvalidArguments('The arguments cannot be encoded.');
        }

        $server = $this->server($outer, $ctx, $forwardOuterHeaders);
        $server['CONTENT_TYPE'] = 'application/json';
        $server['HTTP_IDEMPOTENCY_KEY'] = $idempotencyKey;

        return Request::create($this->origin($outer, $appUrl).'/'.$this->path($tool, $args), $method, [], [], [], $server, $json);
    }

    /**
     * The URL path (no leading slash) with every parameter percent-encoded.
     *
     * @param  array<string, mixed>  $args
     *
     * @throws InvalidArguments
     */
    public function path(ToolDefinition $tool, array $args): string
    {
        $uri = ltrim($tool->binding['uri'], '/');
        $missing = null;
        $omitted = null;

        $path = preg_replace_callback(
            '/(\/?)\{([A-Za-z_][A-Za-z0-9_]*)(?::[A-Za-z0-9_]+)?(\?)?\}/',
            function (array $m) use ($args, &$missing, &$omitted): string {
                $name = $m[2];

                if (! array_key_exists($name, $args)) {
                    if (($m[3] ?? '') === '?') {
                        $omitted ??= $name;

                        return '';
                    }
                    $missing = $name;

                    return '';
                }

                // `a/{x?}/{y?}` with only y would bind it as x.
                if ($omitted !== null) {
                    throw new InvalidArguments('Argument "'.$omitted.'" is required when "'.$name.'" is given.');
                }

                return $m[1].$this->segment($name, $args[$name]);
            },
            $uri,
        );

        if ($missing !== null || $path === null) {
            throw new InvalidArguments('Missing path argument "'.(string) $missing.'".');
        }

        return $path;
    }

    /**
     * The RFC 3986 query string for the tool's query parameters.
     *
     * @param  array<string, mixed>  $args
     */
    public function query(ToolDefinition $tool, array $args): string
    {
        $query = [];

        foreach ($tool->binding['query_params'] as $name) {
            if (! array_key_exists($name, $args) || $args[$name] === null) {
                continue;
            }

            $value = $args[$name];

            if (! is_scalar($value)) {
                throw new InvalidArguments('Argument "'.$name.'" must be a scalar value.');
            }

            if (is_string($value) && preg_match('/[\x00-\x1F\x7F]/', $value) === 1) {
                throw new InvalidArguments('Argument "'.$name.'" must not contain control characters.');
            }

            $query[$name] = is_bool($value) ? ($value ? '1' : '0') : $value;
        }

        return http_build_query($query, '', '&', PHP_QUERY_RFC3986);
    }

    /**
     * @param  mixed  $value
     */
    private function segment(string $name, $value): string
    {
        if (! is_scalar($value)) {
            throw new InvalidArguments('Argument "'.$name.'" must be a scalar value.');
        }

        $text = is_bool($value) ? ($value ? '1' : '0') : (string) $value;

        if ($text === '' || $text === '.' || $text === '..' || preg_match('/[\x00-\x1F\x7F]/', $text) === 1) {
            throw new InvalidArguments('Argument "'.$name.'" is not a valid path segment.');
        }

        return rawurlencode($text);
    }

    /**
     * Scheme + host (+ port) of the outer request, else of app.url. Never from the model.
     */
    public function origin(?Request $outer, string $appUrl): string
    {
        if ($outer !== null) {
            return $outer->getSchemeAndHttpHost();
        }

        $parts = parse_url($appUrl);

        if (! is_array($parts) || ! isset($parts['host']) || ! in_array($parts['scheme'] ?? '', ['http', 'https'], true)) {
            return 'http://localhost';
        }

        return $parts['scheme'].'://'.$parts['host'].(isset($parts['port']) ? ':'.$parts['port'] : '');
    }

    /**
     * @return array<string, string>
     */
    private function server(?Request $outer, AuthContext $ctx, bool $forwardOuterHeaders): array
    {
        $server = [
            'REMOTE_ADDR' => $this->remoteAddress($outer),
            'HTTP_ACCEPT' => 'application/json',
            'HTTP_X_REQUESTED_WITH' => 'XMLHttpRequest',
            'HTTP_USER_AGENT' => self::USER_AGENT,
        ];

        if ($outer !== null && $forwardOuterHeaders) {
            foreach ($this->forwardHeaders as $name) {
                $value = $outer->headers->get((string) $name);

                $this->put($server, (string) $name, is_string($value) ? $value : null);
            }
        }

        foreach ($ctx->headers() as $name => $value) {
            $this->put($server, (string) $name, is_scalar($value) ? (string) $value : null);
        }

        return $server;
    }

    /**
     * Configured address, else the outer (proxy-resolved) client IP, else loopback.
     */
    private function remoteAddress(?Request $outer): string
    {
        if ($this->remoteAddr !== null && filter_var($this->remoteAddr, FILTER_VALIDATE_IP) !== false) {
            return $this->remoteAddr;
        }

        $ip = $outer?->ip();

        return is_string($ip) && filter_var($ip, FILTER_VALIDATE_IP) !== false ? $ip : '127.0.0.1';
    }

    /**
     * @param  array<string, string>  $server
     */
    private function put(array &$server, string $name, ?string $value): void
    {
        $lower = strtolower($name);

        if ($value === null || $value === '' || strlen($value) > 8192
            || preg_match('/^[A-Za-z0-9-]+\z/D', $name) !== 1
            || in_array($lower, self::FORBIDDEN_HEADERS, true)
            || str_starts_with($lower, 'x-forwarded-')
            || str_starts_with($lower, 'proxy-')
            || preg_match('/[\x00-\x1F\x7F]/', $value) === 1) {
            return;
        }

        $server['HTTP_'.strtoupper(str_replace('-', '_', $name))] = $value;
    }
}
