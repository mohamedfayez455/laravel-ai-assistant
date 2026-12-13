<?php

declare(strict_types=1);

namespace MohamedFayez\AiAssistant\Discovery\Analyzers;

use MohamedFayez\AiAssistant\Analysis\Parser\Ast;
use MohamedFayez\AiAssistant\Analysis\Parser\FileParser;
use MohamedFayez\AiAssistant\Analysis\RouteDefinition;
use MohamedFayez\AiAssistant\Discovery\AnalysisContext;
use MohamedFayez\AiAssistant\Discovery\Contracts\Analyzer;
use MohamedFayez\AiAssistant\Discovery\OperationDraft;
use MohamedFayez\AiAssistant\Domain\Citation;
use MohamedFayez\AiAssistant\Domain\Evidence;
use MohamedFayez\AiAssistant\Domain\EvidenceCategory;
use PhpParser\Node;
use PhpParser\Node\Expr;
use PhpParser\Node\Scalar\String_;
use PhpParser\NodeTraverser;
use PhpParser\NodeVisitorAbstract;

/**
 * Looks for existing tests that exercise an operation. Test files are parsed
 * (never substring-matched), so comments, strings and look-alike class names
 * ("AdminUserControllerTest" vs "UserController") cannot produce a hit.
 *
 * Evidence is graded:
 *  - STRONG: a test calls the route by name (`route('orders.store')`), hits the
 *    route's URI with an accepted HTTP verb (`{param}` segments and dynamic
 *    parts of the test URL are wildcards; the MOST SPECIFIC matching route wins,
 *    so `/users/me` is not credited to `users/{user}` when `users/me` exists),
 *    or pairs the controller class with the handler method
 *    (`action([OrderController::class, 'store'])`).
 *  - WEAK: only a class reference to the controller/service (`::class`, `new`,
 *    `use`), with no route/method hit.
 *  - Unknown otherwise.
 *
 * A hit is a coverage signal, not proof of a specific business rule.
 */
final class TestCoverageAnalyzer implements Analyzer
{
    /** Test directories scanned by default (relative to base path); also fingerprinted by the cache. */
    public const DEFAULT_DIRS = ['tests'];

    /** Marker for a dynamic (undeterminable) part of a test URL. */
    private const DYN = "\0";

    /** Test-case HTTP helper methods => verb (null = verb is the first argument). */
    private const HTTP_METHODS = [
        'get' => 'GET', 'getjson' => 'GET',
        'post' => 'POST', 'postjson' => 'POST',
        'put' => 'PUT', 'putjson' => 'PUT',
        'patch' => 'PATCH', 'patchjson' => 'PATCH',
        'delete' => 'DELETE', 'deletejson' => 'DELETE',
        'options' => 'OPTIONS', 'optionsjson' => 'OPTIONS',
        'call' => null, 'json' => null,
    ];

    /** Functions/methods whose first string argument is a route name. */
    private const ROUTE_NAME_CALLS = ['route', 'to_route', 'assertredirecttoroute'];

    /** Chainable HTTP-testing builder methods/functions that return the test case. */
    private const BUILDERS = [
        'actingas', 'be', 'withheaders', 'withheader', 'withoutmiddleware', 'withmiddleware',
        'withtoken', 'withcookie', 'withcookies', 'withunencryptedcookie', 'withunencryptedcookies',
        'withsession', 'flushsession', 'from', 'followingredirects', 'withoutexceptionhandling',
        'withexceptionhandling', 'withservervariables', 'withbasicauth', 'withcredentials',
        'withhost', 'withoutvite', 'usinglocale',
    ];

    /**
     * Parsed test facts, once per analyzer instance (i.e. per engine run).
     *
     * @var array<string, array{names: list<array>, http: list<array>, actions: list<array>, classes: array<string, int>, pest: bool}>|null
     */
    private ?array $testFiles = null;

    /**
     * Hits indexed for lookup, built once from the parsed files and all routes.
     *
     * @var array{names: array<string, list<Citation>>, routes: array<string, list<Citation>>, actions: array<string, list<Citation>>, classes: array<string, list<Citation>>}|null
     */
    private ?array $hits = null;

