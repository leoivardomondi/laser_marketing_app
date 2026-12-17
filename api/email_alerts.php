<?php
/**
 * Dynamic Email Notification & SMTP Service
 * Supports:
 * 1. Default Public PHP mail() (zero-config host sendmail/exim)
 * 2. Custom Authenticated SMTP via direct socket (SSL/TLS/STARTTLS/AUTH LOGIN)
 * 3. Real-time diagnostic handshakes for the Admin Settings UI
 */

require_once __DIR__ . '/config.php';
require_once __DIR__ . '/db.php';

class SmtpSocketMailer {

    public static function send(array $config, string $to, string $subject, string $htmlBody, array &$logs = []): bool {
        $host = trim($config['host'] ?? 'localhost');
        $port = intval($config['port'] ?? 465);
        $encryption = strtolower(trim($config['encryption'] ?? 'ssl')); // 'ssl', 'tls', 'none'
        $username = trim($config['username'] ?? '');
        $password = $config['password'] ?? '';
        $fromEmail = trim($config['from_email'] ?? $username);
        $fromName = trim($config['from_name'] ?? 'LaserTag Pro Kenya');
        $timeout = intval($config['timeout'] ?? 15);

        $logs[] = "[Init] Target SMTP Server: $host:$port (Encryption: " . strtoupper($encryption) . ")";

        $remote = $host;
        if ($encryption === 'ssl') {
            $remote = 'ssl://' . $host;
        }

        $context = stream_context_create([
            'ssl' => [
                'verify_peer' => false,
                'verify_peer_name' => false,
                'allow_self_signed' => true
            ]
        ]);

        $errno = 0;
        $errstr = '';
        $logs[] = "[Connecting] Establishing socket stream to $remote:$port...";
        $socket = @stream_socket_client($remote . ':' . $port, $errno, $errstr, $timeout, STREAM_CLIENT_CONNECT, $context);

        if (!$socket) {
            $logs[] = "[Error] Connection failed: ($errno) $errstr";
            return false;
        }

        stream_set_timeout($socket, $timeout);
        $greeting = self::readResponse($socket, $logs);
        if (substr($greeting, 0, 3) !== '220') {
            $logs[] = "[Error] Unexpected server greeting: $greeting";
            @fclose($socket);
            return false;
        }

        // Send EHLO
        $clientHost = !empty($_SERVER['SERVER_NAME']) ? $_SERVER['SERVER_NAME'] : 'localhost';
        self::sendCommand($socket, "EHLO $clientHost", $logs);
        $ehloResp = self::readResponse($socket, $logs);

        // STARTTLS if encryption is TLS (typically port 587)
        if ($encryption === 'tls') {
            self::sendCommand($socket, "STARTTLS", $logs);
            $tlsResp = self::readResponse($socket, $logs);
            if (substr($tlsResp, 0, 3) !== '220') {
                $logs[] = "[Error] STARTTLS failed: $tlsResp";
                @fclose($socket);
                return false;
            }

            $cryptoMethod = STREAM_CRYPTO_METHOD_TLS_CLIENT;
            if (defined('STREAM_CRYPTO_METHOD_TLSv1_2_CLIENT')) {
                $cryptoMethod |= STREAM_CRYPTO_METHOD_TLSv1_2_CLIENT;
            }
            if (defined('STREAM_CRYPTO_METHOD_TLSv1_3_CLIENT')) {
                $cryptoMethod |= STREAM_CRYPTO_METHOD_TLSv1_3_CLIENT;
            }

            $cryptoSuccess = @stream_socket_enable_crypto($socket, true, $cryptoMethod);
            if (!$cryptoSuccess) {
                $logs[] = "[Error] Cryptographic TLS handshake negotiation failed.";
                @fclose($socket);
                return false;
            }
            $logs[] = "[Crypto] TLS encryption successfully established.";

            // Re-send EHLO after TLS
            self::sendCommand($socket, "EHLO $clientHost", $logs);
            self::readResponse($socket, $logs);
        }

        // Authenticate if credentials provided
        if (!empty($username)) {
            self::sendCommand($socket, "AUTH LOGIN", $logs);
            $authResp = self::readResponse($socket, $logs);
            if (substr($authResp, 0, 3) !== '334') {
                $logs[] = "[Error] Server rejected AUTH LOGIN initiation: $authResp";
                @fclose($socket);
                return false;
            }

            // Send base64 username
            self::sendCommand($socket, base64_encode($username), $logs, true);
            $userResp = self::readResponse($socket, $logs);
            if (substr($userResp, 0, 3) !== '334') {
                $logs[] = "[Error] Username rejected: $userResp";
                @fclose($socket);
                return false;
            }

            // Send base64 password
            self::sendCommand($socket, base64_encode($password), $logs, true);
            $passResp = self::readResponse($socket, $logs);
            if (substr($passResp, 0, 3) !== '235') {
                $logs[] = "[Error] Authentication failed: $passResp";
                @fclose($socket);
                return false;
            }
            $logs[] = "[Auth] 235 Authentication succeeded.";
        }

        // Envelope: MAIL FROM
        self::sendCommand($socket, "MAIL FROM: <$fromEmail>", $logs);
        $mailResp = self::readResponse($socket, $logs);
        if (substr($mailResp, 0, 3) !== '250') {
            $logs[] = "[Error] MAIL FROM rejected: $mailResp";
            @fclose($socket);
            return false;
        }

        // Envelope: RCPT TO
        self::sendCommand($socket, "RCPT TO: <$to>", $logs);
        $rcptResp = self::readResponse($socket, $logs);
        if (substr($rcptResp, 0, 3) !== '250' && substr($rcptResp, 0, 3) !== '251') {
            $logs[] = "[Error] RCPT TO rejected: $rcptResp";
            @fclose($socket);
            return false;
        }

        // DATA command
        self::sendCommand($socket, "DATA", $logs);
        $dataResp = self::readResponse($socket, $logs);
        if (substr($dataResp, 0, 3) !== '354') {
            $logs[] = "[Error] DATA initiation rejected: $dataResp";
            @fclose($socket);
            return false;
        }

        // Prepare MIME payload
        $boundary = "----=_Part_" . md5(uniqid(microtime(), true));
        $encodedSubject = "=?UTF-8?B?" . base64_encode($subject) . "?=";
        $headers = [];
        $headers[] = "Date: " . date('r');
        $headers[] = "From: =?UTF-8?B?" . base64_encode($fromName) . "?= <$fromEmail>";
        $headers[] = "To: <$to>";
        $headers[] = "Subject: $encodedSubject";
        $headers[] = "MIME-Version: 1.0";
        $headers[] = "Content-Type: text/html; charset=UTF-8";
        $headers[] = "Content-Transfer-Encoding: base64";
        $headers[] = "X-Mailer: LaserTag-Pro-SmtpEngine/1.0";

        $payload = implode("\r\n", $headers) . "\r\n\r\n" . chunk_split(base64_encode($htmlBody)) . "\r\n.\r\n";

        @fwrite($socket, $payload);
        $logs[] = "[Data] Sent message payload (" . strlen($payload) . " bytes).";

        $finalResp = self::readResponse($socket, $logs);
        if (substr($finalResp, 0, 3) !== '250') {
            $logs[] = "[Error] Final delivery confirmation failed: $finalResp";
            @fclose($socket);
            return false;
        }

        $logs[] = "[Success] Message accepted by remote server: $finalResp";
        self::sendCommand($socket, "QUIT", $logs);
        @fclose($socket);
        return true;
    }

