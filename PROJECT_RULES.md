# PROJECT_RULES.md

## Project Identity

### Name and Description

- **Project name:** IPv6 Prefix Updater for pfSense (`pfsense-ipv6-prefix-updater`)
- **Description:** A pfSense package that safely follows dynamic ISP IPv6 prefix changes
  across firewall configuration.
- **Primary languages:** PHP (package runtime and WebGUI), TypeScript and JavaScript
  (Nova tooling, package scripts, tests, documentation site), and POSIX shell (packaging
  and test runners)
- **Frameworks / runtimes:** pfSense package system on FreeBSD ports, Node.js with Nova,
  Docusaurus with `@cbnventures/docusaurus-preset-nova`, and Vitest

### Repository URL

- **URL:** https://github.com/mrjackyliang/pfsense-ipv6-prefix-updater

## Repository Structure

### Repository Layout

```text
pfsense-ipv6-prefix-updater/
├── .changelog/                 — Pending changelog fragments for nova utility changelog
├── .github/                    — Nova-generated workflows, issue templates, and funding file
├── apps/
│   └── docs/                   — Docusaurus documentation workspace
├── packages/
│   └── ipv6-prefix-updater/    — pfSense package workspace (port, scripts, PHP tests)
├── assets/                     — Project-owned supporting assets outside workspace source
├── conventions/                — Nova-generated coding conventions
├── scripts/                    — Root Nova-linking script
├── tests/                      — Root project-contract tests
├── AGENTS.md                   — Nova-generated Codex instructions
├── CLAUDE.md                   — Nova-generated Claude Code instructions
├── install.sh                  — Retired 1.x installer URL; prints the package install command
├── nova.config.json            — Nova project identity, workspaces, workflows, and recipes
├── package.json                — Private Nova monorepo root manifest
├── PROJECT_RULES.md            — Repository operating contract
├── README.md                   — Nova-generated project README
├── update.php                  — Retired 1.x Cron entry point; raises one pfSense notice
└── VISION.md                   — Product purpose and package direction
```

### Source Structure

