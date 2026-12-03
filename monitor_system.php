<?php
/**
 * Daily server check: disk space, archive logs to S3, clean them up on the
 * server, and email ONLY when something needs a person to act.
 *
 *   php monitor_system.php                normal run (cron)
 *   php monitor_system.php --verbose      same, with console output
 *   php monitor_system.php --dry-run      read-only: no rotate/upload/delete/
 *                                         email/state write; prints the email
 *   php monitor_system.php --baseline     mark every existing dated log file as
 *                                         already scanned + archived (run once
 *                                         after installing this version, so old
 *                                         days are not reported again)
 *   php monitor_system.php --force-email  send the report even when clean
 *
 * Log modes (config.json → logs[].mode):
 *   rotate  A single live file (debug.log, Laravel logs). Each run moves it
 *           aside, recreates it empty with the same owner/group (and mode, or
 *           file_mode if set), uploads the snapshot, scans it, deletes it.
 *   dated   WooCommerce-style daily files (name contains YYYY-MM-DD). New
 *           bytes are scanned every run (state.json keeps the offset). A file
 *           is uploaded ONCE, when its day is over. retention_days: 0 deletes
 *           it from the server right after that upload; N keeps it N days
 *           (handy in WooCommerce → Status → Logs) and then deletes it.
 */
chdir(__DIR__);
require __DIR__ . '/vendor/autoload.php';
require_once __DIR__ . '/EmailService.php';
require_once __DIR__ . '/LogScanner.php';

use Dotenv\Dotenv;
use Aws\S3\S3Client;
use Monolog\Logger;
use Monolog\Handler\StreamHandler;
use Monolog\Level;

$options     = getopt('', ['verbose', 'dry-run', 'baseline', 'force-email', 'no-email', 'config:', 's3-mock:', 'state:']);
$isVerbose   = isset($options['verbose']) || isset($options['dry-run']);
$isDryRun    = isset($options['dry-run']);
$isBaseline  = isset($options['baseline']);
$forceEmail  = isset($options['force-email']);
$configPath  = $options['config'] ?? __DIR__ . '/config.json';
$statePath   = $options['state'] ?? __DIR__ . '/logs/state.json';
$noEmail     = isset($options['no-email']);   // tests: print the email instead of sending it

/** Tests only (--s3-mock=<dir>): "uploads" are copied into a local folder. */
class MockS3Client
{
    private $dir;
    public function __construct($dir) { $this->dir = rtrim($dir, '/'); @mkdir($this->dir, 0777, true); }
    public function putObject(array $a)
    {
        $dest = $this->dir . '/' . str_replace('/', '__', $a['Key']);
        if (!copy($a['SourceFile'], $dest)) throw new Exception("mock upload failed: {$a['Key']}");
    }
    public function getCommand($name, array $a) { return $a; }
    public function createPresignedRequest($cmd, $expires)
    {
        $uri = 'mock://' . $cmd['Key'];
        return new class($uri) { private $u; public function __construct($u) { $this->u = $u; } public function getUri() { return $this->u; } };
    }
}

$logger = new Logger('system_monitor');
if ($isDryRun) {
    $logger->pushHandler(new StreamHandler('php://stderr', Level::Warning));
} else {
    $logger->pushHandler(new StreamHandler(__DIR__ . '/logs/monitor.log', Level::Info));
}

function verboseEcho($message)
{
    global $isVerbose;
    if ($isVerbose) {
        echo date('Y-m-d H:i:s') . ' - ' . $message . PHP_EOL;
    }
}

function sluggify($string)
{
    $slug = strtolower($string);
    $slug = preg_replace('/[^a-z0-9]+/', '-', $slug);
    $slug = trim($slug, '-');
    $slug = preg_replace('/-+/', '-', $slug);
    return $slug ?: 'default-server';
}

function formatBytes($bytes)
{
    $units = ['B', 'KB', 'MB', 'GB', 'TB'];
    $bytes = max($bytes, 0);
    $pow = floor(($bytes ? log($bytes) : 0) / log(1024));
    $pow = min($pow, count($units) - 1);
    $bytes /= pow(1024, $pow);
    return round($bytes, 1) . ' ' . $units[$pow];
}

function fmtTime($ts, $format = 'D j M H:i')
{
    return $ts ? date($format, $ts) : '?';
}

// ------------------------------------------------------------------- state

