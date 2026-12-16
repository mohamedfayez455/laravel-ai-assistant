<?php

declare(strict_types=1);

namespace MohamedFayez\AiAssistant\Http\Controllers;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use MohamedFayez\AiAssistant\Assistant;
use MohamedFayez\AiAssistant\Execution\GuardAuthContext;
use MohamedFayez\AiAssistant\Llm\LlmException;
use MohamedFayez\AiAssistant\Llm\Message;

/**
 * POST /{prefix}/chat (only registered when ai-assistant.http.enabled).
 *
 * Identity is the request's own authenticated user and nothing else. Only the
 * `messages` key is read: client-sent system prompts, tools, models and any
 * tool_use / tool_result blocks are dropped, so a client cannot forge tool
 * results or widen the tool set.
 */
final class ChatController
{
    public const DEFAULT_MAX_MESSAGES = 30;

    public const DEFAULT_MAX_CHARS = 8000;

    public const DEFAULT_MAX_TOTAL_CHARS = 32000;

    public function __invoke(Request $request, Assistant $assistant): JsonResponse
    {
        $user = $request->user();

        if ($user === null) {
            return response()->json(['message' => 'Unauthenticated.'], 401);
        }

        $messages = $this->messages($request->input('messages'));

        if (is_string($messages)) {
            return response()->json(['message' => $messages], 422);
        }

        try {
            $result = $assistant->chat($messages, GuardAuthContext::for($user, Auth::getDefaultDriver()));
        } catch (LlmException $e) {
            // Details (provider status, configuration) stay in the logs/exceptions, not in the response.
            return response()->json(['message' => 'The assistant is unavailable.'], $e->isNotConfigured() ? 503 : 502);
        } catch (\Throwable $e) {
            // Never let a stack trace, path or SQL reach the client, even with APP_DEBUG=true.
            report($e);

            return response()->json(['message' => 'The assistant is unavailable.'], 500);
        }

        // A guardrail refused the chat before anything was sent: 429 + Retry-After for limits, 503 when the limits cannot be checked.
        $guardrail = $result->guardrail;
        if ($guardrail !== null && ($guardrail['before_model'] ?? false) === true) {
            $status = (string) $guardrail['status'];

            if ($status === 'budget_exceeded' || $status === 'rate_limited') {
                $retry = max(1, (int) ($guardrail['retry_after'] ?? 1));

                return response()->json([
                    'message' => $result->reply,
                    'status' => $status,
                    'scope' => $guardrail['scope'] ?? null,
                    'retry_after' => $retry,
                ], 429)->header('Retry-After', (string) $retry);
            }

            return response()->json(['message' => 'The assistant is unavailable.', 'status' => $status], 503);
        }

        return response()->json($result->toArray());
    }

    /**
     * @param  mixed  $raw
     * @return list<Message>|string A validation message when invalid
     */
    private function messages($raw)
    {
        $maxMessages = max(1, (int) config('ai-assistant.http.max_messages', self::DEFAULT_MAX_MESSAGES));
        $maxChars = max(1, (int) config('ai-assistant.http.max_chars', self::DEFAULT_MAX_CHARS));
        $maxTotal = max(1, (int) config('ai-assistant.http.max_total_chars', self::DEFAULT_MAX_TOTAL_CHARS));

        if (! is_array($raw) || $raw === [] || array_keys($raw) !== range(0, count($raw) - 1)) {
            return 'messages must be a non-empty list.';
        }

        if (count($raw) > $maxMessages) {
            return 'Too many messages (max '.$maxMessages.').';
        }

        $messages = [];
        $total = 0;

        foreach ($raw as $item) {
            if (! is_array($item)) {
                return 'Each message must be an object.';
            }

            try {
                $message = Message::fromClient($item);
            } catch (\InvalidArgumentException $e) {
                return $e->getMessage();
            }

            if ($message === null) {
                continue;
            }

            $length = mb_strlen($message->text());

            if ($length > $maxChars) {
                return 'A message is too long (max '.$maxChars.' characters).';
            }

            $total += $length;

            if ($total > $maxTotal) {
                return 'The conversation is too long (max '.$maxTotal.' characters in total).';
            }

            $messages[] = $message;
        }

        if ($messages === [] || end($messages)->role !== 'user') {
            return 'The last message must be a non-empty user message.';
        }

        return $messages;
    }
}
