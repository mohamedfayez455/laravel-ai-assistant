<?php

declare(strict_types=1);

namespace MohamedFayez\AiAssistant\Tests;

use Illuminate\Support\Facades\Route;
use MohamedFayez\AiAssistant\Review\EvidenceDigest;
use MohamedFayez\AiAssistant\Review\OperationFingerprint;
use MohamedFayez\AiAssistant\Tools\OperationBinder;

/**
 * GatewayShop plus its DESTRUCTIVE routes (routes/destructive.php, a separate file so the golden discovery and manifest
 * files of the read fixture stay as they are). Discovery and publication run for real in setUp with the destructive
 * switches OFF, exactly like a 1.6 install; tests turn them on.
 */
abstract class DestructiveGatewayTestCase extends ReviewTestCase
{
    protected const REASON = 'Users may archive their own saved addresses; the policy checks ownership.';

    protected function bootGatewayShop(): void
    {
        parent::bootGatewayShop();

        // The file declares its own groups (web + auth, and auth:token).
        Route::group([], $this->gatewayShopPath().'/routes/destructive.php');
        $this->app['router']->getRoutes()->refreshNameLookups();
        $this->app['router']->getRoutes()->refreshActionLookups();
    }

    /**
     * Both switches and audit (the three runtime locks that are config).
     */
    protected function allowDestructive(bool $on = true): void
    {
        config()->set('ai-assistant.tools.allow_writes', $on);
        config()->set('ai-assistant.tools.allow_destructive', $on);
        config()->set('ai-assistant.audit.enabled', $on);
    }

    /**
     * A fresh override entry that signs off a destructive operation as `ai:review enable --destructive` would.
     *
     * @return array<string, mixed>
     */
    protected function signoff(string $slug, string $reason = self::REASON): array
    {
        $op = $this->op($slug);
        [$bound] = (new OperationBinder($this->app['router']))->bindDestructive($op);
        self::assertNotNull($bound, $slug.' must bind as a destructive route');

        return [
            'destructive_signoff' => [
                'reason' => $reason,
                'evidence_digest' => (new EvidenceDigest)->ofDestructive($op),
                'model' => $op['soft_delete']['model'],
            ],
            'fingerprint' => (new OperationFingerprint)->of($bound),
        ];
    }

    /**
     * Sign off the given operations in overrides.json, switch the destructive tier on and publish.
     */
    protected function publishSignedOff(string ...$slugs): void
    {
        $overrides = [];
        foreach ($slugs as $slug) {
            $overrides[$slug] = $this->signoff($slug);
        }

        $this->writeOverrides($overrides);
        $this->allowDestructive();
        self::assertSame(0, $this->publish());
    }

    /**
     * Slug of the operation bound to a route name of the destructive fixture.
     */
    protected function slugOf(string $routeName): string
    {
        $route = $this->app['router']->getRoutes()->getByName($routeName);
        self::assertNotNull($route, $routeName);
        $action = ltrim($route->getActionName(), '\\');

        foreach ($this->report()['operations'] as $op) {
            foreach ($op['entry_points'] as $entry) {
                if (($entry['controller_class'] ?? '').'@'.($entry['controller_method'] ?? '') === $action) {
                    return $op['slug'];
                }
            }
        }

        self::fail('No operation for '.$routeName);
    }
}
