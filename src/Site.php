<?php
declare(strict_types=1);

namespace Cms;

/**
 * Konfiguracja, katalogi i lista podstron.
 */
final class Site
{
    /** Zakres treści wspólnych dla wszystkich podstron (klucze "global.*"). */
    public const GLOBAL = 'global';

    public readonly string $templates;
    public readonly string $public;
    public readonly string $storage;
    public readonly string $uploads;

    /** @param array<string, mixed> $config */
    public function __construct(public readonly array $config, string $root)
    {
        $this->templates = $root . '/templates';
        $this->public = $root . '/public';
        $this->storage = $root . '/storage';
        $this->uploads = $root . '/public/uploads';
        foreach (['content', 'backups', 'sessions', 'logs'] as $dir) {
            if (!is_dir("{$this->storage}/$dir")) {
                @mkdir("{$this->storage}/$dir", 0700, true);
            }
        }
    }

    public static function load(string $root): self
    {
        $defaults = [
            'site_name' => 'Moja strona',
            'require_https' => true,
            'timezone' => 'Europe/Warsaw',
            'max_upload_mb' => 10,
            'history_limit' => 30,
            'idle_timeout' => 7200,
            'session_lifetime' => 28800,
            'public_csp' => "object-src 'none'; base-uri 'self'; frame-ancestors 'self'",
            'contact_recipient' => '',
            'messages_retention_days' => 90,
        ];
        $file = $root . '/config.php';
        $config = (is_file($file) ? require $file : []) + $defaults;
        date_default_timezone_set($config['timezone']);

        return new self($config, $root);
    }

    public function store(): Store
    {
        return new Store($this->storage, (int) $this->config['history_limit']);
    }

    public function auth(): Auth
    {
        return new Auth($this->storage, (int) $this->config['idle_timeout'], (int) $this->config['session_lifetime']);
    }

    public function images(): Images
    {
        return new Images($this->uploads, (int) $this->config['max_upload_mb'] * 1024 * 1024);
    }

    public function mailer(): Mailer
    {
        return new Mailer($this->storage . '/mail.php');
    }

    public function messages(): Messages
    {
        return new Messages($this->storage . '/messages', (int) $this->config['messages_retention_days']);
    }

    public function source(string $slug): ?string
    {
        return in_array($slug, $this->pages(), true) ? (string) file_get_contents("{$this->templates}/$slug.html") : null;
    }

    /** Czy podstrona (albo którakolwiek, gdy brak nazwy) ma formularz kontaktowy. */
    public function hasForm(?string $slug = null): bool
    {
        foreach ($slug === null ? $this->pages() : [$slug] as $page) {
            if (ContactForm::exists($this->source($page) ?? '')) {
                return true;
            }
        }
        return false;
    }

    /** @return string[] nazwy podstron, "index" pierwsza */
    public function pages(): array
    {
        $pages = [];
        foreach (glob($this->templates . '/*.html') ?: [] as $file) {
            $slug = basename($file, '.html');
            if (preg_match('/^[a-z0-9][a-z0-9_-]*$/', $slug) && $slug !== self::GLOBAL) {
                $pages[] = $slug;
            }
        }
        usort($pages, static fn(string $a, string $b): int => [$a !== 'index', $a] <=> [$b !== 'index', $b]);

        return $pages;
    }

    public function template(string $slug): ?Template
    {
        $source = $this->source($slug);

        return $source === null ? null : new Template($source, $this->public);
    }

    /** @return array<string, array<string, mixed>> pola danej strony albo pola wspólne */
    public function fields(string $scope): array
    {
        $global = $scope === self::GLOBAL;
        $fields = [];
        foreach ($global ? $this->pages() : [$scope] as $slug) {
            foreach ($this->template($slug)?->fields() ?? [] as $key => $field) {
                if (str_starts_with((string) $key, self::GLOBAL . '.') === $global) {
                    $fields[$key] ??= $field;
                }
            }
        }

        return $fields;
    }

    /** @param array{success: bool, errors: string[], values: array<string, string>}|null $form */
    public function render(string $slug, ?array $form = null): ?string
    {
        $template = $this->template($slug);
        if ($template === null) {
            return null;
        }
        $store = $this->store();
        $isGlobal = static fn($key): bool => str_starts_with((string) $key, self::GLOBAL . '.');
        $values = array_filter($store->read($slug), static fn($key): bool => !$isGlobal($key), ARRAY_FILTER_USE_KEY)
            + array_filter($store->read(self::GLOBAL), $isGlobal, ARRAY_FILTER_USE_KEY);

        return (new ContactForm($this))->decorate($template->render($values), $slug, $form ?? ['success' => false, 'errors' => [], 'values' => []]);
    }
}
