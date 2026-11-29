<?php

declare(strict_types=1);

namespace RaceProof\Laravel\Tests\Unit;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use RaceProof\Laravel\Exceptions\RaceProofException;
use RaceProof\Laravel\Remote\RemoteWorkerConfiguration;

final class RemoteWorkerConfigurationTest extends TestCase
{
    public function test_it_routes_participants_deterministically_across_registered_agents(): void
    {
        $config = $this->config(agents: ['agent-a', 'agent-b']);

        self::assertSame('agent-a', $config->agentFor('p1'));
        self::assertSame('agent-b', $config->agentFor('p2'));
        self::assertSame('agent-a', $config->agentFor('p3'));
        self::assertSame('agent-b', $config->agentFor('p100'));
        self::assertSame(300_000, $config->retentionMilliseconds());
        $config->assertAgent('agent-b');
    }

    /** @return iterable<string, array{array<string, mixed>}> */
    public static function invalidConfiguration(): iterable
    {
        yield 'connection URL' => [['connection' => 'redis://secret@example.test']];
        yield 'namespace whitespace' => [['namespace' => 'remote controls']];
        yield 'short secret' => [['secret' => 'too-short']];
        yield 'control character secret' => [['secret' => str_repeat('a', 31)."\n"]];
        yield 'no agents' => [['agents' => []]];
        yield 'duplicate agents' => [['agents' => ['agent-a', 'agent-a']]];
        yield 'invalid agent' => [['agents' => ['../../agent']]];
        yield 'message TTL' => [['messageTtlMs' => 999]];
        yield 'clock skew' => [['maxClockSkewMs' => 15_000]];
        yield 'poll interval' => [['pollIntervalMs' => 0]];
        yield 'state TTL' => [['stateTtlSeconds' => 59]];
        yield 'heartbeat TTL' => [['heartbeatTtlMs' => 1_000, 'pollIntervalMs' => 1_000]];
        yield 'heartbeat safety margin' => [['heartbeatTtlMs' => 2_999, 'pollIntervalMs' => 1_000]];
        yield 'shutdown timeout' => [['shutdownTimeoutMs' => 10_001]];
        yield 'concurrency' => [['maxConcurrency' => 0]];
        yield 'message bytes' => [['controlMessageBytes' => 511]];
        yield 'output bytes' => [['outputBytes' => 65_537]];
        yield 'clock synchronization RTT' => [['clockSyncMaxRttMs' => 0]];
        yield 'pending controls' => [['maxPendingControls' => 10_001]];
    }

    /** @param array<string, mixed> $override */
    #[DataProvider('invalidConfiguration')]
    public function test_it_rejects_invalid_configuration_without_echoing_values(array $override): void
    {
        $secret = 'redis://raceproof:super-secret@example.test';

        try {
            $this->config(...$override);
            self::fail('Expected remote worker configuration to be rejected.');
        } catch (RaceProofException $exception) {
            self::assertStringContainsString('configuration is invalid', $exception->getMessage());
            self::assertStringNotContainsString($secret, $exception->getMessage());
            self::assertStringNotContainsString('super-secret', $exception->getMessage());
        }
    }

    public function test_it_rejects_unknown_agents_and_participant_identifiers(): void
    {
        $config = $this->config();

        foreach (
            [
                fn () => $config->assertAgent('agent-b'),
                fn () => $config->agentFor('admin'),
                fn () => $config->agentFor('p0'),
                fn () => $config->agentFor('p101'),
            ] as $operation
        ) {
            try {
                $operation();
                self::fail('Expected identifier validation to fail.');
            } catch (RaceProofException) {
                self::assertTrue(true);
            }
        }
    }

    public function test_participants_wrap_round_robin_across_three_agents(): void
    {
        $config = $this->config(agents: ['agent-a', 'agent-b', 'agent-c']);

        self::assertSame(
            ['agent-a', 'agent-b', 'agent-c', 'agent-a', 'agent-a'],
            array_map($config->agentFor(...), ['p1', 'p2', 'p3', 'p4', 'p100']),
        );
    }

