<?php

declare(strict_types=1);

namespace MohamedFayez\AiAssistant\Http\Controllers;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use MohamedFayez\AiAssistant\Assistant;
use MohamedFayez\AiAssistant\Confirmation\Exceptions\ConfirmationRefused;
use MohamedFayez\AiAssistant\Contracts\Runtime\AuthContext;
use MohamedFayez\AiAssistant\Execution\GuardAuthContext;

/**
 * GET / POST {prefix}/confirmations/{confirmation}[/cancel] (only registered when ai-assistant.http.enabled AND
 * tools.allow_writes). Identity is the request's own authenticated user and the default guard, nothing else.
 *
 * The confirm endpoint takes NO payload: the stored, bound one is what runs. Whatever the host route answered
 * (a 422, a 403, a 500) is HTTP 200 here with `result` and `performed`; only confirmation-level problems are
 * non-2xx, so a UI never retries a confirmation that was consumed.
 */
final class ConfirmationController
{
    public function show(Request $request, Assistant $assistant, string $confirmation): JsonResponse
    {
        return $this->guarded($request, static function (AuthContext $ctx) use ($assistant, $confirmation): JsonResponse {
            $manager = $assistant->confirmations();
            $found = $manager->find($confirmation, $ctx);

            if ($found === null) {
                throw new ConfirmationRefused(ConfirmationRefused::NOT_FOUND);
            }

            return response()->json(['confirmation' => $found->toPublicArray($manager->passwordConfirmed($found, $ctx))]);
        });
    }

    public function confirm(Request $request, Assistant $assistant, string $confirmation): JsonResponse
    {
        return $this->guarded($request, static function (AuthContext $ctx) use ($assistant, $confirmation): JsonResponse {
            return response()->json($assistant->confirmations()->confirm($confirmation, $ctx)->toArray());
        }, true);
    }

    public function cancel(Request $request, Assistant $assistant, string $confirmation): JsonResponse
    {
        return $this->guarded($request, static function (AuthContext $ctx) use ($assistant, $confirmation): JsonResponse {
            return response()->json(['confirmation' => $assistant->confirmations()->cancel($confirmation, $ctx, 'http')->toPublicArray()]);
        }, false, true);
    }

    /**
     * @param  callable(AuthContext): JsonResponse  $action
     */
    private function guarded(Request $request, callable $action, bool $noBody = false, bool $mutating = false): JsonResponse
    {
        $user = $request->user();

        if ($user === null) {
            return response()->json(['message' => 'Unauthenticated.'], 401);
        }

        // Re-checked per request: cached routes survive a config flip.
        if (! (bool) config('ai-assistant.tools.allow_writes', false)) {
            return $this->refusal(new ConfirmationRefused(ConfirmationRefused::WRITES_DISABLED));
        }

        // A cross-site form cannot send this header, a cross-origin fetch cannot without a CORS preflight. Turning
        // the check off needs the explicit acknowledgement too: the host's CSRF middleware is then the only defence.
        $headerRequired = (bool) config('ai-assistant.confirmations.require_ajax_header', true)
            || ! (bool) config('ai-assistant.confirmations.i_understand_csrf_risk', false);

        if (($noBody || $mutating) && $headerRequired && ! $request->ajax()) {
            return $this->refusal(new ConfirmationRefused(ConfirmationRefused::HEADER_REQUIRED));
        }

        // Editing is impossible: any value other than the CSRF token is refused, so no UI can believe an edit applied.
        if ($noBody && (array_diff(array_keys($request->all()), ['_token']) !== [] || $request->allFiles() !== [])) {
            return $this->refusal(new ConfirmationRefused(ConfirmationRefused::PAYLOAD_NOT_ACCEPTED));
        }

        try {
            return $action(GuardAuthContext::for($user, Auth::getDefaultDriver()));
        } catch (ConfirmationRefused $e) {
            return $this->refusal($e);
        } catch (\Throwable $e) {
            // Never let a stack trace, path or SQL reach the client, even with APP_DEBUG=true.
            report($e);

            return response()->json(['message' => 'The confirmation is unavailable.', 'status' => 'server_error'], 500);
        }
    }

    private function refusal(ConfirmationRefused $e): JsonResponse
    {
        // `details` is empty for every refusal but the 423 of a destructive confirmation, so all other bodies are unchanged.
        return response()->json(['message' => $e->getMessage(), 'status' => $e->status] + $e->details, $e->httpStatus());
    }
}
