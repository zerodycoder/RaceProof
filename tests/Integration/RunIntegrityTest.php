<?php

declare(strict_types=1);

namespace RaceProof\Laravel\Tests\Integration;

use Illuminate\Contracts\Console\Kernel;
use Illuminate\Foundation\Application;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use PHPUnit\Framework\TestCase;
use RaceProof\Laravel\Contracts\CoordinatorStore;
use RaceProof\Laravel\Data\TimelineEvent;
use RaceProof\Laravel\Exceptions\RaceAssertionFailed;
use RaceProof\Laravel\Exceptions\RaceExecutionFailed;
use RaceProof\Laravel\ParticipantBuilder;
use RaceProof\Laravel\RaceBuilder;
use RaceProof\Laravel\Reports\HumanReporter;
use RaceProof\Laravel\Reports\JsonReporter;
use RaceProof\Laravel\Results\RaceResult;

/**
 * Runs that must not pass: a worker that dies in the middle of its request,
 * and a checkpoint that the participants never reach together. Both use real
 * worker processes against the fixture application.
 */
final class RunIntegrityTest extends TestCase
{
    private ?Application $app = null;

    private string $database = '';

    protected function tearDown(): void
    {
        if ($this->database !== '') {
            @unlink($this->database);
        }

        parent::tearDown();
    }

    #[RunInSeparateProcess]
    #[PreserveGlobalState(false)]
    public function test_a_worker_that_crashes_mid_request_has_not_finished(): void
    {
        $result = $this->race()
            ->participants(3)
            ->postJson('/api/crash')
            ->forParticipant('p2', fn (ParticipantBuilder $participant) => $participant
                ->withHeaders(['X-Crash' => 'yes']))
            ->run();

        try {
            $crashed = $result->participant('p2');
            self::assertNotNull($crashed);
            self::assertNull($crashed->status);
            self::assertStringContainsString('exit code 3', (string) $crashed->workerError);
            self::assertSame([200 => 2], $result->statuses());

            // The status counts alone still pass, so the crash must fail here.
            $result->assertStatusCount(200, 2)->assertNoServerErrors();

            try {
                $result->assertAllFinished();
                self::fail('A crashed worker was counted as finished.');
            } catch (RaceAssertionFailed $exception) {
                self::assertStringContainsString(
                    'Expected all 3 participants to finish; p2 did not finish: Worker exited without a result with exit code 3.',
                    $exception->getMessage(),
                );
            }

            /** @var array{run: array<string, mixed>} $json */
            $json = json_decode($result->report($this->app()->make(JsonReporter::class)), true, 512, JSON_THROW_ON_ERROR);
            self::assertSame('failed', $json['run']['outcome']);
            self::assertSame(2, $json['run']['completed_participants']);
            self::assertSame(1, $json['run']['failed_participants']);
            self::assertStringContainsString(
                'participants: 2/3 completed; 1 failed',
                $result->report($this->app()->make(HumanReporter::class)),
            );
        } finally {
            $this->cleanup($result);
        }
    }

    #[RunInSeparateProcess]
    #[PreserveGlobalState(false)]
    public function test_a_checkpoint_that_no_participant_reaches_fails_the_run(): void
    {
        $failure = $this->expectRunFailure($this->race()
            ->participants(3)
            ->postJson('/api/optional-checkpoint')
            ->releaseWhenAllReach('inside-request'));

        try {
            self::assertStringStartsWith(
                'Checkpoint [inside-request] was reached by 0/3 participants, so it was never released. '
                .'Check that race_point() still runs with that name, and that every participant gets that far: '
                .'the statuses below show where they stopped.',
                $failure->getMessage(),
            );
            self::assertSame([200 => 3], $failure->result->statuses());
            self::assertFalse($failure->result->timedOut);
            self::assertDirectoryExists((string) $failure->result->artifactPath);
            $this->assertUnreleasedEvent($failure->result, reached: 0);
        } finally {
            $this->cleanup($failure->result);
        }
    }

    #[RunInSeparateProcess]
    #[PreserveGlobalState(false)]
    public function test_a_checkpoint_that_only_some_participants_reach_fails_the_run(): void
    {
        $failure = $this->expectRunFailure($this->race()
            ->participants(3)
            ->postJson('/api/optional-checkpoint')
            ->forParticipant('p1', fn (ParticipantBuilder $participant) => $participant
                ->withHeaders(['X-Checkpoint' => 'briefly']))
            ->releaseWhenAllReach('inside-request'));

        try {
            self::assertStringStartsWith(
                'Checkpoint [inside-request] was reached by 1/3 participants, so it was never released.',
                $failure->getMessage(),
            );
            // p1 waited at the checkpoint alone until its own 500 ms timeout.
            self::assertSame([200 => 2, 500 => 1], $failure->result->statuses());
            self::assertSame(500, $failure->result->participant('p1')?->status);
            $this->assertUnreleasedEvent($failure->result, reached: 1);
        } finally {
            $this->cleanup($failure->result);
        }
    }