    private static function sendCommand($socket, string $cmd, array &$logs, bool $isSensitive = false): void {
        @fwrite($socket, $cmd . "\r\n");
        $logs[] = "[Client -> Server] " . ($isSensitive ? '******' : $cmd);
    }

    private static function readResponse($socket, array &$logs): string {
        $response = '';
        while ($line = @fgets($socket, 515)) {
            $response .= $line;
            if (isset($line[3]) && $line[3] === ' ') {
                break;
            }
        }
        $trimmed = trim($response);
        $logs[] = "[Server -> Client] " . $trimmed;
        return $trimmed;
    }
}

class EmailAlertService {

    public static function send(string $to, string $subject, string $htmlBody, array &$diagnostics = []): bool {
        // Log notification to a local log file for auditing regardless of mail() setup
        $logDir = __DIR__ . '/../logs';
        if (!is_dir($logDir)) {
            @mkdir($logDir, 0755, true);
        }

        // Check dynamic setting in database first
        $alertsActive = Database::getSetting('send_email_alerts', '1');
        if ($alertsActive !== '1' && $alertsActive !== 1 && $alertsActive !== true) {
            $logEntry = "[" . date('Y-m-d H:i:s') . "] [SKIPPED] Alerts disabled in settings | TO: $to | SUBJECT: $subject\n";
            @file_put_contents($logDir . '/email_alerts.log', $logEntry, FILE_APPEND);
            return true;
        }

        $driver = Database::getSetting('mail_driver', 'mail');
        $fromName = Database::getSetting('biz_name', APP_NAME);
        $fromEmail = Database::getSetting('biz_email', SUPER_ADMIN_EMAIL);

        $success = false;

        if ($driver === 'smtp') {
            $config = [
                'host' => Database::getSetting('smtp_host', 'mail.flowcode.co.ke'),
                'port' => intval(Database::getSetting('smtp_port', 465)),
                'encryption' => Database::getSetting('smtp_encryption', 'ssl'),
                'username' => Database::getSetting('smtp_username', ''),
                'password' => Database::getSetting('smtp_password', ''),
                'from_email' => Database::getSetting('smtp_from_email', $fromEmail),
                'from_name' => Database::getSetting('smtp_from_name', $fromName)
            ];

            $diagnostics[] = "[Mode] Sending via Authenticated SMTP Socket Engine";
            $success = SmtpSocketMailer::send($config, $to, $subject, $htmlBody, $diagnostics);

            // Fallback to PHP mail() if SMTP fails
            if (!$success) {
                $diagnostics[] = "[Warning] SMTP failed. Falling back to default host PHP mail()...";
                $headers = [
                    'MIME-Version: 1.0',
                    'Content-type: text/html; charset=utf-8',
                    'From: ' . $fromName . ' <' . $fromEmail . '>',
                    'Reply-To: ' . $fromEmail,
                    'X-Mailer: PHP/' . phpversion()
                ];
                $mailSent = @mail($to, $subject, $htmlBody, implode("\r\n", $headers));
                $diagnostics[] = "[Fallback] Host PHP mail() result: " . ($mailSent ? 'Dispatched' : 'Failed');
                $success = $mailSent;
            }
        } else {
            // Standard public mail()
            $diagnostics[] = "[Mode] Sending via Public Host PHP mail()";
            $headers = [
                'MIME-Version: 1.0',
                'Content-type: text/html; charset=utf-8',
                'From: ' . $fromName . ' <' . $fromEmail . '>',
                'Reply-To: ' . $fromEmail,
                'X-Mailer: PHP/' . phpversion()
            ];
            $success = @mail($to, $subject, $htmlBody, implode("\r\n", $headers));
            $diagnostics[] = "[Status] PHP mail() dispatched to host MTA: " . ($success ? 'Success' : 'Failed');
        }

        $logStatus = $success ? 'SENT' : 'FAILED';
        $logEntry = "[" . date('Y-m-d H:i:s') . "] [$logStatus - " . strtoupper($driver) . "] TO: $to | SUBJECT: $subject\n";
        @file_put_contents($logDir . '/email_alerts.log', $logEntry, FILE_APPEND);

        return $success;
    }

