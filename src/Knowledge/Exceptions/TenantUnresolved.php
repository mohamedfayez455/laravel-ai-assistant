<?php

declare(strict_types=1);

namespace MohamedFayez\AiAssistant\Knowledge\Exceptions;

/**
 * The tenant could not be determined safely: the resolver threw, returned an invalid key, or
 * returned null while `knowledge.require_tenant` is on. The search is refused, never widened.
 */
final class TenantUnresolved extends \RuntimeException {}
