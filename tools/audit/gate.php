<?php

declare(strict_types=1);

use RaceProof\AuditTools\ReleaseAudit;

$root = dirname(__DIR__, 2);
require_once __DIR__.'/ReleaseAudit.php';

$audit = ReleaseAudit::load($root.'/tools/audit/release-audit.json');
$errors = ReleaseAudit::stableGateErrors($root, $audit);
$auditReport = file_get_contents($root.'/docs/maintainers/release-audit.md');

if (! is_string($auditReport) || $auditReport !== ReleaseAudit::render($audit)) {
    $errors[] = 'The generated pre-release audit report is stale.';
}

if ($errors !== []) {
    fwrite(STDERR, "Stable release gate is blocked:\n- ".implode("\n- ", $errors)."\n");
    exit(1);
}

fwrite(STDOUT, "Stable release gate is backed by the published upgrade and the pre-release audit.\n");