- `packages/ipv6-prefix-updater/port/` — The FreeBSD port template: the Makefile template,
  package description, packing list, and `files/`.
  - `port/files/` — Install and deinstall hook templates and the installed file tree.
  - `port/files/usr/local/pkg/` — The package XML (settings form, menu, tabs) and the
    lifecycle include that holds the pfSense hook functions.
  - `port/files/usr/local/pkg/ipv6-prefix-updater/` — Package PHP classes: pure domain
    logic (prefix math, field scanning and detection, field selection, change planning,
    monitored-interface rows, legacy detection) in `PfSense\Ipv6PrefixUpdater\Domain`,
    and runtime services (run coordination, state, backups, locking, legacy migration,
    restore recovery, releases and updates, platform and HTTP adapters, package-owned
    translations) in `PfSense\Ipv6PrefixUpdater\Runtime`.
  - `port/files/usr/local/www/` — WebGUI pages for the Status, Fields, Backups, Cleanup,
    and About tabs (Settings uses pfSense's `pkg_edit.php`).
  - `port/files/usr/local/sbin/` — The `ipv6-prefix-updater` CLI used by cron and the
    WebGUI.
  - `port/files/usr/local/share/pfSense-pkg-Ipv6PrefixUpdater/` — Package info, logo, and
    the release-signing public keys.
- `packages/ipv6-prefix-updater/scripts/` — Port staging, FreeBSD packaging, package
  validation, and the PHP test runner.
- `packages/ipv6-prefix-updater/tests/` — PHP test suites; `stubs/` holds pfSense include
  stubs and `fixtures/` holds release-signing fixtures.
- `apps/docs/docs/` — English documentation pages, grouped into configure, operate,
  safety, reference, and contributing folders.
- `apps/docs/i18n/` — Per-locale translated pages and interface text.
- `apps/docs/scripts/` — Locale generation from the locale copy file and package
  translations.
- `apps/docs/src/` — Homepage and site plugins.

### Key Files

| File                                                                                                        | Purpose                                                                                                                                      | When to modify                                                             |
|-------------------------------------------------------------------------------------------------------------|----------------------------------------------------------------------------------------------------------------------------------------------|----------------------------------------------------------------------------|
| `nova.config.json`                                                                                          | Project identity, workspaces, workflows, recipes, and environment prefixes                                                                   | Through `nova utility configure` when project metadata or workflows change |
| `packages/ipv6-prefix-updater/port/Makefile.template`                                                       | FreeBSD port Makefile; staging stamps the workspace version, and the `pfsense sync-identity` recipe syncs `COMMENT`, `WWW`, and `MAINTAINER` | Port metadata changes outside those synced variables                       |
| `packages/ipv6-prefix-updater/port/pkg-plist`                                                               | Every file the package installs                                                                                                              | Adding, renaming, or removing an installed file                            |
| `packages/ipv6-prefix-updater/port/files/usr/local/pkg/ipv6-prefix-updater.xml`                             | Settings form, menu entry, and tab list                                                                                                      | Adding a setting or tab                                                    |
| `packages/ipv6-prefix-updater/port/files/usr/local/pkg/ipv6-prefix-updater.inc`                             | pfSense hook functions, cron synchronization, and settings validation                                                                        | Changing lifecycle, scheduling, or validation behavior                     |
| `packages/ipv6-prefix-updater/port/files/usr/local/pkg/ipv6-prefix-updater/PlatformAdapter.php`             | Interface for every pfSense call the runtime makes                                                                                           | Adding a pfSense operation                                                 |
| `packages/ipv6-prefix-updater/port/files/usr/local/pkg/ipv6-prefix-updater/PackagePaths.php`                | Package-owned filesystem and configuration locations                                                                                         | Moving state, locks, backups, or settings paths                            |
| `packages/ipv6-prefix-updater/port/files/usr/local/pkg/ipv6-prefix-updater/TestedReleases.php`              | Tested pfSense release matrix                                                                                                                | After a pfSense release passes lab verification                            |
| `packages/ipv6-prefix-updater/port/files/usr/local/share/pfSense-pkg-Ipv6PrefixUpdater/release-signing.pub` | Public keys installed copies trust for self-updates                                                                                          | Rotating the release-signing key                                           |
| `packages/ipv6-prefix-updater/scripts/check-package.mjs`                                                    | Required-file list, packing-list coverage, and adapter-boundary checks                                                                       | Adding a required file or a new adapter boundary                           |
| `install.sh` and `update.php`                                                                               | Retired 1.x entry points still fetched by old installers                                                                                     | Only to change the retirement message                                      |

## Build and Tooling

### Prerequisites

| Tool                                          | Version source                                                               | Purpose                                              |
|-----------------------------------------------|------------------------------------------------------------------------------|------------------------------------------------------|
| Node.js                                       | `engines` in `package.json`                                                  | Nova tooling, scripts, and the documentation site    |
| npm                                           | `packageManager` in `package.json`                                           | Workspace installs and scripts                       |
| PHP or Docker                                 | `packages/ipv6-prefix-updater/scripts/test-domain.sh` (Docker image default) | PHP lint and test suites                             |
| FreeBSD with a pfSense FreeBSD-ports checkout | `packages/ipv6-prefix-updater/scripts/build-package.sh`                      | Building the `.pkg` artifact                         |
| Disposable pfSense lab                        | `TestedReleases.php`                                                         | Install, upgrade, mutation, and removal verification |

### Commands

Run from the repository root.

| Command                                                     | What it does                                                                                                                                                                                                                                                               |
|-------------------------------------------------------------|----------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------|
| `npm run dev` / `npm run prod`                              | Start or serve the documentation site; the package workspace defines neither                                                                                                                                                                                               |
| `npm run check`                                             | Root lint, type checks, and tests, plus each workspace's `check`; the package check runs the PHP suites and `check-package.mjs`                                                                                                                                            |
| `npm run build`                                             | Stage the port into `packages/ipv6-prefix-updater/build/port` and build the documentation site                                                                                                                                                                             |
| `npm run deploy`                                            | Run the package workspace's `check` and `build`, then `scripts/build-package.sh`, which builds the `.pkg` and checksums into `packages/ipv6-prefix-updater/build/release`; works only on FreeBSD with `PFSENSE_PORTS_DIR` set; the documentation workspace has no `deploy` |
| `npm run clean`                                             | Remove workspace build output                                                                                                                                                                                                                                              |
| `npm run changelog`                                         | Run `nova utility changelog`                                                                                                                                                                                                                                               |
| `npm run recipes`                                           | Run every enabled Nova recipe                                                                                                                                                                                                                                              |
| `npm run i18n --workspace pfsense-ipv6-prefix-updater-docs` | Regenerate locale interface text and sync and check translations                                                                                                                                                                                                           |

### Environment Variables

Runtime settings live in the pfSense package configuration, not in environment
variables.

| Variable                                                                  | Required                              | Sensitive | Purpose                                                                          |
|---------------------------------------------------------------------------|---------------------------------------|-----------|----------------------------------------------------------------------------------|
| `NODE_ENV`, `LOG_LEVEL`, `LOG_TIME`                                       | No                                    | No        | Nova CLI settings in the Nova-generated `.env.sample` files                      |
| `PFSENSE_PORTS_DIR`                                                       | Yes, for `deploy`                     | No        | Path to the pfSense FreeBSD-ports checkout read by `build-package.sh`            |
| `PHP_TEST_IMAGE`                                                          | No                                    | No        | Overrides the Docker image `test-domain.sh` uses when no local `php` exists      |
| `IPV6_PREFIX_UPDATER_RELEASES_API`, `IPV6_PREFIX_UPDATER_DOWNLOAD_PREFIX` | No                                    | No        | Test-only release endpoint overrides read by the installed CLI in a VM           |
| `PFSENSE_RELEASE_SIGNING_KEY`                                             | No (releases are unsigned without it) | Yes       | GitHub secret the publish workflow uses to add the public key and sign packages  |
| `PFSENSE_FREEBSD_VERSION`                                                 | No                                    | No        | GitHub variable selecting the FreeBSD release of the publish workflow's build VM |

## Workspace Rules

### Workspace Inventory

Workspaces are declared under `workspaces` in `nova.config.json`.

| Workspace                             | Path                             | Role    | Policy    | Responsibility                                          |
|---------------------------------------|----------------------------------|---------|-----------|---------------------------------------------------------|
| `pfsense-ipv6-prefix-updater-project` | `./`                             | project | freezable | Monorepo root, root tooling, and project-contract tests |
| `pfsense-pkg-ipv6-prefix-updater`     | `./packages/ipv6-prefix-updater` | package | trackable | The pfSense package                                     |
| `pfsense-ipv6-prefix-updater-docs`    | `./apps/docs`                    | docs    | freezable | Documentation site published to GitHub Pages            |

### Versioning and Release Model

Only the package workspace carries a release version, in
`packages/ipv6-prefix-updater/package.json`; the freezable root and docs workspaces stay
unversioned. `settings.versionStrategy` and `settings.lockStepVersioning` in
`nova.config.json` set the strategy. Staging stamps the package version into
`build/port/Makefile`, and the package's `CHANGELOG.md` is built from `.changelog/`
fragments.

### Manifest and Configuration Rules

- Every installed file must appear in `port/pkg-plist`; `check-package.mjs` discovers
  runtime files recursively and fails when one is missing from the packing list.
- New runtime files belong in `check-package.mjs`'s required-file list.
- Package settings are stored in `config.xml` under `installedpackages/ipv6prefixupdater`
  (paths in `PackagePaths.php`).
- Key per-interface state by the pfSense interface name, never by settings-row position.

### Naming Conventions

- Pure logic that never touches pfSense uses the `PfSense\Ipv6PrefixUpdater\Domain`
  namespace; classes that coordinate runs or reach pfSense, files, or the network use
  `PfSense\Ipv6PrefixUpdater\Runtime`.
- Global functions in the lifecycle include are prefixed `pfsensePackageIpv6PrefixUpdater`.
- The FreeBSD port and package name is `pfSense-pkg-Ipv6PrefixUpdater`; installed files
  use the `ipv6-prefix-updater` slug.

### Do / Don't

<!--
Record enforceable repository-wide guardrails with their rationale.

**Do:**
- Rule and rationale.

**Don't:**
- Prohibited pattern and rationale.
-->

## Architecture and Data

### Architecture

- **WebGUI** — The package XML and `www/` pages validate and persist settings and start
  CLI runs; they hold no prefix or mutation logic.
- **Lifecycle include** — pfSense hook functions keep their names and signatures and only
  delegate to the runtime and adapter.
- **CLI** — `/usr/local/sbin/ipv6-prefix-updater` is the single entry point for scheduled
  checks, manual runs, dry runs, baseline acceptance, legacy migration, release checks,
  and self-updates.
- **Runtime domain** — Prefix math, field scanning, change planning, and run coordination
  stay independent of a live firewall.
- **Adapters** — Every pfSense and third-party call sits behind a project-owned adapter,
  so an upstream change touches one file:
  - pfSense configuration reads and writes, notices, cron, logging, interface lookups,
    and package XML parsing go through `PlatformAdapter`, implemented only by
    `PfSenseAdapter.php`. The lifecycle include, the CLI, `UpdateManager.php`, and
    `Translator.php` call the adapter; `pfsensePackageIpv6PrefixUpdaterPlatform()` in
    the include returns the shared instance for hooks and package pages.
  - Release checks, downloads, and restore pins read releases through `ReleaseSource`.
    `GitHubReleaseSource.php` alone owns the GitHub URLs and release JSON and returns
    project-owned release arrays.
  - HTTP goes through `HttpClient`. `CurlHttpClient.php` is the only file that calls cURL
    or `set_curlproxy()`.
  - Package pages still use pfSense's WebGUI page helpers (`gettext()` breadcrumbs,
    `g_get()` on the About tab, `mwexec_bg()`) directly.
  - `packages/ipv6-prefix-updater/scripts/check-package.mjs` fails when a runtime file
    other than the adapters calls cURL or the GitHub API.

