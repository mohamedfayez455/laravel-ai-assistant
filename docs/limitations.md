# Limitations

[← Documentation](README.md)

What the engine cannot see yet, stated plainly. Where a limitation affects safety, it errs
toward **under-claiming** (an `unknown` instead of a false "protected").

## Code it cannot follow

- **Declarative CRUD base controllers.** Inherited actions are resolved through base classes and
  traits, including vendor base classes located through Composer's autoload maps (read as data,
  never executed). But when a generic base action is driven by configuration (a property array
  naming the model/request/repository), that configuration is not interpreted — the generic body
  is analyzed as written.
- **Deeper call chains.** Delegation is followed one hop into a service (injected through the
  constructor, the action's parameters, or `app()`/`resolve()`/`App::make()`), plus up to two
  hops into the controller's own non-public helper methods and `parent::` calls. Calls beyond
  that are reported as possible (weak) writes rather than followed.
- **Dynamic code.** Dynamic dispatch, magic methods, `__call`, string-built class names and
  runtime-built routes are invisible to static analysis.
- **Indirect authorization data.** A FormRequest `authorize()` that reads the route model into a
  local variable first, or `->withoutMiddleware()` on a route, is not interpreted.
- **Policies** are opened only for class-based policies; abilities defined with
  `Gate::define()` closures are not analyzed for ownership. Policy abilities that delegate to a
  helper method are treated as unproven.

## Static route parsing

`--source=static` does not resolve routes registered on a non-`Route` receiver (`$router->get`),
file-based group callbacks, `view`/`redirect`/`fallback`/`singleton` routes, or routes built in
loops/at runtime. A route file with a parse error yields no routes for that file. Routes whose
URI, verb list or resource name is not a string literal are listed in `skipped_routes`.
Resource routes follow Laravel's naming (singular wildcards, `PUT`/`PATCH` update,
`->only`/`->except`/`->parameters`/`->names`/`->shallow`). Use the default `runtime` source for
completeness.

## Reporting

- A route whose controller class does not exist is reported as a **dangling route** only when
  the host's Composer autoload metadata is present to prove it; without it, it is reported like
  a vendor controller.
- Route- and middleware-level evidence cites the route table, not a file and line.
- The test-coverage signal shows that a test **exercises** a route, not that it asserts the
  business rule. Dynamic route names (`route($name)`) and URLs built entirely at runtime are not
  resolved. It can only add to write eligibility, which independently requires strong ownership
  and authorization.
- Writes on receivers whose type can't be inferred are reported as **possible** (weak) writes. A
  `GET` route with only possible writes is classified `write` with a note, not a conflict.

## Scope of this release

As of 1.2: read-only tool execution and a minimal Claude chat ([Execution](execution.md)), and
developer review of published tools ([Review](review.md)). Not yet: dynamic corroboration,
knowledge base/RAG, write execution, or an HTTP review UI — see the [Roadmap](roadmap.md).
Discovery results remain advisory; only tools published to the signed manifest are executable.

Next: [Troubleshooting](troubleshooting.md)