function loadState($path)
{
    if (!is_file($path)) {
        return ['files' => []];
    }
    $state = json_decode((string)file_get_contents($path), true);
    return is_array($state) && isset($state['files']) ? $state : ['files' => []];
}

function saveState($path, array $state)
{
    $tmp = $path . '.tmp';
    if (file_put_contents($tmp, json_encode($state, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES)) === false || !rename($tmp, $path)) {
        throw new Exception("Could not write state file {$path}");
    }
}

// ------------------------------------------------------- file permissions

/** Can $user write $path (a file, or a directory = can create/delete in it)? */
function isWritableBy($path, $user)
{
    if (!function_exists('posix_getpwnam')) {
        return null; // can't tell
    }
    $pw = posix_getpwnam($user);
    $st = @stat($path);
    if (!$pw || !$st) {
        return null;
    }
    if ($pw['uid'] === 0) {
        return true;
    }
    $mode = $st['mode'];
    if ($st['uid'] === $pw['uid']) {
        return (bool)($mode & 0200);
    }
    $groups = [$pw['gid']];
    foreach ((array)(@file('/etc/group', FILE_IGNORE_NEW_LINES) ?: []) as $row) {
        $parts = explode(':', $row);
        if (count($parts) >= 4 && in_array($user, explode(',', $parts[3]), true)) {
            $groups[] = (int)$parts[2];
        }
    }
    if (in_array($st['gid'], $groups, true)) {
        return (bool)($mode & 0020);
    }
    return (bool)($mode & 0002);
}

function describePerms($path)
{
    $st = @stat($path);
    if (!$st) {
        return '?';
    }
    $owner = function_exists('posix_getpwuid') ? (posix_getpwuid($st['uid'])['name'] ?? $st['uid']) : $st['uid'];
    $group = function_exists('posix_getgrgid') ? (posix_getgrgid($st['gid'])['name'] ?? $st['gid']) : $st['gid'];
    return sprintf('%04o %s:%s', $st['mode'] & 0777, $owner, $group);
}

// ------------------------------------------------------------- rotation

function snapshotDir()
{
    $dir = __DIR__ . '/snapshots';
    if (!is_dir($dir)) {
        @mkdir($dir, 0750, true);
    }
    return $dir;
}

function snapshotPrefix($log, $filePath)
{
    return snapshotDir() . '/' . sluggify($log['name']) . '__' . sluggify(basename($filePath)) . '__';
}

/** Truncate in place (last-resort fallback for rotation). */
function clearLogFile($filePath)
{
    if (file_put_contents($filePath, '', LOCK_EX) === false) {
        throw new Exception("Failed to clear log file: {$filePath}");
    }
}

/**
 * Atomically move a live log aside and recreate it empty with the same
 * owner/group, and the same mode unless $forceMode is given.
 *
 * Why a snapshot: the S3 SDK signs SourceFile's SHA256 before streaming it.
 * WordPress appends to debug.log constantly, so uploading the live file gave
 * XAmzContentSHA256Mismatch, it was never cleared, and grew daily (2026-05 → 09).
 *
 * The cron user (ubuntu) can write the log files but not wp-content/ itself, so
 * plain rename() fails there; fall back to passwordless sudo, then copy+truncate.
 */
