# Changelog

All notable changes to this project are documented here. The format is based on
[Keep a Changelog](https://keepachangelog.com/en/1.1.0/), and this project adheres to
[Semantic Versioning](https://semver.org/spec/v2.0.0.html).

## [Unreleased]

## [0.24.2] - 2026-12-28

**Retrying a lock wait is now limited by time, not only by attempts.**

### Changed

- **`RetryingDbSession` stops retrying a lock-wait timeout 30 s after the first attempt began**, and
  rethrows the original error. It used to make all ten attempts, each after the server's own wait (50 s
  by default on MySQL and MariaDB), so a row that stayed locked could hold one caller for over eight
  minutes. Deadlocks and serialization failures keep all their attempts. The limit is the new last
  constructor parameter, `?float $maxLockWaitSeconds = 30.0`; pass `null` for none. It applies only to
  the default classification: with a `$retryable` of your own, nothing changes.

### Added

- **`$retryable` also receives the attempt number and the seconds elapsed since the first attempt
  began**: `(\Throwable $e, int $attempt, float $elapsedSeconds): bool`. A closure that declares only
  the error keeps working. Two shapes need a look: a closure whose *optional* second parameter meant
  something else now receives the attempt number there, and a built-in function passed as
  `some_function(...)` rejects the extra arguments.

## [0.24.1] - 2026-10-28

**`upsertAll()` now stamps `#[CreatedAt]` on a record whose key the caller minted.**

`upsertAll()` decided between `#[CreatedAt]`-on-INSERT and `#[UpdatedAt]`-on-UPDATE from the key
alone: a non-null single-column PK counted as an existing row. That holds for an auto-increment PK,
which only the database can have assigned, and not for one the application generated (a UUID, a
ULID) — so a fresh record carrying a minted PK was stamped as an UPDATE, and `created_at` was never
set. What happened next depended on the engine and the strategy:

| | Locked (default) | Lockless |
|---|---|---|
| MySQL / MariaDB | `INSERT IGNORE` demotes the NOT NULL error to a warning: a **zero date** is stored, even in strict mode | `1364 Field 'created_at' doesn't have a default value` (a zero date where strict mode is off, e.g. under WordPress) |
| PostgreSQL | not-null violation | not-null violation |
| SQLite | `INSERT OR IGNORE` **drops the row** without an error | NOT NULL constraint failed |

A composite PK had the mirror-image defect. A freshly built composite-keyed record was stamped as a
known INSERT, so `created_at` entered the conflict `SET` and **every re-assertion of a stored row
reset it** — silently, on every engine.

### Fixed

- **A record whose branch only the database knows is stamped blind.** That is a record built rather
  than loaded whose key the caller minted: a non-auto-increment PK, or any composite PK. It is stamped
  as `upsertByUniqueKey()` stamps: `#[CreatedAt]` when the property is null, kept out of the conflict
  `SET`; `#[UpdatedAt]` always. A loaded record, or a new one with a null auto-increment PK, has a
  known branch and is stamped as before. Both strategies, all three engines.
- **PostgreSQL: the Locked `upsertAll()` can update timestamp, date and `Json` columns.** Its UPDATE
  joins a derived table, where a bare quoted literal has no target column to take a type from and
  resolves to `text`; assigning that to a `timestamp`, `date` or `jsonb` column raised
  `SQLSTATE 42804`. Any `#[UpdatedAt]` table hit it on every keyed upsert that changed a row.
  `PgsqlDialect::toLiteral()` now casts those literals to the column's type, as it already did
  nulls. Character literals stay bare: an explicit cast to `varchar(n)` truncates an overlong
  value silently, where assignment rejects it. The same rendering reaches `DEFAULT` clauses in
  generated DDL, where it is equivalent — attrecord-migrations converges unchanged.

## [0.24.0] - 2026-09-25

**A binary value in a predicate is now marked the way a binary value in a key always was.**

`Record::getOne($bytes)` has always bound a binary key through `pkParams()`, which wraps it in a
`BinaryParam`. `Record::find(WhereClause::where('order_id', $bytes))` did not — the same bytes, in
the same table, in the same request, marked as a key and unmarked as a condition. On PostgreSQL the
unmarked form draws `SQLSTATE[22021] Character not in repertoire` from PDO_pgsql; through a
MySQL-shaped translator over another engine it quietly matches nothing.

**This was a live PostgreSQL bug, not an accommodation for anything exotic.** It survived because
every binary integration case addressed rows *by primary key* — the one path that already worked.
Nothing asked the other question, so nothing answered it wrong.

### Fixed

- **`WhereClause::params()` marks binary values from the schema.** It takes two new optional
  arguments — the `TableSchema` the predicate's columns belong to, and
  `SqlDialect::bindsBinaryAsLob()`. Called bare, as before, nothing is wrapped and behaviour is
  unchanged.

  **It wraps; it deliberately does not serialize.** Routing predicate values through
  `ColumnSerializer::toParam()` would re-apply the column's *caster*, and casters are written for
  the PHP-typed values of the write path, not the already-scalar value a predicate carries —
  measured against this package's own fixtures, a `JsonCaster` turns `'active'` into `'"active"'`
  (silently matching nothing) and `EnumCaster`/`EpochCaster` assert on types the signature cannot
  even accept. So the wrap is narrow: a binary column, **no caster**, a string value. Everything
  else passes through byte-identical.

  A column the schema does not declare — a joined table's, an alias — passes through rather than
  throwing. A `RawSql` predicate carries no column association, so its parameters are never
  wrapped; bind a `BinaryParam` explicitly there, as `BinaryParam`'s docblock has always said.

- **All four structured node kinds are covered**, not just the simple comparison: a value (`Leaf`),
  a range (`Between`, whose bounds share a column), a list (`In`), and a tuple list (`InTuples`,
  where each row pairs positionally with the column list). That last is the composite-key
  `(a, b) IN ((…), …)` form, so a table keyed on a pair is handled rather than left as the one
  broken case among fixed ones.

- **All seven `WhereClause` entry points**, via one `Record::predicateParams()` helper: `find()`,
  `findOne()`, `countWhere()`, `existsWhere()`, `sumWhere()`, `updateWhere()` and `deleteWhere()`.
  Two were reported; the other five had the identical bug and would have surfaced one at a time.

### Changed

- **The predicate `$params` type admits a `BinaryParam`** — `array<array-key, scalar|BinaryParam|null>`
  across the twelve methods that take raw-string predicate parameters. `DbSession` has accepted one
  since the wrapper existed, so the narrower signature forbade exactly what `BinaryParam`'s own
  docblock instructs callers to do for a raw predicate, and static analysis rejected every such call
  with `ImplicitToStringCast`. Additive and runtime-neutral.

### Testing

- **A binary column that is not a key** now has integration coverage on all three engines —
  `find`, `countWhere`, `whereIn`, `updateWhere`, `deleteWhere` and a round-trip. Verified to be
  discriminating rather than decorative: with the wrap disabled, all six cases fail on PostgreSQL
  with the `Character not in repertoire` error above.

## [0.23.1] - 2026-09-24

**The dialects are subclassable, and only their capability answers are.**

A backend can speak MySQL's SQL and behave differently underneath — a translator, a proxy, a
compatibility layer. The motivating case is WordPress's SQLite Database Integration, which reports
itself as MySQL 8.0 and then binds binary values as text, so every lookup by a `BINARY(16)` id
matches nothing. Silently: the rows are simply absent.

Nothing in attrecord was wrong there. `BinaryParam` already marks binary values from the column
type, and `SqlDialect::bindsBinaryAsLob()` already asks the right question — *does this backend need
binary values marked rather than passed as a string?* `MysqlDialect` answers `false`, which is
correct for MySQL and wrong for a backend only pretending to be it.

So rather than add a constructor flag per quirk, or teach attrecord the name of each such
environment, the three dialect classes lose `final` and a consumer corrects the answers itself:

```php
final class TranslatorBackedMysqlDialect extends MysqlDialect
{
    public function bindsBinaryAsLob(): bool { return true; }
}
```

**Exactly four methods are extension points**, and they are the ones describing what the *backend
can do* rather than how SQL is spelled: `bindsBinaryAsLob()`, `supportsReturning()`,
`forUpdateClause()` and `connectionInitStatements()`. Every other public method is now `final`.

That split is deliberate. The SQL these classes emit is covered by a tri-engine matrix; a subclass
that rewrote a builder would sit outside everything those tests establish while still presenting
itself as the dialect. Overriding a capability answer changes *which* well-tested branch attrecord
takes. It is enforced by reflection in `DialectExtensionPointsTest`, not just documented, because a
contract that lives only in a docblock drifts the first time somebody adds a method.

Purely additive: nothing could subclass these classes before, so marking their methods `final`
breaks no existing code.

### Changed

- `MysqlDialect`, `PgsqlDialect` and `SqliteDialect` are no longer `final`; their non-capability
  methods are.

### Documentation

- **`DbSession::lastInsertId()` now states the assumption attrecord makes of it.** For a multi-row
  INSERT attrecord reads it as the **first** id of the batch and derives the rest — a MySQL and
  MariaDB guarantee, not a standard one. SQLite reports the *last* rowid and PostgreSQL has no
  answer without a sequence name; both avoid the path entirely via `supportsReturning()`.

  The trap is a session whose dialect says MySQL while the backend is something else: a batch of
  *n* rows is then back-filled with ids `last … last + n-1`, so every row but one carries another
  row's id. Nothing errors; the symptom is rows related to the wrong parent. Found by the sqlite
  lane's Playground spike, where it presented as an order projection pushing stock back up — a sale
  un-selling itself.

## [0.23.0] - 2026-09-22

**Foreign keys over more than one column.** 0.22 made a composite primary key identify a row; this
makes it referenceable. `#[ForeignKey]` takes a list for `column` and for `referencesColumn`, the
two sides pair positionally, and against a Record target the referenced columns are that Record's
whole primary key in key order:

```php
#[ForeignKey(column: ['order_id', 'line_id'], references: OrderLine::class, onDelete: ForeignKeyAction::Cascade)]
#[ForeignKey(column: ['tenant_id', 'doc_id'], references: 'documents', referencesColumn: ['tenant', 'id'])]
```

0.22.1 refused this case because emitting the key's first member constrains a different column than
the one declared. The refusal stays, now on **arity** — naming fewer columns than the key has still
references a prefix, and the engines still disagree three ways about what that means.

**Contains breaking changes** for anyone reading the schema model directly. The three in-package
dialects and `attrecord-migrations` are updated; nothing in a Record declaration changes, and a
one-column key derives exactly the constraint name it always did, so no existing constraint is
renamed.

- `ForeignKeyDefinition::$localColumn` → `$localColumns` (`list<string>`), and
  `targetColumnName(): string` → `targetColumnNames(): list<string>`.
- `ForeignKey::$column` → `$columns` (`list<string>`), and `referencesColumn(): string` →
  `referencesColumns(): list<string>`.
- `InboundReference::$childColumn` / `$referencedColumn` → `$childColumns` / `$referencedColumns`.
- `TableSchema::fkTargetColumn()`, added in 0.22.1, is gone: the question it answered — *which one
  column* — is not the question any more.

### Added

- **Multi-column `#[ForeignKey]`**, emitted by all three dialects and converged by
  `attrecord-migrations`, whose differ already modelled live keys as column lists.
- **`InboundReference::isComposite()` / `references(string $column)`**, and one reference per
  *constraint* rather than per column.

### Changed

- **The inbound reader assembles constraints whole.** A multi-column key is one rule; reporting it
  as one reference per column describes `(tenant_id, order_id) → (tenant, id)` as a
  `tenant_id → tenant` constraint, which would report every row in a tenant as referencing every
  order in it. This was already wrong for a hand-written composite key — attrecord did not have to
  emit one for the catalogue to contain one — so it is a fix as much as a consequence.

  `referencedKeys()` and `Record::deleteUnreferenced()` now **throw** when a referrer is composite,
  naming the constraint and its whole key. Both take a list of single values, which cannot say which
  *tuples* to test, and testing the asked-about member alone reports rows as held that are not —
  which reads exactly like a correct "cannot delete".

- **One catalogue read now serves every column of a table.** The `$column` filter moved out of the
  catalogue query and onto assembled constraints, because filtering in SQL returns the member asked
  about and hides the rest — making a composite key indistinguishable from a single-column one. The
  narrower cache key went with it.

### Not included

- **`#[Relation]` stays single-column.** Its foreign key is one column because the relation it
  hydrates is loaded by one column, and a relation property that cannot load is not a relation. A
  composite FK is declared with the class-level `#[ForeignKey]`, which is constraint-only by
  definition. Batch hydration over a multi-column key is separate work.

## [0.22.1] - 2026-09-22

### Fixed

- **A foreign key aimed at a composite-keyed Record is refused instead of silently emitted against
  the wrong column.** `#[Relation(emitFk: true)]` and `#[ForeignKey(references: SomeRecord::class)]`
  both derive the target column from the target's primary key, and both read `TableSchema::$pk` —
  which, for a composite key, is its **first member**. So a child declaring an FK to a table keyed
  `(order_id, line_id)` emitted `REFERENCES parent (order_id)`: not a narrowed constraint but a
  constraint on a different column, with no type mismatch to give it away.

  What made it worth a release of its own is that the engines disagree about it three ways.
  Referencing a leftmost prefix of a key is **accepted** by MySQL 8.0.46 and MariaDB (measured
  through 13.0.2), which enforce a constraint nobody declared; **rejected** by MySQL 8.4.10 and
  9.7.2 (`ERROR 6125`, "Missing unique key") and by PostgreSQL 16; and on SQLite 3.45 the DDL is
  accepted, converges clean, and then every child `INSERT` fails with `foreign key mismatch`. The
  split runs through MySQL itself, so a matrix testing 8.0 and 8.4 disagrees with itself, and the
  permissive side is where most local development happens.

  Both paths now throw a `SchemaException` naming the referencing constraint, the target table and
  every member of its key, and saying that multi-column foreign keys are not supported yet.
  `TableSchema::fkTargetColumn()` is the new single place that decision is made.

  **Unaffected: the literal form.** `#[ForeignKey(references: '<table>', referencesColumn: '<col>')]`
  names its target outright and derives no key, so it still resolves — it is the escape hatch the
  message points at, alongside hand-written DDL.

## [0.22.0] - 2026-09-21

**A composite primary key now identifies a row, not just a table.** `#[PrimaryKey(columns: …)]`
shipped in 0.13 as a declaration only: the shape was described so the differ could see the table,
and every CRUD path refused, because half-supporting a composite key means `getOne($id)` quietly
matching the first member. That was the right answer for what it protected and the wrong one
permanently — a consumer's per-subject cost sidecar needs a cost area in its key (one subject,
several plants, different costs), and the alternative puts a meaningless surrogate at the centre of
the row's identity.