    public static function testMail(string $to, ?array $overrideConfig = null, array &$diagnostics = []): bool {
        $subject = "LaserTag Pro: Dynamic Mail System Verification (" . date('H:i:s') . ")";
        $fromName = $overrideConfig['from_name'] ?? Database::getSetting('biz_name', APP_NAME);
        $fromEmail = $overrideConfig['from_email'] ?? Database::getSetting('biz_email', SUPER_ADMIN_EMAIL);

        $htmlBody = "
            <div style='font-family: Arial, sans-serif; max-width: 600px; margin: 0 auto; padding: 20px; border: 1px solid #cbd5e1; border-radius: 6px; background: #ffffff;'>
                <div style='background: #0f172a; color: #38bdf8; padding: 16px; border-radius: 4px; text-align: center;'>
                    <h2 style='margin: 0; font-size: 18px; letter-spacing: 0.5px;'>LaserTag Pro Kenya</h2>
                    <p style='margin: 4px 0 0 0; color: #94a3b8; font-size: 12px;'>Automated Mail Subsystem Diagnostic</p>
                </div>
                <div style='padding: 20px 0; color: #0f172a; font-size: 13px; line-height: 1.6;'>
                    <p>Hello <strong>Leoivard Ongule</strong>,</p>
                    <p>This verification notification confirms that your dynamic email delivery subsystem is operating correctly on your host.</p>
                    <table style='width: 100%; border-collapse: collapse; margin-top: 15px;'>
                        <tr><td style='padding: 6px; border-bottom: 1px solid #f1f5f9; color: #64748b;'>Active Driver:</td><td style='padding: 6px; border-bottom: 1px solid #f1f5f9; font-weight: bold;'>" . strtoupper($overrideConfig['mail_driver'] ?? Database::getSetting('mail_driver', 'mail')) . "</td></tr>
                        <tr><td style='padding: 6px; border-bottom: 1px solid #f1f5f9; color: #64748b;'>Recipient:</td><td style='padding: 6px; border-bottom: 1px solid #f1f5f9;'>$to</td></tr>
                        <tr><td style='padding: 6px; border-bottom: 1px solid #f1f5f9; color: #64748b;'>Timestamp:</td><td style='padding: 6px; border-bottom: 1px solid #f1f5f9; font-family: monospace;'>" . date('Y-m-d H:i:s') . "</td></tr>
                        <tr><td style='padding: 6px; border-bottom: 1px solid #f1f5f9; color: #64748b;'>Server Host:</td><td style='padding: 6px; border-bottom: 1px solid #f1f5f9; font-family: monospace;'>" . ($_SERVER['SERVER_NAME'] ?? 'localhost') . "</td></tr>
                    </table>
                </div>
                <div style='border-top: 1px solid #e2e8f0; padding-top: 12px; text-align: center; font-size: 11px; color: #94a3b8;'>
                    Field Operations & Anti-Theft Laser Engraving Management Subsystem
                </div>
            </div>
        ";

        if ($overrideConfig && ($overrideConfig['mail_driver'] ?? '') === 'smtp') {
            return SmtpSocketMailer::send($overrideConfig, $to, $subject, $htmlBody, $diagnostics);
        }

        return self::send($to, $subject, $htmlBody, $diagnostics);
    }

