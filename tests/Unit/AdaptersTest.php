<?php

declare(strict_types=1);

namespace MohamedFayez\AiAssistant\Tests\Unit;

use MohamedFayez\AiAssistant\Analysis\CodebaseIndex;
use MohamedFayez\AiAssistant\Analysis\ComposerAutoloadMap;
use MohamedFayez\AiAssistant\Analysis\Parser\FileParser;
use MohamedFayez\AiAssistant\Discovery\AdapterConfig;
use MohamedFayez\AiAssistant\Discovery\DiscoveryResult;
use MohamedFayez\AiAssistant\Domain\BusinessOperation;
use MohamedFayez\AiAssistant\Domain\EvidenceCategory;
use MohamedFayez\AiAssistant\Domain\EvidenceStrength;
use MohamedFayez\AiAssistant\Tests\Concerns\DiscoversFixtures;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * The opt-in adapters: auth helpers, property types / resolvers, dotted owner columns with companions,
 * owner-check helpers and delegation depth. Positives must become eligible reads; every trap must stay
 * uncredited (soundness is never relaxed by configuration).
 */
final class AdaptersTest extends TestCase
{
    use DiscoversFixtures;

    private const CARDS = 'Fixtures\\AdapterShop\\Http\\Controllers\\CardsController';

    private const NOTES = 'Fixtures\\AdapterShop\\Http\\Controllers\\NotesController';

    /** @var array<string, DiscoveryResult> */
    private static array $results = [];

    /**
     * @param  array<string, mixed>  $overrides
     * @return array<string, mixed>
     */
    private static function settings(array $overrides = []): array
    {
        return array_merge([
            'auth_id_methods' => ['getAccountId'],
            'property_types' => [self::NOTES => ['notes' => 'Fixtures\\AdapterShop\\Repositories\\NotesRepository']],
            'property_type_resolvers' => [['property' => 'repository', 'constant' => 'REPOSITORY_NAME', 'map' => 'config/shop.php:repositories']],
            'owner_columns' => ['customer.id' => ['requires' => ['customer.userType']]],
            'ownership_checks' => ['check_model_owned_by_user' => ['model' => 0, 'user' => 1]],
        ], $overrides);
    }

    private function discoverOnce(string $key, array $settings): DiscoveryResult
    {
        return self::$results[$key] ??= $this->discoverFixture('AdapterShop', ['routes/web.php'], $settings === [] ? null : AdapterConfig::fromArray($settings));
    }

    private function full(): DiscoveryResult
    {
        return $this->discoverOnce('full', self::settings());
    }

    private function bare(): DiscoveryResult
    {
        return $this->discoverOnce('bare', []);
    }

    // ---------------------------------------------------------------- positives

    /**
     * @return array<string, array{0: string, 1: string}>
     */
    public static function credited(): array
    {
        return [
            'owner column + companion through a `$user = user()` alias, repository typed from the constant' => [self::CARDS, 'ownedIndex'],
            'positive gate through a repository wrapper of a declared check' => [self::CARDS, 'show'],
            'positive gate on the declared check' => [self::CARDS, 'showDirect'],
            'positive gate on an auto-detected check' => [self::CARDS, 'showAuto'],
            'abort_unless(check(...), 404)' => [self::CARDS, 'showAbort'],
            'caller held in a `$account = user()` alias' => [self::CARDS, 'showAlias'],
            'repository method that enforces ownership and returns the model' => [self::CARDS, 'showViaRepo'],
            'property typed through discovery.property_types + auto-detected user()' => [self::NOTES, 'mine'],
        ];
    }

    /** @dataProvider credited */
    #[DataProvider('credited')]
    public function test_positives_are_strong_and_read_eligible(string $controller, string $method): void
    {
        $op = $this->op($this->full(), $controller, $method);

        self::assertTrue($this->has($op, EvidenceStrength::StrongInference), $method);
        self::assertTrue($op->completeness->ownership, $method);
        self::assertFalse($op->hasConflict(), $method);
        self::assertTrue($op->eligibility->readOk, implode(' / ', $op->eligibility->readReasons));
    }

    public function test_a_gated_write_proves_ownership_but_is_still_not_write_eligible(): void
    {
        $op = $this->op($this->full(), self::CARDS, 'update');

        self::assertTrue($this->has($op, EvidenceStrength::StrongInference));
        self::assertFalse($op->eligibility->writeOk);
    }

