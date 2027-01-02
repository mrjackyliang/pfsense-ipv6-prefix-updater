<?php

declare(strict_types=1);

use PfSense\Ipv6PrefixUpdater\Runtime\FileLock;
use PfSense\Ipv6PrefixUpdater\Runtime\GitHubReleaseSource;
use PfSense\Ipv6PrefixUpdater\Runtime\HttpClient;
use PfSense\Ipv6PrefixUpdater\Runtime\PackagePaths;
use PfSense\Ipv6PrefixUpdater\Runtime\ReleasePinUnavailableException;
use PfSense\Ipv6PrefixUpdater\Runtime\ReleaseSource;
use PfSense\Ipv6PrefixUpdater\Runtime\Translator;
use PfSense\Ipv6PrefixUpdater\Runtime\UpdateManager;

require_once(__DIR__ . '/../port/files/usr/local/pkg/ipv6-prefix-updater/FileLock.php');
require_once(__DIR__ . '/../port/files/usr/local/pkg/ipv6-prefix-updater/GitHubReleaseSource.php');
require_once(__DIR__ . '/../port/files/usr/local/pkg/ipv6-prefix-updater/HttpClient.php');
require_once(__DIR__ . '/../port/files/usr/local/pkg/ipv6-prefix-updater/PackagePaths.php');
require_once(__DIR__ . '/../port/files/usr/local/pkg/ipv6-prefix-updater/ReleasePinUnavailableException.php');
require_once(__DIR__ . '/../port/files/usr/local/pkg/ipv6-prefix-updater/ReleaseSource.php');
require_once(__DIR__ . '/../port/files/usr/local/pkg/ipv6-prefix-updater/Translator.php');
require_once(__DIR__ . '/../port/files/usr/local/pkg/ipv6-prefix-updater/UpdateManager.php');
require_once(__DIR__ . '/stubs/notices.inc');

/**
 * Answers release-source HTTP requests from canned responses without a network.
 *
 * Recorded requests let tests prove which GitHub endpoint and headers the release
 * source used, and download bodies are written to the caller's open file.
 *
 * @since 2.1.5
 */
final class FakeHttpClient implements HttpClient
{
    /** @var list<array{url: string, headers: list<string>}> Recorded requests. */
    public array $requests = [];

    /** @var array{initialized: bool, status: int, body: string|false, error: string} Next GET response. */
    public array $getResponse = [
        'initialized' => true,
        'status' => 200,
        'body' => '{}',
        'error' => '',
    ];

    /** @var list<int|null> Time limit asked for by each GET request. */
    public array $getTimeouts = [];

    /** @var string Body written by the next download. */
    public string $downloadBody = '';

    /** @var array{initialized: bool, completed: bool, status: int, error: string, too_large: bool} Next download result. */
    public array $downloadResponse = [
        'initialized' => true,
        'completed' => true,
        'status' => 200,
        'error' => '',
        'too_large' => false,
    ];

    /**
     * Records one GET request and returns the canned response.
     *
     * @param string       $url            - Request URL.
     * @param list<string> $headers        - Request header lines.
     * @param int|null     $timeoutSeconds - Time limit in seconds, or null for the default.
     *
     * @return array{initialized: bool, status: int, body: string|false, error: string}
     *
     * @since 2.1.5
     */
    public function get(string $url, array $headers, ?int $timeoutSeconds = null): array
    {
        $this->requests[] = ['url' => $url, 'headers' => $headers];
        $this->getTimeouts[] = $timeoutSeconds;

        return $this->getResponse;
    }

    /**
     * Records one download and writes the canned body into the open file.
     *
     * @param string       $url        - Request URL.
     * @param resource     $fileHandle - Open, writable destination file.
     * @param list<string> $headers    - Request header lines.
     * @param int          $byteLimit  - Largest accepted response in bytes.
     *
     * @return array{initialized: bool, completed: bool, status: int, error: string, too_large: bool}
     *
     * @since 2.1.5
     */
    public function download(string $url, mixed $fileHandle, array $headers, int $byteLimit): array
    {
        $this->requests[] = ['url' => $url, 'headers' => $headers];

        fwrite($fileHandle, $this->downloadBody);

        return $this->downloadResponse;
    }
}

/**
 * Serves one canned release to the update coordinator.
 *
 * It proves update checks consume only the project-owned release array and never
 * reach GitHub themselves.
 *
 * @since 2.1.5
 */
final class FakeReleaseSource implements ReleaseSource
{
    /** @var int Number of latest-release requests. */
    public int $latestRequests = 0;

    /**
     * Creates a source that always returns the same release.
     *
     * @param array $release - Project-owned release.
     *
     * @since 2.1.5
     */
    public function __construct(
        private readonly array $release,
    ) {
    }

    /**
     * Returns the fake asset prefix.
     *
     * @return string
     *
     * @since 2.1.5
     */
    public function assetUrlPrefix(): string
    {
        return 'https://downloads.example.test/releases/';
    }

    /**
     * Returns the canned release.
     *
     * @return array
     *
     * @since 2.1.5
     */
    public function fetchLatestRelease(): array
    {
        $this->latestRequests += 1;

        return $this->release;
    }

    /**
     * Returns the canned release for any version.
     *
     * @param string $version - Normalized release version.
     *
     * @return array
     *
     * @since 2.1.5
     */
    public function fetchRelease(string $version): array
    {
        return $this->release;
    }

    /**
     * Rejects downloads, which update checks never make.
     *
     * @param string $url                      - Validated asset URL.
     * @param string $path                     - Private destination path.
     * @param int    $byteLimit                - Largest accepted download in bytes.
     * @param bool   $notFoundMeansUnavailable - Whether a missing asset is definitive.
     *
     * @return void
     *
     * @throws RuntimeException Always.
     *
     * @since 2.1.5
     */
    public function downloadAsset(
        string $url,
        string $path,
        int $byteLimit,
        bool $notFoundMeansUnavailable = false,
    ): void {
        throw new RuntimeException('Update checks must not download assets.');
    }
}

/**
 * Asserts strict equality for update regression checks.
 *
 * @param mixed  $expected - Expected value.
 * @param mixed  $actual   - Actual value.
 * @param string $message  - Failure context.
 *
 * @return void
 *
 * @throws RuntimeException When values differ.
 *
 * @since 2.1.0
 */
function assertUpdateSame(mixed $expected, mixed $actual, string $message): void
{
    if ($expected !== $actual) {
        throw new RuntimeException(sprintf(
            "%s\nExpected: %s\nActual:   %s",
            $message,
            var_export($expected, true),
            var_export($actual, true),
        ));
    }
}

/**
 * Requires one callback to throw a RuntimeException with an exact message.
 *
 * @param callable $callback - Operation expected to fail.
 * @param string   $message  - Expected exception message.
 *
 * @return void
 *
 * @throws RuntimeException When the callback does not fail as expected.
 *
 * @since 2.1.0
 */
function assertUpdateFailure(callable $callback, string $message): void
{
    try {
        $callback();
    } catch (RuntimeException $runtimeException) {
        assertUpdateSame($message, $runtimeException->getMessage(), 'The update failure message must be actionable.');

        return;
    }

    throw new RuntimeException('The update operation was expected to fail.');
}

/**
 * Creates one private directory for update signing tests.
 *
 * The generated directory contains only test-owned files and can be removed
 * without affecting package state or another concurrent test process.
 *
 * @return string
 *
 * @throws RuntimeException When the directory cannot be created.
 *
 * @since 2.1.0
 */
function makeUpdateTestDirectory(): string
{
    $directory = sys_get_temp_dir() . '/ipv6-prefix-updater-signing-' . bin2hex(random_bytes(16));

    if (mkdir($directory, 0700) === false) {
        throw new RuntimeException('Could not create the update signing test directory.');
    }

    return $directory;
}

/**
 * Removes files from one update signing test directory.
 *
 * Test fixtures remain in the repository while generated key files, stubs,
 * recordings, and tampered package copies are deleted after every test run.
 *
 * @param string $directory - Test-owned directory.
 *
 * @return void
 *
 * @since 2.1.0
 */
function removeUpdateTestDirectory(string $directory): void
{
    $entries = @scandir($directory);

    foreach ((is_array($entries) ? $entries : []) as $entry) {
        if ($entry === '.' || $entry === '..') {
            continue;
        }

        $entryPath = $directory . '/' . $entry;

        if (is_file($entryPath) || is_link($entryPath)) {
            @unlink($entryPath);
        }
    }

    @rmdir($directory);
}

/**
 * Builds one saved self-update status for the check cleanup tests.
 *
 * @param string      $state      - Status state.
 * @param string      $updatedAt  - Last progress time.
 * @param string|null $finishedAt - Finish time.
 *
 * @return string
 *
 * @since 2.1.10
 */
function makeClearStatusContent(string $state, string $updatedAt, ?string $finishedAt): string
{
    return json_encode([
        'state' => $state,
        'message' => 'Installing version 2.1.0.',
        'version' => '2.1.0',
        'started_at' => $updatedAt,
        'updated_at' => $updatedAt,
        'finished_at' => $finishedAt,
    ], JSON_THROW_ON_ERROR);
}

/**
 * Runs the package CLI with arguments that finish before pfSense integration.
 *
 * Parser regressions can inspect exact exit codes and translated errors without a
 * firewall because invalid combinations stop before environment checks begin.
 *
 * @param list<string> $arguments - CLI arguments after the executable name.
 *
 * @return array{exit_code: int, stdout: string, stderr: string}
 *
 * @throws RuntimeException When the PHP process cannot be started.
 *
 * @since 2.1.3
 */
function runUpdateCli(array $arguments): array
{
    $command = [
        PHP_BINARY,
        __DIR__ . '/../port/files/usr/local/sbin/ipv6-prefix-updater',
        ...$arguments,
    ];
    $descriptorSpecification = [
        0 => ['pipe', 'r'],
        1 => ['pipe', 'w'],
        2 => ['pipe', 'w'],
    ];
    $pipes = [];
    $process = proc_open($command, $descriptorSpecification, $pipes);

    if (!is_resource($process)) {
        throw new RuntimeException('Could not start the update CLI test process.');
    }

    fclose($pipes[0]);

    $standardOutput = stream_get_contents($pipes[1]);
    $standardError = stream_get_contents($pipes[2]);

    fclose($pipes[1]);
    fclose($pipes[2]);

    return [
        'exit_code' => proc_close($process),
        'stdout' => is_string($standardOutput) ? $standardOutput : '',
        'stderr' => is_string($standardError) ? $standardError : '',
    ];
}

/**
 * Writes one ssh-keygen stub that records arguments and standard input.
 *
 * The executable simulates both successful and failed verification without
 * requiring OpenSSH for the process-boundary regression test.
 *
 * @param string $directory - Test-owned directory.
 * @param string $name      - Stub and recording file prefix.
 * @param int    $exitCode  - Stub exit code.
 *
 * @return array{command: string, arguments: string, stdin: string}
 *
 * @throws RuntimeException When the stub cannot be written or made executable.
 *
 * @since 2.1.0
 */
