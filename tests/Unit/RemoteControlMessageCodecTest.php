<?php

declare(strict_types=1);

namespace RaceProof\Laravel\Tests\Unit;

use Closure;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use RaceProof\Laravel\Exceptions\RaceProofException;
use RaceProof\Laravel\Remote\RemoteControlMessage;
use RaceProof\Laravel\Remote\RemoteControlMessageCodec;
use RaceProof\Laravel\Remote\RemoteWorkerConfiguration;
use RaceProof\Laravel\Tests\Support\ControlledWorkerControlClock;

final class RemoteControlMessageCodecTest extends TestCase
{
    private const RUN_ID = 'aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa';

    private const LONG_AGENT = 'aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa';

    /** A 14-digit clock, so the byte-limit envelopes clear the 512-byte configuration minimum. */
    private const LONG_NOW = 10_000_000_000_000;

    public function test_it_round_trips_a_canonical_signed_message_without_serializing_the_secret(): void
    {
        $secret = self::authenticationSecret();
        $clock = new ControlledWorkerControlClock;
        $codec = new RemoteControlMessageCodec($this->config(secret: $secret), $clock);
        $message = new RemoteControlMessage(
            'bbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbb',
            $clock->nowMs,
            $clock->nowMs + 15_000,
            RemoteControlMessage::ACTION_START,
            'agent-a',
            self::RUN_ID,
            'p100',
        );

        $encoded = $codec->encode($message);
        $decoded = $codec->decode($encoded, 'agent-a');

        self::assertSame($message->messageId, $decoded->messageId);
        self::assertSame(RemoteControlMessage::ACTION_START, $decoded->action);
        self::assertSame('p100', $decoded->participantId);
        self::assertStringNotContainsString($secret, $encoded);
        self::assertSame(
            [
                'schema_version',
                'namespace',
                'message_id',
                'issued_at_ms',
                'expires_at_ms',
                'action',
                'agent_id',
                'run_id',
                'participant_id',
                'signature',
            ],
            array_keys(json_decode($encoded, true, 8, JSON_THROW_ON_ERROR)),
        );
    }

    public function test_it_issues_random_bounded_messages_from_the_injected_clock(): void
    {
        $clock = new ControlledWorkerControlClock;
        $codec = new RemoteControlMessageCodec($this->config(), $clock);

        $first = $codec->issue(RemoteControlMessage::ACTION_START, 'agent-a', self::RUN_ID, 'p1');
        $second = $codec->issue(RemoteControlMessage::ACTION_STOP, 'agent-a', self::RUN_ID, 'p1');

        self::assertNotSame($first['message']->messageId, $second['message']->messageId);
        self::assertSame($clock->nowMs + 15_000, $first['message']->expiresAtMs);
        self::assertLessThanOrEqual(2_048, strlen($first['envelope']));
        self::assertSame(RemoteControlMessage::ACTION_STOP, $codec->decode(
            $second['envelope'],
            'agent-a',
        )->action);
    }

    /** @return iterable<string, array{Closure(string): string, string}> */
    public static function invalidMessages(): iterable
    {
        yield 'malformed JSON' => [static fn (string $message): string => '{', 'agent-a'];
        yield 'extra field' => [static function (string $message): string {
            $decoded = json_decode($message, true, 8, JSON_THROW_ON_ERROR);
            $decoded['extra'] = true;

            return json_encode($decoded, JSON_THROW_ON_ERROR);
        }, 'agent-a'];
        yield 'changed action' => [static fn (string $message): string => str_replace('"start"', '"stop"', $message), 'agent-a'];
        yield 'changed namespace' => [static fn (string $message): string => str_replace('raceproof:remote', 'raceproof:other', $message), 'agent-a'];
        yield 'changed signature' => [static fn (string $message): string => substr($message, 0, -3).'00"}', 'agent-a'];
        yield 'misrouted agent' => [static fn (string $message): string => $message, 'agent-b'];
    }

