<?php
declare(strict_types=1);

namespace Cms;

/**
 * Panel właściciela strony. Tylko formularze – żadnej edycji układu.
 */
final class Admin
{
    private Auth $auth;
    private Store $store;
    private ?string $user = null;

    public function __construct(private readonly Site $site)
    {
        $this->auth = $site->auth();
        $this->store = $site->store();
    }

    public function run(): void
    {
        $https = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') || ($_SERVER['SERVER_PORT'] ?? '') === '443';
        $this->headers($https);

        $path = (string) parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH);
        if (str_ends_with($path, '/admin')) {
            $this->redirect('admin/');
        }
        $local = in_array($_SERVER['REMOTE_ADDR'] ?? '', ['127.0.0.1', '::1'], true);
        if (!$https && !$local && $this->site->config['require_https']) {
            http_response_code(403);
            echo View::page('Wymagane HTTPS', '<div class="card"><p>Panel działa tylko przez bezpieczne połączenie. Wejdź na adres zaczynający się od <strong>https://</strong></p></div>');
            return;
        }

        $this->auth->startSession($https, substr($path, 0, (int) strrpos($path, '/') + 1) ?: '/');
        $this->user = $this->auth->currentUser();
        $action = self::input($_GET, 'a');

        if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST') {
            // po przekroczeniu post_max_size PHP odrzuca całe żądanie, łącznie z tokenem
            if (!$_POST && (int) ($_SERVER['CONTENT_LENGTH'] ?? 0) > 0) {
                $this->flash('error', 'Plik jest za duży dla serwera. Zmniejsz zdjęcie i spróbuj ponownie.');
                $this->redirect('./');
            }
            if (!$this->auth->checkCsrf($_POST['csrf'] ?? null)) {
                $this->flash('error', 'Formularz wygasł. Spróbuj jeszcze raz.');
                $this->redirect('./');
            }
            $this->post($action);
            return;
        }

        if ($this->user === null) {
            $this->show('Logowanie', View::login($this->auth->csrfToken()));
            return;
        }

        match ($action) {
            'edit' => $this->edit(self::input($_GET, 'page'), self::input($_GET, 'tab')),
            'account' => $this->show('Zmiana hasła', View::account($this->auth->csrfToken())),
            'messages' => $this->messages(),
            default => $this->dashboard(),
        };
    }

    private function messages(): void
    {
        $this->show('Wiadomości z formularza', View::messages(
            $this->site->messages()->all(),
            $this->auth->csrfToken(),
            (int) $this->site->config['messages_retention_days']
        ));
    }

    private function post(string $action): void
    {
        if ($action === 'login') {
            $this->login();
        }
        if ($this->user === null) {
            $this->flash('error', 'Sesja wygasła. Zaloguj się ponownie.');
            $this->redirect('./');
        }
        if ($action === 'logout') {
            $this->auth->logout();
            $this->redirect('./');
        }
        if ($action === 'password') {
            $this->password();
        }
        if ($action === 'message_delete') {
            $deleted = $this->site->messages()->delete(self::input($_POST, 'id'));
            $this->flash($deleted ? 'ok' : 'error', $deleted ? 'Wiadomość usunięta.' : 'Nie ma takiej wiadomości.');
            $this->redirect('?a=messages');
        }

        $scope = self::input($_POST, 'page');
        $this->requireScope($scope);
        $tab = match ($action) {
            'save' => 'texts',
            'image', 'gallery' => 'images',
            default => 'history',
        };
        $back = '?a=edit&page=' . rawurlencode($scope) . '&tab=' . $tab;

        try {
            match ($action) {
                'save' => $this->saveTexts($scope),
                'image' => $this->saveImage($scope),
                'gallery' => $this->saveGallery($scope),
                'restore' => $this->restore($scope),
                default => throw new UserError('Nieznana operacja.'),
            };
            $this->store->collectGarbage($this->site->uploads);
        } catch (UserError $e) {
            $this->flash('error', $e->getMessage());
        }
        $this->redirect($back);
    }

    private function login(): never
    {
        $name = self::input($_POST, 'user');
        try {
            if (!$this->auth->verify($name, self::input($_POST, 'password'), $_SERVER['REMOTE_ADDR'] ?? '?')) {
                throw new UserError('Niepoprawny login lub hasło.');
            }
            $this->auth->login($name);
        } catch (UserError $e) {
            $this->flash('error', $e->getMessage());
        }
        $this->redirect('./');
    }

    private function password(): never
    {
        $user = (string) $this->user;
        try {
            $new = self::input($_POST, 'new');
            if (!$this->auth->verify($user, self::input($_POST, 'current'), $_SERVER['REMOTE_ADDR'] ?? '?')) {
                throw new UserError('Obecne hasło jest niepoprawne.');
            }
            if ($new !== self::input($_POST, 'repeat')) {
                throw new UserError('Powtórzone hasło jest inne niż nowe.');
            }
            $this->auth->setPassword($user, $new);
            $this->auth->login($user);
            $this->flash('ok', 'Hasło zostało zmienione.');
            $this->redirect('./');
        } catch (UserError $e) {
            $this->flash('error', $e->getMessage());
            $this->redirect('?a=account');
        }
    }

    private function dashboard(): void
    {
        $pages = [];
        foreach ($this->site->pages() as $slug) {
            $pages[$slug] = $this->pageName($slug);
        }
        $messages = $this->site->messages()->all();
        $inbox = null;
        if ($messages || $this->site->hasForm()) {
            $inbox = [
                'total' => count($messages),
                'unsent' => count(array_filter($messages, static fn(array $m): bool => empty($m['sent']))),
                'ready' => $this->site->mailer()->isConfigured() && $this->site->config['contact_recipient'] !== '',
            ];
        }
        $this->show('Twoja strona', View::dashboard($pages, (bool) $this->site->fields(Site::GLOBAL), $inbox));
    }

    /**
     * @param array<string, string> $posted  wartości do ponownego wyświetlenia po błędzie
     * @param array<string, string> $errors
     */
    private function edit(string $scope, string $tab, array $posted = [], array $errors = []): void
    {
        $this->requireScope($scope);
        $fields = $this->site->fields($scope);
        $texts = array_filter($fields, static fn(array $f): bool => in_array($f['type'], ['text', 'rich', 'link', 'meta'], true));
        $images = array_diff_key($fields, $texts);
        $tab = in_array($tab, ['texts', 'images', 'history'], true) ? $tab : ($texts ? 'texts' : 'images');
        $stored = $this->store->read($scope);
        $token = $this->auth->csrfToken();
        $revision = $this->store->revision($scope);

        $body = match ($tab) {
            'texts' => View::texts($scope, $texts, $posted + $stored, $errors, $token, $revision),
            'images' => View::images($scope, $images, $stored, $token, $revision, (int) $this->site->config['max_upload_mb']),
            'history' => View::history($scope, $this->store->history($scope), $token),
        };
        $name = $scope === Site::GLOBAL ? 'Elementy wspólne' : $this->pageName($scope);
        $this->show($name, View::tabs($scope, $tab, (bool) $texts, (bool) $images) . $body);
    }

    private function saveTexts(string $scope): void
    {
        $posted = is_array($_POST['f'] ?? null) ? $_POST['f'] : [];
        $stored = $this->store->read($scope);
        $changes = $values = $errors = [];

        foreach ($this->site->fields($scope) as $key => $field) {
            if (!in_array($field['type'], ['text', 'rich', 'link', 'meta'], true) || !is_string($posted[$key] ?? null)) {
                continue;
            }
            $value = Text::normalize($posted[$key]);
            if (!($field['type'] === 'rich' || !empty($field['multiline']))) {
                $value = str_replace("\n", ' ', $value);
            }
            $values[$key] = $value;
            if ($value === (is_string($stored[$key] ?? null) ? $stored[$key] : $field['default'])) {
                continue;
            }
            $error = self::validate($field, $value);
            if ($error !== null) {
                $errors[$key] = $error;
            } else {
                $changes[$key] = $value;
            }
        }

        if ($errors) {
            $this->flash('error', 'Nic nie zapisano – popraw zaznaczone pola.');
            $this->edit($scope, 'texts', $values, $errors);
            exit;
        }
        if (!$changes) {
            $this->flash('ok', 'Nie było żadnych zmian do zapisania.');
            return;
        }
        $fields = $this->site->fields($scope);
        $this->store->update($scope, static function (array $data) use ($changes, $fields, $scope): array {
            foreach ($changes as $key => $value) {
                // element wspólny zapisujemy zawsze: projekty podstron mogą mieć różne teksty domyślne
                if ($value === $fields[$key]['default'] && $scope !== Site::GLOBAL) {
                    unset($data[$key]);
                } else {
                    $data[$key] = $value;
                }
            }
            return $data;
        }, self::input($_POST, 'revision'));
        $this->flash('ok', 'Zapisano. Zmiany są już widoczne na stronie.');
    }

    /** @param array<string, mixed> $field */
    public static function validate(array $field, string $value): ?string
    {
        if ($value === '') {
            // pusty link nie miałby dokąd prowadzić, więc data-cms-optional go nie dotyczy
            $allowed = ($field['type'] ?? null) !== 'link' && ($field['optional'] || $field['default'] === '');
            return $allowed ? null : 'To pole nie może być puste (zmieniłoby to wygląd strony).';
        }
        if (Text::length($value) > $field['max']) {
            return 'Tekst jest za długi – maksymalnie ' . $field['max'] . ' znaków.';
        }
        if (($field['sync'] ?? null) === 'tel' || ($field['kind'] ?? null) === 'tel') {
            return Text::isPhone($value) ? null : 'Wpisz poprawny numer telefonu, np. +48 600 100 200.';
        }
        if (($field['sync'] ?? null) === 'mailto' || ($field['kind'] ?? null) === 'mailto') {
            return Text::isEmail($value) ? null : 'Wpisz poprawny adres e-mail.';
        }
        if (($field['kind'] ?? null) === 'url' && Text::safeUrl($value) === null) {
            return 'Wpisz poprawny adres, np. https://facebook.com/twojafirma';
        }

        return null;
    }

    /** @return array<string, mixed> */
    private function imageField(string $scope, string $key, array $types): array
    {
        $field = $this->site->fields($scope)[$key] ?? null;
        if ($field === null || !in_array($field['type'], $types, true)) {
            throw new UserError('Nie ma takiego zdjęcia na tej stronie.');
        }
        return $field;
    }

    private static function hasUpload(): bool
    {
        return is_array($_FILES['image'] ?? null) && ($_FILES['image']['error'] ?? null) !== UPLOAD_ERR_NO_FILE;
    }

    /**
     * @param array{0: int, 1: int}|null $size
     * @return array{src: string, full: string, small: bool}
     */
    private function upload(?array $size, string $fit, bool $withFull): array
    {
        $images = $this->site->images();
        $tmp = $images->fromUpload(is_array($_FILES['image'] ?? null) ? $_FILES['image'] : []);
        $main = $images->process($tmp, $size, $fit, self::input($_POST, 'focus'));
        $full = $withFull ? $images->process($tmp, null, box: 1600)['src'] : '';

        return ['src' => $main['src'], 'full' => $full, 'small' => $main['small']];
    }

    private function saveImage(string $scope): void
    {
        $key = self::input($_POST, 'key');
        $field = $this->imageField($scope, $key, ['image', 'bg']);
        $upload = self::hasUpload() || $field['type'] === 'bg' ? $this->upload($field['size'], $field['fit'], false) : null;
        $alt = self::caption('alt');

        $this->store->update($scope, static function (array $data) use ($key, $field, $upload, $alt): array {
            $old = is_string($data[$key]['src'] ?? null) ? $data[$key] : $field['default'];
            $new = ['src' => $upload['src'] ?? $old['src'], 'alt' => $field['type'] === 'bg' ? '' : $alt];
            if ($new !== $old) {
                $data[$key] = $new;
            }
            return $data;
        }, self::input($_POST, 'revision'));
        $this->saved($upload['small'] ?? false);
    }

    private function saveGallery(string $scope): void
    {
        $key = self::input($_POST, 'key');
        $field = $this->imageField($scope, $key, ['gallery']);
        $op = self::input($_POST, 'op');
        $stored = $this->store->read($scope)[$key] ?? null;
        $items = Template::galleryItems($field, $stored);
        $index = filter_var(self::input($_POST, 'index'), FILTER_VALIDATE_INT);

        if ($op === 'add') {
            if (count($items) >= $field['max']) {
                throw new UserError('Galeria ma już maksymalną liczbę zdjęć.');
            }
            $index = count($items);
        } elseif ($index === false || !isset($items[$index])) {
            throw new UserError('Nie ma takiego zdjęcia w galerii.');
        }

        $small = false;
        if ($op === 'remove') {
            if (count($items) <= $field['min']) {
                throw new UserError('Nie można usunąć – minimalna liczba zdjęć w tej galerii to ' . $field['min'] . '.');
            }
            array_splice($items, $index, 1);
        } else {
            $item = $items[$index] ?? ['src' => '', 'alt' => '', 'full' => '', 'caption' => ''];
            if ($op === 'add' || self::hasUpload()) {
                $count = count($field['sizes']);
                $size = $count ? $field['sizes'][$index % $count] : null;
                $upload = $this->upload($size, $field['fit'], $field['hasFull']);
                $small = $upload['small'];
                $item['src'] = $upload['src'];
                $item['full'] = $upload['full'];
            }
            $item['alt'] = self::caption('alt');
            $item['caption'] = $field['hasCaption'] ? self::caption('caption') : '';
            $items[$index] = $item;
        }

        $this->store->update($scope, static function (array $data) use ($key, $field, $items): array {
            if ($items === $field['default']) {
                unset($data[$key]);
            } else {
                $data[$key] = array_values($items);
            }
            return $data;
        }, self::input($_POST, 'revision'));
        $this->saved($small);
    }

    private static function caption(string $name): string
    {
        $value = str_replace("\n", ' ', Text::normalize(self::input($_POST, $name)));
        if (Text::length($value) > 200) {
            throw new UserError('Opis może mieć maksymalnie 200 znaków.');
        }
        return $value;
    }

    private function saved(bool $small): void
    {
        $this->flash('ok', 'Zapisano.' . ($small ? ' Uwaga: zdjęcie jest dość małe i może być nieostre – jeśli to możliwe, wgraj większe.' : ''));
    }

    private function restore(string $scope): void
    {
        $this->store->restore($scope, self::input($_POST, 'version'));
        $this->flash('ok', 'Przywrócono wybraną wersję.');
    }

    private function requireScope(string $scope): void
    {
        if ($scope !== Site::GLOBAL && !in_array($scope, $this->site->pages(), true)) {
            $this->flash('error', 'Nie ma takiej podstrony.');
            $this->redirect('./');
        }
    }

    private function pageName(string $slug): string
    {
        return $this->site->template($slug)?->pageTitle() ?? ($slug === 'index' ? 'Strona główna' : ucfirst(str_replace('-', ' ', $slug)));
    }

    private function show(string $title, string $body): void
    {
        $flash = $_SESSION['flash'] ?? null;
        unset($_SESSION['flash']);
        echo View::page($title, $body, (string) $this->site->config['site_name'], $this->user, $this->user ? $this->auth->csrfToken() : '', $flash);
    }

    private function flash(string $type, string $message): void
    {
        $_SESSION['flash'] = [$type, $message];
    }

    private function redirect(string $to): never
    {
        header('Location: ' . $to, true, 303);
        exit;
    }

    private static function input(array $source, string $name): string
    {
        return is_string($source[$name] ?? null) ? $source[$name] : '';
    }

    private function headers(bool $https): void
    {
        header("Content-Security-Policy: default-src 'none'; style-src 'self'; script-src 'self'; img-src 'self' https: data:; form-action 'self'; frame-ancestors 'none'; base-uri 'none'");
        header('X-Frame-Options: DENY');
        header('X-Content-Type-Options: nosniff');
        header('Referrer-Policy: same-origin');
        header('Cache-Control: no-store');
        header('X-Robots-Tag: noindex, nofollow');
        if ($https) {
            header('Strict-Transport-Security: max-age=15552000');
        }
    }
}