    private ?FileParser $parser = null;

    /**
     * @param  list<string>  $testDirs  Directories (relative to base path) to scan.
     */
    public function __construct(private array $testDirs = self::DEFAULT_DIRS) {}

    public function analyze(OperationDraft $draft, AnalysisContext $context): void
    {
        $hits = $this->hits ??= $this->buildHits($context, $draft);

        $controllers = $draft->controllerClasses();
        $service = $draft->primaryServiceMethod !== null ? explode('::', $draft->primaryServiceMethod)[0] : null;
        $classes = array_values(array_filter(array_merge($controllers, [$service])));

        if ($draft->routes === [] && $draft->entryPoints === [] && $classes === []) {
            return;
        }

        $strong = [];

        $names = [];
        foreach ($draft->routes as $route) {
            $names[$route->name ?? ''] = true;
        }
        foreach ($draft->entryPoints as $entry) {
            $names[$entry->name ?? ''] = true;
        }
        unset($names['']);

        foreach (array_keys($names) as $name) {
            foreach ($hits['names'][$name] ?? [] as $citation) {
                $strong[] = $citation;
            }
        }

        foreach ($draft->routes as $route) {
            foreach ($hits['routes'][$this->routeKey($route)] ?? [] as $citation) {
                $strong[] = $citation;
            }

            if ($route->controllerClass !== null && $route->controllerMethod !== null) {
                $key = strtolower($route->controllerClass.'@'.$route->controllerMethod);
                foreach ($hits['actions'][$key] ?? [] as $citation) {
                    $strong[] = $citation;
                }
            }
        }

        if ($strong !== []) {
            $files = array_values(array_unique(array_map(static fn (Citation $c): string => $c->file, $strong)));
            $draft->addEvidence(Evidence::strong(
                EvidenceCategory::Test,
                'Exercised by test(s) in '.count($files).' file(s): '.implode(', ', $files).' (route name / URI+verb / controller action hit). (Coverage signal, not rule proof.)',
                $this->dedupe($strong),
            ));

            return;
        }

        $weak = [];
        foreach ($classes as $class) {
            foreach ($hits['classes'][strtolower($class)] ?? [] as $citation) {
                $weak[] = new Citation(file: $citation->file, class: $class, lineStart: $citation->lineStart);
            }
        }

        if ($weak !== []) {
            $draft->addEvidence(Evidence::weak(
                EvidenceCategory::Test,
                'Tests only reference the controller/service class ('.count($weak).' reference(s)); no test calls the route, URI or action. (Weak: class reference only.)',
                $weak,
            ));

            return;
        }

        $draft->addEvidence(Evidence::unknown(
            EvidenceCategory::Test,
            'No test calls this operation\'s route, URI or controller action'.($classes !== [] ? ' and none references '.implode(' / ', array_map(fn (string $c): string => $this->short($c), $classes)) : '').'.',
        ));
    }

    /**
     * @param  list<Citation>  $citations
     * @return list<Citation>
     */
    private function dedupe(array $citations): array
    {
        $seen = [];

        foreach ($citations as $citation) {
            $seen[$citation->file.':'.$citation->lineStart] ??= $citation;
        }

        return array_values($seen);
    }

    private function routeKey(RouteDefinition $route): string
    {
        return implode('|', $route->httpMethods).' '.$route->uri.' '.$route->handlerKey().' '.$route->name;
    }

    /**
     * @return array{names: array<string, list<Citation>>, routes: array<string, list<Citation>>, actions: array<string, list<Citation>>, classes: array<string, list<Citation>>}
     */
    private function buildHits(AnalysisContext $context, OperationDraft $fallback): array
    {
        $hits = ['names' => [], 'routes' => [], 'actions' => [], 'classes' => []];
        $table = $this->routeTable($context->routes !== [] ? $context->routes : $fallback->routes);

        foreach ($this->testFiles($context->basePath) as $file => $facts) {
            foreach ($facts['names'] as $hit) {
                $hits['names'][$hit['name']][] = $this->citation($file, $hit);
            }

            foreach ($facts['actions'] as $hit) {
                $hits['actions'][$hit['class'].'@'.$hit['method']][] = $this->citation($file, $hit);
            }

            foreach ($facts['classes'] as $class => $line) {
                $hits['classes'][$class][] = new Citation(file: $file, lineStart: $line);
            }

            foreach ($facts['http'] as $hit) {
                foreach ($this->resolve($table, $hit['verb'], $hit['pattern']) as $key) {
                    $hits['routes'][$key][] = $this->citation($file, $hit);
                }
            }
        }

        return $hits;
    }

