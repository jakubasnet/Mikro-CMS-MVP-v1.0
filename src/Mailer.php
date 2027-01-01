<?php
declare(strict_types=1);

namespace Cms;

use PHPMailer\PHPMailer\PHPMailer;

/**
 * Wysyłka przez SMTP (PHPMailer). Dane skrzynki w storage/mail.php, poza repozytorium.
 */
final class Mailer
{
    private const LOCAL_HOSTS = ['localhost', '127.0.0.1', '::1'];

    public function __construct(private readonly string $configFile)
    {
    }

    public function isConfigured(): bool
    {
        return is_file($this->configFile);
    }

    /** @throws \Exception gdy brak konfiguracji lub serwer odrzuci wiadomość */
    public function send(string $to, string $subject, string $body, string $replyEmail = '', string $replyName = ''): void
    {
        if (!$this->isConfigured()) {
            throw new \RuntimeException('Brak pliku storage/mail.php z danymi skrzynki.');
        }
        $config = (require $this->configFile) + ['host' => '', 'port' => 587, 'secure' => 'tls', 'username' => '', 'password' => '', 'from' => '', 'from_name' => ''];
        if (!in_array($config['secure'], ['tls', 'ssl'], true) && !in_array($config['host'], self::LOCAL_HOSTS, true)) {
            throw new \RuntimeException('Połączenie bez szyfrowania jest dozwolone tylko z localhost – ustaw secure na "tls" lub "ssl".');
        }

        foreach (['Exception', 'PHPMailer', 'SMTP'] as $class) {
            require_once __DIR__ . "/vendor/phpmailer/$class.php";
        }
        $mail = new PHPMailer(true);
        $mail->isSMTP();
        $mail->Host = $config['host'];
        $mail->Port = (int) $config['port'];
        $mail->SMTPSecure = in_array($config['secure'], ['tls', 'ssl'], true) ? $config['secure'] : '';
        $mail->SMTPAutoTLS = $mail->SMTPSecure !== '';
        $mail->SMTPAuth = $config['username'] !== '';
        $mail->Username = $config['username'];
        $mail->Password = $config['password'];
        // domyślne 5 minut zawiesiłoby stronę odwiedzającego
        $mail->Timeout = 15;
        $mail->getSMTPInstance()->Timelimit = 15;
        $mail->CharSet = PHPMailer::CHARSET_UTF8;
        $mail->XMailer = ' ';
        $mail->setFrom($config['from'] ?: $config['username'], $config['from_name']);
        $mail->addAddress($to);
        if ($replyEmail !== '') {
            $mail->addReplyTo($replyEmail, $replyName);
        }
        $mail->Subject = $subject;
        $mail->isHTML(false);
        $mail->Body = $body;
        $mail->send();
    }
}
