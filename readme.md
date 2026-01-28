# PHP System Monitor Script

This PHP script monitors server disk space and log files, uploads logs to AWS S3, checks logs for errors, and sends email alerts for low disk space or log errors. It is designed to run as a cron job for automated system monitoring, with configurable settings for drives, logs, AWS, and email notifications. The script is modular, extensible, and includes robust error handling and logging.

## Features

- **Disk Space Monitoring**: Checks specified drives against a threshold (e.g., 20% free space) and sends email alerts if the threshold is breached.
- **Log File Processing**:
  - Uploads log files to an AWS S3 bucket with a timestamped filename.
  - Optionally checks logs for errors based on the log type (PHP, Python, JavaScript, Nginx, Apache, Icecast).
  - Supports configurable error levels (`ERROR` or `WARNING`) to include only errors or both errors and warnings.
  - Clears local log files after successful upload while preserving original ownership and permissions.
- **Email Notifications**:
  - Sends alerts for low disk space or log errors using AWS SES or SMTP, based on configuration.
  - Includes server name in email subject and body for context.
- **AWS S3 Integration**:
  - Uploads logs to a specified S3 bucket with private permissions.
  - Organizes logs in a folder structure using a sluggified server name.
  - Generates temporary (30-minute) download links for uploaded files in verbose mode.
- **Timezone Support**: Uses the configured `LOCAL_TIMEZONE` for timestamps in filenames and verbose output.
- **Verbose Mode**: Outputs detailed progress to the console when run with the `--verbose` flag.
- **Error Handling and Logging**: Uses Monolog for persistent logging to files, ensuring errors are captured for debugging.

## Prerequisites

- **PHP**: Version 8.1 or higher.
- **Composer**: For dependency management.
- **AWS Account**: With access to S3 and SES (if using AWS SES for emails).
- **SMTP Server** (optional): If using SMTP for email notifications.
- **Writeable Logs Directory**: For Monolog logs.
- **Cron**: For scheduling automated runs (optional).
- **File Permissions**: Ensure the user running the script has read/write access to log files and the Monolog logs directory.

## Installation

1. **Clone the Repository**:

   ```bash
   git clone https://github.com/yourusername/system-monitor.git
   cd system-monitor
   ```

2. **Install Dependencies**:
   Ensure Composer is installed, then run:

   ```bash
   composer install
   ```

   This installs required packages:

   - `aws/aws-sdk-php`: For S3 and SES integration.
   - `vlucas/phpdotenv`: For `.env` file handling.
   - `monolog/monolog`: For logging (version 3.7 or higher).
   - `phpmailer/phpmailer`: For SMTP email support.

3. **Create Logs Directory**:

   ```bash
   mkdir logs
   chmod 775 logs
   ```

   Ensure the directory is writable by the user running the script (e.g., `www-data` for web servers). Set ownership appropriately:

   ```bash
   chown <script-user>:www-data logs
   ```

4. **Configure `.env`**:
   Copy the example `.env` file and update it with your settings:

   ```bash
   cp .env.example .env
   ```

   Edit `.env` with your AWS credentials, S3 bucket, email settings, and server details. Example content of `.env.example`:

   ```
   AWS_ACCESS_KEY=your_aws_access_key
   AWS_SECRET_KEY=your_aws_secret_key
   AWS_REGION=us-east-1
   AWS_S3_BUCKET=your-bucket-name
   AWS_S3_PATH=logs
   LOCAL_TIMEZONE=America/New_York
   EMAIL_PROVIDER=aws
   EMAIL_FROM=alerts@yourdomain.com
   SMTP_HOST=smtp.example.com
   SMTP_USERNAME=your_smtp_username
   SMTP_PASSWORD=your_smtp_password
   SMTP_SECURE=tls
   SMTP_PORT=587
   SERVER_NAME=Production Server
   ```

   - `LOCAL_TIMEZONE`: Use a valid PHP timezone (e.g., `America/New_York`, `Europe/London`). Defaults to `UTC` if invalid or missing.
   - `EMAIL_PROVIDER`: Set to `aws` for AWS SES or `smtp` for SMTP.
   - `SERVER_NAME`: Identifies the server in S3 paths and email alerts. Defaults to `DEFAULT SERVER` if missing.