### Data Flow and Ownership

- A run reads pfSense-owned configuration through the adapter, builds and validates a
  complete change plan, creates a backup, writes once, reloads affected services,
  verifies, then updates the baseline and notifies.
- pfSense owns user configuration, including package settings and cron entries in
  `config.xml`.
- The package owns its state, release-check data, and backups in its data directory
  outside `config.xml`, and its run and release locks; `PackagePaths.php` defines every
  location.

### Error Strategy

- Each run reports one outcome (such as No change, Success, Warning, or Failure) on the
  Status tab and in the system log, with lines prefixed `IPv6 Prefix Updater:`.
- Warning and Failure outcomes always file a WebGUI notice.
- Fail closed on malformed configuration, unsupported schema shapes, backup failure, or
  uncertain write state.
- Never leave the baseline claiming success when the configuration write or a required
  reload failed.
- The CLI rejects unknown or conflicting options with a usage error before touching
  configuration.

## Project Guardrails

### Security, Privacy, and Secrets

#### Configuration Safety Invariants

- Confirm execution inside a supported pfSense environment before reading or writing
  configuration.
- Validate the configured interface and require a prefix length from 48 through 64
  (`Ipv6Prefix::MIN_PREFIX_LENGTH` and `MAX_PREFIX_LENGTH`).
