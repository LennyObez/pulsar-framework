# ADR-0082: One line of PHP is supported

## Status

Accepted. Decided by the maintainer on 26 December 2026. Governs the PHP version that
`composer.json`, the bundled extensions, the checks, the generated projects and the guides ask for.

## Context

Pulsar 1.0.0 is a long-term release: three years of support from its date
([support plan](../lts-plan.md#support-windows)). PHP supports a line for two years with fixes and
two more with security fixes only, each until 31 December:

| Line of PHP | Released         | Fixes until      | Security fixes until |
| ----------- | ---------------- | ---------------- | -------------------- |
| 8.5         | 20 November 2025 | 31 December 2027 | 31 December 2029     |
| 8.6         | 19 November 2026 | 31 December 2028 | 31 December 2030     |

A 1.0.0 released in 2027 is supported into 2030. PHP 8.5 ends before that, and a framework for
regulated systems cannot promise security on a line of PHP that receives none.

PHP 8.6 also changes what the framework has to do. It gives sessions safe defaults, and deprecates a
session handler that cannot create and check an identifier. Supporting two lines means writing for
the older one and testing on both.

## Decision drivers

1. The support window of 1.0.x lies inside the security window of the PHP it runs on.
2. One line is tested, so what the checks say is what an application runs.
3. The version is written once, as [ADR-0067](0067-the-version-is-declared-once-and-derived-everywhere.md)
   asks for the framework's own.

## Decision

**Pulsar 1.0.x requires PHP 8.6.1 or later, and is supported on the line that its checks run on: 8.6.**
A later line installs; a minor release supports it once the checks run on it as well. 8.6.1 is the
first release of the line without a published advisory on the day of this decision.

- `Version::PHP_LINE` and `Version::REQUIRED_PHP` say it. `pulsar init`, `make:extension`, the Docker
  development environment and `pulsar doctor` read them there.
- `composer.json` requires `REQUIRED_PHP`, `.php-version` names a release of the line for the checks,
  and each bundled extension asks for the line. A test holds the three to the constants.
- The next major release moves to the newest stable line of its day. A minor or a patch release never
  raises the line.

## Alternatives considered

### Support 8.5 and 8.6

An application could stay on 8.5 for a while. Rejected for 1.0.x: the last months of its support
would run on a PHP without security fixes, and every change would need two proofs.

### Support 8.5 only

Rejected: the line would lose its fixes in the first year of 1.0.x.

## Consequences

### Positive

- Every release of 1.0.x runs on a PHP that still receives security fixes.
- One result says whether a change works.

### Negative

- An application moves its server to PHP 8.6 before it takes 1.0.0. The
  [upgrade guide](../upgrade.md) says what to look at.

### Neutral

- Extensions of PHP from PECL follow a new line with some delay. The framework requires none of them.

## Security impact

Positive: the PHP below the framework receives security fixes for as long as the framework does.

## Performance impact

None by itself. The budgets are measured on the line that the checks use.

## Migration / rollback plan

The upgrade guide describes the move. Going back to 8.5 is a change of the constants, of the
manifests and of the checks, and lasts until something uses a feature of 8.6.

## Links

- [Supported versions of PHP](https://www.php.net/supported-versions.php)
- [Support plan](../lts-plan.md#php-version-support)
- [ADR-0067](0067-the-version-is-declared-once-and-derived-everywhere.md)