**Contains a breaking change** for anyone implementing `SqlDialect`: `buildUpsertSql()` takes
`list<string> $pkColumns` where it took `string $pkColumn`. The three in-package dialects are the
only implementations known to exist.

### Added

- **Composite keys on the paths that identify a row**: `getOne()` / `getOneOrFail()` /
  `getOneOrNew()`, `reload()`, `save()` (INSERT and UPDATE), `delete()`, `LockSet::acquire()`, and
  `RecordSet::upsertAll()` / `insertAll()` / `deleteAll()`.

  A key is passed as a **map keyed by column name** — `getOne(['subject_id' => 7, 'area_id' => 2])`
  — never a positional list. Order comes from the schema, not the call site: a tuple written in the
  wrong order reads as valid and addresses the wrong row, which is the failure the original refusal
  existed to prevent. `TableSchema::normalizeKey()` refuses a key that is partial, over-complete or
  a bare scalar.

- **`Record::pkValues()`** — a row's key as `column => value`, the same shape `getOne()` accepts.
  Also what to key a lookup array by: keying on one member collapses the rows that share it,
  silently keeping the last. Added because a consumer hit exactly that.

- **`TableSchema::pkColumns()` / `pkProps()` / `isCompositePk()` / `normalizeKey()` / `pkWhere()` /
  `pkIn()` / `pkOrderBy()`** — the key vocabulary the CRUD paths share, so no two of them can
  disagree about what a key is or how it orders.

- **`Record::newWith(array $attrs, bool $validate = true)`** — forwards to `set($attrs, $validate)`,
  which its own docblock already claimed it did. The deferral `set()` documents was unreachable
  through the constructor most callers use, and the workaround does not work: assigning the missing
  property *after* `newWith()` never runs, because `newWith()` has already validated and thrown.
  The docblock says deferral is the second resort — passing the missing columns is better, and a
  rejection there is the error doing its job.

- **A generated column is refused as a `#[PrimaryKey]` member**, at schema build, alongside the
  existing auto-increment rule. The engines split on this and the refusing half is the half a
  table here is most likely to be created on — measured 2026-09-21:

  | | `STORED` member | `VIRTUAL` member |
  | --- | --- | --- |
  | MySQL 8.0 / 8.4 / 9.7 | allowed | refused (error 3106) |
  | PostgreSQL 16 | allowed | n/a |
  | MariaDB 10.11 … 13.0.2 | refused (error 1903) | refused |
  | SQLite 3.45 / 3.48 | refused | refused |

  Accepting it would mean a Record that exists on half this library's dialects, failing at
  `CREATE TABLE` on whichever half its author does not develop on. MariaDB's refusal is current
  behaviour rather than an old version's: 13.0.2 gives the same error as 10.11. A `VIRTUAL` member
  is refused by every engine, MySQL included, because a key has to be stored.

### Fixed

- **Ordered locking is lexicographic over the whole key.** `LockSet` ordered by the first member,
  which is a *partial* order: rows sharing it could be taken in either sequence, and two orderings
  of one table is the deadlock ordered locking exists to prevent. The same ordering now governs the
  three-step upsert's locking read, so the two cannot drift.

- **No key member is ever `SET`.** `dataColumnNames` excluded only `$pk`, so on a composite key an
  UPDATE could rewrite which row it was rather than what the row held.

### Changed

- **`SqlDialect::buildUpsertSql()` takes `list<string> $pkColumns`.** The three-step upsert's
  locking read, derived table and join are keyed on the whole key; joining on one member would
  attach a derived row to every row sharing it and write the wrong values into each.

- **The bulk writers ask two questions where they used to ask one**, because on a composite key
  the two come apart:

  - *Is this row known to already exist?* — which drives `#[CreatedAt]` vs `#[UpdatedAt]`, version
    seeding and `afterSave($wasInsert)`. A non-null **surrogate** PK can only have come from the
    database, since a caller cannot invent a meaningful auto-increment id; on a **composite** key
    `isNew()` answers it — was this object loaded, or built.
  - *May it be written as a plain `INSERT`?* — which requires **proof of absence**. A null
    surrogate PK is proof: the database had not assigned one, so no row can carry it. A complete
    composite key is not, because the caller minted every member and minting says nothing about
    what is stored. Without that distinction, upserting a composite-keyed row that already exists
    is a duplicate-key error — which is what a membership table does on its second page load.

  Genuinely-new composite rows therefore take insert-ignore → lock → update rather than a plain
  `INSERT`. That path is correct whether or not the row exists, which is the property being bought.

  Both halves were got wrong once on the way here. Unifying everything on `isNew()` looks tidier
  and broke 18 of this package's own tests — `UpsertStrategy::Lockless` most clearly, since it
  refuses a null PK because "a null PK has nothing to coalesce on". Then treating "never hydrated"
  as "known to be absent" produced the duplicate-key error above. Dogfooding against a real
  membership table is what surfaced the second.

- **`UpsertStrategy::Lockless` coalesces on the whole key.** Its conflict target was the key's
  first member, which PostgreSQL rejects outright (`ON CONFLICT (a)` on a table keyed `(a, b)`
  matches no constraint) while MySQL infers the right key from `ON DUPLICATE KEY` and coalesces
  correctly by accident. The strategy's null-PK guard is also scoped to surrogate keys now: every
  member of a composite key is caller-minted, so even a record that was never hydrated carries the
  whole key and has something to coalesce on.

### Documentation

- **When a surrogate primary key is doing real work** — `docs/ddl-generation.md`. Composite-key
  CRUD makes it tempting to read every surrogate over a unique key as a workaround to remove, and
  an audit of 81 Records in this library's main consumer found 14 candidates of which only two
  were worth converting. Over a unique key a surrogate is *always* redundant, so that is the wrong
  question; ask what the clustered key is doing. InnoDB stores the primary key in every secondary
  index as its row pointer, so a wide natural key inflates every index; and an auto-increment key
  makes inserts append-only where a random natural key splits pages on every write.

### Still refused, by name

`upsertByUniqueKey()` and `upsertAllByUniqueKey()` (their `$preserveAutoIncrement` machinery is
about a surrogate key a composite-keyed table does not have), and `RecordSet::load()` plus
`deleteUnreferenced()`, which both need something attrecord cannot yet declare: a **multi-column
foreign key**. `#[Relation(foreignKey:)]` and `ForeignKeyDefinition::$localColumn` are single
columns, so nothing can point at a composite-keyed table. That is the next feature, and its own
release.

## [0.21.0] - 2026-09-04

**Retiring a row from a content-addressed table**, which turned out to need three answers rather than
one: which of its columns may still move, which of them *are* its content, and how to remove a row
that nothing points at any more. Each is useful on its own; together they are what a table keyed by a
digest of its own facts needs in order to let go of a row.

### Added

- **`Record::deleteUnreferenced(array $keys, ?string $column = null): int`** — deletes those of
  `$keys` that nothing points at, returning how many were actually removed. The reaper's primitive,
  for a table whose rows may be retired once no document references them.

  **One statement**, a correlated `NOT EXISTS` per referring column, so the question is part of the
  delete rather than a query with a window after it. Referrers are read from the live catalogue, so a
  table that starts pointing at yours later is covered without anyone remembering a list. Only the
  key list is bound — the guards carry no parameters — so a call costs one placeholder per key
  however many tables reference the target, where the two-step alternative binds referrers x keys.

  **A self-referencing table needs two things that a reader would not guess**, and both are pinned by
  a regression test on a self-referencing fixture.

  The inner table must be **aliased**: unaliased, `NOT EXISTS (SELECT 1 FROM t WHERE t.parent_id =
  t.id)` has its inner `t` shadow the outer one, so the correlation asks whether a row is its *own*
  parent — true of nobody. The predicate then matches every candidate and the check silently checks
  nothing, which is survivable only where every referring key is `ON DELETE RESTRICT`, since the
  engine then refuses what the predicate let through; against a `CASCADE` the same wrong predicate
  would delete the referring rows too.

  And it must be read through a **derived table**, because MySQL refuses to touch a delete's target
  table anywhere in the statement's `FROM` — error 1093 — aliased or not. Materialising it first
  means the subquery is no longer reading the target. MariaDB lifted that restriction years ago and
  accepts the direct form, so this is a difference that a MariaDB-only check will not show: the
  direct form passes there and fails on MySQL. Only the self-referencing branch pays for the
  materialisation; every other referrer keeps the plain correlated form.

  Goes through the delete guard, so an `AppendOnly` Record refuses and an `Immutable` one passes.
  A composite primary key throws, as elsewhere; so does a `$column` the Record does not declare.

- **`#[Mutable]`** (property-level) — exempts one column from an `Immutable` Record's promise,
  so a row whose *content* is fixed can still carry metadata laid over it.

  The motivating case is the content-addressed row, where the boundary is already written down: the
  primary key is a digest of the identity-bearing columns, so those cannot change without breaking
  the row's own identity — but a column outside the digest was never part of it. A validity flag
  ("these contact details are dead") is a fact *about* the interned facts, true for every document
  that ever stated them. The other canonical case is an append-only outbox with a `dispatched_at`:
  the row records that an event happened and that never changes; whether it has been sent is
  bookkeeping.

  An update is permitted exactly when **every** column it would write is exempted, decided from the
  columns actually being written rather than the ones the caller asked for — dirty tracking for
  `save()`, the given set for `updateWhere()`, the resolved set for `updateByWhere()` (where an empty
  `$fields` means "every non-null column"). The exception names the offending column, which with some
  columns moving is the only useful thing it can say.

  **Declared at the field**, not as a class-level list: a list sits far from the columns it exempts
  and rots as they change, whereas at the property a reader of that column sees it moves and a reader
  of any other sees no marker and can still trust the promise. That placement is what keeps the
  row-level marker worth having — the guarantee is narrowed in one visible place rather than hollowed
  out from a distance.

  It relaxes nothing else. `upsertAll()` and `upsertAllByUniqueKey()` stay refused however many
  columns are exempted, since whether either inserts or updates is decided per record at runtime, so
  neither can be relied on to touch only the exempted ones; deletes remain `AppendOnly`'s question.
  And it throws at schema-build time on a Record that is neither marker, on a primary key, on a
  generated column, or on a column attrecord writes itself (`#[CreatedAt]` / `#[UpdatedAt]` /
  `#[Version]`) — in each case it would exempt the column from nothing while telling a reader it
  moves, which is worse than not writing it. That last one is the sharpest: `Managed` outranks
  `Exempted`, so the attribute would be *ignored*, and silently.

