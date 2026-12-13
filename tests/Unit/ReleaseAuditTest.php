<?php

declare(strict_types=1);

namespace RaceProof\Laravel\Tests\Unit;

use PHPUnit\Framework\TestCase;
use RaceProof\AuditTools\ReleaseAudit;
use Symfony\Component\Process\Process;

require_once dirname(__DIR__, 2).'/tools/audit/ReleaseAudit.php';

final class ReleaseAuditTest extends TestCase
{
    public function test_committed_audit_is_valid_current_and_still_tracks_the_stable_release(): void
    {
        $root = dirname(__DIR__, 2);
        $audit = ReleaseAudit::load($root.'/tools/audit/release-audit.json');

        self::assertSame([], ReleaseAudit::validationErrors($root, $audit));
        self::assertSame(
            file_get_contents($root.'/docs/maintainers/release-audit.md'),
            ReleaseAudit::render($audit),
        );

        $evidence = ReleaseAudit::machineEvidence($audit);

        self::assertSame(9, $evidence['automated_controls']);
        self::assertSame(7, $evidence['mutation_risk_hotspots']);
        self::assertSame('automated', $evidence['fresh_install']);
        self::assertSame('verified-from-published-artifacts', $evidence['published_upgrade']);
        self::assertSame('blocked', $evidence['release_status']);
        self::assertSame([4], $evidence['blocked_issues']);
        self::assertSame([], ReleaseAudit::stableGateErrors($root, $audit));
    }

    public function test_stable_gate_fails_while_the_published_upgrade_is_pending(): void
    {
        $root = dirname(__DIR__, 2);
        $audit = ReleaseAudit::load($root.'/tools/audit/release-audit.json');
        /** @var array<string, mixed> $artifacts */
        $artifacts = $audit['artifacts'];
        $artifacts['upgrade_from_published_release'] = 'pending-from-published-beta';
        $audit['artifacts'] = $artifacts;

        self::assertSame([], ReleaseAudit::validationErrors($root, $audit));
        self::assertSame(
            ['The upgrade path from the previous published release is not verified.'],
            ReleaseAudit::stableGateErrors($root, $audit),
        );
        self::assertSame('pending-from-published-beta', ReleaseAudit::machineEvidence($audit)['published_upgrade']);
    }

    public function test_audit_rejects_a_missing_hotspot_source(): void
    {
        $root = dirname(__DIR__, 2);
        $audit = ReleaseAudit::load($root.'/tools/audit/release-audit.json');
        /** @var array<string, mixed> $control */
        $control = $audit['controls'][0];
        $control['sources'] = ['../outside-repository.php'];
        $audit['controls'][0] = $control;

        self::assertContains(
            '$.controls[0].sources[0] must resolve to a repository file.',
            ReleaseAudit::validationErrors($root, $audit),
        );
    }

    public function test_audit_cannot_mark_external_release_gates_complete_without_evidence(): void
    {
        $root = dirname(__DIR__, 2);
        $audit = ReleaseAudit::load($root.'/tools/audit/release-audit.json');
        /** @var array<string, mixed> $gate */
        $gate = $audit['external_gates'][0];
        $gate['status'] = 'complete';
        $audit['external_gates'][0] = $gate;

        self::assertContains(
            '$.external_gates[0].status must be blocked or verified.',
            ReleaseAudit::validationErrors($root, $audit),
        );
    }

    public function test_external_gate_issue_numbers_can_move_without_weakening_the_gate_contract(): void
    {
        $root = dirname(__DIR__, 2);
        $audit = ReleaseAudit::load($root.'/tools/audit/release-audit.json');

        foreach ([2, 4] as $index => $issue) {
            /** @var array<string, mixed> $gate */
            $gate = $audit['external_gates'][$index];
            $gate['issue'] = $issue;
            $audit['external_gates'][$index] = $gate;
        }

        self::assertSame([], ReleaseAudit::validationErrors($root, $audit));
        self::assertStringContainsString(
            'Package publication gate #2 is **verified**',
            ReleaseAudit::render($audit),
        );
        self::assertStringContainsString('A stable tag needs a verified upgrade from a published release', ReleaseAudit::render($audit));
        self::assertSame([4], ReleaseAudit::machineEvidence($audit)['blocked_issues']);
    }

    public function test_external_gate_issue_numbers_must_be_positive_and_unique(): void
    {
        $root = dirname(__DIR__, 2);
        $audit = ReleaseAudit::load($root.'/tools/audit/release-audit.json');
        /** @var array<string, mixed> $first */
        $first = $audit['external_gates'][0];
        /** @var array<string, mixed> $second */
        $second = $audit['external_gates'][1];
        $first['issue'] = 0;
        $audit['external_gates'][0] = $first;

        self::assertContains(
            '$.external_gates[0] must contain a string id and positive integer issue.',
            ReleaseAudit::validationErrors($root, $audit),
        );

        $first['issue'] = $second['issue'];
        $audit['external_gates'][0] = $first;

        self::assertContains(
            '$.external_gates issue numbers must be unique.',
            ReleaseAudit::validationErrors($root, $audit),
        );
    }

    public function test_report_does_not_turn_pre_release_checks_into_stable_approval(): void
    {
        $root = dirname(__DIR__, 2);
        $report = ReleaseAudit::render(ReleaseAudit::load($root.'/tools/audit/release-audit.json'));

        self::assertStringContainsString('does not approve a release by itself', $report);
        self::assertStringContainsString('published `v1.0.0-beta.3` to the published `v1.0.0-rc.1` from Packagist', $report);
        self::assertStringContainsString('issues/2', $report);
        self::assertStringContainsString('issues/4', $report);
        self::assertStringNotContainsString('beta-adoption', $report);
        self::assertStringContainsString('timeouts remain in its denominator', $report);
        self::assertStringContainsString('do not claim a repository-wide mutation score', $report);
    }

    public function test_stable_gate_passes_once_the_published_upgrade_is_verified(): void
    {
        $root = dirname(__DIR__, 2);
        $process = new Process([PHP_BINARY, $root.'/tools/audit/gate.php'], $root);

        self::assertSame(0, $process->run(), $process->getErrorOutput());
        self::assertStringNotContainsString('not verified', $process->getErrorOutput().$process->getOutput());
    }
}
