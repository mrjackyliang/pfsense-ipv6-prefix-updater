<?php

declare(strict_types=1);

namespace PfSense\Ipv6PrefixUpdater\Runtime;

use JsonException;
use RuntimeException;
use Throwable;

require_once(__DIR__ . '/FileLock.php');
require_once(__DIR__ . '/GitHubReleaseSource.php');
require_once(__DIR__ . '/PackagePaths.php');
require_once(__DIR__ . '/PfSenseAdapter.php');
require_once(__DIR__ . '/PlatformAdapter.php');
require_once(__DIR__ . '/ReleasePinUnavailableException.php');
require_once(__DIR__ . '/ReleaseSource.php');
require_once(__DIR__ . '/RestoreManager.php');
require_once(__DIR__ . '/Translator.php');

/**
 * Checks package releases and installs checksum-verified package updates.
 *
 * Scheduled checks, notices, and the About tab share this boundary so every
 * verification step remains independently testable. Releases come from a
 * ReleaseSource and pfSense calls go through the PlatformAdapter.
 *
 * @since 2.1.0
 */
final class UpdateManager
{
    /** Stable pfSense notice identifier for available releases. @since 2.1.0 */
    public const NOTICE_ID = 'ipv6-prefix-updater-update-available';

    /** Package name recorded in the FreeBSD package manifest. @since 2.1.0 */
    public const PACKAGE_NAME = 'pfSense-pkg-Ipv6PrefixUpdater';

    /** Package data directory containing the fallback version metadata. @since 2.1.0 */
    public const PACKAGE_DATA_DIRECTORY = '/usr/local/share/pfSense-pkg-Ipv6PrefixUpdater';

    /** Installed OpenSSH public keys trusted for release updates. @since 2.1.0 */
    public const SIGNING_KEYS_FILE = self::PACKAGE_DATA_DIRECTORY . '/release-signing.pub';

    /** Fixed OpenSSH tool used for release signature verification. @since 2.1.0 */
    public const SSH_KEYGEN_COMMAND = '/usr/bin/ssh-keygen';

    /** About page linked by the pfSense bell notice. @since 2.1.0 */
    public const ABOUT_PAGE = '/ipv6-prefix-updater-about.php';

    /** Oldest saved check the About tab shows without rechecking. @since 2.1.10 */
    public const RECHECK_MAX_AGE_SECONDS = 3600;

    /** Longest the About tab waits for its recheck before it shows the saved state. @since 2.1.10 */
    public const RECHECK_TIMEOUT_SECONDS = 10;

    /** Wait after a page-load recheck before the About tab tries again. @since 2.1.10 */
    public const RECHECK_RETRY_SECONDS = 900;

    /** Longest a scheduled check or Check Now waits for another check or install. @since 2.1.10 */
    public const RELEASE_LOCK_WAIT_SECONDS = 30;

    /** Time without progress after which a running status counts as a stopped install. @since 2.1.10 */
    public const STALE_RUNNING_STATUS_SECONDS = 2 * self::RELEASE_LOCK_WAIT_SECONDS;

    /** Age after which a temp file left by an interrupted write is removed. @since 2.1.10 */
    public const TEMPORARY_FILE_MAX_AGE_SECONDS = 3600;

    /** Longest one release lookup may take, kept under the About tab recheck limit. @since 2.1.10 */
    public const RELEASE_METADATA_TIMEOUT_SECONDS = GitHubReleaseSource::RELEASE_METADATA_TIMEOUT_SECONDS;

    /** Largest accepted package release asset in bytes. @since 2.1.0 */
    private const PACKAGE_DOWNLOAD_LIMIT = 64 * 1024 * 1024;

    /** Largest accepted checksum or signature release asset in bytes. @since 2.1.0 */
    private const AUXILIARY_DOWNLOAD_LIMIT = 64 * 1024;

    /** Fixed package executable used for metadata checks and installation. @since 2.1.0 */
    private const PKG_COMMAND = '/usr/local/sbin/pkg';

    /**
     * Platform adapter shared by the static update helpers.
     *
     * Notices, logging, and installed-package reads go through it. Null means not
     * created yet.
     *
     * @var PlatformAdapter|null
     *
     * @since 2.1.5
     * @private
     */
    private static ?PlatformAdapter $platform = null;

    /**
     * Creates an update coordinator with a production or test release source.
     *
     * The WebGUI never constructs endpoint overrides. Only the CLI reads the
     * documented test environment variables and passes them to the release source.
     *
     * @param string        $installedVersion - Installed package version.
     * @param ReleaseSource $releaseSource    - Where releases and their assets come from.
     * @param string        $updatesFile      - Persistent update metadata path.
     * @param string        $statusFile       - Background update status path.
     * @param string        $signingKeysFile  - Test-only release signing key path.
     * @param string        $sshKeygenCommand - Test-only OpenSSH executable path.
     *
     * @since 2.1.0
     */
    public function __construct(
        private readonly string $installedVersion,
        private readonly ReleaseSource $releaseSource = new GitHubReleaseSource(),
        private readonly string $updatesFile = PackagePaths::UPDATES_FILE,
        private readonly string $statusFile = PackagePaths::UPDATE_STATUS_FILE,
        private readonly string $signingKeysFile = self::SIGNING_KEYS_FILE,
        private readonly string $sshKeygenCommand = self::SSH_KEYGEN_COMMAND,
    ) {
    }

    /**
     * Confirms the pfSense APIs needed by update operations are available.
     *
     * The platform adapter loads fixed system includes for configuration, proxy,
     * notice, and logging functions without loading the interface APIs.
     *
     * @return void
     *
     * @throws RuntimeException When the runtime is not a supported pfSense host.
     *
     * @since 2.1.0
     */
    public static function assertEnvironment(): void
    {
        self::platform()->assertUpdateEnvironment();
    }

    /**
     * Checks the latest release, saves metadata, and synchronizes the notice.
     *
     * A failed request preserves the last valid release fields while recording a
     * localized error and attempt timestamp for the About tab.
     *
     * @param bool $remoteNotifications - Whether pfSense may notify remote channels.
     * @param bool $fileNotice          - Whether to file a new-version notice.
     * @param bool $markNotified        - Whether a check that files no notice records the release as seen.
     *
     * @return array
     *
     * @throws Throwable When GitHub or local state cannot be read or written.
     *
     * @since 2.1.3
     */
    public function check(bool $remoteNotifications, bool $fileNotice, bool $markNotified = true): array
    {
        $this->clearStatus();

        $state = self::readUpdatesState($this->updatesFile);
        $checkedAt = gmdate(DATE_ATOM);

        try {
            $release = $this->releaseSource->fetchLatestRelease();

            // GitHub publishes the release before its build attaches the package. A newer
            // release that can't be installed yet stays unseen until its files are there.
            if (
                self::isNewerVersion($this->installedVersion, $release['version'])
                && $this->releaseInstallable($release) === false
            ) {
                $state['checked_at'] = $checkedAt;
                $state['last_error'] = null;

                self::writeJsonAtomically($this->updatesFile, $state);

                return $state;
            }

            $state = [
                'checked_at' => $checkedAt,
                'latest_version' => $release['version'],
                'tag' => $release['tag'],
                'release_url' => $release['release_url'],
                'published_at' => $release['published_at'],
                'notified_version' => $state['notified_version'],
                'last_error' => null,
            ];
            $state = self::synchronizeNotice(
                $state,
                $this->installedVersion,
                $release['version'],
                $remoteNotifications,
                $fileNotice,
                $markNotified,
            );

            self::writeJsonAtomically($this->updatesFile, $state);

            return $state;
        } catch (Throwable $throwable) {
            $state['checked_at'] = $checkedAt;
            $state['last_error'] = $throwable->getMessage();

            self::writeJsonAtomically($this->updatesFile, $state);
            $this->logFailure($throwable);

            throw $throwable;
        }
    }

