# Test database isolation

Use a separate database, schema, or SQLite file per worker when parallel tests must not share state. `DatabaseNamespace` gives the test launcher and worker bootstrap the same deterministic name without booting the application or connecting to a database.

```php
use MonkeysLegion\Testing\Database\DatabaseNamespace;

// Example worker bootstrap with ParaTest. Use your runner's token if different.
$token = getenv('TEST_TOKEN');
if ($token === false) {
    throw new RuntimeException('Parallel worker requires TEST_TOKEN');
}

// Set this once per run in the launcher and pass it to every worker.
$runId = getenv('ML_TEST_RUN');
if ($runId === false) {
    throw new RuntimeException('Parallel worker requires ML_TEST_RUN');
}

$name = DatabaseNamespace::forWorker('accounts', $token, $runId);
```

For a serial run, omit the worker (`DatabaseNamespace::forWorker('accounts')`); pass a run ID there too if it can overlap with another serial run. Use a suite label unique to the project/test suite on that database server and a different run ID for every overlapping run of the same suite. Worker tokens must be distinct within a run. Blank inputs throw rather than silently falling back to serial mode. The result starts with `ml_test_`, contains only lowercase ASCII letters, digits, and underscores, and fits PostgreSQL's default 63-byte and MySQL's 64-character identifier limits. The digest distinguishes inputs that look the same after normalization or truncation; the name is not a credential or a security boundary.

## Provision and connect explicitly

- **MySQL / PostgreSQL databases:** Provision a disposable database for each worker and use the generated name as the connection's `database` / DSN `dbname`. Point both migrations and the application at that target before either opens a connection.
- **PostgreSQL schemas:** If you manage your own schema-aware migrations and cleanup, use the name as the schema and configure each connection's search path before using it. Do **not** use `DatabaseMigrations`/`MigrationRunner::fresh()` for schema-only isolation: migration 2.0.13 enumerates `public` tables when dropping. Prefer a separate database when using that runner's destructive lifecycle.
- **SQLite:** Use `$name . '.sqlite'` in a test-owned directory as the DSN `file` (`memory: false` in `DsnConfig`). Make sure migrations and the app use the same file. An in-memory SQLite database is local to its connection and is not a substitute if setup and tests use different connections.

The launcher or harness owns creation, migration, connection configuration, and cleanup. The helper does not read the environment itself, mutate application config, execute SQL, or create files. Give the suite only test database credentials and clean up only the exact resources it provisioned, after all connections close.

## Transactions and factory data

`DatabaseTransactions` works inside an already migrated target: call `bootDatabaseTransactions()` after the container is ready and `rollbackDatabaseTransactions()` in teardown after a successful boot, even if the test fails. The package base `TestCase` does not call these methods merely because the trait is present. The trait operates on the container's `ConnectionInterface`; it cannot undo writes on another connection, top-level commits, or DDL that implicitly commits. Use disposable worker targets for those cases.

With the released database 2.2.0 factory contract, `make()` builds an entity without inserting it, and `create()` runs registered `afterCreating` callbacks but does not insert a row by itself. Persist explicitly through a repository using the same connection as the test transaction:

```php
$user = UserFactory::new()->override(['email' => 'worker-user@example.test'])->make();
$users->persist($user);
```

You can reuse the same factory defaults across isolated workers. If several rows in one test need distinct values, supply explicit overrides or use the database package's existing `FactoryBuilder` sequences. This guide does not add a factory API or a provisioning hook.
