<?php

declare(strict_types=1);

namespace RaceProof\Laravel\Results;

use JsonSerializable;
use PHPUnit\Framework\Assert;
use PHPUnit\Framework\Constraint\IsTrue;
use PHPUnit\Framework\ExpectationFailedException;
use RaceProof\Laravel\Contracts\Reporter;
use RaceProof\Laravel\Data\ParticipantResult;
use RaceProof\Laravel\Data\TimelineEvent;
use RaceProof\Laravel\Exceptions\RaceAssertionFailed;

final readonly class RaceResult implements JsonSerializable
{
    private const TIMELINE_PARTICIPANT_ROWS = 20;

    private const TIMELINE_ROW_ENTRIES = 12;

    /**
     * @internal RaceOrchestrator creates the aggregate result.
     *
     * @param  list<ParticipantResult>  $participants
     */
    public function __construct(
        public string $runId,
        public int $expectedParticipants,
        public array $participants,
        public bool $timedOut = false,
        public ?string $artifactPath = null,
        public ?RaceTimeline $timeline = null,
    ) {}

    /** @return list<ParticipantResult> */
    public function successful(): array
    {
        return array_values(array_filter($this->participants, fn (ParticipantResult $result): bool => $result->successful()));
    }

    /** @return list<ParticipantResult> */
    public function failed(): array
    {
        return array_values(array_filter($this->participants, fn (ParticipantResult $result): bool => ! $result->successful()));
    }

    /**
     * Participants without a worker error: see assertAllFinished().
     *
     * @return list<ParticipantResult>
     */
    private function finished(): array
    {
        return array_values(array_filter($this->participants, fn (ParticipantResult $result): bool => $result->workerError === null));
    }

    /** @return array<int, int> */
    public function statuses(): array
    {
        $statuses = [];

        foreach ($this->participants as $result) {
            if ($result->status !== null) {
                $statuses[$result->status] = ($statuses[$result->status] ?? 0) + 1;
            }
        }

        ksort($statuses);

        return $statuses;
    }

    public function participant(string $participantId): ?ParticipantResult
    {
        foreach ($this->participants as $result) {
            if ($result->participantId === $participantId) {
                return $result;
            }
        }

        return null;
    }

    public function startSpreadMs(): float
    {
        if (count($this->participants) < 2) {
            return 0.0;
        }

        $starts = array_map(fn (ParticipantResult $result): int => $result->startedAtNs, $this->participants);

        return (max($starts) - min($starts)) / 1_000_000;
    }

    public function durationMs(): float
    {
        if ($this->participants === []) {
            return 0.0;
        }

        $starts = array_map(fn (ParticipantResult $result): int => $result->startedAtNs, $this->participants);
        $finishes = array_map(fn (ParticipantResult $result): int => $result->finishedAtNs, $this->participants);

        return (max($finishes) - min($starts)) / 1_000_000;
    }

    public function failureReport(): string
    {
        $failed = $this->failed();
        $lines = [
            "RaceProof run {$this->runId}",
            sprintf(
                'Participants: %d/%d finished; %d failed; timed out: %s.',
                count($this->finished()),
                $this->expectedParticipants,
                count($failed),
                $this->timedOut ? 'yes' : 'no',
            ),
            sprintf('Timing: %.2f ms total; %.2f ms start spread.', $this->durationMs(), $this->startSpreadMs()),
        ];

        $statuses = [];

        foreach ($this->statuses() as $status => $count) {
            $statuses[] = "{$status} x {$count}";
        }

        if ($statuses !== []) {
            $lines[] = 'Statuses: '.implode(', ', $statuses).'.';
        }

        $coordination = $this->coordinationSummary();

        if ($coordination !== null) {
            $lines[] = $coordination;
        }

        foreach ($failed as $participant) {
            $reason = match (true) {
                $participant->workerError !== null => $participant->workerError,
                $participant->exceptionClass !== null => 'application exception '.$participant->exceptionClass,
                $participant->status !== null => 'HTTP '.$participant->status,
                default => 'no response evidence',
            };
            $execution = $participant->execution === 'queue'
                ? sprintf(
                    ' [job %s; %d attempt(s); queue %s]',
                    $participant->jobClass,
                    $participant->attempts,
                    $participant->queueName,
                )
                : '';
            $lines[] = "Failure {$participant->participantId}{$execution}: "
                .$this->compactDiagnostic($reason);
        }

        if ($this->timeline !== null) {
            $rows = $this->timelineRows($this->timeline);
            $lines[] = 'Timeline: '.count($this->timeline->events).' event(s); '.count($this->timeline->warnings).' warning(s)'
                .($rows === [] ? '.' : '; ms from the start of the run:');
            array_push($lines, ...$rows);
        }

        $lines[] = 'Artifacts: '.($this->artifactPath ?? 'none (successful run was cleaned)').'.';

        return implode("\n", $lines);
    }

    public function report(Reporter $reporter): string
    {
        return $reporter->report($this);
    }

    /**
     * Every participant returned a result without a worker error. A worker
     * that crashed, exited early or was stopped at the run timeout only has the
     * failure result the parent recorded for it; a worker error also marks a
     * queue participant that broke the race rules, such as a job that released
     * itself. None of them finished the race. A response with any status, or an
     * application exception, is a finished participant.
     */
    public function assertAllFinished(): self
    {
        $received = count($this->participants);
        $problems = $received === $this->expectedParticipants
            ? []
            : ["received {$received} participant result(s)"];

        foreach ($this->participants as $result) {
            if ($result->workerError !== null) {
                $problems[] = "{$result->participantId} did not finish: ".$this->compactDiagnostic($result->workerError);
            }
        }

        $this->assert(
            $problems === [],
            rtrim("Expected all {$this->expectedParticipants} participants to finish; ".implode('; ', $problems), '.').'.',
        );

        return $this;
    }

    public function assertNoWorkerFailures(): self
    {
        $failures = array_values(array_filter(
            $this->participants,
            fn (ParticipantResult $result): bool => $result->workerError !== null,
        ));

        $this->assert($failures === [], 'Worker failures: '.implode('; ', array_map(
            fn (ParticipantResult $result): string => "{$result->participantId}: {$result->workerError}",
            $failures,
        )));

        return $this;
    }

    public function assertNoServerErrors(): self
    {
        $count = count(array_filter($this->participants, fn (ParticipantResult $result): bool => $result->serverError()));
        $this->assert($count === 0, "Expected no server errors; observed {$count}.");

        return $this;
    }

    public function assertStatusCount(int $status, int $expected): self
    {
        $actual = $this->statuses()[$status] ?? 0;
        $this->assert($actual === $expected, "Expected status {$status} {$expected} time(s); observed {$actual}.");

        return $this;
    }

    public function assertExactlySuccessful(int $expected): self
    {
        $actual = count($this->successful());
        $this->assert($actual === $expected, "Expected {$expected} successful response(s); observed {$actual}.");

        return $this;
    }

    public function assertStartSpreadBelow(float $milliseconds): self
    {
        $actual = $this->startSpreadMs();
        $this->assert($actual < $milliseconds, sprintf(
            'Expected start spread below %.2f ms; observed %.2f ms.',
            $milliseconds,
            $actual,
        ));

        return $this;
    }

    public function assertNoTimeouts(): self
    {
        $this->assert(! $this->timedOut, 'The race run timed out.');

        return $this;
    }

    public function assertInvariant(callable $invariant, string $message): self
    {
        $this->assert((bool) $invariant(), $message);

        return $this;
    }

    /** @return array<string, mixed> */
    public function jsonSerialize(): array
    {
        return [
            'run_id' => $this->runId,
            'expected_participants' => $this->expectedParticipants,
            'participants' => $this->participants,
            'statuses' => $this->statuses(),
            'start_spread_ms' => $this->startSpreadMs(),
            'duration_ms' => $this->durationMs(),
            'timed_out' => $this->timedOut,
            'artifact_path' => $this->artifactPath,
            'timeline' => $this->timeline,
        ];
    }

    private function coordinationSummary(): ?string
    {
        if ($this->timeline === null) {
            return null;
        }

        $ready = [];
        $checkpoints = [];

        foreach ($this->timeline->events as $event) {
            if ($event->type === 'participant.ready' && $event->participantId !== null) {
                $ready[$event->participantId] = true;
            }

            if ($event->checkpoint === null) {
                continue;
            }

            $checkpoints[$event->checkpoint] ??= ['participants' => [], 'released' => false];

            if ($event->type === 'checkpoint.reached' && $event->participantId !== null) {
                $checkpoints[$event->checkpoint]['participants'][$event->participantId] = true;
            }

            if ($event->type === 'checkpoint.released') {
                $checkpoints[$event->checkpoint]['released'] = true;
            }
        }

        $summary = ['ready '.count($ready).'/'.$this->expectedParticipants];

        foreach ($checkpoints as $checkpoint => $state) {
            $summary[] = sprintf(
                '%s %d/%d %s',
                $checkpoint,
                count($state['participants']),
                $this->expectedParticipants,
                $state['released'] ? 'released' : 'blocked',
            );
        }

        return 'Coordination: '.implode('; ', $summary).'.';
    }

    /**
     * One line for the run and one per participant, so the order of reads,
     * checkpoints and writes is visible without opening timeline.jsonl.
     *
     * @return list<string>
     */
    private function timelineRows(RaceTimeline $timeline): array
    {
        if ($timeline->events === []) {
            return [];
        }

        $events = $timeline->events;
        usort($events, static fn (TimelineEvent $a, TimelineEvent $b): int => $a->occurredAtNs <=> $b->occurredAtNs);
        $origin = $events[0]->occurredAtNs;
        $entries = [];

        foreach ($events as $event) {
            $entry = $this->timelineEntry($event, sprintf('%.1f', ($event->occurredAtNs - $origin) / 1_000_000));

            if ($entry !== null) {
                $entries[$event->participantId ?? 'run'][] = $entry;
            }
        }

        $run = $entries['run'] ?? null;
        unset($entries['run']);
        uksort($entries, strnatcmp(...));
        $hidden = max(0, count($entries) - self::TIMELINE_PARTICIPANT_ROWS);
        $entries = array_slice($entries, 0, self::TIMELINE_PARTICIPANT_ROWS, true);

        if ($run !== null) {
            $entries = ['run' => $run] + $entries;
        }

        if ($entries === []) {
            return [];
        }

        $width = max(array_map(strlen(...), array_map(strval(...), array_keys($entries))));
        $rows = [];

        foreach ($entries as $name => $row) {
            $more = count($row) - self::TIMELINE_ROW_ENTRIES;
            $row = array_slice($row, 0, self::TIMELINE_ROW_ENTRIES);

            if ($more > 0) {
                $row[] = "+{$more} more";
            }

            $rows[] = '  '.str_pad((string) $name, $width).'  '.implode(', ', $row);
        }

        if ($hidden > 0) {
            $rows[] = "  {$hidden} more participant(s) not shown.";
        }

        return $rows;
    }

    private function timelineEntry(TimelineEvent $event, string $at): ?string
    {
        $data = $event->data;
        $attempt = 'attempt '.(is_int($data['attempt'] ?? null) ? $data['attempt'] : '?');
        $exitCode = $data['exit_code'] ?? null;

        return match ($event->type) {
            'barrier.start_released' => "start {$at}",
            'checkpoint.released' => "{$event->checkpoint} released {$at}",
            'checkpoint.reached' => "reached {$event->checkpoint} {$at}",
            'checkpoint.unreleased' => "{$event->checkpoint} never released {$at}",
            'participant.ready' => "ready {$at}",
            'participant.bootstrap_failed' => "bootstrap failed {$at}",
            'participant.early_exit' => "exited early {$at}",
            'participant.exited' => is_int($exitCode) && $exitCode !== 0 ? "exited with code {$exitCode} {$at}" : null,
            'participant.finished' => "finished {$at} (".match (true) {
                is_int($data['status'] ?? null) => (string) $data['status'],
                ($data['outcome'] ?? null) === 'exception' => 'exception',
                ($data['outcome'] ?? null) === 'worker_error' => 'worker error',
                default => 'no status',
            }.')',
            'queue.attempt_started' => "{$attempt} {$at}",
            'queue.attempt_failed' => "{$attempt} failed {$at}",
            'queue.reservation_timed_out' => "no job reserved {$at}",
            'run.spawn_timed_out' => "spawn timed out {$at}",
            'run.timed_out' => "timed out {$at}",
            'run.failed' => "failed {$at}",
            'run.completed' => "completed {$at}",
            default => null,
        };
    }

    private function compactDiagnostic(string $value): string
    {
        $compact = trim((string) preg_replace('/\s+/', ' ', $value));

        return strlen($compact) <= 240 ? $compact : substr($compact, 0, 228).' [truncated]';
    }

    private function assert(bool $condition, string $message): void
    {
        self::recordAssertion($condition);

        if (! $condition) {
            throw new RaceAssertionFailed($message."\n\n".$this->failureReport());
        }
    }

    /**
     * Records the assertion with PHPUnit, and Pest on top of it, so a test that
     * only asserts on the race is not reported as risky. RaceProof keeps its own
     * failure type and report, so PHPUnit's failure is discarded here and the
     * caller throws RaceAssertionFailed instead. Outside a loaded test runner
     * this is a no-op: PHPUnit is never autoloaded from here.
     */
    private static function recordAssertion(bool $condition): void
    {
        if (! class_exists(Assert::class, false)) {
            return;
        }

        try {
            Assert::assertThat($condition, new IsTrue);
        } catch (ExpectationFailedException) {
            // The caller reports this failure as RaceAssertionFailed.
        }
    }
}
