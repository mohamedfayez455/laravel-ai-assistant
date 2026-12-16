# Business operations

[← Documentation](../README.md)

## Operations, not routes

The unit of discovery is a **business operation** — a unit of business intent such as
"cancel an order" — not a route. The number of future AI tools should not equal the number of
routes:

- A web route and an API route can call the **same controller method** → one operation.
- Two controllers can delegate to the **same service method** → one operation.
- One controller can expose several genuinely different operations → several operations.

## Grouping rules

Routes are merged only on concrete evidence, never on similar names:

| Signal | Strength | Result |
| --- | --- | --- |
| Routes share the exact handler (`Class@method`) | Verified fact | Merged into one operation with several entry points |
| Operations delegate to the same service method (found by one-hop call analysis) | Strong inference | Merged |
| Operations call the same service **class** but different methods | — | Kept separate, flagged *related* in `grouping_notes` |
| Anything else (e.g. similar names) | — | Kept separate |

When unsure, the engine keeps operations separate. Every merge and every "related, kept
separate" decision is explained in `grouping_notes`.

When merged entry points disagree on authentication (one protected, one open), the operation
gets a **conflict** — that usually points at a route that was exposed by mistake.

## Slugs

Each operation gets a slug built from the controller's short name and the action:

| Controller method | Slug |
| --- | --- |
| `OrderController@index` | `order.list` |
| `OrderController@show` | `order.get` |
| `OrderController@store` | `order.create` |
| `OrderController@update` | `order.update` |
| `OrderController@destroy` | `order.delete` |
| `OrderController@cancel` | `order.cancel` |
| `CancelOrderController` (invokable) | `cancel-order` |

**Uniqueness.** When two controllers share a short name in different namespaces, slugs are
qualified with the shortest namespace part that tells them apart. Namespace segments shared by
every colliding controller are ignored:

| Controller | Slug |
| --- | --- |
| `App\Modules\Home\Controllers\Admin\HomeController@index` | `admin.home.list` |
| `App\Modules\Home\Controllers\Site\HomeController@index` | `site.home.list` |
| `App\Modules\Users\Controllers\Site\Auth\LogoutController@logout` | `users.logout.logout` |
| `App\Modules\Customers\Controllers\Site\Auth\LogoutController@logout` | `customers.logout.logout` |

If two actions of the same controller collide (e.g. `index` aliases to `list` and a method is
literally named `list`), the raw method names are used (`order.index`, `order.list`). A numeric
suffix is the final guarantee. Slugs are unique within a report.

## Kinds

| Kind | Assigned when |
| --- | --- |
| `read` | Only `GET` routes and no writes observed |
| `write` | A mutating verb (`POST`/`PUT`/`PATCH`) or an observed write |
| `destructive` | A `DELETE` route, or an observed `delete`/`forceDelete`/`destroy`/`truncate`/`deleteQuietly`/`forceDeleteQuietly`/`deleteOrFail`/`forceDestroy` |
| `unknown` | Not enough evidence |

A `GET` route that writes is classified `write` **and** gets a conflict — the verb and the
behaviour disagree.

Next: [Evidence model](evidence-model.md)
