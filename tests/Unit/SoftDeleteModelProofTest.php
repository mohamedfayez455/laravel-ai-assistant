<?php

declare(strict_types=1);

namespace MohamedFayez\AiAssistant\Tests\Unit;

use MohamedFayez\AiAssistant\Analysis\CodebaseIndex;
use MohamedFayez\AiAssistant\Analysis\StaticRouteProvider;
use MohamedFayez\AiAssistant\Discovery\Analyzers\SoftDeleteTraits;
use MohamedFayez\AiAssistant\Discovery\DiscoveryEngine;
use PHPUnit\Framework\TestCase;

/**
 * ADR 0015 §1, the trait proof: the walk over the parent/trait chain of the route-bound model, the override check, the
 * `$forceDeleting` check and the model event hooks, on small synthetic apps written to a temp directory.
 */
final class SoftDeleteModelProofTest extends TestCase
{
    private string $dir = '';

    protected function setUp(): void
    {
        parent::setUp();

        $this->dir = sys_get_temp_dir().'/ai-sd-'.getmypid().'-'.uniqid('', true);
        is_dir($this->dir.'/app/Models') || @mkdir($this->dir.'/app/Models', 0777, true) || is_dir($this->dir.'/app/Models') || throw new \RuntimeException('mkdir failed');
        is_dir($this->dir.'/app/Http/Controllers') || @mkdir($this->dir.'/app/Http/Controllers', 0777, true) || is_dir($this->dir.'/app/Http/Controllers') || throw new \RuntimeException('mkdir failed');
        is_dir($this->dir.'/routes') || @mkdir($this->dir.'/routes', 0777, true) || is_dir($this->dir.'/routes') || throw new \RuntimeException('mkdir failed');

        $this->put('routes/web.php', <<<'PHP'
<?php

use App\Http\Controllers\ThingController;
use Illuminate\Support\Facades\Route;

Route::middleware('auth')->delete('things/{thing}', [ThingController::class, 'destroy']);
PHP);
        $this->put('app/Http/Controllers/ThingController.php', <<<'PHP'
<?php

namespace App\Http\Controllers;

use App\Models\Thing;

class ThingController
{
    public function destroy(Thing $thing)
    {
        $this->authorize('delete', $thing);

        $thing->delete();

        return response()->noContent();
    }
}
PHP);
    }

    protected function tearDown(): void
    {
        $this->remove($this->dir);

        parent::tearDown();
    }

    private function remove(string $path): void
    {
        foreach (glob($path.'/{,.}*', GLOB_BRACE) ?: [] as $entry) {
            if (in_array(basename($entry), ['.', '..'], true)) {
                continue;
            }

            is_dir($entry) ? $this->remove($entry) : @unlink($entry);
        }

        @rmdir($path);
    }

    private function put(string $relative, string $code): void
    {
        $file = $this->dir.'/'.$relative;

        if (! is_dir(dirname($file))) {
            is_dir(dirname($file)) || @mkdir(dirname($file), 0777, true) || is_dir(dirname($file)) || throw new \RuntimeException('mkdir failed');
        }

        file_put_contents($file, $code);
    }

    /**
     * Write $thing (the model under test) and other files, then discover and return the verdict of `thing.delete`.
     *
     * @param  array<string, string>  $files  relative path => code
     * @return array<string, mixed>
     */
    private function verdict(string $thing, array $files = [], ?string $routes = null): array
    {
        $this->put('app/Models/Thing.php', $thing);

        foreach ($files as $path => $code) {
            $this->put($path, $code);
        }

        if ($routes !== null) {
            $this->put('routes/web.php', $routes);
        }

        $index = CodebaseIndex::build($this->dir, [$this->dir.'/app']);
        $result = (new DiscoveryEngine(new StaticRouteProvider($this->dir, ['routes/web.php']), $index, $this->dir))->discover();

        foreach ($result->operations as $op) {
            if ($op->slug === 'thing.delete') {
                self::assertSame('destructive', $op->kind);
                self::assertNotNull($op->softDelete);

                return $op->softDelete;
            }
        }

        self::fail('thing.delete was not discovered');
    }

    private const REPLIES = 'public function replies() { return $this->hasMany(Reply::class); } ';

    private static function reply(bool $soft, string $body = ''): string
    {
        return "<?php\nnamespace App\\Models;\nuse Illuminate\\Database\\Eloquent\\Model;\nuse Illuminate\\Database\\Eloquent\\SoftDeletes;\nclass Reply extends Model { ".($soft ? 'use SoftDeletes; ' : '').$body." }\n";
    }

