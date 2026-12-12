<?php

declare(strict_types=1);

/*
 * Helper steps for `composer skeleton:check`, which installs this checkout into
 * a brand-new laravel/laravel application exactly as docs/getting-started.md
 * instructs. It deliberately does not load this repository's vendor directory:
 * the skeleton must resolve its own dependency graph.
 */

use RaceProof\ReleaseTools\Release;

require __DIR__.'/../release/Release.php';

const SKELETON_OVERLAY = [
    'app/Jobs/RedeemCoupon.php',
    'app/Jobs/RedeemCouponBroken.php',
    'app/Models/Coupon.php',
    'app/Models/CouponRedemption.php',
    'database/migrations/2026_01_01_000000_create_overselling_tables.php',
    'database/migrations/2026_01_02_000000_create_coupon_tables.php',
    'tests/Feature/CouponQueueRaceTest.php',
    'tests/Feature/OversellingRaceTest.php',
];

/** Getting-started guide races; they run on every supported PHP version. */
const SKELETON_HTTP_TESTS = [
    'test_the_atomic_claim_prevents_overselling',
    'test_the_broken_endpoint_oversells_the_final_unit',
];

/** Queue race guide races; SQLite queue races need immediate transactions (PHP 8.4+). */
const SKELETON_QUEUE_TESTS = [
    'test_the_atomic_claim_redeems_the_coupon_once',
    'test_the_broken_job_redeems_the_coupon_three_times',
];

const SKELETON_QUEUE_CONNECTION = <<<'PHP'

        'raceproof_queue' => [
            'driver' => 'sqlite',
            'database' => env('RACEPROOF_QUEUE_DATABASE'),
            'prefix' => '',
            'foreign_key_constraints' => true,
            'busy_timeout' => 10000,
            'journal_mode' => 'WAL',
            'transaction_mode' => 'IMMEDIATE',
        ],

PHP;

const SKELETON_QUEUE = <<<'PHP'

        'raceproof_database' => [
            'driver' => 'database',
            'connection' => 'raceproof_queue',
            'table' => 'jobs',
            'queue' => 'default',
            'retry_after' => 30,
            'after_commit' => false,
        ],

PHP;

$root = dirname(__DIR__, 2);
$skeleton = $root.'/build/skeleton';
$mode = Release::argument(1);

try {
    if ($mode === 'reset') {
        skeletonReset($root, $skeleton);
    } elseif ($mode === 'configure') {
        skeletonConfigure($root, $skeleton);
    } elseif ($mode === 'verify') {
        skeletonVerify($root, $skeleton);
    } else {
        throw new RuntimeException('Usage: php tools/skeleton/check.php reset|configure|verify');
    }
} catch (Throwable $exception) {
    fwrite(STDERR, $exception->getMessage()."\n");
    exit(1);
}

function skeletonReset(string $root, string $skeleton): void
{
    if (! file_exists($skeleton) && ! is_link($skeleton)) {
        return;
    }

    $build = realpath($root.'/build');
    $target = $build === false ? null : $build.DIRECTORY_SEPARATOR.'skeleton';

    if ($target === null || realpath($skeleton) !== $target || is_link($skeleton)) {
        throw new RuntimeException("Refusing to remove {$skeleton}: it is not a real directory inside build/.");
    }

    skeletonRemoveTree($target);
}

/**
 * Removes a tree without descending into symlinks or Windows junctions.
 * Composer links this checkout into the skeleton's vendor directory, so
 * following a link would delete the repository itself. PHP reports a Windows
 * junction as neither a link nor a directory, so an entry is treated as real
 * only when it resolves to its own canonical path.
 */
function skeletonRemoveTree(string $path): void
{
    $parent = realpath(dirname($path));
    $canonical = $parent === false ? null : $parent.DIRECTORY_SEPARATOR.basename($path);
    $real = $canonical !== null && realpath($path) === $canonical && ! is_link($path);

    if ($real && is_dir($path)) {
        $entries = scandir($path);

        if ($entries === false) {
            throw new RuntimeException("Unable to list {$path}.");
        }

        foreach ($entries as $entry) {
            if ($entry !== '.' && $entry !== '..') {
                skeletonRemoveTree($path.DIRECTORY_SEPARATOR.$entry);
            }
        }

        if (! rmdir($path)) {
            throw new RuntimeException("Unable to remove directory {$path}.");
        }

        return;
    }

    if ($real && is_file($path)) {
        if (! unlink($path)) {
            throw new RuntimeException("Unable to remove file {$path}.");
        }

        return;
    }

    // A symlink or junction: remove the link itself, never its target.
    if (! @rmdir($path) && ! @unlink($path)) {
        throw new RuntimeException("Unable to remove link {$path}.");
    }
}

