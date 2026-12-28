# Running the TN CMS Core test suite

## Default run (SQLite, no database server)

```
vendor/bin/phpunit
```

`phpunit.xml` sets `DB_CONNECTION=sqlite` with an in-memory database, so a default run needs no database server.

The tests that need MySQL/MariaDB **skip**, giving the reason, unless a disposable server is declared (see below). They never fall back to a local server.

## Database-backed test runs

Two kinds of test touch a MySQL/MariaDB server:

1. **The main connection.** When the run sets `DB_CONNECTION=mysql` or `mariadb`, `RefreshDatabase` runs `migrate:fresh` on that connection. `tests/bootstrap.php` (`Tests\Support\MainConnectionGuard`) refuses the run before the first test, with exit 2, unless the main connection is **the declared disposable server** and its database is one the run owns.
2. **Disposable-server tests.** ContentRevision concurrency, the database snapshot and upgrade tests, and the installer unknown-database case create and drop their own schemas through `Tests\Support\DisposableMySql`.

Both kinds use the same declaration. There is **no default host, port or user**.

| Variable | Meaning |
|---|---|
| `TNCMS_TEST_MYSQL_DISPOSABLE` | the marker schema name, `tncms_disposable_<run>` |
| `TNCMS_TEST_MYSQL_DISPOSABLE_TOKEN` | the token the harness wrote into the marker's owner row (16-128 chars `[A-Za-z0-9_-]`) |
| `TNCMS_TEST_MYSQL_HOST`, `_PORT`, `_USER` (required), `_PASSWORD` | the disposable server |
| `TNCMS_TEST_MYSQL_ALLOW_SCHEMAS` | other schemas the run owns there, comma-separated; **must include the main connection's database** |
| `TNCMS_TEST_MARIADB_*` | the same set again, for the MariaDB engine cases of `DatabaseSnapshotEngineCompatibilityTest` |

### Harness markers (required)

Ownership is proven by a row the harness writes, not by a naming convention. On the disposable server, **before the run**:

```sql
CREATE DATABASE tncms_disposable_<run>;
CREATE TABLE tncms_disposable_<run>.tncms_disposable_owner (token VARCHAR(128) NOT NULL);
INSERT INTO tncms_disposable_<run>.tncms_disposable_owner VALUES ('<random token>');
```

Then export the variables above, using the same token.

Before any write, the server is refused in each of these cases:
- the marker schema is missing;
- the owner table is missing, or does not hold exactly that one token;
- the server holds a schema the run does not own. A schema is owned if it is a system schema, the marker, one listed in `_ALLOW_SCHEMAS`, or a test-family prefix: `cdq_scr1_`, `tncms_c19_`, `tncms_dbsnap_`, `tncms_mgrst_`, `tncms_upgtx_`, `tncms_upgwin_`.

Every refusal message names what is missing and points here.

### This host's port 3306 is never a test server

Any spelling of this machine's port 3306 is refused **before connecting**. That covers `127.0.0.1`, `127.1`, `0x7f.1`, `2130706433`, `localhost`, `::1`, `[::1]`, `0.0.0.0`, `::ffff:127.0.0.1`, `host.docker.internal`, the machine name and local interface addresses, as well as `03306`. Use a throwaway container on another port or on a private Docker network.

Example (container network):

```
docker run -d --name p03bh2-db --network <net> --network-alias db -e MYSQL_ALLOW_EMPTY_PASSWORD=yes -e MYSQL_DATABASE=suite_t mysql:8.4.3
# create the marker + owner row as above, then run with:
DB_CONNECTION=mysql DB_HOST=db DB_PORT=3306 DB_DATABASE=suite_t DB_USERNAME=root DB_PASSWORD= \
TNCMS_TEST_MYSQL_HOST=db TNCMS_TEST_MYSQL_PORT=3306 TNCMS_TEST_MYSQL_USER=root TNCMS_TEST_MYSQL_PASSWORD= \
TNCMS_TEST_MYSQL_DISPOSABLE=tncms_disposable_<run> TNCMS_TEST_MYSQL_DISPOSABLE_TOKEN=<token> \
TNCMS_TEST_MYSQL_ALLOW_SCHEMAS=suite_t vendor/bin/phpunit
```

The guard checks the main connection as resolved at start-up. A test that switches the default connection at runtime is responsible for its own target. The existing ones point at a closed port, or at a declared disposable server.

## Public and private test layouts

- The **public** line runs without the private upgrade suite (`tests/Feature/Upgrade/**` beyond its two public files, and `tools/distribution`). The public Update tests that need a real upgrade package, and the installer artifact-hygiene tests that need the private verifier, **skip** with that reason. `tests/bootstrap.php` aliases `Tests\Support\PrivateUpgradeFixturesAbsent` for the missing trait.
- The **private** line adds the private suite and its runtime copy of `tools/distribution`, and runs every test, including those.
- Never copy private tests or `tools/` into a public artifact.

## Order

Run full suites in `phpunit.xml` order (`vendor/bin/phpunit` with no path). With `phpunit tests`, MariaDB re-runs `migrate:fresh` before most tests (TD-H1-ORDER-1).
