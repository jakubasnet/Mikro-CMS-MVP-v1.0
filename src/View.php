<?php
declare(strict_types=1);

namespace Cms;

/** Widoki panelu. Wszystkie dane przechodzą przez e(). */
final class View
{
    private static function e(mixed $value): string
    {
        return Html::escape((string) $value);
    }

    private static function hidden(array $values): string
    {
        $html = '';
        foreach ($values as $name => $value) {
            $html .= '<input type="hidden" name="' . self::e($name) . '" value="' . self::e($value) . '">';
        }
        return $html;
    }

    private static function pageUrl(string $scope): string
    {
        return $scope === 'index' || $scope === Site::GLOBAL ? '../' : '../' . rawurlencode($scope);
    }

    /** @param array{0: string, 1: string}|null $flash */
    public static function page(string $title, string $body, string $siteName = '', ?string $user = null, string $token = '', ?array $flash = null): string
    {
        $nav = '';
        if ($user !== null) {
            $nav = '<nav><a href="./">Strony</a><a href="../" target="_blank" rel="noopener">Zobacz stronę ↗</a><a href="?a=account">Zmień hasło</a>'
                . '<form method="post" action="?a=logout">' . self::hidden(['csrf' => $token]) . '<button class="link">Wyloguj</button></form></nav>';
        }
        $message = $flash ? '<div class="flash ' . self::e($flash[0]) . '" role="status">' . self::e($flash[1]) . '</div>' : '';

        return '<!doctype html><html lang="pl"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1">'
            . '<meta name="robots" content="noindex, nofollow"><title>' . self::e($title) . ' – panel</title>'
            . '<link rel="stylesheet" href="assets/admin.css"><script src="assets/admin.js" defer></script></head><body>'
            . '<header><strong>' . self::e($siteName ?: 'Panel') . '</strong>' . $nav . '</header>'
            . '<main><h1>' . self::e($title) . '</h1>' . $message . $body . '</main></body></html>';
    }

    public static function login(string $token): string
    {
        return '<form class="card narrow" method="post" action="?a=login">' . self::hidden(['csrf' => $token])
            . '<label>Login<input name="user" autocomplete="username" required autofocus></label>'
            . '<label>Hasło<input type="password" name="password" autocomplete="current-password" required></label>'
            . '<button class="primary">Zaloguj się</button></form>';
    }

    public static function account(string $token): string
    {
        return '<form class="card narrow" method="post" action="?a=password">' . self::hidden(['csrf' => $token])
            . '<label>Obecne hasło<input type="password" name="current" autocomplete="current-password" required></label>'
            . '<label>Nowe hasło (min. ' . Auth::MIN_PASSWORD . ' znaków)<input type="password" name="new" autocomplete="new-password" minlength="' . Auth::MIN_PASSWORD . '" required></label>'
            . '<label>Powtórz nowe hasło<input type="password" name="repeat" autocomplete="new-password" required></label>'
            . '<button class="primary">Zmień hasło</button></form>';
    }

    /**
     * @param array<string, string> $pages
     * @param array{total: int, unsent: int, ready: bool}|null $inbox  null, gdy strona nie ma formularza
     */
    public static function dashboard(array $pages, bool $hasGlobal, ?array $inbox = null): string
    {
        $html = '';
        if ($inbox && !$inbox['ready']) {
            $html .= '<div class="flash error">Wysyłka e-maili z formularza nie jest skonfigurowana. Wiadomości znajdziesz tylko w panelu – powiadom administratora strony.</div>';
        } elseif ($inbox && $inbox['unsent']) {
            $html .= '<div class="flash error">Niektórych wiadomości nie udało się wysłać e-mailem (' . $inbox['unsent'] . '). Sprawdź je w zakładce Wiadomości.</div>';
        }
        $html .= '<p>Wybierz, co chcesz zmienić. Możesz edytować teksty i zdjęcia – układ strony pozostaje bez zmian.</p><div class="tiles">';
        if ($inbox) {
            $html .= '<a class="tile common" href="?a=messages"><strong>Wiadomości (' . $inbox['total'] . ')</strong><span>Zgłoszenia z formularza kontaktowego</span></a>';
        }
        foreach ($pages as $slug => $name) {
            $html .= '<a class="tile" href="?a=edit&amp;page=' . rawurlencode((string) $slug) . '"><strong>' . self::e($name) . '</strong><span>Edytuj teksty i zdjęcia</span></a>';
        }
        if ($hasGlobal) {
            $html .= '<a class="tile common" href="?a=edit&amp;page=' . Site::GLOBAL . '"><strong>Elementy wspólne</strong><span>Np. telefon, e-mail, stopka – na wszystkich stronach</span></a>';
        }
        return $html . '</div>';
    }

