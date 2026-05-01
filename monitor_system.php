<?php
require 'vendor/autoload.php'; // Assuming Composer for dependencies

use Dotenv\Dotenv;
use Aws\S3\S3Client;
use Aws\Ses\SesClient;
use Monolog\Logger;
use Monolog\Handler\StreamHandler;
use Monolog\Level;

// Autoload classes
spl_autoload_register(function ($class) {
    $file = str_replace('\\', '/', $class) . '.php';
    if (file_exists($file)) {
        require $file;
    }
});

// Parse command-line arguments
$options = getopt('', ['verbose']);
$isVerbose = isset($options['verbose']);

// Initialize logger
$logger = new Logger('system_monitor');
$logger->pushHandler(new StreamHandler('logs/monitor.log', Level::Info));

// Function to output to console if verbose mode is enabled
function verboseEcho($message)
{
    global $isVerbose;
    if ($isVerbose) {
        echo date('Y-m-d H:i:s') . ' - ' . $message . PHP_EOL;
    }
}

// Function to sluggify a string
function sluggify($string)
{
    // Convert to lowercase, replace spaces and special chars with hyphens, remove multiple hyphens
    $slug = strtolower($string);
    $slug = preg_replace('/[^a-z0-9]+/', '-', $slug);
    $slug = trim($slug, '-');
    $slug = preg_replace('/-+/', '-', $slug);
    return $slug ?: 'default-server';
}

// Function to remove spaces from a string
function removeSpaces($string)
{
    return str_replace(' ', '-', $string);
}

// Function to clear a file while preserving ownership and permissions
function clearLogFile($filePath)
{
    // Get current ownership and permissions
    $stat = stat($filePath);
    if ($stat === false) {
        throw new Exception("Unable to get file stats for {$filePath}");
    }
    $owner = $stat['uid'];
    $group = $stat['gid'];
    $perms = $stat['mode'] & 0777; // Extract permission bits

    // Clear the file using exclusive locking
    if (file_put_contents($filePath, '', LOCK_EX) === false) {
        throw new Exception("Failed to clear log file: {$filePath}");
    }

    // Best-effort restore of ownership/permissions — file_put_contents on an existing file
    // preserves these automatically, so failures here are non-fatal
    @chown($filePath, $owner);
    @chgrp($filePath, $group);
    @chmod($filePath, $perms);
}

