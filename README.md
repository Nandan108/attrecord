# attrecord

[![CI](https://github.com/Nandan108/attrecord/actions/workflows/ci.yml/badge.svg)](https://github.com/Nandan108/attrecord/actions/workflows/ci.yml)
[![Coverage](https://codecov.io/gh/nandan108/attrecord/branch/main/graph/badge.svg)](https://codecov.io/gh/nandan108/attrecord)
[![Packagist Version](https://img.shields.io/packagist/v/nandan108/attrecord)](https://packagist.org/packages/nandan108/attrecord)
[![PHP Version](https://img.shields.io/packagist/php-v/nandan108/attrecord)](https://packagist.org/packages/nandan108/attrecord)
[![License](https://img.shields.io/packagist/l/nandan108/attrecord)](LICENSE)

Lightweight PHP 8.1+ attribute-driven active-record layer.

- Declare schema with PHP attributes — no XML, no YAML, no separate migration files
- **Emit `CREATE TABLE` directly from the attributes** — single source of truth for column type, defaults, unique keys, indexes, and FK constraints; MySQL/MariaDB, PostgreSQL **and** SQLite
- **Dialect-portable** — MySQL/MariaDB, PostgreSQL, and SQLite share one code path for CRUD, batch upserts, eager loading, and DDL; binary columns bind correctly on all three (PG `bytea` / SQLite `BLOB` included). Advisory locks are available on MySQL/MariaDB and PostgreSQL
- **camelCase PHP / snake_case SQL** via per-column `name:` override (no auto-conversion — [decision documented](docs/design-note-no-name-auto-conversion.md))
- Dirty-tracking — `save()` only writes changed columns
- Column casting — map columns to value objects / JSON / custom types via `#[Cast]` attributes ([docs](docs/column-casting.md))
- Bulk upsert via `RecordSet::upsertAll()` with a single SQL statement — optionally chunked (`upsertAll(chunkSize:)`) for very large, resumable batches; plus `insertAll()` — a plain insert-only writer for append-only tables (ledgers/outboxes), no upsert semantics
- Write-once tables enforced at runtime — `AppendOnly` (no updates, no deletes) and `Immutable` (no updates; deletes allowed, for content-addressed rows that can be reaped and re-interned), with `#[Mutable]` to exempt a column that is metadata rather than content
- Optional automatic retry of transient transaction conflicts (deadlock / lock-wait / serialization / `SQLITE_BUSY`) via the `RetryingDbSession` decorator
- Relation loading with no N+1 queries — `load()` / `loadMissing()` (variadic, shared-prefix); nine
  relation types incl. **many-to-many** (pivot) and **has-many-through**
- Lifecycle hooks — `beforeSave()`/`afterSave()`, `beforeDelete()`/`afterDelete()`, `afterLoad()`
- Auto-managed timestamps via `#[CreatedAt]` / `#[UpdatedAt]`
- Column defaults may be given as a **backed enum case** (`default: Status::Active`) — the only form that parses on PHP 8.1
- find-or-create ergonomics — `firstOrNew()` / `findOrCreate()` / `updateOrCreate()` (array-match)
- Aggregate finders — `countWhere()` / `sumWhere()` / `avgWhere()` / `minWhere()` / `maxWhere()` / `existsWhere()`
- Domain invariants enforced at assignment and save time via a `validate()` hook
- Deadlock-safe locking helpers (`LockTier`, `LockSet`, `Transaction`) + advisory locks
- Unique-key aware upserts — single (`upsertByUniqueKey`) and bulk (`RecordSet::upsertAllByUniqueKey`), with an optional **auto-increment-burn-free** mode; plus `updateByUniqueKey`
- Constraint-only foreign keys via `#[ForeignKey]` — declare an FK whose target has no Record (or that you don't want to hydrate)
- Table-level CHECK constraints via `#[Check]` — a row-local invariant the database enforces, on all three dialects
- Inbound foreign keys via `ReferenceReader` — "what points **at** this row?", answered from the live catalogue, in bulk
- Three included `DbSession` adapters: **PDO** (works with MySQL, MariaDB, PostgreSQL, and SQLite), plus MySQL/MariaDB-only **mysqli** and WordPress **`wpdb`**
- Psalm-clean at level 1

---

## How it compares

attrecord sits in a deliberately narrow spot — a lean, standalone Active Record — rather than
competing head-on with the full-scope ORMs. This table is here to help you *place* it, not to crown
a winner: Doctrine and Eloquent are mature, battle-tested, and far larger in scope and ecosystem.
[php-activerecord](https://github.com/php-activerecord/activerecord) — the long-standing Rails-style
port — is the closest sibling by pattern and lean/zero-dependency niche; it's included to show where
attrecord's *typed, schema-authoring, contention-hardened* design diverges from the classic
*dynamic, DB-introspecting* Active Record.

|  | **attrecord** | **php-activerecord** | **Doctrine ORM** | **Eloquent** |
| --- | --- | --- | --- | --- |
| Pattern | Active Record | Active Record | Data Mapper | Active Record |
| Framework coupling | Standalone, framework-agnostic | Standalone, framework-agnostic | Standalone (Symfony-friendly) | Laravel-native (standalone via `illuminate/database`) |
| Runtime dependencies | **None** | **None** (PDO ext) | Several (DBAL, …) | `illuminate/*` |
| Install footprint (`vendor/`) | **1 package · ~587 KB** | 1 package · ~280 KB | ~22 packages · ~1.6 MB | ~26 packages · ~2.3 MB |
| Schema mapping | PHP 8 attributes only | **Introspected from the live DB** (no code mapping) | Attributes / XML / YAML | Conventions (schema lives in migrations, not the model) |
| Column access / typing | **Typed properties** (psalm-checked) | Dynamic `__get`/`__set` (magic) | Typed properties | Dynamic `$attributes` (magic) |
| Schema changes | Emits `CREATE TABLE` from attributes; **declarative convergence** (diff the live DB against the attributes, apply a classified plan — no migration files) via the optional `attrecord-migrations` companion, kept out of core on purpose | None — the DB *is* the source; no DDL/migrations | `doctrine/migrations` | Laravel migrations |
| Query building | Finders + immutable `WhereClause` + `RawSql` | Dynamic finders + string conditions (`find_by_x`) | DQL + QueryBuilder | Fluent query builder |
| Relation types | has-many / belongs-to / has-one, **polymorphic**, many-to-many, has-many-through | `has_many` / `belongs_to` / `has_one` / HABTM / `through`; no polymorphic | `OneToOne` / `OneToMany` / `ManyToOne` / `ManyToMany`; no polymorphic associations (inheritance mapping instead), no `through` shorthand | Richest set: `hasOne`/`hasMany`/`belongsTo`/`belongsToMany`, `hasOneThrough`/`hasManyThrough`, full `morph*` family |
| Relation loading | **Imperative eager only** — `load()` / `loadMissing()`, one `IN (…)` per level; accessing an unloaded relation **never queries**, so an N+1 has to be written rather than tripped into | **Lazy** on property access; `include` for eager loading | **Lazy** by default via proxies; eager via fetch mode or DQL `JOIN FETCH` | **Lazy** on property access; `with()` eager, `load()` deferred-eager, opt-in `preventLazyLoading()` guard |
| Identity map / unit of work | **Neither** — each record persists itself via `save()`; an opt-in identity map + batched flush is planned as the `attrecord-uow` companion package | Neither — per-record `save()` | **Both** — `persist()` + `flush()`, change-sets diffed against load-time state, FK-ordered commit | Neither — per-model `save()` |
| Backends | MySQL/MariaDB, PostgreSQL, SQLite | MySQL, PostgreSQL, SQLite | Many (via DBAL) | MySQL, PostgreSQL, SQLite, SQL Server |
| Driver / session layer | Pluggable `DbSession`: PDO, **mysqli, wpdb** + retry decorator | **PDO only** | DBAL | PDO |
| Bulk writes | First-class, one statement per operation — never a per-row loop: `insertAll()` (multi-row INSERT, insert-only), `upsertAll()` (deadlock-safe 3-step keyed upsert), `upsertAllByUniqueKey()` (auto-increment-burn-free), `deleteAll()`, set-based `updateWhere()`; opt-in per-chunk-commit chunking | None — row-at-a-time `save()` | `flush()` emits **one INSERT per entity** (statement reuse, not multi-row `VALUES`); set-based `UPDATE`/`DELETE` via DQL, bypassing the UoW; no upsert; "batching" = flush + clear every N | `insert()` (multi-row), `upsert()` (multi-row `ON DUPLICATE KEY`/`ON CONFLICT`), query-builder `update()`/`delete()`; no lock-ordering or chunk-commit primitive |
| DB-computed values (read-back) | `readBack` auto-detects the columns a write left diverged — fired defaults, and generated columns via an expression-dependency scan — and **folds them into `RETURNING`** on PostgreSQL/SQLite (same round-trip), scoped `SELECT` on MySQL; issues nothing when nothing diverged | None — re-`find()` by hand | `Column(generated:)` triggers a refresh `SELECT` for marked columns; refetched unconditionally, no dependency analysis | None automatic — `refresh()` re-reads the whole row |
| Concurrency | Pessimistic: tier-ordered `FOR UPDATE` (`LockSet`) + advisory locks; optimistic: `#[Version]`; plus a transient-conflict retry decorator | None | Pessimistic + optimistic (`@Version`) locking | `lockForUpdate()` / `sharedLock()`; no optimistic-locking primitive |
| Maturity / ecosystem | **Young, pre-1.0, small** | Mature (since 2010), established | Mature, large | Mature, very large |

<sub>attrecord and php-activerecord ship as a **single package with zero runtime dependencies**
(php-activerecord needs a PDO driver extension); their figures are shipped source — attrecord `src/`
≈ 587 KB at v0.24.0 across 85 files, php-activerecord `lib/` ≈ 280 KB. A large share of attrecord's
raw figure is prose: 48% of those bytes are comments, leaving ~303 KB of code — so it compresses to
**~193 KB zipped**, and the whole `composer require` download (adding README + LICENSE +
composer.json) is **~232 KB zipped**. All four columns are uncompressed on-disk sizes, which is the
number that matters for a `vendor/` directory; the zipped figures are attrecord's alone and are not
a comparison. The optional
[attrecord-migrations](https://github.com/Nandan108/attrecord-migrations) companion adds ~202 KB of
source at v0.11.1 (~88 KB as a `composer require` download) for consumers who want schema convergence. The dependency points one way — it
requires attrecord, not the reverse — so `composer require nandan108/attrecord` never brings it
along; you get it only by asking for it.
Doctrine and Eloquent figures are a full `composer require --prefer-dist` install **including their
dependency trees** (`doctrine/orm`, `illuminate/database`); counts and sizes vary by version.</sub>

**Reach for php-activerecord** when you want the classic Rails-style experience over an *existing*
database — dynamic finders, magic attributes, a mature validations / callbacks / serialization suite,
15 years of battle-testing — you're on PDO, and you're happy to let the live schema be the source of
truth rather than authoring it in code.

**Reach for Doctrine** when you have a rich domain model and want data-mapper purity — identity map,
unit of work, lazy object graphs, DQL, a full migrations toolchain — and don't mind the weight.

**Reach for Eloquent** when you're in Laravel (or want its ergonomics standalone) and value the
convention-driven speed and enormous ecosystem.

**Reach for attrecord** when you want a small, dependency-free, framework-agnostic Active Record
where the PHP class *is* the schema (attributes → emitted DDL, with declarative schema convergence
in the optional [attrecord-migrations](https://github.com/Nandan108/attrecord-migrations)
companion); when you want your **columns to be typed properties your analyser and IDE can actually
see** — the other Active Records reach columns through magic accessors, so every one of them is
`mixed` to a static analyser, while attrecord's own surface is Psalm-clean at level 1; and when you
need strong multi-backend, bulk-write, and concurrency ergonomics — accepting a young, pre-1.0
library with a deliberately smaller surface and ecosystem.

---

## Background — old ideas, young package, lean by necessity

attrecord didn't start from a blank page. Most of its design — the attribute-declared schema, the
deadlock-safe bulk-write and locking patterns, the dialect-portable DDL — was distilled from a
production ERP I built and ran for over a decade (2012–2023). The *package* is young and pre-1.0;
the *ideas* have years of production mileage.

Its shape comes from where it runs today: a distributed WooCommerce plugin, where the data layer
ships *inside* the plugin zip and its dependencies can collide with whatever other plugins have
vendored on the same site. There, a twenty-package ORM isn't an option — zero runtime dependencies
and a small footprint are survival constraints, not preferences. So attrecord is dependency-free and
framework-agnostic (the WordPress `wpdb` adapter is optional; the core has no WP coupling), and that
constraint is permanent: its primary consumer is still a bundled plugin, so "one package, no
dependencies" is a design invariant — not a stage it will grow out of.

---

## Installation

```bash
composer require nandan108/attrecord
```

Requires PHP 8.1+. No runtime dependencies.

---

## Documentation

This README is the narrative guide. Deeper references live in [`docs/`](docs/):

- [llm-reference.md](docs/llm-reference.md) — exhaustive, AI-ingestion-oriented reference
  (every attribute, method signature, enum, dialect difference, and invariant in one place)
- [ddl-generation.md](docs/ddl-generation.md) — `CREATE TABLE` emission (MySQL, PostgreSQL, SQLite)
- [column-casting.md](docs/column-casting.md) — the `#[Cast]` family and `JsonCastable`
- [where-clause.md](docs/where-clause.md) — the `WhereClause` builder grammar
- [polymorphic-relations.md](docs/polymorphic-relations.md) — morph relations
- [arch-concurrency.md](docs/arch-concurrency.md) — production locking model, retryable-error classification, `RetryingDbSession`
- [arch-bulk-update-scaling.md](docs/arch-bulk-update-scaling.md) — the join-based bulk-`UPDATE` emitter and `upsertAll()` chunking rationale
- [arch-unit-of-work.md](docs/arch-unit-of-work.md) — the planned `attrecord-uow` companion package: opt-in identity map + state-derived flush (and the non-goals fence)
- [arch-migrations.md](docs/arch-migrations.md) — the design behind the [`attrecord-migrations`](https://github.com/Nandan108/attrecord-migrations) companion package: declarative schema convergence (introspect → diff → classified `plan()`/`apply()`), not migration files
- [arch-schema-extension.md](docs/arch-schema-extension.md) — how a package that does not own a Record adds columns to its table: subclassing for typed access, root-delta registration, the default-or-nullable rule, and why dynamic properties are rejected
- [design-note-no-name-auto-conversion.md](docs/design-note-no-name-auto-conversion.md) — why no auto snake/camel conversion

---

## Quick start

### 1 — Define your records

```php
use Nandan108\Attrecord\Record;
use Nandan108\Attrecord\Attribute\{Table, Column, Relation};
use Nandan108\Attrecord\Caster\EnumCaster;
use Nandan108\Attrecord\Enum\{ColumnType, RelationType};

enum OrderStatus: string
{
    case Draft = 'draft';
    case Placed = 'placed';
    case Shipped = 'shipped';
}

#[Table(name: 'orders')]
class Order extends Record
{
    #[Column(ColumnType::BigIntUnsigned, autoIncrement: true)]
    public ?int $id = null;

    #[Column(ColumnType::Enum)]                // ENUM(...) value set derived from OrderStatus' cases
    #[EnumCaster(OrderStatus::class)]
    public OrderStatus $status = OrderStatus::Draft;

    #[Column(ColumnType::Decimal, precision: 10, scale: 2, nullable: true)]
    public ?float $total = null;

    #[Column(ColumnType::DateTime, nullable: true)]
    public ?\DateTimeImmutable $placed_at = null;

    /** @var RecordSet<OrderLine>|null */
    #[Relation(RelationType::OneToMany, class: OrderLine::class, foreignKey: 'order_id')]
    public ?\Nandan108\Attrecord\RecordSet $lines = null;
}

#[Table(name: 'order_lines')]
class OrderLine extends Record
{
    #[Column(ColumnType::BigIntUnsigned, autoIncrement: true)]
    public ?int $id = null;

    #[Column(ColumnType::BigIntUnsigned)]
    public int $order_id = 0;

    #[Column(ColumnType::VarChar, length: 200)]
    public string $sku = '';

    #[Column(ColumnType::IntUnsigned)]
    public int $qty = 1;

    #[Relation(RelationType::ManyToOne, class: Order::class, foreignKey: 'order_id')]
    public ?Order $order = null;
}
```

### 2 — Bootstrap once

```php
use Nandan108\Attrecord\Connection;
use Nandan108\Attrecord\Dialect\MysqlDialect;
use Nandan108\Attrecord\Session\PdoDbSession;

$pdo  = new PDO('mysql:host=127.0.0.1;dbname=shop;charset=utf8mb4', 'user', 'pass');
$conn = new Connection(new PdoDbSession($pdo), new MysqlDialect());

Record::setConnection($conn);
```

Per-class override (e.g. a multi-tenant setup):

```php
Record::setConnection($tenantConn, forClass: Order::class);
```

Optional: prefix every `Record` subclass table name globally (useful for WordPress or
multi-tenant single-DB setups). Call before any DB operation:

```php
Record::setTablePrefix('wp_');   // Order → `wp_orders`, OrderLine → `wp_order_lines`
```

The prefix is prepended to whatever appears in `#[Table(name: …)]`. Changing it clears
the schema cache so subsequent operations see the new prefix.

**On MySQL and MariaDB, two installs may share one database** — two WordPress sites at `wp_` and
`blog_`, or a platform cutover running two hosts against one database during the transition. This
works because foreign-key constraint names carry a fixed-width digest of the prefix
(`fk_ec2dc5_orders_customer_id` under `wp_`): InnoDB scopes constraint names per *database*, not per
table, so without it the second install's `CREATE TABLE` fails with errno 121.

**On PostgreSQL, use a schema per install instead.** The prefix is not enough there: index and
unique-key names are ones you choose and live in the schema-wide relation namespace, so a second
install collides on `uniq_…` before any constraint name is reached. Full scoping table and the
64-character budget:
[ddl-generation.md](docs/ddl-generation.md#fk-constraint-naming--and-why-several-installs-may-share-one-database).

### 3 — Use

```php
// INSERT — classic style
$order = new Order();
$order->status = 'pending';
$order->total  = 99.95;
$order->save();               // INSERT INTO `orders` …
echo $order->id;              // auto-assigned PK

// INSERT — fluent factory style
$order = Order::newWith(['status' => 'pending', 'total' => 99.95])->save();
echo $order->id;              // auto-assigned PK

// Bulk-assign on an existing instance
$order->set(['status' => 'confirmed', 'total' => 149.00])->save();

// set() calls validate() by default — pass false to defer validation
// (useful for test fixtures or staged construction across multiple set() calls).
// save() / upsertAll() will still validate at the boundary.
$order->set(['status' => 'confirmed'], validate: false);

// save() always returns $this — check $_saved if you need to know whether a write occurred
$order->save();
$order->_saved;   // true  = INSERT or UPDATE was issued
                  // false = record was clean, nothing sent to DB
                  // null  = save() not yet called on this instance

// SELECT by PK
$order = Order::getOne(42);          // ?Order
$order = Order::getOneOrFail(42);    // Order  (throws RecordNotFoundException if missing)
$order = Order::getOneOrNew(42);     // Order (new, unsaved instance if missing)

// UPDATE — only dirty columns
$order->status = 'confirmed';
$order->save();   // UPDATE `orders` SET `status` = ? WHERE `id` = ?

// DELETE
$order->delete();

// Reload from DB (e.g. after an external update)
$order->reload();
```

---

## Finders

```php
// All records (no WHERE)
$all = Order::find();

// With WHERE clause — positional params
$pending = Order::find('`status` = ?', ['pending']);

// With WHERE clause — named params
$recent  = Order::find('`placed_at` > :since', ['since' => '2024-01-01']);

// ORDER BY / LIMIT
$top10 = Order::find('`total` > ?', [100], 'ORDER BY `total` DESC LIMIT 10');

// First match or null
$draft = Order::findOne('`status` = ?', ['draft']);

// findOne accepts ORDER BY and FOR UPDATE too
$latestPending = Order::findOne(
    '`status` = ?',
    ['pending'],
    orderByLimit: 'ORDER BY `placed_at` DESC',
    forUpdate:    true,    // inside transactional() only
);

// Count
$count = Order::countWhere('`status` = ?', ['pending']);

// Bulk update — column → value map; values are typed via the column's serializer
$updated = Order::updateWhere(
    ['status' => 'archived'],
    '`status` = ? AND `placed_at` < ?',
    ['draft', '2024-01-01'],
);

// Bulk delete
$deleted = Order::deleteWhere('`status` = ? AND `total` IS NULL', ['draft']);
```

### `RawSql` — raw SQL fragments with optional bound params

`RawSql` wraps an untranslated SQL expression with optional `?`-placeholder params.
The expression is embedded verbatim — **the caller is responsible for quoting
identifiers and never embedding user input** — but values can still be bound safely
through `?` placeholders.

```php
use Nandan108\Attrecord\RawSql;

// Increment a counter — no params needed
Order::updateWhere(
    ['view_count' => new RawSql('`view_count` + 1')],
    '`id` = ?', [$id],
);

// Conditional bulk write
Order::updateWhere(
    ['priority' => new RawSql('CASE WHEN `total` > 500 THEN 1 ELSE 0 END')],
    '`status` = ?', ['pending'],
);

// Parameterised raw expression — RawSql params come BEFORE the WHERE params
Order::updateWhere(
    ['priority' => new RawSql('GREATEST(?, `priority`)', [5])],
    '`status` = ?', ['pending'],
);
```

The same `RawSql` can be reused as a WHERE condition via
`WhereClause::whereRaw($raw)`, so a complex expression can be built once and applied
in either position:

```php
$jsonHas = new RawSql('JSON_CONTAINS(`tags`, ?)', ['"featured"']);

Order::find(WhereClause::whereRaw($jsonHas));
// ...
Order::updateWhere(
    ['featured_at' => new RawSql('NOW()')],
    WhereClause::whereRaw($jsonHas),
);
```

### Convenience finders

Column names are automatically quoted by the class's configured dialect:

```php
// Single-column equality
$pending = Order::where('status', 'pending');

// Comparison operator
$large = Order::where('total', 100, '>');

// NULL check  (null value → IS NULL / IS NOT NULL)
$unplaced = Order::where('placed_at', null);

// IN list
$active = Order::whereIn('status', ['pending', 'confirmed']);
```

### WhereClause builder

For programmatic conditions, compose a `WhereClause` and pass it to `find()`.
Column names are stored unquoted and quoted for the target dialect at render time:

```php
use Nandan108\Attrecord\WhereClause as WC;

$clause = WC::where('status', 'pending')
    ->andWhere(
        WC::where('total', 100, '>')
            ->orWhere(WC::where('flagged', true))
    );

$orders = Order::find($clause);
```

`Record::where()` / `whereIn()` handle quoting automatically. When building
`WhereClause` directly, pass unquoted column names — quoting is applied by `find()`
via the class's configured dialect.

See [docs/where-clause.md](docs/where-clause.md) for the full reference: `whereIn`,
`whereInTuples`, `whereLike`, `whereBetween`, `whereNot`, `whereRaw`, variadic
combinators, and the `render($dialect)` API.

---

## Unique keys, indexes & targeted upserts

Declare non-PK unique keys with `#[UniqueKey('name')]` and non-unique secondary
indexes with `#[Index('name')]`. Both attributes can be applied at either property
or class level.

**Property level** (single-column keys, or composites with column ordering matching
property declaration order):

```php
use Nandan108\Attrecord\Attribute\{Column, UniqueKey, Index};

#[Table(name: 'inventory_items')]
class InventoryItem extends Record
{
    #[Column(ColumnType::BigIntUnsigned, autoIncrement: true)]
    public ?int $id = null;

    // Single-column unique key
    #[Column(ColumnType::VarChar, length: 64)]
    #[UniqueKey('sku')]
    public string $sku = '';

    // Compound unique key: (location_id, bin) — same name on both columns,
    // composite ordering follows property declaration order
    #[Column(ColumnType::BigIntUnsigned)]
    #[UniqueKey('loc_bin')]
    public int $location_id = 0;

    #[Column(ColumnType::VarChar, length: 32)]
    #[UniqueKey('loc_bin')]
    public string $bin = '';

    // Single-column secondary index
    #[Column(ColumnType::IntUnsigned)]
    #[Index('idx_qty')]
    public int $qty = 0;
}
```

**Class level** (composite keys with explicit column ordering, independent of
property declaration order):

```php
#[Table(name: 'inventory_items')]
#[UniqueKey('uk_loc_bin',   columns: ['location_id', 'bin'])]
#[Index    ('idx_loc_qty',  columns: ['location_id', 'qty'])]
class InventoryItem extends Record { /* ... */ }
```

Class-level form **requires** `columns: [...]`; property-level form **forbids** it.
A given key/index name must be declared via one form only.

### `upsertByUniqueKey($conflictKey, $updateColumns)`

INSERT this record; on conflict on the named unique key, UPDATE only the listed
columns. Dialect-aware (uses `ON DUPLICATE KEY UPDATE` on MySQL/MariaDB, `ON CONFLICT
… DO UPDATE` on PostgreSQL and SQLite).

```php
$item = new InventoryItem();
$item->sku = 'WIDGET-1';
$item->location_id = 1;
$item->bin = 'A-01';
$item->qty = 10;

// Insert if new; on SKU conflict, only overwrite qty
$item->upsertByUniqueKey('sku', updateColumns: ['qty']);
```

#### Burn-free mode — `preserveAutoIncrement: true`

`INSERT … ON DUPLICATE KEY UPDATE` allocates **and discards** an auto-increment value
on every conflicting write (MySQL/MariaDB with `innodb_autoinc_lock_mode = 1`), so an
idempotent re-write of an existing row silently inflates the counter — a problem for
small id domains re-registered on every request (registries, config rows).

Pass `preserveAutoIncrement: true` to get a SELECT-then-`UPDATE`/`INSERT` instead: the
row is looked up by the conflict key and updated in place when it exists (no allocation),
and inserted only when genuinely new. The cost is a second statement and a small
non-atomic window — fine for low-concurrency registry/config writes; prefer the atomic
default when burn is a non-issue.

```php
// Re-registering the same SKU never advances the auto-increment counter
$item->upsertByUniqueKey('sku', updateColumns: ['qty'], preserveAutoIncrement: true);
```

A conflict key that includes a **generated column** (e.g. a `STORED`
`IFNULL(scope_id, 0)`) works too — set the property to the value the DB will compute so
the lookup matches; the column is still skipped in the INSERT (the DB recomputes it).

#### Auto-managed timestamps

`#[CreatedAt]` / `#[UpdatedAt]` are honoured here as everywhere else — and they must be **declared**,
not left to a `DEFAULT CURRENT_TIMESTAMP` column default: attrecord writes every non-generated column
in an INSERT, so an unset property binds an explicit `NULL`, which defeats the default and fails a
`NOT NULL` column.

The default (atomic) mode cannot know which branch the database will take, so it errs toward the
INSERT-only meaning of each attribute:

- **`#[UpdatedAt]`** is stamped and also added to the conflict `SET`, so the row gets a fresh value
  whichever branch runs. Name the column yourself in `$updateColumns` and yours wins — the
  auto-assignment only fills a gap, as in `updateWhere()`. It bumps unconditionally, since with no
  loaded row there is no way to tell a no-op update from a real one.
- **`#[CreatedAt]`** is stamped **only when the property is null**, so a value you set (importing
  historical rows) survives, and it never enters the `SET`, so a conflicting write leaves the stored
  one alone.

With `preserveAutoIncrement: true` the row is resolved first, so the branch *is* known and each
attribute applies exactly: both on the INSERT, `#[UpdatedAt]` alone on the UPDATE.

#### Expression SET — preserve or compute a column on conflict

`$updateColumns` also accepts a **`column => RawSql` map**, so a conflict-UPDATE can set a column to
an **expression** instead of a straight overwrite. Reference the incoming (would-be-inserted) row and
the stored row **portably** with `Record::incoming('col')` and `Record::stored('col')` — they render
`VALUES(col)` on MySQL/MariaDB and `EXCLUDED.col` on PostgreSQL/SQLite. Plain `list<string>`
entries still mean "overwrite with the incoming value"; the forms mix.

For a conditional/computed SET, `Record::upsertCol('col')` returns a small handle that reads better
than a positional `sprintf`: interpolate its `->incoming` / `->stored` refs straight into the
expression, and splat the entry in with `...$col->setRaw(…)` — which returns `['col' => RawSql(…)]`,
so the column name is written **once** (in `upsertCol`) and never repeated as a map key. For example,
a `PluginPolicy` registry row (keyed by a `plugin_slug` unique key named `uk_slug`) that refreshes a
`last_seen_at` stamp on every write but keeps the stored `plugin_name` unless a non-empty new one
arrives:

```php
$plugin = PluginPolicy::newWith(['plugin_slug' => $slug, 'plugin_name' => $name]);
$pName  = PluginPolicy::upsertCol('plugin_name');   // ->name (raw) / ->incoming / ->stored

$plugin->upsertByUniqueKey('uk_slug', [
    // keep the stored display name unless a non-empty new one arrives
    ...$pName->setRaw(
        "CASE WHEN {$pName->incoming} <> ? THEN {$pName->incoming} ELSE {$pName->stored} END",
        [''],   // the '' comparison, bound not inlined
    ),
    'last_seen_at' => new RawSql('CURRENT_TIMESTAMP(6)'),   // refresh to the DB clock
    'policy',                                               // plain entry — overwrite with the incoming value
]);
```

`->incoming` renders the incoming-row ref (`VALUES(plugin_name)` on MySQL/MariaDB, `EXCLUDED."plugin_name"`
on PostgreSQL/SQLite), `->stored` the quoted column, and `->name` the raw column — the map key `setRaw`
produces. For a one-off single reference, the standalone `Record::incoming('col')` / `Record::stored('col')`
helpers are more direct.

**Bind** literal values through the `RawSql`'s `?` params (spliced after the INSERT `VALUES` params,
in map order) rather than inlining them — `<> ''` is a portability trap, since double quotes are
*identifier* quotes on PostgreSQL/SQLite. A string-keyed value must be a `RawSql` (a bare string is
rejected). Expression SET is unavailable with `preserveAutoIncrement: true` (its plain-UPDATE path
has no incoming row).

### `updateByUniqueKey($fields = [])`

Direct UPDATE without loading the row first. The WHERE clause is built automatically
from the PK if non-null, else from the first declared `#[UniqueKey]` whose columns are
all non-null. With an empty `$fields`, all non-null non-PK non-autoIncrement columns
are written; pass an explicit list when you need to write nulls or restrict the SET
clause.

```php
$item = new InventoryItem();
$item->sku = 'WIDGET-1';   // matches the 'sku' unique key
$item->qty = 25;

// UPDATE inventory_items SET qty = 25 WHERE sku = 'WIDGET-1'
$affected = $item->updateByUniqueKey();

// Restrict / allow nulls explicitly
$item->updateByUniqueKey(fields: ['qty', 'notes']);
```

Returns the affected row count (0 if no match, 1 on success). Throws
`AttrecordException` when no viable WHERE clause can be built.

---

## Schema generation — `CREATE TABLE` from your attributes

Emit a fresh-install `CREATE TABLE` statement directly from the compiled
`TableSchema`. The same attribute metadata that drives CRUD also drives DDL —
no parallel hand-maintained DDL string.

```php
use Nandan108\Attrecord\Dialect\MysqlDialect;
use Nandan108\Attrecord\Schema\TableSchema;

$sql = (new MysqlDialect())->buildCreateTable(
    TableSchema::fromClass(Order::class),
);
// CREATE TABLE `orders` (
//   `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
//   `customer_id` BIGINT UNSIGNED NOT NULL,
//   `status` VARCHAR(20) NOT NULL DEFAULT 'pending',
//   `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
//   `updated_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP
//                ON UPDATE CURRENT_TIMESTAMP,
//   PRIMARY KEY (`id`),
//   UNIQUE KEY `uk_external` (`external_ref`),
//   KEY `idx_status_date` (`status`, `created_at`),
//   CONSTRAINT `fk_orders_customer_id` FOREIGN KEY (`customer_id`)
//     REFERENCES `customers` (`id`) ON DELETE CASCADE ON UPDATE RESTRICT
// ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
```

All three dialects implement it. `PgsqlDialect::buildCreateTable()` emits the PostgreSQL
equivalent from the same attributes — `BIGSERIAL` for an auto-increment PK, no `UNSIGNED`,
`BYTEA` for binary, `NUMERIC` for decimal, `BOOLEAN`, `JSONB`, an `Enum` column as `TEXT`
plus a `CHECK (... IN (...))` constraint, and FK constraints. Because PostgreSQL cannot
declare secondary indexes or comments inline, those are emitted as trailing `CREATE INDEX`
and `COMMENT ON` statements in the same (semicolon-separated) batch — safe to run in one
`PDO::exec()`. Engine/charset/collation table options and a column `ON UPDATE` clause are
MySQL-isms with no PostgreSQL column-clause equivalent and are not emitted; a `VIRTUAL`
generated column and the `Set` type are rejected with a `SchemaException`.

```php
use Nandan108\Attrecord\Dialect\PgsqlDialect;

$sql = (new PgsqlDialect())->buildCreateTable(TableSchema::fromClass(Order::class));
// CREATE TABLE "orders" (
//   "id" BIGSERIAL,
//   "customer_id" BIGINT NOT NULL,
//   "status" VARCHAR(20) NOT NULL DEFAULT 'pending',
//   ...
//   PRIMARY KEY ("id"),
//   CONSTRAINT "uk_external" UNIQUE ("external_ref"),
//   CONSTRAINT "fk_orders_customer_id" FOREIGN KEY ("customer_id")
//     REFERENCES "customers" ("id") ON DELETE CASCADE ON UPDATE RESTRICT
// );
// CREATE INDEX "idx_status_date" ON "orders" ("status", "created_at")
```

`SqliteDialect::buildCreateTable()` emits the SQLite equivalent from the same attributes. A
single auto-increment PK is rendered inline as `INTEGER PRIMARY KEY AUTOINCREMENT` (with no
separate `PRIMARY KEY` clause); column types collapse to SQLite's affinities (integer/bool →
`INTEGER`, `Float`/`Double` → `REAL`, `Decimal` → `NUMERIC`, binary → `BLOB`, everything else
— text family, `Json`, `Enum`, and the date/time types stored as ISO-8601 text — → `TEXT`); an
`Enum` column is `TEXT` plus a `CHECK (... IN (...))` constraint named
`chk_<column>_enum` (deterministic on purpose — it is how schema tooling finds the member
list again, the engine being free to rewrite the constraint's body but not its name);
generated columns
(`STORED`/`VIRTUAL`) and FK constraints are supported; secondary indexes are emitted as
trailing `CREATE INDEX` statements in the same batch. Column comments and a MySQL `ON UPDATE`
clause have no SQLite equivalent and are dropped; the `Set` type is rejected with a
`SchemaException`. FK constraints are only *enforced* at runtime when `PRAGMA foreign_keys=ON`,
which the dialect applies automatically on connection open (see below).

```php
use Nandan108\Attrecord\Dialect\SqliteDialect;

$sql = (new SqliteDialect())->buildCreateTable(TableSchema::fromClass(Order::class));
// CREATE TABLE "orders" (
//   "id" INTEGER PRIMARY KEY AUTOINCREMENT,
//   "customer_id" INTEGER NOT NULL,
//   "status" TEXT NOT NULL DEFAULT 'pending',
//   ...
//   CONSTRAINT "uk_external" UNIQUE ("external_ref"),
//   CONSTRAINT "fk_orders_customer_id" FOREIGN KEY ("customer_id")
//     REFERENCES "customers" ("id") ON DELETE CASCADE ON UPDATE RESTRICT
// );
// CREATE INDEX "idx_status_date" ON "orders" ("status", "created_at")
```

### `#[Check]` — table-level CHECK constraints

A boolean expression every row must satisfy, declared on the class and emitted into `CREATE TABLE`
on all three dialects:

```php
#[Table(name: 'subjects')]
#[Check('tracking_unit_only', "kind = 'unit' OR tracking = 'none'")]
#[Check('batch_has_parent', "kind <> 'batch' OR parent_id IS NOT NULL")]
final class Subject extends Record { ... }

// CONSTRAINT `chk_d138a3_tracking_unit_only_9f2e11` CHECK (kind = 'unit' OR tracking = 'none'),
// CONSTRAINT `chk_d138a3_batch_has_parent_4a71c0`   CHECK (kind <> 'batch' OR parent_id IS NOT NULL)
```

The expression is passed to the engine **verbatim** — nothing here parses it, so each engine's full
expression language is available and portability is yours to keep. A CHECK is row-local by nature:
it sees one row, cannot query another table, and is not applied to existing rows until they are
rewritten. Rules spanning rows belong in your application, with the CHECK carrying the single-row
projection as a backstop against writes that never pass through it.

The **emitted name is not the declared one** — `chk_{scopeDigest}_{name}_{expressionDigest}` — and
each digest answers a different problem. MySQL scopes CHECK names *per database*, so the scope
digest — over the table prefix and the table together — keeps two installs sharing one apart, and
keeps the same rule on two tables apart within one install. The expression
digest is subtler: no engine stores the expression as written (MySQL adds charset introducers,
PostgreSQL adds casts), so tooling comparing live to declared cannot tell an edited rule from a
re-spelled one — and the safe reading of that ambiguity is the one that never delivers a correction.
With the digest in the name, an edited expression simply *is* a different constraint. Whitespace is
normalized first, so re-indenting is not a schema change.

**Enforcement is version-dependent in one direction worth knowing**: MySQL enforces from 8.0.16 and
**silently ignores** the clause on 8.0.0–8.0.15; MariaDB enforces from 10.2.1; PostgreSQL and SQLite
always. If you cannot pin your host's version, treat a CHECK as defence in depth, never as the only
guard.

### `ReferenceReader` — what points *at* a row

A Record declares the foreign keys it owns, so the DDL producer can always say what a table points
**at**. The opposite direction is not in any Record — it is spread across every other table in the
schema — so it is read from the live catalogue instead:

```php
use Nandan108\Attrecord\Schema\Reference\ReferenceReaders;

$reader = ReferenceReaders::forConnection($connection);

// Which columns anywhere reference this table?
foreach ($reader->inboundForeignKeys($session, 'wp_invflux_document_parties') as $ref) {
    printf("%s.%s (%s, ON DELETE %s)\n",
        $ref->childTable, $ref->childColumn, $ref->constraintName, $ref->onDelete?->value ?? '?');
}

// Of these keys, which are actually used? One statement, however many keys.
$used   = $reader->referencedKeys($session, 'wp_invflux_document_parties', 'content_hash', $hashes);
$unused = array_diff($hashes, $used);
```

**Bulk by design.** `referencedKeys()` answers the set in a `UNION` over the referring tables, and
there is deliberately no single-key primitive: a query per key is how a "which of these 500 can I
remove" screen turns into a minute of database time. Ask for a list of one. Very large sets are split
across statements internally, since every engine caps how many parameters one statement may carry.

**You get your own values back**, in the order you gave them — not the driver's rendering of them.
mysqli returns a signed `BIGINT` as a numeric string whatever was bound, so this is what keeps
`in_array($key, $used, true)` and `array_flip($used)` honest.

**For reporting, not for making a delete safe.** A foreign key declared `ON DELETE RESTRICT` already
makes the delete safe — the engine refuses it, atomically, with no race. Asking first and deleting
after is a check-then-act with a gap in the middle. Ask in order to *tell someone* what is holding a
row, or to count what is unreferenced, before anything is attempted.

**It sees only what the catalogue knows.** A referrer that stores a key without a foreign key — an id
inside a JSON document, a meta row, a table in another schema — is invisible here and always will be.

The catalogue read is memoized per reader instance (an `information_schema` scan is slow on a server
with thousands of tables, and the answer changes only when the schema does), so hold a reader for a
request and no longer.

### Seams for evolution tooling

Added for the [attrecord-migrations](https://github.com/Nandan108/attrecord-migrations)
companion, and inert unless you ask for them.

**Creating a cycle.** Two tables that reference each other have no creation order that works while
every FK is inline. Leave one edge out, then add it once both tables exist:

```php
$sql = $dialect->buildCreateTable($schema, omitForeignKeys: ['fk_b_a_id']);
// … create both tables, then:
$sql = "ALTER TABLE `b` ADD ".$dialect->buildForeignKeyLine($fk);
```

**Columns a class cannot declare.** For a table whose shape is only known at runtime — a registry
with a column per registered dimension, a plugin's extension columns:

```php
$schema = TableSchema::fromClass(SlotSpace::class)->extendedWith(
    columns: ['dim_loc' => new ColumnDefinition(name: 'dim_loc', propertyName: 'dim_loc', /* … */)],
    indexes: ['idx_active_loc' => ['active', 'dim_loc', 'id']],
);
```

A derivation, not a from-scratch builder: the Record stays the source of truth for the table name,
primary key, foreign keys and reflection data, so the result is an ordinary schema that happens to
carry extra columns. Adding a name the class already declares throws.

### Saying what the schema *does not* declare

A `TableSchema` describes what exists. Three questions a converger has to answer are not in there
at all, so they are declared beside the Record — all inert here, none of them reaching `CREATE
TABLE`.

**Is this the same object under a new name?**

```php
#[Index('idx_status_date', columns: ['status', 'created_at'], renamedFrom: 'idx_old_status_date', renamedSince: '1.4.0')]
```

A rename looks to a differ like one index appearing and another disappearing. Identical shapes are
enough to pair them; the declaration is what survives an index being renamed *and* reshaped in the
same release. `#[UniqueKey]` takes the same two parameters, and `#[Column(renamedFrom:)]` has since
0.11.0 — there a rename is never *inferred*, because a wrong pairing there costs data rather than a
rebuild.

**Is this retired?**

```php
#[Absent(index: ['idx_legacy_sku', 'idx_legacy_isbn'], since: '1.4.0')]
#[Absent(column: 'po_id', since: '2.0.0')]
```

Each parameter (`index:`, `uniqueKey:`, `foreignKey:`, `check:`, `column:`) takes one name or a
list, and the attribute repeats so objects retired in different releases carry their own version.
It asserts a fact about the present rather than recording an event, which is what keeps it
idempotent: on an install that never had the object there is nothing to do, so the plan is still
empty.

`since:` is opaque — stored and printed, never compared, because this library does not know whether
you ship semver, dates or plugin versions (and `version_compare('1.04.0', '1.4.0')` says *equal*).

**Is this even ours?**

```php
#[Unmanaged(index: 'idx_dba_status_covering')]
```

The tuning index a DBA added after a slow query. Nothing distinguishes it from a leftover of your
own except knowledge no introspection can recover, and left undeclared it reads as drift on every
check forever.

Declaring an object both present and absent, or absent and unmanaged, throws where it is written.

### Attribute fields used in DDL emission

`#[Column]` additions beyond type/length/nullable:

```php
#[Column(
    type:        ColumnType::DateTime,
    default:     null,                    // literal default (int|float|string|bool|BackedEnum|null)
    defaultExpr: 'CURRENT_TIMESTAMP',     // raw SQL default expression (mutually exclusive with default)
    onUpdate:    'CURRENT_TIMESTAMP',     // raw SQL ON UPDATE clause
    comment:     'When the order was placed',
    enumValues:  null,                    // list<string> — required for ColumnType::Enum and Set
)]
```

#### `default:` accepts a backed enum case

```php
#[Column(ColumnType::Enum, enumValues: ['draft', 'active'], default: Status::Active)]
public string $status = 'active';
```

Equivalent to `default: 'active'` — the case is unwrapped where the attribute becomes a
`ColumnDefinition`, so every dialect and the DDL producer still deal in scalars and the emitted SQL
is byte-identical. Preferred anyway, because the attribute names the vocabulary that owns the value
rather than restating it: renumber a case and the default follows.

**Any column type, not just `ColumnType::Enum`.** The unwrap is on the value, not the column, so an
int-backed case is a fine default for an `Int` column and a string-backed one for a `VarChar`. The
backing value and the column type do have to agree, though: a *string*-backed case on an `Int`
column yields `DEFAULT 0`, silently — the same coercion a mismatched string literal has always got,
so this is a sharp edge inherited rather than introduced.

On **PHP 8.1 it is the only form that works.** The obvious alternative,
`default: Status::Active->value`, is a property fetch — not a valid constant expression before 8.2 —
and in an attribute it doesn't degrade gracefully: the class becomes unparseable and the process
dies with *"Constant expression contains invalid operations"* as soon as it autoloads. Because that
only bites on 8.1, a package declaring `php ^8.1` can ship it broken for months while every
developer machine runs 8.3.

`#[Table]` carries only cross-dialect fields (`name`, `primaryKey`, `comment`).
A key spanning several columns is declared separately with
`#[PrimaryKey(columns: ['a', 'b'])]`, and such a row is addressed by its whole key —
`getOne(['a' => 1, 'b' => 2])`, never a positional list. Members may be neither auto-increment nor
generated. See
[docs/ddl-generation.md](docs/ddl-generation.md#composite-primary-keys-v013), which also covers when
a surrogate key is still the right choice.
MySQL-specific options live on a separate `#[MysqlTableOptions]` class-level
attribute that other dialects ignore. Every field is nullable so you override
only what you care about; `MysqlDialect` supplies sensible defaults
(`InnoDB` / `utf8mb4` / `utf8mb4_unicode_ci`) for fields left null and for
Records that omit `#[MysqlTableOptions]` entirely.

```php
use Nandan108\Attrecord\Attribute\{Table, MysqlTableOptions};

#[Table(name: 'orders', primaryKey: 'id', comment: 'Customer orders')]
#[MysqlTableOptions(engine: 'Memory')]   // override engine only; charset/collation stay default
final class Order extends Record { /* ... */ }
```

A future `#[PgsqlTableOptions(...)]` will carry Postgres-specific options
(tablespace, UNLOGGED, etc.) following the same pattern.

`#[Relation]` FK-constraint controls:

```php
#[Relation(
    type:       RelationType::ManyToOne,
    class:      Customer::class,
    foreignKey: 'customer_id',
    onDelete:   ForeignKeyAction::Cascade,    // default: Restrict
    onUpdate:   ForeignKeyAction::Restrict,   // default: Restrict
    emitFk:     true,                          // opt-out per-relation
)]
```

FK constraints are emitted only for owning-side relations (`ManyToOne`,
`OneToOne`). Polymorphic and inverse-side relations carry no local FK column
and are always skipped.

#### Constraint-only foreign keys — `#[ForeignKey]`

`#[Relation]` emits an FK *and* gives you object hydration. When you want the FK
constraint **only** — or the target has no Record at all — use the class-level,
repeatable `#[ForeignKey]` attribute. The local column is a plain `#[Column]` on this
Record; the attribute names the target, which may be either a **Record class-string**
(table + PK derived from it, rename-safe) or a **table name** string (for a hand-written
or externally owned table attrecord doesn't model):

```php
use Nandan108\Attrecord\Attribute\{Table, Column, ForeignKey};
use Nandan108\Attrecord\Enum\ForeignKeyAction;

#[Table(name: 'inventory_ledger')]
#[ForeignKey(column: 'subject_id', references: Subject::class)]                       // → `subjects`(`id`), derived
#[ForeignKey(column: 'from_slot_id', references: 'slotspace', referencesColumn: 'id', // → raw table, no Record
    onDelete: ForeignKeyAction::SetNull)]
final class InventoryLedger extends Record
{
    #[Column(ColumnType::BigIntUnsigned)]
    public int $subject_id = 0;

    #[Column(ColumnType::BigIntUnsigned, nullable: true)]
    public ?int $from_slot_id = null;
    // ...
}
```

Parameters: `column` (local FK column), `references` (target Record class **or** table
name), `referencesColumn` (target column, default `id`), `onDelete` / `onUpdate`
(default `Restrict`). The active table prefix is applied to a literal table name; the
target is resolved lazily at DDL-build time. A `references` value that is a class but
**not** a `Record` subclass throws.

**Multi-column keys**: pass a list for `column` (and for `referencesColumn` on the
table-name form), and the two sides pair positionally. Against a Record target the
referenced columns are its **whole** primary key, so only the local side is given:

```php
#[ForeignKey(column: ['order_id', 'line_id'], references: OrderLine::class)]
#[ForeignKey(column: ['tenant_id', 'doc_id'], references: 'documents', referencesColumn: ['tenant', 'id'])]
```

The two sides must have the same number of columns. Naming fewer would reference a
*prefix* of the key, which is a different constraint the engines disagree about — MySQL
8.0 and MariaDB accept it and enforce a rule nobody declared, MySQL 8.4+ and PostgreSQL
reject it, SQLite accepts the DDL and then refuses every child insert — so it throws
instead. `#[Relation]` stays single-column: a composite key is declared with the
class-level `#[ForeignKey]`.

Schema-build time validation surfaces mistakes early: `VarChar`/`Char`/`Decimal`/
`Enum`/`Set` required arguments, mutually exclusive `default` / `defaultExpr`,
class- vs property-level key form conflicts, FK column references.

### Generated columns

A column whose value is computed by the database (`GENERATED ALWAYS AS (...)`)
is declared by adding `generatedAs:` to the `#[Column]` attribute. The PHP
property becomes effectively read-only: attrecord excludes generated columns
from every INSERT and UPDATE it emits — assigning a value in PHP simply has
no effect on the row.

```php
use Nandan108\Attrecord\Attribute\Column;
use Nandan108\Attrecord\Enum\ColumnType;
use Nandan108\Attrecord\Enum\GeneratedColumnMode;

#[Column(
    type:           ColumnType::IntUnsigned,
    generatedAs:    'IFNULL(scope_actor_id, 0)',
    generatedMode:  GeneratedColumnMode::Stored,   // or Virtual; defaults to Stored
)]
public int $scope_actor_key = 0;
```

Emitted DDL (the `scope_actor_key` column participates in compound keys,
indexes, and FK targets just like a regular column):

```sql
`scope_actor_key` INT UNSIGNED GENERATED ALWAYS AS (IFNULL(scope_actor_id, 0)) STORED,
```

`STORED` columns are materialized on disk (indexable without restriction);
`VIRTUAL` columns are recomputed on each read (no storage cost, indexable in
MySQL 8+ with caveats).

Schema-build validation enforces the mutual exclusions MySQL/MariaDB also
enforce at DDL time:

- `default` / `defaultExpr` not allowed on a generated column
- `onUpdate` not allowed
- `autoIncrement` not allowed
- `generatedAs` must be a non-empty SQL expression
- `generatedMode` without `generatedAs` is rejected

`NULL` / `NOT NULL` is intentionally not emitted on generated columns —
MySQL accepts it but MariaDB rejects it, and the generated expression already
determines nullability. Use this for portable schemas across both engines.

### Out of scope

`ALTER TABLE` generation, schema diffing, and migration tracking are
**deliberately out of scope** of attrecord itself. They belong in a separate
package built on top of `TableSchema` — which is what the
[`attrecord-migrations`](https://github.com/Nandan108/attrecord-migrations) companion
is (declarative convergence, not migration files); see
[docs/arch-migrations.md](docs/arch-migrations.md) for the design.

→ See [docs/ddl-generation.md](docs/ddl-generation.md) for the full reference
(type rendering table, column-line format, validation rules, testing strategy).

### `updateByWhere($where, $params = [], $fields = [])`

Bulk UPDATE driven by instance properties — same SET-clause semantics as
`updateByUniqueKey()` but with a caller-supplied WHERE clause. Useful when you want
type-safe value assignment via record properties but the WHERE is not derivable from
a PK or declared unique key.

```php
$proto = new InventoryItem();
$proto->qty = 0;

// Zero out qty for every item at a given location
$proto->updateByWhere('`location_id` = ?', [$locationId]);
```

---

## Dirty tracking

```php
$order = Order::hydrateFromArray(['id' => 1, 'status' => 'draft', 'total' => null, 'placed_at' => null]);

$order->isDirty();              // false — just loaded
$order->status = 'confirmed';
$order->isDirty();              // true
$order->isDirty('status');      // true
$order->isDirty('total');       // false

$order->dirtyFields();
// ['status' => ['draft', 'confirmed']]  (snapshot → current)
```

---

## Column casting

By default each column maps to a native PHP type from its `ColumnType`. **Casting** lets
a property hold a richer value — a value object, a typed array, a decoded JSON payload —
serialized transparently on write and reconstructed on read. It's opt-in: native types
keep their built-in mapping, and a cast only kicks in where you ask for one (or where the
native default would be wrong, e.g. an `array`-typed `Json` column).

```php
// array ⇄ JSON — auto-attached on a Json column typed as array
#[Column(ColumnType::Json, nullable: true)]
public ?array $meta = null;

// value object ⇄ JSON — auto-attached when the type implements JsonCastable
#[Column(ColumnType::Json, nullable: true)]
public ?Money $price = null;

// explicit, parameterized caster
#[Column(ColumnType::Json, nullable: true)]
#[JsonCaster(excludeNullFields: ['note'])]
public ?array $audit = null;

// reshape a native type — e.g. store a timestamp as a unix int
#[Column(ColumnType::BigIntUnsigned, nullable: true)]
#[EpochCaster]
public ?\DateTimeImmutable $logged_at = null;

// flag-set ⇄ integer bitmask — portable across all three backends
#[Column(ColumnType::BigIntUnsigned, default: 0)]
#[BitmaskCaster(StockConcern::class)]   // int-backed, power-of-two enum
public array $concerns = [];            // e.g. [StockConcern::Deficit, StockConcern::NoCost]
```

A caster *is* its attribute: `JsonCaster` / `DateTimeCaster` / `EpochCaster` / `EnumCaster` /
`BitmaskCaster` / `SetCaster` ship built-in, and custom casters extend the `Cast` base (which
implements the two-method `ColumnCaster` contract). `#[EnumCaster(MyEnum::class)]` maps a scalar
column to/from a backed enum (see the `$status` field in [Define your records](#1--define-your-records));
on a `ColumnType::Enum` column it also derives the `ENUM(...)` value set from the enum's cases. For a
**set of flags**, `#[BitmaskCaster]` stores a `list<E>` as an integer bitmask (portable, order- and
duplicate-independent), and `#[SetCaster]` stores one in a native MySQL `SET(...)` column
(self-documenting, MySQL-only). Casting integrates with dirty tracking — including mutable value
objects — and with bulk `upsertAll()`, and has no effect on generated DDL — except the
`EnumCaster`-derived `ENUM(...)` and `SetCaster`-derived `SET(...)` sets just noted.

→ See [docs/column-casting.md](docs/column-casting.md) for the full reference: the
`ColumnCaster` contract, `JsonCastable` value objects, discriminated payloads, auto-attach
rules, and limitations.

---

## Validation

Subclasses override `validate()` to enforce domain invariants — field-level rules
(positive ids, non-empty required strings) and cross-field constraints (mutually
exclusive flags, dates ordered, etc.). The base implementation is a no-op, so records
without invariants need not override.

```php
use Nandan108\Attrecord\Exception\RecordValidationException;

class Order extends Record
{
    // ... columns ...

    public function validate(): void
    {
        if ($this->total !== null && $this->total < 0) {
            throw new RecordValidationException(
                'Order total cannot be negative.',
                context: ['total' => $this->total],
            );
        }
        if ($this->status === 'shipped' && $this->placed_at === null) {
            throw new RecordValidationException('Shipped order must have a placed_at.');
        }
    }
}
```

`validate()` runs automatically at three points:

- At the end of `set()` when `$validate` is true (the default) — catches invalid state
  at the point of mass assignment.
- Inside `save()` just after `beforeSave()` — guarantees no invalid row reaches the DB,
  even if a caller bypassed `set()` and assigned properties directly.
- Inside `RecordSet::upsertAll()` in the same loop as `beforeSave()`.

Throw `RecordValidationException` (or a subclass) with a human-readable message and
optional `context` array. The context is stored on the exception for the caller's
error handling.

---

## RecordSet

`find()` returns a `RecordSet<T>` — a typed, iterable collection.

```php
$orders = Order::find('`status` = ?', ['pending']);

count($orders);             // Countable
foreach ($orders as $o) {} // Iterator

$orders->first();           // ?Order
$orders->last();            // ?Order

// Extract one field, keyed by the PK
$idToTotal = $orders->pluck('total');           // [pk => total]

// Extract multiple fields, keyed by the PK
$details = $orders->pluck(['status', 'total']); // [pk => ['status' => …, 'total' => …]]

// Group + extract — extra args are the grouping key(s); leaves are field values
$byStatusTotals = $orders->pluck('total', 'status');
// ['pending' => [10.0, 25.5, …], 'confirmed' => [99.95, …]]

$byStatusDetails = $orders->pluck(['id', 'total'], 'status');
// ['pending' => [['id' => 1, 'total' => 10.0], …], …]

// Index by a unique column
$byId = $orders->recordsByKey('id');  // array<int|string, Order>

// Group by a single column
$byStatus = $orders->recordsGroupedByKey('status');  // array<string, RecordSet<Order>>

// Nested group by multiple columns — leaves are RecordSets, not plain arrays
$byStatusByYear = $orders->recordsGroupedByKeys('status', 'year');
// ['pending' => [2024 => RecordSet<Order>, 2025 => RecordSet<Order>], …]

// Convert to raw arrays (column → scalar) — useful for serialisation
$rows = $orders->toArraySet();   // list<array<string, scalar|null>>
```

### Bulk operations

```php
// Stamp a shared field on every record before saving (e.g. updated_at, actor_id)
$set = new RecordSet([$line1, $line2, $line3]);
$set->bulkSet(['updated_by' => $userId]);

// Batch upsert — deadlock-safe 3-step strategy for all dirty records, one atomic transaction
$result = $set->upsertAll();   // ?SaveResult — null when nothing to save

$result->inserted;      // rows newly written
$result->updated;       // rows overwritten
$result->total();       // inserted + updated
$result->insertedIds;   // list<int|string> — PKs of newly inserted auto-increment records

// Force-save (skip dirty filter) — useful in tests and for re-asserting state
$set->upsertAll(force: true);

// Bulk delete
$deleted = $set->deleteAll();  // DELETE FROM … WHERE id IN (…)
```

**Notes on `upsertAll()`:**

- Formerly named `saveAll()`, kept as a `@deprecated` forwarding alias — prefer `upsertAll()`.
- For a **write-once** table (ledger/outbox/event log), use `insertAll()` instead: `upsertAll()`'s
  keyed path is an upsert (`INSERT IGNORE` + update) and would silently absorb a duplicate PK.
- Clean records are skipped automatically (pass `force: true` to override).
- `beforeSave()` and `validate()` run on every dirty record before any SQL is issued.
- `insertedIds` is populated for new (no-PK) records: via `RETURNING` on PostgreSQL and SQLite,
  or via `lastInsertId()` + sequential range on MySQL/MariaDB. On MySQL/MariaDB clustered setups
  with non-sequential auto-increment, use individual `Record::save()` calls instead.
- For tables with natural (non-auto-increment) PKs, `upsertAll()` performs a true upsert (PKs are
  already set on the PHP objects).
- **Timestamps on a key you minted.** A record you built (rather than loaded) whose key you set
  yourself — a non-auto-increment PK, or a composite one — may or may not already be stored, and
  only the database knows which. So it is stamped like `upsertByUniqueKey()`: `#[CreatedAt]` when
  the property is null, kept out of the conflict `SET` so re-asserting a stored row never moves
  it; `#[UpdatedAt]` always. A loaded record, or a new one with a null auto-increment PK, has a
  known branch and is stamped exactly.
- The keyed (known-PK) upsert is a single set-based statement — `INSERT IGNORE` → an ordered
  `SELECT … FOR UPDATE` (ascending PK, for a consistent lock order) → one derived-table join that
  carries a per-row bitmask so each row updates only the columns it actually changed. The join is
  `O(N·M)` in the SQL text (N rows × M updatable columns) rather than the `O(N²)` a per-row `CASE`
  would produce. See [docs/arch-bulk-update-scaling.md](docs/arch-bulk-update-scaling.md) for the
  full rationale.

`Record::save()` accepts the same `$force` flag — `$order->save(force: true)` writes every
column regardless of dirty state.

#### Chunked writes — `upsertAll(chunkSize:)`

By default `upsertAll()` runs the whole set in **one transaction** — all-or-nothing. For very large
batches, pass an integer `chunkSize` to split the write into that-many-row slices that
**commit per chunk**, bounding the lock and undo/redo footprint each transaction holds:

```php
// 50k rows written 1000 at a time; each 1000-row chunk commits before the next begins
$set->upsertAll(chunkSize: 1000);
```

This trades whole-set atomicity for a bounded footprint: a mid-run failure leaves earlier
chunks **committed**, so the operation must be **resumable**. It is — dirty-tracking makes it so.
After each chunk commits, its records are marked clean, so simply re-calling `upsertAll()` on the
same set skips everything already written and retries only the rest. Keyed (known-PK) records are
sorted by PK ascending before chunking, so each chunk locks a contiguous ascending range and
chunks proceed low→high — preserving the global ascending-PK lock-order invariant.

Per-chunk commit is impossible **inside an already-open transaction** (the outer transaction holds
every lock until it commits), so a chunked `upsertAll()` nested in a transaction **throws**
`AttrecordException` by default. Pass `allowInTransactionChunking: true` to acknowledge this and
chunk anyway: the chunks then run as separate, smaller **statements** within the outer transaction
— bounding statement size while staying atomic, but leaving the lock/undo footprint unbounded.

#### Lockless single-statement upsert — `upsertAll(strategy: Lockless)`

The default keyed upsert is the deadlock-safe 3-step above. Pass
`strategy: UpsertStrategy::Lockless` (`Nandan108\Attrecord\Enum\UpsertStrategy`) to collapse it to
**one** `INSERT … VALUES (…),(…) ON DUPLICATE KEY UPDATE …` (MySQL/MariaDB) /
`… ON CONFLICT (pk) DO UPDATE SET …` (PostgreSQL/SQLite) — the engine's own upsert, with no
`SELECT … FOR UPDATE`:

```php
// one statement, no row locks — a PK-keyed coalescing outbox/queue write
(new RecordSet($rows))->upsertAll(strategy: UpsertStrategy::Lockless);
```

It is **opt-in** because, taking no locks, the caller owns the concurrency the 3-step otherwise
handles — ideal for a PK-keyed coalescing queue/outbox, **especially one written inside an
already-locked transaction** where the 3-step's extra locks are undesirable; riskier for
secondary-unique-key contention. Under `Lockless`: the conflict target is the **PK**; the SET is
**uniform** (every row writes its incoming
value to each dirty column — no per-row masking, so for homogeneous batches); ids are **not**
back-filled; and `SaveResult::$inserted` carries the raw driver affected-row count (`$updated` is `0`
— no insert/update split). Keep the default (`UpsertStrategy::Locked`) for exact counts, heterogeneous
partial-record batches, or secondary-unique-key upserts. Composes with the expression SET convention.

### `insertAll()` — plain insert-only writer for append-only tables

`upsertAll()` gives a plain multi-row `INSERT` only for PK-*null* records; a record that already
carries a PK (e.g. a client-minted UUIDv7) routes into the keyed **upsert** path (`INSERT IGNORE` →
`SELECT … FOR UPDATE` → `CASE`-update). That's the wrong shape for **append-only, minted-PK** tables
— ledgers, event logs, outboxes — where each row is written once: `INSERT IGNORE` would silently
swallow a duplicate PK that should surface as a bug (a collision or double-apply), the `CASE`-update
could overwrite an immutable row, and the `FOR UPDATE` takes locks the append never needs.

`insertAll()` is that missing primitive — **one plain `INSERT INTO … VALUES (…), (…)`** over every
record in a single statement and transaction, writing the minted PK column, with **no upsert
semantics**: a duplicate PK raises a DB error (wrapped in `RecordSaveException`).

```php
// append 3 ledger rows with client-minted UUIDv7 PKs — one INSERT, no upsert, no locks
$result = (new RecordSet([$e1, $e2, $e3]))->insertAll();
```

- Inserts **all** records (no dirty filter — an appended row is written whole).
- Runs the full per-record lifecycle: `beforeSave()`, `#[CreatedAt]`/`#[UpdatedAt]` stamped **as new**
  (every row is a fresh insert — `created_at` is set even for a minted, non-null PK), `validate()`,
  then `markClean()` + `afterSave(wasInsert: true)`.
- The batch must be **homogeneous**: all PK-null on an auto-increment table (ids back-filled in INSERT
  order), or all PK-carrying on a minted-PK table.
- Returns `null` for an empty set; `updated` in the `SaveResult` is always `0`.

**Insert-or-ignore.** Pass `onConflict: OnConflict::Ignore` (`Nandan108\Attrecord\Enum\OnConflict`) to
*skip* a row that would collide on a primary or unique key rather than erroring — idempotent seeding:

```php
// seed recommended defaults only where no row exists; a prior row is left untouched
(new RecordSet($rows))->insertAll(onConflict: OnConflict::Ignore);

$row->save(onConflict: OnConflict::Ignore);   // single-row sibling
```

Only **key** conflicts are absorbed — a NOT NULL / CHECK / truncation error still surfaces, because
attrecord emits `ON DUPLICATE KEY UPDATE col = col` (MySQL/MariaDB) or `ON CONFLICT DO NOTHING`
(PostgreSQL/SQLite), never the blunt `INSERT IGNORE` / `INSERT OR IGNORE` that would also swallow
those. A skipped row gets no generated id, so on an auto-increment table the PK is **not** back-filled
under `Ignore`; `SaveResult::$inserted` counts only rows actually inserted, and a skipped `save()`
leaves the record unsaved (`_saved === false`) and still new. The default `OnConflict::Fail` throws on
a collision — correct for append-only ledgers.

### `upsertAllByUniqueKey($conflictKey)` — bulk burn-free upsert

The loop-free, auto-increment-burn-free counterpart of an
`INSERT … ON DUPLICATE KEY UPDATE` batch — the `RecordSet` analogue of
`Record::upsertByUniqueKey(..., preserveAutoIncrement: true)`.

```php
// $rows are PK-less Records whose conflict-key column(s) are set
$result = (new RecordSet($rows))->upsertAllByUniqueKey('uniq_owner_code');
```

One `SELECT … WHERE (conflict cols) IN (…)` resolves the PKs of rows that already exist
and assigns them onto the matching records; `upsertAll()` then routes those through its
keyed upsert (PK supplied → no allocation) while genuinely-new records take its plain
bulk `INSERT` (one id each, none wasted). Returns the same `?SaveResult` as `upsertAll()`
(`null` for an empty set). Records that already carry a PK are left untouched. Same
non-atomic caveat as the single-record burn-free path. Throws `AttrecordException` if
`$conflictKey` isn't a declared `#[UniqueKey]`.

---

## Write-once tables — `Immutable` and `AppendOnly`

`insertAll()` above is the *right shape* for a table whose rows are written once; these two markers
make it the *only* shape. Implement one on the Record and attrecord enforces it at runtime on every
write entry point, throwing `Exception\AppendOnlyViolationException`:

```php
use Nandan108\Attrecord\AppendOnly;

#[Table(name: 'inventory_ledger')]
final class LedgerEntry extends Record implements AppendOnly { /* … */ }
```

| Path | `Immutable` | `AppendOnly` |
|---|---|---|
| `insertAll()`, `save()` on a **new** record | ✅ allowed | ✅ allowed |
| every finder (`find`, `getOne`, aggregates …) | ✅ allowed | ✅ allowed |
| `save()` on an **existing** record, `updateWhere()`, `updateByWhere()` | ❌ throws | ❌ throws |
| `upsertAll()`, `upsertAllByUniqueKey()` | ❌ throws | ❌ throws |
| **`delete()`, `deleteWhere()`, `deleteAll()`** | ✅ **allowed** | ❌ throws |

`upsertAll()` is refused outright rather than only when it would actually update: whether it inserts
or updates is decided **per record at runtime**, so it can never be relied on to insert. Use
`insertAll()`.

**Which one you want is a question about what the row claims** — not about how much protection you
would like:

- **`AppendOnly`** — a ledger, event log, outbox, audit trail. The *existence* of a row is itself the
  assertion ("this happened"), so deleting one rewrites history exactly as editing one would.
- **`Immutable`** — the content is fixed, the existence is not. This is the **content-addressed** row:
  one keyed by a digest of its own fields, interned and shared by everything that states the same
  facts. Editing it is incoherent — it breaks the key that identifies it, silently, for every other
  holder. But reaping one that nothing references loses nothing, because re-interning the same facts
  recomputes the *same* key. An orphan there is a rebuildable cache entry, not a record of anything.

### Reaping — `deleteUnreferenced()`

An `Immutable` row that nothing points at any more can be removed, but "nothing points at it" has to
be true *at the moment of the delete*, not a moment earlier:

```php
$reaped = DocumentParty::deleteUnreferenced($retiredKeys);   // rows actually deleted
```

One statement — a correlated `NOT EXISTS` per referring column, so the question is part of the
delete rather than a separate query with a window after it. Referring tables are discovered from the
live catalogue, so one that starts pointing at yours later is covered without anyone updating a list,
and only the key list is bound, so the cost is one placeholder per key however many tables point
here.

It decides what to *attempt*; the `ON DELETE` action your schema declares remains the authority on
what is allowed.

**Where it is well-behaved rather than merely available.** The method works on any table, but the
question it answers is only cheap to get wrong on one kind. Where the key is **derived from the
content**, reaping loses a row and not an identity: the same facts re-stated recompute the same key,
so a reference that outlived the row agrees with it again on the next insert, and nothing has to
decide whether a reference might reappear. With a sequential key the number meant nothing beyond
pointing at that row — a deleted one cannot be recomputed, and re-inserting the same facts yields an
identity every stale reference now disagrees with. Reaping there is a decision about whether anything
will ever want the row again; reaping a content-addressed orphan is dropping a rebuildable cache
entry.

### `#[Mutable]` — the columns an immutable row still lets move

Sometimes a row's *content* is fixed but something laid over it is not: whether a set of contact
details is still valid, whether an outbox entry has been dispatched. Exempt that column at the field:

```php
#[Column(ColumnType::VarChar, length: 100, nullable: true)]
#[Mutable]
public ?string $invalid_reason = null;
```

An update is then permitted exactly when **every** column it would write is exempted — decided from
dirty tracking for `save()`, from the given set for `updateWhere()`, and from the resolved set for
`updateByWhere()` (where an empty `$fields` means "every non-null column"). Anything else is refused,
and the exception names the offending column, since with some columns moving that is the only useful
thing it can tell you.

The test for whether a column belongs here is whether it is part of **what the row is** or metadata
**about** it. On a content-addressed table the answer is already written down: the primary key is a
digest of the identity-bearing columns, so those cannot change without breaking the row's own
identity, while a column outside the digest was never part of it.

Declared at the field on purpose — a class-level list of exceptions sits far from the columns it
exempts and rots as they change, whereas here a reader of `invalid_reason` sees that it moves and a
reader of any other column sees no marker and can still trust the promise.

It relaxes nothing else. `upsertAll()` and `upsertAllByUniqueKey()` stay refused however many columns
are exempted, because whether either inserts or updates is decided per record at runtime — so
neither can be relied on to touch only the exempted ones. Deletes remain `AppendOnly`'s question. And
`#[Mutable]` on a Record that is neither marker, on a primary key, or on a generated column throws
where it is written, since in each case it would exempt the column from nothing while telling a
reader it moves.

### Which columns are yours — `ColumnRole`

A table's columns are written by different people, and the schema already knows which: the primary
key is the row's identity, `GENERATED ALWAYS` columns belong to the engine, `#[CreatedAt]` /
`#[UpdatedAt]` / `#[Version]` are attrecord's, `#[Mutable]` ones are yours and still move, and the
rest are yours and stated once.

```php
foreach ($schema->columnsByRole(ColumnRole::Content) as $name => $col) { … }
$schema->columnRole('row_version');   // ColumnRole::Managed — attrecord writes it, you don't
```

The reason it exists is the **content-addressed** table, whose primary key is a digest of its own
facts. `Content` is exactly the set to hash, so the digest stops being a hand-written list of column
names that a later column can quietly fall out of — and `#[Version]` is the one such a list usually
keeps by mistake, because it reads like a fact about the row until you ask who increments it.

Computed on call rather than stored: it is a few comparisons over metadata already held, and
precomputing it for every Record would cost every schema in the process to serve the ones that ask.

`AppendOnly` **extends** `Immutable`, so the stronger marker gives you the weaker one's guarantees
too, and a Record needs to name only the one it means. The thrown exception names whichever marker
the class carries — it will not tell the author of an `Immutable` Record to stop deleting.

---

## Reading back DB-computed values — `readBack`

A write can leave the in-memory record diverged from the row the database actually stored — a fired
`DEFAULT`, an `ON UPDATE CURRENT_TIMESTAMP`, a generated column. `save()`, `insertAll()`, and
`upsertAll()` take a `readBack` argument to reconcile them in place:

```php
$order->save(readBack: true);              // reload the whole row (fires afterLoad())
$order->save(readBack: ['total', 'tax']);  // patch just these columns
$order->save(readBack: false);             // never
$order->save();                            // readBack: null (default) = auto
```

`null` (**auto**, the default) reads back exactly the columns a write is known to have diverged —
omitted nullable-with-default columns, plus generated columns whose dependencies changed (found by an
expression-dependency scan) — and **nothing on a plain overwrite**, so it costs nothing on the common
path. Where the dialect supports it (PostgreSQL, SQLite ≥ 3.35) the read-back is **folded into the
write's `RETURNING`** — the same round-trip; MySQL/MariaDB fall back to a scoped `SELECT`. Bulk paths
use one batched `IN (…)` read for the whole set, never per row.

---

## Relation loading

Load relations onto an already-fetched set — imperatively, one extra query per relation level, no
N+1 and no JOINs:

```php
// One extra query per level
$orders = Order::find('`status` = ?', ['pending'])
    ->load('lines');          // SELECT … WHERE order_id IN (…)

foreach ($orders as $order) {
    foreach ($order->lines as $line) {
        echo $line->sku;
    }
}

// Dot-notation chains
$orders->load('lines.product');  // loads lines, then products for those lines

// Skip records that already have the relation loaded
$orders->loadMissing('lines.product');

// The same API is on a single record
$order->load('lines', 'customer.billing');
```

`load()` always (re)fetches; `loadMissing()` loads only where the relation isn't already present —
and a to-one that resolved to `null` still counts as loaded, so it isn't re-queried. `with()`
remains as a deprecated alias for `load()` (removed at 1.0).

---

## Polymorphic relations

Polymorphic relations let one table reference rows from multiple other tables through a
type-discriminator column and a shared FK column.

```
tags
  id            bigint PK
  tagable_type  varchar   ← discriminator: 'order' | 'product' | ...
  tagable_id    bigint    ← FK to the matching table's PK
  name          varchar
```

### Declaring the schema

```php
// Parent side — Order has many Tags
#[Table(name: 'orders')]
class Order extends Record
{
    // …

    /** @var RecordSet<Tag>|null */
    #[Relation(RelationType::MorphMany, class: Tag::class,
        morphType: 'tagable_type', morphKey: 'tagable_id',
        morphValue: 'order')]
    public ?RecordSet $tags = null;

    // MorphOne: same as MorphMany but returns a single record or null
    #[Relation(RelationType::MorphOne, class: Tag::class,
        morphType: 'tagable_type', morphKey: 'tagable_id',
        morphValue: 'order')]
    public ?Tag $primaryTag = null;
}

// Child side — Tag belongs to a polymorphic parent
#[Table(name: 'tags')]
class Tag extends Record
{
    #[Column(ColumnType::VarChar, length: 50)]
    public string $tagable_type = '';

    #[Column(ColumnType::BigIntUnsigned)]
    public int $tagable_id = 0;

    #[Relation(RelationType::MorphTo,
        morphType: 'tagable_type',
        morphKey: 'tagable_id',
        morphMap: ['order' => Order::class, 'product' => Product::class])]
    public Order|Product|null $tagable = null;
}
```

`morphValue` can be a string or an integer — use integers when the discriminator column
is an FK into a type-lookup table (see [docs/polymorphic-relations.md](docs/polymorphic-relations.md)).

### Eager loading

```php
// Load orders with all their tags — one extra query
$orders = Order::find('`status` = ?', ['pending'])->load('tags');

foreach ($orders as $order) {
    foreach ($order->tags as $tag) {
        echo $tag->name;
    }
}

// Load tags with their polymorphic parent — one query per distinct type present
$tags = Tag::find()->load('tagable');

foreach ($tags as $tag) {
    // $tag->tagable is an Order or Product depending on tagable_type
}

// Chains work too: orders → tags → tagable (round-trip)
$orders->load('tags.tagable');
```

`load('tagable')` issues one `IN(…)` query per distinct type value present in the result
set — not one query per row.

Tags whose `tagable_type` has no entry in `morphMap` are silently skipped (property stays
`null`). This makes schema evolution safe: new type values added to the DB before the PHP
code is updated will not cause errors.

→ See [docs/polymorphic-relations.md](docs/polymorphic-relations.md) for schema design advice, trade-offs, and integer discriminator patterns.

---

## Transactions

```php
Order::transactional(function (Transaction $tx): void {
    $order = Order::getOne(42, forUpdate: true, tx: $tx);
    $order->status = 'shipped';
    $order->save();

    $line = new OrderLine();
    $line->order_id = $order->id;
    $line->sku = 'WIDGET-1';
    $line->save();
});
// Automatically committed; rolled back on exception
```

Nested `transactional()` calls are safe — only the outermost call issues `BEGIN` / `COMMIT` / `ROLLBACK`.

---

## Scoped connection & session binding

Record operations resolve their connection from the ambient global `Record::connection()` (or a
per-class override). To run a unit of work against an **explicit** connection or session instead —
without mutating global state — wrap it in `Record::usingConnection()` or `Record::usingSession()`:

```php
// bind a specific session for the duration of the closure; restored afterward (even on throw)
Outbox::usingSession($engineSession, static fn () =>
    (new RecordSet($rows))->upsertAll(strategy: UpsertStrategy::Lockless),
);

// or bind a full Connection (session + dialect)
Order::usingConnection($conn, static fn () => $order->save());
```

The scoped binding **wins over** both a per-class and the default connection, and **nests** — an inner
call restores to the enclosing scope, not the global default. Use it when a component is handed a
session it must write on (a projection participant given an engine-scoped transaction session), or
when a store wants its attrecord ops on its own injected session so it — and its tests — don't depend
on the global bootstrap. `usingSession()` binds only the session and reuses the current dialect (the
common same-engine case); `usingConnection()` takes a full `Connection` to cross engines.

---

## Optimistic locking — `#[Version]`

Mark an integer column `#[Version]` (`Nandan108\Attrecord\Attribute\Version`) for optimistic
concurrency control: attrecord seeds it to `1` on insert, and every `save()` UPDATE bumps it
(`SET version = version + 1`) **guarded by the loaded value** (`WHERE pk = ? AND version = ?`). If
another writer committed in between, zero rows match and the save throws `OptimisticLockException`
instead of silently clobbering:

```php
#[Column(ColumnType::IntUnsigned)]
#[Version]
public int $version = 1;

// two processes both loaded this row at version 4…
$a->qty = 10; $a->save();     // → version 5, OK
$b->qty = 20; $b->save();     // → OptimisticLockException (guard expected 4, row is now 5)
```

It **detects** a concurrent write rather than preventing it — pair it with a reload-and-retry, or the
[`RetryingDbSession`](#retryingdbsession--automatic-retry-of-transient-conflicts). The bump is emitted
as an expression (never a caller literal), the in-memory property is advanced on success, and it works
on the `RETURNING` and `SELECT` read-back paths alike.

---

## Deadlock-safe locking

Declare a lock tier on each entity to enforce a consistent lock order across all code paths:

```php
use Nandan108\Attrecord\Attribute\LockTier;

#[Table(name: 'orders')]
#[LockTier(1)]
class Order extends Record { ... }

#[Table(name: 'order_lines')]
#[LockTier(2)]
class OrderLine extends Record { ... }
```

Inside a transaction, `getOne(..., forUpdate: true, tx: $tx)` registers the lock. Attempting to acquire a lower-tier lock after a higher-tier one throws `LockTierConflictException`, preventing deadlocks at the application level.

```php
Order::transactional(function (Transaction $tx): void {
    $order = Order::getOne(1, forUpdate: true, tx: $tx);      // tier 1 ✓
    $line  = OrderLine::getOne(5, forUpdate: true, tx: $tx);  // tier 2 ✓
    // OrderLine::getOne after Order::getOne is safe (2 > 1)

    // Reversed order would throw LockTierConflictException
});
```

### `LockSet::acquire()` — multi-class lock acquisition

For compound operations that lock rows across several entity classes at once, use
`LockSet::acquire()`. It sorts the targets by their declared `#[LockTier]` (lowest
first), then issues `SELECT … FOR UPDATE` with `ORDER BY pk ASC` within each table.
This eliminates the class of deadlock caused by inconsistent acquisition order across
concurrent transactions.

It takes a `Connection` rather than a bare `DbSession` because it *generates* SQL as well as
executing it — quoting the table and PK, and asking the dialect whether the backend has a
`FOR UPDATE` clause. Pass the connection you already hold; nothing here reads global state, so a
component handed a connection can lock on it with none configured globally.

```php
use Nandan108\Attrecord\LockSet;

PurchaseOrder::transactional(function (Transaction $tx) use ($poId, $lineIds, $slotId): void {
    $locks = LockSet::acquire(PurchaseOrder::connection(), [
        PurchaseOrder::class     => [$poId],
        PurchaseOrderLine::class => $lineIds,
        InventorySlot::class     => [$slotId],
    ], $tx);

    // $locks[PurchaseOrder::class]     is RecordSet<PurchaseOrder>
    // $locks[PurchaseOrderLine::class] is RecordSet<PurchaseOrderLine>
    foreach ($locks[PurchaseOrderLine::class] as $line) {
        // … process under lock
    }
});
```

Throws `MissingLockTierException` if any target class lacks `#[LockTier]`, and
`LockTierConflictException` if two classes share the same tier in the same set.

### Advisory locks

`DbSession::withAdvisoryLock()` provides named application-level mutexes — backed by
`GET_LOCK` / `RELEASE_LOCK` on MySQL/MariaDB, and by `pg_advisory_lock` (keyed on a crc32
hash of the lock name) on a PostgreSQL PDO connection, where the wait timeout is emulated by
polling `pg_try_advisory_lock`. Advisory locks are connection-scoped and do not interact
with row or table locks — safe to nest inside a transaction.

```php
$conn = Record::connection();

$conn->session->withAdvisoryLock(
    lockName:       'invflux.reconcile.shipment-42',
    timeoutSeconds: 5,          // 0 = fail immediately, -1 = wait indefinitely
    callback:       function () {
        // ... serialise this critical section across all PHP workers
    },
);
```

---

## DB session adapters

All three implement `DbSession` and can be swapped without changing application code. Which
database you talk to is determined by the **session** (the connection) and the **dialect** you
pair it with — not by three different "MySQL adapters":

- **`PdoDbSession` is the cross-database adapter.** PDO is driver-agnostic, so this is how you
  connect to **PostgreSQL** and **SQLite** as well as MySQL/MariaDB — pair it with the matching
  `SqlDialect`. It even adapts internally per driver (e.g. `pg_advisory_lock` vs `GET_LOCK`,
  `bytea` binding, per-driver retryable-error classification). The PostgreSQL and SQLite test
  suites both run through it.
- **`MysqliDbSession` and `WpDbSession` are MySQL/MariaDB only** — the `mysqli` and WordPress
  `wpdb` extensions speak only MySQL, so there is no PostgreSQL equivalent to add (that's what
  `PdoDbSession` is for).

> End-to-end support is bounded by the shipped **dialects** — MySQL/MariaDB, PostgreSQL, and
> SQLite. `PdoDbSession` can open a connection to any PDO driver (SQL Server, Oracle, …), but
> using one as a full attrecord backend requires a matching `SqlDialect` implementation, which is
> not included for anything beyond those three.

Any custom `DbSession` must implement two error-classification methods the library relies on:
`isDuplicateKeyError(\Throwable)` (used by the burn-free upsert paths) and
`isRetryableTransactionError(\Throwable)` (used by `RetryingDbSession` to decide what to retry —
see below). The three shipped adapters implement both, classified per driver.

### PDO — recommended (MySQL, MariaDB, PostgreSQL, SQLite)

```php
use Nandan108\Attrecord\Session\PdoDbSession;
use Nandan108\Attrecord\Dialect\{MysqlDialect, PgsqlDialect, SqliteDialect};

// MySQL / MariaDB
$pdo  = new PDO('mysql:host=127.0.0.1;dbname=shop', 'user', 'pass');
$conn = new Connection(new PdoDbSession($pdo), new MysqlDialect());

// PostgreSQL — same adapter, paired with PgsqlDialect
$pdo  = new PDO('pgsql:host=127.0.0.1;dbname=shop', 'user', 'pass');
$conn = new Connection(new PdoDbSession($pdo), new PgsqlDialect());

// SQLite — same adapter, paired with SqliteDialect (file-based or :memory:)
$pdo  = new PDO('sqlite:/var/data/shop.sqlite');
$conn = new Connection(new PdoDbSession($pdo), new SqliteDialect());
```

#### SQLite backend & connection hardening

The SQLite dialect requires **SQLite >= 3.35** (2021-03). Two features set that, and the floor is
the later of them: the bulk upsert uses the `UPDATE … FROM` join form from **3.33**, and reading
generated PKs back uses **`RETURNING`** from **3.35**, so a multi-row `upsertAll()` returns every
inserted id rather than only the last rowid.

`SqliteDialect::supportsReturning()` answers `true` unconditionally rather than sniffing the
library, so 3.35 is a real minimum and not a soft one: on 3.33 or 3.34 the package installs, the
bulk upsert works, and every read-back path fails as a syntax error. If you are pinned below 3.35,
subclass the dialect and override that predicate — it is one of its four extension points.

`Connection`'s constructor runs each of the dialect's `connectionInitStatements()` on the fresh
session immediately, so a raw SQLite handle is brought to a sane baseline the moment you wrap it.
`SqliteDialect` uses this to emit — configurable via its constructor:

```php
new SqliteDialect(
    journalMode:   'WAL',   // PRAGMA journal_mode (default 'WAL'; pass null to leave the default)
    busyTimeoutMs: 5000,    // PRAGMA busy_timeout in ms (default 5000; null to skip)
    foreignKeys:   true,    // PRAGMA foreign_keys=ON (default true — SQLite defaults it OFF)
);
```

WAL improves read/write concurrency, `busy_timeout` lets a writer wait out a competing writer
rather than failing instantly with `SQLITE_BUSY`, and `foreign_keys=ON` makes the FK constraints
emitted in DDL actually enforced. `MysqlDialect` and `PgsqlDialect` return an empty
`connectionInitStatements()` array, so the hook is a no-op for them.

### mysqli (MySQL/MariaDB)

```php
use Nandan108\Attrecord\Session\MysqliDbSession;

$mysqli = new mysqli('127.0.0.1', 'user', 'pass', 'shop');
$conn   = new Connection(new MysqliDbSession($mysqli), new MysqlDialect());
```

### WordPress wpdb (MySQL/MariaDB)

```php
use Nandan108\Attrecord\Session\WpDbSession;

global $wpdb;
$conn = new Connection(new WpDbSession($wpdb), new MysqlDialect());
Record::setConnection($conn);
```

`WpDbSession` converts attrecord's `?` placeholders to `%s` for `wpdb::prepare()` and escapes existing `%` in LIKE clauses automatically.

### `RetryingDbSession` — automatic retry of transient conflicts

Under real concurrency, an otherwise-correct transaction can still fail transiently — a deadlock,
a lock-wait timeout, a serialization failure, or `SQLITE_BUSY`. The usual remedy is to simply
re-run it. `RetryingDbSession` is a `DbSession` **decorator** that does exactly that: it wraps any
session and retries the **outer** transaction on a transient conflict, with exponential backoff
plus jitter. It's opt-in and composable — wrap a session with it only where you want retries:

```php
use Nandan108\Attrecord\Session\{RetryingDbSession, PdoDbSession};
use Nandan108\Attrecord\Dialect\PgsqlDialect;

$conn = new Connection(new RetryingDbSession(new PdoDbSession($pdo)), new PgsqlDialect());
```

Every method except `transactional()` delegates verbatim to the wrapped session, so
`Record::transactional()` and `RecordSet::upsertAll()` (which funnel through it) gain retries for
free. Only the **outermost** transaction is retried; a nested `transactional()` call runs inline
in the outer one.

```php
public function __construct(
    DbSession $inner,             // the session to wrap
    int $maxAttempts = 10,        // total attempts, including the first
    int $baseDelayUs = 5_000,     // base backoff in µs, doubled each attempt
    int $maxDelayUs  = 100_000,   // per-attempt backoff cap in µs
    ?\Closure $retryable = null,  // (\Throwable, int $attempt, float $elapsedSeconds): bool — overrides the default classification
    ?float $maxLockWaitSeconds = 30.0, // without $retryable: stop retrying lock waits after this long; null = no limit
)
```

Which errors count as retryable comes from `$retryable` if you pass one, otherwise from the
wrapped session's `isRetryableTransactionError()` (classified per driver; the default **includes
deadlocks**, which most applications want retried). A consumer with strict lock-order discipline
that would rather surface a deadlock than retry it can pass an override predicate.

**Lock waits are limited by time as well as by attempts.** A deadlock fails immediately, so retrying
it ten times is cheap. A lock-wait timeout has already waited as long as the server allows (50 s by
default on MySQL and MariaDB), so ten attempts at a row that stays locked would hold a request for
over eight minutes. Once `$maxLockWaitSeconds` have passed since the first attempt began, a lock wait
is rethrown; deadlocks keep all their attempts. The limit is checked between attempts: it never cuts
a wait short, so a single wait can exceed it.

A predicate of your own replaces both the classification and this limit. It receives the number of the
attempt that failed and the seconds elapsed since the first one began; declare only what you use:

```php
retryable: static fn (\Throwable $e, int $attempt, float $elapsed): bool
    => $inner->isRetryableTransactionError($e) && $elapsed < 10.0,
```

> **Idempotency contract.** The closure passed to `transactional()` is **re-run on each attempt**.
> Any effect inside it that the database does *not* roll back — an HTTP call, a queue publish, a
> file write, in-memory mutation — will repeat. Closures run under a `RetryingDbSession` must be
> safe to re-run (pure-SQL, or side-effect-free outside the DB).

→ See [docs/arch-concurrency.md](docs/arch-concurrency.md) for the full locking-and-retry model.

---

## Unit testing with CapturingDbSession

`src/Test/CapturingDbSession.php` records SQL without touching a database:

```php
use Nandan108\Attrecord\Test\CapturingDbSession;
use Nandan108\Attrecord\Connection;
use Nandan108\Attrecord\Dialect\MysqlDialect;

$session = new CapturingDbSession();
Record::setConnection(new Connection($session, new MysqlDialect()));

$order = new Order();
$order->status = 'pending';
$order->save();

assertStringContainsString('INSERT INTO `orders`', $session->lastSql());
assertSame(['pending'], $session->lastParams());

// Control the returned PK
$session->setNextInsertId(100);
$order2 = new Order();
$order2->status = 'draft';
$order2->save();
assertSame(100, $order2->id);

// Full call log
$session->allCalls();  // list<array{sql: string, params: list<scalar|null>}>
$session->reset();     // clear log
```

---

## Property name vs column name

PHP convention is `camelCase`; SQL convention is `snake_case`. Each `#[Column]`
property may declare an explicit column name; when omitted, the column name
equals the PHP property name:

```php
#[Table(name: 'orders', primaryKey: 'order_id')]
final class Order extends Record
{
    #[Column(ColumnType::BigIntUnsigned, name: 'order_id', autoIncrement: true)]
    public ?int $orderId = null;

    #[Column(ColumnType::BigIntUnsigned, name: 'customer_id')]
    public int $customerId = 0;

    // No `name:` override — column name equals property name
    #[Column(ColumnType::VarChar, length: 20)]
    public string $status = 'pending';
}
```

`#[Table(primaryKey: …)]` references the **column** name (not the property name).

Internally, `TableSchema` exposes both sides:

- `$schema->pk` — primary-key column name (used in SQL).
- `$schema->pkProp` — primary-key property name (used for PHP property access).
- `$schema->columns[$colName]->name` / `->propertyName` — same pairing per column.
- `$schema->propFor(string $colName): string` — helper that resolves column → property.

**No auto-conversion** is provided (not by default, not as opt-in). The rationale
is documented in [docs/design-note-no-name-auto-conversion.md](docs/design-note-no-name-auto-conversion.md) —
short version: it would turn IDE Rename Symbol into a silent schema migration,
hide column names from `grep`, and introduce an algorithmic derivation rule
that has to be remembered everywhere.

---

## Column types

| PHP type             | `ColumnType` cases                                                                                            |
| -------------------- | ------------------------------------------------------------------------------------------------------------- |
| `int`                | `TinyInt`, `SmallInt`, `MediumInt`, `Int`, `BigInt`, `*Unsigned`, `Year`, `Bit`                               |
| `bool`               | `Bool`                                                                                                        |
| `float`              | `Float`, `Double`, `Decimal`                                                                                  |
| `string`             | `Char`, `VarChar`, `TinyText`, `Text`, `MediumText`, `LongText`, `Json`, `Enum`, `Set`, `Binary`, `VarBinary` |
| `\DateTimeImmutable` | `Date`, `DateTime`, `Timestamp`                                                                               |

**Column options:**

```php
#[Column(
    type:          ColumnType::VarChar,
    name:          'col_name',  // SQL column name override (defaults to PHP property name)
    nullable:      true,        // allows NULL; PHP property becomes ?string
    autoIncrement: true,        // skipped in INSERT/UPDATE; PK assigned after INSERT
    trimOnSave:    true,        // trim whitespace on save; also suppresses dirty-detection for whitespace-only changes
    length:        255,         // for VarChar/Char/Binary/VarBinary; also enforced at DDL generation time
    precision:     10,          // Decimal: total digits (required, paired with scale); DateTime/Timestamp: fractional-seconds 0-6 (optional)
    scale:         2,           // Decimal scale (required); forbidden on other types
    default:       null,        // literal DEFAULT value (int|float|string|bool|BackedEnum|null); see DDL section
    defaultExpr:   null,        // raw SQL DEFAULT expression, e.g. 'CURRENT_TIMESTAMP'
    onUpdate:      null,        // raw SQL ON UPDATE expression, e.g. 'CURRENT_TIMESTAMP'
    comment:       null,        // column comment (DDL-only)
    enumValues:    null,        // list<string> — required for ColumnType::Enum and Set
)]
```

### Binary columns

`Binary` / `VarBinary` columns hold raw bytes (e.g. an application-minted `BINARY(16)` /
`BYTEA` UUID primary key). Reads and writes through the normal `save()` / `getOne()` /
`find()` / `upsertAll()` paths handle binary transparently on MySQL, PostgreSQL, and SQLite.

The handling is **dialect-gated**, so it's invisible to MySQL consumers: on MySQL/MariaDB,
binary values bind as ordinary byte strings exactly as any other string (so a custom
`DbSession` that only accepts scalars keeps working). Only when the active dialect reports
`bindsBinaryAsLob() === true` (PostgreSQL and SQLite) does `toParam()` wrap binary values in a
`BinaryParam` so the session can bind them as a LOB (`bytea` on PostgreSQL, `BLOB` on SQLite);
reads decode the wire stream back to raw bytes. Net effect: a non-UTF-8 byte string round-trips
correctly on all three engines, and nothing changes for a MySQL-only deployment.

**Since v0.24.0 a structured `WhereClause` predicate wraps for you too**, because it does know the
column — `where('uuid', $rawBytes)` keeps the column name beside the value, so the schema answers
what the bytes are. Both of these are correct and equivalent:

```php
use Nandan108\Attrecord\WhereClause;

Subject::find(WhereClause::where('uuid', $rawBytes));   // wrapped from the schema
Subject::find(WhereClause::where('uuid', new BinaryParam($rawBytes)));   // explicit, still fine
```

That covers `where()`, `whereIn()`, `whereBetween()` and `whereInTuples()`, on every method that
takes a `WhereClause` — `find`, `findOne`, `countWhere`, `existsWhere`, `sumWhere`, `updateWhere`,
`deleteWhere` — as well as lookups by **primary key** (`getOne($rawBytes)`, `delete()`) and column
writes (`save()`, `upsertAll()`).

Two cases still need the explicit wrap:

```php
use Nandan108\Attrecord\BinaryParam;
use Nandan108\Attrecord\RawSql;

// 1. A raw predicate carries no column association — nothing can be inferred.
Subject::find(WhereClause::whereRaw(new RawSql('uuid = ?', [new BinaryParam($rawBytes)])));
Subject::find('uuid = ?', [new BinaryParam($rawBytes)]);

// 2. A binary column that has a caster. The auto-wrap skips those on purpose: a caster is written
//    for the write path's PHP type, and applying it to an already-scalar predicate value would
//    transform it rather than bind it.
```

On MySQL none of this is required in either direction — `bindsBinaryAsLob()` is false there and a
plain byte string binds correctly, so wrapping is merely harmless.

---

## Relation types

| `RelationType`     | FK location                              | PHP property type | Required parameters                            |
| ------------------ | ---------------------------------------- | ----------------- | ---------------------------------------------- |
| `OneToMany`        | Related table has FK pointing here       | `?RecordSet<T>`   | `class`, `foreignKey`                          |
| `ManyToOne`        | This table has FK pointing to related PK | `?T`              | `class`, `foreignKey`                          |
| `OneToOne`         | This table has FK                        | `?T`              | `class`, `foreignKey`                          |
| `OneToOneReversed` | Related table has FK                     | `?T`              | `class`, `foreignKey`                          |
| `MorphMany`        | Related table has type+FK pointing here  | `?RecordSet<T>`   | `class`, `morphType`, `morphKey`, `morphValue` |
| `MorphOne`         | Related table has type+FK pointing here  | `?T`              | `class`, `morphType`, `morphKey`, `morphValue` |
| `MorphTo`          | This table has type+FK columns           | `?T` (union)      | `morphType`, `morphKey`, `morphMap`            |
| `ManyToMany`       | Pivot (junction) table                   | `?RecordSet<T>`   | `class`, `pivotTable`, `pivotLocalKey`, `pivotForeignKey` |
| `HasManyThrough`   | Via an intermediate Record               | `?RecordSet<T>`   | `class`, `through`, `foreignKey`, `secondKey`  |

```php
// Standard relation
#[Relation(
    type:       RelationType::OneToMany,
    class:      OrderLine::class,   // target Record subclass
    foreignKey: 'order_id',         // FK column name
    localKey:   'id',               // optional; defaults to this table's PK
)]

// Polymorphic parent
#[Relation(
    type:       RelationType::MorphMany,
    class:      Tag::class,
    morphType:  'tagable_type',     // type-discriminator column on the related table
    morphKey:   'tagable_id',       // FK column on the related table
    morphValue: 'order',            // value stored in morphType for this class (string or int)
)]

// Polymorphic child
#[Relation(
    type:      RelationType::MorphTo,
    morphType: 'tagable_type',      // local type-discriminator column
    morphKey:  'tagable_id',        // local FK column
    morphMap:  ['order' => Order::class, 'product' => Product::class],
)]

// Many-to-many through a pivot table (junction of two FK columns)
#[Relation(
    type:            RelationType::ManyToMany,
    class:           Tag::class,
    pivotTable:      'post_tag',     // junction table
    pivotLocalKey:   'post_id',      // pivot column → this record's PK
    pivotForeignKey: 'tag_id',       // pivot column → the target's PK
)]

// Has-many-through an intermediate Record (reach the far records, skip the middle)
#[Relation(
    type:       RelationType::HasManyThrough,
    class:      Comment::class,      // far records
    through:    Post::class,         // intermediate Record
    foreignKey: 'user_id',           // intermediate column → this record's PK
    secondKey:  'post_id',           // far column → the intermediate's PK
)]
```

`ManyToMany` is deliberately **pivot-less** — it returns the related records, not pivot-column data.
When the junction carries data, model it as its own Record and traverse a `OneToMany → ManyToOne`
chain (`$post->load('postTags.tag')`) for fully-typed pivot columns.

---

## Exceptions

Everything attrecord throws lives under `Nandan108\Attrecord\Exception` and extends
`AttrecordException`, which extends `\RuntimeException` — so a consumer that wants to catch
"anything attrecord" has one type to name, and one that wants a specific failure has a specific one.

| Exception | Thrown when |
|---|---|
| `AttrecordException` | the base; generic library errors (a bad named parameter, for instance). |
| `RecordNotFoundException` | `getOneOrFail()` found nothing. |
| `RecordValidationException` | `validate()` rejected the record. |
| `RecordSaveException` | an INSERT or UPDATE failed — wraps the driver error. |
| `RecordDeleteException` | a DELETE failed, or was attempted on a record with no PK. |
| `AppendOnlyViolationException` | a forbidden write on an `Immutable` Record (any update) or an `AppendOnly` one (any update or delete). |
| `OptimisticLockException` | a `#[Version]`-guarded UPDATE matched no row — someone else changed or deleted it since you loaded it. Carries `recordClass`, `id`, `expectedVersion`. |
| `SchemaException` | attribute metadata is invalid at schema-build or DDL time (a missing length, a decimal without a scale, an enum without values, a `Set`/`Virtual` column on PostgreSQL …). |
| `MissingLockTierException` | a `LockSet::acquire()` target has no `#[LockTier]`. |
| `LockTierConflictException` | two `LockSet` targets share a tier, so their order is undefined. |
| `LockAssertionException` | `Transaction::assertLocked()` failed. |
| `TransactionException` | transaction state was misused (committing without a transaction open, and similar). |

Most are programmer errors rather than conditions to recover from — `SchemaException`,
`MissingLockTierException`, `LockTierConflictException` and `AppendOnlyViolationException` all mean
the code is wrong and should be fixed rather than caught. The ones worth catching in ordinary flow
are `RecordNotFoundException`, `RecordValidationException` and `OptimisticLockException`, the last of
which usually means *reload and retry*.

---

## Running tests

```bash
# Unit tests (no DB needed)
composer test -- --testsuite unit

# Integration tests (MariaDB + PostgreSQL via Docker; SQLite needs no server)
docker compose up -d
composer test -- --testsuite integration

# All tests
composer test

# One backend only (the integration suites are tagged by @group)
composer test -- --testsuite integration --group mysql
composer test -- --testsuite integration --group pgsql
composer test -- --testsuite integration --group sqlite
```

Each integration suite is a shared body of test cases (a `…Cases` trait under
`tests/Integration/Cases/`) bound to thin concrete classes — one per backend — so the
**same assertions run against MySQL, PostgreSQL, and SQLite**. Each suite's schema is generated
from its fixtures' attributes via `buildCreateTable()`, so the DDL producer is exercised on all
three engines on every run. SQLite runs in-process (no server); PostgreSQL tests skip (rather than
fail) when the container is absent.

Environment variables for integration tests (defaults shown):

```
# MySQL / MariaDB
DB_HOST=127.0.0.1
DB_PORT=3306
DB_NAME=attrecord_test
DB_USER=root
DB_PASS=root

# PostgreSQL (tests skipped if unavailable)
PGSQL_HOST=127.0.0.1
PGSQL_PORT=5432
PGSQL_DB=attrecord_test
PGSQL_USER=postgres
PGSQL_PASS=postgres
```

### Code style & static analysis

Code style is enforced with [PHP CS Fixer](https://cs.fixer.dev/) (the `@Symfony` ruleset plus
project overrides in `.php-cs-fixer.php`), and types with [Psalm](https://psalm.dev/) at
level 1:

```bash
composer cs-fix     # apply PHP CS Fixer
composer cs-check   # report style violations without changing files (used in CI)
composer psalm      # static analysis — must be zero errors
```

All three (tests, Psalm, PHP CS Fixer) run in CI against PHP 8.1–8.4 with MySQL, PostgreSQL, and SQLite.

---

## Contributing

Issues and pull requests are welcome — see [CONTRIBUTING.md](CONTRIBUTING.md) for the dev setup
and the checks to run. Deferred ideas are tracked in [docs/backlog.md](docs/backlog.md).

---

## License

[MIT](LICENSE) © Samuel de Rougemont