    /**
     * @param  array{line: int, method: ?string}  $hit
     */
    private function citation(string $file, array $hit): Citation
    {
        return new Citation(file: $file, method: $hit['method'], lineStart: $hit['line']);
    }

    /**
     * Pre-split route segments once and index them by verb and first literal segment.
     *
     * @param  list<RouteDefinition>  $routes
     * @return array<string, array<string, list<array{key: string, segs: list<array{0: string, 1: string}>, required: int, score: int}>>>
     */
    private function routeTable(array $routes): array
    {
        $table = [];

        foreach ($routes as $route) {
            $segs = [];
            $required = 0;
            $score = 0;

            foreach ($this->split($route->uri) as $segment) {
                if (preg_match('/^\{[^}]+\}$/', $segment)) {
                    $segs[] = ['p', ''];
                    if (! str_ends_with($segment, '?}')) {
                        $required++;
                    }
                } elseif (str_contains($segment, '{')) {
                    $segs[] = ['m', '/^'.preg_replace('/\\\\\{[^}]+\\\\\}/', '.+', preg_quote($segment, '/')).'$/i'];
                    $required++;
                } else {
                    $segs[] = ['l', strtolower($segment)];
                    $required++;
                    $score++;
                }
            }

            $bucket = ($segs[0][0] ?? '') === 'l' ? $segs[0][1] : (isset($segs[0]) ? '*' : '');
            $entry = ['key' => $this->routeKey($route), 'segs' => $segs, 'required' => $required, 'score' => $score];

            foreach ($route->httpMethods as $verb) {
                $table[strtoupper($verb)][$bucket][] = $entry;
            }
        }

        return $table;
    }

    /**
     * Keys of the most specific route(s) a test request hits (literal segments
     * beat `{param}` ones).
     *
     * @param  array<string, array<string, list<array>>>  $table
     * @return list<string>
     */
    private function resolve(array $table, string $verb, string $pattern): array
    {
        $byBucket = $table[$verb] ?? [];

        if ($byBucket === []) {
            return [];
        }

        $test = [];
        foreach ($this->split($pattern) as $segment) {
            if ($segment === self::DYN) {
                $test[] = ['d', ''];
            } elseif (str_contains($segment, self::DYN)) {
                $test[] = ['m', '/^'.str_replace(preg_quote(self::DYN, '/'), '.+', preg_quote($segment, '/')).'$/i'];
            } else {
                $test[] = ['l', strtolower($segment)];
            }
        }

        $first = $test[0] ?? null;
        if ($first === null) {
            $candidates = array_merge($byBucket[''] ?? [], $byBucket['*'] ?? []);
        } elseif ($first[0] === 'l') {
            $candidates = array_merge($byBucket[$first[1]] ?? [], $byBucket['*'] ?? []);
        } else {
            $candidates = array_merge(...array_values($byBucket));
        }

        $count = count($test);
        $best = -1;
        $keys = [];

        foreach ($candidates as $entry) {
            if ($count > count($entry['segs']) || $count < $entry['required']) {
                continue;
            }

            foreach ($test as $i => $t) {
                if (! $this->segmentMatches($entry['segs'][$i], $t)) {
                    continue 2;
                }
            }

            if ($entry['score'] > $best) {
                $best = $entry['score'];
                $keys = [];
            }

            if ($entry['score'] === $best) {
                $keys[$entry['key']] = true;
            }
        }

        return array_keys($keys);
    }

