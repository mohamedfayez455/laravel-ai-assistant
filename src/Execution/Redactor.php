<?php

declare(strict_types=1);

namespace MohamedFayez\AiAssistant\Execution;

/**
 * Replaces sensitive values with "[redacted]".
 *
 * Keys are matched on a normalised form (lower-case, only [a-z0-9]), so
 * `apiKey`, `api_key`, `x-api-key` and `API KEY` are the same key. A key is
 * sensitive when it is configured, or when it matches a built-in rule:
 *   - contains password / passwd / secret / apikey / authorization / privatekey /
 *     cardnumber, or token (except counters such as `tokens_count`, `input_tokens`);
 *   - is exactly otp / pin / cvv / cvc.
 * String values that look like a bearer credential or a JWT are masked whatever
 * their key, and JSON embedded in a string is redacted inside.
 */
final class Redactor
{
    public const MASK = '[redacted]';

    private const MAX_DEPTH = 64;

    private const SUBSTRINGS = ['password', 'passwd', 'secret', 'apikey', 'authorization', 'privatekey', 'cardnumber', 'token'];

    private const EXACT = ['otp', 'pin', 'cvv', 'cvc'];

    /** Not credentials even though they contain "token". */
    private const TOKEN_COUNTERS = '/^(input|output|total|max|prompt|completion|num)tokens?$|tokens?(count|type|name|ttl|limit|used|usage|length)$/';

    /** @var array<string, true> */
    private array $keys = [];

    /**
     * @param  list<string>  $keys
     */
    public function __construct(array $keys)
    {
        foreach ($keys as $key) {
            $this->keys[self::normalize((string) $key)] = true;
        }
    }

    public static function normalize(string $key): string
    {
        return strtolower((string) preg_replace('/[^a-z0-9]/i', '', $key));
    }

    /**
     * Built-in credential-name rules (no configuration involved).
     */
    public static function looksSensitive(string $key): bool
    {
        $n = self::normalize($key);

        if ($n === '') {
            return false;
        }

        if (in_array($n, self::EXACT, true)) {
            return true;
        }

        foreach (self::SUBSTRINGS as $needle) {
            if (str_contains($n, $needle)) {
                return $needle !== 'token' || ! self::isTokenCounter($n);
            }
        }

        return false;
    }

    /**
     * Names that must never be passed as tool arguments: anything sensitive plus
     * credential-like words that are too generic to redact in responses.
     */
    public static function isCredentialName(string $key): bool
    {
        return self::looksSensitive($key)
            || in_array(self::normalize($key), ['key', 'signature', 'expires', 'auth', 'guard', 'apitoken', 'accesstoken'], true);
    }

    public function isSensitive(string $key): bool
    {
        return isset($this->keys[self::normalize($key)]) || self::looksSensitive($key);
    }

    /**
     * @param  mixed  $data
     * @return mixed
     */
    public function redact($data)
    {
        return $this->walk($data, 0);
    }

    /**
     * @param  mixed  $data
     * @return mixed
     */
    private function walk($data, int $depth)
    {
        if ($depth > self::MAX_DEPTH) {
            return self::MASK;
        }

        if (is_object($data)) {
            $data = (array) $data;
        }

        if (is_string($data)) {
            return $this->string($data, $depth);
        }

        if (! is_array($data)) {
            return $data;
        }

        $out = [];
        foreach ($data as $key => $value) {
            $out[$key] = $this->isSensitive((string) $key) ? self::MASK : $this->walk($value, $depth + 1);
        }

        return $out;
    }

    private function string(string $value, int $depth): string
    {
        if (preg_match('/\bBearer\s+[A-Za-z0-9._~+\/=-]{8,}/i', $value) === 1
            || preg_match('/eyJ[A-Za-z0-9_-]{5,}\.eyJ[A-Za-z0-9_-]{5,}\./', $value) === 1) {
            return self::MASK;
        }

        $trimmed = ltrim($value);

        if ($trimmed !== '' && ($trimmed[0] === '{' || $trimmed[0] === '[')) {
            $decoded = json_decode($value, true);

            if (is_array($decoded)) {
                return (string) json_encode($this->walk($decoded, $depth + 1), JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
            }
        }

        return $value;
    }

    private static function isTokenCounter(string $normalized): bool
    {
        return preg_match(self::TOKEN_COUNTERS, $normalized) === 1;
    }
}