    /** @param Closure(string): string $mutate */
    #[DataProvider('invalidMessages')]
    public function test_it_rejects_malformed_tampered_or_misrouted_messages(
        Closure $mutate,
        string $expectedAgent,
    ): void {
        $clock = new ControlledWorkerControlClock;
        $codec = new RemoteControlMessageCodec($this->config(), $clock);
        $issued = $codec->issue(RemoteControlMessage::ACTION_START, 'agent-a', self::RUN_ID, 'p1');

        $this->expectException(RaceProofException::class);
        $this->expectExceptionMessage('control message is invalid');

        $codec->decode($mutate($issued['envelope']), $expectedAgent);
    }

    public function test_it_rejects_expired_future_and_overlong_lifetime_messages(): void
    {
        $clock = new ControlledWorkerControlClock;
        $codec = new RemoteControlMessageCodec($this->config(), $clock);

        foreach (
            [
                new RemoteControlMessage(str_repeat('a', 32), -1, 1, 'start', 'agent-a', self::RUN_ID, 'p1'),
                new RemoteControlMessage(str_repeat('b', 32), $clock->nowMs - 20_000, $clock->nowMs - 1, 'start', 'agent-a', self::RUN_ID, 'p1'),
                new RemoteControlMessage(str_repeat('c', 32), $clock->nowMs + 2_001, $clock->nowMs + 10_000, 'start', 'agent-a', self::RUN_ID, 'p1'),
                new RemoteControlMessage(str_repeat('d', 32), $clock->nowMs, $clock->nowMs + 15_001, 'start', 'agent-a', self::RUN_ID, 'p1'),
            ] as $message
        ) {
            try {
                $codec->decode($codec->encode($message), 'agent-a');
                self::fail('Expected invalid remote message timing to fail.');
            } catch (RaceProofException $exception) {
                self::assertSame(
                    'RaceProof remote worker control message is invalid.',
                    $exception->getMessage(),
                );
            }
        }
    }

    public function test_it_rejects_a_correctly_signed_negative_issue_time(): void
    {
        $secret = self::authenticationSecret();
        $clock = new ControlledWorkerControlClock(0);
        $codec = new RemoteControlMessageCodec($this->config(secret: $secret), $clock);
        $payload = [
            'schema_version' => 1,
            'namespace' => 'raceproof:remote',
            'message_id' => str_repeat('b', 32),
            'issued_at_ms' => -1,
            'expires_at_ms' => 100,
            'action' => 'start',
            'agent_id' => 'agent-a',
            'run_id' => self::RUN_ID,
            'participant_id' => 'p1',
        ];
        $envelope = [
            ...$payload,
            'signature' => hash_hmac(
                'sha256',
                json_encode($payload, JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR),
                $secret,
            ),
        ];

        $this->expectException(RaceProofException::class);
        $this->expectExceptionMessage('control message is invalid');

        $codec->decode(
            json_encode($envelope, JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR),
            'agent-a',
        );
    }

    /** @return iterable<string, array{RemoteControlMessage}> */
    public static function messagesWithOneInvalidField(): iterable
    {
        $now = 1_700_000_000_000;
        $valid = [str_repeat('b', 32), $now, $now + 1_000, RemoteControlMessage::ACTION_START, 'agent-a', self::RUN_ID, 'p1'];
        $with = static function (int $index, int|string $value) use ($valid): RemoteControlMessage {
            $fields = $valid;
            $fields[$index] = $value;

            return new RemoteControlMessage(...$fields);
        };

        yield 'message id' => [$with(0, str_repeat('B', 32))];
        yield 'negative issue time' => [new RemoteControlMessage(str_repeat('b', 32), -1, 1, 'start', 'agent-a', self::RUN_ID, 'p1')];
        yield 'expiry equal to issue time' => [$with(2, $now)];
        yield 'lifetime one millisecond over the ttl' => [$with(2, $now + 15_001)];
        yield 'action' => [$with(3, 'pause')];
        yield 'unregistered agent' => [$with(4, 'agent-z')];
        yield 'run id' => [$with(5, str_repeat('A', 32))];
        yield 'participant p0' => [$with(6, 'p0')];
        yield 'participant p101' => [$with(6, 'p101')];
    }