    private function model(string $body, string $uses = 'use SoftDeletes;', string $extends = 'Model'): string
    {
        return <<<PHP
<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;

class Thing extends {$extends}
{
    {$uses}

    {$body}
}
PHP;
    }

    public function test_a_model_that_uses_soft_deletes_is_soft_with_the_chain(): void
    {
        $soft = $this->verdict($this->model(''));

        self::assertSame('soft', $soft['verdict']);
        self::assertSame(['App\\Models\\Thing', 'Illuminate\\Database\\Eloquent\\SoftDeletes'], $soft['trait_chain']);
        self::assertSame([], $soft['unverified']);
        self::assertSame('thing', $soft['placeholder']);
    }

    public function test_a_model_without_soft_deletes_that_is_fully_resolved_is_hard(): void
    {
        $soft = $this->verdict($this->model('', ''));

        self::assertSame('hard', $soft['verdict']);
        self::assertSame(['Thing does not use Illuminate\\Database\\Eloquent\\SoftDeletes'], $soft['reasons']);
    }

    public function test_cycles_in_the_parent_and_trait_graph_terminate(): void
    {
        $files = [
            'app/Models/Cyc1.php' => "<?php\nnamespace App\\Models;\nclass Cyc1 extends Cyc2 {}\n",
            'app/Models/Cyc2.php' => "<?php\nnamespace App\\Models;\nclass Cyc2 extends Cyc1 {}\n",
            'app/Models/Loop.php' => "<?php\nnamespace App\\Models;\ntrait Loop { use Loop2; }\n",
            'app/Models/Loop2.php' => "<?php\nnamespace App\\Models;\ntrait Loop2 { use Loop; }\n",
        ];

        // A trait cycle under a real model: the chain is fully indexed, no SoftDeletes in it: hard (never "found" by looping).
        $soft = $this->verdict($this->model('', 'use Loop;'), $files);
        self::assertSame('hard', $soft['verdict']);

        // A parent cycle never reaches Eloquent's Model, so it is not provably a model at all.
        $soft = $this->verdict($this->model('', '', 'Cyc1'), $files);
        self::assertSame('unknown', $soft['verdict']);
        self::assertSame(['the action parameter $thing has no model type'], $soft['reasons']);

        // The walk itself terminates on the cycle and finds nothing.
        $proof = (new SoftDeleteTraits)->analyze('App\\Models\\Cyc1', CodebaseIndex::build($this->dir, [$this->dir.'/app']));
        self::assertFalse($proof['found']);
        self::assertSame([], $proof['unresolved']);
    }

    public function test_a_vendor_parent_that_leaves_the_indexed_code_is_unknown(): void
    {
        $soft = $this->verdict("<?php\n\nnamespace App\\Models;\n\nclass Thing extends \\Vendor\\Package\\Models\\BaseModel\n{\n}\n");

        self::assertSame('unknown', $soft['verdict']);
        self::assertSame(['the parent/trait chain of Thing leaves the indexed code before SoftDeletes is found (Vendor\\Package\\Models\\BaseModel)'], $soft['reasons']);

        // A parent that cannot even be judged to be a model stops earlier.
        $soft = $this->verdict("<?php\n\nnamespace App\\Models;\n\nclass Thing extends \\Vendor\\Package\\BaseThing\n{\n}\n");
        self::assertSame(['the action parameter $thing has no model type'], $soft['reasons']);
    }

    public function test_an_unindexed_vendor_trait_next_to_soft_deletes_is_soft_and_listed_as_unverified(): void
    {
        $soft = $this->verdict($this->model('', 'use SoftDeletes; use \\Vendor\\Package\\Auditable;'));

        self::assertSame('soft', $soft['verdict']);
        self::assertSame(['Vendor\\Package\\Auditable'], $soft['unverified']);
    }

    public function test_illuminate_traits_do_not_make_a_chain_unverified(): void
    {
        $soft = $this->verdict($this->model('', 'use SoftDeletes; use \\Illuminate\\Database\\Eloquent\\Factories\\HasFactory; use \\Illuminate\\Notifications\\Notifiable;'));

        self::assertSame('soft', $soft['verdict']);
        self::assertSame([], $soft['unverified']);
    }

