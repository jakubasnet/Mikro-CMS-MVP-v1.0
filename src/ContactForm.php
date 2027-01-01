<?php
declare(strict_types=1);

namespace Cms;

/**
 * Formularz kontaktowy: <form data-cms-form="contact"> w szablonie.
 * Stały zestaw pól: name, email, phone (opcjonalne), message, consent.
 */
final class ContactForm
{
    private const LIMITS = ['name' => 100, 'email' => 200, 'phone' => 30, 'message' => 5000];
    private const REQUIRED = ['name', 'email', 'message', 'consent'];
    private const HONEYPOT = '_cms_extra';
    private const MIN_SECONDS = 3;
    private const MAX_SECONDS = 86400;
    private const PER_IP = [5, 3600];
    private const TOTAL = [100, 86400];
    private const MARKER_ATTRS = ['data-cms-form', 'data-cms-form-success', 'data-cms-form-error'];

    public function __construct(private readonly Site $site)
    {
    }

    /** @return Node[] */
    private static function forms(Node $root): array
    {
        $forms = [];
        foreach ($root->walk() as $node) {
            if ($node->name === 'form' && $node->has('data-cms-form')) {
                $forms[] = $node;
            }
        }
        return $forms;
    }

    public static function exists(string $html): bool
    {
        return str_contains($html, 'data-cms-form') && self::forms(Html::parse($html)) !== [];
    }

    /** Fragment adresu, do którego przeglądarka przewinie po wysłaniu. */
    public static function anchor(string $html): string
    {
        $id = (self::forms(Html::parse($html))[0] ?? null)?->attr('id') ?? '';
        return preg_match('/^[A-Za-z0-9_-]+$/', $id) ? '#' . $id : '';
    }

    /** @return array<int, array{0: string, 1: string}> */
    public static function problems(string $html): array
    {
        $problems = [];
        foreach (self::forms(Html::parse($html)) as $form) {
            $names = [];
            foreach ($form->walk() as $node) {
                $expected = match ($node->attr('name')) {
                    'message' => $node->name === 'textarea',
                    'consent' => $node->name === 'input' && $node->attr('type') === 'checkbox',
                    default => $node->name === 'input',
                };
                if ($expected && $node->has('name')) {
                    $names[] = $node->attr('name');
                }
            }
            foreach (array_diff(self::REQUIRED, $names) as $missing) {
                $problems[] = ['błąd', "formularz: brak pola \"$missing\""];
            }
        }
        return $problems;
    }

    /**
     * @param array<string, mixed> $post
     * @param array<string, mixed> $server
     * @return array{success: bool, errors: string[], values: array<string, string>}
     */
    public function submit(array $post, array $server, string $page): array
    {
        $values = [];
        foreach (self::LIMITS as $name => $_) {
            $value = Text::normalize(is_string($post[$name] ?? null) ? $post[$name] : '');
            // pola jednoliniowe trafiają do nagłówków e-maila
            $values[$name] = $name === 'message' ? $value : str_replace(["\n", "\t"], ' ', $value);
        }
        $values['consent'] = empty($post['consent']) ? '' : '1';
        $fail = static fn(array $errors): array => ['success' => false, 'errors' => $errors, 'values' => $values];
        $success = ['success' => true, 'errors' => [], 'values' => []];

        if (!self::sameOrigin($server)) {
            return $fail(['Nie udało się wysłać formularza. Odśwież stronę i spróbuj ponownie.']);
        }
        if (($post[self::HONEYPOT] ?? '') !== '') {
            return $success; // bot nie powinien wiedzieć, że został wykryty
        }
        $age = $this->tokenAge($post['_cms_token'] ?? null, $page);
        if ($age === null || $age > self::MAX_SECONDS) {
            return $fail(['Formularz wygasł. Kliknij „Wyślij” jeszcze raz.']);
        }
        if ($age < self::MIN_SECONDS) {
            return $fail(['Wysłano bardzo szybko. Odczekaj kilka sekund i kliknij „Wyślij” jeszcze raz.']);
        }
        $errors = self::validate($values);
        if ($errors) {
            return $fail($errors);
        }
        if (!$this->allow((string) ($server['REMOTE_ADDR'] ?? '?'))) {
            return $fail(['Wysłano zbyt wiele wiadomości. Spróbuj później lub skontaktuj się telefonicznie.']);
        }

        return $this->deliver($values, $page) ? $success
            : $fail(['Nie udało się wysłać wiadomości. Skontaktuj się z nami telefonicznie.']);
    }