function snapshotLogFile($filePath, $snapshotPath, $forceMode = null)
{
    $stat = stat($filePath);
    if ($stat === false) {
        throw new Exception("Unable to get file stats for {$filePath}");
    }
    $uid   = $stat['uid'];
    $gid   = $stat['gid'];
    $perms = $forceMode !== null ? $forceMode : ($stat['mode'] & 0777);
    $mode  = sprintf('%04o', $perms);

    if (@rename($filePath, $snapshotPath)) {
        if (file_put_contents($filePath, '') === false) {
            throw new Exception("Renamed {$filePath} but could not recreate it");
        }
        $chmodOk = @chmod($filePath, $perms);
        $owned   = @chown($filePath, $uid) && @chgrp($filePath, $gid);
        if (!$owned || !$chmodOk) {
            $cmd = 'sudo -n chown ' . (int)$uid . ':' . (int)$gid . ' ' . escapeshellarg($filePath)
                 . ' && sudo -n chmod ' . $mode . ' ' . escapeshellarg($filePath) . ' 2>&1';
            exec($cmd, $out, $rc);
            if ($rc !== 0) {
                throw new Exception("Recreated {$filePath} but could not restore owner {$uid}:{$gid} / mode {$mode}: " . implode(' ', $out));
            }
        }
        return 'rename';
    }

    $cmd = 'sudo -n mv ' . escapeshellarg($filePath) . ' ' . escapeshellarg($snapshotPath) . ' 2>&1';
    exec($cmd, $out, $rc);
    if ($rc === 0) {
        $cmd = 'sudo -n install -m ' . $mode . ' -o ' . (int)$uid . ' -g ' . (int)$gid
             . ' /dev/null ' . escapeshellarg($filePath) . ' 2>&1';
        exec($cmd, $out2, $rc2);
        if ($rc2 !== 0) {
            throw new Exception("Moved {$filePath} to {$snapshotPath} but could not recreate it: " . implode(' ', $out2));
        }
        // the snapshot is root-owned after sudo mv; make it readable/removable by us
        exec('sudo -n chown ' . (int)posix_getuid() . ' ' . escapeshellarg($snapshotPath) . ' 2>&1');
        return 'sudo-mv';
    }

    if (!copy($filePath, $snapshotPath)) {
        throw new Exception("Could not snapshot {$filePath} (rename, sudo mv and copy all failed)");
    }
    clearLogFile($filePath);
    if ($forceMode !== null) {
        @chmod($filePath, $forceMode) || exec('sudo -n chmod ' . $mode . ' ' . escapeshellarg($filePath));
    }
    return 'copy-truncate';
}

/** Delete a file we own the right to delete; fall back to sudo. */
function deleteFile($path)
{
    if (@unlink($path)) {
        return true;
    }
    exec('sudo -n rm -f ' . escapeshellarg($path) . ' 2>&1', $out, $rc);
    return $rc === 0 && !file_exists($path);
}

// ------------------------------------------------------------------- S3

function uploadFileToS3($s3Client, $localPath, $s3Key)
{
    $s3Client->putObject([
        'Bucket'     => $_ENV['AWS_S3_BUCKET'],
        'Key'        => $s3Key,
        'SourceFile' => $localPath,
        'ACL'        => 'private',
    ]);
    return $s3Key;
}

function presign($s3Client, $s3Key)
{
    $cmd = $s3Client->getCommand('GetObject', ['Bucket' => $_ENV['AWS_S3_BUCKET'], 'Key' => $s3Key]);
    return (string)$s3Client->createPresignedRequest($cmd, '+7 days')->getUri();
}

// ------------------------------------------------------------ the run

/**
 * Collects everything the email needs. Each array is a list of plain records.
 */
class Report
{
    public $disk = [];        // low disk
    public $problems = [];    // the monitor itself could not do its job
    public $errors = [];      // log name => ['scan' => LogScanner result, 'files' => [...]]
    public $archived = [];    // uploads this run (for the links section)
    public $housekeeping = []; // deletions etc. (informational)
    public $recipients = [];

    public function problem($logCfg, $message)
    {
        $this->problems[] = ['log' => $logCfg['name'] ?? 'monitor', 'message' => $message];
        $this->addRecipients($logCfg['alert_emails'] ?? []);
    }

    public function addRecipients(array $emails)
    {
        foreach ($emails as $e) {
            if (trim($e) !== '') {
                $this->recipients[trim($e)] = true;
            }
        }
    }

    public function addScan($logCfg, array $scan, $fileLabel)
    {
        $name = $logCfg['name'];
        if (!isset($this->errors[$name])) {
            $this->errors[$name] = ['scan' => $scan, 'files' => [$fileLabel]];
        } else {
            $this->errors[$name]['scan'] = LogScanner::merge($this->errors[$name]['scan'], $scan);
            $this->errors[$name]['files'][] = $fileLabel;
        }
        if (!empty($scan['real'])) {
            $this->addRecipients($logCfg['alert_emails'] ?? []);
        }
    }

    public function realErrorTypes()
    {
        $n = 0;
        foreach ($this->errors as $e) {
            $n += count($e['scan']['real']);
        }
        return $n;
    }

    public function needsAttention()
    {
        return !empty($this->disk) || !empty($this->problems) || $this->realErrorTypes() > 0;
    }
}

function makeScanner($log, array $globalIgnore)
{
    if (empty($log['check_errors'])) {
        return null;
    }
    return new LogScanner($log['check_errors'], array_merge($log['ignore'] ?? [], $globalIgnore));
}