    /**
     * Applies the self-update's own asset and signature rules.
     *
     * A release is offered only once its package, checksum, and required
     * signature are attached, so Update never fails while a build is running.
     *
     * @param array $release - Parsed release.
     *
     * @return bool
     *
     * @since 2.1.4
     */
    public function releaseInstallable(array $release): bool
    {
        try {
            $assets = self::selectUpdateAssets($release, $this->releaseSource->assetUrlPrefix());
            $signingKeys = self::readSigningKeys($this->signingKeysFile);
        } catch (Throwable) {
            return false;
        }

        return count($signingKeys) === 0 || is_array($assets['signature']);
    }

    /**
     * Maps one update frequency to fixed cron fields.
     *
     * The random components are generated once and reused whenever an administrator
     * changes between daily, weekly, and monthly checks.
     *
     * @param string $frequency - Daily, weekly, monthly, or never.
     * @param array  $schedule  - Stable random schedule values.
     *
     * @return array{string, string, string, string, string}|null
     *
     * @since 2.1.0
     */
    public static function cronFields(string $frequency, array $schedule): ?array
    {
        $minute = (string) $schedule['minute'];
        $hour = (string) $schedule['hour'];

        return match ($frequency) {
            'daily' => [$minute, $hour, '*', '*', '*'],
            'weekly' => [$minute, $hour, '*', '*', (string) $schedule['weekday']],
            'monthly' => [$minute, $hour, (string) $schedule['monthday'], '*', '*'],
            'never' => null,
            default => [$minute, $hour, '*', '*', (string) $schedule['weekday']],
        };
    }

    /**
     * Returns the installed version using the About tab's two metadata sources.
     *
     * The pfSense installed-package record is authoritative, with the shipped
     * "info.xml" used while that record is unavailable during package lifecycle work.
     *
     * @return string|null
     *
     * @since 2.1.0
     */
    public static function installedVersion(): ?string
    {
        foreach (self::platform()->getInstalledPackages() as $installedPackage) {
            if (!is_array($installedPackage) || ($installedPackage['name'] ?? null) !== 'Ipv6PrefixUpdater') {
                continue;
            }

            $installedPackageVersion = $installedPackage['version'] ?? null;

            if (is_string($installedPackageVersion) && $installedPackageVersion !== '') {
                return $installedPackageVersion;
            }
        }

        return self::readInstalledPackageInfoVersion();
    }

    /**
     * Returns the installed release version for configuration-restore pinning.
     *
     * Shipped package metadata is preferred because a restored configuration may
     * describe an older backup while the package files on this firewall are newer.
     * The normal installed-package lookup remains the fallback for lifecycle edges.
     *
     * @return string|null
     *
     * @since 2.1.2
     */
    public static function installedReleaseVersion(): ?string
    {
        return self::readInstalledPackageInfoVersion() ?? self::installedVersion();
    }

    /**
     * Resolves a checksum-verified pin for the currently installed release.
     *
     * Configuration-restore recovery needs the installed version rather than the
     * latest release. GitHub's API digest is preferred, with the same release's
     * checksum asset used as the fallback shared by self-update verification.
     *
     * @return array{version: string, url: string, sha256: string}
     *
     * @throws ReleasePinUnavailableException When the installed release has no pin.
     * @throws Throwable                      When lookup fails transiently.
     *
     * @since 2.1.2
     */
    public function resolveRestoreHealPin(): array
    {
        $normalizedInstalledVersion = self::normalizeVersion($this->installedVersion);

        if (
            preg_match(
                '/^[0-9]+(?:\.[0-9]+){1,3}(?:[-+][0-9A-Za-z.-]+)?$/',
                $normalizedInstalledVersion,
            ) !== 1
        ) {
            throw new ReleasePinUnavailableException(
                'The installed version is not a published release version.',
            );
        }

        $release = $this->releaseSource->fetchRelease($normalizedInstalledVersion);

        if ($release['version'] !== $normalizedInstalledVersion) {
            throw new ReleasePinUnavailableException(
                'The installed version does not match the published release.',
            );
        }

        $assets = self::selectUpdateAssets($release, $this->releaseSource->assetUrlPrefix());
        $expectedDigest = $assets['digest'];
        $temporaryDirectory = null;

        try {
            if (is_array($assets['checksum'])) {
                $temporaryDirectory = $this->createTemporaryDirectory();
                $checksumPath = $temporaryDirectory . '/' . $assets['checksum']['name'];

                $this->releaseSource->downloadAsset(
                    $assets['checksum']['url'],
                    $checksumPath,
                    self::AUXILIARY_DOWNLOAD_LIMIT,
                    true,
                );

                $checksumContents = @file_get_contents($checksumPath);

                if (!is_string($checksumContents)) {
                    throw new RuntimeException(Translator::translate('update_download_failed'));
                }

                $expectedDigest = self::checksumDigest($checksumContents);
            }
        } finally {
            if (is_string($temporaryDirectory)) {
                $this->removeTemporaryDirectory($temporaryDirectory);
            }
        }

        if (
            !is_string($expectedDigest)
            || preg_match('/^sha256:([a-fA-F0-9]{64})$/', $expectedDigest, $digestMatches) !== 1
        ) {
            throw new ReleasePinUnavailableException(
                'The installed release has no usable SHA-256 checksum.',
            );
        }

        return [
            'version' => $normalizedInstalledVersion,
            'url' => $assets['package']['url'],
            'sha256' => strtolower($digestMatches[1]),
        ];
    }

    /**
     * Validates a release asset URL against the configured repository prefix.
     *
     * Tests may pass a VM endpoint prefix, while production accepts only the release
     * source's fixed repository download path.
     *
     * @param string $url            - Asset URL.
     * @param string $downloadPrefix - Allowed prefix.
     *
     * @return bool
     *
     * @since 2.1.0
     */
    public static function isAllowedAssetUrl(string $url, string $downloadPrefix = GitHubReleaseSource::DOWNLOAD_PREFIX): bool
    {
        return $downloadPrefix !== '' && str_starts_with($url, $downloadPrefix);
    }

    /**
     * Compares installed and remote versions after removing one leading "v".
     *
     * GitHub tags use a leading letter while the package manifest stores the semantic
     * version alone, so both inputs are normalized before comparison.
     *
     * @param string $installedVersion - Installed version.
     * @param string $latestVersion    - Latest release version or tag.
     *
     * @return bool
     *
     * @since 2.1.0
     */
    public static function isNewerVersion(string $installedVersion, string $latestVersion): bool
    {
        $normalizedInstalledVersion = self::normalizeVersion($installedVersion);
        $normalizedLatestVersion = self::normalizeVersion($latestVersion);

        return version_compare($normalizedLatestVersion, $normalizedInstalledVersion, '>');
    }

    /**
     * Decides whether the saved check time is too old to offer a release.
     *
     * A missing, unreadable, or future time counts as stale, so a clock
     * correction cannot keep an old release on the About tab.
     *
     * @param string|null $checkedAt - Saved check time.
     * @param int         $now       - Current Unix timestamp.
     *
     * @return bool
     *
     * @since 2.1.10
     */
    public static function isCheckStale(?string $checkedAt, int $now): bool
    {
        return self::isOlderThan($checkedAt, $now, self::RECHECK_MAX_AGE_SECONDS);
    }

    /**
     * Decides whether the browser says the request came from this page or the user.
     *
     * The page-load recheck changes saved state on a GET, so a link or image on
     * another site must not start it. A browser that sends no Sec-Fetch-Site
     * header gets no page-load recheck; Check Now and the scheduled check still
     * work there.
     *
     * @param string|null $fetchSite - Sec-Fetch-Site request header.
     *
     * @return bool
     *
     * @since 2.1.10
     */
    public static function isTrustedFetchSite(?string $fetchSite): bool
    {
        return $fetchSite === 'same-origin' || $fetchSite === 'none';
    }