    /** @param array<string, string> $values @return string[] */
    private static function validate(array $values): array
    {
        $errors = [];
        if ($values['name'] === '') {
            $errors[] = 'Podaj imię.';
        }
        if (!Text::isEmail($values['email'])) {
            $errors[] = 'Podaj poprawny adres e-mail.';
        }
        if ($values['phone'] !== '' && !Text::isPhone($values['phone'])) {
            $errors[] = 'Podaj poprawny numer telefonu albo zostaw pole puste.';
        }
        if ($values['message'] === '') {
            $errors[] = 'Wpisz treść wiadomości.';
        }
        foreach (self::LIMITS as $name => $limit) {
            if (Text::length($values[$name]) > $limit) {
                $errors[] = "Zbyt długa treść pola (maksymalnie $limit znaków).";
            }
        }
        if ($values['consent'] === '') {
            $errors[] = 'Zaznacz zgodę na przetwarzanie danych.';
        }
        return $errors;
    }

    /** Zapisuje kopię i wysyła e-mail. Sukces, jeśli wiadomość nie zginęła. */
    private function deliver(array $values, string $page): bool
    {
        $messages = $this->site->messages();
        $id = null;
        try {
            $id = $messages->add(array_diff_key($values, ['consent' => 0]) + ['page' => $page]);
        } catch (\Throwable $e) {
            $this->logError($e);
        }
        try {
            $recipient = (string) $this->site->config['contact_recipient'];
            if ($recipient === '') {
                throw new \RuntimeException('Nie ustawiono contact_recipient w config.php.');
            }
            $body = "Imię: {$values['name']}\nE-mail: {$values['email']}\nTelefon: {$values['phone']}\n"
                . "Podstrona: $page\nZgoda na przetwarzanie danych: tak\n\n{$values['message']}\n";
            $this->site->mailer()->send($recipient, 'Wiadomość ze strony: ' . $this->site->config['site_name'], $body, $values['email'], $values['name']);
        } catch (\Throwable $e) {
            $this->logError($e);
            return $id !== null;
        }
        if ($id !== null) {
            $messages->markSent($id);
        }
        return true;
    }

    private function logError(\Throwable $e): void
    {
        @file_put_contents($this->site->storage . '/logs/error.log', date('c') . ' formularz: ' . $e->getMessage() . PHP_EOL, FILE_APPEND | LOCK_EX);
    }

    private static function sameOrigin(array $server): bool
    {
        if (($server['HTTP_SEC_FETCH_SITE'] ?? '') === 'cross-site') {
            return false;
        }
        $origin = (string) ($server['HTTP_ORIGIN'] ?? '');
        if ($origin === '' || $origin === 'null') {
            return true;
        }
        $parts = parse_url($origin);
        $host = ($parts['host'] ?? '') . (isset($parts['port']) ? ':' . $parts['port'] : '');

        return strcasecmp($host, (string) ($server['HTTP_HOST'] ?? '')) === 0;
    }

    /** Sekret do podpisywania tokenów; powstaje przy pierwszym użyciu. */
    private function key(): string
    {
        $file = $this->site->storage . '/form.key';
        if (!is_file($file)) {
            $tmp = $file . '.' . bin2hex(random_bytes(6)) . '.tmp';
            file_put_contents($tmp, bin2hex(random_bytes(32)));
            rename($tmp, $file);
        }
        $key = (string) file_get_contents($file);
        if (strlen($key) < 64) {
            throw new \RuntimeException('Uszkodzony plik storage/form.key');
        }
        return $key;
    }

    public function token(string $page, int $time): string
    {
        return $time . '.' . hash_hmac('sha256', $page . '|' . $time, $this->key());
    }

    private function tokenAge(mixed $token, string $page): ?int
    {
        if (!is_string($token) || !preg_match('/^(\d{1,12})\./', $token, $m) || !hash_equals($this->token($page, (int) $m[1]), $token)) {
            return null;
        }
        return time() - (int) $m[1];
    }