- Reject a link-local, loopback, multicast, unspecified, or otherwise unsuitable address
  as the active global source.
- Acquire the run lock before reading cached state or preparing changes; concurrent runs
  must exit without writing.
- Treat the last successfully applied prefix as state, not merely the previous attempted
  value.
- If the prefix is unchanged, exit successfully without writing configuration, reloading
  services, rotating backups, or sending a change notification.
- Mutate only approved configuration fields with understood IPv6 semantics.
- Produce a complete change plan before the first mutation, back up the current
  configuration through an approved pfSense mechanism, and write once after all changes
  validate.

#### Secrets and Sensitive Data

- The release-signing private key lives only in the `PFSENSE_RELEASE_SIGNING_KEY`
  GitHub secret; only public keys are committed, in `release-signing.pub`.
- Self-updates install only packages that pass SHA-256 and release-signature checks
  against the installed public keys.
- Never log configuration secrets or include the full `config.xml` in errors,
  notifications, or test artifacts.
- Escape output rendered in the WebGUI and validate every persisted setting again at
  execution time.
- Do not build shell commands by concatenating paths, interface names, addresses, or
  other configuration values. Prefer PHP and pfSense filesystem APIs; when a command is
  unavoidable, use a fixed executable and safely separated arguments.

### Platform and Domain Rules

