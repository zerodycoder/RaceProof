<?php

declare(strict_types=1);

namespace RaceProof\Laravel\Tests\Unit;

use PHPUnit\Framework\TestCase;
use RaceProof\Laravel\Data\ParticipantResult;
use RaceProof\Laravel\Data\TimelineEvent;
use RaceProof\Laravel\Exceptions\RaceAssertionFailed;
use RaceProof\Laravel\Results\RaceResult;
use RaceProof\Laravel\Results\RaceTimeline;

final class RaceResultReportTest extends TestCase
{
    public function test_it_renders_concise_participant_coordination_and_artifact_evidence(): void
    {
        $runId = str_repeat('a', 32);
        $timeline = new RaceTimeline($runId, [
            TimelineEvent::make($runId, 'participant.ready', 'p1', occurredAtNs: 1),
            TimelineEvent::make($runId, 'participant.ready', 'p2', occurredAtNs: 2),
            TimelineEvent::make($runId, 'checkpoint.reached', 'p1', 'after-read', occurredAtNs: 3),
            TimelineEvent::make($runId, 'checkpoint.released', checkpoint: 'after-read', occurredAtNs: 4),
            TimelineEvent::make($runId, 'participant.exited', 'p2', data: ['exit_code' => 5], occurredAtNs: 5),
        ], ['Timeline line 6 is malformed and was ignored.']);
        $result = new RaceResult(
            $runId,
            2,
            [
                new ParticipantResult($runId, 'p1', 201, 1_000_000, 2_000_000),
                new ParticipantResult($runId, 'p2', null, 1_500_000, 3_000_000, workerError: 'Worker exited with exit code 5.'),
            ],
            artifactPath: '/tmp/raceproof/'.$runId,
            timeline: $timeline,
        );

        $report = $result->failureReport();

        self::assertStringContainsString('Participants: 1/2 finished; 1 failed', $report);
        self::assertStringContainsString('Coordination: ready 2/2; after-read 1/2 released.', $report);
        self::assertStringContainsString('Failure p2: Worker exited with exit code 5.', $report);
        self::assertStringContainsString('Timeline: 5 event(s); 1 warning(s); ms from the start of the run:', $report);
        self::assertStringContainsString('  p2   ready 0.0, exited with code 5 0.0', $report);
        self::assertStringContainsString('Artifacts: /tmp/raceproof/'.$runId, $report);

        $json = json_decode(json_encode($result, JSON_THROW_ON_ERROR), true, 512, JSON_THROW_ON_ERROR);
        self::assertSame(1, $json['timeline']['schema_version']);
        self::assertCount(5, $json['timeline']['events']);
    }

    public function test_the_failure_report_prints_a_timeline_row_for_the_run_and_each_participant(): void
    {
        $runId = str_repeat('d', 32);
        $timeline = new RaceTimeline($runId, [
            TimelineEvent::make($runId, 'run.created', occurredAtNs: 1_000_000),
            TimelineEvent::make($runId, 'participant.ready', 'p2', occurredAtNs: 3_000_000),
            TimelineEvent::make($runId, 'participant.ready', 'p1', occurredAtNs: 2_000_000),
            TimelineEvent::make($runId, 'barrier.start_released', occurredAtNs: 4_000_000),
            TimelineEvent::make($runId, 'checkpoint.reached', 'p2', 'after-read', occurredAtNs: 6_000_000),
            TimelineEvent::make($runId, 'checkpoint.reached', 'p1', 'after-read', occurredAtNs: 5_500_000),
            TimelineEvent::make($runId, 'checkpoint.released', checkpoint: 'after-read', occurredAtNs: 6_300_000),
            TimelineEvent::make($runId, 'participant.finished', 'p1', data: ['outcome' => 'response', 'status' => 201], occurredAtNs: 9_000_000),
            TimelineEvent::make($runId, 'participant.finished', 'p2', data: ['outcome' => 'response', 'status' => 201], occurredAtNs: 9_400_000),
            TimelineEvent::make($runId, 'participant.exited', 'p1', data: ['exit_code' => 0], occurredAtNs: 9_500_000),
            TimelineEvent::make($runId, 'run.completed', occurredAtNs: 10_000_000),
        ]);
        $result = new RaceResult($runId, 2, [
            new ParticipantResult($runId, 'p1', 201, 5_000_000, 9_000_000),
            new ParticipantResult($runId, 'p2', 201, 5_000_000, 9_400_000),
        ], timeline: $timeline);

        self::assertStringContainsString(implode("\n", [
            'Timeline: 11 event(s); 0 warning(s); ms from the start of the run:',
            '  run  start 3.0, after-read released 5.3, completed 9.0',
            '  p1   ready 1.0, reached after-read 4.5, finished 8.0 (201)',
            '  p2   ready 2.0, reached after-read 5.0, finished 8.4 (201)',
            'Artifacts: none (successful run was cleaned).',
        ]), $result->failureReport());
    }