function s3KeyFor($log, $fileBasename, $timestamp, $serverSlug, $serverNameNoSpaces)
{
    return $_ENV['AWS_S3_PATH'] . "/{$serverSlug}/{$log['name']}_{$fileBasename}_{$serverNameNoSpaces}_{$timestamp}.log";
}

function checkWritable($log, $path, Report $report)
{
    $user = $log['writable_by'] ?? 'www-data';
    if (!$user) {
        return;
    }
    $ok = isWritableBy($path, $user);
    if ($ok === false) {
        $what = is_dir($path) ? 'folder' : 'log file';
        $report->problem($log, "{$path} is not writable by {$user} (" . describePerms($path) . ") — the app cannot write to this {$what}, so nothing is being logged there.");
    }
}

/** mode: rotate — single live file. */
function processRotateLog($log, $filePath, $ctx, Report $report)
{
    [$s3Client, $logger, $serverSlug, $serverNameNoSpaces, $isDryRun, $globalIgnore] = $ctx;
    $scanner  = makeScanner($log, $globalIgnore);
    $basename = basename($filePath);
    $prefix   = snapshotPrefix($log, $filePath);
    $forceMode = isset($log['file_mode']) ? octdec($log['file_mode']) : null;

    // 0. Retry snapshots a previous run could not upload.
    foreach (glob($prefix . '*.shipping') ?: [] as $pending) {
        $ts  = substr(basename($pending), strlen(basename($prefix)), -strlen('.shipping'));
        $key = s3KeyFor($log, $basename, $ts, $serverSlug, $serverNameNoSpaces);
        if ($isDryRun) {
            verboseEcho("[dry-run] would retry pending snapshot {$pending}");
            continue;
        }
        try {
            uploadFileToS3($s3Client, $pending, $key);
            $logger->info("Uploaded pending snapshot {$pending} to S3: {$key}");
            $report->archived[] = ['log' => $log['name'], 'file' => basename($pending), 'size' => filesize($pending), 'url' => presign($s3Client, $key)];
            if ($scanner) {
                $report->addScan($log, $scanner->scan((string)file_get_contents($pending)), basename($pending));
            }
            deleteFile($pending);
        } catch (Exception $e) {
            $logger->error("S3 upload failed for pending snapshot {$pending}: " . $e->getMessage());
            $report->problem($log, "S3 upload failed again for {$pending} (kept on the server for the next run): " . $e->getMessage());
        }
    }

    // Nothing logged since last run: nothing to archive, just check the app can still write it.
    if (filesize($filePath) === 0) {
        verboseEcho("{$filePath} is empty — nothing to archive");
        if ($forceMode !== null && (fileperms($filePath) & 0777) !== $forceMode && !$isDryRun) {
            @chmod($filePath, $forceMode) || exec('sudo -n chmod ' . sprintf('%04o', $forceMode) . ' ' . escapeshellarg($filePath));
            clearstatcache(true, $filePath);
        }
        checkWritable($log, $filePath, $report);
        return;
    }

    if ($isDryRun) {
        verboseEcho("[dry-run] would rotate + upload {$filePath} (" . formatBytes(filesize($filePath)) . ')');
        if ($scanner) {
            $report->addScan($log, $scanner->scan((string)file_get_contents($filePath)), $basename);
        }
        checkWritable($log, $filePath, $report);
        return;
    }

    // 1. Rotate.
    $timestamp = date('Ymd_His');
    $snapshot  = $prefix . $timestamp . '.shipping';
    try {
        $how = snapshotLogFile($filePath, $snapshot, $forceMode);
        $logger->info("Rotated {$filePath} to {$snapshot} ({$how})");
        verboseEcho("Rotated {$filePath} ({$how})");
        if ($how === 'copy-truncate') {
            $report->housekeeping[] = "{$log['name']}: could not move {$basename} (rename and sudo both failed), used copy + truncate instead — a few lines may be lost.";
        }
    } catch (Exception $e) {
        $logger->error("Rotation failed for {$filePath}: " . $e->getMessage());
        $report->problem($log, "Could not rotate {$filePath} — it was NOT archived or cleared and will keep growing: " . $e->getMessage());
        if (is_file($snapshot) && !is_file($filePath)) {
            $report->problem($log, "{$filePath} is missing after a failed rotation; the old content is in {$snapshot}.");
        }
        return;
    }
    checkWritable($log, $filePath, $report);

    // 2. Upload the snapshot.
    $key  = s3KeyFor($log, $basename, $timestamp, $serverSlug, $serverNameNoSpaces);
    $size = filesize($snapshot);
    try {
        uploadFileToS3($s3Client, $snapshot, $key);
        $logger->info("Uploaded {$snapshot} to S3: {$key}");
        $url = null;
        try { $url = presign($s3Client, $key); } catch (Exception $e) { $logger->error('Presign failed: ' . $e->getMessage()); }
        $report->archived[] = ['log' => $log['name'], 'file' => $basename, 'size' => $size, 'url' => $url];
    } catch (Exception $e) {
        $logger->error("S3 upload failed for {$snapshot}: " . $e->getMessage());
        $report->problem($log, "S3 upload failed for {$basename} — snapshot kept at {$snapshot}, will retry next run: " . $e->getMessage());
        if ($scanner) {
            $report->addScan($log, $scanner->scan((string)file_get_contents($snapshot)), $basename);
        }
        return;
    }

    // 3. Scan, then remove the uploaded snapshot.
    if ($scanner) {
        $report->addScan($log, $scanner->scan((string)file_get_contents($snapshot)), $basename);
    }
    if (!deleteFile($snapshot)) {
        $report->problem($log, "Uploaded but could not delete snapshot {$snapshot} — disk will fill up over time.");
    }
}

