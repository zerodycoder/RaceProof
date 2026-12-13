# Releasing

Signed releases are on Packagist. A stable tag is created only when the
release audit allows it. The release workflow stops on a missing secret, an
unsigned tag, a commit outside `main`, missing CI, version drift or missing
Packagist metadata.

## One-time repository setup

Packagist needs public repositories. Before the first beta:

1. make the source repository public;
2. create an empty runtime repository and set the `release` environment
   variable `RUNTIME_SPLIT_REPOSITORY` to its `owner/name`; restrict that
   environment to tags matching `v[0-9]*.[0-9]*.[0-9]*`;
3. from a clean, green `main`, seed the public runtime repository with the
   subtree commands below;
4. register both public repository URLs on Packagist once each shows its
   `composer.json`;
5. set `RUNTIME_SPLIT_TOKEN` with write access to the runtime repository only;
6. set `PACKAGIST_USERNAME` and a safe-update `PACKAGIST_API_TOKEN`;
7. set `RELEASE_GPG_PRIVATE_KEY` and `RELEASE_GPG_PASSPHRASE`, publish the public
   key on the maintainer's GitHub account and protect the `release` environment;
8. set `ENABLE_GITHUB_ATTESTATIONS=true` only when the repository plan supports
   artifact attestations.

Packagist cannot register an empty repository, so seed the runtime repository's
`main` from this monorepo; never add a handwritten placeholder commit:

```bash
runtime_repository=zerodycoder/raceproof-runtime
runtime_commit="$(git subtree split --prefix=runtime HEAD | tail -n 1)"
test "$(git rev-parse "${runtime_commit}^{tree}")" = "$(git rev-parse HEAD:runtime)"
git push "https://github.com/${runtime_repository}.git" \
  "${runtime_commit}:refs/heads/main"
test "$(git ls-remote "https://github.com/${runtime_repository}.git" \
  refs/heads/main | cut -f1)" = "$runtime_commit"
```

The push needs maintainer authentication, but the
credential must not be embedded in the remote URL or committed. The runtime
repository is generated: never edit it directly. Its issues and history live in
this repository.

## Prepare the release pull request

1. Pick the version by [the versioning rules](api-and-versioning.md#versioning).
2. Run `php tools/release/prepare.php X.Y.Z`. It aligns the package and
   consumer path versions, the package constraints, and the install commands in
   `README.md`, `docs/getting-started.md`, `docs/checkpoints.md` and
   `runtime/README.md`.
3. Run `composer update raceproof/runtime --with-dependencies` and
   `composer consumer:install`, and review both lock changes.
4. Move the `Unreleased` entries into `## [X.Y.Z] - YYYY-MM-DD` and add the
   upgrade notes to `UPGRADING.md`.
5. Run:

   ```bash
   composer validate --strict
   composer --working-dir=runtime validate --strict
   composer audit --locked --no-interaction
   composer check
   composer release:audit
   composer release:dry-run
   php tools/release/validate.php X.Y.Z vX.Y.Z
   ```

6. Open a draft pull request and merge it only when the exact head passes every
   required CI job.

`release:dry-run` builds both ZIP archives twice, compares their SHA-256 hashes,
installs them together and checks that a production checkpoint is a no-op. Its
`release:upgrade-dry-run` step installs `v1.0.0-beta.1` from Packagist in a
throwaway Laravel app, runs a smoke test, upgrades to local archives of the
release version (`RACEPROOF_UPGRADE_CANDIDATE`, else
`RACEPROOF_RELEASE_DRY_RUN_VERSION`, which the release workflow sets to the
tag's version, else the version `prepare.php` wrote into `composer.json`) and
repeats it, writing to
`build/release/upgrade`. It only counts when rerun on the exact candidate.

`release:audit` checks [the release audit](release-audit.md) against
[`tools/audit/release-audit.json`](../../tools/audit/release-audit.json);
regenerate the page with `composer release:audit-report`, never by hand. Stable
tags also run `composer release:gate`, which fails until the upgrade from a
published release is marked verified. Issue #4 tracks the stable release itself
and is closed only after it is published.

## Publish

From a clean, current `main`:

```bash
git tag -s vX.Y.Z -m "RaceProof X.Y.Z"
git push origin vX.Y.Z
```

The release workflow verifies the signature, `main` ancestry, metadata,
changelog, dependency audit, API snapshot and required checks on that commit;
rebuilds and installs the archives; pushes the runtime subtree commit and a
signed runtime tag; publishes the runtime release and waits until Packagist
shows it; signs `SHA256SUMS` and `provenance.json`; then publishes the Laravel
release, waits for Packagist, and installs both packages from Packagist in a
clean project. The runtime is always published first.

After publishing, verify both tag signatures and the downloads against
`SHA256SUMS`, check the Packagist references, run the getting-started guide in a
fresh Laravel app, upgrade from the previous published version, and run
`composer install --no-dev` in an app with a checkpoint to confirm
`race_point()` loads and does nothing.

## Rollback

Published versions and tags never change. Never move a tag or replace an asset
under the same version.

- Neither package on Packagist yet: fix the commit, delete only the failed
  unpublished tags and releases, and tag again.
- Runtime published, Laravel not: leave the runtime version alone, then finish
  the same Laravel release or release a new version of both. Say so publicly.
- Laravel published: do not delete it. Mark it as affected, publish an advisory
  if it is a security problem, and release a fixed patch.
- Credentials may be exposed: stop, rotate or revoke them, and follow
  [SECURITY.md](../../SECURITY.md).

Before rerunning after a partial publish, compare the tag commit and every
archive hash; the workflow rejects a runtime tag that does not match the split.

## Maintenance

Maintenance is best effort, with no response-time promise. Before 1.0, fixes go
to the latest `main` only. After 1.0, the latest minor line gets bug and
security fixes; an older line is supported only if the release notes give an
end-of-support date, and `SECURITY.md` must list the same lines. Security fixes
come before features. Requests for load testing, production traffic generation
or automatic race detection may be closed as out of scope. GitHub Actions are
pinned to full commit SHAs.