    /** @return iterable<string, array{array<string, mixed>, string|null}> */
    public static function boundaries(): iterable
    {
        $ranges = [
            'messageTtlMs' => [1_000, 60_000, 'message TTL', ['maxClockSkewMs' => 0]],
            'maxClockSkewMs' => [0, 5_000, 'clock skew', []],
            'pollIntervalMs' => [1, 1_000, 'poll interval', []],
            'stateTtlSeconds' => [60, 604_800, 'state TTL', []],
            'heartbeatTtlMs' => [1_000, 60_000, 'heartbeat TTL', []],
            'shutdownTimeoutMs' => [100, 10_000, 'shutdown timeout', []],
            'maxConcurrency' => [1, 100, 'agent concurrency', []],
            'controlMessageBytes' => [512, 8_192, 'control message byte limit', []],
            'outputBytes' => [0, 65_536, 'output byte limit', []],
            'clockSyncMaxRttMs' => [1, 1_000, 'clock synchronization RTT', []],
            'maxPendingControls' => [1, 10_000, 'pending control limit', []],
        ];

        foreach ($ranges as $parameter => [$minimum, $maximum, $name, $context]) {
            $error = "RaceProof remote {$name} configuration is invalid.";

            yield "{$parameter} minimum" => [[...$context, $parameter => $minimum], null];
            yield "{$parameter} below minimum" => [[...$context, $parameter => $minimum - 1], $error];
            yield "{$parameter} maximum" => [[...$context, $parameter => $maximum], null];
            yield "{$parameter} above maximum" => [[...$context, $parameter => $maximum + 1], $error];
        }

        $secretError = 'RaceProof remote authentication secret configuration is invalid.';
        yield 'secret of 32 bytes' => [['secret' => str_repeat('s', 32)], null];
        yield 'secret of 31 bytes' => [['secret' => str_repeat('s', 31)], $secretError];
        yield 'secret of 1024 bytes' => [['secret' => str_repeat('s', 1_024)], null];
        yield 'secret of 1025 bytes' => [['secret' => str_repeat('s', 1_025)], $secretError];

        $agents = array_map(static fn (int $index): string => "agent-{$index}", range(1, 33));
        yield '32 agents' => [['agents' => array_slice($agents, 0, 32)], null];
        yield '33 agents' => [['agents' => $agents], 'RaceProof remote agent configuration is invalid.'];

        $timingError = 'RaceProof remote timing configuration is invalid.';
        yield 'clock skew equal to the message TTL' => [['messageTtlMs' => 5_000, 'maxClockSkewMs' => 5_000], $timingError];
        yield 'clock skew just below the message TTL' => [['messageTtlMs' => 5_000, 'maxClockSkewMs' => 4_999], null];
        yield 'heartbeat exactly three polls' => [['pollIntervalMs' => 1_000, 'heartbeatTtlMs' => 3_000], null];
        yield 'heartbeat just under three polls' => [['pollIntervalMs' => 1_000, 'heartbeatTtlMs' => 2_999], $timingError];
    }

    /**
     * Inclusive bounds must be accepted and the first value outside them rejected
     * by that bound's own check, not by a later one.
     *
     * @param  array<string, mixed>  $override
     */
    #[DataProvider('boundaries')]
    public function test_each_limit_is_inclusive_and_rejected_by_its_own_check(array $override, ?string $error): void
    {
        if ($error === null) {
            $config = $this->config(...$override);

            foreach ($override as $property => $value) {
                self::assertSame($value, $config->{$property});
            }

            return;
        }

        $this->expectException(RaceProofException::class);
        $this->expectExceptionMessage($error);

        $this->config(...$override);
    }

    /**
     * @param  list<string>  $agents
     */
    private function config(
        string $connection = 'default',
        string $namespace = 'raceproof:remote',
        ?string $secret = null,
        array $agents = ['agent-a'],
        int $messageTtlMs = 15_000,
        int $maxClockSkewMs = 2_000,
        int $pollIntervalMs = 5,
        int $stateTtlSeconds = 300,
        int $heartbeatTtlMs = 5_000,
        int $shutdownTimeoutMs = 2_000,
        int $maxConcurrency = 8,
        int $controlMessageBytes = 2_048,
        int $outputBytes = 4_096,
        int $clockSyncMaxRttMs = 100,
        int $maxPendingControls = 1_000,
    ): RemoteWorkerConfiguration {
        return new RemoteWorkerConfiguration(
            $connection,
            $namespace,
            $secret ?? str_repeat('raceproof-', 4),
            $agents,
            $messageTtlMs,
            $maxClockSkewMs,
            $pollIntervalMs,
            $stateTtlSeconds,
            $heartbeatTtlMs,
            $shutdownTimeoutMs,
            $maxConcurrency,
            $controlMessageBytes,
            $outputBytes,
            $clockSyncMaxRttMs,
            $maxPendingControls,
        );
    }
}