    /**
     * Decides whether opening the About tab rechecks GitHub first.
     *
     * Only a plain page load opened from this page or by the user rechecks,
     * and only when the saved check is stale, update checks are on, no recent
     * self-update result would be cleared, and the last page-load attempt is
     * older than the retry wait.
     *
     * @param bool        $updatesAvailable - Whether this package has GitHub update checks.
     * @param string      $requestMethod    - HTTP request method.
     * @param string|null $fetchSite        - Sec-Fetch-Site request header.
     * @param string|null $actionError      - Error from an update action on this request.
     * @param array|null  $status           - Saved self-update status.
     * @param string      $checkFrequency   - Configured update check frequency.
     * @param string|null $checkedAt        - Saved check time.
     * @param string|null $lastAttemptAt    - Start time of the last page-load recheck.
     * @param int         $now              - Current Unix timestamp.
     *
     * @return bool
     *
     * @since 2.1.10
     */
    public static function shouldRecheckOnLoad(
        bool $updatesAvailable,
        string $requestMethod,
        ?string $fetchSite,
        ?string $actionError,
        ?array $status,
        string $checkFrequency,
        ?string $checkedAt,
        ?string $lastAttemptAt,
        int $now,
    ): bool {
        return $updatesAvailable
            && $requestMethod === 'GET'
            && self::isTrustedFetchSite($fetchSite)
            && $actionError === null
            && self::statusAllowsRecheck($status, $now)
            && $checkFrequency !== 'never'
            && self::isCheckStale($checkedAt, $now)
            && self::isOlderThan($lastAttemptAt, $now, self::RECHECK_RETRY_SECONDS);
    }

    /**
     * Returns how long an update check waits for the release lock.
     *
     * A page-load check gives up at once, so the About tab never waits behind
     * another check or install.
     *
     * @param bool $pageLoad - Whether the About tab started the check when it opened.
     *
     * @return int
     *
     * @since 2.1.10
     */
    public static function releaseLockWaitSeconds(bool $pageLoad): int
    {
        return $pageLoad ? 0 : self::RELEASE_LOCK_WAIT_SECONDS;
    }

    /**
     * Checks without waiting whether any check or install holds the release lock.
     *
     * A live install that is slow or waiting for the prefix update still holds
     * the lock, so the About tab and its status poll use this to tell it apart
     * from an install that stopped. A lock that cannot be opened counts as
     * held, so a live install is never shown as stopped.
     *
     * @param string $path - Release lock path.
     *
     * @return bool
     *
     * @since 2.1.10
     */
    public static function isReleaseLockFree(string $path = PackagePaths::RELEASE_LOCK_FILE): bool
    {
        $releaseLockProbe = new FileLock($path);

        try {
            $releaseLockFree = $releaseLockProbe->acquire(0);
        } catch (Throwable) {
            $releaseLockFree = false;
        }

        $releaseLockProbe->release();

        return $releaseLockFree;
    }

    /**
     * Saves the start time of a page-load recheck before it runs.
     *
     * The time is saved whatever the check's result, so a check that fails or
     * is stopped still makes the next page loads wait.
     *
     * @param int    $now  - Current Unix timestamp.
     * @param string $path - Attempt file path.
     *
     * @return void
     *
     * @throws RuntimeException When the attempt file cannot be written.
     *
     * @since 2.1.10
     */
    public static function recordRecheckAttempt(int $now, string $path = PackagePaths::RECHECK_ATTEMPT_FILE): void
    {
        self::writeJsonAtomically($path, [
            'attempted_at' => gmdate(DATE_ATOM, $now),
        ]);
    }

    /**
     * Reads the start time of the last page-load recheck.
     *
     * A missing or unreadable file counts as no attempt.
     *
     * @param string $path - Attempt file path.
     *
     * @return string|null
     *
     * @since 2.1.10
     */
    public static function readRecheckAttempt(string $path = PackagePaths::RECHECK_ATTEMPT_FILE): ?string
    {
        if (is_readable($path) === false) {
            return null;
        }

        try {
            $attempt = self::readJsonObject($path, Translator::translate('update_state_unreadable'));
        } catch (RuntimeException) {
            return null;
        }

        $attemptedAt = $attempt['attempted_at'] ?? null;

        return is_string($attemptedAt) && $attemptedAt !== '' ? $attemptedAt : null;
    }

    /**
     * Reads the About tab state again after its page-load recheck.
     *
     * The check may remove or settle the self-update status even when it then
     * fails, so the status is always read again. Only a successful check
     * replaces the state.
     *
     * @param int         $returnCode       - Exit code of the recheck command.
     * @param array       $previousState    - Update-check state read before the recheck.
     * @param string      $updatesFile      - Updates file path.
     * @param string      $statusFile       - Status file path.
     * @param string|null $installedVersion - Installed version, or null to read it from pfSense.
     *
     * @return array{state: array, status: array|null}
     *
     * @since 2.1.10
     */
    public static function readStateAfterRecheck(
        int $returnCode,
        array $previousState,
        string $updatesFile = PackagePaths::UPDATES_FILE,
        string $statusFile = PackagePaths::UPDATE_STATUS_FILE,
        ?string $installedVersion = null,
    ): array {
        $state = $previousState;

        if ($returnCode === 0) {
            try {
                $state = self::readUpdatesState($updatesFile);
            } catch (Throwable) {
                // The state read before the recheck stays on the page.
            }
        }

        try {
            $status = self::readStatusState($statusFile, $installedVersion);
        } catch (Throwable) {
            $status = null;
        }

        return [
            'state' => $state,
            'status' => $status,
        ];
    }

    /**
     * Decides which update buttons the About tab shows.
     *
     * A running status shows Check Now only when it saved no progress for a
     * while and no install holds the release lock, because then the install
     * stopped partway and that check settles it, even when update checks are
     * set to Never. A live install that is slow or waiting for the prefix update
     * still holds the lock, so it shows neither button. Update to stays hidden
     * for every running status, so a second job cannot overwrite the status of
     * an install that is still running.
     *
     * @param array|null $status          - Saved self-update status.
     * @param bool       $updateAvailable - Whether a newer release is offered.
     * @param bool       $releaseLockFree - Whether no check or install holds the release lock.
     * @param int        $now             - Current Unix timestamp.
     *
     * @return array{updateTo: bool, checkNow: bool}
     *
     * @since 2.1.10
     */
    public static function updateActions(?array $status, bool $updateAvailable, bool $releaseLockFree, int $now): array
    {
        $statusState = is_array($status) ? ($status['state'] ?? null) : null;

        if ($statusState === 'running') {
            return [
                'updateTo' => false,
                'checkNow' => self::isStoppedInstall($status, $releaseLockFree, $now),
            ];
        }

        $updateTo = $updateAvailable && $statusState !== 'succeeded';

        return [
            'updateTo' => $updateTo,
            'checkNow' => $updateTo === false,
        ];
    }

    /**
     * Returns the self-update status that the About tab shows.
     *
     * A running status left by a stopped install stays saved until a check
     * settles it, so without this the page would show a spinner and poll
     * forever. It uses the same test as Check Now, so a live install that holds
     * the release lock still shows its progress.
     *
     * @param array|null $status          - Saved self-update status.
     * @param bool       $releaseLockFree - Whether no check or install holds the release lock.
     * @param int        $now             - Current Unix timestamp.
     *
     * @return array|null
     *
     * @since 2.1.10
     */
    public static function statusForDisplay(?array $status, bool $releaseLockFree, int $now): ?array
    {
        if (self::isStoppedInstall($status, $releaseLockFree, $now) === false) {
            return $status;
        }

        return [
            'state' => 'failed',
            'message' => Translator::translate('update_status_stopped'),
        ] + $status;
    }

