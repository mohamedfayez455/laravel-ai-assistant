<?php

declare(strict_types=1);

namespace MohamedFayez\AiAssistant\Analysis;

use MohamedFayez\AiAssistant\Analysis\Parser\ParsedClass;
use PhpParser\Node\Stmt\ClassMethod;

/**
 * A method found by walking a class's own methods, its traits, then its parents.
 * `class` is where the method is actually defined (a base class or trait; the
 * source of any citation); `origin` is the concrete class the lookup started from
 * (what `$this` is at runtime).
 */
final class ResolvedMethod
{
    public function __construct(
        public ParsedClass $class,
        public ClassMethod $method,
        public ParsedClass $origin,
        /** True when the defining class lives outside the scan paths (resolved through Composer metadata). */
        public bool $isVendor = false,
    ) {}
}