- **`ColumnRole` + `TableSchema::columnRole()` / `columnsByRole()`** — who writes a column, and when,
  answered from metadata the schema already holds: `PrimaryKey`, `Generated`, `Managed`
  (`#[CreatedAt]` / `#[UpdatedAt]` / `#[Version]`), `Exempted` (`#[Mutable]`), `Content` (yours,
  stated at insert). Evaluated in that order, since a column can answer to more than one test — an
  auto-increment primary key is engine-written too, but what it *is* is the key.

  It exists for the **content-addressed** table, whose primary key is a digest of its own facts:
  `columnsByRole(ColumnRole::Content)` is exactly the set to hash, so the digest stops being a
  hand-written list of column names a later column can quietly fall out of. Assembling the same
  answer at a call site means consulting four unrelated properties and remembering all of them, and
  the one such a list usually keeps by mistake is `#[Version]` — it reads like a fact about the row
  until you ask who increments it, which is the shape of thing that survives review unchallenged.

  **Computed on call, not stored.** It is a handful of comparisons over metadata already held, so
  precomputing it into every `TableSchema` would cost every schema in the process to serve the few
  that ask; a caller that finds it hot can memoise where it knows its own access pattern.

  On an ordinary Record `Exempted` is empty and the rest is `Content` — the role says who supplies
  the value, while whether it is then frozen is a property of the class rather than of the column.

### Documentation

- **A content-addressed row has no identity to lose**, and `Immutable`'s docblock now says so
  directly. It previously explained why reaping such an orphan is safe, which undersells the reason:
  when the key is derived from the content, the identity is recomputable from the facts, so nothing
  that removes or re-creates the row can destroy the identity — only the storage of it.
  `deleteUnreferenced()` is one consequence; re-interning after a merge and re-deriving a key after a
  restore are others, and each is a union or a rebuild rather than a rewrite.

  Stating it that way also draws the boundary the narrower version left implicit. With a sequential
  key a deleted row is gone: the number meant nothing beyond pointing at that row, so it cannot be
  recomputed, and re-inserting the same facts produces an identity every stale reference now
  disagrees with. Both tables may be `Immutable` and both may reap orphans; only one can lose the row
  and keep the identity. The README carries the short form on the axis a reader actually needs at the
  moment of deciding — not when the method is *safe*, but what you are gambling when it is not.

- **The README documents the write-once markers and the exception list.** `AppendOnly` had never
  appeared there — it was described only as a *use case* for `insertAll()` — and an audit of the LLM
  reference against the human docs also turned up `RecordDeleteException`, `LockAssertionException`
  and `TransactionException` with no human documentation at all.

## [0.20.0] - 2026-09-02

**`Immutable`: content that never changes, existence that may.** `AppendOnly` conflated two promises
— that a row's content is fixed, and that the row itself is permanent — and a consumer turned up
that needs only the first.

### Added

- **`Nandan108\Attrecord\Immutable`**, a marker for Records whose rows never change once written.
  Every *update* path throws (`save()` on an existing row, `updateWhere()`, `updateByWhere()`,
  `upsertAll()`, `upsertAllByUniqueKey()`); **`delete()`, `deleteWhere()` and `deleteAll()` are
  permitted**, which is the whole of the difference.

  The case it was built for is the **content-addressed** row — one whose key is a digest of its own
  fields, interned and shared by everything stating the same facts. Editing it is incoherent: it
  breaks the key that identifies it, silently, for every other holder. But reaping one that nothing
  references loses nothing, because re-interning the same facts recomputes the *same* key — so an
  orphan is a rebuildable cache entry, not a record of anything. `AppendOnly` forbade that reaping,
  which left the operation expressible only by dropping out of the Record layer into raw SQL.

  Choose between the two by asking **what the row claims**, not how much protection you want: a
  ledger row asserts that an event occurred, so deleting it rewrites history exactly as editing it
  would; a content-addressed row asserts only that these facts go by this key, which stays true
  whether or not the row is stored anywhere.

### Changed

- **`AppendOnly` now extends `Immutable`** and is otherwise unchanged — same guards, same
  exception, same behaviour for every existing implementer. Extending rather than duplicating is
  what keeps the split honest: the update guards test `Immutable` alone, so an append-only Record
  reaches them without restating anything, and the two markers cannot drift apart.

- **`AppendOnlyViolationException` names the marker the class actually carries.** It previously said
  "is append-only (implements AppendOnly) … never update or delete" for every violation, which would
  now be wrong twice over on an `Immutable` Record: wrong about the interface, and actively
  misleading about `delete()`, which is available and is very likely what the reader wants. The
  marker is read off the class rather than passed in by each guard, so a guard cannot produce a
  confidently wrong message by forgetting an argument.

### Documentation

- **`UpsertStrategy::Locked` now names the one deadlock shape it does not cover** (landed after
  v0.19.0 was tagged, so it ships here). `Locked` is deadlock-safe against lock-order *inversion*,
  which is what its ordered `FOR UPDATE` was built for; it says nothing about a **lock-conversion**
  deadlock, where two writers upsert the same *existing* key and each holds the shared lock that
  InnoDB's `INSERT IGNORE` leaves behind while asking to upgrade it to exclusive. Ordering cannot
  help — an inversion needs two or more resources to have an order at all — so with a single key the
  protection has no grip.

### Notes

Additive: no existing implementer changes, `instanceof AppendOnly` keeps its meaning, and a Record
that wants the weaker promise opts in by naming `Immutable` instead.

## [0.19.0] - 2026-08-23

**Three markers for what a table's shape does *not* say.** A `TableSchema` describes what exists,
which leaves the companion converger unable to answer three questions that no pair of schemas
contains: is this live object the same one under a new name, is it retired, or is it not ours at
all. All three additions are **inert in core** — collected onto `TableSchema`, never read by CRUD
and never emitted into DDL, in the same sense as `#[Column(renamedFrom:)]` before them.

### Added

- **`renamedFrom:` / `renamedSince:` on `#[Index]` and `#[UniqueKey]`**, collected as
  `TableSchema::$indexRenames`. Until now only a *column* could declare its former name. An index
  rename is the more urgent case in practice: it looks to a differ like an unrelated index appearing
  and another disappearing, and those two halves classify differently, so a converger applying only
  its safe half builds the new index and keeps the old one indefinitely — no error, double the write
  cost. Shape-matching recovers the ordinary case on its own; a declaration is what survives an index
  being renamed *and* reshaped in one release, where nothing relates the two.

  On a composite declared property-by-property the rename may be repeated on each member; agreeing
  repeats fold, disagreeing ones throw. `renamedSince` without `renamedFrom` throws — a version dates
  a rename, it does not declare one.

- **`#[Absent(index:, uniqueKey:, foreignKey:, check:, column:, since:)]`**, collected as
  `TableSchema::$absent` — a named object that must **not** exist. Each parameter takes one name or a
  list; the attribute is repeatable, so objects retired in different releases carry their own version.

  It states a fact about the present rather than recording an event, which is what makes it
  idempotent: on an install that never had the object there is nothing to do, so a schema carrying
  `#[Absent]` still converges to an empty plan. A "drop this" step cannot have that property without
  a ledger key to remember itself by.

  `since:` is **opaque** — stored, never compared. This library does not know whether a consumer
  ships semver, dates or plugin versions, and PHP's own `version_compare('1.04.0', '1.4.0')` answers
  *equal*, so comparing here would be a quiet wrong answer rather than a loud unsupported one. It is
  for the author, and for a pruning tool that knows the scheme.

- **`#[Unmanaged(index:, uniqueKey:, foreignKey:, check:, column:)]`**, collected as
  `TableSchema::$unmanaged` — a named object that exists on purpose, by another authority, and is
  never to be converged or dropped. The DBA's covering index is the case: it forbids nothing, so
  nothing distinguishes it from a leftover of our own except knowledge that no introspection can
  recover, and left undeclared it reads as drift on every check until the reader learns to skim the
  check. The companion's `PartiallyDeclared` answers the same question for a whole table and pays by
  going quiet about all of it; naming one object leaves the rest under the differ's eye.

- **`SchemaObjectKind`** — `index` / `unique_key` / `foreign_key` / `check` / `column` as a value,
  with `label()` for messages. Both markers group by it, so a name legitimately reused across kinds
  stays unambiguous.

- **`RenameDefinition`** and **`AbsentDefinition`** value objects, plus `renamedSince` on
  `ColumnDefinition` beside the existing `renamedFrom`.

### Notes

Declaring an object both present and absent, absent twice, or absent *and* unmanaged throws a
`SchemaException` at schema-build time — where it is written, rather than as a puzzling plan later.

Nothing here is required to keep working: every parameter is optional and trailing, every new
`TableSchema` property is additive.

## [0.18.0] - 2026-08-21

**`ReferenceReader` — "what points *at* this row?"** A Record declares the foreign keys it owns, so
the DDL producer could always say what a table points at. The inbound direction is in no Record at
all — it is spread across every other table in the schema — so it is read from the live catalogue.

### Added

- **`ReferenceReader::inboundForeignKeys($session, $table, ?$column)`** → `list<InboundReference>`:
  the child table, child column, constraint name, referenced column, and `ON DELETE` action of every
  foreign key pointing at a table (optionally at one of its columns). `InboundReference` is a
  read-model of its own rather than a `ForeignKeyDefinition`, which describes a constraint a Record
  *declares* and resolves its target lazily — this is the other direction, from a different source,
  and about child tables that may have no Record at all.

- **`ReferenceReader::referencedKeys($session, $table, $column, $keys)`** → the subset of `$keys`
  that some row somewhere references. **Bulk only, by design**: the set is answered in a `UNION` over
  the referring tables, and there is deliberately no single-key primitive, because a query per key is
  how a "which of these 500 can I remove" screen becomes a minute of database time. `array_diff()`
  gives the unreferenced complement. Empty `$keys`, or a table nothing references, returns `[]`
  without touching the database.

  It returns **the caller's own values, in the order given** — not the driver's rendering of them.
  That distinction is not cosmetic: mysqli hands back a signed `BIGINT` column as a numeric *string*
  whatever was bound, so returning what the database said would quietly break
  `in_array($key, $result, true)`, `array_flip()` and `array_intersect_key()` — each a natural thing
  to do with a key set, and each would then report a referenced row as free to delete.

  Large sets are **split across statements internally**. A UNION binds the key set once per referring
  column, so a call costs referrers × keys placeholders, and every supported engine caps that:
  MySQL and PostgreSQL speak a 16-bit parameter count, SQLite's `SQLITE_MAX_VARIABLE_NUMBER` defaults
  lower still. Past the cap a statement does not run slowly, it fails — so a caller asking about
  40 000 keys is using the method as intended and should not have to know.

- **`ReferenceReaders::for($dialect)` / `::forConnection($connection)`** — the resolver. Kept off
  `SqlDialect` deliberately: every method there builds a string and executes nothing, which is what
  makes a dialect testable without a database, and on SQLite this is not one statement's worth of
  string at all. An unrecognised dialect throws rather than guessing at a catalogue.

### What it is, and what it is not

**Reporting, not delete safety.** A key declared `ON DELETE RESTRICT` already makes the delete safe:
the engine refuses it, atomically, with no race. Asking first and deleting after is a check-then-act
with a gap in the middle. Ask in order to *tell someone* what is holding a row, or to count what is
unreferenced, before anything is attempted.

**Catalogue-only, permanently.** A referrer that stores a key without a foreign key — an id inside a
JSON document, a meta row, a table in another schema — is invisible here. That is a property of the
question rather than a gap in the answer.

**Memoized per instance**, keyed by table and column: an `information_schema` scan is slow on a
server with thousands of tables, which is ordinary shared hosting, and the answer changes only when
the schema does. Per instance rather than statically, so lifetime stays the caller's decision — hold
a reader for a request.

### Three engines, three different catalogues