    #[RunInSeparateProcess]
    #[PreserveGlobalState(false)]
    public function test_a_checkpoint_that_every_participant_reaches_is_released_and_the_run_passes(): void
    {
        $result = $this->race()
            ->participants(3)
            ->postJson('/api/optional-checkpoint')
            ->withHeaders(['X-Checkpoint' => 'yes'])
            ->releaseWhenAllReach('inside-request')
            ->run();

        $result
            ->assertAllFinished()
            ->assertNoWorkerFailures()
            ->assertNoServerErrors()
            ->assertNoTimeouts()
            ->assertStatusCount(200, 3);

        self::assertNull($result->artifactPath);
    }

    #[RunInSeparateProcess]
    #[PreserveGlobalState(false)]
    public function test_a_response_body_cut_inside_a_character_or_not_utf8_still_finishes(): void
    {
        $result = $this->race()
            ->participants(3)
            ->postJson('/api/body')
            ->forParticipant('p1', fn (ParticipantBuilder $participant) => $participant
                ->withHeaders(['X-Body' => 'persian']))
            ->forParticipant('p2', fn (ParticipantBuilder $participant) => $participant
                ->withHeaders(['X-Body' => 'binary']))
            ->run();

        $result
            ->assertAllFinished()
            ->assertNoWorkerFailures()
            ->assertStatusCount(200, 3);

        $persian = (string) $result->participant('p1')?->body;
        self::assertTrue(mb_check_encoding($persian, 'UTF-8'));
        self::assertSame(16_383, strlen($persian));
        self::assertStringStartsWith('aسلام دنیا ', $persian);
        self::assertTrue(mb_check_encoding((string) $result->participant('p2')?->body, 'UTF-8'));
        self::assertStringStartsWith("\u{FFFD}PNG", (string) $result->participant('p2')?->body);
        self::assertSame('plain', $result->participant('p3')?->body);
        self::assertNull($result->artifactPath);
    }

    private function race(): RaceBuilder
    {
        putenv('APP_ENV=testing');
        putenv('APP_KEY=base64:AAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAA=');
        putenv('RACEPROOF_ENABLED=true');
        $_ENV['APP_ENV'] = $_SERVER['APP_ENV'] = 'testing';
        $_ENV['RACEPROOF_ENABLED'] = $_SERVER['RACEPROOF_ENABLED'] = 'true';

        $fixture = dirname(__DIR__).'/Fixtures/app';
        $this->database = $fixture.'/storage/database.sqlite';

        if (! is_dir(dirname($this->database))) {
            mkdir(dirname($this->database), 0700, true);
        }

        if (! is_file($this->database)) {
            touch($this->database);
        }

        /** @var Application $app */
        $app = require $fixture.'/bootstrap/app.php';
        $app->make(Kernel::class)->bootstrap();
        $app['config']->set('raceproof.runner.cleanup_successful_runs', true);
        $app['config']->set('raceproof.runner.spawn_timeout_ms', 10_000);
        $app['config']->set('raceproof.runner.run_timeout_ms', 10_000);
        $this->app = $app;

        return $app->make(RaceBuilder::class);
    }

    private function expectRunFailure(RaceBuilder $race): RaceExecutionFailed
    {
        try {
            $race->run();
        } catch (RaceExecutionFailed $exception) {
            return $exception;
        }

        self::fail('The run passed although the checkpoint was never released.');
    }

    private function assertUnreleasedEvent(RaceResult $result, int $reached): void
    {
        $events = array_values(array_filter(
            $result->timeline->events ?? [],
            static fn (TimelineEvent $event): bool => $event->type === 'checkpoint.unreleased',
        ));

        self::assertCount(1, $events);
        self::assertSame('inside-request', $events[0]->checkpoint);
        self::assertSame(['reached' => $reached, 'expected' => 3], $events[0]->data);
    }

    private function app(): Application
    {
        self::assertNotNull($this->app);

        return $this->app;
    }

    private function cleanup(RaceResult $result): void
    {
        $this->app?->make(CoordinatorStore::class)->cleanup($result->runId);
    }
}
