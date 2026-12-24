# Backend charm removal

Reservation creation accepts omitted `charmId`/`charmLabel` or explicit `charmId: "none"`. New rows persist `charm_id = 'none'`, `charm_label = 'None'`; client labels are ignored. Other charm IDs return HTTP 400 `Unsupported charm selection`, and malformed types return HTTP 400 `Invalid charmId`. Existing checkout request IDs and validation remain required. The request hash includes `none` in its existing position, so omitted and explicit values replay the same receipt without another stock decrement. Live MySQL tests verified HTTP 201 creation and HTTP 200 retry.

Shoe, product, scan draft, and template responses expose inactive compatibility fields: `charmsEnabled: false`, `charmOffset: null`, `charmScale: "1 1 1"`, `charmDir: null`. New shoe/product writes and edits persist those defaults. Scan finalization and region saves ignore retired charm inputs, never fit or read charm GLBs, and work without those inputs. Legacy finalized scan hashes still replay when the three uploaded assets match. Historical reservation charm values still format normally; existing database columns, historical rows, and stored files remain intact. Fresh SQL shoe seeds use inactive defaults; no columns were dropped and no migration was run.

## Edited files

- `api/database/setup.sql`: safe default and fresh-seed changes.
- `api/helpers.php`: inactive shoe response fields; historical reservation formatting retained.
- `api/reservations/create.php`: only inactive charm state accepted and persisted.
- `api/shoes/create.php`, `api/shoes/update.php`: force inactive database fields.
- `api/products/common.php`, `api/products/regions.php`, `api/products/save.php`, `api/products/upload.php`: inactive product writes; remove fitting and placement validation.
- `api/scans/charms.php`, `api/scans/common.php`, `api/scans/finalize.php`: compatibility defaults only, normalized recovered drafts, and legacy hash replay.
- `api/templates/common.php`, `api/templates/use.php`: deactivate legacy template metadata during display, snapshot, and reuse.
- `test/backend-infra.test.js`, `test/backend-reservations.test.js`, `test/backend-shoes.test.js`, `test/scan-backend.test.js`, `test/shared-templates.test.js`: verify inactive defaults, safe schema, omitted-field hash equivalence, rejected charm IDs, and legacy compatibility.
- `tools/test-seller-workflow.php`, `tools/test-shared-templates.php`, `tools/test-tripo-workflow.php`: remove charm payloads and fitted-asset assertions; verify charm-free database writes, retry equivalence, and legacy scan replay.
- `tools/backend-charm-removal-report.md`: this report.

## Verification

PHP path: `C:\xampp\php` prepended to PATH.

```powershell
node --test --test-reporter=tap test/backend-infra.test.js test/backend-reservations.test.js test/backend-shoes.test.js test/scan-backend.test.js test/shared-templates.test.js test/tripo.test.js test/tripo-only-ui.test.js
```

Exact final TAP summary:

```text
1..74
# tests 74
# suites 0
# pass 74
# fail 0
# cancelled 0
# skipped 0
# todo 0
# duration_ms 4372.6741
```

Ran `php -l` for every `api/*.php` and `api/*/*.php`; wrapper counted failures:

```text
PHP syntax checks: 67 files, 0 failures.
No syntax errors detected in tools/test-seller-workflow.php
No syntax errors detected in tools/test-shared-templates.php
No syntax errors detected in tools/test-tripo-workflow.php
```

Commands:

```powershell
php tools/test-seller-workflow.php
php tools/test-shared-templates.php
php tools/test-mysql-workflow.php
php -d extension=gd -d memory_limit=512M tools/test-tripo-workflow.php
```

Exact output:

```text
PASS: 186 seller workflow checks
PASS: 52 shared-template workflow checks
MySQL reservation workflow passed.
PASS: 60 Tripo integration checks, one mocked generation; no external calls or credits.
```

`git diff --check` for owned paths produced no output. Both named leftover PHP runners were absent after tests; existing tests clean up their temporary runners in `finally`.

Frontend files and frontend test files were not edited. Full frontend suite/build and paid Tripo generation were not run; another worker owns frontend changes. Live integration fixtures use the existing isolated local development database and their normal cleanup.