    /**
     * Decides whether a running status saved no progress for twice the lock wait.
     *
     * A real install holds the release lock for its whole run. Only a job that
     * was just queued and is still waiting for that lock can be running
     * without it, so a running status that saved no progress for twice the
     * lock wait counts as stopped.
     *
     * @param array $status - Saved self-update status.
     * @param int   $now    - Current Unix timestamp.
     *
     * @return bool
     *
     * @since 2.1.10
     */
    public static function isStaleRunningStatus(array $status, int $now): bool
    {
        $statusUpdatedAt = $status['updated_at'] ?? $status['started_at'] ?? null;

        return self::isOlderThan(
            is_string($statusUpdatedAt) ? $statusUpdatedAt : null,
            $now,
            self::STALE_RUNNING_STATUS_SECONDS,
        );
    }

    /**
     * Writes a queued state before the WebGUI starts the detached process.
     *
     * This closes the small launch race so the About tab begins polling immediately,
     * even before the background CLI has loaded its runtime classes.
     *
     * @param string|null $version - Version expected from the last check.
     * @param string      $path    - Status file path.
     *
     * @return void
     *
     * @since 2.1.0
     */
    public static function queueSelfUpdate(
        ?string $version,
        string $path = PackagePaths::UPDATE_STATUS_FILE,
    ): void {
        $timestamp = gmdate(DATE_ATOM);

        self::writeJsonAtomically($path, [
            'state' => 'running',
            'message' => Translator::translate('update_status_queued'),
            'version' => $version,
            'started_at' => $timestamp,
            'updated_at' => $timestamp,
            'finished_at' => null,
        ]);
    }

    /**
     * Replaces a queued state when the detached CLI cannot begin the update.
     *
     * Environment and lock failures happen before selfUpdate() can write its normal
     * progress states, so the WebGUI needs this terminal state to stop polling.
     *
     * @param string $message - Localized full-sentence failure.
     * @param string $path    - Status file path.
     *
     * @return void
     *
     * @since 2.1.0
     */
    public static function failQueuedSelfUpdate(
        string $message,
        string $path = PackagePaths::UPDATE_STATUS_FILE,
    ): void {
        $timestamp = gmdate(DATE_ATOM);
        $queuedState = null;

        try {
            $queuedState = self::readStatusState($path);
        } catch (Throwable) {
            // A fresh failure state safely replaces malformed queued state.
        }

        self::writeJsonAtomically($path, [
            'state' => 'failed',
            'message' => $message,
            'version' => is_array($queuedState) ? ($queuedState['version'] ?? null) : null,
            'started_at' => is_array($queuedState)
                ? ($queuedState['started_at'] ?? $timestamp)
                : $timestamp,
            'updated_at' => $timestamp,
            'finished_at' => $timestamp,
        ]);
    }

    /**
     * Marks a queued self-update as waiting for the running prefix task.
     *
     * The About tab keeps polling the same running job while the CLI waits for the
     * package lock, preserving the queued version and original start timestamp.
     *
     * @param string $path - Status file path.
     *
     * @return void
     *
     * @since 2.1.3
     */
    public static function markQueuedSelfUpdateWaiting(
        string $path = PackagePaths::UPDATE_STATUS_FILE,
    ): void {
        $timestamp = gmdate(DATE_ATOM);
        $queuedState = null;

        try {
            $queuedState = self::readStatusState($path);
        } catch (Throwable) {
            // A fresh running state safely replaces malformed queued state.
        }

        self::writeJsonAtomically($path, [
            'state' => 'running',
            'message' => Translator::translate('update_waiting_for_task'),
            'version' => is_array($queuedState) ? ($queuedState['version'] ?? null) : null,
            'started_at' => is_array($queuedState)
                ? ($queuedState['started_at'] ?? $timestamp)
                : $timestamp,
            'updated_at' => $timestamp,
            'finished_at' => null,
        ]);
    }

    /**
     * Reads background update status for the About tab and polling request.
     *
     * A running install whose version pfSense now reports as installed is
     * settled as succeeded, because pkg add -f can replace the package before
     * the detached update writes its own final state.
     *
     * @param string      $path             - Status file path.
     * @param string|null $installedVersion - Installed version, or null to read it from pfSense.
     *
     * @return array|null
     *
     * @throws RuntimeException When the status file is malformed.
     *
     * @since 2.1.0
     */
    public static function readStatusState(
        string $path = PackagePaths::UPDATE_STATUS_FILE,
        ?string $installedVersion = null,
    ): ?array {
        if (is_readable($path) === false) {
            return null;
        }

        $status = self::readJsonObject($path, Translator::translate('update_status_unreadable'));

        return self::settleInstalledSelfUpdate($status, $path, $installedVersion);
    }

    /**
     * Reads normalized release-check state for CLI and WebGUI callers.
     *
     * @param string $path - Updates file path.
     *
     * @return array
     *
     * @throws RuntimeException When the updates file is malformed.
     *
     * @since 2.1.0
     */
    public static function readUpdatesState(string $path = PackagePaths::UPDATES_FILE): array
    {
        $state = [
            'checked_at' => null,
            'latest_version' => null,
            'tag' => null,
            'release_url' => null,
            'published_at' => null,
            'notified_version' => null,
            'last_error' => null,
        ];

        if (is_readable($path) === false) {
            return $state;
        }

        $storedState = self::readJsonObject($path, Translator::translate('update_state_unreadable'));

        foreach (array_keys($state) as $key) {
            $storedValue = $storedState[$key] ?? null;
            $state[$key] = is_string($storedValue) && $storedValue !== '' ? $storedValue : null;
        }

        return $state;
    }

    /**
     * Reads the installed OpenSSH Ed25519 release signing keys.
     *
     * A missing or comment-only file keeps unsigned updates compatible. Any
     * malformed content in an existing file fails closed before an asset download.
     *
     * @param string $path - Release signing key file path.
     *
     * @return list<string>
     *
     * @throws RuntimeException When an existing key file is unreadable or malformed.
     *
     * @since 2.1.0
     */
    public static function readSigningKeys(string $path): array
    {
        if (file_exists($path) === false) {
            return [];
        }

        if (is_readable($path) === false) {
            throw new RuntimeException(Translator::translate('update_signing_keys_invalid'));
        }

        $contents = @file_get_contents($path);

        if (!is_string($contents)) {
            throw new RuntimeException(Translator::translate('update_signing_keys_invalid'));
        }

        $keys = [];

        foreach (explode("\n", $contents) as $line) {
            $line = trim(str_replace("\r", '', $line));

            if ($line === '' || str_starts_with($line, '#')) {
                continue;
            }

            if (
                preg_match(
                    '/^ssh-ed25519\s+(AAAAC3NzaC1lZDI1NTE5AAAAI[A-Za-z0-9+\/]{43})(?:\s.*)?$/',
                    $line,
                    $matches,
                ) !== 1
            ) {
                throw new RuntimeException(Translator::translate('update_signing_keys_invalid'));
            }

            $key = $matches[1];
            $decodedKey = base64_decode($key, true);

            if (!is_string($decodedKey) || strlen($decodedKey) !== 51) {
                throw new RuntimeException(Translator::translate('update_signing_keys_invalid'));
            }

            $keys[] = $key;
        }

        return $keys;
    }

    /**
     * Builds the OpenSSH allowed-signers file for trusted release keys.
     *
     * Every key is restricted to the package identity and signature namespace so
     * signatures created for another product or purpose cannot authorize an update.
     *
     * @param list<string> $keys - Base64 Ed25519 public key data.
     *
     * @return string
     *
     * @since 2.1.0
     */
    public static function allowedSignersContent(array $keys): string
    {
        $content = '';

        foreach ($keys as $key) {
            $content .= self::PACKAGE_NAME
                . ' namespaces="'
                . self::PACKAGE_NAME
                . '" ssh-ed25519 '
                . $key
                . "\n";
        }

        return $content;
    }

