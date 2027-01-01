<?php
declare(strict_types=1);

namespace Cms;

/**
 * Kopie wiadomości z formularza. Zawierają dane osobowe, więc znikają po okresie przechowywania.
 */
final class Messages
{
    private const ID = '/^\d{8}-\d{6}-[a-f0-9]{8}$/';

    public function __construct(private readonly string $dir, private readonly int $retentionDays = 90)
    {
    }

    private function file(string $id): string
    {
        return $this->dir . '/' . $id . '.json';
    }

    /** @param array<string, mixed> $data */
    public function add(array $data): string
    {
        if (!is_dir($this->dir)) {
            mkdir($this->dir, 0700, true);
        }
        $id = date('Ymd-His') . '-' . bin2hex(random_bytes(4));
        Store::write($this->file($id), $data + ['time' => time(), 'sent' => false]);

        return $id;
    }

    public function markSent(string $id): void
    {
        $data = $this->all()[$id] ?? null;
        if ($data !== null) {
            Store::write($this->file($id), ['sent' => true] + $data);
        }
    }

    /** @return array<string, array<string, mixed>> od najnowszej */
    public function all(): array
    {
        $this->purge();
        $out = [];
        foreach (glob($this->dir . '/*.json') ?: [] as $file) {
            $id = basename($file, '.json');
            $data = json_decode((string) file_get_contents($file), true);
            if (preg_match(self::ID, $id) && is_array($data)) {
                $out[$id] = $data;
            }
        }
        krsort($out);

        return $out;
    }

    public function delete(string $id): bool
    {
        return preg_match(self::ID, $id) === 1 && is_file($this->file($id)) && unlink($this->file($id));
    }

    public function purge(): void
    {
        $limit = time() - max(1, $this->retentionDays) * 86400;
        foreach (glob($this->dir . '/*.json') ?: [] as $file) {
            // data z nazwy pliku: kopiowanie na inny serwer zmienia czas modyfikacji
            $date = \DateTimeImmutable::createFromFormat('Ymd-His', substr(basename($file), 0, 15));
            if ($date !== false && $date->getTimestamp() < $limit) {
                @unlink($file);
            }
        }
    }
}
