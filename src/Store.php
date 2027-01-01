<?php
declare(strict_types=1);

namespace Cms;

/**
 * Treści w plikach JSON: zapis atomowy, blokada, historia wersji.
 */
final class Store
{
    public function __construct(private readonly string $dir, private readonly int $historyLimit = 30)
    {
    }

    private function file(string $scope): string
    {
        if (!preg_match('/^[a-z0-9][a-z0-9_-]*$/', $scope)) {
            throw new \InvalidArgumentException('Niepoprawna nazwa strony.');
        }
        return $this->dir . '/content/' . $scope . '.json';
    }

    /** @return array<string, mixed> */
    public function read(string $scope): array
    {
        return self::decode($this->file($scope));
    }

    /** @return array<string, mixed> */
    private static function decode(string $file): array
    {
        if (!is_file($file)) {
            return [];
        }
        $data = json_decode((string) file_get_contents($file), true);
        if (!is_array($data)) {
            // nie nadpisujemy uszkodzonego pliku pustą treścią
            throw new \RuntimeException('Uszkodzony plik treści: ' . basename($file));
        }
        return $data;
    }

    public function revision(string $scope): string
    {
        $file = $this->file($scope);
        return is_file($file) ? hash_file('sha256', $file) : 'new';
    }

    /**
     * @param callable(array<string, mixed>): array<string, mixed> $change
     */
    public function update(string $scope, callable $change, ?string $expectedRevision = null): void
    {
        $this->locked(function () use ($scope, $change, $expectedRevision): void {
            if ($expectedRevision !== null && !hash_equals($this->revision($scope), $expectedRevision)) {
                throw new UserError('Treść została w międzyczasie zmieniona (np. w innej karcie). Odśwież stronę i spróbuj ponownie.');
            }
            $old = $this->read($scope);
            $new = $change($old);
            if ($new === $old) {
                return;
            }
            $this->backup($scope, $old);
            self::write($this->file($scope), $new);
        });
    }

    private function backup(string $scope, array $data): void
    {
        $dir = $this->dir . '/backups/' . $scope;
        if (!is_dir($dir)) {
            mkdir($dir, 0700, true);
        }
        $id = (new \DateTimeImmutable())->format('Ymd-His-u');
        self::write("$dir/$id.json", $data);

        $all = glob("$dir/*.json") ?: [];
        sort($all);
        foreach (array_slice($all, 0, max(0, count($all) - $this->historyLimit)) as $old) {
            unlink($old);
        }
    }

    /** @return array<string, \DateTimeImmutable> od najnowszej */
    public function history(string $scope): array
    {
        $this->file($scope);
        $out = [];
        foreach (glob($this->dir . '/backups/' . $scope . '/*.json') ?: [] as $file) {
            $id = basename($file, '.json');
            $date = \DateTimeImmutable::createFromFormat('Ymd-His-u', $id);
            if ($date !== false) {
                $out[$id] = $date;
            }
        }
        krsort($out);
        return $out;
    }

    public function restore(string $scope, string $id): void
    {
        if (!preg_match('/^\d{8}-\d{6}-\d{6}$/', $id)) {
            throw new UserError('Nie ma takiej wersji.');
        }
        $file = $this->dir . '/backups/' . $scope . '/' . $id . '.json';
        $this->update($scope, static function () use ($file): array {
            if (!is_file($file)) {
                throw new UserError('Nie ma takiej wersji.');
            }
            return self::decode($file);
        });
    }

    /** Usuwa przesłane zdjęcia, których nie używa ani treść, ani historia. */
    public function collectGarbage(string $uploadsDir, int $minAgeSeconds = 3600): void
    {
        $this->locked(function () use ($uploadsDir, $minAgeSeconds): void {
            $used = [];
            $files = array_merge(glob($this->dir . '/content/*.json') ?: [], glob($this->dir . '/backups/*/*.json') ?: []);
            foreach ($files as $file) {
                preg_match_all('/[a-f0-9]{32}\.(?:webp|jpg|png)/', (string) file_get_contents($file), $m);
                $used += array_flip($m[0]);
            }
            foreach (glob($uploadsDir . '/*') ?: [] as $upload) {
                $name = basename($upload);
                if (preg_match('/^[a-f0-9]{32}\.(webp|jpg|png)$/', $name) && !isset($used[$name]) && filemtime($upload) <= time() - $minAgeSeconds) {
                    unlink($upload);
                }
            }
        });
    }

    private function locked(callable $fn): void
    {
        $lock = fopen($this->dir . '/content.lock', 'c');
        if ($lock === false || !flock($lock, LOCK_EX)) {
            throw new \RuntimeException('Nie można zablokować magazynu treści.');
        }
        try {
            $fn();
        } finally {
            flock($lock, LOCK_UN);
            fclose($lock);
        }
    }

    public static function write(string $file, array $data): void
    {
        $json = json_encode($data, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
        $tmp = $file . '.' . bin2hex(random_bytes(6)) . '.tmp';
        if (file_put_contents($tmp, $json) === false || !rename($tmp, $file)) {
            @unlink($tmp);
            throw new \RuntimeException('Nie można zapisać pliku: ' . basename($file));
        }
    }
}
