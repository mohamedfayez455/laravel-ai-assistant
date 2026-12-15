<?php

declare(strict_types=1);

namespace MohamedFayez\AiAssistant\Execution;

use Illuminate\Http\JsonResponse;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * Turns the host's HTTP response into a ToolResult: classify, then redact, then
 * cap the size. Bodies of 5xx and non-JSON responses are never forwarded.
 */
final class ResponseInterpreter
{
    public const MESSAGE_LIMIT = 200;

    /** A body larger than this many times max_response_bytes is refused without being decoded. */
    public const DECODE_FACTOR = 8;

    public const MAX_ERROR_FIELDS = 20;

    public const MAX_ERROR_MESSAGES = 3;

    public const MAX_ERROR_LENGTH = 200;

    public function __construct(
        private Redactor $redactor,
        private int $maxResponseBytes = 32768,
    ) {}

    public function interpret(Response $response): ToolResult
    {
        $status = $response->getStatusCode();

        if ($response instanceof StreamedResponse || $response instanceof BinaryFileResponse) {
            return ToolResult::error('unsupported_response', 'The endpoint does not return JSON.', $status);
        }

        if ($status >= 200 && $status < 300) {
            return $this->success($response, $status);
        }

        if ($status >= 300 && $status < 400) {
            return ToolResult::error('redirect', 'The endpoint redirected instead of returning data.', $status);
        }

        switch ($status) {
            case 401:
                return ToolResult::error('unauthenticated', $this->message($response), $status);
            case 403:
                return ToolResult::error('forbidden', $this->message($response), $status);
            case 404:
                return ToolResult::error('not_found', $this->message($response), $status);
            case 429:
                return ToolResult::error('rate_limited', $this->message($response), $status);
            case 422:
                $result = ToolResult::error('validation_error', $this->message($response), $status);
                $errors = $this->json($response)['errors'] ?? null;
                $result->errors = is_array($errors) ? $this->capErrors($this->redactor->redact($errors)) : null;

                return $result;
        }

        return ToolResult::error('server_error', null, $status);
    }

    /**
     * The result of a WRITE sub-request (ADR 0013 §5). Same redaction and size cap as reads, plus
     * `performed` (yes / no / unknown): a 2xx is a success whatever the body looks like (the change
     * happened, so a body that cannot be shown never turns it into an error); anything that may
     * still have changed data (a redirect, a 5xx) is `unknown`, never a guess.
     */
    public function interpretWrite(Response $response): ToolResult
    {
        $status = $response->getStatusCode();

        if ($status >= 200 && $status < 300) {
            return $this->executed($response, $status);
        }

        if ($status >= 300 && $status < 400) {
            return ToolResult::error('redirect', 'The endpoint redirected instead of answering. It usually means it succeeded; check the application.', $status)->performed('unknown');
        }

        $map = [401 => 'unauthenticated', 403 => 'forbidden', 404 => 'not_found', 409 => 'conflict', 419 => 'csrf_rejected', 429 => 'rate_limited'];

        if (isset($map[$status])) {
            return ToolResult::error($map[$status], $this->message($response), $status)->performed('no');
        }

        if ($status === 422) {
            $result = ToolResult::error('validation_error', $this->message($response), $status);
            $errors = $this->json($response)['errors'] ?? null;
            $result->errors = is_array($errors) ? $this->capErrors($this->redactor->redact($errors)) : null;

            return $result->performed('no');
        }

        return ToolResult::error('server_error', null, $status)->performed('unknown');
    }

    private function executed(Response $response, int $status): ToolResult
    {
        $data = null;
        $truncated = false;
        $bytes = 0;

        if ($status !== 204 && $this->isJson($response) && ! $response instanceof StreamedResponse && ! $response instanceof BinaryFileResponse) {
            $body = (string) $response->getContent();
            $bytes = strlen($body);

            if ($bytes > self::DECODE_FACTOR * $this->maxResponseBytes) {
                $truncated = true;
            } elseif (trim($body) !== '') {
                try {
                    $decoded = $this->redactor->redact(json_decode($body, true, 512, JSON_THROW_ON_ERROR));
                    $encoded = (string) json_encode($decoded, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_PARTIAL_OUTPUT_ON_ERROR);
                    $bytes = strlen($encoded);

                    if ($bytes > $this->maxResponseBytes) {
                        $data = function_exists('mb_strcut') ? mb_strcut($encoded, 0, $this->maxResponseBytes, 'UTF-8') : substr($encoded, 0, $this->maxResponseBytes);
                        $truncated = true;
                    } else {
                        $data = $decoded;
                    }
                } catch (\JsonException) {
                    // The change happened; a body that cannot be read is simply not shown.
                }
            }
        }

        $result = new ToolResult(true, 'executed', $status, $data, $truncated);
        $result->meta = ['response_bytes' => $bytes, 'performed' => 'yes'];

        return $result;
    }