function writeUpdateSshKeygenStub(string $directory, string $name, int $exitCode): array
{
    $commandPath = $directory . '/' . $name;
    $argumentsPath = $directory . '/' . $name . '.arguments';
    $standardInputPath = $directory . '/' . $name . '.stdin';
    $stubLines = [
        '#!/bin/sh',
        'printf \'%s\\n\' "$@" > ' . escapeshellarg($argumentsPath),
        'cat > ' . escapeshellarg($standardInputPath),
        'exit ' . $exitCode,
        '',
    ];
    $stubContents = implode("\n", $stubLines);

    if (
        file_put_contents($commandPath, $stubContents) === false
        || chmod($commandPath, 0700) === false
    ) {
        throw new RuntimeException('Could not create the ssh-keygen test stub.');
    }

    return [
        'command' => $commandPath,
        'arguments' => $argumentsPath,
        'stdin' => $standardInputPath,
    ];
}

/**
 * Finds a real ssh-keygen executable for fixture verification.
 *
 * The fixed pfSense path is preferred, with PATH lookup allowing the same tests
 * to run on contributor workstations and continuous-integration hosts.
 *
 * @return string|null
 *
 * @since 2.1.0
 */
function findUpdateSshKeygen(): ?string
{
    if (is_file('/usr/bin/ssh-keygen') && is_executable('/usr/bin/ssh-keygen')) {
        return '/usr/bin/ssh-keygen';
    }

    $path = getenv('PATH');

    foreach ((is_string($path) ? explode(PATH_SEPARATOR, $path) : []) as $directory) {
        if ($directory === '') {
            continue;
        }

        $candidate = $directory . '/ssh-keygen';

        if (is_file($candidate) && is_executable($candidate)) {
            return $candidate;
        }
    }

    return null;
}

if (function_exists('set_curlproxy') === false) {
    /**
     * Leaves one cURL handle without a proxy, as on a firewall with none set.
     *
     * @param mixed $curlHandle - cURL handle.
     *
     * @return void
     *
     * @since 2.1.10
     */
    function set_curlproxy(mixed $curlHandle): void
    {
    }
}

assertUpdateSame(true, UpdateManager::isNewerVersion('2.0.1', 'v2.1.0'), 'A leading v must be ignored.');
assertUpdateSame(false, UpdateManager::isNewerVersion('v2.1.0', '2.1.0'), 'Equal normalized versions are current.');
assertUpdateSame(false, UpdateManager::isNewerVersion('2.2.0', 'v2.1.9'), 'An older release is not an update.');
assertUpdateSame(
    '/var/run/ipv6-prefix-updater-release.lock',
    PackagePaths::RELEASE_LOCK_FILE,
    'Release operations must use the package-named release lock path.',
);
assertUpdateSame(
    PackagePaths::UPDATE_CHECK_COMMAND . ' --no-notice',
    PackagePaths::MANUAL_UPDATE_CHECK_COMMAND,
    'The About tab command must add only the manual notice-suppression flag.',
);

assertUpdateSame(
    PackagePaths::UPDATE_CHECK_COMMAND . ' --page-load',
    PackagePaths::PAGE_LOAD_UPDATE_CHECK_COMMAND,
    'The About tab page-load command must add only the page-load flag.',
);
assertUpdateSame(
    PackagePaths::DATA_DIRECTORY . '/page-recheck.json',
    PackagePaths::RECHECK_ATTEMPT_FILE,
    'The page-load recheck time must live in the package data directory.',
);

$invalidPageLoadArguments = [
    'without --check-updates' => ['--page-load'],
    'with --self-update' => ['--self-update', '--page-load'],
    'with --help' => ['--help', '--page-load'],
];

foreach ($invalidPageLoadArguments as $invalidPageLoadReason => $invalidPageLoadArgument) {
    $invalidPageLoadResult = runUpdateCli($invalidPageLoadArgument);

    assertUpdateSame(64, $invalidPageLoadResult['exit_code'], sprintf('--page-load %s must be a usage error.', $invalidPageLoadReason));
    assertUpdateSame(
        Translator::translate('update_option_conflict'),
        trim($invalidPageLoadResult['stderr']),
        sprintf('--page-load %s must use the existing update usage error.', $invalidPageLoadReason),
    );
}

$noticeModeConflictResult = runUpdateCli(['--check-updates', '--no-notice', '--page-load']);

assertUpdateSame(64, $noticeModeConflictResult['exit_code'], '--no-notice with --page-load must be a usage error.');
assertUpdateSame(
    Translator::translate('update_notice_mode_conflict'),
    trim($noticeModeConflictResult['stderr']),
    '--no-notice with --page-load must say that the two options cannot be combined.',
);
assertUpdateSame(
    '--no-notice and --page-load cannot be used together.',
    Translator::translate('update_notice_mode_conflict'),
    'The notice-mode conflict must name both options in English.',
);

// The release lock lives in "/var/run", which the Docker test runner can write.
if (is_writable(dirname(PackagePaths::RELEASE_LOCK_FILE))) {
    $pageLoadCliLock = new FileLock(PackagePaths::RELEASE_LOCK_FILE);

    try {
        assertUpdateSame(true, $pageLoadCliLock->acquire(), 'The simulated check must own the release lock.');

        $pageLoadCliStartedAt = microtime(true);
        $pageLoadCliResult = runUpdateCli(['--check-updates', '--page-load']);
        $pageLoadCliElapsed = microtime(true) - $pageLoadCliStartedAt;

        assertUpdateSame(0, $pageLoadCliResult['exit_code'], 'A page-load check must skip quietly while another check holds the release lock.');
        assertUpdateSame(
            Translator::translate('release_operation_running'),
            trim($pageLoadCliResult['stdout']),
            'A page-load check must report that another check or install is running.',
        );
        assertUpdateSame(
            true,
            $pageLoadCliElapsed < 5,
            sprintf('A page-load check must not wait for the release lock, not %.1f seconds.', $pageLoadCliElapsed),
        );
    } finally {
        $pageLoadCliLock->release();
    }
}

$invalidNoNoticeResult = runUpdateCli(['--no-notice']);

assertUpdateSame(64, $invalidNoNoticeResult['exit_code'], '--no-notice without --check-updates must be a usage error.');
assertUpdateSame(
    Translator::translate('update_option_conflict'),
    trim($invalidNoNoticeResult['stderr']),
    'The invalid --no-notice combination must use the existing update usage error.',
);

$releaseJson = json_encode([
    'tag_name' => 'v2.1.0',
    'html_url' => 'https://github.com/mrjackyliang/pfsense-ipv6-prefix-updater/releases/tag/v2.1.0',
    'published_at' => '2026-11-06T12:00:00Z',
    'assets' => [
        [
            'name' => 'pfSense-pkg-Ipv6PrefixUpdater-2.1.0.pkg',
            'browser_download_url' => GitHubReleaseSource::DOWNLOAD_PREFIX . 'v2.1.0/pfSense-pkg-Ipv6PrefixUpdater-2.1.0.pkg',
            'digest' => 'sha256:' . str_repeat('a', 64),
        ],
        [
            'name' => 'pfSense-pkg-Ipv6PrefixUpdater-2.1.0.pkg.sig',
            'browser_download_url' => GitHubReleaseSource::DOWNLOAD_PREFIX . 'v2.1.0/pfSense-pkg-Ipv6PrefixUpdater-2.1.0.pkg.sig',
            'digest' => null,
        ],
    ],
], JSON_THROW_ON_ERROR);
$release = GitHubReleaseSource::parseReleaseJson($releaseJson);

assertUpdateSame('2.1.0', $release['version'], 'Release parsing must normalize the Git tag.');
assertUpdateSame(2, count($release['assets']), 'Release parsing must retain valid assets.');
assertUpdateSame(
    true,
    UpdateManager::isAllowedAssetUrl($release['assets'][0]['url']),
    'Repository release assets must be accepted.',
);
assertUpdateSame(
    false,
    UpdateManager::isAllowedAssetUrl('https://example.com/pfSense-pkg-Ipv6PrefixUpdater-2.1.0.pkg'),
    'Assets outside the configured repository must be rejected.',
);
assertUpdateSame(
    true,
    UpdateManager::isAllowedAssetUrl('http://vm.test/releases/package.pkg', 'http://vm.test/releases/'),
    'The explicit CLI test prefix must support a local VM endpoint.',
);
$apiDigestAssets = UpdateManager::selectUpdateAssets($release);

assertUpdateSame(
    'sha256:' . str_repeat('a', 64),
    $apiDigestAssets['digest'],
    'The GitHub API digest must be the preferred SHA-256 source.',
);
assertUpdateSame(null, $apiDigestAssets['checksum'], 'An API digest must not require a checksum asset.');
assertUpdateSame(
    'pfSense-pkg-Ipv6PrefixUpdater-2.1.0.pkg.sig',
    $apiDigestAssets['signature']['name'],
    'The matching detached signature asset must be selected.',
);

$unsignedRelease = $release;
$unsignedRelease['assets'] = [$release['assets'][0]];
$unsignedAssets = UpdateManager::selectUpdateAssets($unsignedRelease);

assertUpdateSame(null, $unsignedAssets['signature'], 'A release without a signature must report no signature asset.');

$outsidePrefixRelease = $release;
$outsidePrefixRelease['assets'][1]['url'] = 'https://example.com/pfSense-pkg-Ipv6PrefixUpdater-2.1.0.pkg.sig';

assertUpdateFailure(
    static fn (): array => UpdateManager::selectUpdateAssets($outsidePrefixRelease),
    'The release contains an asset URL outside the trusted repository path.',
);

$signedInstallableManager = new UpdateManager(
    installedVersion: '2.0.1',
    signingKeysFile: __DIR__ . '/fixtures/release-signing/release-signing-a.pub',
);
$unsignedInstallableManager = new UpdateManager(
    installedVersion: '2.0.1',
    signingKeysFile: __DIR__ . '/fixtures/release-signing/missing.pub',
);
$bareRelease = $release;
$bareRelease['assets'] = [];
$unpinnedRelease = $unsignedRelease;
$unpinnedRelease['assets'][0]['digest'] = null;

assertUpdateSame(
    true,
    $signedInstallableManager->releaseInstallable($release),
    'A release with its package, digest, and signature is installable.',
);
assertUpdateSame(
    false,
    $signedInstallableManager->releaseInstallable($bareRelease),
    'A release whose build hasn\'t attached files yet must not be offered.',
);
assertUpdateSame(
    false,
    $signedInstallableManager->releaseInstallable($unsignedRelease),
    'With signing keys installed, a release without its signature must not be offered.',
);
assertUpdateSame(
    true,
    $unsignedInstallableManager->releaseInstallable($unsignedRelease),
    'Without signing keys installed, a release needs no signature to be offered.',
);
assertUpdateSame(
    false,
    $unsignedInstallableManager->releaseInstallable($unpinnedRelease),
    'A release without a digest or checksum asset must not be offered.',
);