    /** Limit wiadomości: na adres IP (przechowywany jako skrót) i łączny. */
    private function allow(string $ip): bool
    {
        $rules = ['ip:' . hash_hmac('sha256', $ip, $this->key()) => self::PER_IP, 'all' => self::TOTAL];
        $handle = fopen($this->site->storage . '/form-throttle.json', 'c+');
        if ($handle === false || !flock($handle, LOCK_EX)) {
            throw new \RuntimeException('Brak dostępu do storage/form-throttle.json');
        }
        try {
            $log = json_decode((string) stream_get_contents($handle), true);
            $log = is_array($log) ? $log : [];
            $now = time();
            foreach ($log as $key => $times) {
                $log[$key] = array_values(array_filter($times, static fn($t): bool => $t > $now - self::TOTAL[1]));
                if (!$log[$key]) {
                    unset($log[$key]);
                }
            }
            foreach ($rules as $key => [$max, $window]) {
                if (count(array_filter($log[$key] ?? [], static fn($t): bool => $t > $now - $window)) >= $max) {
                    return false;
                }
            }
            foreach ($rules as $key => $_) {
                $log[$key][] = $now;
            }
            ftruncate($handle, 0);
            rewind($handle);
            fwrite($handle, (string) json_encode($log));

            return true;
        } finally {
            flock($handle, LOCK_UN);
            fclose($handle);
        }
    }

    /**
     * Uzupełnia gotowy HTML strony: ukryte pola, wpisane wartości i komunikaty.
     *
     * @param array{success: bool, errors: string[], values: array<string, string>} $state
     */
    public function decorate(string $html, string $page, array $state): string
    {
        if (!str_contains($html, 'data-cms-form')) {
            return $html;
        }
        $root = Html::parse($html);
        $forms = self::forms($root);
        $edits = [];
        $hasSuccess = $hasError = false;

        foreach ($root->walk() as $node) {
            $isSuccess = $node->has('data-cms-form-success');
            if (!$isSuccess && !$node->has('data-cms-form-error')) {
                continue;
            }
            $hasSuccess = $hasSuccess || $isSuccess;
            $hasError = $hasError || !$isSuccess;
            $visible = $isSuccess ? $state['success'] : (bool) $state['errors'];
            $set = $visible ? [] : ['hidden' => 'hidden'];
            $edits[] = [$node->start, $node->openEnd, Html::openTag($node, $set, [...self::MARKER_ATTRS, ...($visible ? ['hidden'] : [])])];
            if (!$isSuccess && $visible) {
                $edits[] = [$node->openEnd, $node->innerEnd, implode('<br>', array_map(Html::escape(...), $state['errors']))];
            }
        }

        foreach ($forms as $i => $form) {
            $action = $form->attr('id') !== null ? ['action' => '#' . $form->attr('id')] : [];
            $edits[] = [$form->start, $form->openEnd, Html::openTag($form, ['method' => 'post'] + $action, [...self::MARKER_ATTRS, 'enctype', ...($action ? [] : ['action'])])];

            $extra = '';
            if ($i === 0 && $state['success'] && !$hasSuccess) {
                $extra .= '<p role="status">Dziękujemy! Wiadomość została wysłana.</p>';
            }
            if ($i === 0 && $state['errors'] && !$hasError) {
                $extra .= '<p role="alert">' . implode('<br>', array_map(Html::escape(...), $state['errors'])) . '</p>';
            }
            $extra .= '<input type="hidden" name="_cms_form" value="contact">'
                . '<input type="hidden" name="_cms_token" value="' . Html::escape($this->token($page, time())) . '">'
                . '<div style="position:absolute;left:-9999px" aria-hidden="true"><label>Nie wypełniaj tego pola'
                . '<input type="text" name="' . self::HONEYPOT . '" tabindex="-1" autocomplete="off"></label></div>';
            $edits[] = [$form->openEnd, $form->openEnd, $extra];

            foreach ($form->walk() as $node) {
                $name = $node->attr('name') ?? '';
                if (!in_array($node->name, ['input', 'textarea'], true) || (!isset(self::LIMITS[$name]) && $name !== 'consent')) {
                    continue;
                }
                $value = $state['values'][$name] ?? '';
                $set = in_array($name, self::REQUIRED, true) ? ['required' => 'required'] : [];
                $remove = [];
                if (isset(self::LIMITS[$name])) {
                    $set['maxlength'] = (string) self::LIMITS[$name];
                }
                if ($name === 'consent') {
                    if ($value !== '') {
                        $set['checked'] = 'checked';
                    }
                } elseif ($node->name === 'input' && $value !== '') {
                    $set['value'] = $value;
                }
                $edits[] = [$node->start, $node->openEnd, Html::openTag($node, $set, $remove)];
                if ($node->name === 'textarea' && $value !== '') {
                    $edits[] = [$node->openEnd, $node->innerEnd, Html::escape($value)];
                }
            }
        }

        return Html::splice($html, $edits);
    }
}
