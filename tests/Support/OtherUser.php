<?php

declare(strict_types=1);

namespace MohamedFayez\AiAssistant\Tests\Support;

use Illuminate\Auth\GenericUser;

/**
 * A second user class, to prove that two classes with the same id are two users.
 */
final class OtherUser extends GenericUser {}
