# Limitations

[← Documentation](README.md)

What the engine cannot see yet, stated plainly. Where a limitation affects safety, it errs
toward **under-claiming** (an `unknown` instead of a false "protected").

## Code it cannot follow

- **Methods inherited from a base controller outside the scan paths.** Controllers that extend
  a vendor base class and inherit `index`/`show`/`store`… (for example declarative RESTful base
  controllers configured through a property array) are discovered as operations, but their
  bodies are not analyzed — ownership, authorization and writes stay unknown.
- **Services injected as method parameters.** Delegation is followed for services injected
  through the constructor (`$this->orders->cancel()`), not for services injected into the
  action method (`public function index(Request $r, OrderService $orders)`).
- **Deeper call chains.** Delegation is followed one hop (controller → service method).
- **Dynamic code.** Dynamic dispatch, magic methods, `__call`, string-built class names and
  runtime-built routes are invisible to static analysis.
- **Authorization in controller constructors** (`$this->middleware('auth')`, `HasMiddleware`,
  `authorizeResource`) is not read yet.
- **Policies** are not opened: an `authorize('view', $order)` call counts as authorization, but
  the policy's own ownership logic is not analyzed.

## Static route parsing

`--source=static` does not resolve routes registered on a non-`Route` receiver (`$router->get`),
file-based group callbacks, `view`/`redirect`/`fallback`/`singleton` routes, or routes built in
loops/at runtime. A route file with a parse error yields no routes for that file. Routes whose
URI, verb list or resource name is not a string literal are listed in `skipped_routes`.
Resource routes follow Laravel's naming (singular wildcards, `PUT`/`PATCH` update,
`->only`/`->except`/`->parameters`/`->names`/`->shallow`). Use the default `runtime` source for
completeness.

## Reporting

- A route whose controller **class does not exist at all** is reported as "not found in scan
  paths", the same as a vendor controller.
- Route- and middleware-level evidence cites the route table, not a file and line.
- The test-coverage signal is a text match on class/route names — a coverage hint, not proof of
  a business rule. It can only add to write eligibility, which independently requires strong
  ownership and authorization.

## Scope of this release

No chat, agent runtime, tool execution, knowledge base/RAG, or write execution — see the
[Roadmap](roadmap.md). Discovery results are advisory and expose nothing.

Next: [Troubleshooting](troubleshooting.md)
