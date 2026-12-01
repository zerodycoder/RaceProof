# Isolated Laravel consumer acceptance

RaceProof includes a
[small Laravel 12 application](../tests/ConsumerApp/README.md) to test the package exactly where
developer experience failures tend to hide: outside the package's own
Testbench bootstrap and Composer autoloader.

Run the complete acceptance workflow from the repository root:

```bash
composer consumer:check
```

The consumer has a separate Composer dependency graph, application key,
bootstrap, routes, users, Sanctum tokens, file sessions, SQLite application and
queue databases, optional Redis queue connection, and storage. Composer package
discovery must register RaceProof; the application does not register its
provider manually.

The feature test drives real worker processes through session, legacy token,
Sanctum, and explicit participant identity modes. It also exercises participant
request overrides and bootstrap state, proves a coupon can be claimed only
once by three simultaneous HTTP participants and by three native queued jobs,
runs the report/Studio/scaffolding commands, boots Doctor through a separate
Laravel CLI process, and requests the Studio HTML and JSON endpoints. The Redis
CI job repeats the queued invariant on a real Redis service and retains a
bounded payload-free evidence artifact.

CI installs the consumer before installing the root package's development
dependencies. That ordering prevents the package's own `vendor` directory or
Testbench bootstrap from accidentally making the acceptance test pass.

## Fresh skeleton acceptance

The consumer application pins Laravel 12, so it cannot notice when a newly
created application resolves dependencies RaceProof does not accept yet. A
second check covers that gap:

```bash
composer skeleton:check
```

It creates the newest `laravel/laravel` 13 skeleton under `build/skeleton`,
requires both packages from this checkout with the constraints the
[five-minute guide](five-minute-guide.md) documents, and updates only those two
packages, so a conflict with the skeleton's locked dependencies fails exactly as
it would for a new user. It then runs `raceproof:install`, migrates a disposable
allowlisted SQLite file and a separate SQLite queue database, runs Doctor's
self-test, and executes the five-minute guide's broken and fixed overselling
races from the [skeleton overlay](../tests/SkeletonApp/README.md). On PHP 8.4 or
newer it also runs the [queue race guide](queue-races.md)'s broken and fixed
coupon races; older PHP cannot start immediate SQLite transactions, so those two
are skipped there. Everything runs with `--fail-on-risky`, so a race-only test
must record its race assertions.
The final step verifies the JUnit result, that both packages were installed from
the checkout rather than Packagist, and that PHP 8.4 or newer resolved Symfony
Process 8 while older PHP resolved Symfony Process 7. CI runs it on PHP 8.3 and
8.5 without installing the root development dependencies.

This is synthetic first-party acceptance evidence. It improves release
confidence and developer experience, but it is intentionally not counted as
external beta adoption or a real-world case study.