    public static function getRecentLogs(int $limit = 25): array {
        $logFile = __DIR__ . '/../logs/email_alerts.log';
        if (!file_exists($logFile)) {
            return [];
        }
        $lines = file($logFile, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES);
        if (!$lines) return [];
        return array_slice(array_reverse($lines), 0, $limit);
    }

    public static function alertNewLocationPinned(array $location, array $marketer): void {
        $alertsEnabled = Database::getSetting('alert_on_pin', '1');
        if ($alertsEnabled !== '1') return;

        $to = Database::getSetting('alert_email', SUPER_ADMIN_EMAIL);
        $subject = "📍 [New Visit Pinned] " . $location['business_name'] . " (" . ucfirst(str_replace('_', ' ', $location['category'])) . ") - " . $location['county'];

        $body = "
        <div style='font-family: Arial, sans-serif; max-width: 600px; margin: 0 auto; padding: 20px; border: 1px solid #e2e8f0; border-radius: 8px;'>
            <div style='background: #0f172a; color: #38bdf8; padding: 15px; border-radius: 6px; text-align: center;'>
                <h2 style='margin: 0; font-size: 20px;'>LaserTag Pro Kenya</h2>
                <p style='margin: 4px 0 0 0; color: #94a3b8; font-size: 13px;'>Field Marketing Record Alert</p>
            </div>
            <div style='padding: 20px 0;'>
                <h3 style='color: #0f172a;'>New Partner Location Visited & Pinned</h3>
                <table style='width: 100%; border-collapse: collapse; font-size: 14px;'>
                    <tr><td style='padding: 8px; border-bottom: 1px solid #f1f5f9; color: #64748b;'>Marketer:</td><td style='padding: 8px; border-bottom: 1px solid #f1f5f9; font-weight: bold;'>{$marketer['name']} ({$marketer['phone']})</td></tr>
                    <tr><td style='padding: 8px; border-bottom: 1px solid #f1f5f9; color: #64748b;'>Business Name:</td><td style='padding: 8px; border-bottom: 1px solid #f1f5f9; font-weight: bold;'>{$location['business_name']}</td></tr>
                    <tr><td style='padding: 8px; border-bottom: 1px solid #f1f5f9; color: #64748b;'>Category:</td><td style='padding: 8px; border-bottom: 1px solid #f1f5f9;'>".ucfirst(str_replace('_', ' ', $location['category']))."</td></tr>
                    <tr><td style='padding: 8px; border-bottom: 1px solid #f1f5f9; color: #64748b;'>Location:</td><td style='padding: 8px; border-bottom: 1px solid #f1f5f9;'>{$location['area_ward']}, {$location['sub_county']}, {$location['county']}</td></tr>
                    <tr><td style='padding: 8px; border-bottom: 1px solid #f1f5f9; color: #64748b;'>Contact Person:</td><td style='padding: 8px; border-bottom: 1px solid #f1f5f9;'>{$location['contact_person']} ({$location['phone']})</td></tr>
                    <tr><td style='padding: 8px; border-bottom: 1px solid #f1f5f9; color: #64748b;'>Commission Rate:</td><td style='padding: 8px; border-bottom: 1px solid #f1f5f9;'>KES " . number_format($location['commission_agreed'] ?? 200, 2) . " (Referrer on &ge; KES 3,000) &bull; 10% Marketer</td></tr>
                    <tr><td style='padding: 8px; border-bottom: 1px solid #f1f5f9; color: #64748b;'>Poster Issued:</td><td style='padding: 8px; border-bottom: 1px solid #f1f5f9; font-weight: bold; color: " . (!empty($location['poster_issued']) ? '#16a34a' : '#dc2626') . ";'>" . (!empty($location['poster_issued']) ? 'Yes (' . ($location['poster_count'] ?? 1) . ' posters put up)' : 'No') . "</td></tr>
                    <tr><td style='padding: 8px; border-bottom: 1px solid #f1f5f9; color: #64748b;'>GPS Coordinates:</td><td style='padding: 8px; border-bottom: 1px solid #f1f5f9;'>{$location['latitude']}, {$location['longitude']}</td></tr>
                </table>
                " . (!empty($location['notes']) ? "<p style='margin-top: 15px; font-style: italic; background: #f8fafc; padding: 10px; border-left: 4px solid #38bdf8;'>Notes: {$location['notes']}</p>" : "") . "
            </div>
            <div style='text-align: center; color: #94a3b8; font-size: 12px; border-top: 1px solid #e2e8f0; padding-top: 15px;'>
                This is an automated notification from your Laser Tagging Field Operations System.
            </div>
        </div>
        ";

        self::send($to, $subject, $body);
    }