    public static function tabs(string $scope, string $active, bool $texts, bool $images): string
    {
        $tabs = ($texts ? ['texts' => 'Teksty'] : []) + ($images ? ['images' => 'Zdjęcia'] : []) + ['history' => 'Cofnij zmiany'];
        $html = '<div class="tabs">';
        foreach ($tabs as $id => $label) {
            $html .= '<a' . ($id === $active ? ' class="active" aria-current="page"' : '') . ' href="?a=edit&amp;page=' . rawurlencode($scope) . '&amp;tab=' . $id . '">' . $label . '</a>';
        }
        return $html . '<a class="preview" href="' . self::pageUrl($scope) . '" target="_blank" rel="noopener">Podgląd strony ↗</a></div>';
    }

    /** @param array<string, array<string, mixed>> $fields */
    private static function bySection(array $fields): array
    {
        $sections = [];
        foreach ($fields as $key => $field) {
            $sections[$field['section']][$key] = $field;
        }
        return $sections;
    }

    public static function texts(string $scope, array $fields, array $values, array $errors, string $token, string $revision): string
    {
        if (!$fields) {
            return '<p>Na tej stronie nie ma tekstów do edycji.</p>';
        }
        $html = '<form method="post" action="?a=save" data-track>' . self::hidden(['csrf' => $token, 'page' => $scope, 'revision' => $revision]);
        foreach (self::bySection($fields) as $section => $group) {
            $html .= '<fieldset class="card"><legend>' . self::e($section) . '</legend>';
            foreach ($group as $key => $field) {
                $value = is_string($values[$key] ?? null) ? $values[$key] : $field['default'];
                $html .= self::textField((string) $key, $field, $value, $errors[$key] ?? null);
            }
            $html .= '</fieldset>';
        }
        return $html . '<div class="savebar"><button class="primary">Zapisz zmiany</button></div></form>';
    }

    private static function textField(string $key, array $field, string $value, ?string $error): string
    {
        $id = 'f-' . str_replace('.', '-', $key);
        $attrs = 'id="' . self::e($id) . '" name="f[' . self::e($key) . ']" maxlength="' . (int) $field['max'] . '"';
        $kind = $field['sync'] ?? $field['kind'] ?? null;
        $hint = '';
        $toolbar = '';

        if ($field['type'] === 'rich') {
            $toolbar = '<div class="toolbar"><button type="button" data-format="bold">Pogrubienie</button>'
                . '<button type="button" data-format="list">Lista</button><button type="button" data-format="link">Link</button></div>';
            $hint = 'Pusta linia = nowy akapit. Linia zaczynająca się od „- ” = punkt listy.';
            $control = "<textarea $attrs rows=\"10\">" . self::e($value) . '</textarea>';
        } elseif (!empty($field['multiline']) || $field['type'] === 'meta') {
            $hint = $field['type'] === 'meta' ? 'Krótki opis widoczny w wynikach wyszukiwania.' : '';
            $control = "<textarea $attrs rows=\"3\">" . self::e($value) . '</textarea>';
        } else {
            $type = match ($kind) {
                'tel' => 'tel',
                'mailto' => 'email',
                default => 'text',
            };
            $hint = match ($kind) {
                'tel' => 'Numer telefonu – kliknięcie na stronie rozpocznie połączenie.',
                'mailto' => 'Adres e-mail.',
                'url' => 'Adres (link), np. https://…',
                default => '',
            };
            $control = "<input type=\"$type\" $attrs value=\"" . self::e($value) . '">';
        }

        return '<div class="field' . ($error ? ' invalid' : '') . '"><label for="' . self::e($id) . '">' . self::e($field['label']) . '</label>'
            . $toolbar . $control
            . ($error ? '<p class="error">' . self::e($error) . '</p>' : '')
            . ($hint ? '<p class="hint">' . self::e($hint) . '</p>' : '') . '</div>';
    }

