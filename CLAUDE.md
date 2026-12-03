# CLAUDE.md

This file provides guidance to Claude Code (claude.ai/code) when working with code in this repository.

## Project Overview

This is a PHP-based server monitoring script designed to run as a daily cron job for WordPress servers. It monitors disk space, uploads log files to AWS S3, detects errors in logs, and sends email alerts to administrators.

**Primary use case**: Automated daily maintenance for WordPress servers to clear logs, archive them to S3, and alert on disk space or error conditions.

## Common Commands

### Installation and Setup
```bash
# Install dependencies
composer install

# Create logs directory
mkdir logs && chmod 775 logs

# Setup configuration files
cp .env.example .env
cp config.json.example config.json
# Then edit .env and config.json with your settings
```

### Running the Script
```bash
# Run normally (silent mode)
php monitor_system.php

# Run with verbose output for debugging
php monitor_system.php --verbose
```

### Testing
```bash
# Run tests (if tests are added)
composer test
```

### Cron Setup
```bash
# Edit crontab for the appropriate user
crontab -u monitor -e

# Example: Run daily at midnight
0 0 * * * php /path/to/HDD_CHECKER/monitor_system.php >> /path/to/cron.log 2>&1

# Example: Run hourly with verbose output
0 * * * * php /path/to/HDD_CHECKER/monitor_system.php --verbose >> /path/to/verbose.log 2>&1
```

## Architecture

### Core Components

**monitor_system.php** (main entry point)
- Loads configuration from `.env` and `config.json`
- Initializes AWS S3 client and EmailService
- Processes drives sequentially: checks disk space, sends alerts if threshold breached
- Processes logs sequentially: uploads to S3, checks for errors, sends alerts, clears file
- Uses Monolog for persistent logging to `logs/monitor.log`
- Supports `--verbose` flag for detailed console output

**EmailService.php** (email abstraction)
- Supports two email providers: AWS SES or SMTP (configured via `EMAIL_PROVIDER` in `.env`)
- Automatically prefixes subjects with `[SERVER_NAME]` for multi-server identification
- Logs all email operations to `logs/email.log`
- Creates raw MIME messages for AWS SES
- Uses PHPMailer for SMTP

**config.json** (monitoring configuration)
```json
{
  "drives": [
    {
      "path": "/",                     // Mount point to monitor
      "threshold": 20,                  // Alert if free space < 20%
      "alert_emails": ["admin@..."]     // Recipients for alerts
    }
  ],
  "logs": [
    {
      "name": "application",            // Descriptive name for S3 filename
      "path": "/var/log/app.log",       // Path to log file (supports wildcards like *.log)
      "check_errors": "php",            // Language type: php|python|javascript|nginx|apache|icecast|woocommerce|laravel|null
      "error_level": "ERROR",           // ERROR (errors only) or WARNING (errors + warnings)
      "clear_after_upload": true,       // Whether to clear log after upload (default: true)
      "alert_emails": ["dev@..."]       // Recipients for error alerts
    }
  ]
}
```

**.env** (credentials and settings)
- AWS credentials: `AWS_ACCESS_KEY`, `AWS_SECRET_KEY`, `AWS_REGION`
- S3 settings: `AWS_S3_BUCKET`, `AWS_S3_PATH` (folder prefix)
- Email settings: `EMAIL_PROVIDER` (aws|smtp), `EMAIL_FROM`, SMTP credentials
- `LOCAL_TIMEZONE`: PHP timezone for timestamps (e.g., "America/New_York")
- `SERVER_NAME`: Identifies server in S3 paths and email subjects

### Data Flow

1. **Initialization**: Load `.env` → Set timezone → Load `config.json` → Initialize S3 client and EmailService
2. **Drive Monitoring Loop**:
   - For each drive in `config.drives`:
     - Validate path (must be directory, not device node)
     - Check free space percentage using `disk_free_space()` / `disk_total_space()`
     - If below threshold → Send email alert via EmailService
3. **Log Processing Loop**:
   - For each log in `config.logs`:
     - Upload to S3: `logs/{server-slug}/{log-name}_{server-name}_{timestamp}.log`
     - If `check_errors` is set → Scan log with language-specific regex patterns
     - If errors found → Send email with first 10 errors and total count
     - Clear log file using `clearLogFile()` (preserves ownership/permissions)
4. **Error Handling**: All exceptions are caught, logged to `logs/monitor.log`, and script continues processing remaining items