/** Date in a WooCommerce log name: fatal-errors-2026-11-05-<hash>.log */
function fileDate($path)
{
    return preg_match('/-(\d{4}-\d\d-\d\d)-[0-9a-f]+\.log$/', basename($path), $m) ? $m[1] : null;
}

/** Read new content since $offset; for line logs stop at the last full line. */
function readNewContent($path, $offset, $wholeEntriesOnly)
{
    $size = filesize($path);
    if ($size < $offset) {
        $offset = 0; // truncated/replaced
    }
    if ($size === $offset) {
        return ['', $offset];
    }
    $h = fopen($path, 'r');
    if (!$h) {
        throw new Exception("Cannot read {$path} (" . describePerms($path) . ')');
    }
    fseek($h, $offset);
    $chunk = stream_get_contents($h, $size - $offset);
    fclose($h);
    if (!$wholeEntriesOnly) {
        $cut = strrpos($chunk, "\n");
        if ($cut === false) {
            return ['', $offset];
        }
        $chunk = substr($chunk, 0, $cut + 1);
    }
    return [$chunk, $offset + strlen($chunk)];
}

/** mode: dated — WooCommerce daily files matched by a glob. */
function processDatedLog($log, array $files, $ctx, Report $report, array &$state, $isBaseline)
{
    [$s3Client, $logger, $serverSlug, $serverNameNoSpaces, $isDryRun, $globalIgnore] = $ctx;
    $scanner   = makeScanner($log, $globalIgnore);
    $retention = (int)($log['retention_days'] ?? 0);
    $todayUtc  = gmdate('Y-m-d');
    $deleted   = 0;
    $dirChecked = [];

    foreach ($files as $path) {
        $dir = dirname($path);
        if (!isset($dirChecked[$dir])) {
            checkWritable($log, $dir, $report);
            $dirChecked[$dir] = true;
        }

        $st   = $state['files'][$path] ?? ['offset' => 0, 'uploaded_size' => null];
        $size = filesize($path);
        $date = fileDate($path);
        // A day's file is complete once its date is before today (UTC) and nothing wrote to it for 2 min
        // (WooCommerce starts a new file at 00:00 UTC; the cron runs at 00:00 too).
        $complete = ($date !== null ? $date < $todayUtc : true) && (time() - filemtime($path)) > 120;

        if ($isBaseline) {
            $st['offset'] = $size;
            if ($complete) {
                $st['uploaded_size'] = $size;
            }
            $state['files'][$path] = $st;
            continue;
        }

        // 1. Scan only what was appended since the last run.
        if ($scanner) {
            try {
                [$chunk, $newOffset] = readNewContent($path, (int)$st['offset'], $scanner->isWebhookLog());
                if ($chunk !== '') {
                    $report->addScan($log, $scanner->scan($chunk), basename($path));
                }
                $st['offset'] = $newOffset;
            } catch (Exception $e) {
                $report->problem($log, $e->getMessage());
            }
        } else {
            $st['offset'] = $size;
        }

        // 2. Archive a finished day once (again if it somehow changed).
        if ($complete && $st['uploaded_size'] !== $size) {
            $key = s3KeyFor($log, basename($path), date('Ymd_His'), $serverSlug, $serverNameNoSpaces);
            if ($isDryRun) {
                verboseEcho("[dry-run] would upload " . basename($path) . ' (' . formatBytes($size) . ')');
            } else {
                try {
                    uploadFileToS3($s3Client, $path, $key);
                    $logger->info("Uploaded {$path} to S3: {$key}");
                    $st['uploaded_size'] = $size;
                    $url = null;
                    try { $url = presign($s3Client, $key); } catch (Exception $e) { $logger->error('Presign failed: ' . $e->getMessage()); }
                    $report->archived[] = ['log' => $log['name'], 'file' => basename($path), 'size' => $size, 'url' => $url];
                } catch (Exception $e) {
                    $logger->error("S3 upload failed for {$path}: " . $e->getMessage());
                    $report->problem($log, "S3 upload failed for " . basename($path) . " (left on the server, will retry): " . $e->getMessage());
                }
            }
        }

        // 3. Delete from the server once archived and past retention.
        $archived = $st['uploaded_size'] !== null && $st['uploaded_size'] === $size;
        $expired  = $retention === 0
            ? $complete
            : ($date !== null && $date < gmdate('Y-m-d', strtotime("-{$retention} days")));
        if ($archived && $expired) {
            if ($isDryRun) {
                verboseEcho("[dry-run] would delete " . basename($path));
                $deleted++;
            } elseif (deleteFile($path)) {
                $logger->info("Deleted archived log {$path}");
                unset($state['files'][$path]);
                $deleted++;
                continue;
            } else {
                $report->problem($log, "Could not delete archived log {$path} (" . describePerms($path) . ') — check permissions.');
            }
        }
        $state['files'][$path] = $st;
    }

    if ($deleted) {
        $keep = $retention === 0 ? 'archived to S3, removed from the server' : "older than {$retention} days, removed from the server";
        $report->housekeeping[] = "{$log['name']}: {$deleted} file(s) {$keep}" . ($isDryRun ? ' [dry-run: would]' : '') . '.';
    }
}