5. **Configure `config.json`**:
   Copy the example `config.json` file and update it with your drive and log configurations:
   ```bash
   cp config.json.example config.json
   ```
   Edit `config.json` to specify drives and logs to monitor. Example content of `config.json.example`:
   ```json
   {
     "drives": [
       {
         "path": "/System/Volumes/Data",
         "threshold": 20,
         "alert_emails": ["admin@domain.com"]
       },
       {
         "path": "/Volumes/External",
         "threshold": 15,
         "alert_emails": ["admin@domain.com"]
       }
     ],
     "logs": [
       {
         "name": "application",
         "path": "/var/log/app.log",
         "check_errors": "php",
         "error_level": "ERROR",
         "alert_emails": ["dev@domain.com"]
       },
       {
         "name": "nginx_error",
         "path": "/var/log/nginx/error.log",
         "check_errors": "nginx",
         "error_level": "WARNING",
         "alert_emails": ["dev@domain.com"]
       },
       {
         "name": "apache_error",
         "path": "/var/log/apache2/error.log",
         "check_errors": "apache",
         "error_level": "ERROR",
         "alert_emails": ["dev@domain.com"]
       },
       {
         "name": "icecast_error",
         "path": "/var/log/icecast2/error.log",
         "check_errors": "icecast",
         "error_level": "WARNING",
         "alert_emails": ["dev@domain.com"]
       },
       {
         "name": "access",
         "path": "/var/log/access.log",
         "check_errors": null,
         "alert_emails": []
       }
     ]
   }
   ```
   - **Drives**:
     - `path`: Mount point of the drive (e.g., `/System/Volumes/Data`, `/mnt/data`). Use `df -h` or `lsblk` to find valid paths.
     - `threshold`: Free space percentage (e.g., 20 for 20%) below which an alert is sent.
     - `alert_emails`: List of email addresses to notify.
   - **Logs**:
     - `name`: Descriptive name for the log (used in S3 filenames and emails).
     - `path`: Path to the log file (e.g., `/var/log/nginx/error.log`).
     - `check_errors`: Language or service to check for errors (`php`, `python`, `javascript`, `nginx`, `apache`, `icecast`, or `null` to skip).
     - `error_level`: `ERROR` (only errors) or `WARNING` (errors and warnings). Defaults to `WARNING`.
     - `alert_emails`: List of email addresses to notify if errors are found.

## File Permissions and Ownership Considerations

The script interacts with log files (reading and clearing) and writes to a local logs directory for Monolog. Proper file permissions and ownership are critical to ensure the script runs correctly without altering the ownership or permissions of target log files, especially those owned by web server users (e.g., `www-data`, `apache`).

### Key Considerations

1. **Script User Permissions**:

   - The user running the script (e.g., `www-data` for cron jobs run by a web server, or a custom user like `monitor`) must have:
     - **Read access** to log files specified in `config.json` (e.g., `/var/log/nginx/error.log`).
     - **Write access** to clear log files after uploading to S3.
     - **Write access** to the `logs/` directory for Monolog logs (`logs/monitor.log`, `logs/email.log`).
   - Check permissions with:
     ```bash
     ls -l /var/log/nginx/error.log
     ls -ld /path/to/system-monitor/logs
     ```
     Example output:
     ```
     -rw-r--r-- 1 www-data www-data 12345 Jul 1 10:22 /var/log/nginx/error.log
     drwxrwxr-x 2 monitor www-data 4096 Jul 1 10:22 /path/to/system-monitor/logs
     ```

