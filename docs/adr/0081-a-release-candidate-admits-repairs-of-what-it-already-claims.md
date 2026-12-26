# ADR-0081: A release candidate admits repairs of what it already claims

## Status

Accepted. Governs every change between 1.0.0-rc.12 and the `v1.0.0` tag, and lapses at that
tag. Refines the freeze the [upgrade guide](../upgrade.md#what-100-rc12-means) states for the
RC phase: `#[Api]` change stays additive, and a change that is not additive still needs a
critical defect behind it.

## Context

A release candidate promises that what it ships will not move under its users. The upgrade guide
expressed that as "bug fixes and documentation improvements may land before 1.0.0 final; new
features will not". The rc.12 line does not fit that sentence: it publishes the compliance control
engine as `#[Api]`, adds a sealed backup primitive marked `#[Api(since: '1.0.0-rc.12')]`, and
brings AI egress control, streaming and inference auditing. Each of those subsystems is shipped
and advertised, and each is completed during the RC phase.

Two readings were available. Under the literal one, completing those subsystems waits for 1.0.x.
Under no rule at all, the release never converges. A rule is needed that a reviewer can apply to a
single change and get one answer.

## Decision drivers

1. Something the framework ships or documents must do what it says at 1.0.0.
2. The set of changes still admitted must be closed, so the release converges.
3. A reviewer must be able to classify any change without asking anyone.

## Decision

Until `v1.0.0`, a change lands only if it passes one of two tests.

1. **It repairs what the framework already ships or advertises**: a registered route, a shipped
   control whose backing service exists, a documented configuration key, an `#[Api]` contract, a
   compliance control a mapping claims, or a bundled extension kept for 1.0.0.
2. **It completes a subsystem already on the rc.12 line**: the compliance control engine, sealed
   backup, AI egress, streaming and inference auditing, the ai-governance durable stores, the
   per-script font bundle, or the extension sandbox.

Every `#[Api]` addition is additive, is named under `[Unreleased] Added` in the changelog, and
passes `composer bc:check`. A shipped control with nothing behind it is removed rather than built,
unless it is one of the exceptions below. Everything else is scheduled for 1.0.x.

### Exceptions decided by the maintainer

Each of these would be deferred by the rule, and ships in 1.0.0 by a decision taken on
22–23 September 2026.

- **Default authentication.** The default `AuthenticatorInterface` implementation and the
  login and logout routes in `pulsar/auth` ship, with the portable `auth_users` migration.
- **CMS controls.** Five CMS controls are built rather than removed; the changelog names each
  one when it lands.
- **EU AI Act Chapter III.** The Article 15 accuracy declaration, the Article 73 serious-incident
  path (including the change to the breach-notification deploy check), the human-oversight drill,
  and date-aware controls ship in 1.0.0.

## Alternatives considered

### Keep the sentence

It forbids completing the subsystems that the release candidate already advertises. Rejected: a
freeze statement must fit the line it governs, or a reviewer cannot apply it.

### No rule until 1.0.0

Every change would be argued on its own, and the release would not converge. Rejected.

## Consequences

### Positive

- Any change can be classified by reading it against two tests.
- 1.0.0 ships every behaviour it advertises complete.

### Negative

- The 1.0.0 surface is larger than a strict freeze would give, and every addition must pass
  `bc:check` and carry a changelog line.

### Neutral

- After `v1.0.0`, [the deprecation policy](../deprecation-policy.md) and semantic versioning
  govern; this record stays as the account of how 1.0.0 was scoped.

## Security impact

None directly. A security repair is a repair, and lands under the first test.

## Performance impact

None.

## Migration / rollback plan

Nothing to migrate. The rule lapses at the `v1.0.0` tag.

## Links

- [Upgrade guide](../upgrade.md#what-100-rc12-means)
- [ADR-0001](0001-ci-gates-and-adr-discipline.md)