    public function test_evidence_says_where_the_recognition_came_from(): void
    {
        $full = $this->full();

        $declared = $this->statements($this->op($full, self::CARDS, 'showDirect'));
        self::assertStringContainsString('configured owner-check helper check_model_owned_by_user() (config: discovery.ownership_checks)', $declared);
        self::assertStringContainsString('auth helper user() (auto-detected', $declared);

        self::assertStringContainsString('CardsRepository::checkCardOwnedByUser()', $this->statements($this->op($full, self::CARDS, 'show')));
        self::assertStringContainsString('auto-detected owner-check helper owns_card()', $this->statements($this->op($full, self::CARDS, 'showAuto')));

        $column = $this->statements($this->op($full, self::CARDS, 'ownedIndex'));
        self::assertStringContainsString('owner column `customer.id` (config: discovery.owner_columns)', $column);
        self::assertStringContainsString('auth helper user()', $column);

        $citations = $this->op($full, self::CARDS, 'showDirect')->evidenceByCategory(EvidenceCategory::Ownership)[0]->citations;
        self::assertSame('app/Http/Controllers/CardsController.php', $citations[0]->file);
    }

    // -------------------------------------------------------------------- traps

    /**
     * @return array<string, array{0: string, 1: string}>
     */
    public static function notCredited(): array
    {
        return [
            // polarity / shape of the gate
            'INVERTED guard through the wrapper (missing `!`)' => [self::CARDS, 'showInverted'],
            'INVERTED guard on the declared helper' => [self::CARDS, 'showInvertedDirect'],
            'user argument comes from request input' => [self::CARDS, 'showRequestUser'],
            'user argument is a lookup helper (not an auth helper)' => [self::CARDS, 'showRequestHelper'],
            'user argument is a helper whose body is not a plain auth()->user()' => [self::CARDS, 'showFetched'],
            'gate nested in a branch' => [self::CARDS, 'showNested'],
            'block does not deny' => [self::CARDS, 'showNoDeny'],
            'denial helper answers 200' => [self::CARDS, 'showFakeDeny'],
            'model re-loaded by the same id after the gate' => [self::CARDS, 'showReload'],
            '`&&` instead of `||`' => [self::CARDS, 'showAndChain'],
            'checked model never used afterwards' => [self::CARDS, 'showUnused'],
            'checked variable reassigned after the gate' => [self::CARDS, 'showReassigned'],
            'helper body with `||` is not auto-detected' => [self::CARDS, 'showOrHelper'],
            'helper body with `!==` is not auto-detected' => [self::CARDS, 'showNotEqualHelper'],
            // one-hop gates
            "callee's `return null` does not stop the action" => [self::CARDS, 'showViaRepoNull'],
            'callee enforces a record but returns a flag' => [self::CARDS, 'showViaRepoFlag'],
            'enforcing call is conditional' => [self::CARDS, 'showViaRepoConditional'],
            // review round: reachability, denial and model-use hardening
            'early return before the gate' => [self::CARDS, 'showEarlyReturn'],
            'model deleted before it is checked' => [self::CARDS, 'showDeleteBeforeGate'],
            'goto in the method' => [self::CARDS, 'showGoto'],
            'denial helper with a non-denying path' => [self::CARDS, 'showQuietDeny'],
            'denial response embeds the gated model' => [self::CARDS, 'showDenyEmbeds'],
            'read that only acts on the checked model' => [self::CARDS, 'showTouchOnly'],
            'another record loaded after the gate' => [self::CARDS, 'showOtherLoad'],
            'caller alias rebound by foreach' => [self::CARDS, 'showAliasForeach'],
            'caller alias rebound by destructuring' => [self::CARDS, 'showAliasList'],
            'loose == helper is not auto-detected' => [self::CARDS, 'showLooseHelper'],
            'owner-check gate on an unauthenticated route' => [self::CARDS, 'showDirectGuest'],
            'owner column on an unauthenticated route' => [self::CARDS, 'ownedIndexGuest'],
            'companion getter called with an argument' => [self::CARDS, 'argCompanionIndex'],
            // owner columns
            'owner column without its companion' => [self::CARDS, 'noCompanionIndex'],
            'companion compared with a literal, not the caller' => [self::CARDS, 'literalCompanionIndex'],
            'owner id from request input' => [self::CARDS, 'requestOwnerIndex'],
            'owner filter inside a branch' => [self::CARDS, 'whenAskedIndex'],
            'owner filter after an early return' => [self::CARDS, 'earlyReturnIndex'],
            'owner columns scoped through a non-plain helper' => [self::CARDS, 'fetchedAccountIndex'],
            // property types / helpers
            'non-plain helper in an owner query' => [self::NOTES, 'mineByFetched'],
            'request lookup helper in an owner query' => [self::NOTES, 'mineByRequestUser'],
            'repository name that maps to a class outside the project' => ['Fixtures\\AdapterShop\\Http\\Controllers\\GhostController', 'index'],
        ];
    }