$randomValues = [17, 4, 2, 23];
$randomCalls = 0;
$randomInteger = static function (int $minimum, int $maximum) use (&$randomValues, &$randomCalls): int {
    $value = $randomValues[$randomCalls] ?? $minimum;
    $randomCalls++;

    if ($value < $minimum || $value > $maximum) {
        throw new RuntimeException('The deterministic random value is outside the requested range.');
    }

    return $value;
};
$schedule = UpdateManager::stableCronSchedule([], $randomInteger);

assertUpdateSame(
    ['minute' => 17, 'hour' => 4, 'weekday' => 2, 'monthday' => 23],
    $schedule,
    'A complete random schedule must be generated once.',
);
assertUpdateSame(4, $randomCalls, 'Every stable schedule component must be initialized.');

$reusedSchedule = UpdateManager::stableCronSchedule(
    array_map(static fn (int $value): string => (string) $value, $schedule),
    static function (): never {
        throw new RuntimeException('A valid stored schedule must not be randomized again.');
    },
);

assertUpdateSame($schedule, $reusedSchedule, 'A valid stored schedule must stay stable.');
assertUpdateSame(['17', '4', '*', '*', '*'], UpdateManager::cronFields('daily', $schedule), 'Daily mapping must use minute and hour.');
assertUpdateSame(['17', '4', '*', '*', '2'], UpdateManager::cronFields('weekly', $schedule), 'Weekly mapping must use the weekday.');
assertUpdateSame(['17', '4', '23', '*', '*'], UpdateManager::cronFields('monthly', $schedule), 'Monthly mapping must use the month day.');
assertUpdateSame(null, UpdateManager::cronFields('never', $schedule), 'Never must remove the cron schedule.');

$staleCheckNow = 1700000000;
$staleCheckMaxAge = UpdateManager::RECHECK_MAX_AGE_SECONDS;

assertUpdateSame(3600, $staleCheckMaxAge, 'The About tab must recheck once the saved check is more than one hour old.');
assertUpdateSame(true, UpdateManager::isCheckStale(null, $staleCheckNow), 'A missing check time must be stale.');
assertUpdateSame(true, UpdateManager::isCheckStale('', $staleCheckNow), 'An empty check time must be stale.');
assertUpdateSame(true, UpdateManager::isCheckStale('not a date', $staleCheckNow), 'An unparseable check time must be stale.');
assertUpdateSame(
    false,
    UpdateManager::isCheckStale(gmdate(DATE_ATOM, $staleCheckNow - 60), $staleCheckNow),
    'A check from one minute ago must be fresh.',
);
assertUpdateSame(
    false,
    UpdateManager::isCheckStale(gmdate(DATE_ATOM, $staleCheckNow - $staleCheckMaxAge), $staleCheckNow),
    'A check exactly at the maximum age must still be fresh.',
);
assertUpdateSame(
    true,
    UpdateManager::isCheckStale(gmdate(DATE_ATOM, $staleCheckNow - $staleCheckMaxAge - 1), $staleCheckNow),
    'A check older than the maximum age must be stale.',
);
assertUpdateSame(
    true,
    UpdateManager::isCheckStale(gmdate(DATE_ATOM, $staleCheckNow + 3600), $staleCheckNow),
    'A check time in the future must be stale so a clock correction cannot hide new releases.',
);

$fetchSiteCases = [
    'the page itself' => ['fetchSite' => 'same-origin', 'expected' => true],
    'a typed address, bookmark, or new tab' => ['fetchSite' => 'none', 'expected' => true],
    'another site' => ['fetchSite' => 'cross-site', 'expected' => false],
    'a sibling subdomain' => ['fetchSite' => 'same-site', 'expected' => false],
    'a browser that sends no Sec-Fetch-Site header' => ['fetchSite' => null, 'expected' => false],
    'an empty Sec-Fetch-Site header' => ['fetchSite' => '', 'expected' => false],
    'an unknown Sec-Fetch-Site value' => ['fetchSite' => 'SAME-ORIGIN', 'expected' => false],
];

foreach ($fetchSiteCases as $fetchSiteReason => $fetchSiteCase) {
    assertUpdateSame(
        $fetchSiteCase['expected'],
        UpdateManager::isTrustedFetchSite($fetchSiteCase['fetchSite']),
        sprintf('A request from %s must %s.', $fetchSiteReason, $fetchSiteCase['expected'] ? 'count as trusted' : 'not count as trusted'),
    );
}

$recheckStaleCheckedAt = gmdate(DATE_ATOM, $staleCheckNow - $staleCheckMaxAge - 1);
$recheckArguments = [
    'updatesAvailable' => true,
    'requestMethod' => 'GET',
    'fetchSite' => 'same-origin',
    'actionError' => null,
    'status' => null,
    'checkFrequency' => 'weekly',
    'checkedAt' => $recheckStaleCheckedAt,
    'lastAttemptAt' => null,
    'now' => $staleCheckNow,
];

assertUpdateSame(
    true,
    UpdateManager::shouldRecheckOnLoad(...$recheckArguments),
    'A stale check on a plain page load must recheck.',
);

foreach (['daily', 'monthly'] as $recheckFrequency) {
    assertUpdateSame(
        true,
        UpdateManager::shouldRecheckOnLoad(...(['checkFrequency' => $recheckFrequency] + $recheckArguments)),
        sprintf('A stale check must recheck with %s update checks.', $recheckFrequency),
    );
}

$recheckRecentFinish = gmdate(DATE_ATOM, $staleCheckNow - 60);
$recheckOldFinish = gmdate(DATE_ATOM, $staleCheckNow - $staleCheckMaxAge - 1);
$recheckRuns = [
    'a failed self-update finished more than an hour ago' => ['status' => ['state' => 'failed', 'finished_at' => $recheckOldFinish]],
    'a successful self-update finished more than an hour ago' => ['status' => ['state' => 'succeeded', 'finished_at' => $recheckOldFinish]],
    'a finished self-update has no finish time' => ['status' => ['state' => 'failed', 'finished_at' => null, 'updated_at' => null]],
    'a finished self-update has an unreadable finish time' => ['status' => ['state' => 'succeeded', 'finished_at' => 'not a date']],
    'the last page-load attempt is just over 15 minutes old' => ['lastAttemptAt' => gmdate(DATE_ATOM, $staleCheckNow - 901)],
    'the last page-load attempt time is unreadable' => ['lastAttemptAt' => 'not a date'],
    'the last page-load attempt time is in the future' => ['lastAttemptAt' => gmdate(DATE_ATOM, $staleCheckNow + 60)],
    'a running self-update stopped saving progress' => ['status' => ['state' => 'running', 'finished_at' => null, 'updated_at' => $recheckOldFinish]],
    'a running self-update has no progress time' => ['status' => ['state' => 'running', 'finished_at' => null, 'updated_at' => null]],
    'the tab was opened from a typed address or bookmark' => ['fetchSite' => 'none'],
];

foreach ($recheckRuns as $recheckRunReason => $recheckRunArguments) {
    assertUpdateSame(
        true,
        UpdateManager::shouldRecheckOnLoad(...($recheckRunArguments + $recheckArguments)),
        sprintf('A stale check must recheck when %s.', $recheckRunReason),
    );
}

$recheckSkips = [
    'updates are unavailable' => ['updatesAvailable' => false],
    'the request is a POST' => ['requestMethod' => 'POST'],
    'another site sent the request' => ['fetchSite' => 'cross-site'],
    'a sibling subdomain sent the request' => ['fetchSite' => 'same-site'],
    'the browser sent no Sec-Fetch-Site header' => ['fetchSite' => null],
    'an update action already failed' => ['actionError' => 'The update check failed.'],
    'update checks are set to Never' => ['checkFrequency' => 'never'],
    'the saved check is fresh' => ['checkedAt' => gmdate(DATE_ATOM, $staleCheckNow - 60)],
    'a self-update saved progress less than a minute ago' => ['status' => ['state' => 'running', 'finished_at' => null, 'updated_at' => gmdate(DATE_ATOM, $staleCheckNow - 30)]],
    'a self-update status has an unknown state' => ['status' => ['state' => 'unknown', 'finished_at' => $recheckOldFinish]],
    'a failed self-update finished less than an hour ago' => ['status' => ['state' => 'failed', 'finished_at' => $recheckRecentFinish]],
    'a successful self-update finished less than an hour ago' => ['status' => ['state' => 'succeeded', 'finished_at' => $recheckRecentFinish]],
    'a finished self-update has only a recent update time' => ['status' => ['state' => 'failed', 'finished_at' => null, 'updated_at' => $recheckRecentFinish]],
    'the page tried a recheck one minute ago' => ['lastAttemptAt' => gmdate(DATE_ATOM, $staleCheckNow - 60)],
    'the page tried a recheck just under 15 minutes ago' => ['lastAttemptAt' => gmdate(DATE_ATOM, $staleCheckNow - 899)],
];

foreach ($recheckSkips as $recheckSkipReason => $recheckSkipArguments) {
    assertUpdateSame(
        false,
        UpdateManager::shouldRecheckOnLoad(...($recheckSkipArguments + $recheckArguments)),
        sprintf('A page load must not recheck when %s.', $recheckSkipReason),
    );
}

assertUpdateSame(
    true,
    UpdateManager::RELEASE_METADATA_TIMEOUT_SECONDS < UpdateManager::RECHECK_TIMEOUT_SECONDS,
    'A release lookup must give up before the About tab stops its recheck, so the failure is saved.',
);
assertUpdateSame(
    6,
    UpdateManager::RELEASE_METADATA_TIMEOUT_SECONDS,
    'A release lookup must give up after 6 seconds, leaving the 10-second About tab recheck time to save the failure.',
);