#### Package Lifecycle Rules

- Install application code, configuration metadata, services, and WebGUI files only at
  paths defined by the pfSense package layout in `port/`.
- Use pfSense configuration APIs; do not edit `config.xml` with raw string replacement.
- Keep defaults conservative: scheduled updates stay off until the operator enables them
  and required settings validate.
- Package install and upgrade scripts must be repeatable. They must not erase user
  settings, backups, or logs without an explicit migration rule.
- Package removal stops schedules and removes package-owned runtime artifacts while
  preserving user configuration when pfSense conventions require it.
- Store runtime state and locks in package-owned locations with restrictive permissions,
  never under `/root`.

#### Address and Mutation Rules

- Use binary IPv6 parsing and masking for prefix calculations; do not derive correctness
  from textual abbreviation or string prefixes.
- Preserve host bits exactly when constructing replacement addresses.
- Canonicalize addresses for comparison while preserving the configured semantics on
  output.
- Treat prefix length as part of the state. A changed length requires the same review and
  protection as a changed address.
- Do not modify IPv4 values, link-local addresses, remote peer files, comments, secrets,
  certificates, or unrelated text that happens to contain matching characters.
- Record each planned change by approved configuration path and redacted before or after
  address; never dump the full configuration.
- Report changed fields. Zero planned changes after a prefix transition is a Warning that
  requires operator visibility, not silent success.
- Trigger only the service reloads proven necessary for the fields that changed.

### Compatibility

- `TestedReleases.php` is the supported pfSense release matrix; the documentation site's
  compatibility page describes it. A new pfSense release is unsupported until install,
  upgrade, detection, backup, mutation, notification, and removal are verified in a lab.
- The package is built for any FreeBSD version (ABI `FreeBSD:*`) because it contains no
  compiled code, so one artifact installs on every supported release.
- Isolate compatibility shims and name the versions they support.
- Unknown configuration shapes must be skipped with a warning or stop the run according
  to their risk; they must never be guessed.
- Keep `install.sh` and `update.php` at the repository root: version 1.x installers and
  Cron entries still fetch them, and they must only point to the package and never change
  configuration.
- The legacy migration moves 1.x Cron entries, saved prefixes, and backups into the
  package; keep it working for firewalls still on the legacy updater.

## Testing and Verification

### Test Strategy

- **PHP suites** (`packages/ipv6-prefix-updater/tests/`, run by `test-domain.sh`) cover
  IPv6 parsing, masking, host-bit preservation, invalid input, and prefix-length
  boundaries; field scanning and change planning with sanitized fixtures for every
  approved field group; no-op runs, first-run state, prefix and prefix-length changes,
  concurrent runs, and failures in backup, write, reload, and notification; the pfSense
  adapter; restore recovery; release parsing, checksums, and signatures; and translation
  completeness.
- Tests use fakes of the adapter interfaces (`FakePlatformAdapter`, `FakeHttpClient`,
  `FakeReleaseSource`) or the pfSense stubs in `tests/stubs/`, never a firewall or the
  network.
- Root `tests/` holds project-contract tests; the documentation workspace tests its
  `.env` files, frontmatter, links, tables, glossary links, and type declarations.
