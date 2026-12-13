# Public API and versioning

## The frozen API

[`tools/api/public-api.json`](../../tools/api/public-api.json) lists the
supported functions, types and signatures. `composer api:check` compares it
with the code and fails on any change; `composer check` and both CI matrix jobs
run it.

It covers `race()` and `RaceBuilder`, `ParticipantBuilder`, `RaceResult`,
`ParticipantResult`, `RaceTimeline`, `TimelineEvent`, `ParticipantContext`, the
`ParticipantBootstrap` and `Reporter` contracts, the three reporters, the exceptions under
`RaceProofException`, and `race_point()` with `RaceProof\Runtime\Checkpoint`
(`sync()` and `active()`). Anything not in the file is internal, whatever its
PHP visibility: construction, serialization, worker coordination, commands,
support classes and the runtime activation methods. Methods marked `@internal`
are left out of the snapshot. Configuration keys documented for users and
command names and options count as public even though reflection cannot
snapshot them.

To change it:

1. run `php tools/api/check.php --print` and review the exact difference;
2. apply the rules below and update docs, `UPGRADING.md` and tests with it;
3. after review, run `php tools/api/check.php --write`;
4. say in the changelog whether the change is additive, a deprecation or
   breaking. Refreshing the file does not make a change compatible.

## Versioning

Both packages follow semantic versioning and share one version: tag `vX.Y.Z`
releases both, runtime first. `raceproof/laravel` requires the matching runtime
as the floor of a compatible range, so applications can take runtime fixes on
their own. Before `1.0.0` there is no compatibility promise, but the API file
still makes every change explicit. Pre-releases use SemVer identifiers such as
`1.0.0-beta.1`, and users must allow that stability in Composer.

For `1.x`:

- patch releases contain compatible fixes and doc changes;
- minor releases may add optional methods, result fields, config keys or report
  fields without changing existing meaning;
- a major release is needed to remove or rename a frozen symbol, add a required
  argument, accept less input, throw in more normal cases, or change documented
  behavior;
- PHP, Laravel, database or OS support is dropped only in a major release,
  unless the upstream version is out of support or keeping it is a security
  risk;
- JSON report and timeline formats have their own `schema_version`, which a
  minor release must not change in place.

A fix may reject input that was already documented as invalid. A security fix
may narrow behavior, and the release notes must say so. A fix may also make a
race test fail that passed only because of the bug, such as a crashed worker
counted as finished; the release notes must say so too.

To deprecate: mark the symbol `@deprecated` with its replacement and the major
that removes it; document the migration in `UPGRADING.md` and the changelog;
trigger at most one `E_USER_DEPRECATED` per process, without request data; keep
tests for both paths; remove it no earlier than the next major. An exploitable
security problem can skip this, with the reason in the advisory.