$actionStoppedStatus = ['state' => 'running', 'version' => '2.1.0', 'finished_at' => null, 'updated_at' => $recheckOldFinish];
$actionCases = [
    'an install stopped partway while a newer release is offered' => [
        'status' => $actionStoppedStatus,
        'updateAvailable' => true,
        'expected' => ['updateTo' => false, 'checkNow' => true],
    ],
    'an install stopped partway and no newer release is known' => [
        'status' => $actionStoppedStatus,
        'updateAvailable' => false,
        'expected' => ['updateTo' => false, 'checkNow' => true],
    ],
    'a live install is slow or waiting and still holds the release lock' => [
        'status' => $actionStoppedStatus,
        'updateAvailable' => true,
        'releaseLockFree' => false,
        'expected' => ['updateTo' => false, 'checkNow' => false],
    ],
    'a live install is slow or waiting, holds the release lock, and no newer release is known' => [
        'status' => $actionStoppedStatus,
        'updateAvailable' => false,
        'releaseLockFree' => false,
        'expected' => ['updateTo' => false, 'checkNow' => false],
    ],
    'an install saved progress less than a minute ago' => [
        'status' => ['state' => 'running', 'version' => '2.1.0', 'finished_at' => null, 'updated_at' => gmdate(DATE_ATOM, $staleCheckNow - 30)],
        'updateAvailable' => true,
        'expected' => ['updateTo' => false, 'checkNow' => false],
    ],
    'no install has run and a newer release is offered' => [
        'status' => null,
        'updateAvailable' => true,
        'expected' => ['updateTo' => true, 'checkNow' => false],
    ],
    'no install has run and the package is current' => [
        'status' => null,
        'updateAvailable' => false,
        'expected' => ['updateTo' => false, 'checkNow' => true],
    ],
    'an install just succeeded' => [
        'status' => ['state' => 'succeeded', 'finished_at' => $recheckRecentFinish],
        'updateAvailable' => true,
        'expected' => ['updateTo' => false, 'checkNow' => true],
    ],
    'an install failed' => [
        'status' => ['state' => 'failed', 'finished_at' => $recheckRecentFinish],
        'updateAvailable' => true,
        'expected' => ['updateTo' => true, 'checkNow' => false],
    ],
];

foreach ($actionCases as $actionReason => $actionCase) {
    assertUpdateSame(
        $actionCase['expected'],
        UpdateManager::updateActions(
            $actionCase['status'],
            $actionCase['updateAvailable'],
            $actionCase['releaseLockFree'] ?? true,
            $staleCheckNow,
        ),
        sprintf('The About tab must show the right update buttons when %s.', $actionReason),
    );
}

$displayStoppedStatus = $actionStoppedStatus + ['message' => 'Downloading version 2.1.0 and its checksum data.'];
$displayFreshStatus = ['state' => 'running', 'version' => '2.1.0', 'finished_at' => null, 'updated_at' => gmdate(DATE_ATOM, $staleCheckNow - 30)];
$displayFailedStatus = ['state' => 'failed', 'message' => 'The package checksum did not match.', 'finished_at' => $recheckOldFinish];
$displayCases = [
    'a stopped install no longer holds the release lock' => [
        'status' => $displayStoppedStatus,
        'releaseLockFree' => true,
        'expected' => ['state' => 'failed', 'message' => 'The update stopped before it finished.'] + $displayStoppedStatus,
    ],
    'a live install that saved no recent progress still holds the release lock' => [
        'status' => $displayStoppedStatus,
        'releaseLockFree' => false,
        'expected' => $displayStoppedStatus,
    ],
    'an install saved progress less than a minute ago' => [
        'status' => $displayFreshStatus,
        'releaseLockFree' => true,
        'expected' => $displayFreshStatus,
    ],
    'an install already failed' => [
        'status' => $displayFailedStatus,
        'releaseLockFree' => true,
        'expected' => $displayFailedStatus,
    ],
    'no install has run' => [
        'status' => null,
        'releaseLockFree' => true,
        'expected' => null,
    ],
];

foreach ($displayCases as $displayReason => $displayCase) {
    assertUpdateSame(
        $displayCase['expected'],
        UpdateManager::statusForDisplay($displayCase['status'], $displayCase['releaseLockFree'], $staleCheckNow),
        sprintf('The About tab must show the right install status when %s.', $displayReason),
    );
}

// With update checks set to Never, no scheduled or page-load check runs, so
// Check Now is the only way to clear an install that stopped partway.
assertUpdateSame(
    false,
    UpdateManager::shouldRecheckOnLoad(...(['status' => $actionStoppedStatus, 'checkFrequency' => 'never'] + $recheckArguments)),
    'With update checks set to Never, a page load must not recheck.',
);
assertUpdateSame(
    true,
    UpdateManager::updateActions($actionStoppedStatus, true, true, $staleCheckNow)['checkNow'],
    'With update checks set to Never, a stopped install must still offer Check Now.',
);
assertUpdateSame(true, UpdateManager::isStaleRunningStatus($actionStoppedStatus, $staleCheckNow), 'A running status without progress for over a minute must count as stopped.');
assertUpdateSame(
    false,
    UpdateManager::isStaleRunningStatus(['state' => 'running', 'updated_at' => gmdate(DATE_ATOM, $staleCheckNow - 30)], $staleCheckNow),
    'A running status that saved progress 30 seconds ago must count as live.',
);
assertUpdateSame(
    true,
    UpdateManager::isStaleRunningStatus(['state' => 'running', 'started_at' => $recheckOldFinish], $staleCheckNow),
    'A running status without a progress time must fall back to an old start time.',
);
assertUpdateSame(
    false,
    UpdateManager::isStaleRunningStatus(['state' => 'running', 'started_at' => gmdate(DATE_ATOM, $staleCheckNow - 30)], $staleCheckNow),
    'A running status without a progress time must fall back to a recent start time.',
);
assertUpdateSame(900, UpdateManager::RECHECK_RETRY_SECONDS, 'Page loads must wait 15 minutes after a recheck attempt.');
assertUpdateSame(
    2 * UpdateManager::RELEASE_LOCK_WAIT_SECONDS,
    UpdateManager::STALE_RUNNING_STATUS_SECONDS,
    'A running status must count as stopped only after twice the release-lock wait.',
);

assertUpdateSame(0, UpdateManager::releaseLockWaitSeconds(true), 'A page-load check must not wait for another check or install.');
assertUpdateSame(30, UpdateManager::releaseLockWaitSeconds(false), 'Scheduled checks and Check Now must keep waiting for the release lock.');

$recheckAttemptDirectory = makeUpdateTestDirectory();

try {
    $recheckAttemptPath = $recheckAttemptDirectory . '/page-recheck.json';

    assertUpdateSame(null, UpdateManager::readRecheckAttempt($recheckAttemptPath), 'A page that never rechecked must have no attempt time.');

    UpdateManager::recordRecheckAttempt($staleCheckNow, $recheckAttemptPath);

    $recordedAttempt = UpdateManager::readRecheckAttempt($recheckAttemptPath);

    assertUpdateSame(gmdate(DATE_ATOM, $staleCheckNow), $recordedAttempt, 'A page-load attempt must save its start time.');
    assertUpdateSame(
        false,
        UpdateManager::shouldRecheckOnLoad(...(['lastAttemptAt' => $recordedAttempt] + $recheckArguments)),
        'A saved attempt must stop the next page load from rechecking right away.',
    );

    file_put_contents($recheckAttemptPath, 'not json');

    assertUpdateSame(null, UpdateManager::readRecheckAttempt($recheckAttemptPath), 'An unreadable attempt file must count as no attempt.');
} finally {
    removeUpdateTestDirectory($recheckAttemptDirectory);
}

$temporaryCleanupDirectory = makeUpdateTestDirectory();
$temporaryCleanupOutsideDirectory = makeUpdateTestDirectory();

try {
    $temporaryCleanupOldTime = time() - UpdateManager::TEMPORARY_FILE_MAX_AGE_SECONDS - 60;
    $temporaryCleanupOld = $temporaryCleanupDirectory . '/.update-Ab12Cd';
    $temporaryCleanupRecent = $temporaryCleanupDirectory . '/.update-Ef34Gh';
    $temporaryCleanupLive = $temporaryCleanupDirectory . '/updates.json';
    $temporaryCleanupUnrelated = $temporaryCleanupDirectory . '/notes.update-Ij56Kl';
    $temporaryCleanupOddName = $temporaryCleanupDirectory . '/.update-old.json';
    $temporaryCleanupFolder = $temporaryCleanupDirectory . '/.update-Mn78Op';
    $temporaryCleanupLink = $temporaryCleanupDirectory . '/.update-Qr90St';
    $temporaryCleanupLinkTarget = $temporaryCleanupOutsideDirectory . '/target.json';
    $temporaryCleanupFiles = [
        $temporaryCleanupOld,
        $temporaryCleanupRecent,
        $temporaryCleanupLive,
        $temporaryCleanupUnrelated,
        $temporaryCleanupOddName,
        $temporaryCleanupLinkTarget,
    ];
    $temporaryCleanupOldPaths = [
        $temporaryCleanupOld,
        $temporaryCleanupLive,
        $temporaryCleanupUnrelated,
        $temporaryCleanupOddName,
        $temporaryCleanupFolder,
        $temporaryCleanupLinkTarget,
    ];

    foreach ($temporaryCleanupFiles as $temporaryCleanupFile) {
        file_put_contents($temporaryCleanupFile, '{}');
    }

    mkdir($temporaryCleanupFolder, 0700);
    symlink($temporaryCleanupLinkTarget, $temporaryCleanupLink);

    foreach ($temporaryCleanupOldPaths as $temporaryCleanupOldPath) {
        touch($temporaryCleanupOldPath, $temporaryCleanupOldTime);
    }

    UpdateManager::recordRecheckAttempt(time(), $temporaryCleanupDirectory . '/page-recheck.json');

    assertUpdateSame(false, file_exists($temporaryCleanupOld), 'Saving update state must remove a temp file left for more than an hour.');
    assertUpdateSame(true, file_exists($temporaryCleanupRecent), 'Saving update state must keep a recent temp file that another write may still use.');
    assertUpdateSame(true, file_exists($temporaryCleanupLive), 'Saving update state must never remove a live update file.');
    assertUpdateSame(true, file_exists($temporaryCleanupUnrelated), 'Saving update state must only remove files that start with the temp prefix.');
    assertUpdateSame(true, file_exists($temporaryCleanupOddName), 'Saving update state must only remove names that match the temp file pattern.');
    assertUpdateSame(true, is_dir($temporaryCleanupFolder), 'Saving update state must never remove a folder.');
    assertUpdateSame(true, is_link($temporaryCleanupLink), 'Saving update state must never remove a link.');
    assertUpdateSame(true, file_exists($temporaryCleanupLinkTarget), 'Saving update state must never remove a file outside its folder.');
    assertUpdateSame(true, file_exists($temporaryCleanupDirectory . '/page-recheck.json'), 'Saving update state must still write its file.');
} finally {
    @unlink($temporaryCleanupDirectory . '/.update-Qr90St');
    @rmdir($temporaryCleanupDirectory . '/.update-Mn78Op');
    removeUpdateTestDirectory($temporaryCleanupDirectory);
    removeUpdateTestDirectory($temporaryCleanupOutsideDirectory);
}

$pageLoadLockDirectory = makeUpdateTestDirectory();
$pageLoadHeldLock = new FileLock($pageLoadLockDirectory . '/release.lock');
$pageLoadWaitingLock = new FileLock($pageLoadLockDirectory . '/release.lock');

