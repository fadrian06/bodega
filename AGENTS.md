# Project guidelines

## Application and layout

- This is a Spanish-language PHP application for managing a small bodega. Keep visible copy in clear, natural Spanish and follow the terminology already used by the interface.
- `routes/api.php` contains the API, database setup, and business rules. `index.php` is the web entry point. The frontend is in `resources/js/app.js` and `resources/css/app.css`; regression tests are in `tests/`.
- The application requires PHP 8.4.28 or newer, uses PDO, SQLite locally, and can use MySQL in production. Keep schema creation and schema updates compatible with both engines.
- Match surrounding style: four-space indentation, strict types in PHP, existing JavaScript patterns, and current CSS conventions.

## Security and data integrity

- Validate all input on the server and use prepared SQL statements. Preserve CSRF checks, authentication, and authorization on API actions; hiding a control in the interface is not a security boundary.
- Keep business rules and their side effects explicit in the backend, not in SQL triggers. Use the database for persistence and integrity constraints.
- Preserve existing data when changing schemas. Keep foreign keys, unique keys, and query behavior consistent across SQLite and MySQL.
- Never include `.env.php`, `database/database.sqlite`, its journal files, or local PHP configuration files in commits or deployment changes. Do not overwrite or delete unrelated user files or pre-existing working-tree changes.

## Inventory rules

- Product identity uses the manually entered `products.code` primary key. Keep `products.name` as the stable internal reference used by historical foreign keys. Purchase rows reference that stable product name; descriptions used when creating products from purchases may be retained as product aliases, not as per-purchase snapshots.
- Display product identity in the order `brand_name` → `name` → presentation. `brand_name` is a nullable reference to `brands.name` with `ON DELETE SET NULL`; brand entry remains text with a datalist so authorized product workflows can register a new brand alongside a product.
- Product stock is derived from `products.initial_stock`, purchases, and production outputs, less sales, production inputs, fiados, and withdrawals. Keep all movement types in stock validation and calculations.
- Combos do not have independent stock: availability is derived from the limiting included product quantity. A combo can be restricted to purchases; enforce that restriction in the API as well as the interface, while preserving historical combo snapshots. For purchase-only combos, customer sale and fiado prices are optional and must remain unchanged when the combo is purchased.
- Sale price and fiado price are separate. A product or combo fiado-price change updates only fiados with an outstanding balance; paid fiados and their recorded payments remain unchanged. Combo composition snapshots stay unchanged.
- Products with movement or recipe/combo/sale/fiado/withdrawal references cannot be deleted. A product with only initial stock and no other relationship may be deleted; its `initial_stock` is part of the product row.
- Enforce role permissions in the API and keep the built-in Administrator role protected.

## Tests and verification

- Add or update focused PHP regression tests for behavior and schema changes, including SQLite/MySQL-compatible migrations for product identity and names. Run relevant tests; the complete suite can be run in PowerShell with `Get-ChildItem tests\*-test.php | ForEach-Object { php $_.FullName; if ($LASTEXITCODE -ne 0) { exit $LASTEXITCODE } }`.
- Run `php -l routes/api.php` and `php -l index.php`, `node --check resources/js/app.js` for JavaScript changes, and `git diff --check` when applicable. Do not claim a test passed unless it was run.
- The `.githooks/pre-commit` hook runs PHP/JavaScript syntax checks, all `tests/*-test.php` tests, and `git diff --cached --check`; any failure aborts the commit. Enable it per clone with `git config core.hooksPath .githooks`.
- For visual-only changes, inspect the affected markup/styles and report if no browser check was performed.

## Current handoff

- Cash sales are separate from fiados. `saveSale()` validates and records product/combo stock movements transactionally; combo sales must snapshot their included product quantities so later combo edits do not rewrite past stock movements.
- `.sublime/` and `.zed/` are untracked local directories; leave them untouched. Do not commit or publish changes unless explicitly requested.