    public static function alertNewBooking(array $booking, array $marketer, ?array $partner): void {
        $alertsEnabled = Database::getSetting('alert_on_booking', '1');
        if ($alertsEnabled !== '1') return;

        $to = Database::getSetting('alert_email', SUPER_ADMIN_EMAIL);
        $subject = "🚗 [New Tagging Booking] {$booking['vehicle_reg']} - {$booking['customer_name']} (KES " . number_format($booking['total_amount'], 2) . ")";

        $partnerText = $partner ? "{$partner['business_name']} ({$partner['category']})" : "Direct Customer";

        $body = "
        <div style='font-family: Arial, sans-serif; max-width: 600px; margin: 0 auto; padding: 20px; border: 1px solid #e2e8f0; border-radius: 8px;'>
            <div style='background: #0f172a; color: #10b981; padding: 15px; border-radius: 6px; text-align: center;'>
                <h2 style='margin: 0; font-size: 20px;'>Vehicle Laser Tagging Appointment</h2>
                <p style='margin: 4px 0 0 0; color: #94a3b8; font-size: 13px;'>Booking Reference: {$booking['booking_ref']}</p>
            </div>
            <div style='padding: 20px 0;'>
                <table style='width: 100%; border-collapse: collapse; font-size: 14px;'>
                    <tr><td style='padding: 8px; border-bottom: 1px solid #f1f5f9; color: #64748b;'>Vehicle Registration:</td><td style='padding: 8px; border-bottom: 1px solid #f1f5f9; font-weight: bold; font-size: 16px; color: #0284c7;'>{$booking['vehicle_reg']}</td></tr>
                    <tr><td style='padding: 8px; border-bottom: 1px solid #f1f5f9; color: #64748b;'>Vehicle Model:</td><td style='padding: 8px; border-bottom: 1px solid #f1f5f9;'>{$booking['vehicle_make_model']} ({$booking['vehicle_color']})</td></tr>
                    <tr><td style='padding: 8px; border-bottom: 1px solid #f1f5f9; color: #64748b;'>Client Name:</td><td style='padding: 8px; border-bottom: 1px solid #f1f5f9;'>{$booking['customer_name']} ({$booking['customer_phone']})</td></tr>
                    <tr><td style='padding: 8px; border-bottom: 1px solid #f1f5f9; color: #64748b;'>Appointment:</td><td style='padding: 8px; border-bottom: 1px solid #f1f5f9; font-weight: bold;'>{$booking['appointment_date']} at {$booking['appointment_time']}</td></tr>
                    <tr><td style='padding: 8px; border-bottom: 1px solid #f1f5f9; color: #64748b;'>Referred By:</td><td style='padding: 8px; border-bottom: 1px solid #f1f5f9;'>$partnerText</td></tr>
                    <tr><td style='padding: 8px; border-bottom: 1px solid #f1f5f9; color: #64748b;'>Booked By Marketer:</td><td style='padding: 8px; border-bottom: 1px solid #f1f5f9;'>{$marketer['name']}</td></tr>
                    <tr><td style='padding: 8px; border-bottom: 1px solid #f1f5f9; color: #64748b;'>Total Payable:</td><td style='padding: 8px; border-bottom: 1px solid #f1f5f9; font-weight: bold; color: #16a34a;'>KES " . number_format($booking['total_amount'], 2) . "</td></tr>
                    <tr><td style='padding: 8px; border-bottom: 1px solid #f1f5f9; color: #64748b;'>Amount Paid:</td><td style='padding: 8px; border-bottom: 1px solid #f1f5f9;'>KES " . number_format($booking['paid_amount'], 2) . " ({$booking['payment_status']})</td></tr>
                </table>
            </div>
        </div>
        ";

        self::send($to, $subject, $body);

        // Also alert the customer if email was provided
        if (!empty($booking['customer_email']) && filter_var($booking['customer_email'], FILTER_VALIDATE_EMAIL)) {
            $customerSubject = "LaserTag Pro: Vehicle Security Tagging Confirmed - " . $booking['vehicle_reg'];
            $customerBody = "
            <div style='font-family: Arial, sans-serif; max-width: 600px; margin: 0 auto; padding: 20px; border: 1px solid #e2e8f0; border-radius: 8px;'>
                <div style='background: #0f172a; color: #38bdf8; padding: 15px; border-radius: 6px; text-align: center;'>
                    <h2 style='margin: 0; font-size: 20px;'>LaserTag Pro Kenya</h2>
                    <p style='margin: 4px 0 0 0; color: #94a3b8; font-size: 13px;'>Vehicle Security Laser Engraving</p>
                </div>
                <div style='padding: 20px 0;'>
                    <p>Dear {$booking['customer_name']},</p>
                    <p>Your vehicle anti-theft laser tagging appointment has been confirmed.</p>
                    <div style='background: #f8fafc; border: 1px solid #e2e8f0; border-radius: 6px; padding: 15px; margin: 15px 0;'>
                        <p style='margin: 0 0 8px 0;'><strong>Booking Ref:</strong> {$booking['booking_ref']}</p>
                        <p style='margin: 0 0 8px 0;'><strong>Vehicle Reg:</strong> {$booking['vehicle_reg']}</p>
                        <p style='margin: 0 0 8px 0;'><strong>Date & Time:</strong> {$booking['appointment_date']} at {$booking['appointment_time']}</p>
                        <p style='margin: 0;'><strong>Total:</strong> KES " . number_format($booking['total_amount'], 2) . "</p>
                    </div>
                    <p>Our certified mobile laser tagging technician will arrive on time with calibrated precision equipment.</p>
                    <p>For inquiries or rescheduling, contact us on " . Database::getSetting('biz_phone', BIZ_PHONE) . ".</p>
                </div>
            </div>
            ";
            self::send($booking['customer_email'], $customerSubject, $customerBody);
        }
    }

