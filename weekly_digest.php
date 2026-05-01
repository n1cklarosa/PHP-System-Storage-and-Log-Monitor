<?php
require 'vendor/autoload.php';

use Dotenv\Dotenv;
use Aws\S3\S3Client;
use Monolog\Logger;
use Monolog\Handler\StreamHandler;
use Monolog\Level;

spl_autoload_register(function ($class) {
    $file = str_replace('\\', '/', $class) . '.php';
    if (file_exists($file)) {
        require $file;
    }
});

$options = getopt('', ['verbose', 'email:', 'days:']);
$isVerbose = isset($options['verbose']);
$extraEmail = isset($options['email']) ? trim((string)$options['email']) : null;
$days = isset($options['days']) ? max(1, (int)$options['days']) : 7;

$logger = new Logger('weekly_digest');
$logger->pushHandler(new StreamHandler('logs/digest.log', Level::Info));

function digestEcho($message)
{
    global $isVerbose;
    if ($isVerbose) {
        echo date('Y-m-d H:i:s') . ' - ' . $message . PHP_EOL;
    }
}

function digestSluggify($string)
{
    $slug = strtolower($string);
    $slug = preg_replace('/[^a-z0-9]+/', '-', $slug);
    $slug = trim($slug, '-');
    $slug = preg_replace('/-+/', '-', $slug);
    return $slug ?: 'default-server';
}

function digestFormatBytes($bytes)
{
    $units = ['B', 'KB', 'MB', 'GB', 'TB'];
    $bytes = max($bytes, 0);
    $pow = floor(($bytes ? log($bytes) : 0) / log(1024));
    $pow = min($pow, count($units) - 1);
    $bytes /= pow(1024, $pow);
    return round($bytes, 2) . ' ' . $units[$pow];
}

