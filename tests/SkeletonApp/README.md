# Fresh skeleton acceptance overlay

These files are copied into a brand-new `laravel/laravel` application by
`composer skeleton:check`. Unlike the pinned [consumer app](../ConsumerApp/README.md),
the skeleton is created from the newest Laravel 13 release on every run, so it
catches dependency drift that a committed application cannot: a new skeleton
can resolve newer framework, Symfony, or PHPUnit majors than the ones this
repository was last tested against.

The check follows the [getting-started guide](../../docs/getting-started.md) and
the [queue race guide](../../docs/queues.md) with the documented install
constraints and without `--with-all-dependencies`:

1. create the skeleton and point Composer at this checkout's two packages;
2. update only `raceproof/runtime` and `raceproof/laravel`, exactly as
   `composer require` would;
3. run `raceproof:install`, migrate a disposable file-backed SQLite database
   and a separate SQLite queue database (WAL, immediate transactions), allowlist
   only those two, and run Doctor's self-test;
4. run the getting-started guide's broken and fixed overselling races and, on PHP
   8.4 or newer, the queue guide's broken and fixed coupon races, all with
   `--fail-on-risky`; then verify the JUnit result, that each race test recorded
   assertions, that the queue races were skipped only on older PHP, and the
   resolved `symfony/process` major for the running PHP version.

The published [overselling example](../../examples/overselling/routes.php)
becomes the skeleton's `routes/api.php`; it is not duplicated here. The coupon
models, jobs, migration and test repeat the queue guide's code, so a change to
one must be made to the other.
