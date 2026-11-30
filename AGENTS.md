# Project guidelines

- This is a Spanish-language PHP application for managing a small bodega. Keep visible copy in clear, natural Spanish and follow the terminology already used by the interface.
- The application requires PHP 8.4.28 or newer, uses PDO, SQLite locally, and can use MySQL in production. Keep schema creation and any schema updates compatible with both engines.
- Match the surrounding code style: four-space indentation, strict types in PHP, existing JavaScript patterns, and the current CSS conventions.
- Validate all input on the server. Use prepared statements for SQL, preserve CSRF checks, and enforce authentication and authorization on API actions; hiding a control in the interface is not a security boundary.
- Preserve existing data when changing schemas. Keep database relationships and inventory calculations consistent across purchases, production, fiados, combos, and withdrawals.
- Add or update focused PHP regression tests for behavior and schema changes. Run the relevant tests plus `php -l`, `node --check` for JavaScript changes, and `git diff --check` when applicable.
- Do not commit or publish changes unless explicitly requested. Do not include local databases, `storage/config.local.php`, or unrelated user files in changes.