// Process a single log file. Returns a finding array (or null) for the
// consolidated end-of-run email — does not send any email itself.
function processLogFile($log, $filePath, $s3Client, $logger, $isVerbose, $serverSlug, $serverNameNoSpaces)
{
    $verboseEcho = function($message) use ($isVerbose) {
        if ($isVerbose) {
            echo date('Y-m-d H:i:s') . ' - ' . $message . PHP_EOL;
        }
    };

    try {
        $verboseEcho("Processing file: {$filePath}");

        $timestamp = date('Ymd_His');
        $fileBasename = basename($filePath);
        $s3Key = $_ENV['AWS_S3_PATH'] . "/{$serverSlug}/{$log['name']}_{$fileBasename}_{$serverNameNoSpaces}_{$timestamp}.log";

        $verboseEcho("Uploading {$filePath} to S3 as {$s3Key}");
        try {
            $s3Client->putObject([
                'Bucket' => $_ENV['AWS_S3_BUCKET'],
                'Key'    => $s3Key,
                'SourceFile' => $filePath,
                'ACL'    => 'private',
            ]);
        } catch (Exception $s3Ex) {
            $s3ErrorMsg = "S3 upload failed for {$log['name']} ({$filePath}): " . $s3Ex->getMessage();
            $logger->error($s3ErrorMsg);
            $verboseEcho($s3ErrorMsg);
            // Return finding for consolidated report; preserve local file (no clear).
            return [
                'type'         => 's3_failure',
                'log_name'     => $log['name'],
                'file_path'    => $filePath,
                'error'        => $s3Ex->getMessage(),
                'alert_emails' => $log['alert_emails'] ?? [],
            ];
        }

        $logger->info("Uploaded {$filePath} to S3: {$s3Key}");
        $verboseEcho("Upload successful");

        // 7-day pre-signed download link (max allowed for SigV4 with IAM keys)
        $presignedUrl = null;
        try {
            $cmd = $s3Client->getCommand('GetObject', [
                'Bucket' => $_ENV['AWS_S3_BUCKET'],
                'Key'    => $s3Key,
            ]);
            $request = $s3Client->createPresignedRequest($cmd, '+7 days');
            $presignedUrl = (string)$request->getUri();
        } catch (Exception $e) {
            $errorMsg = "Failed to generate presigned URL for {$s3Key}: " . $e->getMessage();
            $logger->error($errorMsg);
            $verboseEcho($errorMsg);
        }

        if ($isVerbose && $presignedUrl) {
            $verboseEcho("Download link (valid for 7 days): {$presignedUrl}");
        }

        $finding = null;

        if (!empty($log['check_errors'])) {
            $errorLevel = !empty($log['error_level']) && in_array(strtoupper($log['error_level']), ['ERROR', 'WARNING'])
                ? strtoupper($log['error_level'])
                : 'WARNING';
            $verboseEcho("Checking {$log['name']} for errors (language: {$log['check_errors']}, error level: {$errorLevel})");
            $errors = checkLogForErrors($filePath, $log['check_errors'], $errorLevel);

            if (!empty($errors)) {
                $errorCount = count($errors);
                $verboseEcho("Found {$errorCount} errors in {$log['name']} ({$fileBasename})");
                $logger->info("Found {$errorCount} errors in {$log['name']} ({$fileBasename})");
                $finding = [
                    'type'          => 'errors',
                    'log_name'      => $log['name'],
                    'file_basename' => $fileBasename,
                    'file_path'     => $filePath,
                    'error_count'   => $errorCount,
                    'error_sample'  => array_slice($errors, 0, 10),
                    'presigned_url' => $presignedUrl,
                    'alert_emails'  => $log['alert_emails'] ?? [],
                ];
            } else {
                $verboseEcho("No errors found in {$log['name']} ({$fileBasename})");
            }
        }

        // Clear after upload (preserves ownership/permissions via inode reuse)
        $clearAfterUpload = isset($log['clear_after_upload']) ? $log['clear_after_upload'] : true;
        if ($clearAfterUpload) {
            $verboseEcho("Clearing log file: {$filePath}");
            try {
                clearLogFile($filePath);
                $logger->info("Cleared log file: {$filePath}");
                $verboseEcho("Log file cleared successfully");
            } catch (Exception $e) {
                $errorMsg = "Error clearing log file {$filePath}: " . $e->getMessage();
                $logger->error($errorMsg);
                $verboseEcho($errorMsg);
            }
        } else {
            $verboseEcho("Skipping log file clear (clear_after_upload is false)");
            $logger->info("Skipped clearing log file: {$filePath}");
        }

        return $finding;
    } catch (Exception $e) {
        $errorMsg = "Error processing log file {$filePath}: " . $e->getMessage();
        $logger->error($errorMsg);
        $verboseEcho($errorMsg);
        return null;
    }
}