    /**
     * Alert App Admin on every new staff sign-up / access request.
     */
    public static function alertNewUserRegistration(array $newUser): void {
        if (Database::getSetting('alert_on_signup', '1') !== '1') return;

        $to = Database::getSetting('alert_email', SUPER_ADMIN_EMAIL);
        $subject = "[New Sign-Up - Pending Approval] {$newUser['name']} requested staff access";

        $body = "
        <div style='font-family: Arial, sans-serif; max-width: 600px; margin: 0 auto; padding: 20px; border: 1px solid #e2e8f0; border-radius: 8px;'>
            <div style='background: #0f172a; color: #38bdf8; padding: 16px; border-radius: 6px; text-align: center;'>
                <h2 style='margin: 0; font-size: 20px;'>LaserTag Pro Kenya</h2>
                <p style='margin: 4px 0 0 0; color: #94a3b8; font-size: 13px;'>New Staff Access Request (Pending Approval)</p>
            </div>
            <div style='padding: 20px 0;'>
                <h3 style='color: #0f172a; margin-top: 0;'>New Staff Sign-Up Awaiting Approval</h3>
                <p style='color: #475569; font-size: 14px; line-height: 1.5;'>
                    A new staff access request has been submitted and is currently <strong>PENDING ADMIN APPROVAL</strong>. They cannot sign in until you approve their account in the Admin Area.
                </p>
                <table style='width: 100%; border-collapse: collapse; font-size: 14px; margin-top: 15px;'>
                    <tr><td style='padding: 8px; border-bottom: 1px solid #f1f5f9; color: #64748b;'>Full Name:</td><td style='padding: 8px; border-bottom: 1px solid #f1f5f9; font-weight: bold;'>{$newUser['name']}</td></tr>
                    <tr><td style='padding: 8px; border-bottom: 1px solid #f1f5f9; color: #64748b;'>Email Address:</td><td style='padding: 8px; border-bottom: 1px solid #f1f5f9; font-family: monospace;'>{$newUser['email']}</td></tr>
                    <tr><td style='padding: 8px; border-bottom: 1px solid #f1f5f9; color: #64748b;'>Phone / M-Pesa:</td><td style='padding: 8px; border-bottom: 1px solid #f1f5f9;'>{$newUser['phone']}</td></tr>
                    <tr><td style='padding: 8px; border-bottom: 1px solid #f1f5f9; color: #64748b;'>Status:</td><td style='padding: 8px; border-bottom: 1px solid #f1f5f9;'><span style='background: #fef3c7; color: #92400e; padding: 3px 8px; border-radius: 4px; font-weight: bold;'>PENDING APPROVAL</span></td></tr>
                    <tr><td style='padding: 8px; border-bottom: 1px solid #f1f5f9; color: #64748b;'>Submitted At:</td><td style='padding: 8px; border-bottom: 1px solid #f1f5f9; font-family: monospace;'>{$newUser['created_at']}</td></tr>
                </table>
                <div style='margin-top: 20px; padding: 12px; background: #f0fdf4; border: 1px solid #bbf7d0; border-radius: 6px; font-size: 13px; color: #166534;'>
                    <strong>Admin Action:</strong> Open the app &rarr; Profile &rarr; <em>App Administration Area</em> &rarr; <em>Staff Accounts</em> &rarr; Click <strong>Approve Access</strong> and assign their role.
                </div>
            </div>
            <div style='text-align: center; color: #94a3b8; font-size: 12px; border-top: 1px solid #e2e8f0; padding-top: 15px;'>
                LaserTag Pro Kenya - Operational Security & Anti-Theft Tagging
            </div>
        </div>
        ";

        self::send($to, $subject, $body);
    }