    public function test_the_walk_stops_after_32_nodes(): void
    {
        $files = [];
        for ($i = 1; $i <= 40; $i++) {
            $next = $i < 40 ? 'P'.($i + 1) : 'Model';
            $files['app/Models/P'.$i.'.php'] = "<?php\nnamespace App\\Models;\n".($i < 40 ? '' : "use Illuminate\\Database\\Eloquent\\Model;\n")."abstract class P{$i} extends {$next} ".($i === 40 ? '{ use \\Illuminate\\Database\\Eloquent\\SoftDeletes; }' : '{}')."\n";
        }

        $soft = $this->verdict($this->model('', '', 'P1'), $files);

        // SoftDeletes sits 41 nodes away: past the limit it is not found, and the walk says so.
        self::assertSame('unknown', $soft['verdict']);
        self::assertStringContainsString('walk limit', $soft['reasons'][0]);
    }

    public function test_an_override_of_delete_or_the_soft_delete_hooks_is_unknown(): void
    {
        foreach (['delete', 'performDeleteOnModel', 'runSoftDelete'] as $method) {
            $soft = $this->verdict($this->model("public function {$method}() { return true; }"));

            self::assertSame('unknown', $soft['verdict'], $method);
            self::assertMatchesRegularExpression('#^Thing \(or app/Models/Thing\.php:\d+\) overrides '.$method.'\(\) \(not provable\)$#', $soft['reasons'][0], $method);
        }
    }

    public function test_an_override_in_a_parent_or_a_trait_is_found_too(): void
    {
        $soft = $this->verdict($this->model('', 'use SoftDeletes; use Overrides;'), [
            'app/Models/Overrides.php' => "<?php\nnamespace App\\Models;\ntrait Overrides { protected function runSoftDelete() {} }\n",
        ]);

        self::assertSame('unknown', $soft['verdict']);
        self::assertMatchesRegularExpression('#overrides runSoftDelete\(\)#', $soft['reasons'][0]);

        $soft = $this->verdict($this->model('', 'use SoftDeletes;', 'Base'), [
            'app/Models/Base.php' => "<?php\nnamespace App\\Models;\nuse Illuminate\\Database\\Eloquent\\Model;\nabstract class Base extends Model { public function delete() {} }\n",
        ]);

        self::assertSame('unknown', $soft['verdict']);
        self::assertStringContainsString('app/Models/Base.php', $soft['reasons'][0]);
    }

    public function test_force_deleting_true_is_hard(): void
    {
        $soft = $this->verdict($this->model('protected $forceDeleting = true;'));

        self::assertSame('hard', $soft['verdict']);
        self::assertSame(['Thing sets $forceDeleting = true'], $soft['reasons']);

        self::assertSame('soft', $this->verdict($this->model('protected $forceDeleting = false;'))['verdict']);
    }

    public function test_a_hard_delete_in_a_deleting_hook_is_hard_and_a_plain_delete_is_a_cascade_note(): void
    {
        foreach (['$t->forceDelete();', '\\Illuminate\\Support\\Facades\\DB::table("x")->where("a", 1)->delete();', '$t->children()->forceDelete();'] as $call) {
            $soft = $this->verdict($this->model('protected static function booted() { static::deleting(function ($t) { '.$call.' }); }'));

            self::assertSame('hard', $soft['verdict'], $call);
            self::assertMatchesRegularExpression('#^a deleting/deleted hook of Thing hard-deletes \(app/Models/Thing\.php:\d+\)$#', $soft['reasons'][0], $call);
        }

        $soft = $this->verdict($this->model(self::REPLIES.'protected static function booted() { static::deleted(function ($t) { $t->replies()->delete(); }); }'), ['app/Models/Reply.php' => self::reply(true)]);

        self::assertSame('soft', $soft['verdict']);
        self::assertSame(['Thing: delete() in a deleting/deleted hook (app/Models/Thing.php)'], $soft['cascades']);
    }

