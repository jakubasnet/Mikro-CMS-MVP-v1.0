<?php
// Narzędzie dla twórcy strony (tylko z wiersza poleceń).
declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

require dirname(__DIR__) . '/src/bootstrap.php';

$site = Cms\Site::load(dirname(__DIR__));
$auth = $site->auth();
[$command, $name] = [$argv[1] ?? '', $argv[2] ?? ''];

try {
    switch ($command) {
        case 'user:create':
        case 'user:password':
            $exists = isset($auth->users()[$name]);
            if ($command === 'user:create' && $exists) {
                throw new Cms\UserError('Taki użytkownik już istnieje (użyj user:password).');
            }
            if ($command === 'user:password' && !$exists) {
                throw new Cms\UserError('Nie ma takiego użytkownika.');
            }
            $password = Cms\Auth::generatePassword();
            $auth->setPassword($name, $password);
            echo "Login:  $name\nHasło:  $password\n(hasło pokazujemy tylko teraz; można je zmienić w panelu)\n";
            break;

        case 'user:delete':
            echo $auth->deleteUser($name) ? "Usunięto.\n" : "Nie ma takiego użytkownika.\n";
            break;

        case 'user:list':
            echo implode("\n", array_keys($auth->users())), "\n";
            break;

        case 'unlock':
            $auth->clearThrottle();
            echo "Odblokowano logowanie.\n";
            break;

        case 'mail:test':
            $recipient = (string) $site->config['contact_recipient'];
            if ($recipient === '') {
                throw new Cms\UserError('Ustaw contact_recipient w config.php.');
            }
            try {
                $site->mailer()->send($recipient, 'Test formularza: ' . $site->config['site_name'], "To jest wiadomość testowa z Mikro-CMS.\n");
            } catch (\Exception $e) {
                throw new Cms\UserError('Nie udało się wysłać: ' . $e->getMessage());
            }
            echo "Wysłano wiadomość testową na $recipient.\n";
            break;

        case 'check':
            $errors = 0;
            if (!extension_loaded('gd')) {
                echo "błąd: brak rozszerzenia PHP GD (podmiana zdjęć nie zadziała)\n";
                $errors++;
            }
            foreach ([$site->storage, $site->uploads] as $dir) {
                if (!is_writable($dir)) {
                    echo "błąd: katalog bez prawa zapisu: $dir\n";
                    $errors++;
                }
            }
            $types = [];
            foreach ($site->pages() as $slug) {
                $template = $site->template($slug);
                foreach ($template->problems() as [$level, $message]) {
                    echo "$level: $slug.html: $message\n";
                    $errors += $level === 'błąd' ? 1 : 0;
                }
                foreach ($template->fields() as $key => $field) {
                    if (str_starts_with((string) $key, 'global.') && ($types[$key] ??= $field['type']) !== $field['type']) {
                        echo "błąd: $slug.html: $key ma inny typ niż na pozostałych stronach\n";
                        $errors++;
                    }
                }
                echo "$slug.html: " . count($template->fields()) . " pól do edycji\n";
                foreach (Cms\ContactForm::problems((string) file_get_contents("{$site->templates}/$slug.html")) as [$level, $message]) {
                    echo "$level: $slug.html: $message\n";
                    $errors++;
                }
            }
            if ($site->hasForm()) {
                if ($site->config['contact_recipient'] === '') {
                    echo "uwaga: formularz: ustaw contact_recipient w config.php\n";
                }
                if (!$site->mailer()->isConfigured()) {
                    echo "uwaga: formularz: brak storage/mail.php (wzór: storage/mail.example.php)\n";
                }
                if (!extension_loaded('openssl')) {
                    echo "uwaga: formularz: brak rozszerzenia openssl (potrzebne do TLS/SSL)\n";
                }
            }
            echo $errors ? "Błędy: $errors\n" : "OK\n";
            exit($errors ? 1 : 0);

        default:
            echo "Użycie: php bin/cms.php <polecenie>\n"
                . "  check                 sprawdza szablony i serwer\n"
                . "  user:create LOGIN     tworzy konto i losuje hasło\n"
                . "  user:password LOGIN   losuje nowe hasło\n"
                . "  user:delete LOGIN\n"
                . "  user:list\n"
                . "  unlock                zdejmuje blokadę po nieudanych logowaniach\n"
                . "  mail:test             wysyła testowy e-mail z formularza\n";
            exit($command === '' ? 0 : 1);
    }
} catch (Cms\UserError $e) {
    fwrite(STDERR, $e->getMessage() . "\n");
    exit(1);
}