    /**
     * Alert App Admin whenever a new Area & Referrer is registered.
     */
    public static function alertNewReferrerRegistered(array $referrer, array $marketer): void {
        if (Database::getSetting('alert_on_referrer', '1') !== '1') return;

        $to = Database::getSetting('alert_email', SUPER_ADMIN_EMAIL);
        $subject = "[New Referrer & Area] {$referrer['referrer_name']} ({$referrer['mpesa_number']}) - {$referrer['area_name']}, {$referrer['county']}";

        $biz = !empty($referrer['business_name']) ? $referrer['business_name'] : 'Individual Referrer';
        $body = "
        <div style='font-family: Arial, sans-serif; max-width: 600px; margin: 0 auto; padding: 20px; border: 1px solid #e2e8f0; border-radius: 8px;'>
            <div style='background: #0f172a; color: #a78bfa; padding: 15px; border-radius: 6px; text-align: center;'>
                <h2 style='margin: 0; font-size: 20px;'>LaserTag Pro Kenya</h2>
                <p style='margin: 4px 0 0 0; color: #cbd5e1; font-size: 13px;'>New Area &amp; Referrer Registered</p>
            </div>
            <div style='padding: 20px 0;'>
                <table style='width: 100%; border-collapse: collapse; font-size: 14px;'>
                    <tr><td style='padding: 8px; border-bottom: 1px solid #f1f5f9; color: #64748b;'>Referrer Name:</td><td style='padding: 8px; border-bottom: 1px solid #f1f5f9; font-weight: bold;'>{$referrer['referrer_name']}</td></tr>
                    <tr><td style='padding: 8px; border-bottom: 1px solid #f1f5f9; color: #64748b;'>Referrer M-Pesa:</td><td style='padding: 8px; border-bottom: 1px solid #f1f5f9; font-family: monospace; font-weight: bold; color: #4f46e5;'>{$referrer['mpesa_number']}</td></tr>
                    <tr><td style='padding: 8px; border-bottom: 1px solid #f1f5f9; color: #64748b;'>Business / Bay:</td><td style='padding: 8px; border-bottom: 1px solid #f1f5f9;'>{$biz}</td></tr>
                    <tr><td style='padding: 8px; border-bottom: 1px solid #f1f5f9; color: #64748b;'>Area / County:</td><td style='padding: 8px; border-bottom: 1px solid #f1f5f9; font-weight: bold;'>{$referrer['area_name']}, {$referrer['sub_county']}, {$referrer['county']}</td></tr>
                    <tr><td style='padding: 8px; border-bottom: 1px solid #f1f5f9; color: #64748b;'>Recorded By Marketer:</td><td style='padding: 8px; border-bottom: 1px solid #f1f5f9; font-weight: bold;'>{$marketer['name']} ({$marketer['phone']})</td></tr>
                    <tr><td style='padding: 8px; border-bottom: 1px solid #f1f5f9; color: #64748b;'>Commission Terms:</td><td style='padding: 8px; border-bottom: 1px solid #f1f5f9;'>Referrer KES 200 (&ge; KES 3,000) &bull; Marketer 10%</td></tr>
                </table>
            </div>
        </div>
        ";

        self::send($to, $subject, $body);
    }

