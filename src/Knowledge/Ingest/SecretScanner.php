<?php

declare(strict_types=1);

namespace MohamedFayez\AiAssistant\Knowledge\Ingest;

/**
 * Detects credential-shaped strings so a document that contains one is refused at index time.
 */
final class SecretScanner
{
    private const PATTERNS = [
        '/\bBearer\s+(?=[A-Za-z0-9._~+\/=-]*\d)[A-Za-z0-9._~+\/=-]{16,}/i',
        '/\beyJ[A-Za-z0-9_-]{5,}\.[A-Za-z0-9_-]{5,}\.[A-Za-z0-9_-]{5,}/',
        '/-----BEGIN [A-Z ]*PRIVATE KEY-----/',
        '/\bAKIA[0-9A-Z]{16}\b/',
        '/\bsk-ant-[A-Za-z0-9_-]{10,}/',
        '/\bsk-[A-Za-z0-9]{20,}/',
        '/\bgh[pousr]_[A-Za-z0-9]{20,}/',
        '/\bxox[abprs]-[A-Za-z0-9-]{10,}/',
    ];

    public static function containsSecret(string $text): bool
    {
        foreach (self::PATTERNS as $pattern) {
            if (preg_match($pattern, $text) === 1) {
                return true;
            }
        }

        return false;
    }
}