// --------------------------------------------------------------- email

function buildEmail(Report $report, $config)
{
    $L = [];
    $L[] = 'Daily log check — ' . date('D j M Y, H:i T');
    $L[] = '';

    // Headline
    $head = [];
    if ($report->disk)     $head[] = count($report->disk) . ' disk space alert(s)';
    if ($report->problems) $head[] = count($report->problems) . ' monitor problem(s) (archiving, cleanup or permissions)';
    foreach ($report->errors as $name => $e) {
        if ($e['scan']['real']) {
            $occ = array_sum(array_column($e['scan']['real'], 'count'));
            $head[] = "{$name}: " . count($e['scan']['real']) . " issue(s), {$occ} occurrence(s)";
        }
    }
    if ($head) {
        $L[] = 'NEEDS ATTENTION';
        foreach ($head as $h) $L[] = "  - {$h}";
    } else {
        $L[] = 'Nothing needs attention.';
    }

    if ($report->disk) {
        $L[] = '';
        $L[] = '== LOW DISK SPACE';
        foreach ($report->disk as $d) {
            $L[] = sprintf('  %s: %.1f%% free (%s of %s) — alert below %s%%', $d['path'], $d['free_percent'], $d['free_human'], $d['total_human'], $d['threshold']);
        }
    }

    if ($report->problems) {
        $L[] = '';
        $L[] = '== MONITOR PROBLEMS';
        foreach ($report->problems as $p) {
            $L[] = "  [{$p['log']}] {$p['message']}";
        }
    }

    $max = (int)($config['email']['max_issues_per_log'] ?? 15);
    foreach ($report->errors as $name => $e) {
        $scan = $e['scan'];
        if (!$scan['real']) continue;
        $L[] = '';
        $L[] = "== {$name} — " . count($scan['real']) . ' issue(s)'
             . ($scan['ignored'] ? " · {$scan['ignored']} routine entr" . ($scan['ignored'] === 1 ? 'y' : 'ies') . ' ignored' : '')
             . ($scan['ok'] ? " · {$scan['ok']} OK" : '');
        $i = 0;
        foreach ($scan['real'] as $g) {
            if (++$i > $max) {
                $L[] = '  … and ' . (count($scan['real']) - $max) . ' more issue type(s) — see the archived file.';
                break;
            }
            $L[] = '';
            $L[] = sprintf('  %d) x%d  %s', $i, $g['count'], wordwrap($g['example'], 110, "\n         ", true));
            if ($g['refs']) {
                arsort($g['refs']);
                $refs = [];
                foreach (array_slice($g['refs'], 0, 12, true) as $ref => $n) {
                    $refs[] = $n > 1 ? "{$ref} (x{$n})" : $ref;
                }
                $more = count($g['refs']) > 12 ? ' +' . (count($g['refs']) - 12) . ' more' : '';
                $L[] = '         Order' . (count($g['refs']) === 1 ? '' : 's') . ': ' . implode(', ', $refs) . $more;
            }
            if ($g['first']) {
                $L[] = '         ' . ($g['first'] === $g['last'] ? fmtTime($g['first']) : fmtTime($g['first']) . ' → ' . fmtTime($g['last']));
            }
        }
    }

    if ($report->archived) {
        $L[] = '';
        $L[] = '== ARCHIVED TO S3 THIS RUN (links valid 7 days)';
        foreach ($report->archived as $a) {
            $L[] = "  {$a['log']} · {$a['file']} · " . formatBytes($a['size']);
            if ($a['url']) $L[] = "    {$a['url']}";
        }
    }

    $quiet = [];
    foreach ($report->errors as $name => $e) {
        if ($e['scan']['ignored']) {
            $top = [];
            foreach (array_slice($e['scan']['ignored_by'], 0, 4, true) as $why => $n) $top[] = "{$why} {$n}";
            $quiet[] = "  {$name}: {$e['scan']['ignored']} ignored (" . implode('; ', $top) . ')';
        }
    }
    if ($report->housekeeping || $quiet) {
        $L[] = '';
        $L[] = '== HOUSEKEEPING (no action needed)';
        foreach ($report->housekeeping as $h) $L[] = "  {$h}";
        foreach ($quiet as $q) $L[] = $q;
    }

    return implode("\n", $L);
}