try {
    assertUpdateSame(true, $pageLoadHeldLock->acquire(), 'The simulated check must own the release lock.');

    $pageLoadLockStartedAt = microtime(true);

    assertUpdateSame(
        false,
        $pageLoadWaitingLock->acquire(UpdateManager::releaseLockWaitSeconds(true)),
        'A page-load check must skip while another check holds the release lock.',
    );
    assertUpdateSame(
        true,
        microtime(true) - $pageLoadLockStartedAt < 1,
        'A page-load check must give up on a held release lock at once.',
    );
} finally {
    $pageLoadWaitingLock->release();
    $pageLoadHeldLock->release();
    removeUpdateTestDirectory($pageLoadLockDirectory);
}

$probeLockDirectory = makeUpdateTestDirectory();
$probeLockPath = $probeLockDirectory . '/release.lock';
$probeHeldLock = new FileLock($probeLockPath);

try {
    assertUpdateSame(true, UpdateManager::isReleaseLockFree($probeLockPath), 'The About tab must see a free release lock as free.');
    assertUpdateSame(true, $probeHeldLock->acquire(), 'Checking the release lock must not keep it.');

    $probeLockStartedAt = microtime(true);

    assertUpdateSame(false, UpdateManager::isReleaseLockFree($probeLockPath), 'The About tab must see a release lock held by an install as held.');
    assertUpdateSame(true, microtime(true) - $probeLockStartedAt < 1, 'Checking a held release lock must not wait.');
    assertUpdateSame(
        false,
        @UpdateManager::isReleaseLockFree($probeLockDirectory . '/missing/release.lock'),
        'A release lock that cannot be opened must count as held, so a live install is never shown as stopped.',
    );
} finally {
    $probeHeldLock->release();
    removeUpdateTestDirectory($probeLockDirectory);
}

$noticeState = [
    'notified_version' => null,
];
$manualNoticeState = UpdateManager::synchronizeNotice($noticeState, '2.0.1', '2.1.0', true, false);

assertUpdateSame('2.1.0', $manualNoticeState['notified_version'], 'A manual check must record the version as seen.');
assertUpdateSame(0, count($noticeTestFileCalls), 'A manual check must not file a local or remote notice.');

$manualNoticeState = UpdateManager::synchronizeNotice($manualNoticeState, '2.0.1', '2.1.0', true, true);

assertUpdateSame(0, count($noticeTestFileCalls), 'A later scheduled check must not announce the manually seen version.');

$noticeState = UpdateManager::synchronizeNotice($noticeState, '2.0.1', '2.1.0', false, true);

assertUpdateSame('2.1.0', $noticeState['notified_version'], 'The noticed version must be persisted.');
assertUpdateSame(1, count($noticeTestFileCalls), 'A new version must create one notice.');
assertUpdateSame(
    'IPv6 Prefix Updater 2.1.0 is available.',
    $noticeTestFileCalls[0]['notice'],
    'The bell notice must use plain localized package and version text.',
);
assertUpdateSame('IPv6 Prefix Updater', $noticeTestFileCalls[0]['category'], 'The notice category must be the package name.');
assertUpdateSame(true, $noticeTestFileCalls[0]['localOnly'], 'Remote notifications must be off by default.');
assertUpdateSame(UpdateManager::ABOUT_PAGE, $noticeTestFileCalls[0]['url'], 'The notice must link to the About tab.');

$noticeState = UpdateManager::synchronizeNotice($noticeState, '2.0.1', '2.1.0', true, true);
assertUpdateSame(1, count($noticeTestFileCalls), 'The same version must not create a duplicate notice.');

$noticeState = UpdateManager::synchronizeNotice($noticeState, '2.0.1', '2.2.0', true, true);
assertUpdateSame(2, count($noticeTestFileCalls), 'A later version must create one new notice.');
assertUpdateSame(false, $noticeTestFileCalls[1]['localOnly'], 'The opt-in must allow pfSense remote notifications.');

UpdateManager::synchronizeNotice($noticeState, '2.2.0', '2.2.0', true, true);
assertUpdateSame(
    UpdateManager::NOTICE_ID,
    $noticeTestCloseCalls[array_key_last($noticeTestCloseCalls)],
    'The notice must close when the installed version is current.',
);

$pageLoadNoticeCount = count($noticeTestFileCalls);
$pageLoadNoticeState = [
    'notified_version' => '2.0.9',
];
$pageLoadNoticeState = UpdateManager::synchronizeNotice($pageLoadNoticeState, '2.0.1', '2.4.0', true, false, false);

assertUpdateSame('2.0.9', $pageLoadNoticeState['notified_version'], 'A page-load check must leave the notified version alone.');
assertUpdateSame($pageLoadNoticeCount, count($noticeTestFileCalls), 'A page-load check must file no notice.');

$pageLoadNoticeState = UpdateManager::synchronizeNotice($pageLoadNoticeState, '2.0.1', '2.4.0', true, true);

assertUpdateSame($pageLoadNoticeCount + 1, count($noticeTestFileCalls), 'The scheduled check must still raise the bell for a version first seen on a page load.');
assertUpdateSame(
    'IPv6 Prefix Updater 2.4.0 is available.',
    $noticeTestFileCalls[$pageLoadNoticeCount]['notice'] ?? null,
    'The scheduled notice must name the version first seen on a page load.',
);
assertUpdateSame(
    false,
    $noticeTestFileCalls[$pageLoadNoticeCount]['localOnly'] ?? null,
    'The scheduled check must still send the remote notice for a version first seen on a page load.',
);
assertUpdateSame('2.4.0', $pageLoadNoticeState['notified_version'], 'The scheduled check must then mark the version as notified.');

$digestPath = tempnam(sys_get_temp_dir(), 'ipv6-prefix-updater-digest-');

if ($digestPath === false) {
    throw new RuntimeException('Could not create the digest test file.');
}

file_put_contents($digestPath, 'package payload');
$digest = 'sha256:' . hash_file('sha256', $digestPath);

assertUpdateSame(true, UpdateManager::verifyDigest($digestPath, $digest), 'A matching SHA-256 digest must pass.');
assertUpdateSame(
    false,
    UpdateManager::verifyDigest($digestPath, 'sha256:' . str_repeat('0', 64)),
    'A package with a mismatched SHA-256 digest must be refused.',
);
$checksumAssetName = 'pfSense-pkg-Ipv6PrefixUpdater-2.1.0.pkg.sha256';
$checksumRelease = [
    'version' => '2.1.0',
    'assets' => [
        [
            'name' => 'pfSense-pkg-Ipv6PrefixUpdater-2.1.0.pkg',
            'url' => GitHubReleaseSource::DOWNLOAD_PREFIX . 'v2.1.0/pfSense-pkg-Ipv6PrefixUpdater-2.1.0.pkg',
            'digest' => null,
        ],
        [
            'name' => $checksumAssetName,
            'url' => GitHubReleaseSource::DOWNLOAD_PREFIX . 'v2.1.0/' . $checksumAssetName,
            'digest' => null,
        ],
    ],
];
$checksumAssets = UpdateManager::selectUpdateAssets($checksumRelease);
$checksumHash = hash_file('sha256', $digestPath);

assertUpdateSame(null, $checksumAssets['digest'], 'A release without an API digest must use the checksum fallback.');
assertUpdateSame(
    $checksumAssetName,
    $checksumAssets['checksum']['name'],
    'The fallback must select the same-release package checksum asset.',
);
assertUpdateSame(
    'sha256:' . $checksumHash,
    UpdateManager::checksumDigest($checksumHash . PHP_EOL),
    'A hash-only .sha256 file must produce the expected digest.',
);
assertUpdateSame(
    true,
    UpdateManager::verifyDigest($digestPath, (string) UpdateManager::checksumDigest($checksumHash . PHP_EOL)),
    'The .sha256 fallback digest must verify the package.',
);
assertUpdateSame(
    null,
    UpdateManager::checksumDigest($checksumHash . '  package.pkg'),
    'A checksum file with extra fields must fail closed.',
);

$signingFixturesDirectory = __DIR__ . '/fixtures/release-signing';
$packageFixturePath = $signingFixturesDirectory . '/pfSense-pkg-Ipv6PrefixUpdater-9.9.9.pkg';
$signatureFixturePath = $packageFixturePath . '.sig';
$keyBSignatureFixturePath = $packageFixturePath . '.key-b.sig';
$wrongNamespaceSignatureFixturePath = $packageFixturePath . '.wrong-namespace.sig';
$keyAFixturePath = $signingFixturesDirectory . '/release-signing-a.pub';
$keyBFixturePath = $signingFixturesDirectory . '/release-signing-b.pub';
$keyA = UpdateManager::readSigningKeys($keyAFixturePath)[0];
$keyB = UpdateManager::readSigningKeys($keyBFixturePath)[0];
$signingTestDirectory = makeUpdateTestDirectory();

