# VISION.md

## Purpose

### Origin

<!-- What experience, unmet need, or recurring frustration led to this project? -->

### Problem Statement

Many residential and small-business internet providers delegate an IPv6 prefix that can
change without notice. pfSense configurations may contain global addresses derived from
that prefix in interfaces, virtual addresses, aliases, firewall and NAT rules, DHCPv6,
and VPN settings. When the delegated prefix changes, those embedded addresses become stale
together and services can fail in ways that are difficult to diagnose.

### Target Audience

- **pfSense operators with dynamic IPv6 delegation** - Administrators whose ISP changes
  the routed prefix while host portions and firewall intent should remain stable.
- **Home-lab and small-network administrators** - Users maintaining aliases, services,
  and VPNs that reference globally routed IPv6 addresses.
- **Package maintainers** - Contributors who need an installable, testable pfSense
  package rather than files copied onto the firewall by hand.

### Value Proposition

IPv6 Prefix Updater for pfSense keeps the configuration fields an operator approves
aligned with the current delegated prefix while preserving host bits and firewall intent.
Package Manager installation, WebGUI settings, built-in scheduling, backups, locking,
notifications, signed updates, and removal stay predictable from the pfSense interface.

## Product Direction

### Principles

- **Protect configuration first** - Validate, preview, back up, and verify before a
  change is committed.
- **Idempotent operation** - An unchanged prefix produces no configuration write,
  service churn, or duplicate notification.
- **pfSense-native lifecycle** - Installation, settings, scheduling, logs, upgrades, and
  removal follow package conventions rather than modify a root home directory.
- **Targeted mutation** - Update understood IPv6-bearing fields, not every matching text
  value in the configuration.
- **Explain every change** - Logs and notifications identify the interface, prefix
  transition, affected areas, and result without dumping the full configuration.
- **Compatibility is explicit** - Supported pfSense releases and configuration shapes
  are tested and documented rather than assumed.

### Scope

- Install, update, and remove through pfSense package conventions, including signed,
  checksum-verified self-updates from the project's GitHub releases.
- Configure one or more monitored interfaces and their delegated prefix lengths in the
  package settings.
- Let the operator choose which approved configuration fields a run may update, by field
  group with single-field exceptions; the approved fields are listed in the documentation
  site's approved-fields reference.
- Schedule prefix checks and release checks through pfSense's own cron configuration,
  without the separate Cron package.
- Prevent concurrent runs, detect the current global IPv6 prefix, and compare it with the
  last successful state.
- Back up configuration before mutation, keep package-owned backups, and recover the
  package after a full configuration restore.
- Write through pfSense configuration APIs, reload only affected services, and notify
  after a change.
- Expose status, dry-run previews, and logs from the package interface, translated into
  the languages pfSense offers.
- Move a firewall from the legacy updater to the package without manual steps.

### Explicit Non-Goals

- Obtaining or negotiating an IPv6 prefix from the ISP.
- Replacing DHCPv6 Prefix Delegation or router advertisements.
- Performing unrestricted search-and-replace across `config.xml`.
- Editing remote WireGuard peer configuration files that pfSense does not own.
- Requiring an external controller or cloud service.
- Claiming compatibility with untested pfSense forks or releases.
- Changing host portions, firewall intent, or unrelated configuration.

## Product Design

### Core Capabilities

The package detects prefix transitions, plans changes to approved configuration fields,
protects the write with locking and backup, verifies the result, and reports its status
through pfSense-native scheduling, logs, notifications, and WebGUI tabs (Settings, Status,
Fields, Backups, Cleanup, and About).

### User Experience

Operators configure monitored interfaces and schedules in pfSense, choose the fields a run
may change, preview a run before it writes, see no-op and change outcomes without reading
raw configuration, and retain a clear recovery path for every write.

### Domain Model