    /**
     * Each case breaks exactly one field, so every clause of the guard must hold on its own.
     */
    #[DataProvider('messagesWithOneInvalidField')]
    public function test_encode_rejects_a_message_with_any_single_invalid_field(RemoteControlMessage $message): void
    {
        $codec = new RemoteControlMessageCodec($this->config(), new ControlledWorkerControlClock);

        $this->expectException(RaceProofException::class);
        $this->expectExceptionMessage('control message is invalid');

        $codec->encode($message);
    }

    public function test_encode_accepts_the_inclusive_timing_and_participant_boundaries(): void
    {
        $codec = new RemoteControlMessageCodec($this->config(), new ControlledWorkerControlClock);

        foreach ([
            new RemoteControlMessage(str_repeat('b', 32), 0, 15_000, 'start', 'agent-a', self::RUN_ID, 'p1'),
            new RemoteControlMessage(str_repeat('c', 32), 0, 1, 'stop', 'agent-a', self::RUN_ID, 'p100'),
        ] as $message) {
            self::assertJson($codec->encode($message));
        }
    }

    public function test_an_envelope_exactly_at_the_byte_limit_round_trips_and_one_byte_less_fails(): void
    {
        $clock = new ControlledWorkerControlClock(self::LONG_NOW);
        $message = new RemoteControlMessage(
            str_repeat('b', 32),
            $clock->nowMs,
            $clock->nowMs + 1_000,
            RemoteControlMessage::ACTION_START,
            self::LONG_AGENT,
            self::RUN_ID,
            'p100',
        );
        $length = strlen((new RemoteControlMessageCodec($this->longConfig(8_192), $clock))->encode($message));
        self::assertGreaterThan(512, $length, 'The envelope must exceed the smallest configurable byte limit.');
        $exact = new RemoteControlMessageCodec($this->longConfig($length), $clock);

        self::assertSame('p100', $exact->decode($exact->encode($message), self::LONG_AGENT)->participantId);

        $this->expectException(RaceProofException::class);
        $this->expectExceptionMessage('exceeds its byte limit');

        (new RemoteControlMessageCodec($this->longConfig($length - 1), $clock))->encode($message);
    }

    public function test_decode_rejects_an_envelope_one_byte_over_the_limit(): void
    {
        $clock = new ControlledWorkerControlClock(self::LONG_NOW);
        $issued = (new RemoteControlMessageCodec($this->longConfig(8_192), $clock))
            ->issue(RemoteControlMessage::ACTION_START, self::LONG_AGENT, self::RUN_ID, 'p100');
        $codec = new RemoteControlMessageCodec($this->longConfig(strlen($issued['envelope']) - 1), $clock);

        $this->expectException(RaceProofException::class);
        $this->expectExceptionMessage('control message is invalid');

        $codec->decode($issued['envelope'], self::LONG_AGENT);
    }

    /** The longest namespace and agent id keep the envelope above the 512-byte configuration minimum. */
    private function longConfig(int $controlMessageBytes): RemoteWorkerConfiguration
    {
        return new RemoteWorkerConfiguration(
            'default',
            str_repeat('n', 128),
            self::authenticationSecret(),
            [self::LONG_AGENT],
            15_000,
            2_000,
            5,
            300,
            5_000,
            2_000,
            8,
            $controlMessageBytes,
            4_096,
        );
    }

    /** @return iterable<string, array{array<string, mixed>}> */
    public static function correctlySignedInvalidPayloads(): iterable
    {
        yield 'schema version' => [['schema_version' => 2]];
        yield 'non-string namespace' => [['namespace' => 7]];
        yield 'foreign namespace' => [['namespace' => 'raceproof:other']];
        yield 'non-string message id' => [['message_id' => 7]];
        yield 'message id' => [['message_id' => str_repeat('B', 32)]];
        yield 'string issue time' => [['issued_at_ms' => '1700000000000']];
        yield 'string expiry' => [['expires_at_ms' => '1700000001000']];
        yield 'non-string action' => [['action' => 1]];
        yield 'action' => [['action' => 'pause']];
        yield 'non-string agent' => [['agent_id' => 1]];
        yield 'agent for another worker' => [['agent_id' => 'agent-b']];
        yield 'non-string run id' => [['run_id' => 1]];
        yield 'run id' => [['run_id' => str_repeat('A', 32)]];
        yield 'non-string participant' => [['participant_id' => 1]];
        yield 'participant' => [['participant_id' => 'p0']];
        yield 'negative issue time' => [['issued_at_ms' => -1]];
        yield 'issued beyond the clock skew' => [['issued_at_ms' => 1_700_000_002_001, 'expires_at_ms' => 1_700_000_003_000]];
        yield 'expired exactly now' => [['issued_at_ms' => 1_699_999_999_000, 'expires_at_ms' => 1_700_000_000_000]];
        yield 'expiry equal to issue time' => [['issued_at_ms' => 1_700_000_001_000, 'expires_at_ms' => 1_700_000_001_000]];
        yield 'lifetime over the ttl' => [['issued_at_ms' => 1_700_000_000_000, 'expires_at_ms' => 1_700_000_015_001]];
    }