try {
    assertUpdateSame(
        [],
        UpdateManager::readSigningKeys($signingTestDirectory . '/missing.pub'),
        'A missing release signing key file must keep unsigned updates compatible.',
    );

    $commentOnlyPath = $signingTestDirectory . '/comments.pub';

    file_put_contents($commentOnlyPath, "# Comment\n\n  # Indented comment\n");

    assertUpdateSame(
        [],
        UpdateManager::readSigningKeys($commentOnlyPath),
        'A comment-only release signing key file must contain no trusted keys.',
    );
    assertUpdateSame(
        [$keyA],
        UpdateManager::readSigningKeys($keyAFixturePath),
        'One valid release signing key must return its base64 key data.',
    );

    $twoKeysPath = $signingTestDirectory . '/two-keys.pub';
    $twoKeysContents = "# First key\r\n\r\n"
        . "ssh-ed25519 $keyA first key\r\n"
        . "  # Between keys\r\n"
        . "ssh-ed25519 $keyB second key\r\n";

    file_put_contents($twoKeysPath, $twoKeysContents);

    assertUpdateSame(
        [$keyA, $keyB],
        UpdateManager::readSigningKeys($twoKeysPath),
        'CRLF, comments, and two valid release signing keys must be accepted.',
    );

    $malformedKeyPath = $signingTestDirectory . '/malformed.pub';

    file_put_contents($malformedKeyPath, 'ssh-rsa invalid' . PHP_EOL);

    assertUpdateFailure(
        static fn (): array => UpdateManager::readSigningKeys($malformedKeyPath),
        'The installed release signing key file is unreadable or malformed, so the update wasn\'t installed.',
    );

    $shortKeyPath = $signingTestDirectory . '/short-key.pub';

    file_put_contents($shortKeyPath, 'ssh-ed25519 ' . substr($keyA, 0, -1) . PHP_EOL);

    assertUpdateFailure(
        static fn (): array => UpdateManager::readSigningKeys($shortKeyPath),
        'The installed release signing key file is unreadable or malformed, so the update wasn\'t installed.',
    );

    $expectedAllowedSigners = UpdateManager::PACKAGE_NAME
        . ' namespaces="'
        . UpdateManager::PACKAGE_NAME
        . '" ssh-ed25519 '
        . $keyA
        . "\n"
        . UpdateManager::PACKAGE_NAME
        . ' namespaces="'
        . UpdateManager::PACKAGE_NAME
        . '" ssh-ed25519 '
        . $keyB
        . "\n";

    assertUpdateSame(
        $expectedAllowedSigners,
        UpdateManager::allowedSignersContent([$keyA, $keyB]),
        'Allowed signers content must restrict every key to the package namespace.',
    );

    $successfulStub = writeUpdateSshKeygenStub($signingTestDirectory, 'ssh-keygen-success', 0);
    $stubManager = new UpdateManager(
        installedVersion: '9.9.8',
        signingKeysFile: $keyAFixturePath,
        sshKeygenCommand: $successfulStub['command'],
    );

    $stubManager->verifyReleaseSignature(
        $packageFixturePath,
        $signatureFixturePath,
        [$keyA],
        $signingTestDirectory,
    );

    $expectedStubArguments = implode(PHP_EOL, [
        '-Y',
        'verify',
        '-f',
        $signingTestDirectory . '/allowed_signers',
        '-I',
        UpdateManager::PACKAGE_NAME,
        '-n',
        UpdateManager::PACKAGE_NAME,
        '-s',
        $signatureFixturePath,
    ]) . PHP_EOL;

    assertUpdateSame(
        $expectedStubArguments,
        file_get_contents($successfulStub['arguments']),
        'Signature verification must pass the exact ssh-keygen argument vector.',
    );
    assertUpdateSame(
        file_get_contents($packageFixturePath),
        file_get_contents($successfulStub['stdin']),
        'Signature verification must stream the downloaded package bytes to ssh-keygen.',
    );
    assertUpdateSame(
        0600,
        fileperms($signingTestDirectory . '/allowed_signers') & 0777,
        'The generated allowed-signers file must use private permissions.',
    );

    $failingStub = writeUpdateSshKeygenStub($signingTestDirectory, 'ssh-keygen-failure', 1);
    $failingStubManager = new UpdateManager(
        installedVersion: '9.9.8',
        signingKeysFile: $keyAFixturePath,
        sshKeygenCommand: $failingStub['command'],
    );

    assertUpdateFailure(
        static function () use (
            $failingStubManager,
            $packageFixturePath,
            $signatureFixturePath,
            $keyA,
            $signingTestDirectory,
        ): void {
            $failingStubManager->verifyReleaseSignature(
                $packageFixturePath,
                $signatureFixturePath,
                [$keyA],
                $signingTestDirectory,
            );
        },
        'The release signature doesn\'t match this package\'s signing key, so the update wasn\'t installed.',
    );
    assertUpdateSame(
        $expectedStubArguments,
        file_get_contents($failingStub['arguments']),
        'A failed signature check must use the exact ssh-keygen argument vector.',
    );
    assertUpdateSame(
        file_get_contents($packageFixturePath),
        file_get_contents($failingStub['stdin']),
        'A failed signature check must still stream the package bytes to ssh-keygen.',
    );

    $missingToolManager = new UpdateManager(
        installedVersion: '9.9.8',
        signingKeysFile: $keyAFixturePath,
        sshKeygenCommand: $signingTestDirectory . '/missing-ssh-keygen',
    );

    assertUpdateFailure(
        static function () use (
            $missingToolManager,
            $packageFixturePath,
            $signatureFixturePath,
            $keyA,
            $signingTestDirectory,
        ): void {
            $missingToolManager->verifyReleaseSignature(
                $packageFixturePath,
                $signatureFixturePath,
                [$keyA],
                $signingTestDirectory,
            );
        },
        'The required ssh-keygen signature verification tool is unavailable, so the update wasn\'t installed.',
    );

    $realSshKeygen = findUpdateSshKeygen();

    if ($realSshKeygen === null) {
        throw new RuntimeException('ssh-keygen is required to verify real release signature fixtures.');
    }

    $realSignatureManager = new UpdateManager(
        installedVersion: '9.9.8',
        signingKeysFile: $keyAFixturePath,
        sshKeygenCommand: $realSshKeygen,
    );

    $realSignatureManager->verifyReleaseSignature(
        $packageFixturePath,
        $signatureFixturePath,
        [$keyA],
        $signingTestDirectory,
    );

    assertUpdateFailure(
        static function () use (
            $realSignatureManager,
            $packageFixturePath,
            $keyBSignatureFixturePath,
            $keyA,
            $signingTestDirectory,
        ): void {
            $realSignatureManager->verifyReleaseSignature(
                $packageFixturePath,
                $keyBSignatureFixturePath,
                [$keyA],
                $signingTestDirectory,
            );
        },
        'The release signature doesn\'t match this package\'s signing key, so the update wasn\'t installed.',
    );
    assertUpdateFailure(
        static function () use (
            $realSignatureManager,
            $packageFixturePath,
            $wrongNamespaceSignatureFixturePath,
            $keyA,
            $signingTestDirectory,
        ): void {
            $realSignatureManager->verifyReleaseSignature(
                $packageFixturePath,
                $wrongNamespaceSignatureFixturePath,
                [$keyA],
                $signingTestDirectory,
            );
        },
        'The release signature doesn\'t match this package\'s signing key, so the update wasn\'t installed.',
    );

    $tamperedPackagePath = $signingTestDirectory . '/tampered.pkg';
    $packageFixtureContents = file_get_contents($packageFixturePath);

    file_put_contents($tamperedPackagePath, $packageFixtureContents . 'tampered');

    assertUpdateFailure(
        static function () use (
            $realSignatureManager,
            $tamperedPackagePath,
            $signatureFixturePath,
            $keyA,
            $signingTestDirectory,
        ): void {
            $realSignatureManager->verifyReleaseSignature(
                $tamperedPackagePath,
                $signatureFixturePath,
                [$keyA],
                $signingTestDirectory,
            );
        },
        'The release signature doesn\'t match this package\'s signing key, so the update wasn\'t installed.',
    );
} finally {
    removeUpdateTestDirectory($signingTestDirectory);
}

$missingChecksumRelease = $checksumRelease;
$missingChecksumRelease['assets'] = [$checksumRelease['assets'][0]];

assertUpdateFailure(
    static fn (): array => UpdateManager::selectUpdateAssets($missingChecksumRelease),
    'The release provides neither a GitHub SHA-256 digest nor the required checksum asset '
        . $checksumAssetName
        . '. The installed version was kept.',
);

@unlink($digestPath);

$lockTestDirectory = makeUpdateTestDirectory();
$packageLockPath = $lockTestDirectory . '/ipv6-prefix-updater.lock';
$releaseLockPath = $lockTestDirectory . '/ipv6-prefix-updater-release.lock';
$lockStatusPath = $lockTestDirectory . '/update-status.json';
$packageLockOwner = new FileLock($packageLockPath);
$checkReleaseLock = new FileLock($releaseLockPath);
$releaseLockOwner = new FileLock($releaseLockPath);
$releaseLockContender = new FileLock($releaseLockPath);
$selfUpdateReleaseLock = new FileLock($releaseLockPath);
$selfUpdatePackageLock = new FileLock($packageLockPath);

try {
    assertUpdateSame(true, $packageLockOwner->acquire(), 'The prefix task must own the package lock for concurrency tests.');
    assertUpdateSame(
        true,
        $checkReleaseLock->acquire(0),
        'A release check must acquire its separate lock while the package lock is held.',
    );

    $checkReleaseLock->release();

    assertUpdateSame(true, $releaseLockOwner->acquire(), 'The first release operation must acquire the release lock.');
    assertUpdateSame(
        false,
        $releaseLockContender->acquire(0),
        'A second release operation must stop after its injected zero-second wait.',
    );
    assertUpdateSame(
        'An update check or install is already running.',
        Translator::translate('release_operation_running'),
        'A busy release lock must report the release-operation message.',
    );

    $releaseLockOwner->release();

    UpdateManager::queueSelfUpdate('2.2.0', $lockStatusPath);

    assertUpdateSame(true, $selfUpdateReleaseLock->acquire(), 'A self-update must acquire the release lock first.');
    assertUpdateSame(
        false,
        $selfUpdatePackageLock->acquire(0),
        'A self-update must wait on a package lock held by the prefix task.',
    );

    UpdateManager::markQueuedSelfUpdateWaiting($lockStatusPath);

    $waitingStatus = UpdateManager::readStatusState($lockStatusPath, '2.1.0');

    assertUpdateSame('running', $waitingStatus['state'] ?? null, 'The queued self-update must remain running while it waits.');
    assertUpdateSame(
        'Waiting for the running prefix update to finish.',
        $waitingStatus['message'] ?? null,
        'The About tab must show that the self-update is waiting for the prefix task.',
    );
    assertUpdateSame(
        false,
        $selfUpdatePackageLock->acquire(0),
        'The injected zero-second package-lock wait must expire while the prefix task still owns the lock.',
    );

    $taskStillRunningMessage = Translator::translate('update_task_still_running');

    UpdateManager::failQueuedSelfUpdate($taskStillRunningMessage, $lockStatusPath);

    $failedWaitingStatus = UpdateManager::readStatusState($lockStatusPath, '2.1.0');

    assertUpdateSame('failed', $failedWaitingStatus['state'] ?? null, 'A timed-out self-update wait must fail the queued job.');
    assertUpdateSame(
        'A prefix update is still running. Try again when it finishes.',
        $failedWaitingStatus['message'] ?? null,
        'The timed-out self-update wait must report the running prefix task.',
    );
} finally {
    $selfUpdatePackageLock->release();
    $selfUpdateReleaseLock->release();
    $releaseLockContender->release();
    $releaseLockOwner->release();
    $checkReleaseLock->release();
    $packageLockOwner->release();

    removeUpdateTestDirectory($lockTestDirectory);
}

$statusTestDirectory = makeUpdateTestDirectory();
$statusTestPath = $statusTestDirectory . '/update-status.json';

try {
    UpdateManager::queueSelfUpdate('2.2.0', $statusTestPath);

    $runningStatus = UpdateManager::readStatusState($statusTestPath, '2.1.0');

    assertUpdateSame('running', $runningStatus['state'] ?? null, 'An install must stay running until pfSense reports the new version.');

    $settledStatus = UpdateManager::readStatusState($statusTestPath, 'v2.2.0');

    assertUpdateSame('succeeded', $settledStatus['state'] ?? null, 'A running install must settle once pfSense reports its version.');
    assertUpdateSame('2.2.0', $settledStatus['version'] ?? null, 'The settled status must keep the installed version.');
    assertUpdateSame(true, is_string($settledStatus['finished_at'] ?? null), 'The settled status must record when it finished.');

    $savedStatus = UpdateManager::readStatusState($statusTestPath, '2.1.0');

    assertUpdateSame('succeeded', $savedStatus['state'] ?? null, 'The settled status must be saved for later reads.');
} finally {
    removeUpdateTestDirectory($statusTestDirectory);
}

