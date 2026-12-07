# Fixture app — ground truth for P1b call-graph verification

A hand-written, framework-free codebase that mimics Laravel idioms. The
Illuminate classes it references are minimal stubs in `stubs/illuminate.php`
so a static analyzer can resolve facade/model calls to concrete declarations,
as it would against real Laravel.

The scenario: **one business operation (`CheckoutService::placeOrder`) is
assembled from four entry points** — two web controllers, a console command,
a queued job — plus a fifth path, a closure route handler that news up the
service manually.

## Expected call resolutions

"Resolved" = the call graph should contain an edge to the named concrete
callee. "Unresolved" = no concrete callee can be determined statically; the
edge should be absent or explicitly marked unresolved (whichever the tool
does — the importer check records which).

### Entry points → CheckoutService (all expected RESOLVED)

| Caller | Callee | Why it should resolve |
|---|---|---|
| `OrderController::store` (app/Http/Controllers/OrderController.php:16) | `CheckoutService::placeOrder` | constructor-injected typed property |
| `OrderController::cancel` (:25) | `CheckoutService::cancelOrder` | same |
| `ApiOrderController::store` (app/Http/Controllers/ApiOrderController.php:15) | `CheckoutService::placeOrder` | constructor-injected typed property |
| `ApiOrderController::store` | `ApiOrderController::payload` | private method on `$this` |
| `ApiOrderController::payload` (:23) | `Request::input` (stub) | typed parameter |
| `ImportOrdersCommand::handle` (app/Console/Commands/ImportOrdersCommand.php:21) | `CheckoutService::placeOrder` | constructor-injected typed property |
| `PlaceOrderJob::handle` (app/Jobs/PlaceOrderJob.php:19) | `CheckoutService::placeOrder` | method-injected typed parameter |
| closure in routes/web.php:11 (`Route::post('/orders', ...)`) | `CheckoutService::placeOrder` | `new CheckoutService()` local — resolvable IF closures are analyzed as callables |
| `OrderController::store` | `Request::validate` (stub) | typed parameter |

### Inside CheckoutService

| Caller | Callee | Expected |
|---|---|---|
| `CheckoutService::placeOrder` (app/Services/CheckoutService.php:17) | `Product::find` (stub `Model::find`) | RESOLVED (static, known class) |
| `placeOrder` | `Product::decrementStock` | RESOLVED |
| `placeOrder` | `Order::__construct` (implicit) / `Order::save` (stub `Model::save`) | RESOLVED |
| `placeOrder` | `DB::table` (stub facade) then `Builder::insert` | RESOLVED (both hops statically known) |
| `placeOrder` | `Cache::put` (stub facade) | RESOLVED |
| `placeOrder` | `Http::post` (stub facade) | RESOLVED |
| `CheckoutService::cancelOrder` (:42) | `Order::cancel`, `DB::table`, `Builder::insert`, `Cache::forget` | RESOLVED |
| `CheckoutService::findProductBySku` (:54) | `Product::where` — does not exist; routed through `Model::__callStatic` | UNCERTAIN: resolved to `__callStatic`, resolved to nothing, or marked unresolved — record actual behavior |
| `CheckoutService::lastPlacedStatus` (:61) | `Cache::get` (stub facade) | RESOLVED |

### Models

| Caller | Callee | Expected |
|---|---|---|
| `Order::markAsPaid` (app/Models/Order.php:14) | `Model::save` (stub) | RESOLVED |
| `Order::cancel` (:20) | `Model::save` (stub) | RESOLVED |
| `Product::decrementStock` (app/Models/Product.php:14) | `Model::save` (stub) | RESOLVED |

### Command / job extras

| Caller | Callee | Expected |
|---|---|---|
| `ImportOrdersCommand::handle` | `DB::table`, `Builder::insert` | RESOLVED |

### Dynamic call — expected UNRESOLVED

| Caller | Call | Expected |
|---|---|---|
| `DynamicDispatcher::dispatch` (app/Support/DynamicDispatcher.php:12) | `$this->{$method}()` | UNRESOLVED — method name is runtime data. Neither `ping` nor `status` may legitimately be reported as a resolved callee. |

### Closures and anonymous class — behavior to record

| Construct | Location | What to record |
|---|---|---|
| Closure route handler returning a literal | routes/web.php:7 | Does it become a graph node? Under what key? |
| Closure route handler calling the service | routes/web.php:11 | Same; is the `placeOrder` edge attributed to the closure or lost? |
| Anonymous class `format()` | app/Support/ReportGenerator.php:18 | Does it become a node? Under what key? |
| `ReportGenerator::render` (:27) | calls `ReportFormatter::format` (interface) | Interface dispatch: resolved to the interface method, to the anonymous implementation, to all implementations, or unresolved — record actual. |
| `ReportGenerator::generate` (:14) | `$this->render(...)` | RESOLVED |

## Expected resources per callable (for the part-2 resource collector)

Resource IDs follow design doc §5.1. Connection/schema are not knowable from
this fixture, so they are `unknown`.

| Callable | Resources |
|---|---|
| `CheckoutService::placeOrder` | `db:unknown:unknown:products` (read, via find + stock write), `db:unknown:unknown:custom_orders` (write), `db:unknown:unknown:order_events` (write), `external:hooks.example.com:POST /order-placed` |
| `CheckoutService::cancelOrder` | `db:unknown:unknown:custom_orders` (write), `db:unknown:unknown:order_events` (write) |
| `CheckoutService::findProductBySku` | `db:unknown:unknown:products` (read) |
| `ImportOrdersCommand::handle` | `db:unknown:unknown:import_batches` (write) |
| `Order` model | table is `custom_orders` (explicit `$table`) |
| `Product` model | table is `products` (naming convention; no `$table` property) |

Cache keys are intentionally not listed as resources here: whether cache
access counts as a resource is a part-2 design decision.