    public function test_observers_found_statically_are_scanned_too(): void
    {
        $observer = "<?php\nnamespace App\\Observers;\nclass ThingObserver { public function deleting(\$t) { \$t->forceDelete(); } }\n";

        // #[ObservedBy(...)] on the model.
        $soft = $this->verdict(
            "<?php\nnamespace App\\Models;\nuse Illuminate\\Database\\Eloquent\\Model;\nuse Illuminate\\Database\\Eloquent\\SoftDeletes;\nuse Illuminate\\Database\\Eloquent\\Attributes\\ObservedBy;\n#[ObservedBy(\\App\\Observers\\ThingObserver::class)]\nclass Thing extends Model { use SoftDeletes; }\n",
            ['app/Observers/ThingObserver.php' => $observer],
        );
        self::assertSame('hard', $soft['verdict']);

        // Thing::observe(ThingObserver::class) in a provider.
        $soft = $this->verdict(
            $this->model(''),
            [
                'app/Observers/ThingObserver.php' => $observer,
                'app/Providers/AppServiceProvider.php' => "<?php\nnamespace App\\Providers;\nuse App\\Models\\Thing;\nuse App\\Observers\\ThingObserver;\nclass AppServiceProvider { public function boot() { Thing::observe(ThingObserver::class); } }\n",
            ],
        );
        self::assertSame('hard', $soft['verdict']);

        // An observer with only a plain delete is a cascade note.
        $soft = $this->verdict(
            $this->model(self::REPLIES),
            [
                'app/Models/Reply.php' => self::reply(true),
                'app/Observers/ThingObserver.php' => "<?php\nnamespace App\\Observers;\nclass ThingObserver { public function deleted(\$t) { \$t->replies()->delete(); } }\n",
                'app/Providers/AppServiceProvider.php' => "<?php\nnamespace App\\Providers;\nuse App\\Models\\Thing;\nuse App\\Observers\\ThingObserver;\nclass AppServiceProvider { public function boot() { Thing::observe(ThingObserver::class); } }\n",
            ],
        );
        self::assertSame('soft', $soft['verdict']);
        self::assertSame(['ThingObserver: delete() in a deleting/deleted hook (app/Observers/ThingObserver.php)'], $soft['cascades']);
    }

    public function test_binding_notes_are_recorded_not_refused(): void
    {
        $soft = $this->verdict($this->model('public function resolveRouteBinding($value, $field = null) { return $this->where("slug", $value)->firstOrFail(); }'));

        self::assertSame('soft', $soft['verdict']);
        self::assertSame(['Thing defines resolveRouteBinding() (custom route-model binding)'], $soft['binding_notes']);

        $routes = "<?php\nuse App\\Http\\Controllers\\ThingController;\nuse Illuminate\\Support\\Facades\\Route;\nRoute::middleware('auth')->delete('things/{thing:slug}', [ThingController::class, 'destroy']);\n";
        $soft = $this->verdict($this->model(''), [], $routes);

        self::assertSame('soft', $soft['verdict']);
        self::assertSame(['the route binds thing by field "slug"'], $soft['binding_notes']);
    }

    public function test_the_trait_walk_is_pure_data(): void
    {
        $this->put('app/Models/Thing.php', $this->model(''));
        $index = CodebaseIndex::build($this->dir, [$this->dir.'/app']);

        $proof = (new SoftDeleteTraits)->analyze('App\\Models\\Thing', $index);

        self::assertTrue($proof['found']);
        self::assertSame([], $proof['overrides']);
        self::assertNull($proof['force_deleting']);
        self::assertSame([], $proof['hard_hooks']);
    }

    /**
     * @return array<string, array{0: string, 1: string, 2: array<string, string>}> name => [hook call, verdict, extra files]
     */
    private static function hookDeletes(): array
    {
        $soft = ['app/Models/Reply.php' => self::reply(true)];

        return [
            'relation to a model that is not soft' => ['$t->replies()->delete();', 'hard', ['app/Models/Reply.php' => self::reply(false)]],
            'relation that cannot be found' => ['$t->mystery()->delete();', 'unknown', $soft],
            'relation to a soft model with a hard hook' => ['$t->replies()->delete();', 'unknown', ['app/Models/Reply.php' => self::reply(true, 'protected static function booted() { static::deleting(function ($r) { $r->forceDelete(); }); }')]],
            'static query on a model that is not soft' => ['\\App\\Models\\Reply::where("a", 1)->delete();', 'hard', ['app/Models/Reply.php' => self::reply(false)]],
            'static destroy on a model that is not soft' => ['\\App\\Models\\Reply::destroy([1]);', 'hard', ['app/Models/Reply.php' => self::reply(false)]],
            'query on a class that is not indexed' => ['\\Vendor\\Other::where("a", 1)->delete();', 'unknown', $soft],
            'static query on a soft model' => ['\\App\\Models\\Reply::where("a", 1)->delete();', 'soft', $soft],
            'relation to a soft model, upper-case call' => ['$t->replies()->DELETE();', 'soft', $soft],
            'raw sql with a literal delete' => ['\\Illuminate\\Support\\Facades\\DB::statement("DELETE FROM replies WHERE a = 1");', 'hard', $soft],
            'raw sql with a literal truncate' => ['\\Illuminate\\Support\\Facades\\DB::unprepared("truncate table replies");', 'hard', $soft],
            'raw sql on a connection, concatenated literal' => ['\\Illuminate\\Support\\Facades\\DB::connection("x")->statement("DEL"."ETE from replies");', 'hard', $soft],
            'raw sql built at run time' => ['\\Illuminate\\Support\\Facades\\DB::statement($t->sql);', 'unknown', $soft],
            'raw sql that does not delete' => ['\\Illuminate\\Support\\Facades\\DB::statement("update replies set a = 1");', 'soft', $soft],
            'detach' => ['$t->tags()->detach();', 'hard', $soft],
            'sync' => ['$t->tags()->sync([]);', 'unknown', $soft],
            'toggle' => ['$t->tags()->toggle([1]);', 'unknown', $soft],
        ];
    }