function skeletonConfigure(string $root, string $skeleton): void
{
    $version = skeletonCheckoutVersion($root);
    $constraint = Release::runtimeConstraint($version);

    $manifestPath = $skeleton.'/composer.json';
    $manifest = skeletonLoadJson($manifestPath);
    $repositories = $manifest['repositories'] ?? [];
    $require = $manifest['require'] ?? null;
    $requireDev = $manifest['require-dev'] ?? null;

    if (! is_array($repositories) || ! array_is_list($repositories) || ! is_array($require) || ! is_array($requireDev)) {
        throw new RuntimeException('The fresh skeleton composer.json has an unexpected shape.');
    }

    if (array_key_exists('raceproof/runtime', $require) || array_key_exists('raceproof/laravel', $requireDev)) {
        throw new RuntimeException('The fresh skeleton already requires RaceProof.');
    }

    $repositories[] = [
        'type' => 'path',
        'url' => '../../runtime',
        'options' => ['symlink' => true, 'versions' => ['raceproof/runtime' => $version]],
    ];
    $repositories[] = [
        'type' => 'path',
        'url' => '../../',
        'options' => ['symlink' => true, 'versions' => ['raceproof/laravel' => $version]],
    ];
    $require['raceproof/runtime'] = $constraint;
    $requireDev['raceproof/laravel'] = $constraint;
    $manifest['repositories'] = $repositories;
    $manifest['require'] = $require;
    $manifest['require-dev'] = $requireDev;
    Release::writeJson($manifestPath, $manifest);

    $bootstrapPath = $skeleton.'/bootstrap/app.php';
    $bootstrap = skeletonRead($bootstrapPath);
    $webRoutes = "web: __DIR__.'/../routes/web.php',";

    if (substr_count($bootstrap, $webRoutes) !== 1 || str_contains($bootstrap, 'routes/api.php')) {
        throw new RuntimeException('The fresh skeleton bootstrap/app.php no longer has the expected withRouting() shape.');
    }

    skeletonWrite($bootstrapPath, str_replace(
        $webRoutes,
        $webRoutes."\n        api: __DIR__.'/../routes/api.php',",
        $bootstrap,
    ));

    skeletonCopy($root.'/examples/overselling/routes.php', $skeleton.'/routes/api.php');

    foreach (SKELETON_OVERLAY as $relative) {
        skeletonCopy($root.'/tests/SkeletonApp/'.$relative, $skeleton.'/'.$relative);
    }

    // The queue race guide uses a dedicated queue database and connection.
    skeletonInsertConnection($skeleton.'/config/database.php', SKELETON_QUEUE_CONNECTION);
    skeletonInsertConnection($skeleton.'/config/queue.php', SKELETON_QUEUE);

    // RaceProof workers are separate processes, so they cannot share the
    // skeleton's default in-memory test database.
    $phpunitPath = $skeleton.'/phpunit.xml';
    $phpunit = preg_replace(
        '#^[ \t]*<env name="DB_(?:CONNECTION|DATABASE)" value="[^"]*"\s*/>\R#m',
        '',
        skeletonRead($phpunitPath),
    );

    if (! is_string($phpunit) || str_contains($phpunit, ':memory:')) {
        throw new RuntimeException('The fresh skeleton phpunit.xml still forces an in-memory database.');
    }

    skeletonWrite($phpunitPath, $phpunit);

    if (preg_match('/^APP_KEY=(base64:[A-Za-z0-9+\/=]+)\r?$/m', skeletonRead($skeleton.'/.env'), $key) !== 1) {
        throw new RuntimeException('The fresh skeleton .env has no generated APP_KEY.');
    }

    $databaseDirectory = realpath($skeleton.'/database');

    if ($databaseDirectory === false) {
        throw new RuntimeException('The fresh skeleton has no database directory.');
    }

    $database = $databaseDirectory.DIRECTORY_SEPARATOR.'raceproof_test.sqlite';
    $queueDatabase = $databaseDirectory.DIRECTORY_SEPARATOR.'raceproof_queue.sqlite';

    foreach ([$database, $queueDatabase] as $path) {
        if (str_contains($path, "'") || str_contains($path, ',')) {
            throw new RuntimeException("The disposable database path cannot be written to .env.testing safely: {$path}");
        }

        skeletonWrite($path, '');
    }

    skeletonWrite($skeleton.'/.env.testing', implode("\n", [
        'APP_NAME=Laravel',
        'APP_ENV=testing',
        'APP_KEY='.$key[1],
        'APP_DEBUG=true',
        'DB_CONNECTION=sqlite',
        "DB_DATABASE='{$database}'",
        "RACEPROOF_QUEUE_DATABASE='{$queueDatabase}'",
        'RACEPROOF_ENABLED=true',
        'RACEPROOF_REQUIRE_DATABASE_ALLOWLIST=true',
        "RACEPROOF_ALLOWED_DATABASES='{$database},{$queueDatabase}'",
    ])."\n");

    echo "Configured the fresh skeleton to require raceproof/runtime and raceproof/laravel {$constraint} from this checkout.\n";
}

