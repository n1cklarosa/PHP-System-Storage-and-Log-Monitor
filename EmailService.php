<?php

use Aws\Ses\SesClient;
use PHPMailer\PHPMailer\PHPMailer;
use PHPMailer\PHPMailer\Exception;
use Monolog\Logger;
use Monolog\Handler\StreamHandler;
use Monolog\Level;

class EmailService
{
    private $mailer;
    private $config;
    private $logger;
    private $isVerbose;
    private $serverName;

    public function __construct($envConfig, $isVerbose = false, $serverName = 'DEFAULT SERVER')
    {
        $this->config = $envConfig;
        $this->isVerbose = $isVerbose;
        $this->serverName = $serverName;
        $this->logger = new Logger('email_service');
        $this->logger->pushHandler(new StreamHandler('logs/email.log', Level::Info));

        $this->verboseEcho('Initializing Email Service');
        try {
            if ($this->config['EMAIL_PROVIDER'] === 'aws') {
                $this->setupAwsSes();
            } else {
                $this->setupSmtp();
            }
            $this->verboseEcho('Email Service initialized successfully');
        } catch (Exception $e) {
            $errorMsg = "Failed to initialize Email Service: " . $e->getMessage();
            $this->logger->error($errorMsg);
            $this->verboseEcho($errorMsg);
            throw $e;
        }
    }

    private function setupAwsSes()
    {
        $this->verboseEcho('Setting up AWS SES');
        try {
            $this->mailer = new SesClient([
                'version' => 'latest',
                'region'  => $this->config['AWS_REGION'],
                'credentials' => [
                    'key'    => $this->config['AWS_ACCESS_KEY'],
                    'secret' => $this->config['AWS_SECRET_KEY'],
                ],
            ]);
            $this->verboseEcho('AWS SES setup complete');
        } catch (Exception $e) {
            $errorMsg = "Failed to initialize AWS SES: " . $e->getMessage();
            $this->logger->error($errorMsg);
            $this->verboseEcho($errorMsg);
            throw $e;
        }
    }

    private function setupSmtp()
    {
        $this->verboseEcho('Setting up SMTP');
        try {
            $this->mailer = new PHPMailer(true);
            $this->mailer->isSMTP();
            $this->mailer->Host = $this->config['SMTP_HOST'];
            $this->mailer->SMTPAuth = true;
            $this->mailer->Username = $this->config['SMTP_USERNAME'];
            $this->mailer->Password = $this->config['SMTP_PASSWORD'];
            $this->mailer->SMTPSecure = $this->config['SMTP_SECURE'];
            $this->mailer->Port = $this->config['SMTP_PORT'];
            // Without this PHPMailer sends ISO-8859-1 and "—" arrives as "â€”"
            $this->mailer->CharSet = PHPMailer::CHARSET_UTF8;
            $this->verboseEcho('SMTP setup complete');
        } catch (Exception $e) {
            $errorMsg = "Failed to initialize SMTP: " . $e->getMessage();
            $this->logger->error($errorMsg);
            $this->verboseEcho($errorMsg);
            throw $e;
        }
    }

    public function sendEmail($recipients, $subject, $body)
    {
        $this->verboseEcho("Preparing to send email to: " . implode(', ', $recipients));
        try {
            // Modify subject and body to include server name
            $modifiedSubject = "[{$this->serverName}] $subject";
            $modifiedBody = "Server: {$this->serverName}\n\n$body";

            if ($this->config['EMAIL_PROVIDER'] === 'aws') {
                $this->sendAwsSesEmail($recipients, $modifiedSubject, $modifiedBody);
            } else {
                $this->sendSmtpEmail($recipients, $modifiedSubject, $modifiedBody);
            }
            $this->logger->info("Email sent successfully to: " . implode(', ', $recipients));
            $this->verboseEcho("Email sent successfully");
        } catch (Exception $e) {
            $errorMsg = "Failed to send email to " . implode(', ', $recipients) . ": " . $e->getMessage();
            $this->logger->error($errorMsg);
            $this->verboseEcho($errorMsg);
            throw $e;
        }
    }

    private function sendAwsSesEmail($recipients, $subject, $body)
    {
        $this->verboseEcho('Sending email via AWS SES');
        try {
            $this->mailer->sendEmail([
                'Source' => $this->config['EMAIL_FROM'],
                'Destinations' => $recipients,
                'RawMessage' => [
                    'Data' => $this->createRawMessage($subject, $body, $recipients),
                ],
            ]);
            $this->verboseEcho('AWS SES email sent');
        } catch (Exception $e) {
            $errorMsg = "AWS SES email failed: " . $e->getMessage();
            $this->logger->error($errorMsg);
            $this->verboseEcho($errorMsg);
            throw $e;
        }
    }

    private function sendSmtpEmail($recipients, $subject, $body)
    {
        $this->verboseEcho('Sending email via SMTP');
        try {
            $this->mailer->setFrom($this->config['EMAIL_FROM']);
            foreach ($recipients as $recipient) {
                $this->mailer->addAddress($recipient);
            }
            $this->mailer->Subject = $subject;
            $this->mailer->Body = $body;
            $this->mailer->send();
            $this->verboseEcho('SMTP email sent');
        } catch (Exception $e) {
            $errorMsg = "SMTP email failed: " . $e->getMessage();
            $this->logger->error($errorMsg);
            $this->verboseEcho($errorMsg);
            throw $e;
        }
    }

    private function createRawMessage($subject, $body, $recipients)
    {
        $this->verboseEcho('Creating raw email message');
        $boundary = uniqid('np');
        $rawMessage = "From: {$this->config['EMAIL_FROM']}\r\n";
        $rawMessage .= "To: " . implode(',', $recipients) . "\r\n";
        $rawMessage .= "Subject: =?UTF-8?B?" . base64_encode($subject) . "?=\r\n";
        $rawMessage .= "MIME-Version: 1.0\r\n";
        $rawMessage .= "Content-Type: multipart/mixed; boundary=\"{$boundary}\"\r\n";
        $rawMessage .= "\r\n--{$boundary}\r\n";
        $rawMessage .= "Content-Type: text/plain; charset=UTF-8\r\n";
        $rawMessage .= "\r\n{$body}\r\n";
        $rawMessage .= "--{$boundary}--\r\n";
        $this->verboseEcho('Raw email message created');
        return $rawMessage;
    }

    private function verboseEcho($message)
    {
        if ($this->isVerbose) {
            echo date('Y-m-d H:i:s') . ' - EmailService - ' . $message . PHP_EOL;
        }
    }
}