    public function test_what_a_hook_deletes_decides_between_soft_hard_and_unknown(): void
    {
        foreach (self::hookDeletes() as $name => [$call, $verdict, $files]) {
            $soft = $this->verdict($this->model(self::REPLIES.'protected static function booted() { static::deleting(function ($t) { '.$call.' }); }'), $files);

            self::assertSame($verdict, $soft['verdict'], $name);
        }
    }

    public function test_a_tree_of_models_that_delete_their_own_children_is_still_soft(): void
    {
        $tree = 'public function replies() { return $this->hasMany(self::class); } protected static function booted() { static::deleting(function ($t) { $t->replies()->delete(); }); }';

        self::assertSame('unknown', $this->verdict($this->model($tree))['verdict'], 'self:: is not a class the index can resolve');

        $tree = 'public function replies() { return $this->hasMany(Thing::class); } protected static function booted() { static::deleting(function ($t) { $t->replies()->delete(); }); }';

        self::assertSame('soft', $this->verdict($this->model($tree))['verdict']);
    }

    /**
     * @return array<string, array{0: string, 1: string}> name => [controller statements, verdict]
     */
    private static function actionDeletes(): array
    {
        return [
            'the plain delete' => ['$thing->delete();', 'soft'],
            'upper-case method name' => ['$thing->Delete();', 'soft'],
            'upper-case force delete' => ['$thing->FORCEDELETE();', 'hard'],
            'upper-case quiet delete' => ['$thing->DeleteQuietly();', 'unknown'],
            'upper-case destroy' => ['\\App\\Models\\Thing::DESTROY([1]);', 'bulk'],
            'plus a literal raw DELETE' => ['$thing->delete(); \\Illuminate\\Support\\Facades\\DB::statement("DELETE FROM things");', 'hard'],
            'plus a literal raw TRUNCATE' => ['$thing->delete(); \\Illuminate\\Support\\Facades\\DB::unprepared("TRUNCATE things");', 'hard'],
            'plus affectingStatement' => ['$thing->delete(); \\Illuminate\\Support\\Facades\\DB::affectingStatement("delete from things");', 'hard'],
            'plus raw SQL built at run time' => ['$thing->delete(); \\Illuminate\\Support\\Facades\\DB::statement($sql);', 'unknown'],
            'plus raw SQL that does not delete' => ['$thing->delete(); \\Illuminate\\Support\\Facades\\DB::statement("update things set a = 1");', 'soft'],
            'plus a detach' => ['$thing->delete(); $thing->tags()->detach();', 'hard'],
            'plus a sync' => ['$thing->delete(); $thing->tags()->sync([]);', 'unknown'],
            'plus a toggle' => ['$thing->delete(); $thing->tags()->toggle([1]);', 'unknown'],
        ];
    }

    public function test_the_actions_own_raw_sql_pivot_deletes_and_odd_casing_are_judged(): void
    {
        foreach (self::actionDeletes() as $name => [$statements, $expected]) {
            $this->put('app/Http/Controllers/ThingController.php', <<<PHP
<?php

namespace App\Http\Controllers;

use App\Models\Thing;

class ThingController
{
    public function destroy(Thing \$thing)
    {
        \$this->authorize('delete', \$thing);

        {$statements}

        return response()->noContent();
    }
}
PHP);

            self::assertSame($expected, $this->verdict($this->model(''))['verdict'], $name);
        }
    }
}