- **MySQL / MariaDB** — `KEY_COLUMN_USAGE` joined to `REFERENTIAL_CONSTRAINTS` for the delete rule,
  filtered on `REFERENCED_TABLE_NAME`: the same rows the outbound question reads, from the other end.
  Scoped to `DATABASE()` on both sides, or a same-named table in another schema on the same server
  contributes rows that have nothing to do with this install.
- **PostgreSQL** — `pg_constraint`, not the standard views: `confrelid` *is* the referenced table, so
  inbound is a plain equality instead of a four-view join, and `constraint_column_usage` is
  permission-filtered in a way that can hide constraints from the very caller asking. `conkey` and
  `confkey` are unnested **together**, so a composite key's column pairs stay matched rather than
  becoming their cross product. `to_regclass()` resolves through `search_path`, which scopes the
  answer for free.
- **SQLite** — no constraint catalogue at all, and `PRAGMA foreign_key_list(t)` reports one table's
  *outbound* keys. The obvious consequence would be a pragma per table in a loop; it is avoidable,
  because every pragma is also a table-valued function, so `pragma_foreign_key_list(m.name)` joins
  against `sqlite_master` and answers the whole schema in one statement. SQLite also stores no
  queryable constraint *name* — the pragma reports an ordinal — so `$constraintName` there is
  `childTable.childColumn`, which is the identity that actually exists, rather than a fabricated
  match for whatever the DDL happened to call it. A constraint written `REFERENCES parent` with no
  target column reports `to` as null; the parent's primary key is resolved rather than passed on, so
  a caller filtering by column need not know that spelling exists.

## [0.17.1] - 2026-08-18

### Fixed

- **A `#[Check]` constraint name now includes the table, so the same rule on two tables does not
  collide.** MySQL scopes CHECK constraint names per *database*, and 0.17.0's name carried the table
  prefix and the expression but not the table — so two Records declaring the same rule, say
  `#[Check('qty_non_negative', 'qty >= 0')]` on an order line and on a purchase-order line, derived
  one name and the second `CREATE TABLE` failed with `ERROR 3822 Duplicate check constraint name`.
  That is the very collision the prefix digest exists to prevent, one scope in.

  The prefix digest becomes a **scope** digest over prefix *and* table, so it distinguishes both
  axes at the same six characters. Digested rather than spelled out, so the name stays within the
  64-character limit for any table name; the declared rule name, which is the half that says what
  was broken, stays legible in the middle either way.

  **This changes emitted constraint names**, for a feature published the same day. A database
  created with 0.17.0 carries the old names; `attrecord-migrations` will read them as undeclared and
  propose replacing them, which is correct and the intended repair.

## [0.17.0] - 2026-08-18

**`#[Check]` — table-level CHECK constraints.** A boolean expression every row must satisfy,
declared on the class, emitted into `CREATE TABLE` on all three dialects and available as a
fragment for `ALTER TABLE … ADD`.

The rules that motivate it are the ones a column cannot express: *only a unit may be tracked*,
*a batch must name its parent*. Both are conditional — a legality rule and a NOT NULL that applies
to one kind of row — and both are already enforced in the application that owns them. What the
constraint adds is the writes that never reach that application: a CLI, a neighbouring plugin,
someone at a SQL prompt.

**Contains a breaking change (`!`)** for external `SqlDialect` implementers — one new interface
method. None are known outside this repository.

### Added

- **`#[Check(name, expression)]`, class-level and repeatable.** The expression is passed to the
  engine **verbatim**: nothing here parses it, which is what makes each engine's full expression
  language available and equally leaves portability to the author — a MySQL-only function fails at
  `CREATE TABLE` on PostgreSQL, loudly, which is the right moment to find out.

  A CHECK is row-local by nature. It sees one row's columns, cannot query another table or row (no
  engine allows a subquery here), and is not evaluated against existing rows until something
  rewrites them. Rules spanning rows stay in the application, with the constraint carrying the
  single-row *projection* of the rule.

  Refused at schema-build time: a repeated name, an empty name or expression, and a name colliding
  with the `chk_<column>_enum` constraint that carries an enum column's members on PostgreSQL and
  SQLite — taking that name would replace the member list with a rule and drop the enum's
  enforcement on those two backends.

  **Enforcement is version-dependent in the direction that hurts**: MySQL enforces from 8.0.16 and
  **parses-then-ignores** the clause on 8.0.0–8.0.15, so the DDL succeeds and the guarantee is
  absent. MariaDB enforces from 10.2.1; PostgreSQL and SQLite always. A consumer that cannot pin its
  host's version should treat a CHECK as defence in depth, never as the only guard.

- **`SqlDialect::buildCheckLine(CheckDefinition): string`** — the same fragment `CREATE TABLE`
  embeds, exposed for `ALTER TABLE … ADD`, alongside `buildColumnLine()` and
  `buildForeignKeyLine()`. One rendering authority for both statements, forever.

  **Breaking for external `SqlDialect` implementers** (one new interface method) — none known;
  the three shipped dialects and the test double are updated.

- **`TableSchema::$checks`** — `array<string, CheckDefinition>` keyed by *emitted* constraint name,
  each definition also carrying the declared name and the expression as written.

### Constraint naming — two digests, two problems

The emitted name is `chk_{prefixDigest}_{declaredName}_{expressionDigest}`.

The **prefix digest** is 0.16.0's foreign-key story repeated: MySQL scopes CHECK constraint names
**per database** — verified, `ERROR 3822 Duplicate check constraint name` — so two installs sharing
one database would collide on an identical declaration. Same mechanism, same six hex characters,
omitted entirely when there is no prefix. MariaDB, PostgreSQL and SQLite scope per table and would
not have needed it.

The **expression digest** has no foreign-key equivalent, and it is the more interesting half. No
engine gives the expression back the way it was written: MySQL re-prints it with charset introducers
and brackets of its own (`((\`kind\` = _latin1'unit') or …)`), PostgreSQL adds `::text` casts. So
schema tooling comparing a live expression to a declared one cannot distinguish *the author changed
the rule* from *the engine spells it differently* — and the fail-safe reading of that ambiguity,
assume the engine, is exactly the one that silently withholds a corrected rule from every database
that already has the old one. That failure mode is not hypothetical; it is what generated-column
expressions did until `attrecord-migrations` 0.5.2.

Digesting the expression into the name removes the comparison from the problem. An edited expression
**is** a differently-named constraint, so name-only convergence adds the new one and drops its
predecessor, with no expression comparison anywhere. Whitespace is normalized before digesting, so
re-indenting an expression is not a schema change. Long declared names fold to stay within the
64-character identifier limit, keeping both digests.

## [0.16.0] - 2026-08-08

**Several prefixed installs may now share one database, on MySQL and MariaDB.** Two WordPress sites
at `wp_` and `blog_`, or a platform cutover running two hosts against one database during the
transition — configurations the table-prefix feature has always implied and which silently did not
work, because foreign-key constraint names dropped the prefix and InnoDB scopes those names per
*database*, not per table. The second install's `CREATE TABLE` failed with errno 121. That is the
headline here; the rest of the entry is how the name stays unique without overflowing the
64-character identifier limit.

