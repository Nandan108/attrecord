# Schema evolution (design note — the `attrecord-migrations` companion package)

> **Status:** BUILT as **`attrecord-migrations`** (sibling repo, published on Packagist) against
> this contract; the core seams of §8.1 shipped in attrecord. This note remains the design authority
> — §7 (Non-goals) is the fence, and §8 explains why the companion package, not core, is the vehicle.
>
> **Standing realities** discovered in the build, all fail-safe per §4.2: SQLite column-modify and
> FK changes are Manual (the §4.4 rebuild is still phase 2); MariaDB stores JSON as LONGTEXT, so
> that family folds; an index whose leading columns are a live FK's columns is recognized as that
> FK's supporting plumbing and never proposed for dropping — **by shape, not by name**, because an
> engine-created index outlives the constraint it was named after and can remain load-bearing for a
> *different* FK on the same column (MySQL then refuses the `DROP INDEX`); the advisory lock is
> bypassed on SQLite (single-writer, no `GET_LOCK`).
>
> **Resolved since the first draft**, so read the above as the *current* fence rather than the
> original one: enum member drift is now visible on PostgreSQL and SQLite too, recovered from the
> named CHECK constraint; creation order is derived rather than demanded, and a circular FK pair
> converges by deferring one edge; composite primary keys are compared; and a foreign-key rename is
> detected by shape and applied atomically (§4.3).
> **Theme:** the Record class is already the schema. Evolution is therefore **convergence** —
> introspect the live database, diff it against the attribute-derived `TableSchema`, and apply a
> classified, guarded `ALTER` plan — not a second source of truth maintained as a chain of
> migration files.

## 1. Thesis: declarative convergence, not migration files

