<?php

declare(strict_types=1);

namespace RaceProof\Laravel\Tests\Unit;

use PHPUnit\Framework\TestCase;
use RaceProof\AuditTools\ReleaseAudit;
use Symfony\Component\Process\Process;

require_once dirname(__DIR__, 2).'/tools/audit/ReleaseAudit.php';

final class ReleaseAuditTest extends TestCase
{
    public function test_committed_audit_is_valid_current_and_eligible(): void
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
        self::assertSame('eligible', $evidence['release_status']);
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
        self::assertSame('blocked', ReleaseAudit::machineEvidence($audit)['release_status']);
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

    public function test_audit_rejects_issue_based_release_gates(): void
    {
        $root = dirname(__DIR__, 2);
        $audit = ReleaseAudit::load($root.'/tools/audit/release-audit.json');
        $audit['external_gates'] = [['id' => 'stable-release', 'issue' => 4, 'status' => 'blocked']];

        self::assertContains('$.external_gates is not allowed.', ReleaseAudit::validationErrors($root, $audit));
        self::assertContains('$.external_gates is not allowed.', ReleaseAudit::stableGateErrors($root, $audit));
    }

    public function test_report_does_not_turn_pre_release_checks_into_stable_approval(): void
    {
        $root = dirname(__DIR__, 2);
        $report = ReleaseAudit::render(ReleaseAudit::load($root.'/tools/audit/release-audit.json'));

        self::assertStringContainsString('does not approve a release by itself', $report);
        self::assertStringContainsString('published `v1.0.0-beta.3` to the published `v1.0.0-rc.1` from Packagist', $report);
        self::assertStringNotContainsString('/issues/', $report);
        self::assertStringNotContainsString('Tracking issue', $report);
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