$fakeHttpClient = new FakeHttpClient();
$fakeHttpClient->getResponse['body'] = $releaseJson;
$gitHubReleaseSource = new GitHubReleaseSource(httpClient: $fakeHttpClient);
$latestRelease = $gitHubReleaseSource->fetchLatestRelease();

assertUpdateSame('2.1.0', $latestRelease['version'], 'The GitHub source must return the parsed latest release.');
assertUpdateSame(
    [
        'url' => GitHubReleaseSource::RELEASES_API,
        'headers' => [
            'Accept: application/vnd.github+json',
            'X-GitHub-Api-Version: 2022-11-28',
        ],
    ],
    $fakeHttpClient->requests[0],
    'The latest release must come from the GitHub latest-release endpoint with GitHub API headers.',
);

$gitHubReleaseSource->fetchRelease('2.1.0');

assertUpdateSame(
    GitHubReleaseSource::RELEASE_TAG_API_PREFIX . 'v2.1.0',
    $fakeHttpClient->requests[1]['url'],
    'A pinned release must come from the release-by-tag endpoint.',
);
assertUpdateSame(
    [
        UpdateManager::RELEASE_METADATA_TIMEOUT_SECONDS,
        UpdateManager::RELEASE_METADATA_TIMEOUT_SECONDS,
    ],
    $fakeHttpClient->getTimeouts,
    'Release lookups must ask for the shorter release metadata time limit.',
);

$fakeHttpClient->getResponse['status'] = 404;

try {
    $gitHubReleaseSource->fetchRelease('9.9.9');

    throw new RuntimeException('A missing pinned release must be definitive.');
} catch (ReleasePinUnavailableException $releasePinUnavailableException) {
    assertUpdateSame(
        Translator::translate('update_http_failed', [404]),
        $releasePinUnavailableException->getMessage(),
        'A missing pinned release must report its HTTP status.',
    );
}

$fakeHttpClient->getResponse['status'] = 403;

assertUpdateFailure(
    static fn (): array => $gitHubReleaseSource->fetchLatestRelease(),
    Translator::translate('update_rate_limited'),
);

$fakeHttpClient->getResponse = [
    'initialized' => true,
    'status' => 0,
    'body' => false,
    'error' => 'Could not resolve host',
];

assertUpdateFailure(
    static fn (): array => $gitHubReleaseSource->fetchLatestRelease(),
    Translator::translate('update_check_failed_detail', ['Could not resolve host']),
);

$fakeHttpClient->getResponse['initialized'] = false;

assertUpdateFailure(
    static fn (): array => $gitHubReleaseSource->fetchLatestRelease(),
    Translator::translate('update_check_failed_transport'),
);

$downloadTestDirectory = makeUpdateTestDirectory();

try {
    $downloadPath = $downloadTestDirectory . '/package.pkg';
    $fakeHttpClient->downloadBody = 'package-bytes';

    $gitHubReleaseSource->downloadAsset('https://downloads.example.test/package.pkg', $downloadPath, 1024);

    assertUpdateSame('package-bytes', file_get_contents($downloadPath), 'A downloaded asset must be written to its private path.');
    assertUpdateSame(0600, fileperms($downloadPath) & 0777, 'A downloaded asset must be owner-only.');
    assertUpdateSame(
        ['Accept: application/octet-stream'],
        $fakeHttpClient->requests[count($fakeHttpClient->requests) - 1]['headers'],
        'Asset downloads must ask for the raw file.',
    );

    $fakeHttpClient->downloadResponse['too_large'] = true;

    assertUpdateFailure(
        static function () use ($gitHubReleaseSource, $downloadPath): void {
            $gitHubReleaseSource->downloadAsset('https://downloads.example.test/package.pkg', $downloadPath, 4);
        },
        Translator::translate('update_download_too_large'),
    );
    assertUpdateSame(false, file_exists($downloadPath), 'An oversized download must be removed.');

    $fakeHttpClient->downloadResponse['too_large'] = false;
    $fakeHttpClient->downloadResponse['status'] = 404;

    try {
        $gitHubReleaseSource->downloadAsset('https://downloads.example.test/package.pkg', $downloadPath, 1024, true);

        throw new RuntimeException('A missing required asset must be definitive.');
    } catch (ReleasePinUnavailableException) {
        assertUpdateSame(false, file_exists($downloadPath), 'A missing asset download must be removed.');
    }

    $fakeHttpClient->downloadResponse['status'] = 500;

    assertUpdateFailure(
        static function () use ($gitHubReleaseSource, $downloadPath): void {
            $gitHubReleaseSource->downloadAsset('https://downloads.example.test/package.pkg', $downloadPath, 1024);
        },
        Translator::translate('update_download_failed_detail', ['500']),
    );
} finally {
    removeUpdateTestDirectory($downloadTestDirectory);
}

$fakeReleaseSource = new FakeReleaseSource([
    'tag' => 'v2.1.0',
    'version' => '2.1.0',
    'release_url' => GitHubReleaseSource::RELEASE_PAGE_PREFIX . 'tag/v2.1.0',
    'published_at' => '2026-11-06T12:00:00Z',
    'assets' => [
        [
            'name' => 'pfSense-pkg-Ipv6PrefixUpdater-2.1.0.pkg',
            'url' => 'https://downloads.example.test/releases/v2.1.0/pfSense-pkg-Ipv6PrefixUpdater-2.1.0.pkg',
            'digest' => 'sha256:' . str_repeat('b', 64),
        ],
    ],
]);
$checkTestDirectory = makeUpdateTestDirectory();

try {
    $checkManager = new UpdateManager(
        installedVersion: '2.0.1',
        releaseSource: $fakeReleaseSource,
        updatesFile: $checkTestDirectory . '/updates.json',
        statusFile: $checkTestDirectory . '/update-status.json',
        signingKeysFile: $checkTestDirectory . '/missing.pub',
    );
    $checkState = $checkManager->check(false, false);

    assertUpdateSame(1, $fakeReleaseSource->latestRequests, 'An update check must read the latest release from its source.');
    assertUpdateSame('2.1.0', $checkState['latest_version'], 'An update check must save the source release version.');
    assertUpdateSame('2.1.0', $checkState['notified_version'], 'A check without a notice must still record the seen version.');
    assertUpdateSame(
        $checkState,
        UpdateManager::readUpdatesState($checkTestDirectory . '/updates.json'),
        'An update check must persist the state it returns.',
    );

    $pageLoadCheckManager = new UpdateManager(
        installedVersion: '2.0.1',
        releaseSource: $fakeReleaseSource,
        updatesFile: $checkTestDirectory . '/page-load-updates.json',
        statusFile: $checkTestDirectory . '/update-status.json',
        signingKeysFile: $checkTestDirectory . '/missing.pub',
    );
    $pageLoadCheckState = $pageLoadCheckManager->check(false, false, false);

    assertUpdateSame('2.1.0', $pageLoadCheckState['latest_version'], 'A page-load check must save the source release version.');
    assertUpdateSame(null, $pageLoadCheckState['notified_version'], 'A page-load check must not record the seen version.');
} finally {
    removeUpdateTestDirectory($checkTestDirectory);
}

$hungServer = stream_socket_server('tcp://127.0.0.1:0', $hungServerErrorCode, $hungServerErrorMessage);

if ($hungServer === false) {
    throw new RuntimeException(sprintf('Could not start the unresponsive release server: %s', $hungServerErrorMessage));
}

$hungServerAddress = stream_socket_get_name($hungServer, false);
$hungCheckDirectory = makeUpdateTestDirectory();

try {
    $hungCheckManager = new UpdateManager(
        installedVersion: '2.0.1',
        releaseSource: new GitHubReleaseSource(releasesApi: sprintf('http://%s/releases/latest', $hungServerAddress)),
        updatesFile: $hungCheckDirectory . '/updates.json',
        statusFile: $hungCheckDirectory . '/update-status.json',
    );
    $hungCheckStartedAt = microtime(true);
    $hungCheckFailure = null;

    try {
        $hungCheckManager->check(false, false);
    } catch (RuntimeException $runtimeException) {
        $hungCheckFailure = $runtimeException;
    }

    $hungCheckElapsed = microtime(true) - $hungCheckStartedAt;
    $hungCheckState = UpdateManager::readUpdatesState($hungCheckDirectory . '/updates.json');

    assertUpdateSame(true, $hungCheckFailure instanceof RuntimeException, 'A release lookup that never answers must fail.');
    assertUpdateSame(
        true,
        $hungCheckElapsed < UpdateManager::RECHECK_TIMEOUT_SECONDS,
        sprintf('A release lookup that never answers must give up within the About tab limit, not after %.1f seconds.', $hungCheckElapsed),
    );
    assertUpdateSame(
        true,
        str_starts_with((string) $hungCheckState['last_error'], Translator::translate('update_check_failed_detail', [''])),
        'A timed-out release lookup must save its error.',
    );
    assertUpdateSame(
        false,
        UpdateManager::isCheckStale($hungCheckState['checked_at'], time()),
        'A timed-out release lookup must save its attempt time so page loads back off for an hour.',
    );
} finally {
    fclose($hungServer);
    removeUpdateTestDirectory($hungCheckDirectory);
}

$clearStatusServer = stream_socket_server('tcp://127.0.0.1:0', $clearStatusServerErrorCode, $clearStatusServerErrorMessage);

if ($clearStatusServer === false) {
    throw new RuntimeException(sprintf('Could not reserve a closed release port: %s', $clearStatusServerErrorMessage));
}

// The port is closed again at once, so each check fails fast without a network call.
$clearStatusAddress = stream_socket_get_name($clearStatusServer, false);

fclose($clearStatusServer);