    public function test_the_timeline_rows_are_bounded_and_show_queue_attempts_and_failures(): void
    {
        $runId = str_repeat('e', 32);
        $events = [];

        for ($participant = 22; $participant >= 1; $participant--) {
            $events[] = TimelineEvent::make($runId, 'participant.ready', "p{$participant}", occurredAtNs: $participant * 1_000_000);
        }

        for ($attempt = 1; $attempt <= 14; $attempt++) {
            $events[] = TimelineEvent::make($runId, 'queue.attempt_started', 'p1', data: ['attempt' => $attempt], occurredAtNs: (30 + $attempt) * 1_000_000);
        }

        $events[] = TimelineEvent::make($runId, 'queue.attempt_failed', 'p2', data: ['attempt' => 1], occurredAtNs: 50_000_000);
        $events[] = TimelineEvent::make($runId, 'participant.finished', 'p2', data: ['outcome' => 'worker_error', 'status' => null], occurredAtNs: 51_000_000);
        $events[] = TimelineEvent::make($runId, 'participant.exited', 'p2', data: ['exit_code' => 5], occurredAtNs: 52_000_000);
        $events[] = TimelineEvent::make($runId, 'queue.reservation_timed_out', 'p3', occurredAtNs: 53_000_000);
        $events[] = TimelineEvent::make($runId, 'run.timed_out', occurredAtNs: 60_000_000);
        $result = new RaceResult($runId, 22, [], timedOut: true, timeline: new RaceTimeline($runId, $events));

        $report = $result->failureReport();
        $lines = explode("\n", $report);
        $rows = array_values(array_filter($lines, static fn (string $line): bool => str_starts_with($line, '  ')));

        self::assertCount(22, $rows);
        self::assertSame('  run  timed out 59.0', $rows[0]);
        self::assertSame(
            '  p1   ready 0.0, attempt 1 30.0, attempt 2 31.0, attempt 3 32.0, attempt 4 33.0, attempt 5 34.0, '
            .'attempt 6 35.0, attempt 7 36.0, attempt 8 37.0, attempt 9 38.0, attempt 10 39.0, attempt 11 40.0, +3 more',
            $rows[1],
        );
        self::assertSame('  p2   ready 1.0, attempt 1 failed 49.0, finished 50.0 (worker error), exited with code 5 51.0', $rows[2]);
        self::assertSame('  p3   ready 2.0, no job reserved 52.0', $rows[3]);
        self::assertSame('  p10  ready 9.0', $rows[10]);
        self::assertSame('  p20  ready 19.0', $rows[20]);
        self::assertSame('  2 more participant(s) not shown.', $rows[21]);
        self::assertStringNotContainsString('p21', $report);
    }

    public function test_a_timeline_without_displayable_events_keeps_the_one_line_summary(): void
    {
        $runId = str_repeat('f', 32);
        $result = new RaceResult($runId, 1, [], timeline: new RaceTimeline($runId, [
            TimelineEvent::make($runId, 'run.created', occurredAtNs: 1),
        ]));

        self::assertStringContainsString("Timeline: 1 event(s); 0 warning(s).\nArtifacts:", $result->failureReport());
    }

    public function test_assertion_failures_include_the_actionable_report(): void
    {
        $runId = str_repeat('b', 32);
        $result = new RaceResult($runId, 2, [], artifactPath: '/tmp/raceproof/'.$runId);

        try {
            $result->assertAllFinished();
            self::fail('Expected an assertion failure.');
        } catch (RaceAssertionFailed $exception) {
            self::assertStringContainsString('Expected all 2 participants to finish; received 0 participant result(s).', $exception->getMessage());
            self::assertStringContainsString('RaceProof run '.$runId, $exception->getMessage());
            self::assertStringContainsString('Artifacts: /tmp/raceproof/'.$runId, $exception->getMessage());
        }
    }

    public function test_queue_failures_include_bounded_execution_context(): void
    {
        $runId = str_repeat('c', 32);
        $result = new RaceResult($runId, 2, [
            new ParticipantResult(
                runId: $runId,
                participantId: 'p1',
                status: null,
                startedAtNs: 1,
                finishedAtNs: 2,
                workerError: 'Queue job failed itself.',
                execution: 'queue',
                attempts: 2,
                jobClass: 'App\\Jobs\\RedeemCoupon',
                queueConnection: 'raceproof_database',
                queueName: "raceproof:{$runId}:p1",
            ),
            new ParticipantResult(
                runId: $runId,
                participantId: 'p2',
                status: 204,
                startedAtNs: 1,
                finishedAtNs: 2,
                execution: 'queue',
                attempts: 1,
                jobClass: 'App\\Jobs\\RedeemCoupon',
                queueConnection: 'raceproof_database',
                queueName: "raceproof:{$runId}:p2",
            ),
        ]);

        self::assertStringContainsString(
            "Failure p1 [job App\\Jobs\\RedeemCoupon; 2 attempt(s); queue raceproof:{$runId}:p1]",
            $result->failureReport(),
        );
    }
}