    private static function thumbnail(string $src): string
    {
        if ($src === '') {
            return '<div class="thumb empty">zdjęcie z projektu strony</div>';
        }
        $url = preg_match('#^(https?:|data:|/)#i', $src) ? $src : '../' . $src;
        return '<div class="thumb"><img src="' . self::e($url) . '" alt="" loading="lazy"></div>';
    }

    private static function fileInputs(?array $size, string $fit, int $maxMb, bool $required): string
    {
        $hint = 'JPG, PNG lub WebP, maks. ' . $maxMb . ' MB.';
        if ($size) {
            $hint .= ' Zdjęcie zostanie automatycznie ' . ($fit === 'contain' ? 'dopasowane' : 'przycięte') . ' do ' . $size[0] . '×' . $size[1] . ' px.';
        }
        $html = '<label>' . ($required ? 'Wybierz zdjęcie' : 'Nowe zdjęcie') . '<input type="file" name="image" accept="image/jpeg,image/png,image/webp" data-max-mb="' . $maxMb . '"' . ($required ? ' required' : '') . '></label>';
        if ($size && $fit === 'cover') {
            $html .= '<label>Co ma zostać w kadrze<select name="focus"><option value="center">środek</option><option value="top">góra</option>'
                . '<option value="bottom">dół</option><option value="left">lewa strona</option><option value="right">prawa strona</option></select></label>';
        }
        return $html . '<p class="hint">' . self::e($hint) . '</p>';
    }

    private static function textInput(string $name, string $label, string $value): string
    {
        return '<label>' . self::e($label) . '<input type="text" name="' . $name . '" maxlength="200" value="' . self::e($value) . '"></label>';
    }

    public static function images(string $scope, array $fields, array $stored, string $token, string $revision, int $maxMb): string
    {
        if (!$fields) {
            return '<p>Na tej stronie nie ma zdjęć do podmiany.</p>';
        }
        $base = ['csrf' => $token, 'page' => $scope, 'revision' => $revision];
        $html = '';
        foreach (self::bySection($fields) as $section => $group) {
            $html .= '<h2>' . self::e($section) . '</h2>';
            foreach ($group as $key => $field) {
                $html .= $field['type'] === 'gallery'
                    ? self::gallery((string) $key, $field, Template::galleryItems($field, $stored[$key] ?? null), $base, $maxMb)
                    : self::image((string) $key, $field, is_string($stored[$key]['src'] ?? null) ? $stored[$key] : $field['default'], $base, $maxMb);
            }
        }
        return $html;
    }

    private static function image(string $key, array $field, array $value, array $base, int $maxMb): string
    {
        $isBg = $field['type'] === 'bg';
        return '<form class="card image" method="post" action="?a=image" enctype="multipart/form-data">'
            . self::hidden($base + ['key' => $key])
            . self::thumbnail($value['src'])
            . '<div><h3>' . self::e($field['label']) . ($isBg ? ' <small>(tło)</small>' : '') . '</h3>'
            . self::fileInputs($field['size'], $field['fit'], $maxMb, $isBg)
            . ($isBg ? '' : self::textInput('alt', 'Opis zdjęcia (dla Google i osób niewidomych)', $value['alt'] ?? ''))
            . '<button class="primary">Zapisz</button></div></form>';
    }