### Key Functions

**processLogFile($log, $filePath, ...)** ([monitor_system.php:83-186](monitor_system.php#L83-L186))
- Processes a single log file: upload to S3, check for errors, send alerts, clear if enabled
- Called for each matched file when using wildcard patterns
- Handles all S3 upload, error detection, email alerting, and file clearing logic
- Generates unique S3 keys with filename, server name, and timestamp

**clearLogFile($filePath)** ([monitor_system.php:54-80](monitor_system.php#L54-L80))
- Captures original file ownership (uid, gid) and permissions (mode)
- Clears file using `file_put_contents($filePath, '', LOCK_EX)`
- Restores original ownership with `chown()` and `chgrp()`
- Restores original permissions with `chmod()`
- Critical for WordPress servers where logs are owned by `www-data`

**checkLogForErrors($filePath, $language, $errorLevel)** ([monitor_system.php:416-478](monitor_system.php#L416-L478))
- Reads log file line-by-line and applies regex patterns
- Supports 8 languages with distinct error patterns:
  - `php`: `/ERROR:/i` or `/(ERROR|WARNING):/i`
  - `python`: `/(Traceback|Exception|Error):/i` or adds `Warning`
  - `javascript`: `/Error:/i` or `/(Error|Warning):/i`
  - `nginx`: `/\[error\]/i` or `/\[error|\[warn\]/i`
  - `apache`: `/\[error\]/i` or `/\[error|\[warn\]/i`
  - `icecast`: `/\[ERROR\]/i` or `/\[ERROR|\[WARN\]/i`
  - `woocommerce`: `/CRITICAL/i` or `/(CRITICAL|ERROR|WARNING)/i`
  - `laravel`: `/production\.ERROR/i` or `/(production\.ERROR|production\.WARNING)/i`
- Returns array of matching lines

**sluggify($string)** ([monitor_system.php:37-45](monitor_system.php#L37-L45))
- Converts server name to URL-safe slug for S3 paths
- Example: "Production Server" → "production-server"

**removeSpaces($string)** ([monitor_system.php:48-51](monitor_system.php#L48-L51))
- Replaces spaces with hyphens for filenames
- Example: "Production Server" → "Production-Server"

## Important Behaviors

### Wildcard Path Support
The script supports wildcard patterns in log file paths using `*`. This is useful for logs with dates or dynamic filenames:
- Pattern: `/var/www/sitehq.com.au/wp-content/uploads/wc-logs/fatal-errors-*.log`
- Matches: All files like `fatal-errors-2026-01-08-hash.log`
- Each matched file is processed individually: uploaded to S3, checked for errors, optionally cleared
- Use this for WooCommerce logs which include dates in filenames

### Clear After Upload
The `clear_after_upload` parameter (default: `true`) controls whether log files are cleared after successful upload:
- Set to `false` for WooCommerce logs to preserve them after upload
- Set to `true` for Laravel/PHP debug logs to clear disk space
- When disabled, logs are still uploaded and checked for errors, but not cleared

### File Permissions
The script interacts with log files that may be owned by web server users (e.g., `www-data`, `apache`). The `clearLogFile()` function is specifically designed to preserve original ownership and permissions when clearing files. When modifying this functionality, ensure:
- Original file stats are captured before modification
- Files are cleared with exclusive locks (`LOCK_EX`)
- Ownership and permissions are restored after clearing
- The script user has read/write access to target logs (add to `www-data` group if needed)

### Error Recovery
The script is designed to be fault-tolerant:
- Exceptions during drive checks don't stop log processing
- Exceptions during log processing don't stop subsequent logs
- Email failures are logged but don't halt the script
- All errors are logged to `logs/monitor.log` for debugging

### S3 Upload Paths
Log files are uploaded to S3 with a specific structure:
```
{AWS_S3_PATH}/{server-slug}/{log-name}_{server-name-no-spaces}_{timestamp}.log

Example:
logs/production-server/application_Production-Server_20260128_103045.log
```

This allows multiple servers to upload to the same bucket without conflicts.

### Email Alert Format
All emails include:
- Subject prefix: `[{SERVER_NAME}]` (e.g., `[Production Server] Low Disk Space Alert`)
- Body prefix: `Server: {SERVER_NAME}\n\n`
- This enables multi-server monitoring with clear server identification

## Development Notes

### Dependencies
- **PHP**: Requires 8.1+
- **Composer packages**:
  - `aws/aws-sdk-php`: S3 and SES client
  - `vlucas/phpdotenv`: Environment variable loading
  - `monolog/monolog`: Logging (version 3.7+ required)
  - `phpmailer/phpmailer`: SMTP email support

### Logging
- **logs/monitor.log**: All script operations, errors, and state changes
- **logs/email.log**: Email service operations (setup, sending, failures)
- Both logs use Monolog with `Level::Info` threshold

### Timezone Handling
The script sets PHP's default timezone from `LOCAL_TIMEZONE` in `.env`. This affects:
- Timestamp generation in S3 filenames (`Ymd_His` format)
- Console output timestamps in verbose mode
- Falls back to `UTC` if timezone is invalid or missing

### Verbose Mode
When `--verbose` flag is used:
- All operations echo to console with timestamps
- EmailService prefixes output with "EmailService - "
- S3 pre-signed URLs (30-minute expiry) are generated and displayed
- Useful for debugging cron jobs (redirect to log file)

## Configuration Gotchas

1. **Drive paths**: Must be mount points (e.g., `/`, `/mnt/data`), not device nodes (e.g., `/dev/sda1`). Use `df -h` to find valid paths.

2. **Wildcard paths**: Use `*` for dynamic filenames like `/path/to/logs/error-*.log`. Each matched file is uploaded with a unique S3 key including the base filename.

3. **clear_after_upload**:
   - Defaults to `true` if omitted (backward compatible)
   - Set to `false` for logs you want to preserve (e.g., WooCommerce)
   - Set to `true` for logs you want cleared to save disk space

4. **Error levels**:
   - `ERROR`: Matches only error patterns
   - `WARNING`: Matches both error and warning patterns (default)
   - Case-insensitive

5. **check_errors**: Supported values: `php`, `python`, `javascript`, `nginx`, `apache`, `icecast`, `woocommerce`, `laravel`, or `null` to skip error checking

6. **alert_emails**: Can be empty array `[]` to suppress alerts for a specific drive or log

7. **SERVER_NAME**: Used in both S3 paths (slugified) and email subjects/bodies. Defaults to "DEFAULT SERVER" if missing.

8. **AWS SES**: Requires account out of sandbox mode, or recipient emails must be verified in sandbox mode

## File Permissions Checklist

When setting up on a new server:
- Script user must have read access to all log files in `config.json`
- Script user must have write access to log files for clearing
- Script user must have write access to `logs/` directory for Monolog
- Consider adding script user to web server group: `sudo usermod -aG www-data scriptuser`
- Set log directory permissions: `chmod 775 logs/`
- Test file access: `sudo -u scriptuser cat /var/log/nginx/error.log`

## Current behaviour (rewritten 2026-12-02)

The notes above describe the original script. Since 2026-12-02:

- **Email only when something needs action**: low disk, a monitor problem (rotation/upload/delete failed, a log file the app can't write), or a log error that is not on an ignore list. A clean run sends nothing (`email.send_when_clean` / `--force-email` to override). When an email goes out it lists the S3 links for every file archived that run.
- **Errors are grouped** (`LogScanner.php`): numbers, GUIDs, emails and trailing JSON dumps are normalised, so 800 copies of one webhook failure become one line with a count and the order numbers.
- **Ignore rules** live in `config.json` (`ignore` global + per-log `ignore`, each `{pattern, why}`). Ignored entries are only counted under HOUSEKEEPING. Add a rule there rather than loosening a pattern in code.
- **Log modes**: `rotate` (single live file: snapshot → recreate empty with same owner/group, or `file_mode` → upload → scan → delete snapshot) and `dated` (WooCommerce daily files: new bytes scanned each run via `logs/state.json` offsets; each finished day uploaded **once**; `retention_days: 0` deletes after upload, `N` keeps N days for the WC Status → Logs UI).
- **Webhook log** (`check_errors: woocommerce-webhooks`) is parsed per delivery. Every delivery is logged at INFO, so the response code and body decide what's an error.
- Flags: `--dry-run` (read-only, prints the email), `--baseline` (mark existing dated files as scanned/archived, run once after install), `--no-email`, `--s3-mock=<dir>` (tests).
- Cron on prod: `0 0 * * 1-5` as `ubuntu` from `/home/ubuntu/server_status/` (00:00 UTC = 11:00 Sydney). `ubuntu` is in `www-data` and has passwordless sudo, which rotation and deletes fall back to.
