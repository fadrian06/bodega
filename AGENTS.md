# Project guidelines

## Application and layout

- This is a Spanish-language PHP application for managing a small bodega. Keep visible copy in clear, natural Spanish and follow the terminology already used by the interface.
- `routes/api.php` delegates API requests to `app/Http/Controllers/ApiController.php`; shared database helpers and business rules are in `app/functions.php`, with schema migrations in `database/migrations/`. `index.php` delegates web requests to `app/Http/Controllers/IndexController.php`. The frontend is in `resources/js/app.js` and `resources/css/app.css`; regression tests are in `tests/`.
- The application requires PHP 8.5.14 or newer, uses PDO, SQLite locally, and can use MySQL in production. Keep schema creation and schema updates compatible with both engines.
- Match surrounding style: four-space indentation, strict types in PHP, existing JavaScript patterns, and current CSS conventions.

## Security and data integrity

- Validate all input on the server and use prepared SQL statements. Preserve CSRF checks, authentication, and authorization on API actions; hiding a control in the interface is not a security boundary.
- Keep business rules and their side effects explicit in the backend, not in SQL triggers. Use the database for persistence and integrity constraints.
- Preserve existing data when changing schemas. Keep foreign keys, unique keys, and query behavior consistent across SQLite and MySQL.
- Never include `.env.php`, `database/database.sqlite`, its journal files, or local PHP configuration files in commits or deployment changes. Do not overwrite or delete unrelated user files or pre-existing working-tree changes.

## Inventory rules

- Product identity uses `products.code` as its primary key and `products.name` as the stable internal reference used by historical foreign keys. Purchase rows reference that stable name; when a product is created from a purchase description, retain the description as an alias rather than as a per-purchase product-name snapshot. Display identity as `brand_name` → `name` → presentation. `brand_name` references `brands.name` and is nullable with `ON DELETE SET NULL`; keep brand entry as text with a datalist so authorized product workflows can register a brand alongside a product.
- Derive product stock from `products.initial_stock`, purchase product rows (including combo components), and production outputs, less direct sales, production inputs, fiados, withdrawals, and the product components recorded for combo sales, fiados, and withdrawals. Preserve every movement in stock calculations, history, and validation; validate quantities as whole numbers except for products measured in kilograms or liters, which may use fractions.
- Combos have no independent stock. Calculate availability from the minimum whole-combo quantity supported by each included product's current stock. Combos cannot contain other combos. A combo may be restricted to purchases; enforce this in the API as well as the interface, without invalidating existing customer transactions. For purchase-only combos, customer sale and fiado prices are optional and purchasing the combo must not change its saved prices.
- Record a combo purchase as its combo line plus component quantities in `purchase_products`, linked by `purchase_combo_id`; this adds the received components to product stock. Save per-unit composition snapshots for combo sales, fiados, and withdrawals so later combo edits do not rewrite historical movements or fiado price calculations.
- Keep cash sales separate from fiados. Validate stock transactionally for sales and their edits, and require each sale's payments to cover its full total; fiados and their payments remain separate records.
- Sale price and fiado price are distinct. Customer pricing modes (`normal`, `venta`, and `compra`) determine whether transaction prices may be customized, use the customer sale price, or use purchase cost (with the existing sale-price fallback when no purchase cost is available). A product/combo fiado-price change or customer pricing-mode change may recalculate only fiados with an outstanding balance; paid fiados and recorded payments remain unchanged. Use each fiado combo's saved composition when recalculating its price.
- Do not delete products referenced by stock movements, recipe inputs, combo compositions, or historical sale/fiado/withdrawal combo components. A product whose only inventory is `initial_stock` and has no such relationship may be deleted; that stock is part of the product row. Do not delete a combo once it is referenced by a purchase, sale, fiado, or withdrawal.
- Enforce role permissions in the API and keep the built-in Administrator role protected.

## Tests and verification

- Add or update focused PHP regression tests for behavior and schema changes, including SQLite/MySQL-compatible migrations for product identity and names. Run relevant tests; run the complete suite with `composer test`, which invokes `tests/run.php` as configured in `composer.json`.
- Run `php -l routes/api.php` and `php -l index.php`, `node --check resources/js/app.js` for JavaScript changes, and `git diff --check` when applicable. Do not claim a test passed unless it was run.
- The `.githooks/pre-commit` hook runs PHP/JavaScript syntax checks, all `tests/*-test.php` tests, and `git diff --cached --check`; any failure aborts the commit. Enable it per clone with `git config core.hooksPath .githooks`.
- For visual-only changes, inspect the affected markup/styles and report if no browser check was performed.

## Current handoff

- Cash sales are separate from fiados. `saveSale()` validates and records product/combo stock movements transactionally; combo sales must snapshot their included product quantities so later combo edits do not rewrite past stock movements.
- `.sublime/` and `.zed/` are untracked local directories; leave them untouched. Do not commit or publish changes unless explicitly requested.