    /**
     * Alert Admin/Manager whenever an M-Pesa payment is submitted and awaiting approval.
     */
    public static function alertPendingPaymentApproval(array $booking, array $submittedBy, ?array $analysis = null): void {
        if (Database::getSetting('alert_on_pending_approval', '1') !== '1') return;

        $to = Database::getSetting('alert_email', SUPER_ADMIN_EMAIL);
        $amt = number_format((float)($booking['paid_amount'] ?? 0), 2);
        $score = $analysis['score'] ?? 'pending_review';
        $code = $analysis['code'] ?? ($booking['mpesa_code'] ?? 'N/A');
        $subject = "[Pending M-Pesa Approval] {$booking['vehicle_reg']} - KES {$amt} (Code: {$code})";

        $payeeName = htmlspecialchars((string)($booking['payee_name'] ?? $booking['customer_name'] ?? ''), ENT_QUOTES, 'UTF-8');
        $payeePhone = htmlspecialchars((string)($booking['payee_phone'] ?? $booking['customer_phone'] ?? ''), ENT_QUOTES, 'UTF-8');
        $smsEsc = nl2br(htmlspecialchars((string)($booking['mpesa_confirmation_message'] ?? ''), ENT_QUOTES, 'UTF-8'));

        $body = "
        <div style='font-family: Arial, sans-serif; max-width: 600px; margin: 0 auto; padding: 20px; border: 1px solid #f59e0b; border-radius: 8px;'>
            <div style='background: #0f172a; color: #fbbf24; padding: 15px; border-radius: 6px; text-align: center;'>
                <h2 style='margin: 0; font-size: 20px;'>Pending M-Pesa Payment Approval</h2>
                <p style='margin: 4px 0 0 0; color: #cbd5e1; font-size: 13px;'>Booking Ref: {$booking['booking_ref']} &bull; Verdict: " . strtoupper(str_replace('_', ' ', $score)) . "</p>
            </div>
            <div style='padding: 20px 0;'>
                <table style='width: 100%; border-collapse: collapse; font-size: 14px;'>
                    <tr><td style='padding: 8px; border-bottom: 1px solid #f1f5f9; color: #64748b;'>Vehicle Reg:</td><td style='padding: 8px; border-bottom: 1px solid #f1f5f9; font-weight: bold;'>{$booking['vehicle_reg']}</td></tr>
                    <tr><td style='padding: 8px; border-bottom: 1px solid #f1f5f9; color: #64748b;'>Client:</td><td style='padding: 8px; border-bottom: 1px solid #f1f5f9;'>{$booking['customer_name']} ({$booking['customer_phone']})</td></tr>
                    <tr><td style='padding: 8px; border-bottom: 1px solid #f1f5f9; color: #64748b;'>Payee (Sender):</td><td style='padding: 8px; border-bottom: 1px solid #f1f5f9; font-weight: bold;'>{$payeeName} ({$payeePhone})</td></tr>
                    <tr><td style='padding: 8px; border-bottom: 1px solid #f1f5f9; color: #64748b;'>Amount Paid:</td><td style='padding: 8px; border-bottom: 1px solid #f1f5f9; font-weight: bold; color: #16a34a;'>KES {$amt} (M-Pesa Code: {$code})</td></tr>
                    <tr><td style='padding: 8px; border-bottom: 1px solid #f1f5f9; color: #64748b;'>Submitted By:</td><td style='padding: 8px; border-bottom: 1px solid #f1f5f9;'>{$submittedBy['name']}</td></tr>
                </table>
                <div style='margin-top: 14px; padding: 12px; background: #f8fafc; border: 1px solid #cbd5e1; border-radius: 6px; font-family: monospace; font-size: 12px;'>
                    <strong>Pasted M-Pesa Confirmation Message:</strong><br>{$smsEsc}
                </div>
                <div style='margin-top: 16px; padding: 10px; background: #fffbeb; border: 1px solid #fde68a; border-radius: 6px; font-size: 13px; color: #92400e;'>
                    <strong>Action Required:</strong> Open Operations Dashboard &rarr; <em>M-Pesa Payment Approvals</em> to verify and approve so the client receipt is unlocked.
                </div>
            </div>
        </div>
        ";

        self::send($to, $subject, $body);
    }
}
