# Security policy

## Supported versions

The latest minor line gets security fixes on a best-effort basis with no
response-time SLA. When 1.1 ships, 1.0.x stops getting fixes unless the 1.1
release notes give it an end-of-support date.

| Line | Security fixes |
| --- | --- |
| `1.0.x` | Supported |
| Latest commit on `main` | Supported |
| `v1.0.0-beta.1` to `v1.0.0-rc.1` | Unsupported prereleases; upgrade to 1.0 |
| Older commits | Unsupported |

When a new minor line ships, this table and the release notes name every
supported line and its end-of-support date. No hypothetical version is treated
as supported.

## Reporting a vulnerability

Please use GitHub private vulnerability reporting for this repository. If that channel is unavailable, contact the repository owner privately through their GitHub profile and request a secure reporting channel.

Include:

- the affected commit or version;
- a minimal reproduction;
- the expected and observed safety boundary;
- the likely impact;
- any known workaround.

Do not include live credentials or target production systems. Please allow reasonable time for investigation before disclosure.

## Security boundaries

RaceProof deliberately refuses production execution and is disabled by default.
Reports that bypass those controls, escape the coordinator directory, launch an
arbitrary command through a worker, expose secrets, or permit unintended
database writes are treated as high priority.

Release and CI workflows pin third-party actions to full commits, audit locked
Composer dependencies, and keep publication credentials in a protected release
environment. See [the maintenance policy](docs/maintainers/releasing.md#maintenance) and
[known limitations](docs/troubleshooting.md#limits).