    private function success(Response $response, int $status): ToolResult
    {
        if (! $this->isJson($response)) {
            return ToolResult::error('unsupported_response', 'The endpoint does not return JSON.', $status);
        }

        $body = (string) $response->getContent();

        // Do not even decode something absurdly large.
        if (strlen($body) > self::DECODE_FACTOR * $this->maxResponseBytes) {
            return ToolResult::error('response_too_large', 'The response is too large to return.', $status);
        }

        $data = null;

        if (trim($body) !== '') {
            try {
                $data = json_decode($body, true, 512, JSON_THROW_ON_ERROR);
            } catch (\JsonException) {
                return ToolResult::error('unsupported_response', 'The endpoint returned invalid JSON.', $status);
            }
        }

        $data = $this->redactor->redact($data);
        $encoded = (string) json_encode($data, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_PARTIAL_OUTPUT_ON_ERROR);
        $bytes = strlen($encoded);
        $truncated = false;

        if ($bytes > $this->maxResponseBytes) {
            $data = function_exists('mb_strcut')
                ? mb_strcut($encoded, 0, $this->maxResponseBytes, 'UTF-8')
                : substr($encoded, 0, $this->maxResponseBytes);
            $truncated = true;
        }

        $result = new ToolResult(true, 'ok', $status, $data, $truncated);
        $result->meta = ['response_bytes' => $bytes];

        return $result;
    }

    /**
     * At most 20 fields x 3 messages x 200 characters, and never more than
     * max_response_bytes in total.
     *
     * @param  array<mixed>  $errors
     * @return array<string, list<string>>
     */
    private function capErrors(array $errors): array
    {
        $out = [];

        foreach ($errors as $field => $messages) {
            if (count($out) >= self::MAX_ERROR_FIELDS) {
                break;
            }

            $list = [];
            foreach (is_array($messages) ? $messages : [$messages] as $message) {
                if (count($list) >= self::MAX_ERROR_MESSAGES) {
                    break;
                }
                if (is_string($message)) {
                    $list[] = $this->clip($message, self::MAX_ERROR_LENGTH);
                }
            }

            $out[$this->clip((string) $field, 100)] = $list;
        }

        while ($out !== [] && strlen((string) json_encode($out, JSON_UNESCAPED_UNICODE | JSON_PARTIAL_OUTPUT_ON_ERROR)) > $this->maxResponseBytes) {
            array_pop($out);
        }

        return $out;
    }

    private function clip(string $text, int $length): string
    {
        $text = (string) preg_replace('/[\x00-\x1F\x7F]/', ' ', $text);

        return function_exists('mb_substr') ? mb_substr($text, 0, $length) : substr($text, 0, $length);
    }

    private function isJson(Response $response): bool
    {
        if ($response instanceof JsonResponse) {
            return true;
        }

        $type = strtolower((string) $response->headers->get('Content-Type'));

        return preg_match('#^application/(?:[a-z0-9.+-]*\+)?json\b#', $type) === 1;
    }

    /**
     * @return array<string, mixed>
     */
    private function json(Response $response): array
    {
        if (! $this->isJson($response)) {
            return [];
        }

        $data = json_decode((string) $response->getContent(), true);

        return is_array($data) ? $data : [];
    }

    private function message(Response $response): ?string
    {
        $message = $this->json($response)['message'] ?? null;

        if (! is_string($message) || $message === '') {
            return null;
        }

        $message = (string) preg_replace('/[\x00-\x1F\x7F]/', ' ', $message);

        return function_exists('mb_substr') ? mb_substr($message, 0, self::MESSAGE_LIMIT) : substr($message, 0, self::MESSAGE_LIMIT);
    }
}