| Concept              | Description                                                                                                 |
|----------------------|-------------------------------------------------------------------------------------------------------------|
| Monitored interface  | A settings row naming an interface whose global address reveals a delegated prefix, with its prefix length. |
| Baseline             | The last successful prefix and source address the next check compares against.                              |
| Field selection      | The operator's field-group switches and single-field exceptions that define the approved fields.            |
| Change plan          | The complete set of approved-field changes and service reloads a run builds before its single write.        |
| Run outcome          | The reported result of a run, such as No change, Success, Warning, or Failure.                              |
| Configuration backup | A package-owned copy of `config.xml` taken before a write.                                                  |

## Positioning

### Alternatives

<!-- Identify realistic alternatives, including doing nothing or using a manual workflow. State what each alternative does well. -->

### Differentiators

| IPv6 Prefix Updater for pfSense                    | Manual script workflows                        |
|----------------------------------------------------|------------------------------------------------|
| Package Manager lifecycle and WebGUI configuration | Files copied into a root home directory        |
| Built-in scheduling and single-run coordination    | Separate Cron package and hand-written entries |
| Targeted, operator-selected configuration fields   | Broad text replacement or manual edits         |
| Visible backup and change status                   | Recovery knowledge held outside the tool       |

## Risks and Future

### Risks

<!-- Record assumptions, technical constraints, adoption risks, or product risks that could materially affect success. -->

### Open Questions

<!-- Record unresolved product decisions. Remove an entry after its answer is incorporated into the appropriate canonical section. -->

### Roadmap

<!-- Describe the sequence of outcomes the project should pursue without hard-coding release numbers or dates. Remove an outcome once it ships and describe it in the canonical section that now owns it. -->

### Success Criteria

<!-- Describe the observable outcomes that would indicate the project is succeeding or failing. -->

## Marketing Copy

### Tagline

Keep pfSense IPv6 references current when your ISP changes the prefix.

### Elevator Pitch

IPv6 Prefix Updater for pfSense is a native package for networks with dynamic IPv6 Prefix
Delegation. It detects a changed prefix, safely updates the pfSense configuration fields
you approve, preserves the host portion of each address, and reports what changed. Package
Manager installation, built-in scheduling, backups, and visible status replace a root
script and manual Cron setup.

### Key Features

- **Automatic prefix tracking** - Compare each monitored interface's prefix with the last
  successfully applied state.
- **Safe targeted updates** - Preserve host portions while changing only the fields you
  approve on the Fields tab.
- **Configuration protection** - Back up before writing, keep package backups, and keep a
  clear recovery path.
- **Package-native scheduling** - Configure recurring checks without manually installing
  a script or creating a separate Cron entry.
- **Operational visibility** - Report no-op, success, warning, and failure outcomes
  through package status, logs, and pfSense notifications, with a dry-run preview.
- **Signed updates** - Check for new releases and install checksum- and signature-verified
  updates from the About tab.

### Voice

<!-- Record words, phrases, claims, or tones that product and documentation copy should use or avoid. -->

## Glossary

The documentation site's terminology reference (`apps/docs/docs/reference/terminology.mdx`)
holds the full term list; the core terms are:

| Term              | Definition                                                                                        |
|-------------------|---------------------------------------------------------------------------------------------------|
| Delegated prefix  | The IPv6 network prefix assigned by an ISP, commonly through DHCPv6 Prefix Delegation.            |
| Host portion      | The address bits after the delegated prefix that identify a specific interface or service.        |
| Baseline          | The last successfully applied prefix and source address that the next check compares against.     |
| Prefix transition | A detected change from the baseline to the active prefix, including a changed prefix length.      |
| Field group       | A group of configuration fields controlled by one switch on the Fields tab.                       |
| Approved field    | An exact pfSense configuration field the package is allowed to rewrite under the field selection. |
| No-op run         | A successful check where the active prefix matches the baseline and no write is needed.           |
| Legacy updater    | The version 1.x `update.php` script run from `/root` by a Cron entry, which the package migrates. |

## Additional Vision Notes

<!--
Place genuinely project-specific vision material here under descriptive third-level headings.
Do not create additional second-level sections. Prefer a canonical section above whenever one
fits, and do not use this section as a duplicate backlog or implementation log.
-->