function skeletonVerify(string $root, string $skeleton): void
{
    $version = skeletonCheckoutVersion($root);
    $packages = skeletonLockedPackages($skeleton.'/composer.lock');

    foreach (['raceproof/runtime', 'raceproof/laravel'] as $name) {
        $package = $packages[$name] ?? null;
        $dist = is_array($package) ? ($package['dist'] ?? null) : null;

        if (! is_array($package) || ($package['version'] ?? null) !== $version || ! is_array($dist) || ($dist['type'] ?? null) !== 'path') {
            throw new RuntimeException("The skeleton did not install {$name} {$version} from this checkout.");
        }
    }

    $process = skeletonPackageVersion($packages, 'symfony/process');
    $framework = skeletonPackageVersion($packages, 'laravel/framework');
    $expectedMajor = PHP_VERSION_ID >= 80400 ? 8 : 7;

    if (preg_match('/^v?(\d+)\./', $process, $major) !== 1 || (int) $major[1] !== $expectedMajor) {
        throw new RuntimeException(sprintf(
            'Expected symfony/process %d.x on PHP %s, resolved %s. The job no longer exercises the intended Symfony Process major.',
            $expectedMajor,
            PHP_VERSION,
            $process,
        ));
    }

    $document = new DOMDocument;

    if (! @$document->load($skeleton.'/junit.xml')) {
        throw new RuntimeException('The skeleton JUnit report is missing or malformed.');
    }

    $xpath = new DOMXPath($document);
    $cases = $xpath->query('//testcase');
    $passed = [];
    $skipped = [];

    if ($cases === false) {
        throw new RuntimeException('The skeleton JUnit report cannot be queried.');
    }

    foreach ($cases as $case) {
        if (! $case instanceof DOMElement) {
            continue;
        }

        $name = $case->getAttribute('name');
        $failures = $xpath->query('failure|error', $case);
        $skips = $xpath->query('skipped', $case);

        if ($failures === false || $skips === false || $failures->length !== 0) {
            throw new RuntimeException("Skeleton test {$name} did not pass.");
        }

        if ($skips->length !== 0) {
            $skipped[] = $name;

            continue;
        }

        // Race assertions must reach PHPUnit's counter, or race-only tests are risky.
        if ((int) $case->getAttribute('assertions') < 1) {
            throw new RuntimeException("Skeleton test {$name} recorded no assertions.");
        }

        $passed[] = $name;
    }

    sort($passed);
    sort($skipped);
    $queueRaces = PHP_VERSION_ID >= 80400;
    $expectedPassed = $queueRaces ? [...SKELETON_QUEUE_TESTS, ...SKELETON_HTTP_TESTS] : SKELETON_HTTP_TESTS;
    sort($expectedPassed);
    $expectedSkipped = $queueRaces ? [] : SKELETON_QUEUE_TESTS;

    if ($passed !== $expectedPassed || $skipped !== $expectedSkipped) {
        throw new RuntimeException(sprintf(
            'The skeleton ran unexpected tests: passed [%s], skipped [%s].',
            implode(', ', $passed),
            implode(', ', $skipped),
        ));
    }

    echo sprintf(
        "Fresh Laravel %s skeleton on PHP %s resolved symfony/process %s and passed the getting-started guide races%s.\n",
        $framework,
        PHP_VERSION,
        $process,
        $queueRaces ? ' and the queue race guide races' : '; the queue race guide races need PHP 8.4+ and were skipped',
    );
}