    /** @dataProvider notCredited */
    #[DataProvider('notCredited')]
    public function test_traps_are_never_credited(string $controller, string $method): void
    {
        $op = $this->op($this->full(), $controller, $method);

        self::assertFalse($this->has($op, EvidenceStrength::StrongInference), $method);
        self::assertFalse($this->has($op, EvidenceStrength::VerifiedFact), $method);
        self::assertFalse($op->completeness->ownership, $method);
        self::assertFalse($op->eligibility->readOk, $method);
    }

    public function test_delegation_depth_one_does_not_reach_two_hops(): void
    {
        self::assertFalse($this->has($this->op($this->full(), self::CARDS, 'deepIndex'), EvidenceStrength::StrongInference));
    }

    public function test_delegation_depth_two_reaches_the_second_hop(): void
    {
        $result = $this->discoverOnce('depth2', self::settings(['delegation_depth' => 2]));

        self::assertTrue($this->op($result, self::CARDS, 'deepIndex')->eligibility->readOk);
    }

    // ------------------------------------------------------------- config absent

    public function test_without_configuration_nothing_config_dependent_is_credited(): void
    {
        $bare = $this->bare();

        foreach (['ownedIndex', 'show', 'showDirect', 'showAbort', 'showAlias', 'update', 'showViaRepo', 'deepIndex'] as $method) {
            self::assertFalse($this->has($this->op($bare, self::CARDS, $method), EvidenceStrength::StrongInference), $method);
        }

        self::assertFalse($this->has($this->op($bare, self::NOTES, 'mine'), EvidenceStrength::StrongInference));
    }

    public function test_safe_auto_detection_needs_no_configuration(): void
    {
        // owns_card() is an identity equality and user() a plain auth()->user(): both are recognised unconfigured.
        $op = $this->op($this->bare(), self::CARDS, 'showAuto');

        self::assertTrue($this->has($op, EvidenceStrength::StrongInference));
        self::assertStringContainsString('auto-detected', $this->statements($op));
    }

    public function test_listing_a_helper_in_auth_helpers_trusts_it_and_says_so(): void
    {
        $result = $this->discoverOnce('helpers', self::settings(['auth_helpers' => ['fetch_account']]));

        $op = $this->op($result, self::CARDS, 'fetchedAccountIndex');
        self::assertTrue($this->has($op, EvidenceStrength::StrongInference));
        self::assertStringContainsString('auth helper fetch_account() (config: discovery.auth_helpers)', $this->statements($op));

        // a helper that is neither listed nor plain stays untrusted
        self::assertFalse($this->has($this->op($result, self::CARDS, 'showRequestHelper'), EvidenceStrength::StrongInference));
    }

    public function test_adapter_typed_delegations_never_merge_operations(): void
    {
        foreach ($this->full()->operations as $op) {
            self::assertCount(1, $op->entryPoints, $op->slug);
            self::assertStringNotContainsString('Merged', implode(' ', $op->groupingNotes), $op->slug);
        }
    }

    public function test_config_map_outside_the_project_is_ignored(): void
    {
        $shop = dirname(__DIR__).'/Fixtures/AdapterShop';
        $other = dirname(__DIR__).'/Fixtures/CleanShop';

        $inside = CodebaseIndex::build($shop, [$shop.'/app']);
        self::assertArrayHasKey('cards', $inside->configMap('config/shop.php', 'repositories'));
        self::assertArrayHasKey('cards', $inside->configMap($shop.'/config/shop.php', 'repositories'));

        $outside = CodebaseIndex::build($other, [$other.'/app']);
        self::assertSame([], $outside->configMap($shop.'/config/shop.php', 'repositories'));
        self::assertSame([], $outside->configMap('../AdapterShop/config/shop.php', 'repositories'));
    }

