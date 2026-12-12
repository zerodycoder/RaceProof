<?php

declare(strict_types=1);

namespace RaceProof\Laravel\Tests\Integration;

use Illuminate\Console\Command;
use Symfony\Component\Process\Process;

final class MakeRaceTestCommandTest extends TestCase
{
    private string $workspace;

    protected function setUp(): void
    {
        parent::setUp();

        $this->workspace = dirname(__DIR__, 2).'/build/make-race-test-tests/'.bin2hex(random_bytes(8));
        $this->app['config']->set('raceproof.scaffolding.test_path', $this->workspace.'/tests/Feature');
    }

    protected function tearDown(): void
    {
        $this->removeDirectory($this->workspace);

        parent::tearDown();
    }

    public function test_make_race_test_generates_real_phpunit_and_pest_tests_without_fake_assertions(): void
    {
        $phpunitPath = $this->workspace.'/tests/Feature/InventoryRaceTest.php';
        $pestPath = $this->workspace.'/tests/Feature/WalletRaceTest.php';

        $this->artisan('make:race-test', [
            'name' => 'InventoryRace',
            'uri' => '/api/checkout',
            '--participants' => '4',
        ])
            ->expectsOutputToContain('Created')
            ->expectsOutputToContain('php artisan test --filter=InventoryRaceTest')
            ->assertExitCode(Command::SUCCESS);

        $this->artisan('make:race-test', [
            'name' => 'WalletRaceTest',
            'uri' => '/api/wallet/debit',
            '--pest' => true,
        ])->assertExitCode(Command::SUCCESS);

        $phpunit = file_get_contents($phpunitPath);
        $pest = file_get_contents($pestPath);

        self::assertIsString($phpunit);
        self::assertIsString($pest);
        self::assertStringContainsString('final class InventoryRaceTest', $phpunit);
        self::assertStringContainsString('->participants(4)', $phpunit);
        self::assertStringContainsString("->postJson('/api/checkout')", $phpunit);
        self::assertStringContainsString('->assertNoServerErrors()', $phpunit);
        self::assertStringNotContainsString('addToAssertionCount', $phpunit);
        self::assertStringNotContainsString('assertTrue(true)', $phpunit);
        self::assertStringNotContainsString('use function RaceProof\\Laravel\\race', $phpunit);
        self::assertStringContainsString("it('finishes concurrent requests", $pest);
        self::assertStringNotContainsString('use function RaceProof\\Laravel\\race', $pest);
        self::assertSame(0, $this->lint($phpunitPath));
        self::assertSame(0, $this->lint($pestPath));
    }

    public function test_make_race_test_rejects_unsafe_input_and_does_not_replace_without_force(): void
    {
        $arguments = [
            'name' => 'InventoryRace',
            'uri' => '/api/checkout',
        ];

        $this->artisan('make:race-test', $arguments)->assertExitCode(Command::SUCCESS);
        $this->artisan('make:race-test', $arguments)
            ->expectsOutputToContain('already exists')
            ->assertExitCode(Command::FAILURE);
        $this->artisan('make:race-test', [
            'name' => '../Escape',
            'uri' => '/api/checkout',
        ])->assertExitCode(Command::INVALID);
        $this->artisan('make:race-test', [
            'name' => 'UnsafeUri',
            'uri' => "https://example.test/\nInjected",
        ])->assertExitCode(Command::INVALID);
        $this->artisan('make:race-test', [
            'name' => 'NullByteUri',
            'uri' => "/api/checkout\0hidden",
        ])->assertExitCode(Command::INVALID);
        $this->artisan('make:race-test', [
            'name' => 'BadParticipants',
            'uri' => '/api/checkout',
            '--participants' => '101',
        ])->assertExitCode(Command::INVALID);

        self::assertFileDoesNotExist($this->workspace.'/Escape.php');
    }

    private function lint(string $path): int
    {
        $process = new Process([PHP_BINARY, '-l', $path]);
        $process->run();

        return $process->getExitCode() ?? 1;
    }

    private function removeDirectory(string $directory): void
    {
        if (! is_dir($directory)) {
            return;
        }

        $entries = scandir($directory);

        if ($entries === false) {
            return;
        }

        foreach ($entries as $entry) {
            if ($entry === '.' || $entry === '..') {
                continue;
            }

            $path = $directory.'/'.$entry;
            is_dir($path) ? $this->removeDirectory($path) : @unlink($path);
        }

        @rmdir($directory);
    }
}