2. **Preserving Log File Ownership and Permissions**:

   - The script clears log files using a custom `clearLogFile` function that preserves the original ownership (e.g., `www-data`) and permissions (e.g., `0644`) of log files.
   - It captures the file's owner, group, and permissions before clearing and restores them afterward to prevent changes that could affect services like Nginx or Apache.
   - The script uses exclusive file locking (`LOCK_EX`) to ensure safe writes, avoiding conflicts with other processes.

3. **Setting Up Permissions**:

   - **Log Files**:
     - Ensure the script user has read/write access to log files. For example, if logs are owned by `www-data`:
       ```bash
       sudo chown www-data:www-data /var/log/nginx/error.log
       sudo chmod 664 /var/log/nginx/error.log
       ```
     - If the script runs as a different user (e.g., `monitor`), add it to the `www-data` group:
       ```bash
       sudo usermod -aG www-data monitor
       sudo chmod g+rw /var/log/nginx/error.log
       ```
   - **Logs Directory**:
     - The `logs/` directory must be writable by the script user:
       ```bash
       sudo chown monitor:www-data /path/to/system-monitor/logs
       sudo chmod 775 /path/to/system-monitor/logs
       ```
   - **Verify Permissions**:
     - Ensure the script user can read/write log files:
       ```bash
       sudo -u monitor cat /var/log/nginx/error.log
       sudo -u monitor touch /var/log/nginx/error.log
       ```
     - If access is denied, adjust permissions or ownership.

4. **Avoiding Permission Overwrites**:

   - The script is designed not to alter log file ownership or permissions when clearing files.
   - If a log file's permissions change unexpectedly (e.g., due to external processes), check the web server or application configuration that generates the logs.
   - Avoid running the script as `root` to prevent accidental permission changes. Use a dedicated user with minimal privileges.

5. **Cron Job Permissions**:

   - If running via cron, ensure the cron job runs as the correct user:
     ```bash
     crontab -u monitor -e
     ```
   - Example cron entry:
     ```bash
     0 * * * * php /path/to/system-monitor/monitor_system.php >> /path/to/cron.log 2>&1
     ```
   - Verify the cron user has access to log files and the `logs/` directory.

6. **Troubleshooting Permission Issues**:
   - If the script fails to read or write a log file, check `logs/monitor.log` for errors like:
     ```
     [2025-07-01T10:22:15] system_monitor.ERROR: Failed to clear log file: /var/log/nginx/error.log: Permission denied
     ```
   - Test file access:
     ```bash
     sudo -u monitor cat /var/log/nginx/error.log
     sudo -u monitor truncate -s 0 /var/log/nginx/error.log
     ```
   - Adjust permissions or ownership as needed.

## Usage

### Running the Script

Run the script manually to test:

```bash
php monitor_system.php
```

For detailed console output, use the `--verbose` flag:

```bash
php monitor_system.php --verbose
```

### Scheduling with Cron

To run the script hourly (e.g., at the start of each hour):

1. Edit the cron table for the appropriate user:
   ```bash
   crontab -u monitor -e
   ```
2. Add a cron job:
   ```bash
   0 * * * * php /path/to/system-monitor/monitor_system.php >> /path/to/cron.log 2>&1
   ```
   For verbose output, redirect to a log file:
   ```bash
   0 * * * * php /path/to/system-monitor/monitor_system.php --verbose >> /path/to/verbose.log 2>&1
   ```

### How It Works

1. **Initialization**:

   - Loads `.env` using `vlucas/phpdotenv` to read AWS, email, timezone, and server name settings.
   - Sets the PHP timezone to `LOCAL_TIMEZONE` (defaults to UTC if invalid).
   - Loads `config.json` for drive and log configurations.
   - Initializes an AWS S3 client for uploads and an email service (AWS SES or SMTP).
   - Sets up Monolog to log to `logs/monitor.log` and `logs/email.log`.

