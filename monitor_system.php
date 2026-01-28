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

    // Restore original ownership and permissions if changed
    if (!chown($filePath, $owner)) {
        throw new Exception("Failed to restore owner for {$filePath}");
    }
    if (!chgrp($filePath, $group)) {
        throw new Exception("Failed to restore group for {$filePath}");
    }
    if (!chmod($filePath, $perms)) {
        throw new Exception("Failed to restore permissions for {$filePath}");
    }
}

// Function to process a single log file
function processLogFile($log, $filePath, $s3Client, $emailService, $logger, $isVerbose, $serverSlug, $serverNameNoSpaces)
{
    global $isVerbose as $globalVerbose;

    // Helper for verbose echo within this function
    $verboseEcho = function($message) use ($isVerbose) {
        if ($isVerbose) {
            echo date('Y-m-d H:i:s') . ' - ' . $message . PHP_EOL;
        }
    };

    try {
        $verboseEcho("Processing file: {$filePath}");

        // Upload to S3
        $timestamp = date('Ymd_His');
        $fileBasename = basename($filePath);
        $s3Key = $_ENV['AWS_S3_PATH'] . "/{$serverSlug}/{$log['name']}_{$fileBasename}_{$serverNameNoSpaces}_{$timestamp}.log";

        $verboseEcho("Uploading {$filePath} to S3 as {$s3Key}");
        $result = $s3Client->putObject([
            'Bucket' => $_ENV['AWS_S3_BUCKET'],
            'Key'    => $s3Key,
            'SourceFile' => $filePath,
            'ACL'    => 'private',
        ]);

        $logger->info("Uploaded {$filePath} to S3: {$s3Key}");
        $verboseEcho("Upload successful");

        // Generate temporary download link if verbose
        if ($isVerbose) {
            try {
                $cmd = $s3Client->getCommand('GetObject', [
                    'Bucket' => $_ENV['AWS_S3_BUCKET'],
                    'Key'    => $s3Key,
                ]);
                $request = $s3Client->createPresignedRequest($cmd, '+30 minutes');
                $presignedUrl = (string)$request->getUri();
                $verboseEcho("Temporary download link (expires in 30 minutes): {$presignedUrl}");
            } catch (Exception $e) {
                $errorMsg = "Failed to generate presigned URL for {$s3Key}: " . $e->getMessage();
                $logger->error($errorMsg);
                $verboseEcho($errorMsg);
            }
        }

        // Check for errors if specified
        if (!empty($log['check_errors'])) {
            $errorLevel = !empty($log['error_level']) && in_array(strtoupper($log['error_level']), ['ERROR', 'WARNING'])
                ? strtoupper($log['error_level'])
                : 'WARNING';
            $verboseEcho("Checking {$log['name']} for errors (language: {$log['check_errors']}, error level: {$errorLevel})");
            $errors = checkLogForErrors($filePath, $log['check_errors'], $errorLevel);

            if (!empty($errors)) {
                $errorCount = count($errors);
                $message = "Errors found in {$log['name']} log ({$fileBasename}):\n";
                $message .= "Total errors: {$errorCount}\n\n";
                $message .= "First 10 errors:\n";
                $message .= implode("\n", array_slice($errors, 0, 10));

                $verboseEcho("Found {$errorCount} errors, sending alert to " . implode(', ', $log['alert_emails']));
                try {
                    $emailService->sendEmail(
                        $log['alert_emails'],
                        "Error Alert: {$log['name']} Log",
                        $message
                    );
                    $logger->info("Error alert sent for {$log['name']} ({$fileBasename}) with {$errorCount} errors");
                    $verboseEcho("Error alert sent successfully");
                } catch (Exception $e) {
                    $errorMsg = "Failed to send error alert for {$log['name']}: " . $e->getMessage();
                    $logger->error($errorMsg);
                    $verboseEcho($errorMsg);
                }
            } else {
                $verboseEcho("No errors found in {$log['name']} ({$fileBasename})");
            }
        }

        // Clear the log file while preserving ownership and permissions (if enabled)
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
    } catch (Exception $e) {
        $errorMsg = "Error processing log file {$filePath}: " . $e->getMessage();
        $logger->error($errorMsg);
        $verboseEcho($errorMsg);
    }
}

try {
    verboseEcho('Starting system monitor script');

    // Load .env file
    verboseEcho('Loading .env file');
    $dotenv = Dotenv::createImmutable(__DIR__);
    $dotenv->load();

    // Set timezone from LOCAL_TIMEZONE, default to UTC if invalid or missing
    $timezone = !empty($_ENV['LOCAL_TIMEZONE']) ? $_ENV['LOCAL_TIMEZONE'] : 'UTC';
    try {
        date_default_timezone_set($timezone);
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
    ]);

    // Initialize Email Service
    verboseEcho('Initializing Email Service');
    $emailService = new EmailService($_ENV, $isVerbose, $serverName);

    // Process drives
    verboseEcho('Processing drives');
    foreach ($config['drives'] as $drive) {
        try {
            verboseEcho("Checking drive: {$drive['path']}");
            // Validate drive path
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
                $drive['path'],
                $freePercent,
                formatBytes($freeSpace),
                formatBytes($totalSpace)
            ));

            if ($freePercent < $drive['threshold']) {
                $message = "Low disk space alert for {$drive['path']}:\n";
                $message .= sprintf("Free space: %.2f%%\n", $freePercent);
                $message .= sprintf(
                    "Free: %s, Total: %s",
                    formatBytes($freeSpace),
                    formatBytes($totalSpace)
                );

                verboseEcho("Sending low disk space alert for {$drive['path']} to " . implode(', ', $drive['alert_emails']));
                try {
                    $emailService->sendEmail(
                        $drive['alert_emails'],
                        "Low Disk Space Alert: {$drive['path']}",
                        $message
                    );
                    $logger->info("Low disk space alert sent for {$drive['path']}");
                    verboseEcho("Alert sent successfully");
                } catch (Exception $e) {
                    $errorMsg = "Failed to send low disk space alert for {$drive['path']}: " . $e->getMessage();
                    $logger->error($errorMsg);
                    verboseEcho($errorMsg);
                    // Continue processing other drives/logs
                }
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
            // Check if path contains wildcard pattern
            if (strpos($log['path'], '*') !== false) {
                // Use glob to find matching files
                $matchedFiles = glob($log['path']);
                if (empty($matchedFiles)) {
                    $warning = "No log files found matching pattern: {$log['path']}";
                    $logger->warning($warning);
                    verboseEcho($warning);
                    continue;
                }
                verboseEcho("Found " . count($matchedFiles) . " files matching pattern: {$log['path']}");

                // Process each matched file
                foreach ($matchedFiles as $filePath) {
                    processLogFile($log, $filePath, $s3Client, $emailService, $logger, $isVerbose, $serverSlug, $serverNameNoSpaces);
                }
            } else {
                // Single file processing
                verboseEcho("Checking log: {$log['name']} ({$log['path']})");
                if (!file_exists($log['path'])) {
                    $warning = "Log file not found: {$log['path']}";
                    $logger->warning($warning);
                    verboseEcho($warning);
                    continue;
                }
                processLogFile($log, $log['path'], $s3Client, $emailService, $logger, $isVerbose, $serverSlug, $serverNameNoSpaces);
            }
        } catch (Exception $e) {
            $errorMsg = "Error processing log {$log['name']}: " . $e->getMessage();
            $logger->error($errorMsg);
            verboseEcho($errorMsg);
        }
    }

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