/** Adds a named connection at the top of a fresh skeleton config file's `connections` array. */
function skeletonInsertConnection(string $path, string $connection): void
{
    $pattern = "/^    'connections' => \\[\\R/m";
    $contents = skeletonRead($path);

    if (preg_match_all($pattern, $contents) !== 1) {
        throw new RuntimeException("The fresh skeleton {$path} no longer has the expected connections array.");
    }

    $updated = preg_replace_callback($pattern, static fn (array $match): string => $match[0].$connection, $contents, 1);

    if (! is_string($updated)) {
        throw new RuntimeException("Unable to add a connection to {$path}.");
    }

    skeletonWrite($path, $updated);
}

function skeletonCheckoutVersion(string $root): string
{
    $manifest = skeletonLoadJson($root.'/composer.json');
    $repositories = $manifest['repositories'] ?? null;
    $runtime = is_array($repositories) ? ($repositories[0] ?? null) : null;
    $options = is_array($runtime) ? ($runtime['options'] ?? null) : null;
    $versions = is_array($options) ? ($options['versions'] ?? null) : null;
    $version = is_array($versions) ? ($versions['raceproof/runtime'] ?? null) : null;

    if (! is_array($runtime) || ($runtime['url'] ?? null) !== 'runtime' || ! is_string($version)) {
        throw new RuntimeException('composer.json does not declare the runtime path repository version.');
    }

    Release::version($version);

    return $version;
}

/** @return array<string, array<mixed>> */
function skeletonLockedPackages(string $path): array
{
    $lock = skeletonLoadJson($path);
    $packages = [];

    foreach (['packages', 'packages-dev'] as $section) {
        $list = $lock[$section] ?? null;

        if (! is_array($list)) {
            throw new RuntimeException("{$path} has no {$section} list.");
        }

        foreach ($list as $package) {
            $name = is_array($package) ? ($package['name'] ?? null) : null;

            if (is_array($package) && is_string($name)) {
                $packages[$name] = $package;
            }
        }
    }

    return $packages;
}

/** @param array<string, array<mixed>> $packages */
function skeletonPackageVersion(array $packages, string $name): string
{
    $version = ($packages[$name] ?? [])['version'] ?? null;

    if (! is_string($version)) {
        throw new RuntimeException("The skeleton lock file does not contain {$name}.");
    }

    return $version;
}

/** @return array<string, mixed> */
function skeletonLoadJson(string $path): array
{
    $decoded = json_decode(skeletonRead($path), true, 512, JSON_THROW_ON_ERROR);

    if (! is_array($decoded) || array_is_list($decoded)) {
        throw new RuntimeException("{$path} is not a JSON object.");
    }

    /** @var array<string, mixed> $decoded */
    return $decoded;
}

function skeletonRead(string $path): string
{
    $contents = is_file($path) ? file_get_contents($path) : false;

    if (! is_string($contents)) {
        throw new RuntimeException("Unable to read {$path}.");
    }

    return $contents;
}

function skeletonWrite(string $path, string $contents): void
{
    if (file_put_contents($path, $contents, LOCK_EX) === false) {
        throw new RuntimeException("Unable to write {$path}.");
    }
}

function skeletonCopy(string $source, string $destination): void
{
    if (file_exists($destination)) {
        throw new RuntimeException("Refusing to overwrite {$destination} in the fresh skeleton.");
    }

    $directory = dirname($destination);

    if (! is_dir($directory) && ! mkdir($directory, 0777, true)) {
        throw new RuntimeException("Unable to create {$directory}.");
    }

    skeletonWrite($destination, skeletonRead($source));
}