**Not on PostgreSQL**, and no constraint-naming change can fix that: index and unique-key names are
user-declared and live in the schema-wide relation namespace, so a second install collides on
`relation "uniq_sku" already exists` before any constraint name is reached. Use a schema per install
there — it isolates everything rather than just names. Verified scoping table in
[ddl-generation.md](docs/ddl-generation.md#fk-constraint-naming--and-why-several-installs-may-share-one-database).

Alongside it, a feature about the same underlying theme — values a database round-trips differently
than you wrote them — this time JSON object keys, which only half the supported engines preserve.

**Contains a breaking change (`!`)** — existing databases carry the old foreign-key constraint
names. Leaving them is safe; the reasoning is under the entry.

### Changed

- **! Foreign-key constraint names now carry a digest of the table prefix.** Previously the prefix
  was *stripped* from the name, which made two installs sharing one database collide: InnoDB scopes
  constraint names **per database, not per table**, so `wp_invflux_subject_identifiers` and
  `ps_invflux_subject_identifiers` both wanted `fk_invflux_subject_identifiers_subject_id` and the
  second `CREATE TABLE` died with errno 121, *"duplicate key on write or update"*.

  Two configurations hit it: a PrestaShop→WooCommerce cutover running both hosts against one
  database, and two WordPress sites at `wp_` and `blog_` on shared hosting. WordPress multisite
  escaped by luck — `wp_2_` left `2_` behind after stripping — so it would not show up in multisite
  testing.

  ```
  before   fk_invflux_subject_identifiers_subject_id          (identical for every prefix)
  after    fk_ec2dc5_invflux_subject_identifiers_subject_id   (wp_)
           fk_2f9391_invflux_subject_identifiers_subject_id   (ps_)
  ```

  The digest is the first 6 hex of `sha256(prefix)` — collision avoidance between installs on one
  machine, not a cryptographic claim. It is **fixed-width on purpose**: simply *not* stripping would
  have made the name grow with the prefix and overflow the 64-character identifier limit for a long
  or hardened prefix. An unprefixed install gets no digest and keeps a fully readable
  `fk_<table>_<column>`.

  The prefix is now taken from `Record::tablePrefix()` and removed exactly, rather than guessed with
  a `/^[a-z0-9]+_/` regex — that guess was the defect, and it also mangled unprefixed tables
  (`attrecord_ddl_orders` → `fk_ddl_orders_…`, eating a real part of the name).

  **Both naming paths are covered** — `#[Relation]`-derived keys *and* class-level `#[ForeignKey]`
  (constraint-only) keys. They are named at two separate sites, and the first pass of this fix
  converted only one, leaving every constraint-only FK still colliding. Nothing caught it because no
  test exercised that path with a prefix set; one does now.

  **Long names are folded rather than truncated blindly.** `fk_ + digest + table + column` still
  overflows on real schemas — InvFlux's
  `invflux_subject_stock_management_events.reconciliation_run_id` reaches 71 — so past the limit the
  *column* becomes a 10-hex digest and the table name is kept, that being the more useful half in an
  error message. The result is deterministic and provably ≤ 64 for any input.

  **Why this is marked breaking, and what converging an existing database does.** Existing databases
  carry the old constraint names, so a converged install sees FK-name drift. Fresh installs are
  unaffected — declared and live names agree, and the golden invariant holds.

  **Pair this with `attrecord-migrations` ^0.5.** That release recognises a renamed constraint by
  *shape* and emits it as a single atomic `rename_foreign_key` change, so the drift converges
  cleanly: nothing is touched at the default `Safe` ceiling on MySQL/MariaDB, one `Destructive` run
  completes it and re-plans empty, and PostgreSQL applies it at the default ceiling via
  `RENAME CONSTRAINT`. Verified against MariaDB and PostgreSQL.

  On **`attrecord-migrations` ^0.4 or earlier** the rename is planned as two independent changes —
  `add_foreign_key` (`Safe`) and `drop_foreign_key` (`Destructive`), MySQL having no
  `RENAME CONSTRAINT` — so a default-ceiling run applies the add and skips the drop, leaving the
  column carrying **both** constraints plus a redundant backing index, and a plan that never
  re-plans empty. Upgrade the companion, or run one `Destructive` convergence, or rebuild.

  There is no pressure to converge at all: the collision this fixes can only happen at
  `CREATE TABLE`, so a database that already holds an install has by definition not collided.

### Added

- **`#[JsonCaster(sortKeys: true)]` — canonical object key order on the backends that don't
  normalize.** Opt-in, off by default, applied on write.

  `ColumnType::Json` maps to engine types that disagree about whether an object's key order
  survives a round trip: MySQL (binary `JSON`) and PostgreSQL (`JSONB`) normalize it, MariaDB
  (`LONGTEXT`) and SQLite (`TEXT`) store the bytes verbatim. MySQL and PG also *compare* JSON
  semantically, so `GROUP BY` / `DISTINCT` / a unique index over such a column already behaves
  correctly there. **On MariaDB and SQLite it does not** — the same logical payload written with
  keys in two orders is two different strings, hence two groups. That is what this fixes.

  ```php
  #[Column(ColumnType::Json)]
  #[JsonCaster(sortKeys: true)]
  public array $payload = [];
  ```

  The ordering is **key length ascending, then bytewise** — the rule the normalizing engines
  apply internally, so a MariaDB row now matches what MySQL/PG would have stored. Deliberately
  **not** `ksort()`: lexicographic order would make MariaDB disagree with the very engines it is
  imitating. Verified against PostgreSQL 16, whose `jsonb_object_keys` returns `c, aa, ab, bb,
  dddd` for `{"bb":1,"aa":2,"c":3,"dddd":4,"ab":5}` — exactly what the caster now emits.

  Applied in `toDb()` only: grouping and hashing act on stored bytes, and the read side cannot
  repair bytes the server already holds. Applied on every dialect, including the ones that would
  have normalized anyway — the result is identical, and a caster whose output varied with the
  ambient dialect would stop being the pure, stateless mapping the rest of the contract assumes
  (`ColumnCaster::toDb()` receives no dialect, and most of its 27 call sites have none to give).

  Lists are recursed into but never reordered; `stdClass` stays `stdClass`, so an empty object
  keeps encoding as `{}` instead of collapsing to `[]`.

  **Not retroactive** — rows written before it was enabled keep their original order and go on
  forming their own groups until rewritten; enabling it on live data implies a rewrite migration.
  And it is **not "canonical JSON"**: key order is one input to byte-equality alongside encode
  flags, float formatting, unicode escaping and duplicate keys. The narrow name is deliberate.

## [0.15.0] - 2026-08-06

One feature, backward compatible — the `default:` parameter type is widened, not changed. It reads
better, and on PHP 8.1 it is the only form that works at all.

### Added

- **`#[Column(default: …)]` accepts a backed enum case.** `default: Status::Active` now works
  alongside `default: 'active'`. The case is unwrapped to its backing value at the single point
  where the attribute becomes a `ColumnDefinition`, so `ColumnDefinition`, every dialect and the DDL
  producer keep dealing in scalars only — the emitted SQL is byte-identical to the literal form.

  ```php
  #[Column(ColumnType::Enum, enumValues: ['draft', 'active'], default: Status::Active)]
  public string $status = 'active';
  ```

  Two reasons, and the second is the urgent one.

  It reads better: the attribute names the vocabulary that owns the value instead of restating it,
  so a renumbered case cannot leave a stale default behind.

  More importantly, **it is the only form available below PHP 8.2.** The natural workaround,
  `default: Status::Active->value`, is a property fetch, and property fetches are not valid constant
  expressions before 8.2. Written in an attribute it does not degrade gracefully: the whole class
  becomes unparseable and the process dies with *"Constant expression contains invalid operations"*
  the moment it autoloads. Because the failure is confined to 8.1, a package declaring `php ^8.1`
  can ship that false claim for months while every developer machine runs 8.3 — which is exactly
  how a downstream package found it.

## [0.14.1] - 2026-08-03

One fix. A write path that quietly skipped the auto-managed timestamps, which on a `NOT NULL`
timestamp column is not a wrong value but a failed write.

### Fixed

- **`Record::upsertByUniqueKey()` now honours `#[CreatedAt]` / `#[UpdatedAt]`.** It built its INSERT
  parameters straight off the properties without ever stamping the auto-managed timestamps — the one
  write path that skipped them, where `save()` and `RecordSet::upsertAll()` both call
  `applyAutoTimestamps()`. Because attrecord writes *every* non-generated column, an unstamped
  property bound an explicit `NULL`, and an explicit `NULL` defeats a `DEFAULT CURRENT_TIMESTAMP`
  column default. On a `NOT NULL` timestamp column that is not a wrong value but a hard write
  failure, so the first upsert of any new key threw.

  Both variants are covered, each as precisely as it can be:

  - The **atomic** path (`INSERT … ON DUPLICATE KEY UPDATE` / `ON CONFLICT DO UPDATE`) cannot know
    which branch the database will take. `#[UpdatedAt]` is stamped and mirrored into the conflict
    SET — unless the caller drives that column themselves, matching how `updateWhere()` fills only
    a gap — so the row gets a fresh value either way. `#[CreatedAt]` is stamped **only when the
    property is null**, so a value the caller supplied (importing historical rows) survives; it is
    never added to the SET, so a conflicting write leaves the stored one alone.
  - The **burn-free** path (`preserveAutoIncrement: true`) resolves the row first and so knows its
    branch exactly: `#[CreatedAt]` and `#[UpdatedAt]` on the INSERT, `#[UpdatedAt]` alone on the
    UPDATE, with `#[CreatedAt]` left untouched on the row *and* on the object.

  A blind upsert bumps `#[UpdatedAt]` unconditionally: with no loaded row to diff against there is
  no way to tell a no-op update from a real one, which is already how the set-based UPDATE paths
  behave. `RecordSet::upsertAllByUniqueKey()` was never affected — it resolves PKs and delegates to
  `upsertAll()`, which stamps correctly.

## [0.14.0] - 2026-07-29

One feature, shipped narrow on purpose. A table keyed on two columns could not be declared at all,
so its DDL had to be hand-written — and hand-written DDL is invisible to schema-evolution tooling,
which compares a live database against *declared* schemas. Such tables sat outside the managed set
and drifted unobserved. They can now be described, and only described: every CRUD path refuses
them, because half-supporting a composite key is worse than not supporting one.

### Added

- **`#[PrimaryKey(columns: [...])]` — composite primary keys, DDL-only.** A table keyed
  `(subject_id, slot_id)` could not be declared at all: `#[Table(primaryKey:)]` takes one column
  name. Every junction table, and every "one row per (a, b)" state table, was therefore outside
  what a Record could describe — so its DDL had to be hand-written, and hand-written DDL is
  invisible to `attrecord-migrations`, which compares the live database against *declared*
  schemas. Such a table silently sat outside the managed set and drifted unobserved.

  ```php
  #[Table(name: 'inventory_state')]
  #[PrimaryKey(columns: ['subject_id', 'slot_id'])]
  final class InventoryStateRecord extends Record { ... }
  ```

  **DDL-only, and enforced rather than merely documented.** `save()`, `delete()`,
  `upsertByUniqueKey()`, the `RecordSet` bulk writers, relation loading and `LockSet::acquire()`
  all throw on such a Record, naming the operation and the key. Half-support would be worse than
  none: `$pk` holds only the first member, so a keyed upsert would target the wrong row and
  `LockSet`'s ascending-PK ordering would be neither total nor the ordering the table's other
  access paths use — and two orderings of one table is precisely the deadlock `LockSet` exists to
  prevent. Reads are *not* blocked, a `WHERE`-based `SELECT` needing no primary key.

  Making the whole runtime composite-key-aware is a much larger change (`find()`, the relation
  loader, the keyed upsert, lock ordering); this is the contained version that solves the actual
  consumer need — describing the table so tooling can see it — without pretending to the rest.

  Validation refuses what would be silently wrong: fewer than two columns (that is
  `#[Table(primaryKey:)]` spelled longer), a repeated member, a member that is not a declared
  column, an auto-increment member (no engine allows one in a composite key), and declaring both
  PK forms at once (a contradiction, not an override).

  `TableSchema::pkColumns()` returns the whole key on any schema — one entry for an ordinary
  table — and is what the three dialects now emit from.

### Fixed

- **Doc references in shipped source no longer dangle.** Five `@see docs/…` comments used paths
  relative to a `docs/` directory that is `export-ignore`d, so inside a consumer's `vendor/` they
  pointed at nothing. They are absolute GitHub URLs now, matching what `attrecord-migrations`
  already did.


## [0.13.0] - 2026-07-29

Four places where the code and its own contract disagreed, three of them found by consumers rather
than by the test suite. `set()` documented that it ignored unknown keys and instead created dynamic
properties; `LockSet::acquire()` asked for a session and then reached past it to a global for the
dialect it actually needed; `$ignoreColumns` could not express the one case a caller had; and the
enum CHECK constraint stated its members in a form nothing could read back. Each fix makes the
declared surface and the behaviour agree, and the first two are **breaking** — pre-1.0, marked, and
mechanical to migrate.

### Changed

- **`Record::set()` now throws on a key that is not a column property** — *breaking*. The docblock
  said unknown keys were silently ignored; the loop assigned them regardless. `Record` declares no
  `__set` and no `#[AllowDynamicProperties]`, so a typo'd key created a **dynamic property**: the
  write appeared to succeed, the value was retrievable, and no column ever read it — the exact
  failure the contract existed to prevent. It was also an upgrade blocker, dynamic property
  creation being deprecated on PHP 8.2 and an `Error` on PHP 9, so every caller passing a superset
  array (a request payload, a CSV row, a fixture with extra keys) was carrying one.

  The exception names the key, the class and the known properties. Keys are *property* names, which
  differ from column names wherever a column declares a `name:` override, so the check runs against
  the new memoized `TableSchema::columnProperties()` rather than the column map. `newWith()`
  delegates to `set()` and inherits the behaviour.

  Filtering to declared properties — making the code match the old docblock — was the alternative,
  and was rejected: silently dropping a typo'd key is strictly worse than rejecting it. Callers
  that deliberately pass a superset must now filter at the call site.

- **`LockSet::acquire()` takes a `Connection`, not a `DbSession`** — *breaking*. It does not merely
  execute SQL, it **generates** it: quoting the table and PK, and asking whether the backend has a
  `FOR UPDATE` clause at all. A `DbSession` can answer neither; a `Connection` is exactly a session
  plus the dialect that can. The old signature therefore could not be satisfied by its own
  parameter, and closed the gap by reading `$class::connection()->dialect` — so a caller that
  passed a session *without* also having configured a global connection got
  `No Connection configured`, and a caller whose global pointed at a different backend than the
  session got SQL quoted for the wrong one.

  Fixing this by taking the dialect from the session was considered and rejected: a session is a
  statement executor, and decorators like `RetryingDbSession` have no dialect of their own to give.
  Adding an optional `?SqlDialect` argument was too — it makes callers pass two objects that are
  only meaningful together, which is what `Connection` already is.

  Migration is mechanical, and most call sites hold a `Connection` already and were reaching into
  `->session` to call this:

  ```diff
  - LockSet::acquire($connection->session, [Foo::class => $ids], $tx);
  + LockSet::acquire($connection, [Foo::class => $ids], $tx);
  ```

  Note that `usingSession()` borrows the ambient dialect the same way, which is now documented on
  the method as a deliberate limitation rather than left as an implementation detail — prefer
  `usingConnection()` wherever the dialect matters.

  Reported against 0.12.0 by a consumer whose lock-ordering unit tests pass a fake session and
  deliberately configure no global connection. Regression from `c3bb1c5` / `ca11f67`: before
  `FOR UPDATE` was gated behind the dialect, the SQL was hard-coded MySQL and no dialect was needed.

- **The enum CHECK constraint is now named** `chk_<column>_enum` on PostgreSQL and SQLite, which
  emit an enum as `TEXT` plus a CHECK rather than a native type. It was anonymous, which made the
  member list **write-only**: PostgreSQL rewrites the body (`col IN ('a','b')` comes back as
  `col = ANY (ARRAY['a'::text, 'b'::text])`) but never the name, so with no name there was no
  stable handle on which constraint carried the members — and schema tooling could not read them
  back to notice that a PHP enum had gained a case the database still rejects.

  Column-scoped rather than table-scoped because CHECK constraint names are unique per *table* on
  both engines (unlike index-backed UNIQUE constraints, which are schema-scoped) — verified against
  PostgreSQL 16. That is what lets `buildColumnLine()`, which never sees a table name, emit it.
  Exposed as `ColumnDefinition::enumCheckConstraintName()` so consumers share one definition of the
  convention instead of hard-coding it.

  Affects emitted DDL on those two dialects only; MySQL-family is untouched, its members living in
  the column type. `attrecord-migrations` >= 0.3 uses this to close the corresponding blind spot.

### Added

- **`$ignoreColumns` can drop a column from the UPDATE only**, on `save()`, `upsertAll()` and its
  chunked and lockless paths. It used to act symmetrically — out of the INSERT (letting the DB
  default fire) *and* out of the UPDATE `SET`. The asymmetric case had no expression at all: write
  a value on insert, then never overwrite it. A flat list cannot say it, because dropping the
  column from the insert means a new row never receives the value; dirty tracking cannot either,
  since such a column is legitimately dirty from having just been computed.

  ```php
  ignoreColumns: ['status']                     // both phases — unchanged
  ignoreColumns: ['update' => ['parent_id']]    // inserted once, then protected
  ```

  The two shapes are told apart by key type (a list has integer keys), so a column literally named
  `update` is never ambiguous. `save()` needs no phase resolution beyond picking the set — one save
  is an insert or an update, never both.

  There is deliberately **no `insert` phase**, for a structural reason rather than a scope cut: in
  the deadlock-safe keyed upsert the UPDATE step reads each value from the row the INSERT step
  wrote, so a column absent from the insert cannot be an update target. The sets can diverge in one
  direction only, and an `insert` key would therefore mean different things per strategy. A flat
  list already covers "drop it from both".

  An include-list (name the columns to write) was considered and rejected: an INSERT must emit a
  complete row, so naming a subset yields not a partial write but a row carrying PHP property
  defaults in every unnamed column. On the update side it is largely redundant — dirty tracking
  already scopes the `SET`.

- **`Record::clearConnections()`** — forget the default and all per-class connections. Test
  support: asserting that a component works on the connection it was *given* is an assertion only a
  suite with no global connection can make, since otherwise the global quietly satisfies an
  accidental `connection()` call and the test passes while the coupling survives. Does not touch a
  `usingConnection()` scope, which belongs to the block that opened it.

## [0.12.0] - 2026-07-27

Two seams for schema-evolution tooling, both driven by a real consumer
([attrecord-migrations](https://github.com/Nandan108/attrecord-migrations) converging InvFlux's
schema): describing a table whose shape is only known at runtime, and creating one whose foreign
keys form a cycle.

### Added

- **`TableSchema::extendedWith(columns:, indexes:, uniqueKeys:)`** — derive a schema carrying extra
  columns a Record class cannot declare, because the set is only known at runtime (a registry with
  a column per registered dimension, a plugin's extension columns). Derivation, not construction
  from scratch: the Record stays the single source of truth for everything static, the result keeps
  the class's reflection data, and nothing downstream has to cope with a class-less `TableSchema`.
  Adding a name the class already declares throws rather than silently winning or losing. Lets
  schema tooling *see* columns that previously existed only as a hand-written `ALTER` run at boot.
- **`buildCreateTable(…, array $omitForeignKeys = [])`** — emit a `CREATE TABLE` with named FK
  constraints left out of the FK block, so a **circular** reference can be resolved: create one of
  the tables without the offending constraint, then add it with
  `ALTER TABLE … ADD {buildForeignKeyLine($fk)}` once both exist. No creation order satisfies a
  loop while every FK is inline, and this is the seam that lets evolution tooling break one
  deliberately rather than fail. A name matching no constraint is ignored, so callers can pass a
  set computed across the whole model instead of per table.
  **Breaking for external `SqlDialect` implementers** (interface signature change) — none known;
  the shipped dialects and the test double are updated.

## [0.11.0] - 2026-07-27

### Added

- **Schema-evolution seams for the `attrecord-migrations` companion** (design:
  [docs/arch-migrations.md](docs/arch-migrations.md) §8.1):
  - `SqlDialect::buildColumnLine(ColumnDefinition): string`,
    `SqlDialect::buildForeignKeyLine(ForeignKeyDefinition): string` and
    `SqlDialect::renderColumnType(ColumnDefinition): string` are now part of the dialect
    interface (previously private inside each dialect). They render the exact DDL fragments CREATE
    embeds — the full column line, the FK constraint line, and the bare type token (which
    PostgreSQL's `ALTER TABLE … ALTER COLUMN … TYPE <type>` needs alone) — so evolution tooling
    composes ALTER statements from the same rendering authority. On SQLite, `buildColumnLine()`
    always renders the non-PK form (the inline `INTEGER PRIMARY KEY AUTOINCREMENT` alias is a
    CREATE-TABLE-only concern).
    **Breaking for external `SqlDialect` implementers** (three new interface methods) — none known;
    the shipped dialects and test doubles are updated.
  - `#[Column(renamedFrom: 'old_name')]` — inert `?string` carried through to
    `ColumnDefinition::$renamedFrom`. Declares a column rename for the migrations differ (emitted as
    data-preserving `RENAME COLUMN` instead of destructive drop+add); never read by core CRUD or the
    DDL producer.

## [0.10.0] - 2026-07-25

### Added

- **Flag-set casters — a set of enum members in one column.** Two new `#[Cast]`-family attributes map
  a PHP `list<E>` (a set of flags) to/from a single column:
  - **`#[BitmaskCaster(EnumClass::class)]` (portable).** Stores the set as an **integer bitmask** on a
    plain `Int*` column — works on MySQL/MariaDB, PostgreSQL and SQLite. The enum must be int-backed
    with distinct positive **power-of-two** case values (one bit each), validated at schema-build.
    `toDb` OR-s the members, so the stored value is canonical (order- and duplicate-independent) and
    dirty tracking is stable for free; `fromDb` decomposes in declaration order and ignores stale bits.
    Empty set = `0`; a nullable column separates "unset" (`NULL`) from "empty set". Membership is a
    portable bitwise predicate (`WHERE (col & 4) = 4`).
  - **`#[SetCaster(EnumClass::class)]` (MySQL-only).** The self-documenting counterpart: stores the set
    in a native `ColumnType::Set` (`SET('a','b',…)`) column — members visible by name, queryable with
    `FIND_IN_SET`. MySQL-family by construction (the `Set` column type already throws on
    PostgreSQL/SQLite). The enum must be string-backed; on a `Set` column **omit `enumValues:`** — the
    `SET(...)` member list is derived from the enum's cases (mirroring `EnumCaster` on an `Enum`
    column). Canonical declaration-order join/split; empty set = `''`.

  Both share one PHP-side shape (a set of enum members); pick the storage: portable integer bitmask, or
  self-documenting MySQL `SET`. Docs: [README](README.md#column-casting),
  [docs/column-casting.md](docs/column-casting.md).

## [0.9.2] - 2026-07-24

### Fixed

- **PostgreSQL: `stored()` is now table-qualified.** A bare column in an `upsertByUniqueKey()` SET
  expression (`Record::stored()` / `UpsertColumn->stored`) was ambiguous inside PostgreSQL's
  `ON CONFLICT DO UPDATE SET` (target table vs `EXCLUDED`, SQLSTATE 42702). It now renders
  `table.col`, valid on all three engines. (New in 0.9.0, PG-only, never caught locally because PG
  was down.)
- **PostgreSQL: `upsertAll(strategy: Lockless)` rejects PK-null records** with a clear
  `AttrecordException`. Lockless coalesces on the PK, and an explicit `NULL` auto-increment PK is
  accepted by MySQL but rejected by PostgreSQL/SQLite (the sequence default fires only when the column
  is omitted, and one uniform-column statement can't omit it per-row). Carry the PK, or use the
  default `Locked` strategy / `insertAll()` for new rows. (New in 0.9.0.)
- **Read-back left records falsely dirty on PostgreSQL (regression since 0.7.0).**
  `hydrateFromRow()` / `patchColumnsFromRow()` snapshotted plain columns as the raw DB string, while
  `dirtyFields()` / `refreshSnapshot()` compare the canonical `toSnapshotString()`. For a `DateTime`,
  PG's raw `timestamp` string diverges from the canonical form, so an auto read-back left the record
  `isDirty()` — and that falsely-dirty timestamp then tripped a `text`-vs-`timestamp` datatype error
  in the keyed 3-step upsert's derived table. All snapshot writers now use `toSnapshotString()`, so a
  loaded/read-back row is byte-identical to the dirty-check. This fixes the entire block of PostgreSQL
  CI failures red since v0.7.0.

## [0.9.1] - 2026-07-24

### Changed

- **Renamed `UpsertStrategy::Native` → `UpsertStrategy::Lockless`.** "Native" begged the question
  "native to what?"; `Lockless` names the property the caller actually reasons about — it takes **no**
  `SELECT … FOR UPDATE` row locks, and so hands the caller the concurrency the default `Locked`
  strategy otherwise handles. Behaviour is unchanged. **Breaking** for the (one-day-old) `Native`
  case: replace `UpsertStrategy::Native` with `UpsertStrategy::Lockless` in `upsertAll(strategy:)`.

## [0.9.0] - 2026-07-24 — Single-table write gaps & scoped connection binding

### Added

- **Expression / `RawSql` SET in `upsertByUniqueKey()`.** `$updateColumns` now accepts, alongside the
  plain `list<string>` (each column set to the incoming value), a `column => RawSql` map for a
  per-column SET **expression** — the two forms may be mixed. Inside an expression, reference the
  incoming and stored row values portably with the new static helpers **`Record::incoming('col')`**
  (renders `VALUES(\`col\`)` on MySQL/MariaDB, `EXCLUDED."col"` on PostgreSQL/SQLite) and
  **`Record::stored('col')`** (the quoted column); bind literal values via the `RawSql`'s `?` params,
  which splice in after the INSERT `VALUES` params in map-iteration order. This makes conditional
  upserts — e.g. `name = CASE WHEN <incoming> <> '' THEN <incoming> ELSE <stored> END`, or a
  `CURRENT_TIMESTAMP` refresh — expressible in one native statement, closing the previous
  "`SET` is limited to `col = VALUES(col)`" gap. A string-keyed value must be a `RawSql` (a bare
  string is rejected); unknown columns throw `SchemaException`; expression SET is unsupported with
  `preserveAutoIncrement: true` (its plain-UPDATE path has no incoming row). New dialect method
  `SqlDialect::incomingRef()`; the legacy `list<string>` form is unchanged. `Record::upsertCol($col)`
  returns an `UpsertColumn` handle (`->name` / `->incoming` / `->stored`) whose `->setRaw($sql, $params)`
  yields a spreadable `[name => RawSql]` fragment — so a conditional expression can be written by
  interpolation and splatted in with `...$col->setRaw(…)`, naming the column once.
- **Insert-or-ignore (`OnConflict::Ignore`).** New `OnConflict` enum threaded through
  `RecordSet::insertAll(…, OnConflict $onConflict = OnConflict::Fail)` and the single-row
  `Record::save(…, OnConflict $onConflict = OnConflict::Fail)`. Under `Ignore` a row that would
  collide on a primary or unique key is **skipped** while the rest insert, instead of raising a
  `RecordSaveException`. Only key conflicts are absorbed — a NOT-NULL / CHECK / truncation error
  still surfaces — because attrecord emits `ON DUPLICATE KEY UPDATE <col> = <col>` (MySQL/MariaDB)
  or `ON CONFLICT DO NOTHING` (PostgreSQL/SQLite), **never** the blunt `INSERT IGNORE` /
  `INSERT OR IGNORE`. A skipped row gets no DB-generated id, so on an auto-increment table the PK is
  not back-filled under `Ignore` (a mixed insert/skip batch can't be aligned); `SaveResult::$inserted`
  counts only the rows really inserted, and a skipped `save()` leaves the record unsaved
  (`->_saved === false`), still new, with no PK. Intended for idempotent seeds and fire-and-forget
  batches. New dialect method `SqlDialect::insertIgnoreClause()`; `buildBulkInsert()` gains an
  `bool $ignore` flag; `buildInsertAllSql()` gains an `OnConflict` argument. The default
  (`OnConflict::Fail`) preserves prior behaviour exactly.
- **Native single-statement bulk upsert (`UpsertStrategy::Native`).** New `UpsertStrategy` enum
  (`Locked` | `Native`) on `RecordSet::upsertAll(…, UpsertStrategy $strategy = UpsertStrategy::Locked)`.
  `Native` emits **one** `INSERT … VALUES (…),(…) ON DUPLICATE KEY UPDATE …` (MySQL/MariaDB) /
  `… ON CONFLICT (pk) DO UPDATE SET …` (PostgreSQL/SQLite) — no `SELECT … FOR UPDATE`. It is the
  single-statement counterpart of the deadlock-safe 3-step `Locked` default, for a PK-keyed
  coalescing queue/outbox — especially one written *inside* an already-locked projection
  transaction, where the extra locks are undesirable. **Opt-in by design** (the tradeoff is a
  library-owner judgment call): under `Native` the caller owns the concurrency `Locked` handles,
  the conflict target is the **PK**, the SET is **uniform** (every row writes its incoming value to
  each dirty column — no per-row masking, so for homogeneous batches), ids are **not** back-filled,
  and `SaveResult::$inserted` carries the raw driver affected-row count (`$updated` = 0, no split).
  An empty update set degrades to insert-or-ignore. New dialect method
  `SqlDialect::buildBulkUpsertSql()`, which composes with the expression/`RawSql` SET convention.
  The default (`Locked`) preserves prior behaviour exactly.
- **Scoped per-operation connection/session binding.** New static `Record::usingConnection(Connection
  $connection, callable $fn)` and `Record::usingSession(DbSession $session, callable $fn)` run every
  Record/RecordSet operation inside the closure against an explicitly supplied connection/session,
  then restore the previous binding (even on throw; nesting restores to the enclosing scope, not the
  global default). The scoped binding wins over both a per-class and the default connection. This lets
  a caller run a unit of work against a **specific** session rather than the ambient global one — e.g.
  a projection participant handed an engine-scoped session that must carry the write, or a store
  keeping its attrecord ops on the exact injected session its raw-SQL siblings use (which also makes
  the write observable in a unit test with no global-state juggling). `usingSession()` binds only the
  session and carries the current dialect over (same-engine alternate session — the common case).

## [0.8.0] - 2026-07-22 — Optimistic locking

### Added

- **`#[Version]` — optimistic locking.** Marks an integer column as the record's version, so a
  concurrent write is **detected** rather than silently lost. attrecord seeds it to `1` on INSERT;
  every single-record `save()` UPDATE then emits `SET … <ver> = <ver> + 1 … WHERE pk = ? AND
  <ver> = ?` against the value the record was loaded with, and raises the new
  **`OptimisticLockException`** (carrying `recordClass`, `id`, `expectedVersion`) when no row matches
  — because another writer moved the row on, or deleted it. On success the in-memory value is bumped
  to match. At most one per Record; must be an integer column and must not be generated.

  This covers the conflicts `SELECT … FOR UPDATE` cannot: a pessimistic lock only holds *within one
  transaction*, so it does nothing when the read and the write happen in **different requests** (load
  a form, submit it minutes later). Detection is free on both write paths — affected-rows on MySQL,
  and "no row returned" on the PostgreSQL/SQLite `RETURNING` path added in 0.7.0. And because the
  UPDATE always increments the version, a matched row always genuinely changes, so MySQL's
  changed-rows (rather than matched-rows) reporting cannot masquerade as a false conflict.

- **Version handling on the bulk paths.** `insertAll()` and `upsertAll()` seed the version on new
  records. The set-based updates — `updateWhere()` / `updateByWhere()` / `updateByUniqueKey()` —
  **bump** it (alongside the existing `#[UpdatedAt]` injection), unless the caller sets the column
  explicitly. They cannot *guard*, since they match rows by predicate rather than from loaded state
  and so have no per-row expected value; but bumping is essential — leaving the version untouched
  would let a stale holder's guarded write match afterwards and clobber the update.

  **Not yet covered:** the keyed **bulk upsert** (`upsertAll()`'s CASE-UPDATE, and therefore
  `upsertAllByUniqueKey()` and the chunked path) neither guards nor bumps. Doing so needs a per-row
  `(pk, version)` row-constructor predicate plus a way to report *which* rows lost, and is deferred to
  a follow-up. Use `save()` where the guard matters. (Doctrine's optimistic locking is likewise
  per-entity only.)

## [0.7.0] - 2026-07-21 — Selective write read-back

### Added

- **`ignoreColumns` on the write paths** — a **subtractive** column-name denylist: the listed
  columns are dropped from the generated statement. On **INSERT** their DB default fires — this is
  the only way to reach a **nullable** column's default (a nullable column is otherwise always
  written as its `null`). On **UPDATE** they stay out of the `SET`, so a column can be preserved or
  an `#[UpdatedAt]` bump skipped. `null` / `[]` ignore nothing (unchanged behavior); an unknown
  column name throws `SchemaException`. Added to:
  - `Record::save(bool $force = false, ?array $ignoreColumns = null)`
  - `RecordSet::insertAll(?array $ignoreColumns = null)` — dropped from the bulk INSERT column list.
  - `RecordSet::upsertAll(..., ?array $ignoreColumns = null)` — dropped from both the plain-INSERT
    branch and the keyed-upsert membership / `SET` (the introspection helpers
    `buildInsertAllSql()` / `buildUpsertAllSql()` take it too).

  The single/bulk **unique-key** upsert paths (`upsertByUniqueKey()` / `upsertAllByUniqueKey()`) are
  unchanged.
- **`readBack` on the write paths** — `save(..., bool|list<string>|null $readBack = null)`,
  `insertAll(..., $readBack)`, `upsertAll(..., $readBack)`. After the write, re-read column(s) and
  re-hydrate the record(s) so values the write omitted — an ignored column whose DB default fired, or
  a generated column — reflect their stored form and the record reads back **clean** (fixes both
  properties and the dirty-snapshot). Without it, dropping a defaulted column leaves the record
  marked clean while its in-memory value diverges from the DB, so a later plain `save()` could
  clobber the default. Forms: **`true`** reloads the whole row (via `hydrateFromRow()`, fires
  `afterLoad()`); **`false`** never; a **`list<string>`** reads back exactly those columns — a
  targeted patch (no `afterLoad`; unknown name throws `SchemaException`), for naming a
  trigger-populated column auto can't infer; **`null` = auto** reads back every column attrecord's
  own write left diverged — on INSERT each omitted default-bearing column whose DB default fired (an
  ignored one, or a NOT-NULL null-with-default dropped by the insert rule), and on any write the
  **generated** columns a written column feeds into (found by scanning each generated column's
  expression for the column names it references, transitively) — and **nothing** when nothing
  diverged, so it costs nothing on that path. This closes the divergence the NOT-NULL-default insert
  rule introduced in 0.6.1 (record clean but its in-memory value stale) by default, without a
  read-back on writes that populated no DB-side value. `save()` re-reads by PK; the bulk writers use a
  single batched `IN` query (ascending-PK, binary-safe), never a per-row loop.
- **`save()` folds its read-back into the write's `RETURNING` clause** on dialects that support it
  (PostgreSQL, SQLite), scoped to exactly the diverged columns (`… RETURNING <pk>, <cols>` on INSERT;
  `UPDATE … RETURNING <cols>`) — the value comes back in the **same round-trip**, no separate SELECT.
  MySQL/MariaDB (no `UPDATE … RETURNING`) fall back to the scoped `SELECT`. New dialect capability
  `SqlDialect::supportsReturning()`. The bulk writers still use their single batched read-back
  `SELECT` (folding it into the multi-step keyed upsert is left for later).

## [0.6.1] - 2026-07-21

### Fixed

- **`save()` now lets a DB default fire for a NOT-NULL column left null on INSERT.** Previously an
  INSERT emitted every non-generated column, so a NOT-NULL column with a `default` / `defaultExpr`
  (e.g. `recorded_at DEFAULT CURRENT_TIMESTAMP`) left `null` was written as an explicit `NULL` —
  which raised a NOT-NULL violation and made the DB default unreachable through the ORM. Such a
  column is now **omitted** from the INSERT so its default takes effect. A **nullable** column with a
  default is deliberately left alone (its `null` is still written — `null` may mean "store NULL", not
  "use the default"). This aligns single-record `save()` with the bulk `upsertAll()` / `insertAll()`
  paths, which already drop an all-null column from the statement.

## [0.6.0] - 2026-07-19 — Append-only writes & bulk-verb naming

### Added

- **`RecordSet::insertAll()`** — a plain **insert-only** bulk writer for append-only tables
  (ledgers, event logs, outboxes): one `INSERT INTO … VALUES (…), (…)` over the whole set in a
  single transaction, with **no upsert semantics** — a duplicate PK raises a DB error (wrapped in
  `RecordSaveException`) instead of being silently ignored or overwriting an immutable row, and no
  `SELECT … FOR UPDATE` locks are taken (unlike a PK-carrying record in `upsertAll()`, which routes
  into the keyed upsert). Works whether the PK is DB-generated (auto-increment ids are back-filled
  onto the records in INSERT order) or application-minted; a batch must be homogeneous — all PK-null
  on an auto-increment table, or all PK-carrying on a minted-PK table. Runs the full per-record
  lifecycle, stamping `#[CreatedAt]`/`#[UpdatedAt]` **as new** for every row (including minted,
  non-null PKs). `buildInsertAllSql()` exposes the SQL for introspection.
- **`AppendOnly` marker interface** — declare a Record write-once (ledgers, event logs, outboxes,
  audit trails). Reads stay unrestricted; the only permitted write is an INSERT (`insertAll()`, or
  `save()` on a new record). Every mutating path — `save()` on an existing row, `delete()`,
  `deleteAll()`, `deleteWhere()`, `updateWhere()`, `updateByWhere()`, `upsertAll()`,
  `upsertAllByUniqueKey()` — throws `AppendOnlyViolationException`. `upsertAll`/`upsertAllByUniqueKey`
  are rejected outright (not only when they would upsert): their insert-vs-upsert choice is per-record
  at runtime, so neither is a reliable append — use `insertAll()`. Enforced at runtime, so bulk and
  instance paths are both covered.

### Changed

- **`RecordSet::saveAll()` → `upsertAll()`** — renamed so the bulk-write family all name their SQL
  verb (`deleteAll` / `insertAll` / `upsertAll` / `upsertAllByUniqueKey`); `upsertAll()` also pairs
  cleanly with `upsertAllByUniqueKey()` (same verb, differing conflict target). What it does is
  unchanged: plain INSERT for PK-null records, 3-step keyed upsert for PK-carrying ones. Likewise
  `buildSaveAllSql()` → `buildUpsertAllSql()`. The single-record `save()` is deliberately **not**
  renamed. **BC:** `saveAll()` and `buildSaveAllSql()` are kept as `@deprecated` forwarding aliases,
  so existing call sites keep working (consumer psalm will flag `DeprecatedMethod` — migrate to
  `upsertAll()`).

## [0.5.0] - 2026-07-18 — Relations, lifecycle & convenience

Additive across the board — no breaking changes.

### Added

- **`RelationType::ManyToMany`** — relate through a pivot (junction) table that holds only the two
  FK columns; `load()`/`loadMissing()` resolve it as a batched two-hop `IN(…)` (pivot query, then
  the targets by PK), returning a `RecordSet` of the related records. Params: `class`, `pivotTable`,
  `pivotLocalKey`, `pivotForeignKey` (`localKey` defaults to the PK). It is deliberately
  **pivot-less** — when the junction carries data, model it as its own Record and traverse it with a
  `OneToMany → ManyToOne` chain for fully-typed pivot columns.
- **`RelationType::HasManyThrough`** — reach the far records via an intermediate Record without
  hydrating it. Params: `class` (far), `through` (intermediate), `foreignKey` (through→local),
  `secondKey` (far→through); `localKey`/`throughKey` default to PKs.
- **Lifecycle hooks** (overridable methods, mirroring the existing `beforeSave()`): `afterSave(bool
  $wasInsert)` fires after an actual write from both `save()` and `saveAll()` (default + chunked),
  never on a clean no-op; `beforeDelete()`/`afterDelete()` around single `delete()` (bulk
  `deleteAll()` bypasses them); `afterLoad()` after every hydration.
- **Auto-timestamps** — `#[CreatedAt]` / `#[UpdatedAt]` on a DateTime/Timestamp column. Both are set
  on INSERT; `UpdatedAt` is additionally bumped on UPDATE. Enforced across `save()`/`saveAll()`
  (bumped only when another column changed) **and** the bulk-UPDATE paths `updateWhere()` /
  `updateByWhere()` / `updateByUniqueKey()`, unless the caller sets the column explicitly. Schema
  validates the column type and one-per-record.
- **find-or-create** — `firstOrNew(array $match, array $defaults = [])` (returns an unsaved
  instance), `findOrCreate(...)` and `updateOrCreate(array $match, array $values)` (both persist).
  Array-match is AND-ed column equality on a non-empty match map.
- **Aggregate finders** — `sumWhere()`, `avgWhere()`, `minWhere()`, `maxWhere()`, `existsWhere()`
  alongside the existing `countWhere()`. Empty `$where` aggregates the whole table; an unknown
  column throws a `SchemaException`.
- **`WhereClause::match(array $match)`** — build an AND-ed all-columns-equal clause from a map
  (values matched as raw scalars — match an enum/VO column by its stored `->value`). Backs
  find-or-create and is usable directly with `find()` / `updateWhere()` / `countWhere()` / etc.

## [0.4.0] - 2026-07-18 — Relation loading, refined

### Added

- **`RecordSet::load()` / `loadMissing()` are variadic and share prefixes.**
  `load('customer.billing', 'customer.shipping.country')` loads `customer` **once**, then descends
  into both branches — via an internal prefix trie, one `IN(…)` query per *distinct* relation level
  (still no N+1, no JOINs).
- **`RecordSet::loadMissing(string ...$paths)`** — the skip-if-already-loaded counterpart to
  `load()`. Load-state is tracked per record (new `Record::relationIsLoaded()`), so a to-one
  relation that legitimately resolved to `null` counts as *loaded* and is not re-queried.
- **`Record::load(...)` / `Record::loadMissing(...)`** — the single-record counterparts, e.g.
  `$order->load('lines', 'customer.billing')` (wrap the record in a one-element set and delegate).

### Changed

- **BREAKING — `RecordSet::with()` renamed to `load()`.** It was always the *imperative post-load*
  loader (it runs immediately against an already-materialised set), whereas Eloquent reserves
  `with()` for *query-time* eager loading — so the old name was a false friend. `with()` stays as a
  **`@deprecated` alias** for `load()` and will be removed at 1.0. Migration is a literal
  `->with(` → `->load(` rename.

## [0.3.0] - 2026-07-18 — Enum column casting

### Added

- **`EnumCaster` — backed-enum ⇆ scalar column.** `#[EnumCaster(MyStatus::class)]` on an
  enum-typed property (`public MyStatus $status`) hydrates to/from the enum's backing value against
  a matching scalar `ColumnType`, so consumers stop hand-rolling `tryFrom` and magic
  ints/strings. The raw DB scalar is normalized to the enum's backing type before `::from()`
  (drivers may return an int column as a numeric string), so int- and string-backed enums both
  round-trip; a non-backed enum is rejected at construction; null short-circuits like every caster.
- **`ENUM` column value sets are derived from `EnumCaster`.** An `Enum` column that carries
  `#[EnumCaster(SomeEnum::class)]` no longer needs an inline `enumValues:` list — `TableSchema`
  derives the `ENUM(...)` set from the enum's cases (via `EnumCaster::enumValues()`), removing a
  duplication that could silently drift out of sync. Supply `enumValues:` only to intentionally
  narrow a column to a subset of the enum's cases; an `Enum` column with neither a caster nor an
  inline list still errors.

### Changed

- **`WhereClause::params()` normalizes PHP booleans to their SQL scalar form** (`true→1`,
  `false→0`). A raw bool has exactly one correct scalar mapping for any column, yet drivers
  disagreed on binding it — interpolating sessions could reject it outright, and PDO's emulated
  prepares bind `false` as an empty string — making `where('active', true)` a latent cross-driver
  footgun. Normalizing at the single `params()` boundary (covering Leaf / IN / IN-tuples / raw /
  between / compound nodes) keeps the bound value symmetric with what a bool column serializes to on
  write, with no column-cast introspection. Non-bool scalars pass through unchanged. **Note:** code
  that asserted on a raw bool in `params()` output now sees the normalized int.

### Documentation

- **`RecordSet::saveAll()` lifecycle documented** — it runs `beforeSave()` / `validate()` per
  record (the full write lifecycle, not a raw `CASE` UPDATE), which is exactly what lets a per-row
  `save()` loop collapse into a single `saveAll()`.

## [0.2.1] - 2026-07-05

### Changed

- **`RetryingDbSession` is no longer `final`.** A consumer whose session is a richer `DbSession`
  subtype can now subclass the decorator to implement the extra interface methods (delegating to its
  own typed inner reference) while inheriting the retry loop verbatim, injecting a domain retry
  policy through the existing `$retryable` seam. No behavioural change; purely relaxes the extension
  point. (Motivating case: an InvFlux `MysqlSession`, which adds `defaultCollation()` to
  `DbSession`, wrapping itself in retry without re-implementing the loop.)

## [0.2.0] - 2026-07-05 — Three backends, built for contention and scale

### Added

- **SQLite as a third first-class backend** — `SqliteDialect` (DDL emission, batch insert/upsert,
  advisory-lock no-ops). Requires **SQLite ≥ 3.33** (2020-08) for the `UPDATE … FROM` join used by
  bulk upserts. Integration suites run against MySQL/MariaDB, PostgreSQL, **and** SQLite.
- **Connection hardening** — `SqlDialect::connectionInitStatements()` returns per-connection setup
  statements that `Connection` runs on construct. `SqliteDialect` emits `journal_mode` (WAL by
  default), `busy_timeout`, and `foreign_keys` pragmas (all configurable via its constructor).
- **`RetryingDbSession`** — an opt-in `DbSession` decorator that retries the **outer** transaction on
  transient conflicts (deadlock / lock-wait timeout / serialization failure / `SQLITE_BUSY`) with
  exponential backoff + jitter. Prunable and composable; wrap a session only where you want retries.
- **Chunked `RecordSet::saveAll()`** — `saveAll(bool $force = false, ?int $chunkSize = null, bool
  $allowInTransactionChunking = false)`. With a `$chunkSize`, the write is split into slices that
  **commit independently**, bounding the lock/undo footprint for very large batches (not
  all-or-nothing — resumable via dirty-tracking). Default (`null`) is unchanged: one atomic
  transaction. `$allowInTransactionChunking` opts into chunked-but-atomic when nested in an outer
  transaction; without it, a chunked call inside a transaction throws rather than silently degrade.

### Changed

- **Bulk-upsert UPDATE rewritten from per-column `CASE` to a single multi-mask derived-table join**
  (`UpsertJoinBuilder`): `O(N²·M) → O(N·M)`. Per-row column selectivity travels as a per-row integer
  bitmask (`_m0, _m1, …`, 63 bits each); columns changed by every row are written directly, so a
  homogeneous batch carries no mask. One uniform path for any column count — the `buildUpsertCaseSet`
  helper is removed.
- **`DbSession` gained `isRetryableTransactionError(\Throwable): bool`** — the transient-error
  classifier used by `RetryingDbSession`, folded in from a separate interface. **Breaking for custom
  `DbSession` implementations**, which must now implement it (all bundled sessions do).
- **`SqlDialect` gained `forUpdateClause()` and `connectionInitStatements()`**, and
  `buildUpsertSql()` gained a trailing `array $rowDirtyColumns = []` parameter. `FOR UPDATE` is now
  dialect-gated (SQLite, which serializes writers, omits it). **Breaking for custom `SqlDialect`
  implementations.**

## [0.1.3] - 2026-07-05

### Fixed

- `RecordSet::saveAll()` no longer clobbers a column that one record in a batch changed but another
  did not. Previously every record wrote the batch-wide union of changed columns using its own
  in-memory value, so a **heterogeneous batch of partially-populated keyed records** — each carrying
  a different subset of fields (the natural controller shape) — would overwrite, on the records that
  did not send a given column, that column with their default (e.g. `NULL`). `saveAll()` is now
  dirty-scoped **per row**, matching single-row `save()`: the upsert's `CASE` writes each column only
  for the rows that actually changed it, and rows that did not keep their live value.

### Changed

- `SqlDialect::buildUpsertSql()` gained a trailing `array $rowDirtyColumns = []` parameter carrying,
  per row, the set of columns that row changed. Defaulted, so existing callers are unaffected; when
  empty, every row participates in every column (the prior behaviour). Custom `SqlDialect`
  implementations that override `buildUpsertSql()` should accept and honour the new parameter to get
  the per-row dirty scoping (a column changed by every row still emits the plain all-rows `CASE`;
  a column changed by only some rows emits `… ELSE <col> END`).

## [0.1.2] - 2026-07-05

### Fixed

- `RecordSet::saveAll()` now persists a nullable column that is **cleared back to `NULL`** on a
  keyed record. The deadlock-safe upsert's `CASE`-update column list previously included a column
  only when it held a non-null value on some record, so a value set to `null` was absent from the
  `CASE` and the old (non-null) value silently survived. The column is now included whenever it is
  **dirty** on any record.
- `PgsqlDialect::toLiteral()` now emits a **typed** null (`CAST(NULL AS <type>)`) instead of a bare
  `NULL` for non-autoincrement columns. A bare `NULL` is untyped; PostgreSQL defaults it to `text`
  inside the upsert's `CASE … THEN NULL END` branch and rejects it against a non-text column
  (`SQLSTATE 42804`). Autoincrement (`SERIAL`) columns — which render null only in `INSERT VALUES`,
  never in a `CASE`, and whose pseudo-types are not castable — stay bare. (Required for the
  null-clearing fix above to work on PostgreSQL.)

## [0.1.1] - 2026-07-01

### Fixed

- `MysqliDbSession::isDuplicateKeyError()` now detects duplicate-key violations via the thrown
  `mysqli_sql_exception`'s error code (`getCode()`), not `$conn->errno` — the latter is not
  reliably populated after a prepared-statement failure across MySQL/MariaDB versions, causing
  false negatives on some servers.

## [0.1.0] - 2026-06-30

Initial public release.

### Added

- **Attribute-driven Records** — declare schema with `#[Table]`, `#[Column]`, `#[Relation]`,
  `#[UniqueKey]`, `#[Index]`, `#[ForeignKey]`, `#[LockTier]` attributes; no XML/YAML/migrations.
- **Dirty tracking** — `save()` writes only changed columns.
- **Finders** — `getOne`/`find`/`findOne`/`where`/`whereIn`/`whereInTuples`/`countWhere`, plus the
  immutable `WhereClause` builder and `RawSql` escape hatch.
- **RecordSet** — single-statement batch `saveAll()` (bulk insert + deadlock-safe upsert),
  `deleteAll()`, and N+1-free eager loading via `with()` (including dot-paths and polymorphic
  relations).
- **Burn-free upserts** — `upsertByUniqueKey(..., preserveAutoIncrement: true)` and
  `RecordSet::upsertAllByUniqueKey()`; plus `updateByUniqueKey` / `updateByWhere`.
- **Column casting** — `#[Cast]` family (`DateTimeCaster`, `EpochCaster`, `JsonCaster`) and the
  `JsonCastable` interface.
- **Validation** — `validate()` hook enforced at assignment and save time.
- **Deadlock-safe locking** — `LockTier` / `LockSet` / `Transaction`, plus connection-scoped
  advisory locks.
- **`CREATE TABLE` DDL generation** from the same attributes — for MySQL/MariaDB **and**
  PostgreSQL.
- **DbSession adapters** — PDO, mysqli, and WordPress `wpdb`, behind one `DbSession` contract.
- **Application-minted binary primary keys** (`BINARY(16)` / `BYTEA` UUIDs), bound correctly on
  both engines.

[Unreleased]: https://github.com/Nandan108/attrecord/compare/v0.24.2...HEAD
[0.24.2]: https://github.com/Nandan108/attrecord/compare/v0.24.1...v0.24.2
[0.24.1]: https://github.com/Nandan108/attrecord/compare/v0.24.0...v0.24.1
[0.24.0]: https://github.com/Nandan108/attrecord/compare/v0.23.1...v0.24.0
[0.23.1]: https://github.com/Nandan108/attrecord/compare/v0.23.0...v0.23.1
[0.23.0]: https://github.com/Nandan108/attrecord/compare/v0.22.1...v0.23.0
[0.22.1]: https://github.com/Nandan108/attrecord/compare/v0.22.0...v0.22.1
[0.22.0]: https://github.com/Nandan108/attrecord/compare/v0.21.0...v0.22.0
[0.21.0]: https://github.com/Nandan108/attrecord/compare/v0.20.0...v0.21.0
[0.20.0]: https://github.com/Nandan108/attrecord/compare/v0.19.0...v0.20.0
[0.19.0]: https://github.com/Nandan108/attrecord/compare/v0.18.0...v0.19.0
[0.18.0]: https://github.com/Nandan108/attrecord/compare/v0.17.1...v0.18.0
[0.17.1]: https://github.com/Nandan108/attrecord/compare/v0.17.0...v0.17.1
[0.17.0]: https://github.com/Nandan108/attrecord/compare/v0.16.0...v0.17.0
[0.16.0]: https://github.com/Nandan108/attrecord/compare/v0.15.0...v0.16.0
[0.15.0]: https://github.com/Nandan108/attrecord/compare/v0.14.1...v0.15.0
[0.14.1]: https://github.com/Nandan108/attrecord/compare/v0.14.0...v0.14.1
[0.14.0]: https://github.com/Nandan108/attrecord/compare/v0.13.0...v0.14.0
[0.13.0]: https://github.com/Nandan108/attrecord/compare/v0.12.0...v0.13.0
[0.12.0]: https://github.com/Nandan108/attrecord/compare/v0.11.0...v0.12.0
[0.1.1]: https://github.com/Nandan108/attrecord/compare/v0.1.0...v0.1.1
[0.1.0]: https://github.com/Nandan108/attrecord/releases/tag/v0.1.0
