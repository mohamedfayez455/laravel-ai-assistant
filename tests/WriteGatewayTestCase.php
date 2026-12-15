<?php

declare(strict_types=1);

namespace MohamedFayez\AiAssistant\Tests;

use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Route;
use MohamedFayez\AiAssistant\Review\EvidenceDigest;
use MohamedFayez\AiAssistant\Review\OperationFingerprint;
use MohamedFayez\AiAssistant\Tools\OperationBinder;

/**
 * GatewayShop plus its WRITE routes (routes/writes.php, a separate file so the golden discovery and
 * manifest files of the read fixture stay as they are). Discovery and publication run for real in
 * setUp with tools.allow_writes OFF, exactly like a 1.4 install; tests turn it on.
 */
abstract class WriteGatewayTestCase extends ReviewTestCase
{
    protected function bootGatewayShop(): void
    {
        parent::bootGatewayShop();

        Gate::define('shop-counter', static fn ($user): bool => true);

        // The file declares its own groups (web + auth, and auth:token without web).
        Route::group([], $this->gatewayShopPath().'/routes/writes.php');
        $this->app['router']->getRoutes()->refreshNameLookups();
        $this->app['router']->getRoutes()->refreshActionLookups();
    }

    protected function allowWrites(bool $on = true): void
    {
        config()->set('ai-assistant.tools.allow_writes', $on);
    }

    /**
     * A fresh override entry that signs off a write operation as `ai:review enable --reason` would.
     *
     * @return array<string, mixed>
     */
    protected function signoff(string $slug, string $reason = 'Reviewed by the shop team: the policy checks ownership.'): array
    {
        [$bound] = (new OperationBinder($this->app['router']))->bindWrite($this->op($slug));
        self::assertNotNull($bound, $slug.' must bind as a write');

        return [
            'write_signoff' => ['reason' => $reason, 'evidence_digest' => (new EvidenceDigest)->ofWrite($this->op($slug))],
            'fingerprint' => (new OperationFingerprint)->of($bound),
        ];
    }

    /**
     * Sign off the given operations in overrides.json, switch writes on and publish.
     */
    protected function publishSignedOff(string ...$slugs): void
    {
        $overrides = [];
        foreach ($slugs as $slug) {
            $overrides[$slug] = $this->signoff($slug);
        }

        $this->writeOverrides($overrides);
        $this->allowWrites();
        self::assertSame(0, $this->publish());
    }
}