function buildSubject(Report $report)
{
    $parts = [];
    if ($report->disk) $parts[] = 'LOW DISK';
    if ($report->problems) $parts[] = count($report->problems) . ' monitor problem' . (count($report->problems) === 1 ? '' : 's');
    $types = $report->realErrorTypes();
    if ($types) $parts[] = "{$types} log issue" . ($types === 1 ? '' : 's');
    return $parts ? 'Logs need attention: ' . implode(', ', $parts) : 'Daily log check: all clear';
}

// ---------------------------------------------------------------- main

$report = new Report();
try {
    $dotenv = Dotenv::createImmutable(__DIR__);
    $dotenv->load();

    $timezone = !empty($_ENV['LOCAL_TIMEZONE']) ? $_ENV['LOCAL_TIMEZONE'] : 'UTC';
    if (!@date_default_timezone_set($timezone)) {
        $logger->warning("Invalid LOCAL_TIMEZONE '{$timezone}', using UTC");
        date_default_timezone_set('UTC');
    }

    $serverName         = !empty($_ENV['SERVER_NAME']) ? $_ENV['SERVER_NAME'] : 'DEFAULT SERVER';
    $serverSlug         = sluggify($serverName);
    $serverNameNoSpaces = str_replace(' ', '-', $serverName);

    $config = json_decode((string)file_get_contents($configPath), true);
    if (!is_array($config)) {
        throw new Exception("Failed to parse {$configPath}: " . json_last_error_msg());
    }
    $globalIgnore = $config['ignore'] ?? [];
    $report->addRecipients($config['email']['always_to'] ?? []);

    $s3Client = isset($options['s3-mock']) ? new MockS3Client($options['s3-mock']) : new S3Client([
        'version'     => 'latest',
        'region'      => $_ENV['AWS_REGION'],
        'credentials' => ['key' => $_ENV['AWS_ACCESS_KEY'], 'secret' => $_ENV['AWS_SECRET_KEY']],
        'http'        => ['connect_timeout' => 10],
    ]);
    $state = loadState($statePath);
    $ctx   = [$s3Client, $logger, $serverSlug, $serverNameNoSpaces, $isDryRun, $globalIgnore];

    // Disk
    foreach ($config['drives'] ?? [] as $drive) {
        $free  = @disk_free_space($drive['path']);
        $total = @disk_total_space($drive['path']);
        if ($free === false || $total === false || !$total) {
            $report->problem(['name' => 'disk', 'alert_emails' => $drive['alert_emails'] ?? []], "Could not read disk space for {$drive['path']}");
            continue;
        }
        $pct = $free / $total * 100;
        verboseEcho(sprintf('Drive %s: %.1f%% free', $drive['path'], $pct));
        if ($pct < $drive['threshold']) {
            $report->disk[] = ['path' => $drive['path'], 'free_percent' => $pct, 'free_human' => formatBytes($free), 'total_human' => formatBytes($total), 'threshold' => $drive['threshold']];
            $report->addRecipients($drive['alert_emails'] ?? []);
        }
    }

    // Logs
    foreach ($config['logs'] as $log) {
        try {
            $mode = $log['mode'] ?? ((isset($log['clear_after_upload']) && !$log['clear_after_upload']) ? 'dated' : 'rotate');
            $isGlob = strpbrk($log['path'], '*?[') !== false;
            $files = $isGlob ? (glob($log['path']) ?: []) : (file_exists($log['path']) ? [$log['path']] : []);
            verboseEcho("Log {$log['name']} ({$mode}): " . count($files) . ' file(s)');

            if (!$files) {
                if ($isGlob) {
                    $logger->info("No files match {$log['path']} (normal when nothing was logged)");
                } else {
                    $report->problem($log, "Log file not found: {$log['path']} — logging may be switched off or the file was deleted.");
                }
                continue;
            }

            if ($mode === 'dated') {
                processDatedLog($log, $files, $ctx, $report, $state, $isBaseline);
            } elseif (!$isBaseline) {
                foreach ($files as $f) {
                    processRotateLog($log, $f, $ctx, $report);
                }
            }
        } catch (Exception $e) {
            $logger->error("Error processing log {$log['name']}: " . $e->getMessage());
            $report->problem($log, 'Monitor error: ' . $e->getMessage());
        }
    }

    // Forget files that no longer exist (WooCommerce's own 30-day cleanup, our deletions).
    foreach (array_keys($state['files']) as $path) {
        if (!file_exists($path)) {
            unset($state['files'][$path]);
        }
    }

    if ($isBaseline) {
        if (!$isDryRun) saveState($statePath, $state);
        echo 'Baseline written: ' . count($state['files']) . " dated file(s) marked as scanned/archived.\n";
        exit(0);
    }

    $body    = buildEmail($report, $config);
    $subject = buildSubject($report);
    $send    = $report->needsAttention() || $forceEmail || !empty($config['email']['send_when_clean']);

    if ($isDryRun) {
        echo "\n===== " . ($send ? 'WOULD SEND' : 'WOULD NOT SEND (nothing needs attention)') . " =====\nSubject: [{$serverName}] {$subject}\n\n{$body}\n";
        exit(0);
    }

    saveState($statePath, $state);

    if (!$send) {
        $logger->info('Nothing needs attention — no email sent. ' . count($report->archived) . ' file(s) archived.');
        verboseEcho('Nothing needs attention — no email sent');
        exit(0);
    }

    $recipients = array_keys($report->recipients);
    if ($noEmail) {
        echo "\n===== WOULD SEND to " . implode(', ', $recipients) . " =====\nSubject: [{$serverName}] {$subject}\n\n{$body}\n";
        exit(0);
    }
    if (!$recipients) {
        $logger->warning('Report has findings but no recipients are configured');
        exit(0);
    }
    $emailService = new EmailService($_ENV, $isVerbose, $serverName);
    $emailService->sendEmail($recipients, $subject, $body);
    $logger->info("Report sent to " . implode(', ', $recipients) . " ({$subject})");
} catch (Throwable $e) {
    $logger->error('Script failed: ' . $e->getMessage());
    verboseEcho('Script failed: ' . $e->getMessage());
    // Tell someone the monitor itself broke — otherwise silence looks like "all clear".
    if (!$isDryRun && !$noEmail && !empty($_ENV['EMAIL_PROVIDER'])) {
        try {
            $to = array_keys($report->recipients) ?: (array)($config['email']['always_to'] ?? []);
            if (!$to && !empty($config['logs'][0]['alert_emails'])) $to = $config['logs'][0]['alert_emails'];
            if ($to) {
                (new EmailService($_ENV, $isVerbose, $_ENV['SERVER_NAME'] ?? 'server'))
                    ->sendEmail($to, 'Log monitor FAILED', "The daily log monitor crashed:\n\n" . $e->getMessage() . "\n\n" . $e->getTraceAsString());
            }
        } catch (Throwable $ignored) {
        }
    }
    exit(1);
}