try {
    digestEcho('Loading .env');
    $dotenv = Dotenv::createImmutable(__DIR__);
    $dotenv->load();

    $timezone = !empty($_ENV['LOCAL_TIMEZONE']) ? $_ENV['LOCAL_TIMEZONE'] : 'UTC';
    try {
        date_default_timezone_set($timezone);
    } catch (Exception $e) {
        $logger->warning("Invalid LOCAL_TIMEZONE '{$timezone}', falling back to UTC");
        date_default_timezone_set('UTC');
        $timezone = 'UTC';
    }

    $serverName = !empty($_ENV['SERVER_NAME']) ? $_ENV['SERVER_NAME'] : 'DEFAULT SERVER';
    $serverSlug = digestSluggify($serverName);
    $serverNoSpaces = str_replace(' ', '-', $serverName);
    digestEcho("Server: {$serverName} (slug: {$serverSlug}), window: {$days} days");

    digestEcho('Loading config.json');
    $config = json_decode(file_get_contents('config.json'), true);
    if (json_last_error() !== JSON_ERROR_NONE) {
        throw new Exception('Failed to parse config.json: ' . json_last_error_msg());
    }

    // Recipients = union of all alert_emails in config (drives + logs) + optional --email
    $recipients = [];
    foreach (($config['drives'] ?? []) as $d) {
        foreach (($d['alert_emails'] ?? []) as $e) {
            $recipients[] = $e;
        }
    }
    foreach (($config['logs'] ?? []) as $l) {
        foreach (($l['alert_emails'] ?? []) as $e) {
            $recipients[] = $e;
        }
    }
    if (!empty($extraEmail)) {
        $recipients[] = $extraEmail;
    }
    $recipients = array_values(array_unique(array_filter(array_map('trim', $recipients))));
    if (empty($recipients)) {
        throw new Exception('No recipients found in config.json and no --email provided');
    }
    digestEcho('Recipients: ' . implode(', ', $recipients));

    digestEcho('Initializing AWS S3 client');
    $s3Client = new S3Client([
        'version' => 'latest',
        'region'  => $_ENV['AWS_REGION'],
        'credentials' => [
            'key'    => $_ENV['AWS_ACCESS_KEY'],
            'secret' => $_ENV['AWS_SECRET_KEY'],
        ],
        'http' => ['connect_timeout' => 10],
    ]);

    digestEcho('Initializing Email Service');
    $emailService = new EmailService($_ENV, $isVerbose, $serverName);

    $prefix = rtrim($_ENV['AWS_S3_PATH'], '/') . '/' . $serverSlug . '/';
    $bucket = $_ENV['AWS_S3_BUCKET'];
    digestEcho("Listing s3://{$bucket}/{$prefix}");

    $cutoff = (new DateTimeImmutable())->modify("-{$days} days");
    $tz = new DateTimeZone($timezone);
    $objects = [];

    $paginator = $s3Client->getPaginator('ListObjectsV2', [
        'Bucket' => $bucket,
        'Prefix' => $prefix,
    ]);
    foreach ($paginator as $page) {
        foreach (($page['Contents'] ?? []) as $obj) {
            $lastModified = $obj['LastModified'];
            if (!($lastModified instanceof \DateTimeInterface)) {
                continue;
            }
            if ($lastModified < $cutoff) {
                continue;
            }
            $objects[] = [
                'Key' => $obj['Key'],
                'LastModified' => $lastModified,
                'Size' => (int)$obj['Size'],
            ];
        }
    }
    digestEcho('Found ' . count($objects) . " objects in last {$days} days");

    if (empty($objects)) {
        $body = "No log files were uploaded in the last {$days} days.\n";
        $body .= "Bucket: s3://{$bucket}/{$prefix}\n";
        digestEcho('Sending empty digest');
        $emailService->sendEmail($recipients, "Weekly Log Digest (no uploads in last {$days} days)", $body);
        $logger->info("Empty digest sent to " . implode(', ', $recipients));
        digestEcho('Done');
        exit(0);
    }

    // Group by source filename — strips the trailing _{server}_{YYYYMMDD_HHMMSS}.log
    // so daily snapshots of the same source land in one group.
    $groups = [];
    foreach ($objects as $o) {
        $base = basename($o['Key']);
        $stem = preg_replace('/\.log$/i', '', $base);
        if (preg_match('/^(.*)_(\d{8}_\d{6})$/', $stem, $m)) {
            $stem = $m[1];
        }
        $suffix = '_' . $serverNoSpaces;
        if ($suffix !== '_' && substr($stem, -strlen($suffix)) === $suffix) {
            $stem = substr($stem, 0, -strlen($suffix));
        }
        $groupKey = ($stem === '') ? $base : $stem;
        $groups[$groupKey][] = $o;
    }
    ksort($groups);

    $lines = [];
    $lines[] = "Weekly Log Digest — last {$days} days";
    $lines[] = "Bucket: s3://{$bucket}/{$prefix}";
    $lines[] = 'Total objects: ' . count($objects);
    $lines[] = 'Generated: ' . (new DateTimeImmutable('now', $tz))->format('Y-m-d H:i:s T');
    $lines[] = 'All download links below are valid for 7 days.';
    $lines[] = '';

    $totalSize = 0;
    foreach ($groups as $groupKey => $items) {
        usort($items, fn($a, $b) => $b['LastModified'] <=> $a['LastModified']);
        $count = count($items);
        $lines[] = "=== {$groupKey} ({$count} upload" . ($count === 1 ? '' : 's') . ') ===';
        foreach ($items as $o) {
            $totalSize += $o['Size'];
            try {
                $cmd = $s3Client->getCommand('GetObject', [
                    'Bucket' => $bucket,
                    'Key'    => $o['Key'],
                ]);
                $request = $s3Client->createPresignedRequest($cmd, '+7 days');
                $url = (string)$request->getUri();
            } catch (Exception $e) {
                $logger->error("Failed to presign {$o['Key']}: " . $e->getMessage());
                $url = '(failed to generate link — check logs/digest.log)';
            }
            $when = (clone $o['LastModified'])->setTimezone($tz)->format('Y-m-d H:i:s T');
            $size = digestFormatBytes($o['Size']);
            $lines[] = "  [{$when}]  ({$size})";
            $lines[] = "    {$url}";
        }
        $lines[] = '';
    }

    $lines[] = 'Combined size: ' . digestFormatBytes($totalSize);

    $body = implode("\n", $lines);
    $subject = 'Weekly Log Digest — ' . count($objects) . ' file' . (count($objects) === 1 ? '' : 's') . " ({$days} days)";

    digestEcho("Sending digest to: " . implode(', ', $recipients));
    $emailService->sendEmail($recipients, $subject, $body);
    $logger->info("Digest sent to " . implode(', ', $recipients) . " ({$days} days, " . count($objects) . ' files)');
    digestEcho('Done');
} catch (Exception $e) {
    $errorMsg = 'Digest script failed: ' . $e->getMessage();
    $logger->error($errorMsg);
    fwrite(STDERR, $errorMsg . PHP_EOL);
    exit(1);
}