    /**
     * @param  array{0: string, 1: string}  $route
     * @param  array{0: string, 1: string}  $test
     */
    private function segmentMatches(array $route, array $test): bool
    {
        if ($route[0] === 'p') {
            return true; // route parameter: anything fits
        }

        if ($test[0] === 'd') {
            return false; // a wholly dynamic test segment only fits a route parameter
        }

        if ($route[0] === 'l') {
            return $test[0] === 'l' ? $route[1] === $test[1] : (bool) preg_match($test[1], $route[1]);
        }

        // Partially parameterised route segment (e.g. "{id}.json").
        return $test[0] === 'l' ? (bool) preg_match($route[1], $test[1]) : true;
    }

    /**
     * @return list<string>
     */
    private function split(string $uri): array
    {
        return array_values(array_filter(explode('/', trim($uri, '/')), static fn (string $s): bool => $s !== ''));
    }

    /**
     * @return array<string, array{names: list<array>, http: list<array>, actions: list<array>, classes: array<string, int>, pest: bool}>
     */
    private function testFiles(string $basePath): array
    {
        if ($this->testFiles !== null) {
            return $this->testFiles;
        }

        $this->testFiles = [];
        $this->parser ??= new FileParser;

        foreach ($this->testDirs as $dir) {
            $absolute = rtrim($basePath, '/').'/'.ltrim($dir, '/');

            if (! is_dir($absolute)) {
                continue;
            }

            $iterator = new \RecursiveIteratorIterator(
                new \RecursiveDirectoryIterator($absolute, \FilesystemIterator::SKIP_DOTS)
            );

            foreach ($iterator as $file) {
                /** @var \SplFileInfo $file */
                if ($file->isFile() && strtolower($file->getExtension()) === 'php') {
                    $relative = str_replace(rtrim($basePath, '/').'/', '', $file->getPathname());
                    $facts = $this->extract($this->parser->parseRaw($file->getPathname()));

                    if ($facts !== null) {
                        $this->testFiles[$relative] = $facts;
                    }
                }
            }
        }

        ksort($this->testFiles);

        return $this->testFiles;
    }

    /**
     * @param  array<int, Node>  $stmts
     * @return array{names: list<array>, http: list<array>, actions: list<array>, classes: array<string, int>, pest: bool}|null
     */
    private function extract(array $stmts): ?array
    {
        if ($stmts === []) {
            return null;
        }

        $facts = ['names' => [], 'http' => [], 'actions' => [], 'classes' => [], 'pest' => false];

        $visitor = new class($facts, $this) extends NodeVisitorAbstract
        {
            /** @param array<string, mixed> $facts */
            public function __construct(public array $facts, private TestCoverageAnalyzer $analyzer) {}

            public function enterNode(Node $node)
            {
                $this->analyzer->collect($node, $this->facts);

                return null;
            }
        };

        $traverser = new NodeTraverser;
        $traverser->addVisitor($visitor);
        $traverser->traverse($stmts);

        return $visitor->facts;
    }