    private static function gallery(string $key, array $field, array $items, array $base, int $maxMb): string
    {
        $dynamic = $field['min'] !== $field['max'];
        $count = count($field['sizes']);
        $html = '<h3>' . self::e($field['label']) . ' <small>(liczba zdjęć: ' . count($items) . ($dynamic ? ', maksymalnie ' . $field['max'] : '') . ')</small></h3><div class="gallery">';
        $form = static fn(int $index): string => '<form class="card" method="post" action="?a=gallery" enctype="multipart/form-data">'
            . self::hidden($base + ['key' => $key, 'index' => $index]);

        foreach ($items as $i => $item) {
            $html .= $form($i) . self::thumbnail($item['src'])
                . self::fileInputs($count ? $field['sizes'][$i % $count] : null, $field['fit'], $maxMb, false)
                . self::textInput('alt', 'Opis zdjęcia', $item['alt'])
                . ($field['hasCaption'] ? self::textInput('caption', 'Podpis pod zdjęciem', $item['caption']) : '')
                . '<div class="actions"><button class="primary" name="op" value="save">Zapisz</button>'
                . ($dynamic && count($items) > $field['min'] ? '<button class="danger" name="op" value="remove" data-confirm="Usunąć to zdjęcie z galerii?" formnovalidate>Usuń</button>' : '')
                . '</div></form>';
        }
        if ($dynamic && count($items) < $field['max']) {
            $html .= $form(count($items)) . '<h4>Dodaj zdjęcie</h4>'
                . self::fileInputs($count ? $field['sizes'][count($items) % $count] : null, $field['fit'], $maxMb, true)
                . self::textInput('alt', 'Opis zdjęcia', '')
                . ($field['hasCaption'] ? self::textInput('caption', 'Podpis pod zdjęciem', '') : '')
                . '<button class="primary" name="op" value="add">Dodaj</button></form>';
        }

        return $html . '</div>';
    }

    /** @param array<string, array<string, mixed>> $messages */
    public static function messages(array $messages, string $token, int $retentionDays): string
    {
        $html = '<p>Wiadomości są usuwane automatycznie po ' . $retentionDays . ' dniach. Zawierają dane osobowe – usuń te, których nie potrzebujesz.</p>';
        if (!$messages) {
            return $html . '<p>Nie ma żadnych wiadomości.</p>';
        }
        foreach ($messages as $id => $message) {
            $email = (string) ($message['email'] ?? '');
            $phone = (string) ($message['phone'] ?? '');
            $html .= '<article class="card message"><h3>' . self::e($message['name'] ?? '')
                . ' <small>' . date('d.m.Y, H:i', (int) ($message['time'] ?? 0)) . '</small></h3>'
                . (empty($message['sent']) ? '<p class="error">Nie wysłano e-mailem</p>' : '')
                . '<p><a href="mailto:' . self::e($email) . '">' . self::e($email) . '</a>'
                . ($phone !== '' ? ' · <a href="tel:' . self::e(preg_replace('/[^+\d]/', '', $phone)) . '">' . self::e($phone) . '</a>' : '') . '</p>'
                . '<p>' . nl2br(self::e($message['message'] ?? '')) . '</p>'
                . '<form method="post" action="?a=message_delete">' . self::hidden(['csrf' => $token, 'id' => $id])
                . '<button class="danger" data-confirm="Usunąć tę wiadomość? Nie da się tego cofnąć.">Usuń</button></form></article>';
        }

        return $html;
    }

    /** @param array<string, \DateTimeImmutable> $versions */
    public static function history(string $scope, array $versions, string $token): string
    {
        if (!$versions) {
            return '<p>Nie było jeszcze żadnych zmian, więc nie ma czego cofać.</p>';
        }
        $html = '<p>Każda pozycja to stan strony <strong>sprzed</strong> zmiany wykonanej o podanej godzinie. Przywrócenie też można potem cofnąć.</p><div class="card">';
        foreach ($versions as $id => $date) {
            $html .= '<form class="version" method="post" action="?a=restore">' . self::hidden(['csrf' => $token, 'page' => $scope, 'version' => $id])
                . '<span>Zmiana z ' . $date->format('d.m.Y, H:i:s') . '</span><button data-confirm="Przywrócić stan sprzed tej zmiany?">Cofnij do tego stanu</button></form>';
        }
        return $html . '</div>';
    }
}
