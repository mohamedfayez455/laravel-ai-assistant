<?php

declare(strict_types=1);

namespace MohamedFayez\AiAssistant\Confirmation\Exceptions;

/**
 * A confirmation operation was refused. `status` is a stable machine code, the
 * message is safe to show to the user (it never reveals whether an id exists
 * for someone else).
 */
final class ConfirmationRefused extends \RuntimeException
{
    public const NOT_FOUND = 'not_found';

    public const IN_PROGRESS = 'in_progress';

    public const OUTCOME_UNKNOWN = 'outcome_unknown';

    public const CANCELLED = 'cancelled';

    public const INVALIDATED = 'invalidated';

    public const CONTEXT_CHANGED = 'context_changed';

    public const EXPIRED = 'expired';

    public const PAYLOAD_NOT_ACCEPTED = 'payload_not_accepted';

    public const WRITES_DISABLED = 'writes_disabled';

    public const STORE_UNAVAILABLE = 'store_unavailable';

    public const EXECUTION_DISABLED = 'execution_disabled';

    public const RECURSIVE = 'recursive';

    public const HEADER_REQUIRED = 'header_required';

    public const TOO_MANY_PENDING = 'too_many_pending';

    public const INVALID_ARGUMENTS = 'invalid_arguments';

    public const PAYLOAD_TOO_LARGE = 'payload_too_large';

    public const TENANT_UNRESOLVED = 'tenant_unresolved';

    public const CONFIRMATION_REQUIRED = 'confirmation_required';

    public const ALREADY_CONFIRMED = 'already_confirmed';

    private const HTTP = [
        self::NOT_FOUND => 404,
        self::IN_PROGRESS => 409,
        self::OUTCOME_UNKNOWN => 409,
        self::CANCELLED => 409,
        self::INVALIDATED => 409,
        self::CONTEXT_CHANGED => 409,
        self::RECURSIVE => 409,
        self::CONFIRMATION_REQUIRED => 409,
        self::ALREADY_CONFIRMED => 409,
        self::EXPIRED => 410,
        self::PAYLOAD_NOT_ACCEPTED => 422,
        self::INVALID_ARGUMENTS => 422,
        self::PAYLOAD_TOO_LARGE => 422,
        self::TENANT_UNRESOLVED => 422,
        self::HEADER_REQUIRED => 400,
        self::TOO_MANY_PENDING => 429,
        self::WRITES_DISABLED => 503,
        self::STORE_UNAVAILABLE => 503,
        self::EXECUTION_DISABLED => 503,
    ];

    public function __construct(public string $status, string $message = '')
    {
        parent::__construct($message !== '' ? $message : self::defaultMessage($status));
    }

    public function httpStatus(): int
    {
        return self::HTTP[$this->status] ?? 409;
    }

    public static function defaultMessage(string $status): string
    {
        switch ($status) {
            case self::NOT_FOUND:
                return 'Not found.';
            case self::IN_PROGRESS:
                return 'This confirmation is already being processed.';
            case self::OUTCOME_UNKNOWN:
                return 'The outcome of this change is unknown. Check the application before asking again.';
            case self::CANCELLED:
                return 'This confirmation was cancelled.';
            case self::INVALIDATED:
            case self::CONTEXT_CHANGED:
                return 'The tool changed since this was proposed. Ask again to create a new confirmation.';
            case self::EXPIRED:
                return 'This confirmation expired. Ask again to create a new one.';
            case self::PAYLOAD_NOT_ACCEPTED:
                return 'To change the values, ask again; a new confirmation will be created.';
            case self::WRITES_DISABLED:
                return 'Changes made through the assistant are disabled.';
            case self::EXECUTION_DISABLED:
                return 'Tool execution is disabled. The change stays waiting for your confirmation.';
            case self::STORE_UNAVAILABLE:
                return 'Confirmations are unavailable: the confirmation store is not usable.';
            case self::RECURSIVE:
                return 'A change cannot be confirmed from inside an assistant run.';
            case self::HEADER_REQUIRED:
                return 'The X-Requested-With: XMLHttpRequest header is required.';
            case self::TOO_MANY_PENDING:
                return 'Too many changes are waiting for confirmation.';
            case self::INVALID_ARGUMENTS:
                return 'The proposed values are invalid.';
            case self::PAYLOAD_TOO_LARGE:
                return 'The proposed change is too large.';
            case self::TENANT_UNRESOLVED:
                return 'The tenant could not be resolved.';
            case self::ALREADY_CONFIRMED:
                return 'This change was already confirmed and can no longer be cancelled.';
            case self::CONFIRMATION_REQUIRED:
                return 'This tool changes data and can only run after the user confirms it.';
            default:
                return 'The confirmation was refused.';
        }
    }
}