// Build the consolidated end-of-run email body from all collected findings.
function buildConsolidatedBody(array $findings)
{
    $drives = array_values(array_filter($findings, fn($f) => ($f['type'] ?? '') === 'low_disk'));
    $s3Fail = array_values(array_filter($findings, fn($f) => ($f['type'] ?? '') === 's3_failure'));
    $errs   = array_values(array_filter($findings, fn($f) => ($f['type'] ?? '') === 'errors'));

    $totalErrorLines = array_sum(array_map(fn($f) => $f['error_count'], $errs));

    $lines = [];
    $lines[] = 'Run completed at ' . date('Y-m-d H:i:s T');
    $lines[] = sprintf(
        'Summary: %d drive alert(s), %d S3 upload failure(s), %d log file(s) with errors (%d error line(s) total)',
        count($drives), count($s3Fail), count($errs), $totalErrorLines
    );
    $lines[] = str_repeat('=', 78);

    if (!empty($drives)) {
        $lines[] = '';
        $lines[] = '### LOW DISK SPACE';
        foreach ($drives as $d) {
            $lines[] = sprintf(
                "- %s: %.2f%% free (%s of %s)",
                $d['path'], $d['free_percent'],
                $d['free_human'], $d['total_human']
            );
        }
    }

    if (!empty($s3Fail)) {
        $lines[] = '';
        $lines[] = '### S3 UPLOAD FAILURES (local file preserved, NOT cleared)';
        foreach ($s3Fail as $f) {
            $lines[] = "- [{$f['log_name']}] {$f['file_path']}";
            $lines[] = "    Error: {$f['error']}";
        }
    }

    if (!empty($errs)) {
        $lines[] = '';
        $lines[] = '### LOGS WITH ERRORS';
        foreach ($errs as $f) {
            $lines[] = '';
            $lines[] = "--- [{$f['log_name']}] {$f['file_basename']} — {$f['error_count']} error(s) ---";
            $lines[] = 'First ' . count($f['error_sample']) . ':';
            foreach ($f['error_sample'] as $line) {
                $lines[] = '  ' . $line;
            }
            if (!empty($f['presigned_url'])) {
                $lines[] = '';
                $lines[] = 'Download full log (link valid for 7 days):';
                $lines[] = '  ' . $f['presigned_url'];
            }
        }
    }

    return implode("\n", $lines);
}

// Send the single consolidated email if there's anything to report.
function sendConsolidatedReport(array $findings, $emailService, $logger, $isVerbose, $serverName)
{
    $verboseEcho = function($message) use ($isVerbose) {
        if ($isVerbose) {
            echo date('Y-m-d H:i:s') . ' - ' . $message . PHP_EOL;
        }
    };

    if (empty($findings)) {
        $verboseEcho('No findings to report — skipping consolidated email');
        $logger->info('No findings to report — no email sent');
        return;
    }

    // Union of all alert_emails across all findings, deduped.
    $recipients = [];
    foreach ($findings as $f) {
        foreach (($f['alert_emails'] ?? []) as $e) {
            $recipients[] = $e;
        }
    }
    $recipients = array_values(array_unique(array_filter(array_map('trim', $recipients))));

    if (empty($recipients)) {
        $verboseEcho('Findings exist but no recipients configured — skipping email');
        $logger->warning('Findings exist but no recipients configured — no email sent');
        return;
    }

    $drives = array_filter($findings, fn($f) => ($f['type'] ?? '') === 'low_disk');
    $s3Fail = array_filter($findings, fn($f) => ($f['type'] ?? '') === 's3_failure');
    $errs   = array_filter($findings, fn($f) => ($f['type'] ?? '') === 'errors');

    $parts = [];
    if (!empty($drives)) $parts[] = count($drives) . ' disk';
    if (!empty($s3Fail)) $parts[] = count($s3Fail) . ' S3 fail';
    if (!empty($errs))   $parts[] = count($errs) . ' error log' . (count($errs) === 1 ? '' : 's');
    $subject = 'Server Health Report — ' . implode(', ', $parts);

    $body = buildConsolidatedBody($findings);

    $verboseEcho('Sending consolidated report to: ' . implode(', ', $recipients));
    try {
        $emailService->sendEmail($recipients, $subject, $body);
        $logger->info('Consolidated report sent to ' . implode(', ', $recipients) . ' (' . count($findings) . ' finding(s))');
        $verboseEcho('Consolidated report sent successfully');
    } catch (Exception $e) {
        $errorMsg = 'Failed to send consolidated report: ' . $e->getMessage();
        $logger->error($errorMsg);
        $verboseEcho($errorMsg);
    }
}