    /**
     * Selects the versioned package, signature, and trusted SHA-256 source.
     *
     * GitHub's API digest is preferred. A same-release checksum asset is required as
     * the fallback, and every selected URL must remain under the configured prefix.
     *
     * @param array  $release        - Parsed release.
     * @param string $downloadPrefix - Allowed asset URL prefix.
     *
     * @return array{package: array, digest: string|null, checksum: array|null, signature: array|null}
     *
     * @throws ReleasePinUnavailableException When no usable SHA-256 source exists.
     * @throws RuntimeException               When required package data is invalid.
     *
     * @since 2.1.0
     */
    public static function selectUpdateAssets(
        array $release,
        string $downloadPrefix = GitHubReleaseSource::DOWNLOAD_PREFIX,
    ): array {
        $version = (string) ($release['version'] ?? '');
        $packageAssetName = self::PACKAGE_NAME . '-' . $version . '.pkg';
        $checksumAssetName = $packageAssetName . '.sha256';
        $signatureAssetName = $packageAssetName . '.sig';
        $packageAsset = null;
        $checksumAsset = null;
        $signatureAsset = null;

        foreach ((is_array($release['assets'] ?? null) ? $release['assets'] : []) as $asset) {
            if (!is_array($asset)) {
                continue;
            }

            $assetName = $asset['name'] ?? null;

            if ($assetName === $packageAssetName) {
                $packageAsset = $asset;
            } elseif ($assetName === $checksumAssetName) {
                $checksumAsset = $asset;
            } elseif ($assetName === $signatureAssetName) {
                $signatureAsset = $asset;
            }
        }

        if (!is_array($packageAsset)) {
            throw new RuntimeException(Translator::translate('update_package_asset_missing', [$packageAssetName]));
        }

        $packageAssetUrl = $packageAsset['url'] ?? null;

        if (
            !is_string($packageAssetUrl)
            || self::isAllowedAssetUrl($packageAssetUrl, $downloadPrefix) === false
        ) {
            throw new RuntimeException(Translator::translate('update_asset_url_invalid'));
        }

        if (is_array($signatureAsset)) {
            $signatureAssetUrl = $signatureAsset['url'] ?? null;

            if (
                !is_string($signatureAssetUrl)
                || self::isAllowedAssetUrl($signatureAssetUrl, $downloadPrefix) === false
            ) {
                throw new RuntimeException(Translator::translate('update_asset_url_invalid'));
            }
        }

        $packageDigest = $packageAsset['digest'] ?? null;

        if (is_string($packageDigest) && preg_match('/^sha256:[a-fA-F0-9]{64}$/', $packageDigest) === 1) {
            return [
                'package' => $packageAsset,
                'digest' => $packageDigest,
                'checksum' => null,
                'signature' => $signatureAsset,
            ];
        }

        if (!is_array($checksumAsset)) {
            throw new ReleasePinUnavailableException(
                Translator::translate('update_checksum_missing', [$checksumAssetName]),
            );
        }

        $checksumAssetUrl = $checksumAsset['url'] ?? null;

        if (
            !is_string($checksumAssetUrl)
            || self::isAllowedAssetUrl($checksumAssetUrl, $downloadPrefix) === false
        ) {
            throw new ReleasePinUnavailableException(Translator::translate('update_asset_url_invalid'));
        }

        return [
            'package' => $packageAsset,
            'digest' => null,
            'checksum' => $checksumAsset,
            'signature' => $signatureAsset,
        ];
    }

    /**
     * Verifies one downloaded package against its detached OpenSSH signature.
     *
     * Tests inject a private stub executable, while production always uses the
     * fixed system ssh-keygen path and package identity for both signer and namespace.
     *
     * @param string       $packagePath   - Downloaded package path.
     * @param string       $signaturePath - Downloaded detached signature path.
     * @param list<string> $keys          - Trusted base64 Ed25519 key data.
     * @param string       $directory     - Private directory for allowed signers.
     *
     * @return void
     *
     * @throws RuntimeException When the tool is unavailable or verification fails.
     *
     * @since 2.1.0
     */
    public function verifyReleaseSignature(
        string $packagePath,
        string $signaturePath,
        array $keys,
        string $directory,
    ): void {
        if (
            is_file($this->sshKeygenCommand) === false
            || is_executable($this->sshKeygenCommand) === false
        ) {
            throw new RuntimeException(Translator::translate('update_signature_tool_unavailable'));
        }

        $allowedSignersPath = $directory . '/allowed_signers';
        $allowedSignersContent = self::allowedSignersContent($keys);
        $allowedSignersBytes = @file_put_contents(
            $allowedSignersPath,
            $allowedSignersContent,
            LOCK_EX,
        );

        if (
            $allowedSignersBytes !== strlen($allowedSignersContent)
            || @chmod($allowedSignersPath, 0600) === false
        ) {
            throw new RuntimeException(Translator::translate('update_process_failed'));
        }

        $verificationResult = $this->runCommand([
            $this->sshKeygenCommand,
            '-Y',
            'verify',
            '-f',
            $allowedSignersPath,
            '-I',
            self::PACKAGE_NAME,
            '-n',
            self::PACKAGE_NAME,
            '-s',
            $signaturePath,
        ], $packagePath);

        if ($verificationResult['exit_code'] !== 0) {
            throw new RuntimeException(Translator::translate('update_signature_invalid'));
        }
    }

    /**
     * Installs the latest release after checksum, signature, and metadata checks pass.
     *
     * The caller owns the package FileLock. This method records progress, invokes
     * "pkg add -f" only after verification, and cleans its private directory.
     *
     * @param bool $remoteNotifications - Whether later notices may reach remote channels.
     *
     * @return array
     *
     * @throws Throwable When any download, verification, metadata, or install step fails.
     *
     * @since 2.1.0
     */
    public function selfUpdate(bool $remoteNotifications): array
    {
        $temporaryDirectory = null;
        $startedAt = gmdate(DATE_ATOM);

        $this->writeStatus(
            'running',
            Translator::translate('update_status_checking'),
            null,
            $startedAt,
            null,
        );

        try {
            $signingKeys = self::readSigningKeys($this->signingKeysFile);
            $release = $this->releaseSource->fetchLatestRelease();
            $version = $release['version'];

            if (self::isNewerVersion($this->installedVersion, $version) === false) {
                $state = $this->saveReleaseState($release, $version, $remoteNotifications);

                $this->writeStatus(
                    'succeeded',
                    Translator::translate('update_status_current', [$version]),
                    $version,
                    $startedAt,
                    gmdate(DATE_ATOM),
                );

                return $state;
            }

            $assets = self::selectUpdateAssets($release, $this->releaseSource->assetUrlPrefix());

            if (count($signingKeys) > 0 && !is_array($assets['signature'])) {
                $signatureAssetName = $assets['package']['name'] . '.sig';

                throw new RuntimeException(Translator::translate(
                    'update_signature_missing',
                    [$signatureAssetName],
                ));
            }

            $temporaryDirectory = $this->createTemporaryDirectory();
            $packagePath = $temporaryDirectory . '/' . $assets['package']['name'];

            $this->writeStatus(
                'running',
                Translator::translate('update_status_downloading', [$version]),
                $version,
                $startedAt,
                null,
            );

            $this->releaseSource->downloadAsset(
                $assets['package']['url'],
                $packagePath,
                self::PACKAGE_DOWNLOAD_LIMIT,
            );

            $expectedDigest = $assets['digest'];

            if (is_array($assets['checksum'])) {
                $checksumPath = $temporaryDirectory . '/' . $assets['checksum']['name'];

                $this->releaseSource->downloadAsset(
                    $assets['checksum']['url'],
                    $checksumPath,
                    self::AUXILIARY_DOWNLOAD_LIMIT,
                );

                $checksumContents = @file_get_contents($checksumPath);
                $expectedDigest = is_string($checksumContents)
                    ? self::checksumDigest($checksumContents)
                    : null;
            }

            $this->writeStatus(
                'running',
                Translator::translate('update_status_verifying', [$version]),
                $version,
                $startedAt,
                null,
            );

            if (
                !is_string($expectedDigest)
                || self::verifyDigest($packagePath, $expectedDigest) === false
            ) {
                throw new RuntimeException(Translator::translate('update_digest_mismatch'));
            }

            if (count($signingKeys) > 0 && is_array($assets['signature'])) {
                $signaturePath = $temporaryDirectory . '/' . $assets['signature']['name'];

                $this->releaseSource->downloadAsset(
                    $assets['signature']['url'],
                    $signaturePath,
                    self::AUXILIARY_DOWNLOAD_LIMIT,
                );

                $this->verifyReleaseSignature(
                    $packagePath,
                    $signaturePath,
                    $signingKeys,
                    $temporaryDirectory,
                );
            }

            $this->verifyPackageMetadata($packagePath, $version);

            $this->writeStatus(
                'running',
                Translator::translate('update_status_installing', [$version]),
                $version,
                $startedAt,
                null,
            );

            $installResult = $this->runCommand([
                self::PKG_COMMAND,
                'add',
                '-f',
                $packagePath,
            ]);

            if ($installResult['exit_code'] !== 0) {
                throw new RuntimeException(Translator::translate('update_install_failed', [$installResult['exit_code']]));
            }

            try {
                RestoreManager::storeVerifiedPackage($packagePath, $version);
            } catch (Throwable $cacheThrowable) {
                $this->logFailure($cacheThrowable);
            }

            $state = $this->saveReleaseState($release, $version, $remoteNotifications);

            $this->writeStatus(
                'succeeded',
                Translator::translate('update_status_succeeded', [$version]),
                $version,
                $startedAt,
                gmdate(DATE_ATOM),
            );

            return $state;
        } catch (Throwable $throwable) {
            $this->writeStatus(
                'failed',
                $throwable->getMessage(),
                isset($version) && is_string($version) ? $version : null,
                $startedAt,
                gmdate(DATE_ATOM),
            );
            $this->logFailure($throwable);

            throw $throwable;
        } finally {
            if (is_string($temporaryDirectory)) {
                $this->removeTemporaryDirectory($temporaryDirectory);
            }
        }
    }