2. **Drive Monitoring**:

   - Iterates through the `drives` array in `config.json`.
   - Validates each drive path (must be a directory, not a device node like `/dev/...`).
   - Checks free space using `disk_free_space` and `disk_total_space`.
   - If free space is below the `threshold`, sends an email alert with details (e.g., `Free space: 15.00%`).

3. **Log Processing**:

   - Iterates through the `logs` array in `config.json`.
   - For each log:
     - Uploads the log file to S3 in the format `logs/<server-slug>/<log-name>_<server-name-no-spaces>_<timestamp>.log`.
     - Uses private permissions (`ACL: private`).
     - Generates a 30-minute pre-signed URL for the uploaded file in verbose mode.
     - If `check_errors` is set, scans the log for errors based on the specified language/service:
       - **PHP**: Matches `ERROR:` or `WARNING:` (case-insensitive).
       - **Python**: Matches `Traceback`, `Exception`, `Error`, or `Warning`.
       - **JavaScript**: Matches `Error:` or `Warning:`.
       - **Nginx**: Matches `[error]` or `[warn]`.
       - **Apache**: Matches `[error]` or `[warn]`.
       - **Icecast**: Matches `[ERROR]` or `[WARN]`.
     - Respects `error_level`:
       - `ERROR`: Only matches error patterns.
       - `WARNING`: Matches both error and warning patterns (default).
     - If errors are found, sends an email with the first 10 errors and a total count.
     - Clears the local log file after upload, preserving original ownership and permissions.
   - Logs all actions to `logs/monitor.log` and echoes them in verbose mode.

4. **Email Notifications**:

   - Handled by `EmailService.php`, which supports AWS SES or SMTP based on `EMAIL_PROVIDER`.
   - Emails include the server name (from `SERVER_NAME`) in the subject (e.g., `[Production Server] Error Alert`) and body.
   - Errors during email sending are logged and do not stop the script.

5. **Verbose Mode**:
   - When `--verbose` is used, outputs detailed progress, including:
     - Timezone and server name settings.
     - Drive space checks and alert status.
     - Log uploads, error checks, and temporary S3 URLs.
     - Email sending progress and errors.

## Example Output (Verbose Mode)

```bash
php monitor_system.php --verbose
```

Sample output:

```
2025-07-01 10:22:15 - Starting system monitor script
2025-07-01 10:22:15 - Loading .env file
2025-07-01 10:22:15 - Set timezone to: America/New_York
2025-07-01 10:22:15 - Using server name: Production Server (slug: production-server, no spaces: Production-Server)
2025-07-01 10:22:15 - Loading config.json
2025-07-01 10:22:15 - Initializing AWS S3 client
2025-07-01 10:22:15 - Initializing Email Service
2025-07-01 10:22:15 - EmailService - Initializing Email Service
2025-07-01 10:22:15 - EmailService - Setting up AWS SES
2025-07-01 10:22:15 - EmailService - AWS SES setup complete
2025-07-01 10:22:15 - EmailService - Email Service initialized successfully
2025-07-01 10:22:15 - Processing drives
2025-07-01 10:22:15 - Checking drive: /System/Volumes/Data
2025-07-01 10:22:15 - Drive /System/Volumes/Data: 15.00% free (75 GB free, 500 GB total)
2025-07-01 10:22:15 - Sending low disk space alert for /System/Volumes/Data to admin@domain.com
2025-07-01 10:22:15 - EmailService - Preparing to send email to: admin@domain.com
2025-07-01 10:22:15 - EmailService - Sending email via AWS SES
2025-07-01 10:22:15 - EmailService - Creating raw email message
2025-07-01 10:22:15 - EmailService - Raw email message created
2025-07-01 10:22:15 - EmailService - AWS SES email sent
2025-07-01 10:22:15 - EmailService - Email sent successfully
2025-07-01 10:22:15 - Alert sent successfully
2025-07-01 10:22:15 - Processing logs
2025-07-01 10:22:15 - Checking log: nginx_error (/var/log/nginx/error.log)
2025-07-1 10:22:15 - Uploading /var/log/nginx/error.log to S3 as logs/production-server/nginx_error_Production-Server_20250701_102215.log
2025-07-01 10:22:16 - Upload successful
2025-07-01 10:22:16 - Temporary download link (expires in 30 minutes): https://your-bucket-name.s3.us-east-1.amazonaws.com/...
2025-07-01 10:22:16 - Checking nginx_error for errors (language: nginx, error level: WARNING)
2025-07-01 10:22:16 - Found 2 errors, sending alert to dev@domain.com
2025-07-01 10:22:16 - EmailService - Preparing to send email to: dev@domain.com
2025-07-01 10:22:16 - EmailService - Email sent successfully
2025-07-01 10:22:16 - Error alert sent successfully
2025-07-01 10:22:16 - Clearing log file: /var/log/nginx/error.log
2025-07-01 10:22:16 - Log file cleared successfully
2025lard@domain.com
2025-07-01 10:22:16 - System monitor script completed successfully
```