    /**
     * @internal Visitor callback.
     *
     * @param  array<string, mixed>  $facts
     */
    public function collect(Node $node, array &$facts): void
    {
        // Class references (weak evidence), matched by resolved FQCN.
        if ($node instanceof Node\Stmt\UseUse) {
            $name = $node->name->toString();
            $this->noteClass($facts, $name, $node->getStartLine());
            if (str_starts_with(strtolower($name), 'pest\\laravel\\')) {
                $facts['pest'] = true;
            }
        } elseif ($node instanceof Expr\New_ && $node->class instanceof Node\Name) {
            $this->noteClass($facts, $node->class->toString(), $node->getStartLine());
        } elseif ($node instanceof Expr\StaticCall && $node->class instanceof Node\Name) {
            $this->noteClass($facts, $node->class->toString(), $node->getStartLine());
        } elseif ($node instanceof Expr\ClassConstFetch && $this->isClassConst($node)) {
            $this->noteClass($facts, $node->class->toString(), $node->getStartLine());
        }

        // Controller::class + method (strong).
        if ($node instanceof Expr\Array_) {
            $items = $node->items;
            if (count($items) === 2 && $items[0] !== null && $items[1] !== null
                && $items[0]->value instanceof Expr\ClassConstFetch && $this->isClassConst($items[0]->value)
                && $items[1]->value instanceof String_) {
                $this->noteAction($facts, $items[0]->value->class->toString(), $items[1]->value->value, $node);
            }
        } elseif ($node instanceof Expr\BinaryOp\Concat
            && $node->left instanceof Expr\ClassConstFetch && $this->isClassConst($node->left)
            && $node->right instanceof String_ && str_starts_with($node->right->value, '@')) {
            $this->noteAction($facts, $node->left->class->toString(), substr($node->right->value, 1), $node);
        } elseif ($node instanceof String_ && preg_match('/^\\\\?([\w\\\\]+)@(\w+)$/', $node->value, $m) && str_contains($m[1], '\\')) {
            $this->noteAction($facts, $m[1], $m[2], $node);
        }

        if (! ($node instanceof Expr\FuncCall || $node instanceof Expr\MethodCall || $node instanceof Expr\StaticCall)) {
            return;
        }

        $name = Ast::callName($node);
        if ($name === null) {
            return;
        }

        $lower = strtolower($name);

        // Resolved function names (use function Pest\Laravel\get) => short name.
        if ($node instanceof Expr\FuncCall && str_contains($lower, '\\')) {
            $lower = substr($lower, (int) strrpos($lower, '\\') + 1);
        }

        // route('name', ...) and friends (strong); extra arguments don't matter.
        if (in_array($lower, self::ROUTE_NAME_CALLS, true)) {
            $routeName = Ast::stringArg($node, 0);
            if ($routeName !== null && $routeName !== '') {
                $facts['names'][] = ['name' => $routeName] + $this->where($node);
            }

            return;
        }

        // $this->postJson('/orders', ...), Pest's post('/orders') and friends (strong).
        $isHttp = array_key_exists($lower, self::HTTP_METHODS)
            && (($node instanceof Expr\MethodCall && $this->isTestCaseReceiver($node->var, $facts))
                || ($node instanceof Expr\FuncCall && $lower !== 'call' && $lower !== 'json' && $this->isPestFunction($node, $facts, false)));

        if (! $isHttp) {
            return;
        }

        $args = Ast::args($node);
        $verb = self::HTTP_METHODS[$lower];
        $uriIndex = 0;

        if ($verb === null) {
            $verb = isset($args[0]) && $args[0]->value instanceof String_ ? strtoupper($args[0]->value->value) : null;
            $uriIndex = 1;
        }

        if ($verb !== null && isset($args[$uriIndex])) {
            $pattern = $this->normalizeUrl($this->flatten($args[$uriIndex]->value));
            if ($pattern !== null) {
                $facts['http'][] = ['verb' => $verb, 'pattern' => $pattern] + $this->where($node);
            }
        }
    }

    /**
     * @param  array<string, mixed>  $facts
     */
    private function noteClass(array &$facts, string $class, int $line): void
    {
        $key = strtolower(ltrim($class, '\\'));
        $facts['classes'][$key] ??= $line;
    }

    /**
     * @param  array<string, mixed>  $facts
     */
    private function noteAction(array &$facts, string $class, string $method, Node $node): void
    {
        $facts['actions'][] = [
            'class' => strtolower(ltrim($class, '\\')),
            'method' => strtolower($method),
        ] + $this->where($node);
    }

    private function isClassConst(Expr\ClassConstFetch $fetch): bool
    {
        return $fetch->class instanceof Node\Name
            && $fetch->name instanceof Node\Identifier
            && strtolower($fetch->name->toString()) === 'class';
    }

    /**
     * Only calls on the test case itself count as HTTP requests: `$this->get()`,
     * `$this->actingAs($u)->get()` (known builder methods only), and Pest's
     * `test()->get()` / `actingAs($u)->get()`. `request()->get()`, `cache()->get()`,
     * `$this->mock(X)->get()` and friends do not.
     *
     * @param  array<string, mixed>  $facts
     */
    private function isTestCaseReceiver(Expr $receiver, array $facts): bool
    {
        while ($receiver instanceof Expr\MethodCall) {
            if (! $receiver->name instanceof Node\Identifier
                || ! in_array(strtolower($receiver->name->toString()), self::BUILDERS, true)) {
                return false;
            }
            $receiver = $receiver->var;
        }

        if ($receiver instanceof Expr\Variable) {
            return $receiver->name === 'this';
        }

        return $receiver instanceof Expr\FuncCall && $this->isPestFunction($receiver, $facts, true);
    }