try {
    // Load .env file
    verboseEcho('Loading .env file');
    $dotenv = Dotenv::createImmutable(__DIR__);
    $dotenv->load();

    // Set timezone from LOCAL_TIMEZONE, default to UTC if invalid or missing
    $timezone = !empty($_ENV['LOCAL_TIMEZONE']) ? $_ENV['LOCAL_TIMEZONE'] : 'UTC';
    try {
        date_default_timezone_set($timezone);
        verboseEcho('Starting system monitor script');
        verboseEcho("Set timezone to: {$timezone}");
    } catch (Exception $e) {
        $warning = "Invalid LOCAL_TIMEZONE '{$timezone}', falling back to UTC: " . $e->getMessage();
        $logger->warning($warning);
        verboseEcho($warning);
        date_default_timezone_set('UTC');
        $timezone = 'UTC';
    }

    // Get server name, default to 'DEFAULT SERVER' if missing or empty
    $serverName = !empty($_ENV['SERVER_NAME']) ? $_ENV['SERVER_NAME'] : 'DEFAULT SERVER';
    $serverSlug = sluggify($serverName);
    $serverNameNoSpaces = removeSpaces($serverName);
    verboseEcho("Using server name: {$serverName} (slug: {$serverSlug}, no spaces: {$serverNameNoSpaces})");

    // Load configuration
    verboseEcho('Loading config.json');
    $config = json_decode(file_get_contents('config.json'), true);
    if (json_last_error() !== JSON_ERROR_NONE) {
        throw new Exception('Failed to parse config.json: ' . json_last_error_msg());
    }

    // Initialize AWS S3 client
    verboseEcho('Initializing AWS S3 client');
    $s3Client = new S3Client([
        'version' => 'latest',
        'region'  => $_ENV['AWS_REGION'],
        'credentials' => [
            'key'    => $_ENV['AWS_ACCESS_KEY'],
            'secret' => $_ENV['AWS_SECRET_KEY'],
        ],
        'http' => [
            'connect_timeout' => 10,
            // No transfer timeout — large log files can take a while to upload
        ],
    ]);

    // Initialize Email Service
    verboseEcho('Initializing Email Service');
    $emailService = new EmailService($_ENV, $isVerbose, $serverName);

    // Findings accumulator — every drive/log issue lands here, then gets sent
    // as ONE consolidated email at the end of the run.
    $findings = [];

    // Process drives
    verboseEcho('Processing drives');
    foreach ($config['drives'] as $drive) {
        try {
            verboseEcho("Checking drive: {$drive['path']}");
            if (!is_dir($drive['path']) || strpos($drive['path'], '/dev/') === 0) {
                throw new Exception("Invalid drive path: {$drive['path']} (must be a valid directory, not a device node)");
            }

            $freeSpace = disk_free_space($drive['path']);
            $totalSpace = disk_total_space($drive['path']);

            if ($freeSpace === false || $totalSpace === false) {
                throw new Exception("Unable to get disk space for {$drive['path']}");
            }

            $freePercent = ($totalSpace > 0) ? ($freeSpace / $totalSpace) * 100 : 0;
            verboseEcho(sprintf(
                "Drive %s: %.2f%% free (%s free, %s total)",
                $drive['path'], $freePercent,
                formatBytes($freeSpace), formatBytes($totalSpace)
            ));

            if ($freePercent < $drive['threshold']) {
                $logger->info("Low disk space on {$drive['path']}: " . sprintf('%.2f%%', $freePercent));
                $findings[] = [
                    'type'         => 'low_disk',
                    'path'         => $drive['path'],
                    'free_percent' => $freePercent,
                    'free_human'   => formatBytes($freeSpace),
                    'total_human'  => formatBytes($totalSpace),
                    'alert_emails' => $drive['alert_emails'] ?? [],
                ];
            }
        } catch (Exception $e) {
            $errorMsg = "Error processing drive {$drive['path']}: " . $e->getMessage();
            $logger->error($errorMsg);
            verboseEcho($errorMsg);
        }
    }

    // Process logs
    verboseEcho('Processing logs');
    foreach ($config['logs'] as $log) {
        try {
            if (strpos($log['path'], '*') !== false) {
                $matchedFiles = glob($log['path']);
                if (empty($matchedFiles)) {
                    $warning = "No log files found matching pattern: {$log['path']}";
                    $logger->warning($warning);
                    verboseEcho($warning);
                    continue;
                }
                verboseEcho("Found " . count($matchedFiles) . " files matching pattern: {$log['path']}");
                foreach ($matchedFiles as $filePath) {
                    $finding = processLogFile($log, $filePath, $s3Client, $logger, $isVerbose, $serverSlug, $serverNameNoSpaces);
                    if ($finding !== null) {
                        $findings[] = $finding;
                    }
                }
            } else {
                verboseEcho("Checking log: {$log['name']} ({$log['path']})");
                if (!file_exists($log['path'])) {
                    $warning = "Log file not found: {$log['path']}";
                    $logger->warning($warning);
                    verboseEcho($warning);
                    continue;
                }
                $finding = processLogFile($log, $log['path'], $s3Client, $logger, $isVerbose, $serverSlug, $serverNameNoSpaces);
                if ($finding !== null) {
                    $findings[] = $finding;
                }
            }
        } catch (Exception $e) {
            $errorMsg = "Error processing log {$log['name']}: " . $e->getMessage();
            $logger->error($errorMsg);
            verboseEcho($errorMsg);
        }
    }

    // ONE consolidated email per run — covers all drives + all log files.
    sendConsolidatedReport($findings, $emailService, $logger, $isVerbose, $serverName);

    verboseEcho('System monitor script completed successfully');
} catch (Exception $e) {
    $errorMsg = "Script failed: " . $e->getMessage();
    $logger->error($errorMsg);
    verboseEcho($errorMsg);
    exit(1);
}