    /**
     * Returns a complete stable randomized cron schedule.
     *
     * Existing valid values win without invoking the random source. Tests inject a
     * deterministic callback; production uses cryptographically secure random_int().
     *
     * @param array         $storedSchedule - Previously stored schedule.
     * @param callable|null $randomInteger  - Optional integer generator.
     *
     * @return array{minute: int, hour: int, weekday: int, monthday: int}
     *
     * @since 2.1.0
     */
    public static function stableCronSchedule(array $storedSchedule, ?callable $randomInteger = null): array
    {
        $ranges = [
            'minute' => [0, 59],
            'hour' => [0, 23],
            'weekday' => [0, 6],
            'monthday' => [1, 28],
        ];
        $schedule = [];
        $randomInteger ??= static fn (int $minimum, int $maximum): int => random_int($minimum, $maximum);

        foreach ($ranges as $key => $range) {
            $storedValue = $storedSchedule[$key] ?? null;
            $minimum = $range[0];
            $maximum = $range[1];

            if (
                (is_int($storedValue) || (is_string($storedValue) && ctype_digit($storedValue)))
                && (int) $storedValue >= $minimum
                && (int) $storedValue <= $maximum
            ) {
                $schedule[$key] = (int) $storedValue;
                continue;
            }

            $schedule[$key] = $randomInteger($minimum, $maximum);
        }

        return $schedule;
    }

    /**
     * Creates or closes the single update notice and records de-duplication state.
     *
     * A release can create only one bell notice. Remote notification delivery follows
     * the explicit checkbox by inverting it for pfSense's local_only argument. A
     * page-load check records nothing, so the scheduled check still announces it.
     *
     * @param array  $state               - Update state.
     * @param string $installedVersion    - Installed version.
     * @param string $latestVersion       - Latest version.
     * @param bool   $remoteNotifications - Whether remote delivery is enabled.
     * @param bool   $fileNotice          - Whether to file a new-version notice.
     * @param bool   $markNotified        - Whether a check that files no notice records the release as seen.
     *
     * @return array
     *
     * @since 2.1.3
     */
    public static function synchronizeNotice(
        array $state,
        string $installedVersion,
        string $latestVersion,
        bool $remoteNotifications,
        bool $fileNotice,
        bool $markNotified = true,
    ): array {
        if (self::isNewerVersion($installedVersion, $latestVersion) === false) {
            self::platform()->closeNotice(self::NOTICE_ID);

            return $state;
        }

        if ($fileNotice === false) {
            if ($markNotified) {
                $state['notified_version'] = $latestVersion;
            }

            return $state;
        }

        if (($state['notified_version'] ?? null) === $latestVersion) {
            return $state;
        }

        $message = Translator::translate('update_available_notice', [
            Translator::translate('brand'),
            $latestVersion,
        ]);

        self::platform()->fileNotice(
            self::NOTICE_ID,
            $message,
            Translator::translate('brand'),
            self::ABOUT_PAGE,
            1,
            $remoteNotifications === false,
        );

        $state['notified_version'] = $latestVersion;

        return $state;
    }

    /**
     * Converts one checksum-file value into GitHub's digest format.
     *
     * Release checksum assets contain only the hexadecimal hash. Whitespace around
     * that value is accepted, while filenames and other formats fail closed.
     *
     * @param string $checksum - Downloaded checksum-file contents.
     *
     * @return string|null
     *
     * @since 2.1.0
     */
    public static function checksumDigest(string $checksum): ?string
    {
        $normalizedChecksum = trim($checksum);

        if (preg_match('/^[a-fA-F0-9]{64}$/', $normalizedChecksum) !== 1) {
            return null;
        }

        return 'sha256:' . strtolower($normalizedChecksum);
    }

    /**
     * Checks a package file against an expected SHA-256 digest.
     *
     * @param string $packagePath - Downloaded package path.
     * @param string $digest      - Expected digest with sha256 prefix.
     *
     * @return bool
     *
     * @since 2.1.0
     */
    public static function verifyDigest(string $packagePath, string $digest): bool
    {
        if (preg_match('/^sha256:([a-fA-F0-9]{64})$/', $digest, $matches) !== 1) {
            return false;
        }

        $actualDigest = hash_file('sha256', $packagePath);

        return is_string($actualDigest) && hash_equals(strtolower($matches[1]), strtolower($actualDigest));
    }

    /**
     * Clears the background status before a standalone check.
     *
     * The caller holds the release lock, which a real install keeps for its
     * whole run. A running status for the version pfSense now reports counts as
     * succeeded and is removed. Another running status that saved progress
     * recently stays, because its job may be queued and waiting for that lock.
     * An older running status was left by a stopped install, so it is saved as
     * failed. Every other status, including an unreadable file, is removed.
     *
     * @return void
     *
     * @throws RuntimeException When a stopped install's status cannot be saved.
     *
     * @since 2.1.0
     * @private
     */
    private function clearStatus(): void
    {
        if (file_exists($this->statusFile) === false) {
            return;
        }

        try {
            $status = self::readJsonObject($this->statusFile, Translator::translate('update_status_unreadable'));
        } catch (RuntimeException) {
            @unlink($this->statusFile);

            return;
        }

        // An install can finish before its process writes the final status, so a
        // running status for the installed version settles as succeeded first.
        $status = self::settleInstalledSelfUpdate($status, $this->statusFile, $this->installedVersion);

        if (($status['state'] ?? null) !== 'running') {
            @unlink($this->statusFile);

            return;
        }

        $now = time();

        if (self::isStaleRunningStatus($status, $now) === false) {
            return;
        }

        $statusVersion = $status['version'] ?? null;
        $statusStartedAt = $status['started_at'] ?? null;
        $finishedAt = gmdate(DATE_ATOM, $now);

        $this->writeStatus(
            'failed',
            Translator::translate('update_status_stopped'),
            is_string($statusVersion) ? $statusVersion : null,
            is_string($statusStartedAt) ? $statusStartedAt : $finishedAt,
            $finishedAt,
        );
    }