    /**
     * A Pest helper function: `test()`, or a Pest\Laravel function (resolved via
     * `use function`, or unqualified in a file that imports from Pest\Laravel).
     *
     * @param  array<string, mixed>  $facts
     */
    private function isPestFunction(Expr\FuncCall $call, array $facts, bool $asBuilder): bool
    {
        if (! $call->name instanceof Node\Name) {
            return false;
        }

        $full = strtolower(ltrim($call->name->toString(), '\\'));

        if ($asBuilder) {
            if ($full === 'test' || $full === 'pest\\laravel\\test') {
                return true;
            }

            $short = str_contains($full, '\\') ? substr($full, (int) strrpos($full, '\\') + 1) : $full;
            if (! in_array($short, self::BUILDERS, true)) {
                return false;
            }
        }

        return str_starts_with($full, 'pest\\laravel\\')
            || (! str_contains($full, '\\') && $facts['pest'] === true);
    }

    /**
     * Strip the query, scheme+host and a leading dynamic base (e.g.
     * config('app.url')); null when nothing literal can be determined.
     */
    private function normalizeUrl(string $url): ?string
    {
        $query = strpos($url, '?');
        if ($query !== false) {
            $url = substr($url, 0, $query);
        }

        $url = (string) preg_replace('~^[A-Za-z][A-Za-z0-9+.\-]*://[^/]*~', '', $url);
        $url = (string) preg_replace('~^\x00+(?=/)~', '', $url);

        if ($url === '' || trim($url, self::DYN) === '') {
            return null;
        }

        return $url;
    }

    private function flatten(Expr $expr): string
    {
        if ($expr instanceof String_) {
            return $expr->value;
        }

        if ($expr instanceof Expr\BinaryOp\Concat) {
            return $this->flatten($expr->left).$this->flatten($expr->right);
        }

        if ($expr instanceof Expr\Cast\String_) {
            return $this->flatten($expr->expr);
        }

        if ($expr instanceof Node\Scalar\Encapsed || $expr instanceof Node\Scalar\InterpolatedString) {
            $out = '';
            foreach ($expr->parts as $part) {
                // PHP-Parser 4: the literal part is a Scalar (so an Expr); 5: an InterpolatedStringPart (not an Expr).
                $out .= $part instanceof Expr && ! $part instanceof Node\Scalar\EncapsedStringPart ? self::DYN : (string) $part->value;
            }

            return $out;
        }

        if ($expr instanceof Expr\FuncCall && $expr->name instanceof Node\Name) {
            $fn = strtolower($expr->name->toString());
            $args = Ast::args($expr);

            if (in_array($fn, ['url', 'sprintf'], true) && isset($args[0])) {
                $first = $this->flatten($args[0]->value);

                return $fn === 'sprintf'
                    ? (string) preg_replace('/%(?:\d+\$)?[-+ 0\']*\d*(?:\.\d+)?[bcdeEfFgGosuxX]/', self::DYN, $first)
                    : $first;
            }
        }

        return self::DYN;
    }

    /**
     * @return array{line: int, method: ?string}
     */
    private function where(Node $node): array
    {
        $parent = $node->getAttribute('parent');

        while ($parent instanceof Node) {
            if ($parent instanceof Node\Stmt\ClassMethod) {
                return ['line' => $node->getStartLine(), 'method' => $parent->name->toString()];
            }
            $parent = $parent->getAttribute('parent');
        }

        return ['line' => $node->getStartLine(), 'method' => null];
    }

    private function short(string $fqcn): string
    {
        $parts = explode('\\', $fqcn);

        return end($parts) ?: $fqcn;
    }
}