/**
 * Format bytes to human-readable string
 */
function formatBytes($bytes)
{
    $units = ['B', 'KB', 'MB', 'GB', 'TB'];
    $bytes = max($bytes, 0);
    $pow = floor(($bytes ? log($bytes) : 0) / log(1024));
    $pow = min($pow, count($units) - 1);
    $bytes /= pow(1024, $pow);
    return round($bytes, 2) . ' ' . $units[$pow];
}

/**
 * Check log file for errors based on language/pattern and error level
 */
function checkLogForErrors($filePath, $language, $errorLevel = 'WARNING')
{
    $errors = [];
    $patterns = [
        'php' => [
            'ERROR' => '/ERROR:/i',
            'WARNING' => '/(ERROR|WARNING):/i'
        ],
        'python' => [
            'ERROR' => '/(Traceback|Exception|Error):/i',
            'WARNING' => '/(Traceback|Exception|Error|Warning):/i'
        ],
        'javascript' => [
            'ERROR' => '/Error:/i',
            'WARNING' => '/(Error|Warning):/i'
        ],
        'nginx' => [
            'ERROR' => '/\[error\]/i',
            'WARNING' => '/\[error|\[warn\]/i'
        ],
        'apache' => [
            'ERROR' => '/\[error\]/i',
            'WARNING' => '/\[error|\[warn\]/i'
        ],
        'icecast' => [
            'ERROR' => '/\[ERROR\]/i',
            'WARNING' => '/\[ERROR|\[WARN\]/i'
        ],
        'woocommerce' => [
            'ERROR' => '/CRITICAL/i',
            'WARNING' => '/(CRITICAL|ERROR|WARNING)/i'
        ],
        'laravel' => [
            'ERROR' => '/production\.ERROR/i',
            'WARNING' => '/(production\.ERROR|production\.WARNING)/i'
        ]
    ];

    // Default to generic patterns if language not specified
    $language = strtolower($language);
    if (!isset($patterns[$language])) {
        $patterns[$language] = [
            'ERROR' => '/ERROR:/i',
            'WARNING' => '/(ERROR|WARNING):/i'
        ];
    }

    $pattern = $patterns[$language][$errorLevel] ?? $patterns[$language]['WARNING'];

    $handle = fopen($filePath, 'r');
    if ($handle) {
        while (($line = fgets($handle)) !== false) {
            if (preg_match($pattern, $line)) {
                $errors[] = trim($line);
            }
        }
        fclose($handle);
    }

    return $errors;
}