    /**
     * Creates a private temporary directory for release assets.
     *
     * @return string
     *
     * @throws RuntimeException When a private directory cannot be created.
     *
     * @since 2.1.0
     * @private
     */
    private function createTemporaryDirectory(): string
    {
        try {
            $suffix = bin2hex(random_bytes(16));
        } catch (Throwable $throwable) {
            throw new RuntimeException(Translator::translate('update_temporary_directory_failed'), 0, $throwable);
        }

        $temporaryDirectory = sys_get_temp_dir() . '/ipv6-prefix-updater-' . $suffix;

        if (mkdir($temporaryDirectory, 0700) === false) {
            throw new RuntimeException(Translator::translate('update_temporary_directory_failed'));
        }

        return $temporaryDirectory;
    }

    /**
     * Logs one safe update failure through the platform log.
     *
     * Contexts without pfSense's logger skip the message, so logging never hides the
     * original failure.
     *
     * @param Throwable $throwable - Failure to log.
     *
     * @return void
     *
     * @since 2.1.0
     * @private
     */
    private function logFailure(Throwable $throwable): void
    {
        self::platform()->log($throwable->getMessage());
    }

    /**
     * Returns the platform adapter shared by the static update helpers.
     *
     * The production adapter is created on first use; it loads no pfSense include
     * until a method needs one.
     *
     * @return PlatformAdapter
     *
     * @since 2.1.5
     * @private
     */
    private static function platform(): PlatformAdapter
    {
        self::$platform ??= new PfSenseAdapter();

        return self::$platform;
    }

    /**
     * Normalizes a package version or Git tag for version_compare().
     *
     * @param string $version - Package version or tag.
     *
     * @return string
     *
     * @since 2.1.0
     * @private
     */
    private static function normalizeVersion(string $version): string
    {
        return preg_replace('/^[vV]/', '', trim($version), 1) ?? trim($version);
    }

    /**
     * Reads the version shipped with the installed package files.
     *
     * This metadata reflects the package actually present on disk even when a full
     * configuration restore replaces pfSense's installed-package record with an older
     * backup.
     *
     * @return string|null
     *
     * @since 2.1.2
     * @private
     */
    private static function readInstalledPackageInfoVersion(): ?string
    {
        $packageInfoPath = self::PACKAGE_DATA_DIRECTORY . '/info.xml';

        if (is_readable($packageInfoPath) === false) {
            return null;
        }

        $packageInfo = self::platform()->parsePackageXml($packageInfoPath, 'pfsensepkgs');
        $packageInfoPackage = is_array($packageInfo) ? ($packageInfo['package'] ?? null) : null;

        if (!is_array($packageInfoPackage)) {
            return null;
        }

        $packageInfoVersion = $packageInfoPackage['version'] ?? null;

        if (!is_string($packageInfoVersion)) {
            $packageInfoPackageFirst = $packageInfoPackage[0] ?? null;
            $packageInfoVersion = is_array($packageInfoPackageFirst)
                ? ($packageInfoPackageFirst['version'] ?? null)
                : null;
        }

        return (is_string($packageInfoVersion) && $packageInfoVersion !== '')
            ? $packageInfoVersion
            : null;
    }

    /**
     * Reads one JSON object from a package-owned file.
     *
     * @param string $path         - JSON file path.
     * @param string $errorMessage - Localized malformed-file message.
     *
     * @return array
     *
     * @throws RuntimeException When the file cannot be decoded as an object.
     *
     * @since 2.1.0
     * @private
     */
    private static function readJsonObject(string $path, string $errorMessage): array
    {
        $contents = @file_get_contents($path);

        if (!is_string($contents)) {
            throw new RuntimeException($errorMessage);
        }

        try {
            $decoded = json_decode($contents, true, 512, JSON_THROW_ON_ERROR);
        } catch (JsonException $jsonException) {
            throw new RuntimeException($errorMessage, 0, $jsonException);
        }

        if (!is_array($decoded) || array_is_list($decoded)) {
            throw new RuntimeException($errorMessage);
        }

        return $decoded;
    }

    /**
     * Removes files from the private update directory and then the directory.
     *
     * @param string $temporaryDirectory - Exact generated temporary directory.
     *
     * @return void
     *
     * @since 2.1.0
     * @private
     */
    private function removeTemporaryDirectory(string $temporaryDirectory): void
    {
        $entries = @scandir($temporaryDirectory);

        foreach ((is_array($entries) ? $entries : []) as $entry) {
            if ($entry === '.' || $entry === '..') {
                continue;
            }

            $entryPath = $temporaryDirectory . '/' . $entry;

            if (is_file($entryPath) || is_link($entryPath)) {
                @unlink($entryPath);
            }
        }

        @rmdir($temporaryDirectory);
    }

    /**
     * Runs one fixed executable with separated arguments and captured output.
     *
     * @param list<string> $command   - Executable and arguments.
     * @param string|null  $stdinPath - Optional file opened as standard input.
     *
     * @return array{exit_code: int, stdout: string, stderr: string}
     *
     * @throws RuntimeException When the process cannot be started.
     *
     * @since 2.1.0
     * @private
     */
    private function runCommand(array $command, ?string $stdinPath = null): array
    {
        $descriptorSpecification = [
            0 => is_string($stdinPath) ? ['file', $stdinPath, 'r'] : ['pipe', 'r'],
            1 => ['pipe', 'w'],
            2 => ['pipe', 'w'],
        ];
        $pipes = [];
        $process = proc_open($command, $descriptorSpecification, $pipes);

        if (!is_resource($process)) {
            throw new RuntimeException(Translator::translate('update_process_failed'));
        }

        if ($stdinPath === null) {
            fclose($pipes[0]);
        }

        $standardOutput = stream_get_contents($pipes[1]);
        $standardError = stream_get_contents($pipes[2]);

        fclose($pipes[1]);
        fclose($pipes[2]);

        $exitCode = proc_close($process);

        return [
            'exit_code' => $exitCode,
            'stdout' => is_string($standardOutput) ? $standardOutput : '',
            'stderr' => is_string($standardError) ? $standardError : '',
        ];
    }

    /**
     * Saves freshly fetched release metadata after a successful install or no-op.
     *
     * @param array  $release             - Parsed release.
     * @param string $effectiveVersion    - Version treated as installed.
     * @param bool   $remoteNotifications - Whether remote notices are enabled.
     *
     * @return array
     *
     * @since 2.1.0
     * @private
     */
    private function saveReleaseState(
        array $release,
        string $effectiveVersion,
        bool $remoteNotifications,
    ): array {
        $previousState = self::readUpdatesState($this->updatesFile);
        $state = [
            'checked_at' => gmdate(DATE_ATOM),
            'latest_version' => $release['version'],
            'tag' => $release['tag'],
            'release_url' => $release['release_url'],
            'published_at' => $release['published_at'],
            'notified_version' => $previousState['notified_version'],
            'last_error' => null,
        ];
        $state = self::synchronizeNotice(
            $state,
            $effectiveVersion,
            $release['version'],
            $remoteNotifications,
            true,
        );

        self::writeJsonAtomically($this->updatesFile, $state);

        return $state;
    }