    /**
     * The signature covers the invalid field, so only the field check itself can reject it.
     *
     * @param  array<string, mixed>  $overrides
     */
    #[DataProvider('correctlySignedInvalidPayloads')]
    public function test_decode_rejects_a_correctly_signed_envelope_with_one_invalid_field(array $overrides): void
    {
        $codec = new RemoteControlMessageCodec($this->config(), new ControlledWorkerControlClock);

        $this->expectException(RaceProofException::class);
        $this->expectExceptionMessage('control message is invalid');

        $codec->decode($this->signedEnvelope($overrides), 'agent-a');
    }

    /** @return iterable<string, array{array<string, int>}> */
    public static function correctlySignedBoundaryPayloads(): iterable
    {
        yield 'issued at zero' => [['issued_at_ms' => 0, 'expires_at_ms' => 1_000]];
        yield 'issued exactly at the clock skew' => [['issued_at_ms' => 1_700_000_002_000, 'expires_at_ms' => 1_700_000_003_000]];
        yield 'lifetime exactly the ttl' => [['issued_at_ms' => 1_700_000_000_000, 'expires_at_ms' => 1_700_000_015_000]];
        yield 'expires one millisecond from now' => [['issued_at_ms' => 1_699_999_999_000, 'expires_at_ms' => 1_700_000_000_001]];
    }

    /** @param array<string, int> $overrides */
    #[DataProvider('correctlySignedBoundaryPayloads')]
    public function test_decode_accepts_correctly_signed_inclusive_timing_boundaries(array $overrides): void
    {
        $clock = new ControlledWorkerControlClock(($overrides['issued_at_ms'] ?? 1) === 0 ? 500 : 1_700_000_000_000);
        $codec = new RemoteControlMessageCodec($this->config(), $clock);

        $decoded = $codec->decode($this->signedEnvelope($overrides), 'agent-a');

        self::assertSame($overrides['issued_at_ms'], $decoded->issuedAtMs);
        self::assertSame($overrides['expires_at_ms'], $decoded->expiresAtMs);
    }

    /** @param array<string, mixed> $overrides */
    private function signedEnvelope(array $overrides): string
    {
        $payload = array_replace([
            'schema_version' => 1,
            'namespace' => 'raceproof:remote',
            'message_id' => str_repeat('b', 32),
            'issued_at_ms' => 1_700_000_000_000,
            'expires_at_ms' => 1_700_000_001_000,
            'action' => 'start',
            'agent_id' => 'agent-a',
            'run_id' => self::RUN_ID,
            'participant_id' => 'p1',
        ], $overrides);

        return json_encode([
            ...$payload,
            'signature' => hash_hmac(
                'sha256',
                json_encode($payload, JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR),
                self::authenticationSecret(),
            ),
        ], JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
    }

    private function config(
        ?string $secret = null,
    ): RemoteWorkerConfiguration {
        return new RemoteWorkerConfiguration(
            'default',
            'raceproof:remote',
            $secret ?? self::authenticationSecret(),
            ['agent-a'],
            15_000,
            2_000,
            5,
            300,
            5_000,
            2_000,
            8,
            2_048,
            4_096,
        );
    }

    private static function authenticationSecret(): string
    {
        return str_repeat('raceproof-', 4);
    }
}