The backlog sketch for this feature ("a `migrations` ledger table + an ordered, idempotent
apply/rollback runner") described the Laravel/Doctrine-migrations shape: hand-written, versioned
migration scripts as the unit of change. This note **deliberately deviates** from that sketch, for
three reasons that only became clear against a real consumer:

1. **A migration chain is a second schema source of truth.** attrecord's core pitch is that the
   attributes *are* the schema — `buildCreateTable()` derives fresh-install DDL from them. A file
   chain would carry the same information again, and the two *will* drift (the chain says the
   column exists; the attribute says otherwise; which is right?). Convergence keeps one authority:
   the Records describe the **desired state**, always.
2. **The flagship consumer cannot run deploy-time scripts.** InvFlux is a WordPress plugin: it is
   updated by file replacement, the database may be at *any* prior state (or partially installed,
   or brand new), several sites share one codebase, and there is no operator running a `migrate`
   command. What a plugin can do is *converge on upgrade*: look at what is live, apply the delta.
   InvFlux already hand-rolls exactly this — `information_schema` probe → conditional `ALTER` —
   in half a dozen `ensure*()` methods (§9). This package is those methods, generalized.
3. **Rollback falls out for free.** In a chain model, "down" migrations are the acknowledged hard
   part (the backlog said so). In a convergence model there *are* no down scripts: rolling back
   means converging toward an older desired state (the previous release's Records) — the same
   diff/plan/apply machinery, pointed at older code. Data destroyed by a destructive change is
   unrecoverable in either model; convergence just stops pretending otherwise.

The trade: convergence cannot express **data** transformations (backfills, splits, cross-table
moves) or resolve **rename ambiguity** on its own. §4.3 (declared renames) and §6 (hooks + the
run-once data-step registry) address those honestly rather than smuggling a schema chain back in.

### 1.1 Prior art

The paradigm is mainstream, and its failure modes are documented — the design leans on both:

- **Skeema** (declarative MySQL schema management, in production at scale) — repo-as-desired-state
  + diff/push with **unsafe-change gating** (`--allow-unsafe`): the same shape as §3.1's change
  classes. It also documents that it **cannot infer renames** (drop+add is emitted) — independent
  confirmation of §4.3's declared-renames rule.
- **Atlas** ("Terraform for databases") — declarative plan/apply with diff linting; notably it
  later *added* a versioned mode, chiefly for data migrations and review workflows — the exact
  boundary §6 concedes with the data-step registry.
- **WordPress `dbDelta()`** — the flagship consumer's own platform has shipped converge-on-upgrade
  for two decades across millions of sites (WooCommerce's installer runs on it), which is the
  deployment-model argument (§1, reason 2) proven in the field. Its fragility — string-parsing
  hand-written `CREATE TABLE` text, whitespace-sensitive, silently skipping what it cannot parse —
  is the anti-pattern this package corrects: typed metadata in, loud **Manual** classification for
  anything unsure. "dbDelta done right."
- **Doctrine `orm:schema-tool:update`** — the cautionary tale: the same
  introspect-diff-ALTER pipeline, but with no change classification, no inspectable plan, and a
  comparator prone to false positives — which is why Doctrine's own docs steer production users
  away from it and toward migrations. The lesson is not "convergence is unsafe"; it is that
  **normalization (§4.2) and classification (§3.1) are the load-bearing parts**, not the diff.
- **Django `makemigrations`** — a hybrid (models authoritative, chain generated) that
  **interactively prompts** on suspected renames — a third independent confirmation that rename
  inference is not automatable.
- **Prisma** — `db push` (declarative, dev-oriented) beside `migrate` (files, production): the
  ecosystem repeatedly converging on "declarative for schema; something versioned at the data
  boundary."

## 2. Why it is cheap here

Like the unit of work, this is mostly a **coordinator over machinery core already owns**:

| Piece the converger needs | attrecord already has |
| --- | --- |
| The desired state | `TableSchema::fromClass()` — columns, PK, unique keys, indexes, FKs, all `public readonly` |
| Rendering a column/index/FK as SQL | the DDL producer's fragment builders (`buildColumnLine()`, `buildForeignKeyLine()`, …) — private today, promoted by seam §8.1-1 |
| Dialect quoting/literals | `SqlDialect::quoteIdentifier()` / `toLiteral()` |
| Concurrency control for the apply | `DbSession::withAdvisoryLock()` — already on the session interface |
| A worked introspection precedent | the consumer's `information_schema` probes (§9) |

The genuinely *new* parts are: per-dialect **introspection** (live schema → the same model shape),
**normalization** (the correctness core, §4.2), the **diff + classifier** (§4.3), and the
**plan/apply runner** (§5). No new dependencies; the package depends only on attrecord.

## 3. The shape: `plan()` / `apply()`

Two verbs, Terraform-style, both explicit:

```php
$migrator = new SchemaMigrator($connection);           // attrecord-migrations
$plan = $migrator->plan([OrderRecord::class, OrderLineRecord::class, …]);

$plan->isEmpty();          // fast path: nothing to do
$plan->statements();       // list<PlannedChange> — SQL + classification + reason, inspectable
$plan->hasDestructive();   // anything beyond the additive set?

$migrator->apply($plan);                               // Safe changes only (default)
$migrator->apply($plan, allow: ChangeClass::Destructive); // opt-in escalation
```

- **`plan()` is pure** — reads `information_schema`/`PRAGMA`, writes nothing, always safe to call.
  It is the inspection surface: a consumer can log it, display it in an admin diagnostic, or diff
  it in CI ("does the code's schema match staging?") without ever applying.
- **`apply()` is explicit and guarded** — never runs from a destructor, a query, or a bootstrap
  side effect (mirror of the UoW's "no auto-flush"). It executes the plan's statements in
  dependency order (§5) under an advisory lock, and records the run in the ledger (§5.3).

### 3.1 Change classes

Every planned change carries one of three classes; `apply()`'s `allow:` parameter is a ceiling.

| Class | Meaning | Examples |
| --- | --- | --- |
| **Safe** (default ceiling) | Additive or metadata-only; cannot lose data or reject existing rows | `ADD COLUMN` (nullable, or defaulted), `ADD INDEX`, `ADD UNIQUE KEY`*, `ADD CONSTRAINT … FOREIGN KEY`*, widening type changes (`SMALLINT → INT`, `VARCHAR(64) → VARCHAR(191)`), adding a default, declared renames (§4.3) |
| **Destructive** (opt-in) | Can lose data or reject rows; still mechanically expressible | `DROP COLUMN`, `DROP INDEX`/`KEY`, `DROP FOREIGN KEY`, narrowing type changes, `NULL → NOT NULL`, shrinking `VARCHAR`, removing enum/`SET` members |
| **Manual** (never auto-applied) | The differ cannot prove what the right statement is | unparseable/unknown live column type, live default it cannot normalize (§4.2), PK change, `AUTO_INCREMENT` flag change, table-options drift (engine/charset/collation), anything SQLite needs a table rebuild for until §4.4 lands |

*Two Safe entries deserve honesty: `ADD UNIQUE KEY` fails on existing duplicate data, and
`ADD CONSTRAINT FOREIGN KEY` fails on existing orphan rows. They stay in Safe because they cannot
*lose* data — the failure mode is a loud, atomic statement error that aborts the run (§5.2), not
silent corruption. The plan flags them with a `mayRejectExistingRows` marker so a cautious consumer
can pre-check.

**Fail-safe bias.** Anything the differ is not *sure* about is Manual, and Manual is never
auto-applied — it surfaces in the plan with a human-readable reason. A convergence tool's worst
failure is confidently applying the wrong `ALTER`; the design prefers "tells you it doesn't know."

## 4. The pipeline

```
Record classes ──TableSchema::fromClass()──► desired model ─┐
                                                            ├─► normalize ─► diff ─► classify ─► Plan
live database ──introspect (per dialect)──► live model ─────┘
```

### 4.1 Introspection

Per dialect, into the **same model shape** the desired side uses (a lightweight `LiveTable` /
`LiveColumn` mirror of `TableSchema`/`ColumnDefinition` — not the real classes, which carry
PHP-side fields like `propertyName`/`caster` that have no live counterpart):

- **MySQL/MariaDB** — `information_schema.COLUMNS` (type, nullability, default, extra),
  `STATISTICS` (indexes/unique keys, column order), `KEY_COLUMN_USAGE` +
  `REFERENTIAL_CONSTRAINTS` (FKs + actions). The consumer precedent (§9) already reads `COLUMNS`.
- **PostgreSQL** — `information_schema` for columns/constraints, supplemented by `pg_catalog`
  (`pg_attrdef`, `pg_index`) where `information_schema` is lossy — notably detecting
  `SERIAL`/`BIGSERIAL` (which introspect as `integer` + a `nextval(…)` default) and expression
  defaults.
- **SQLite** — `PRAGMA table_info` / `table_xinfo`, `index_list` + `index_info`,
  `foreign_key_list`.

### 4.2 Normalization — the correctness core

The live and desired models never match textually: MySQL reports `int(11)`/`tinyint(1)`, PG
reports `character varying` and casts defaults (`'0'::smallint`), `SERIAL` round-trips as
`integer + nextval`, MariaDB may report `current_timestamp()` where the attribute says
`CURRENT_TIMESTAMP(6)`. Diffing raw strings would produce endless false positives — and false
positives in a tool that emits `ALTER TABLE` are not noise, they are danger.

So both sides are reduced to a **canonical comparison tuple** per column —
`(canonical type, length/precision/scale, unsigned, nullable, canonical default, auto-increment,
generated-expr, enum/set members)` — by per-dialect normalizers that own all the aliasing:

- type aliases: `INT(11)` ≡ `INT`; `TINYINT(1)` ≡ `Bool`; `character varying(n)` ≡ `VARCHAR(n)`;
  `BIGSERIAL` ≡ `BIGINT + autoIncrement`; SQLite affinity quirks.
- default-value canon: strip PG casts and quotes; unify `CURRENT_TIMESTAMP` spellings and
  precision; distinguish "no default" from `DEFAULT NULL` only where the engine does.
- collation/charset: **excluded** from the column tuple (host-managed; table-level drift is
  Manual, §3.1).

**The escape valve is classification, not guessing:** any live value a normalizer cannot
confidently reduce (an unknown type, an expression default it does not recognize) makes that
column's diff **Manual** with the raw live value quoted in the reason. This rule is what makes the
normalizers safe to grow incrementally — an unhandled case degrades to "look at this," never to a
wrong statement. It also bounds the test surface: every normalizer case is a pure
string-in/tuple-out unit test.

### 4.3 Diff and classification

Table-level: a desired table missing live → `CREATE TABLE` (the existing producer, verbatim —
Safe). A live table absent from the desired set → **ignored** (not dropped): the converger only
manages tables it is given; other tables on the host (WordPress's own, other plugins') are none of
its business. An explicit `dropUnmanaged:` opt-in is *not* offered — see §7.

Column-level, per table: match by name; then

- desired-only → `ADD COLUMN` (Safe if nullable/defaulted; Manual if `NOT NULL` with no default on
  a table that has rows — the engine would reject it or, on MySQL, silently zero-fill; a backfill
  hook (§6) is the honest path).
- live-only → `DROP COLUMN` (Destructive).
- both, tuples differ → `MODIFY`/`ALTER COLUMN`, classified by direction: widening = Safe,
  narrowing / nullability-tightening / member-removal = Destructive, unsure = Manual.
- **Renames are declared, never inferred.** A drop+add pair is otherwise indistinguishable from a
  rename, and guessing (by type-similarity heuristics) is exactly the confident-wrong failure §4.2
  refuses. Core gains an inert metadata field (seam §8.1-2):

  ```php
  #[Column(ColumnType::VarChar, length: 64, renamedFrom: 'sku_code')]
  public string $sku = '';
  ```

  The differ, seeing desired `sku` absent live *and* live `sku_code` absent desired, emits
  `RENAME COLUMN` (Safe — data-preserving) instead of a Destructive drop + add. `renamedFrom` is
  permanent, cheap documentation of the column's history; a live DB matching neither name is
  simply missing the column (`ADD`), and one matching the *current* name ignores the marker.

  **A generated column depending on the renamed one travels with the rename.** MySQL refuses the
  rename outright while another column's `GENERATED ALWAYS` expression names the target (error
  3108); MariaDB accepts it and rewrites the expression itself, and PostgreSQL and SQLite store the
  expression parsed so the rename updates every reference. So the differ collects the dependents —
  by their **live** expression, the desired one already naming the new column — and the emitter
  decides: MySQL re-points each in the same `ALTER` as the rename, everyone else ignores them.

  Re-specifying, never dropping and re-adding: dropping a generated column takes its indexes with
  it, and adding the column back restores none of them — silently, since the column still exists
  and every query still returns the right rows. That is the same class of failure as 3108 being
  invisible on MariaDB, and the reason the seam is a `MODIFY`.

  The one case that changes class is a **`STORED`** dependent on the MySQL family, where re-pointing
  the expression recomputes the column for every row: `Assisted`, per §3.1 — known SQL, too
  consequential to run unattended. The identical rename stays Safe where nothing is re-specified,
  which is why the emitter is asked (`renameRespecifiesDependents()`) rather than the question being
  answered globally.

Index / unique-key / FK level: compared by **name + column list** (+ FK target/actions). Additions
are Safe (with the §3.1 marker). A same-name-different-definition entry plans as **one** change —
`replace_index` / `replace_foreign_key` — carrying both the drop and the add: emitted separately
they could be authorised separately, and a ceiling admitting the drop alone would leave the table
with neither the live shape nor the desired one.

Drops divide by whether the object **contradicts** the declared model, which is not the same
question as whether the statement is lossy (§4.3bis).

**A foreign-key *rename*, unlike a column rename, is inferred — and that is not a contradiction.** A
constraint holds no data, and its shape — local columns, target table and columns, referential
actions — fully determines what it enforces; the name is decoration. A leftover desired name and a
leftover live name of identical shape are therefore provably the same constraint, not a
type-similarity guess. The column rule is strict for the opposite reason: there the data *is* the
point, and a wrong pairing destroys it.

Left unpaired the two halves classify differently — the add Safe, the drop Destructive — so a
Safe-ceiling run would apply **half** a rename: adding the new constraint while keeping the old one,
leaving a redundant constraint plus its backing index and a plan that never re-plans empty. They are
emitted as one `rename_foreign_key` change instead, so a single ceiling decision covers both
statements. Pairing is declined when more than one live constraint matches the shape — two identical
constraints are already redundant with each other, so there is no fact about which was renamed, and
guessing would drop an arbitrary one; that falls back to plain add + drop.

Its *cost* is per dialect even though its class is not. PostgreSQL has `ALTER TABLE … RENAME
CONSTRAINT`, a catalogue-only update with no validation or rewrite. MySQL and MariaDB have no
equivalent, so the identical outcome costs an `ADD FOREIGN KEY` that validates every existing row
under a metadata lock, plus a `DROP` — real work on a large table, though it destroys nothing and so
stays Safe. The fallback adds *before* dropping, so the column is never momentarily unconstrained.
SQLite cannot address a constraint separately at all: Manual.

**An index rename is inferred on the same terms, and matters more.** An index holds no data either,
so an orphaned desired name and an orphaned live name of identical shape are the same index. Left
unpaired the halves classify differently — create Safe, drop Destructive — so a Safe-ceiling run
builds the new index and keeps the old one *forever*: double the write cost on every insert, no
error, and nothing in the plan to notice, since the leftover then reads as an ordinary undeclared
index. One `rename_index` change avoids that.

Here almost every engine can rename in the catalogue (`RENAME INDEX` on MySQL 5.7+/MariaDB 10.5.2+,
`ALTER INDEX … RENAME TO` on PostgreSQL); SQLite cannot, and falls back to creating the new index
before dropping the old — the opposite order to the FK fallback, for the same reason in mirror: an
index is never momentarily missing.

The catalogue rename is only correct while the **shape is unchanged**, since renaming keeps the live
columns. Renaming *and* reshaping in one release is exactly the case shape-matching cannot see, and
there `renamedFrom:` on `#[Index]` / `#[UniqueKey]` declares the pairing that no inference could
recover; the change is then a rebuild under the new name.

### 4.3bis Absence and ownership: what the schema does *not* declare

Three distinct things can be true of a live object the Records do not declare, and the differ cannot
tell them apart by introspection — the drift is identical on the wire. Two markers let the author
say which, and the difference is authority, not loss.

**`#[Absent(index: …, column: …, …, since: '1.4.0')]` — it should not exist.** A retired object that
earlier releases created. The declaration answers the ownership question, so:

- an **index or unique key** becomes Safe to drop. Undeclared it is Destructive, because an index
  forbids nothing and therefore contradicts nothing: it is as likely to be an operator's tuning
  index, and dropping that silently degrades a query plan under production load — the failure that
  surfaces at 3am, far from the migration, with no error to grep for.
- a **foreign key or CHECK** was already Safe (§4.3ter), so this only sharpens the reason text.
- a **column stays Destructive.** Saying you meant it does not bring the values back. What it buys
  is provenance: an operator reading a Destructive plan can tell the deliberate removal from the
  surprise.

It is an assertion about the present, not a record of an event, and that is what makes it
idempotent: on an install that never had the object there is nothing to do, so the golden invariant
(§1) holds with no ledger key to remember itself by.

`since:` is **opaque** — stored, printed in the plan, never compared. This library does not know
whether a consumer ships semver, dates or plugin versions, and PHP's own
`version_compare('1.04.0', '1.4.0')` answers *equal*, so a guess would be a quiet wrong answer. Its
purpose is to make "which of these markers still has a live install behind it?" answerable by a
tool that knows the scheme.

**Pruning a marker is safe, and that bounds how much machinery this deserves.** Delete an `#[Absent]`
and the object falls back to the undeclared path — still *reported*, just Destructive rather than
automatic. So a vendor who decides "every install has passed 1.4.0" can drop those lines and the
worst case is that an ancient install needs one operator decision. The exception is a
`PartiallyDeclared` table, where the drop loops are skipped entirely and a pruned marker means the
object lingers unreported: do not prune there.

**`#[Unmanaged(index: …, column: …)]` — it exists, and is not ours.** The DBA's covering index, a
neighbouring plugin's column. Never converged, never dropped, never reported. This is
`PartiallyDeclared` at object granularity, and preferable wherever the objects can be named: the
interface buys its silence by going quiet about *all* drift on that table for good, whereas naming
one object leaves everything else under the differ's eye.

Neither marker reaches emitted DDL — a `CREATE TABLE` describes what exists, and an absence has
nothing to say there. Both are refused where they are written if they contradict the declared shape
(an object cannot be required and forbidden at once) or each other.

### 4.3ter Why a constraint drop is Safe and an index drop is not

`ChangeClass` reads as a lossiness ladder, but for drops the operative question is **contradiction**.
A foreign key or CHECK is *prohibitive*: it rejects writes. One that is live and undeclared means the
database refuses writes the Records permit, so leaving it in place is itself the failure mode — and
silently, while every existing row happens to satisfy it. An undeclared FK carrying
`ON DELETE CASCADE` goes further and *deletes rows*, which makes keeping it the lossy option and
dropping it the preserving one.

An index is *permissive*. It forbids nothing, so there is no contradiction to resolve and no
convergence argument to make; keeping it costs some write amplification and some disk. Meanwhile
being wrong about it is expensive and invisible, and re-adding one is a rebuild rather than a
metadata write. So constraint drops are Safe, index drops need opt-in, and `#[Absent]` is how an
author moves a specific index across that line.

A `UNIQUE` index is prohibitive by this test and would classify Safe on the argument above; it is
deliberately left Destructive, because dropping it *permits* the duplicate data that then blocks
re-adding it — the one index property whose removal is not practically reversible.

### 4.4 SQLite: the rebuild boundary (phased)

SQLite's `ALTER TABLE` covers only `RENAME TABLE`, `ADD COLUMN` (with restrictions — no
UNIQUE/PK, no non-constant default), `RENAME COLUMN` (3.25+), and `DROP COLUMN` (3.35+, with
restrictions — not if indexed, PK, or referenced). Everything else — type changes, constraint
changes, adding FKs — requires the documented 12-step **table rebuild** (create new, copy, drop
old, rename, re-create indexes, `PRAGMA foreign_key_check`).

Phase 1 ships without the rebuild: on SQLite, changes the native `ALTER` subset cannot express
classify as **Manual** (loud, with the rebuild named in the reason). Phase 2 implements the
rebuild as the SQLite backend for those changes. This keeps phase 1 honest on all three dialects
(nothing silently skipped) without gating the whole package on the rebuild's considerable testing
burden. Consumers whose SQLite is a dev/test mirror (the common case) mostly recreate those
databases anyway.

## 5. Applying: ordering, atomicity, the ledger

### 5.1 Ordering

Statements order by dependency, using `TableSchema::$foreignKeys` (the graph the UoW design also
uses): new tables and `ADD COLUMN`s before FKs that reference them; FK/index drops before the
column/table drops they guard; within a class, creations before drops. Cycles (mutually-referencing
tables) degrade to: all structural adds first, then all FK additions as a second wave — the
standard two-pass answer.

**Dependency also decides what a ceiling withholds.** Order alone is not enough: skipping a change
above the ceiling while running one that relies on it makes the engine refuse the second, which stops
the run, and does so again on every later run because the plan has not changed. For an unattended
consumer that is a boot that never converges. So a withheld change withholds its dependents,
transitively, and the rest of the plan runs. Three choices behind that:

- **Decided before running, not by trying and tolerating the failure.** `replace_foreign_key` drops
  before it adds, so a failed attempt would cost the constraint; and on PostgreSQL a failed statement
  aborts any transaction the caller wrapped around the apply.
- **Matched by aspect, not by column.** A pending `NOT NULL` tightening is no obstacle to an index or a
  foreign key, and holding those back would leave a table without them for as long as nobody opts in.
  Only facets that make an engine refuse the dependent statement count.
- **A new table never waits.** Its code is already deployed and expects it, so a foreign key that has
  to wait is planned outside the `CREATE`, through the same path that breaks cycles.

Held changes are not a class of their own: the class says what a change needs *permission* for, and a
held change has it. `Plan::heldBack()` reports them for a given ceiling, and the ledger records them.

### 5.2 Atomicity is per-statement, not per-plan

PostgreSQL and SQLite have transactional DDL; **MySQL does not** (every DDL implicitly commits).
The design therefore does *not* promise an atomic converge anywhere — promising it only on some
backends would be a portability trap of exactly the kind the tri-dialect DoD exists to catch.
Instead:

- every planned statement is **individually idempotent to retry** — guarded by the same
  introspection that planned it (a re-run re-plans; already-applied changes simply vanish from the
  new plan). A converge interrupted mid-plan (crash, timeout) is resumed by running it again.
- the whole `apply()` runs inside `DbSession::withAdvisoryLock()` (per-dialect: `GET_LOCK` /
  `pg_advisory_lock`; SQLite's writer lock suffices), so two web requests converging concurrently
  — the WordPress reality — serialize instead of interleaving DDL.
- a statement failure **stops the run** (remaining statements are not attempted), records the
  failure in the ledger, and surfaces the error. Nothing rolls back what already applied — it
  didn't lose anything; the next run re-plans from live truth.

### 5.3 The ledger: an audit log, not a source of truth

One table, owned and auto-created by the companion (via the existing DDL producer — dogfood):

```
attrecord_schema_runs(id, started_at, finished_at, fingerprint_before, fingerprint_after,
                      statements_json, outcome ENUM('applied','partial','failed','noop'), error)
```

Its two jobs: **support forensics** ("what did the upgrade run on this site, and when?") — vital
for a plugin fleet you cannot shell into — and the **fingerprint fast path**: a canonical hash of
the desired model set. A consumer stores the last-converged fingerprint (the ledger's, or its own
option — InvFlux's `invflux_bootstrap_version` pattern) and skips even `plan()`'s introspection
when the code's fingerprint matches. What the ledger is **not**: consulted by the *differ*. Truth
about the live schema comes from the live schema; a ledger row saying "applied" proves nothing
after a host restore from backup. (This is the same "pure function of state, no change-log"
principle as UoW §3, applied to DDL.) The scoped exception is §6.2's run-once **data steps**,
whose executed-keys *do* read from the ledger — precisely because data shape has no live state to
introspect. A *full* restore keeps ledger and data consistent (both rewind together, and the step
correctly re-runs); the residual risk is a **partial** restore — data tables without the ledger,
or vice versa — which desynchronizes "ran" from "applied". One more reason data steps should be
written idempotently where the transform allows it.

## 6. The data boundary: hooks, run-once steps, and the down() reality

Schema state is **introspectable** — the database can always tell you where it is, which is why
schema needs no version ledger (§5.3). Data shape is **not**: nothing in `information_schema` says
whether a `TEXT` column holds plain strings or JSON envelopes, and asking the rows is a table
scan. That asymmetry, not taste, dictates the split below: schema converges; data transforms are
explicitly versioned. (Prior art reached the same split — §1.1.)

### 6.1 Change-attached hooks (shape change *with* a schema delta)

When the transform rides a schema change, the schema state itself is the shape marker — a `TEXT`
column *is* the "unwrapped" state, the `JSON` column the "wrapped" one — so no extra versioning is
needed. The plan accepts consumer steps attached **before or after** a planned change:

```php
// TEXT → JSON: wrap first (MySQL's MODIFY … JSON validates existing values and
// rejects non-JSON), then let the planned ALTER run.
$plan = $plan->withStep(
    before: 'modify_column orders.payload',
    run: fn (DbSession $s) => $s->exec(
        "UPDATE orders SET payload = JSON_OBJECT('data', payload) WHERE …",
    ),
);
// after: is the other placement — e.g. backfill a freshly-added nullable column,
// after which a follow-up release can tighten it to NOT NULL.
```

Placement matters and is the consumer's call: wrap-before-ALTER vs backfill-after-ADD are both
real. Steps run at their position in the apply order and are recorded in the ledger run.
`withStep()` returns a **new** plan, keeping `Plan` the pure value object §3 says it is.

The selector is `"kind table.subject"` (or `"kind table"` where a change has no subject), written
in the differ's own `PlannedChange::$kind` vocabulary — the same strings a plan prints, so it can
be read straight off `plan()`'s output rather than learned separately.

**A selector matching no change is a no-op, deliberately.** The second time a converged install
boots, the change was applied long ago and the plan is empty, while the consumer's code still
attaches its step; an error there would fail every subsequent boot. The mistake that *can* be
caught — a kind that does not exist — is refused when the step is written. Unmatched steps are
recorded in the run ledger, so "my backfill never ran" is answerable after the fact.

**The pair is not atomic on MySQL or MariaDB**, and no API here can make it so: DDL auto-commits on
those engines (§5.2), so a step and its change cannot share a transaction, and a failure between
them leaves one applied and not the other. PostgreSQL and SQLite have transactional DDL, where a
caller may wrap the whole apply. Write steps to be re-runnable where the transform allows it — the
same advice §6.2 gives for its own reasons.

That constraint is also why the `NOT NULL`-no-default case of §4.3 stays **Manual** rather than
being unlocked by attaching a backfill: the pair would have to apply atomically for the column to
be tightened safely in one pass, which is exactly what the flagship engine cannot promise. The
honest path there is the two-release one the `after:` example shows — add the column nullable and
backfill it after the ADD, then tighten it in a later release, by which time the data satisfies the
constraint and the tightening is an ordinary planned change.

### 6.2 Run-once data steps (shape change *without* a schema delta)

Your `TEXT` column's *content* migrating from plain text to `{data: "…"}` with the column type
unchanged is invisible to the differ — there is no delta to attach a hook to. For this case the
package offers a minimal **run-once step registry**:

```php
$migrator->dataStep('2026-07-wrap-payload-json', function (DbSession $s): void {
    $s->exec("UPDATE orders SET payload = JSON_OBJECT('data', payload) WHERE …");
});
```

Keyed, ordered by registration, executed at most once — the ledger records the key, and **for
these steps only, the ledger is authoritative** (there is nothing live to introspect; that is the
whole reason this mechanism exists). This is a deliberate, bounded chain: it is the concession
every mature declarative tool ended up making at the data boundary (§1.1), kept minimal — no
`up()`/`down()` pairs, no cross-file dependency graph, no reusable abstractions. If a consumer
needs those, that is a real migrations framework and out of scope (§7).

### 6.3 Why there is no down()

On the flagship deployment model, down() scripts are a fiction **in any paradigm**. A WordPress
rollback is "install the previous plugin zip": the old code predates the transform and cannot
contain its inverse, and there is no orchestrator moment in which the *new* code runs its down()
before being replaced by files. (A framework app with `migrate:rollback` has that moment; a
file-replaced plugin does not.) So the honest postures are the ones operators already use:

- **roll forward** — ship a new forward step that unwraps (`dataStep('…-unwrap-payload', …)`);
- **restore the backup** — which every WP upgrade guide mandates anyway, and which is the only
  thing that recovers *destroyed* data in either model.

Offering a down() API would be promising a moment of execution that the deployment model cannot
provide. Schema-side rollback remains what §1 said: converge toward the older Records, same rules.

## 7. Non-goals (the fence)

- **No migration-file chain, no version numbers on changes.** The desired state is versioned by
  the consumer's VCS already. One authority.
- **No down scripts.** Rollback = converge toward older Records, same rules (a destructive
  forward change is a destructive rollback too, and requires the same opt-in). For data, down() is
  a promise the file-replacement deployment model cannot keep — §6.3; roll forward or restore.
- **No auto-converge.** `apply()` is always an explicit call — never a bootstrap side effect,
  never triggered by a failed query. (The consumer may *choose* to call it from its upgrade hook;
  the package never does it for them.) The UoW's "no auto-flush" line, verbatim.
- **No inferred renames, no schema-similarity heuristics.** Declared or Destructive; nothing in
  between.
- **No dropping of unmanaged tables** — not even behind an option. The blast radius of a wrong
  guess (a shared WordPress database) is unbounded, and a consumer that truly wants a drop can
  write one line of SQL deliberately.
- **No online-DDL orchestration** (`pt-online-schema-change`, `gh-ost`, `ALGORITHM=INSTANT`
  negotiation). The plan is plain `ALTER` statements; a consumer operating at
  lock-a-huge-table scale brings their own tooling and feeds it the plan's SQL.
- **No data-migration framework** — §6's two mechanisms (change-attached hooks, run-once keyed
  steps) are the whole concession: no `up()`/`down()` pairs, no dependency graph between steps,
  no reusable transform abstractions.
- **No convergence of table options** (engine/charset/collation) — reported as Manual drift only.
  Host-managed, expensive to change, and wrong to churn on shared hosting.
- **Producer parity is the scope ratchet:** the differ manages exactly what `buildCreateTable()`
  emits — columns, defaults, generated columns, PK, unique keys, indexes, FKs. Features the
  producer doesn't model (CHECK, partitioning, FULLTEXT — see backlog) are invisible to the
  differ until the producer grows them; live-side instances of them are ignored, not dropped
  (they're unmanaged, like unmanaged tables).

If a requested feature needs one of the above, it is a sign the consumer needs Doctrine
Migrations / Phinx, not this package.

## 8. Why it ships as a companion package

The same two costs that sent the UoW out of core apply, plus a third specific to this feature:

- **Test combinatorics** — normalizers and differs are per-dialect × per-type × per-quirk; that
  matrix belongs in its own suite, not woven through core's.
- **Conceptual surface** — "plan/apply/converge/ledger" is operations vocabulary; core's pitch
  stays "small active record."
- **Blast radius** — core has never executed DDL against a live, populated schema; this package's
  whole job is to. A bug in core corrupts an object; a bug here drops a column. The trust
  boundary should be a package boundary: a consumer can pin, audit, or refuse
  `attrecord-migrations` independently of the library their runtime CRUD rides on.

### 8.1 The seams core must expose

Two were foreseen; building the companion against a real schema turned up three more. All ship in
core and are useful independently of the companion. *(1 and 2 in 0.11.0, 3 and 4 in 0.12.0, 5 in
0.19.0.)*

1. **Promote the DDL fragment builders to the `SqlDialect` interface.** `buildColumnLine(ColumnDefinition): string`,
   `buildForeignKeyLine(ForeignKeyDefinition): string` and `renderColumnType(ColumnDefinition): string`
   (the bare TYPE token — PostgreSQL's `ALTER COLUMN … TYPE` needs it alone) existed as private
   methods inside each dialect; they are now interface methods. The companion composes
   `ALTER TABLE … ADD COLUMN {buildColumnLine(...)}` etc. from them — one rendering authority, so
   a column renders identically in CREATE and in ALTER, forever. (On SQLite the public fragment is
   always the non-PK form; the inline `INTEGER PRIMARY KEY AUTOINCREMENT` alias is a
   CREATE-TABLE-only concern.) An earlier draft also planned `buildIndexClause()` /
   `buildUniqueKeyClause()` siblings — dropped: implementation showed there is no uniform "clause"
   across dialects (MySQL renders both inline; PG renders uniques as inline `CONSTRAINT … UNIQUE`
   but indexes as standalone `CREATE INDEX` statements), and the portable forms the companion
   actually emits (`CREATE [UNIQUE] INDEX … ON …`, `ADD CONSTRAINT … UNIQUE`) are one-liners over
   `quoteIdentifier()` that the companion owns.
2. **`#[Column(renamedFrom: …)]`** — an inert `?string` on the attribute and `ColumnDefinition`
   (like `comment`). Core stores it; only the companion reads it.

The next two were **not** foreseen here. Both surfaced only when the companion was pointed at a
real schema rather than at fixtures, which is worth recording: the design predicted the *rendering*
seams correctly and missed both *structural* ones.

3. **`buildCreateTable(…, array $omitForeignKeys = [])`** — a cycle (`a` references `b` references
   `a`) has no creation order at all while every FK is emitted inline. The companion breaks one
   edge per loop: create that table without the constraint, add it once both exist. Without this
   seam the only alternatives were to refuse cyclic models or to post-process generated SQL by
   string surgery — the companion cannot re-render a `CREATE TABLE` minus one constraint on its
   own. **Breaking for external `SqlDialect` implementers** (signature change); none known.
4. **`TableSchema::extendedWith(columns:, indexes:, uniqueKeys:)`** — a table whose shape is only
   known at runtime (a registry with a column per registered dimension) cannot be described by a
   class at all, so those columns were invisible to the differ: never created, never diffed, never
   fingerprinted. A *derivation* rather than a public constructor or builder — the Record stays the
   source of truth for everything static, and the result is an ordinary schema, so nothing
   downstream has to cope with a class-less `TableSchema`. `plan()` / `fingerprint()` accept such a
   schema alongside class-strings, which is also why the companion's ordering is keyed by table
   name rather than by class.

5. **The evolution markers** — `renamedFrom:` / `renamedSince:` on `#[Index]` and `#[UniqueKey]`,
   `#[Absent]`, and `#[Unmanaged]`, collected onto `TableSchema` as `$indexRenames`, `$absent` and
   `$unmanaged` (§4.3bis). All **inert in core**, in the same sense as `#[Column(renamedFrom:)]`:
   nothing here is read by CRUD or by the DDL producer, because none of it describes the table's
   shape. They exist because three questions the differ must answer are not recoverable from any
   pair of schemas — *is this the same object under a new name*, *is this retired*, *is this even
   ours* — and the only place the answer exists is beside the declaration.

Everything else the companion needs — `TableSchema`'s public readonly model, `quoteIdentifier`,
`toLiteral`, `withAdvisoryLock`, `buildCreateTable` for new tables and its own ledger — is already
public core surface. There is no hook *into* core behavior at all (unlike the UoW's finder seam):
core never calls the companion; the companion only reads core's model and session. That is the
cheapest possible coupling, and it is what makes this package safe to defer, version, or abandon
without touching core.

## 8.9 Extension by other packages

Once a project's schema is declared and converged, the next question is how *other* packages extend
it. The Record-level patterns — subclassing for typed access, root-delta registration, and the
default-or-nullable rule that keeps extenders from breaking each other's inserts — are in
[arch-schema-extension.md](arch-schema-extension.md). Convergence needs no change to support them:
a host folds extender deltas into the desired schema before planning, exactly as it already folds
runtime-known columns via `TableSchema::extendedWith()`.

## 9. The consumer proof: what InvFlux retires

Every one of these hand-rolled sites is this package's job description (all present in
`invflux-storage-mysql` today):

| Hand-rolled site | Converge equivalent |
| --- | --- |
| `MysqlDomainStore::ensureSubjectStockConcernsBitsColumnType()` — `information_schema` probe → conditional `MODIFY COLUMN` | type diff on `bits`, Safe (widening) / Destructive (narrowing) |
| `MysqlOrderStore` `ADD COLUMN unit_price …` catch-duplicate-error idiom | desired-only column → `ADD COLUMN` (Safe) |
| `MysqlOrderStore::ensureColumn()` / `ensureIndex()` helpers (hand-built mini-differ) | the package, wholesale |
| `invflux_bootstrap_version` option gate | ledger fingerprint fast path (§5.3) |

The shape of the consumer call, in the plugin's upgrade hook:

```php
$plan = $migrator->plan(InvFluxSchema::recordClasses());
$migrator->apply($plan);                    // Safe ceiling — the plugin's unattended default
if ($plan->hasBeyondSafe()) {
    $this->flagForAdminReview($plan);       // Destructive/Manual: surfaced, never auto-run
}
```

## 10. Why this does not compromise the pillars

- **Legible performance** — `plan()` is one metadata read per table, gated by a fingerprint;
  `apply()` is the exact statement list you inspected, in the order shown. No hidden I/O anywhere
  (§7's no-auto-converge).
- **Static analysability** — the plan is a typed object; companion steps are typed closures;
  `renamedFrom` is a plain attribute field. No magic strings beyond SQL itself, which is the
  domain.
- **Tri-dialect honesty** — every behavior above states its per-dialect reality (transactional
  DDL, `ALTER` subsets, introspection source), and the phase-1 SQLite boundary is loud, not
  silent. A skipped backend is not a passing backend — same rule as the DoD, applied to design.