    public function test_composer_autoload_files_are_read_as_data(): void
    {
        $shop = dirname(__DIR__).'/Fixtures/AdapterShop';
        $map = new ComposerAutoloadMap($shop, new FileParser);

        self::assertSame([$shop.'/vendor/acme/kit/src/helpers.php'], $map->autoloadFiles());
    }

    // ------------------------------------------------------------ configuration

    public function test_config_is_normalized_and_bounded(): void
    {
        $config = AdapterConfig::fromArray([
            'auth_helpers' => ['\\user', '', 42],
            'auth_id_methods' => ['getAccountId', 'getKey'],
            'property_types' => ['*' => ['repository' => '\\App\\Repo'], 'bad' => 'x'],
            'property_type_resolvers' => [
                ['property' => 'repository', 'constant' => 'NAME', 'map' => 'class'],
                ['property' => 'repository', 'constant' => 'NAME', 'map' => 'config/x.php:repos.map'],
                ['property' => 'repository', 'constant' => 'NAME', 'map' => 'not a map'],
                ['property' => '', 'constant' => 'NAME', 'map' => 'class'],
            ],
            'owner_columns' => ['user.id', 'customer.id' => ['requires' => ['customer.userType']], 7 => 9],
            'ownership_checks' => ['check' => ['model' => 0, 'user' => 1], 'same' => ['model' => 1, 'user' => 1], 'neg' => ['model' => -1, 'user' => 0]],
            'delegation_depth' => 9,
        ]);

        self::assertSame(['user'], $config->authHelpers);
        self::assertSame(['getKey', 'getAuthIdentifier', 'getAccountId'], $config->authIdMethods);
        self::assertSame(['*' => ['repository' => 'App\\Repo']], $config->propertyTypes);
        self::assertCount(2, $config->propertyTypeResolvers);
        self::assertSame(['user.id' => [], 'customer.id' => ['customer.userType']], $config->ownerColumns);
        self::assertSame(['check' => ['model' => 0, 'user' => 1]], $config->ownershipChecks);
        self::assertSame(AdapterConfig::MAX_DELEGATION_DEPTH, $config->delegationDepth);
        self::assertSame(['config/x.php'], $config->dataFiles());
        self::assertSame(1, AdapterConfig::fromArray(['delegation_depth' => 0])->delegationDepth);
        self::assertSame(1, AdapterConfig::fromArray([])->delegationDepth);
    }

    public function test_every_setting_changes_the_cache_salt(): void
    {
        $base = AdapterConfig::fromArray([])->salt();
        $variants = [
            ['auth_helpers' => ['user']],
            ['auth_id_methods' => ['getAccountId']],
            ['property_types' => ['*' => ['repository' => 'App\\Repo']]],
            ['property_type_resolvers' => [['property' => 'repository', 'constant' => 'NAME', 'map' => 'class']]],
            ['owner_columns' => ['user.id']],
            ['ownership_checks' => ['check' => ['model' => 0, 'user' => 1]]],
            ['delegation_depth' => 2],
        ];

        $salts = [$base];
        foreach ($variants as $variant) {
            $salts[] = AdapterConfig::fromArray($variant)->salt();
        }

        self::assertSame($salts, array_values(array_unique($salts)));
    }

    // ------------------------------------------------------------------ helpers

    private function op(DiscoveryResult $result, string $controller, string $method): BusinessOperation
    {
        foreach ($result->operations as $op) {
            foreach ($op->entryPoints as $entry) {
                if ($entry->controllerMethod === $method && $entry->controllerClass === $controller) {
                    return $op;
                }
            }
        }

        self::fail("No operation for {$controller}::{$method}");
    }

    private function has(BusinessOperation $op, string $strength): bool
    {
        foreach ($op->evidenceByCategory(EvidenceCategory::Ownership) as $e) {
            if ($e->strength === $strength) {
                return true;
            }
        }

        return false;
    }

    private function statements(BusinessOperation $op): string
    {
        return implode(' | ', array_map(static fn ($e): string => $e->statement, $op->evidenceByCategory(EvidenceCategory::Ownership)));
    }
}
