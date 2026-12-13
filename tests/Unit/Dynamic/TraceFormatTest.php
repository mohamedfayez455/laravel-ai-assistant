<?php

declare(strict_types=1);

namespace MohamedFayez\AiAssistant\Tests\Unit\Dynamic;

use MohamedFayez\AiAssistant\Dynamic\TraceFormat;
use PHPUnit\Framework\TestCase;

final class TraceFormatTest extends TestCase
{
    public function test_route_patterns_allow_placeholders_but_not_values(): void
    {
        foreach (['/', 'orders', 'orders/{order}', 'orders/{order}/invoice', 'posts/{post:slug}', 'files/{path?}', 'api/v1/orders', 'a.b/c-d_e'] as $uri) {
            self::assertTrue(TraceFormat::isUri($uri), $uri);
        }
        foreach (['', 'orders/1?x=1', 'orders/{order', 'orders/{}', 'orders/{or der}', 'orders/{id:[0-9]+}', "orders/\n", 'orders/#frag', str_repeat('a', 501)] as $uri) {
            self::assertFalse(TraceFormat::isUri($uri), $uri);
        }
        self::assertFalse(TraceFormat::isUri(null));
    }

    public function test_class_action_and_notification_patterns(): void
    {
        self::assertTrue(TraceFormat::isClass('App\\Models\\Order'));
        self::assertFalse(TraceFormat::isClass('class@anonymous'));
        self::assertFalse(TraceFormat::isClass(str_repeat('A', 256)));
        self::assertTrue(TraceFormat::isAction('Closure'));
        self::assertTrue(TraceFormat::isAction('App\\C@show'));
        self::assertFalse(TraceFormat::isAction('App\\C'));
        self::assertFalse(TraceFormat::isAction('App\\C@sh ow'));
        self::assertTrue(TraceFormat::isNotification('App\\N:mail'));
        self::assertTrue(TraceFormat::isNotification('App\\N'));
        self::assertFalse(TraceFormat::isNotification('App\\N:'));
    }

    public function test_relative_paths(): void
    {
        self::assertTrue(TraceFormat::isRelativePath('tests/Feature/A.php'));
        self::assertFalse(TraceFormat::isRelativePath('../A.php'));
        self::assertFalse(TraceFormat::isRelativePath('/A.php'));
        self::assertFalse(TraceFormat::isRelativePath('a/../b.php'));
        self::assertFalse(TraceFormat::isRelativePath('a b.php'));
    }
}
