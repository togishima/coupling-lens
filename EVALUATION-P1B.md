# P1b report — PHP call-graph importer + resource collector

Date: 2026-12-07. Design doc §5, §10 (P1), §11 (P1b exit: "公開Laravelで
型解決とリソース精度確認"), §12.3. Facts and hypotheses are separated;
the Go/No-go judgement for P1b is the reader's — this report contains
the measurements the exit criteria ask for.

Deliverables in this directory: `import_callgraph.py`,
`collect_resources.php`, `merge_evidence.py`, `check_fixture.py`,
`CALLGRAPH-FORMAT.md`, `IMPORTER-CHECK.md`, `COLLECTOR-CHECK.md`,
this report, and the evidence/report JSON files named below.

## 1. Call-graph format findings (part 1 recap)

Verified against ineersa/call-graph v0.1.5 + PHPStan 2.4.0 on the
hand-written fixture (full detail: CALLGRAPH-FORMAT.md,
IMPORTER-CHECK.md):

- Output is a PHPStan error-formatter product: `edges[]` with
  caller/callee class+member, call type, call-site file (absolute)
  and line, and a per-edge `unresolved` boolean; plus a
  callmap-compatible `data[]` subset. No declaration locations.
- Fixture: 35 edges, 34 resolved / 1 unresolved (97.1%); the one
  unresolved is the designed dynamic call. All 28 expected-resolved
  checklist items present.
- Blind spots (facts): closures are not nodes (their calls are
  attributed to the file's `{global}` scope); anonymous classes are
  invisible; `new` produces no edges, so constructors never appear;
  units are observed *callers* only (17 of the fixture's ~26
  callables).
- Magic-call caveat (fact): `Product::where(...)` — no such declared
  method, routed through `Model::__callStatic` at runtime — is
  reported as a *resolved* edge to `Product::where`, with no edge to
  `__callStatic`. "Resolved" therefore does not imply "the named
  member is declared", for static calls in particular.

## 2. Resource collector and merge (part 2)

`collect_resources.php` (nikic/php-parser 5.10, AST only, no type
inference engine) emits one unit per declared callable — methods,
functions, closures as their own units
(`<enclosing>::closure@<line>`), anonymous-class methods — with
lexical `call:` tokens and resources per design doc 5.1 (Eloquent
models incl. `$table`/convention resolution, DB facade literals and
raw SQL, Cache keys, Http hosts, Storage). `use` aliases are resolved
via php-parser's NameResolver; receiver types come only from local
syntactic evidence (parameters, typed/promoted properties, `new X` /
`X::...()` assignments). No application, model, or table names are
hardcoded. `merge_evidence.py` unions importer and collector units;
for units in both, the collector's operations/line/resources win
(rules documented in the script header).

## 3. Fixture verification (detail: COLLECTOR-CHECK.md)

| Metric | Value |
|---|---|
| Collector units / importer units / merged | 49 / 17 / 49 (both 17, importer-only 0, collector-only 32) |
| Resources, strict string comparison | precision 0.700, recall 0.875 |
| … with `external:` normalized to host form | precision 0.800, recall 1.000 |
| … additionally excluding cache (ground truth leaves cache undecided) | precision 1.000, recall 1.000 |
| Model tables | Order → `custom_orders` (explicit) ✓, Product → `products` (convention) ✓ |

The strict-view gap is entirely two declared format/scope
differences (external ID style; cache counted as a resource), not
extraction errors. Core run on the merged fixture evidence: 1
candidate (`placeOrder` ↔ `cancelOrder`, shared-resource-review),
where importer-only evidence produced 0.

## 4. Public app run — BookStack v26.09.3

Target: BookStack **v26.09.3** (GitHub release, published
2026-11-11), codeload tarball, extracted to `target-app/` keeping
`app/`, `routes/`, `database/` (plus `composer.json`/`composer.lock`,
needed for §5's install; `vendor/` created by that install is skipped
by the collector).

### Collector (evidence-bookstack-collector.json)

| Metric | Value |
|---|---|
| Files walked / parsed / parse errors | 652 / 652 / 0 |
| Classes indexed / Eloquent models found | 529 / 37 |
| Units (callables) | 2,983 — methods 2,276, closures 478, anon-class methods 202, `{global}` 21, functions 6 |
| Units with resources / with operations | 745 / 2,514 |
| Operation tokens (total / distinct) | 12,456 / 2,746 |
| Resource pairs by kind | db 950, cache 3, external 0 |
| Distinct db resources | 42 |
| db extractions by via | model-typehint 506, model-instance 467, model-static 233, db-table 189, relation 69, model-new 36 |

Top operation tokens: `call:trans` 347, `call:where` 318,
`call:env` 214, `call:...Route::get` 195,
`call:...Schema::table` 161, `call:redirect` 159,
`call:...DB::table` 149, `call:get` 142, `call:view` 141,
`call:count` 122, `call:user` 116, `call:...Request::input` 109.

Facts worth noting: the Http facade produced **zero** resources
(BookStack's outbound HTTP does not go through the `Http` facade in
the walked code), and Cache produced 3 (the app wraps cache access
behind its own classes). `Schema::table` calls (161, migrations) are
not resources under the collector's spec.

### Merge (evidence-bookstack.json)

Importer 2,108 units; collector 2,983; **merged 3,201** — both 1,890
(547 of those with byte-identical operation sequences),
importer-only 218, collector-only 1,093. The importer-only units are
predominantly trait methods: PHPStan attributes a trait method's
calls to each *using* class (e.g. `LoginController::throttleKey`),
the collector attributes them to the trait that declares them (e.g.
`HandlesPartialLogins::...`, or a vendor trait that is not walked at
all). Both views are kept (union); the identity models genuinely
differ here.

### Core run

The core (with `--df-cap-frac 0.1 --df-cap-min 50 --gate-extract
--demote-local`) **refused the full merged evidence**: candidate-pair
generation (any shared token) yields **223,309 pairs**, above the
core's hard bound of 100,000 (`ValueError: P0 candidate limit
exceeded`). Largest posting lists: `db:...:entities` 290 units,
`call:trans` 215, `call:where` 210, `Schema::table` 202,
`db:...:users` 171. This is a measured scalability fact about the
P0 core, not a collector failure.

A second run over the 745 resource-bearing units only (same options;
file: evidence-bookstack-subset.json) completed: 81,772 pairs
considered, **511 candidates**:

| Pattern | Count |
|---|---|
| shared-resource-review | 428 |
| extract-use-case-candidate | 46 |
| similar-operation-sequence | 37 |

Top 20 (all `shared-resource-review`, score 1.000 — resource signal
only, identical resource sets):

| # | A | B | Shared |
|---|---|---|---|
| 1 | ActivityQueries::userActivity | NotificationHandler::handle | activities, users |
| 2 | Activity::user | NotificationHandler::handle | activities, users |
| 3 | BaseNotificationHandler::sendNotificationToUserIds | UserEntityWatchOptions::__construct | entities, users |
| 4 | CommentCreationNotificationHandler::handle | NotificationHandler::handle | activities, users |
| 5 | CommentMentionNotificationHandler::handle | NotificationHandler::handle | activities, users |
| 6 | NotificationHandler::handle | PageCreationNotificationHandler::handle | activities, users |
| 7 | NotificationHandler::handle | PageUpdateNotificationHandler::handle | activities, users |
| 8 | BaseActivityNotification::buildPagePathLine | UserEntityWatchOptions::__construct | entities, users |
| 9 | UserEntityWatchOptions::__construct | Entity::ownedBy | entities, users |
| 10 | UserEntityWatchOptions::__construct | PermissionsUpdater::updateOwnerFromId | entities, users |
| 11 | UserEntityWatchOptions::__construct | UserRepo::migrateOwnership | entities, users |
| 12–16 | UserEntityWatchOptions::__construct | FavouriteFactory / WatchFactory / DeletionFactory / PageRevisionFactory / AttachmentFactory ::definition | entities, users |
| 17 | EntityProvider::__construct | Page::allRevisions | entities, page_revisions |
| 18 | EntityProvider::__construct | Page::currentRevision | entities, page_revisions |
| 19 | EntityProvider::__construct | PageRevision::page | entities, page_revisions |
| 20 | EntityProvider::__construct | PageRepo::updatePageDraft | entities, page_revisions |

(Full unit ids in core-report-bookstack.json / .md.)

## 5. Precision and resolution on the public app

### 5a. Resource precision — 20 sampled table mappings

Sample: 15 model mappings (5 explicit `$table`, 10 convention) + 5
`DB::table` literals, each verified by reading the model file, the
migrations, and/or the call site.

**First collector run: 17/20 correct.** Failures, named:

1. `EntityPageData` → extracted `entity_page_datas`; actual table
   `entity_page_data` (created by migration
   2025_09_15_132850; also queried literally as
   `DB::table('entity_page_data')` at app/Uploads/ImageService.php:188).
2. `EntityContainerData` → extracted `entity_container_datas`;
   actual `entity_container_data` (same migration).
   Both failures are one bug: the pluralizer treated `data` as a
   regular noun; doctrine-inflector (Laravel's rule source) treats
   it as uncountable.
3. `BookStack\App\Model` → `models`: the class is BookStack's
   app-wide base model (app/App/Model.php, extends the Eloquent
   model, not declared abstract). No `models` table exists. 24
   extractions reference this class (mostly type-hints against the
   base class) and emit the phantom resource
   `db:unknown:unknown:models`.

The pluralizer was fixed (doctrine-inflector uncountable list) and
both targets re-run: fixture results are byte-identical, and items 1
–2 now extract correctly. **Post-fix sample score: 19/20**, the only
remaining failure being the base-class mapping (item 3), which is an
identity question (is a shared base model itself a resource-bearing
model?), not a pluralization error.

Verified-correct highlights: `User` → `users` (explicit);
`Book`/`Page`/`Chapter`/`Bookshelf`/`BookChild` → `entities`
(explicit `$table` on their shared parent `Entity` — the collector
follows inheritance for `$table`, as Eloquent does);
`EntityPermission` → `entity_permissions` and `RolePermission` →
`role_permissions` (convention; neither name appears as a
`Schema::create` in current migrations because both tables arrived
there via renames — confirmed current via the 2025_09_15 /
2025_09_02 migrations and app-code usage); `permission_role`
(pivot, created 2015, still used by current app code);
`new_entity_permissions` (a real table within the 2022 migration
that creates and uses it); `migrations` (StatusController reads the
framework table); `bookshelves` (a correct literal for its 2022
call site; the table itself was dropped in the 2025 entity
refactor — the collector reports what code touches, including
historical migrations).

### 5b. Type resolution — phpstan + ineersa/call-graph on BookStack

Completed (not time-boxed out):

- `composer install` in target-app: success (exit 0, `--no-scripts`;
  artisan post-install steps need a configured app and are out of
  scope for static analysis).
- phpstan 2.4.0 + call-graph, level 0, paths app/routes/database,
  BookStack's own autoloader supplied via `-a`, ~40 s per run.
- **Edges: 12,389 — resolved 12,231 (98.7%), unresolved 158 (1.3%)**
  (evidence-bookstack-extended.json). Importer units: 2,108.

Two process facts: (1) the call-graph JSON formatter writes nothing
if *any* non-callgraph error is present in the result (it delegates
to the table formatter), so unrelated level-0 errors had to be
ignored in the analysis config to obtain the JSON at all — on
BookStack the blocker was 66 `class.notFound` errors, all for
global-alias facade classes (next section). (2) The static PHP
build cannot load PHPStan's optional turbo-ext; the same warning
appeared in part 1 and analysis completed regardless.

## 6. Facade behaviour on real Laravel code (observed)

The fixture's facades are stubs imported by FQCN; BookStack shows
three real-world patterns:

1. **FQCN imports** (`use Illuminate\Support\Facades\DB;` — 53
   files in the walked tree import it so; 58 files contain `DB::`
   calls): resolve syntactically for the collector and for PHPStan.
   Unremarkable — matches the fixture model.
2. **Global-alias imports** (`use DB;`): Laravel registers `DB` as a
   runtime class alias for the facade. To php-parser the name
   resolves to the single-part root name `DB`; to PHPStan without
   Larastan it is an *unknown class* (the 66 `class.notFound`
   errors above — PHPStan has no alias loader). The collector
   initially missed these extractions entirely; after adding
   Laravel's default alias table (`Facade::defaultAliases()`)
   mapping, db-table extractions rose 141 → 189 (+48) and units
   with resources 739 → 745. So: on real Laravel code, facade calls
   do **not** uniformly "resolve to the facade class" — resolution
   depends on which import style the file uses, and each tool sees a
   different subset by default.
3. **Non-literal arguments**: `UserRepo` calls `DB::table($table)`
   with a variable table name (line 222) next to a literal
   `DB::table('entities')` (line 268). The literal is extracted;
   the variable one is not, by design.

BookStack additionally defines its own facade namespace
(`BookStack\Facades\Activity`, imported by UserRepo). These are
ordinary classes to both tools; the collector does not treat them
as Illuminate facades (their methods are not DB/Cache/Http calls),
which matched expectations — no resource semantics attach to them.

## 7. Limitations

Facts about the implementation as measured above:

- **Magic calls**: per §1, the importer's `unresolved` flag
  overstates resolution for magic static calls; the collector has
  the dual property — it records `Product::where` as a model
  reference (correct resource, since the class is a model) without
  claiming the method exists.
- **Collector type knowledge is local and syntactic**: no DI
  container, no factory return types, no chained-builder inference
  (`DB::table('x')->insert()` yields a bare `call:insert` where
  PHPStan yields `Builder::insert`). Variable typing is
  flow-insensitive within a callable.
- **Resource signal leans on type-hints**: 506 of 1,500 db
  extractions are model type-hints (parameters/returns). A callable
  that merely *mentions* a model type is counted as accessing its
  table; that is the spec's rule (§5.1 resource = reference), but it
  inflates R for pass-through code (factories in the top-20 are an
  instance).
- **Base-model phantom**: a shared base model class is itself
  indexed as a model (§5a item 3).
- **Trait identity divergence** between importer and collector
  (§4) means trait-heavy codebases get two partial views in the
  merged evidence rather than one reconciled view.
- **Migrations are walked as code**: historical `DB::table`
  literals (e.g. `bookshelves`) enter the evidence. They are true
  call-site facts but describe dropped tables.
- **Core scalability**: the P0 core's pair bound (100,000) is below
  what a 3,201-unit real codebase generates (223,309 pairs); the
  full-evidence candidate list for BookStack therefore does not
  exist yet, and §4's candidate counts come from the
  resource-bearing subset only.
- Pluralization implements the standard Laravel
  (doctrine-inflector) regular rules plus a small irregular map and
  the doctrine uncountable list; uncommon irregulars outside the
  map will be pluralized wrongly, silently. `$table` inheritance is
  followed; a model whose table is set dynamically (constructor,
  `setTable()`) is not detected.
- Single snapshot, single application; no recall ground truth
  exists for BookStack, so §5a is a 20-item sample, not a rate for
  the whole extraction set (the 37 model mappings were additionally
  cross-checked against migration `Schema::create` names: 32/37
  match directly; the 5 remainder are the 2 rename cases and the
  base-class case verified individually in §5a, plus items 1–2
  before the pluralizer fix, which match after it).

## 8. Hypotheses (not established by the measurements above)

- The dominance of `shared-resource-review` at score 1.000 suggests
  the R signal, as extracted (type-hint heavy), saturates on real
  code: many pairs share identical resource *sets* without sharing
  behaviour. Whether the P1a iteration-2 options (df-cap etc.) plus
  a B requirement would rank genuinely-shared use cases above
  these is testable but was not tested here.
- The trait divergence (§4) is probably the largest single source
  of importer/collector disagreement on Laravel codebases
  generally, since Laravel's own auth/session traits are widely
  used; one codebase is not evidence for "generally".

## Reproduction

```bash
# collector + merge + fixture check
cd tools && php ~/.local/bin/composer require nikic/php-parser:^5.0   # once
cd .. && ./tools/php/php collect_resources.php fixture-app \
    --snapshot p1b-fixture-2026-12-07 \
    --output evidence-fixture-collector.json --report collector-fixture-report.json
python3 merge_evidence.py --importer evidence.json \
    --collector evidence-fixture-collector.json \
    --output evidence-fixture-merged.json --report merge-fixture-report.json
python3 check_fixture.py evidence-fixture-merged.json collector-fixture-report.json

# BookStack
curl -sL https://codeload.github.com/BookStackApp/BookStack/tar.gz/refs/tags/v26.09.3 \
  | tar -xz -C /tmp   # then copy app/ routes/ database/ composer.json composer.lock to target-app/
./tools/php/php collect_resources.php target-app --snapshot bookstack-v26.09.3 \
    --output evidence-bookstack-collector.json --report collector-bookstack-report.json
cd target-app && ../tools/php/php ~/.local/bin/composer install --no-interaction --no-scripts
cd ../tools-bookstack && ../tools/php/php -d memory_limit=3G vendor/bin/phpstan analyse \
    -c phpstan.neon -a ../target-app/vendor/autoload.php --no-progress
cd .. && python3 import_callgraph.py callgraph-bookstack-raw.json --root "$PWD/target-app" \
    --snapshot bookstack-v26.09.3 --output evidence-bookstack-importer.json \
    --extended-output evidence-bookstack-extended.json
python3 merge_evidence.py --importer evidence-bookstack-importer.json \
    --collector evidence-bookstack-collector.json \
    --output evidence-bookstack.json --report merge-bookstack-report.json
python3 ../repo/coupling_lens.py evidence-bookstack-subset.json \
    --output core-report-bookstack.json --markdown core-report-bookstack.md \
    --df-cap-frac 0.1 --df-cap-min 50 --gate-extract --demote-local
```