$clearStatusFreshTime = gmdate(DATE_ATOM, time());
$clearStatusCases = [
    'a running install that saved progress just now' => [
        'content' => makeClearStatusContent('running', $clearStatusFreshTime, null),
        'expectedState' => 'running',
        'message' => 'A check must keep the status of an install that saved progress just now.',
    ],
    'a stopped install whose version pfSense already reports as installed' => [
        'content' => makeClearStatusContent('running', $recheckOldFinish, null),
        'installedVersion' => '2.1.0',
        'expectedState' => null,
        'message' => 'A check must not mark an update that finished installing as failed.',
    ],
    'a running install that stopped saving progress' => [
        'content' => makeClearStatusContent('running', $recheckOldFinish, null),
        'expectedState' => 'failed',
        'message' => 'A check must settle a running status left by a crashed install as failed.',
    ],
    'a running install with no progress time' => [
        'content' => json_encode(['state' => 'running', 'version' => '2.1.0'], JSON_THROW_ON_ERROR),
        'expectedState' => 'failed',
        'message' => 'A check must settle a running status without a progress time as failed.',
    ],
    'a succeeded install' => [
        'content' => makeClearStatusContent('succeeded', $recheckOldFinish, $recheckOldFinish),
        'expectedState' => null,
        'message' => 'A check must remove a succeeded self-update status.',
    ],
    'a failed install' => [
        'content' => makeClearStatusContent('failed', $recheckOldFinish, $recheckOldFinish),
        'expectedState' => null,
        'message' => 'A check must remove a failed self-update status.',
    ],
    'an unknown state' => [
        'content' => makeClearStatusContent('paused', $recheckOldFinish, null),
        'expectedState' => null,
        'message' => 'A check must remove a self-update status with an unknown state.',
    ],
    'an unreadable file' => [
        'content' => 'not json',
        'expectedState' => null,
        'message' => 'A check must remove an unreadable self-update status.',
    ],
];

assertUpdateSame(
    'The update stopped before it finished.',
    Translator::translate('update_status_stopped'),
    'A stopped install must have a plain English status message.',
);

foreach ($clearStatusCases as $clearStatusCase) {
    $clearStatusDirectory = makeUpdateTestDirectory();

    try {
        $clearStatusPath = $clearStatusDirectory . '/status.json';
        $clearStatusManager = new UpdateManager(
            installedVersion: $clearStatusCase['installedVersion'] ?? '2.0.1',
            releaseSource: new GitHubReleaseSource(releasesApi: sprintf('http://%s/releases/latest', $clearStatusAddress)),
            updatesFile: $clearStatusDirectory . '/updates.json',
            statusFile: $clearStatusPath,
        );

        file_put_contents($clearStatusPath, $clearStatusCase['content']);

        try {
            $clearStatusManager->check(false, false);
        } catch (RuntimeException) {
            // The closed port makes the check fail; only the status file matters here.
        }

        $clearStatusSaved = file_exists($clearStatusPath)
            ? json_decode((string) file_get_contents($clearStatusPath), true)
            : null;

        assertUpdateSame(
            $clearStatusCase['expectedState'],
            is_array($clearStatusSaved) ? ($clearStatusSaved['state'] ?? null) : null,
            $clearStatusCase['message'],
        );

        if ($clearStatusCase['expectedState'] === 'failed') {
            assertUpdateSame(
                Translator::translate('update_status_stopped'),
                $clearStatusSaved['message'] ?? null,
                'A settled crashed install must say plainly that it stopped.',
            );
            assertUpdateSame('2.1.0', $clearStatusSaved['version'] ?? null, 'A settled crashed install must keep its version.');
            assertUpdateSame(true, is_string($clearStatusSaved['finished_at'] ?? null), 'A settled crashed install must record when it was settled.');

            $clearStatusOriginal = json_decode($clearStatusCase['content'], true);

            assertUpdateSame(
                $clearStatusOriginal['started_at'] ?? $clearStatusSaved['finished_at'],
                $clearStatusSaved['started_at'] ?? null,
                'A settled crashed install must keep its original start time.',
            );
        }
    } finally {
        removeUpdateTestDirectory($clearStatusDirectory);
    }
}

$recheckResultDirectory = makeUpdateTestDirectory();

try {
    $recheckUpdatesPath = $recheckResultDirectory . '/updates.json';
    $recheckStatusPath = $recheckResultDirectory . '/status.json';
    $recheckStaleStatus = [
        'state' => 'failed',
        'message' => 'Update failed.',
        'version' => '2.1.0',
        'started_at' => $recheckOldFinish,
        'updated_at' => $recheckOldFinish,
        'finished_at' => $recheckOldFinish,
    ];
    $recheckPreviousState = [
        'checked_at' => $recheckOldFinish,
        'latest_version' => '2.1.0',
        'tag' => 'v2.1.0',
        'release_url' => GitHubReleaseSource::RELEASE_PAGE_PREFIX . 'tag/v2.1.0',
        'published_at' => $recheckOldFinish,
        'notified_version' => '2.1.0',
        'last_error' => null,
    ];
    $recheckFreshState = [
        'checked_at' => gmdate(DATE_ATOM, $staleCheckNow),
        'latest_version' => '2.2.0',
        'tag' => 'v2.2.0',
        'release_url' => GitHubReleaseSource::RELEASE_PAGE_PREFIX . 'tag/v2.2.0',
        'published_at' => gmdate(DATE_ATOM, $staleCheckNow - 120),
        'notified_version' => '2.2.0',
        'last_error' => null,
    ];

    // A finished recheck has removed the old self-update status and saved a newer release.
    file_put_contents($recheckUpdatesPath, json_encode($recheckFreshState, JSON_THROW_ON_ERROR));

    $recheckSuccess = UpdateManager::readStateAfterRecheck(0, $recheckPreviousState, $recheckUpdatesPath, $recheckStatusPath, '2.0.1');

    assertUpdateSame('2.2.0', $recheckSuccess['state']['latest_version'], 'A successful recheck must replace the stale Update to version.');
    assertUpdateSame(null, $recheckSuccess['status'], 'A recheck that removed the self-update status must stop showing the old update result.');

    $recheckFailure = UpdateManager::readStateAfterRecheck(124, $recheckPreviousState, $recheckUpdatesPath, $recheckStatusPath, '2.0.1');

    assertUpdateSame($recheckPreviousState, $recheckFailure['state'], 'A failed or timed-out recheck must keep the state read before it.');
    assertUpdateSame(null, $recheckFailure['status'], 'A failed recheck that removed the self-update status must stop showing the old update result.');

    // A recheck stopped before it removed the status leaves the old result on disk.
    file_put_contents($recheckStatusPath, json_encode($recheckStaleStatus, JSON_THROW_ON_ERROR));

    $recheckKilled = UpdateManager::readStateAfterRecheck(124, $recheckPreviousState, $recheckUpdatesPath, $recheckStatusPath, '2.0.1');

    assertUpdateSame($recheckStaleStatus, $recheckKilled['status'], 'A recheck stopped before it removed the status must keep showing the saved update result.');

    file_put_contents($recheckStatusPath, 'not json');

    $recheckUnreadableStatus = UpdateManager::readStateAfterRecheck(0, $recheckPreviousState, $recheckUpdatesPath, $recheckStatusPath, '2.0.1');

    assertUpdateSame(null, $recheckUnreadableStatus['status'], 'An unreadable self-update status after a recheck must show no update result.');
    assertUpdateSame('2.2.0', $recheckUnreadableStatus['state']['latest_version'], 'An unreadable self-update status must not hide the rechecked release.');

    unlink($recheckStatusPath);
    file_put_contents($recheckUpdatesPath, 'not json');

    $recheckUnreadableState = UpdateManager::readStateAfterRecheck(0, $recheckPreviousState, $recheckUpdatesPath, $recheckStatusPath, '2.0.1');

    assertUpdateSame($recheckPreviousState, $recheckUnreadableState['state'], 'An unreadable update state after a recheck must keep the state read before it.');

    // An old failed self-update result disappears once the recheck's own check has run.
    $recheckOldFailureDirectory = makeUpdateTestDirectory();

    try {
        $recheckOldFailureStatusPath = $recheckOldFailureDirectory . '/status.json';
        $recheckOldFailureManager = new UpdateManager(
            installedVersion: '2.0.1',
            releaseSource: $fakeReleaseSource,
            updatesFile: $recheckOldFailureDirectory . '/updates.json',
            statusFile: $recheckOldFailureStatusPath,
            signingKeysFile: $recheckOldFailureDirectory . '/missing.pub',
        );

        file_put_contents($recheckOldFailureStatusPath, json_encode($recheckStaleStatus, JSON_THROW_ON_ERROR));

        $recheckOldFailureManager->check(false, false, false);

        $recheckOldFailureResult = UpdateManager::readStateAfterRecheck(
            0,
            ['latest_version' => '2.0.5'] + $recheckPreviousState,
            $recheckOldFailureDirectory . '/updates.json',
            $recheckOldFailureStatusPath,
            '2.0.1',
        );

        assertUpdateSame(null, $recheckOldFailureResult['status'], 'An old failed self-update result must be gone after a recheck.');
        assertUpdateSame('2.1.0', $recheckOldFailureResult['state']['latest_version'], 'A successful recheck must show the release it just found.');
    } finally {
        removeUpdateTestDirectory($recheckOldFailureDirectory);
    }
} finally {
    removeUpdateTestDirectory($recheckResultDirectory);
}

$migrateDryRun = runUpdateCli(['--migrate-legacy', '--dry-run']);
assertUpdateSame(64, $migrateDryRun['exit_code'], '--migrate-legacy --dry-run must exit with usage error 64.');
assertUpdateSame(true, str_contains($migrateDryRun['stderr'], '--migrate-legacy'), '--migrate-legacy --dry-run must explain the conflict on STDERR.');

$migrateAccept = runUpdateCli(['--migrate-legacy', '--accept-current-prefix']);
assertUpdateSame(64, $migrateAccept['exit_code'], '--migrate-legacy --accept-current-prefix must exit with usage error 64.');
assertUpdateSame(true, str_contains($migrateAccept['stderr'], '--migrate-legacy'), '--migrate-legacy --accept-current-prefix must explain the conflict on STDERR.');

$migrateInterface = runUpdateCli(['--migrate-legacy', '--interface=lan']);
assertUpdateSame(64, $migrateInterface['exit_code'], '--migrate-legacy --interface=lan must exit with usage error 64.');
assertUpdateSame(true, str_contains($migrateInterface['stderr'], '--migrate-legacy'), '--migrate-legacy --interface=lan must explain the conflict on STDERR.');

$bareInterface = runUpdateCli(['--interface=lan']);
assertUpdateSame(64, $bareInterface['exit_code'], '--interface=lan without --accept-current-prefix must exit with usage error 64.');
assertUpdateSame(true, str_contains($bareInterface['stderr'], '--interface'), '--interface=lan must explain that --accept-current-prefix is required.');

$manualInterface = runUpdateCli(['--manual', '--interface=lan']);
assertUpdateSame(64, $manualInterface['exit_code'], '--manual --interface=lan must exit with usage error 64.');
assertUpdateSame(true, str_contains($manualInterface['stderr'], '--interface'), '--manual --interface=lan must explain that --accept-current-prefix is required.');

$dryRunInterface = runUpdateCli(['--dry-run', '--interface=lan']);
assertUpdateSame(64, $dryRunInterface['exit_code'], '--dry-run --interface=lan must exit with usage error 64.');
assertUpdateSame(true, str_contains($dryRunInterface['stderr'], '--interface'), '--dry-run --interface=lan must explain that --accept-current-prefix is required.');

fwrite(STDOUT, "Update checks, notices, schedules, checksums, and signatures passed.\n");

exit(0);