- Add sanitized supported-version fixtures for every approved mutation path, and assert
  that a post-write configuration matches the planned change set with no unrelated path
  changed.

### Required Verification

- `npm run check` needs a local `php` or Docker for the PHP suites.
- Package staging, manifest completeness, and permissions are verified by the package
  `check` and `build` scripts.
- Installation, upgrade, mutation, and removal are verified only in a disposable pfSense
  lab; never exercise configuration mutation against a production firewall during
  automated verification.

## Documentation and Ownership

### Documentation Structure

- `apps/docs/` is the user-facing documentation site, published to GitHub Pages. Its
  contributing section documents build, release, and signing.
- Translated docs pages in `apps/docs/i18n/<locale>/` mirror the English pages and are
  updated when an English page changes. Interface text comes from
  `apps/docs/scripts/generate-locales.mjs`, which reads the locale copy file and the
  package translations.
- WebGUI text lives in the package's translation classes, keyed by pfSense language
  identifiers.

### Ownership and Maintenance

- Nova-generated (refresh through Nova, never by hand): `AGENTS.md`, `CLAUDE.md`,
  `conventions/`, both `README.md` files, the `.env.sample` files, `.gitignore`,
  `.github/` workflows, issue templates, and `FUNDING.yml`, the package `CHANGELOG.md`
  (from `.changelog/` fragments), and the `COMMENT`, `WWW`, and `MAINTAINER` variables in
  `port/Makefile.template`. Their source is `nova.config.json`.
- Edited directly: everything under `port/` and the package `scripts/` and `tests/`,
  the documentation site content, `install.sh`, `update.php`, `VISION.md`, and
  `PROJECT_RULES.md`.
- When adding an approved field group or reload, update the documentation site's
  approved-fields reference and the package translations.
- When a pfSense release passes lab verification, update `TestedReleases.php` and the
  documentation site's compatibility page.

## Publishing and Deployment

### Release Process

- Signed releases need the `PFSENSE_RELEASE_SIGNING_KEY` secret (an unencrypted OpenSSH
  Ed25519 private key); without it, packages ship unsigned and without a public key.
- To rotate the signing key, add the new public key to `release-signing.pub`, publish one
  release while the old key is still the secret, then replace the secret.
- The full procedure is in `apps/docs/docs/contributing/build-and-release.mdx`.

### CI/CD Workflows

All workflows are Nova-generated from `workflows` in `nova.config.json`.

| Workflow file                                                         | Trigger                            | What it does                                                                                                                                                                                                |
|-----------------------------------------------------------------------|------------------------------------|-------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------|
| `.github/workflows/nova-publish-project.yml`                          | Release published, manual dispatch | Checks and builds the package and docs, deploys the docs to GitHub Pages, builds the package on a FreeBSD VM, signs it when the key is set, and attaches packages, checksums, and signatures to the release |
| `.github/workflows/nova-check-sponsor-gated-issues-sponsor-check.yml` | Issues, issue comments             | Gates support issues on sponsorship                                                                                                                                                                         |
| `.github/workflows/nova-lock-inactive-issues-lock-inactive.yml`       | Weekly schedule, manual dispatch   | Locks inactive issues                                                                                                                                                                                       |

### Environments

| Environment      | URL / Identifier                                                     | Purpose                                              |
|------------------|----------------------------------------------------------------------|------------------------------------------------------|
| Documentation    | https://mrjackyliang.github.io/pfsense-ipv6-prefix-updater/          | GitHub Pages documentation site                      |
| Package releases | https://github.com/mrjackyliang/pfsense-ipv6-prefix-updater/releases | Package downloads and self-update source             |
| pfSense lab      | Disposable pfSense install                                           | Install, upgrade, mutation, and removal verification |

## Additional Project Rules

<!--
Place genuinely repository-specific enforceable rules here under descriptive third-level headings.
Do not create additional second-level sections. Prefer a canonical section above whenever one fits,
move future intentions to VISION.md, and leave historical context to git and the changelog.
-->