## Example Email

**Subject**: `[Production Server] Error Alert: nginx_error Log`
**Body**:

```
Server: Production Server

Errors found in nginx_error log:
Total errors: 2

First 10 errors:
[error] 1234#1234: *123 connect() failed
[warn] 1234#1234: duplicate MIME type
```

## Troubleshooting

1. **Script Stops or Fails**:

   - Check `logs/monitor.log` and `logs/email.log` for errors.
   - Common issues:
     - Invalid AWS credentials: Verify `AWS_ACCESS_KEY`, `AWS_SECRET_KEY`, and `AWS_REGION` in `.env`.
     - Invalid S3 bucket: Ensure `AWS_S3_BUCKET` exists and the user has `s3:PutObject` and `s3:GetObject` permissions.
     - Invalid email settings: Check `EMAIL_PROVIDER`, `EMAIL_FROM`, and SMTP settings.
     - Invalid drive paths: Use `df -h` to find valid mount points (e.g., `/`, `/mnt/data`).
     - Invalid timezone: Use a valid PHP timezone (e.g., `America/New_York`).

2. **No Emails Sent**:

   - For AWS SES, ensure your account is out of sandbox mode or the recipient emails are verified.
   - For SMTP, test connectivity:
     ```bash
     telnet smtp.example.com 587
     ```
   - Check `logs/email.log` for specific errors.

3. **Log Files Not Found or Permission Denied**:

   - Verify log paths in `config.json` exist and are readable/writable:
     ```bash
     sudo -u monitor cat /var/log/nginx/error.log
     sudo -u monitor truncate -s 0 /var/log/nginx/error.log
     ```
   - Adjust permissions or ownership if needed:
     ```bash
     sudo chown www-data:www-data /var/log/nginx/error.log
     sudo chmod 664 /var/log/nginx/error.log
     sudo usermod -aG www-data monitor
     ```

4. **Deprecation Warnings**:

   - Ensure Monolog is version 3.7 or higher:
     ```bash
     composer show monolog/monolog
     ```
   - Update dependencies if needed:
     ```bash
     composer update
     ```

5. **Timezone Issues**:
   - Verify `LOCAL_TIMEZONE` in `.env` is valid:
     ```bash
     php -r "date_default_timezone_set('America/New_York'); echo date('Y-m-d H:i:s');"
     ```
   - Check `logs/monitor.log` for timezone warnings.

## Contributing

Contributions are welcome! Please:

1. Fork the repository.
2. Create a feature branch (`git checkout -b feature/your-feature`).
3. Commit changes (`git commit -m "Add your feature"`).
4. Push to the branch (`git push origin feature/your-feature`).
5. Open a pull request.

## License

This project is licensed under the MIT License. See the `LICENSE` file for details.

## Contact

For issues or questions, open an issue on GitHub or contact the maintainer at [nick@nicklarosa.dev].