    /**
     * Marks a running install as succeeded once pfSense reports its version.
     *
     * @param array       $status           - Saved status.
     * @param string      $path             - Status file path.
     * @param string|null $installedVersion - Installed version, or null to read it from pfSense.
     *
     * @return array
     *
     * @since 2.1.1
     * @private
     */
    private static function settleInstalledSelfUpdate(array $status, string $path, ?string $installedVersion): array
    {
        $statusVersion = $status['version'] ?? null;

        if (($status['state'] ?? null) !== 'running' || !is_string($statusVersion) || $statusVersion === '') {
            return $status;
        }

        $installedVersion ??= self::installedVersion();

        if (
            !is_string($installedVersion)
            || self::normalizeVersion($installedVersion) !== self::normalizeVersion($statusVersion)
        ) {
            return $status;
        }

        $timestamp = gmdate(DATE_ATOM);
        $settledStatus = [
            'state' => 'succeeded',
            'message' => Translator::translate('update_status_succeeded', [$statusVersion]),
            'version' => $statusVersion,
            'started_at' => $status['started_at'] ?? $timestamp,
            'updated_at' => $timestamp,
            'finished_at' => $timestamp,
        ];

        try {
            self::writeJsonAtomically($path, $settledStatus);
        } catch (Throwable) {
            // The settled state is still returned when the status file can't be rewritten.
        }

        return $settledStatus;
    }

    /**
     * Decides whether a saved self-update status lets the About tab recheck.
     *
     * An install that saved progress recently blocks the recheck. A running
     * status that stopped saving progress is allowed, so the check can settle
     * it; a real install still holds the release lock, so the check skips. A
     * check removes a finished result, so that result stays visible for one
     * hour first.
     *
     * @param array|null $status - Saved self-update status.
     * @param int        $now    - Current Unix timestamp.
     *
     * @return bool
     *
     * @since 2.1.10
     * @private
     */
    private static function statusAllowsRecheck(?array $status, int $now): bool
    {
        if ($status === null) {
            return true;
        }

        $statusState = $status['state'] ?? null;

        if ($statusState === 'running') {
            return self::isStaleRunningStatus($status, $now);
        }

        if ($statusState !== 'succeeded' && $statusState !== 'failed') {
            return false;
        }

        $statusFinishedAt = $status['finished_at'] ?? $status['updated_at'] ?? null;

        return self::isCheckStale(is_string($statusFinishedAt) ? $statusFinishedAt : null, $now);
    }

    /**
     * Decides whether an install stopped: its status is running, no install
     * holds the release lock, and it saved no recent progress.
     *
     * Check Now and the shown status both use this, so the About tab never
     * offers Check Now for an install it still shows as running.
     *
     * @param array|null $status          - Saved self-update status.
     * @param bool       $releaseLockFree - Whether no check or install holds the release lock.
     * @param int        $now             - Current Unix timestamp.
     *
     * @return bool
     *
     * @since 2.1.10
     * @private
     */
    private static function isStoppedInstall(?array $status, bool $releaseLockFree, int $now): bool
    {
        return is_array($status)
            && ($status['state'] ?? null) === 'running'
            && $releaseLockFree
            && self::isStaleRunningStatus($status, $now);
    }

    /**
     * Decides whether a saved time is older than the given age.
     *
     * A missing, unreadable, or future time counts as old, so a clock
     * correction cannot block a check.
     *
     * A future time also means a backward clock jump can briefly count a just
     * queued self-update as stopped, so a check may mark it failed until
     * selfUpdate() writes its running status again.
     *
     * @param string|null $savedAt - Saved time.
     * @param int         $now     - Current Unix timestamp.
     * @param int         $maxAge  - Largest age in seconds that still counts as recent.
     *
     * @return bool
     *
     * @since 2.1.10
     * @private
     */
    private static function isOlderThan(?string $savedAt, int $now, int $maxAge): bool
    {
        if ($savedAt === null || $savedAt === '') {
            return true;
        }

        $savedTimestamp = strtotime($savedAt);

        if ($savedTimestamp === false) {
            return true;
        }

        $age = $now - $savedTimestamp;

        return $age < 0 || $age > $maxAge;
    }

    /**
     * Verifies the downloaded archive's package name and version.
     *
     * @param string $packagePath - Downloaded package path.
     * @param string $version     - Expected release version.
     *
     * @return void
     *
     * @throws RuntimeException When pkg reports unexpected metadata.
     *
     * @since 2.1.0
     * @private
     */
    private function verifyPackageMetadata(string $packagePath, string $version): void
    {
        $queryResult = $this->runCommand([
            self::PKG_COMMAND,
            'query',
            '-F',
            $packagePath,
            '%n %v',
        ]);
        $expectedMetadata = self::PACKAGE_NAME . ' ' . $version;
        $actualMetadata = trim($queryResult['stdout']);

        if ($queryResult['exit_code'] !== 0 || $actualMetadata !== $expectedMetadata) {
            throw new RuntimeException(Translator::translate('update_package_metadata_invalid'));
        }
    }

    /**
     * Writes one progress snapshot for the polling About tab.
     *
     * @param string      $state      - Running, succeeded, or failed.
     * @param string      $message    - Localized full-sentence status.
     * @param string|null $version    - Release version when known.
     * @param string      $startedAt  - Job start timestamp.
     * @param string|null $finishedAt - Job finish timestamp.
     *
     * @return void
     *
     * @since 2.1.0
     * @private
     */
    private function writeStatus(
        string $state,
        string $message,
        ?string $version,
        string $startedAt,
        ?string $finishedAt,
    ): void {
        self::writeJsonAtomically($this->statusFile, [
            'state' => $state,
            'message' => $message,
            'version' => $version,
            'started_at' => $startedAt,
            'updated_at' => gmdate(DATE_ATOM),
            'finished_at' => $finishedAt,
        ]);
    }

    /**
     * Removes temp files that an interrupted write left in one folder.
     *
     * Only plain files named like the temp files from writeJsonAtomically and
     * older than the temp file age are removed. Folders, links, and live files
     * stay.
     *
     * @param string $directory - Folder that holds the update files.
     * @param int    $now       - Current Unix timestamp.
     *
     * @return void
     *
     * @since 2.1.10
     * @private
     */
    private static function removeStaleTemporaryFiles(string $directory, int $now): void
    {
        $entries = @scandir($directory);

        if ($entries === false) {
            return;
        }

        foreach ($entries as $entry) {
            if (preg_match('/^\.update-[A-Za-z0-9]{6,}$/', $entry) !== 1) {
                continue;
            }

            $entryPath = $directory . '/' . $entry;
            $entryStat = @lstat($entryPath);

            if (
                $entryStat === false
                || ($entryStat['mode'] & 0170000) !== 0100000
                || $now - $entryStat['mtime'] <= self::TEMPORARY_FILE_MAX_AGE_SECONDS
            ) {
                continue;
            }

            @unlink($entryPath);
        }
    }

    /**
     * Replaces one JSON file atomically with private permissions.
     *
     * @param string $path - Destination path.
     * @param array  $data - JSON object.
     *
     * @return void
     *
     * @throws RuntimeException When the directory or file cannot be written.
     *
     * @since 2.1.0
     * @private
     */
    private static function writeJsonAtomically(string $path, array $data): void
    {
        $directory = dirname($path);

        if (!is_dir($directory) && mkdir($directory, 0700, true) === false) {
            throw new RuntimeException(Translator::translate('update_state_write_failed'));
        }

        @chmod($directory, 0700);

        self::removeStaleTemporaryFiles($directory, time());

        $temporaryPath = tempnam($directory, '.update-');

        if ($temporaryPath === false || chmod($temporaryPath, 0600) === false) {
            throw new RuntimeException(Translator::translate('update_state_write_failed'));
        }

        try {
            $encoded = json_encode($data, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
        } catch (JsonException $jsonException) {
            @unlink($temporaryPath);

            throw new RuntimeException(Translator::translate('update_state_write_failed'), 0, $jsonException);
        }

        if (file_put_contents($temporaryPath, $encoded . PHP_EOL, LOCK_EX) === false) {
            @unlink($temporaryPath);

            throw new RuntimeException(Translator::translate('update_state_write_failed'));
        }

        if (rename($temporaryPath, $path) === false) {
            @unlink($temporaryPath);

            throw new RuntimeException(Translator::translate('update_state_write_failed'));
        }

        @chmod($path, 0600);
    }
}
