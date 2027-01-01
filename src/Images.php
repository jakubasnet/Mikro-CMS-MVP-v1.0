<?php
declare(strict_types=1);

namespace Cms;

/**
 * Przyjmowanie zdjęć. Każdy plik jest dekodowany i zapisywany od nowa (bez EXIF
 * i ukrytej zawartości), pod losową nazwą i w wymiarach wymaganych przez projekt.
 */
final class Images
{
    private const TYPES = [IMAGETYPE_JPEG => 'jpg', IMAGETYPE_PNG => 'png', IMAGETYPE_WEBP => 'webp'];
    private const MAX_PIXELS = 30_000_000;

    public function __construct(private readonly string $uploadsDir, private readonly int $maxBytes)
    {
    }

    /** Sprawdza wpis z $_FILES i zwraca ścieżkę pliku tymczasowego. */
    public function fromUpload(array $file): string
    {
        $error = $file['error'] ?? UPLOAD_ERR_NO_FILE;
        if ($error === UPLOAD_ERR_INI_SIZE || $error === UPLOAD_ERR_FORM_SIZE) {
            throw new UserError('Plik jest za duży.');
        }
        if ($error === UPLOAD_ERR_NO_FILE) {
            throw new UserError('Nie wybrano pliku ze zdjęciem.');
        }
        if ($error !== UPLOAD_ERR_OK || !is_string($file['tmp_name'] ?? null) || !is_uploaded_file($file['tmp_name'])) {
            throw new UserError('Nie udało się przesłać pliku. Spróbuj ponownie.');
        }
        return $file['tmp_name'];
    }

    /**
     * @param array{0: int, 1: int}|null $size  dokładny wymiar wyniku; null = zmieść w ramce $box
     * @return array{src: string, small: bool}
     */
    public function process(string $path, ?array $size, string $fit = 'cover', string $focus = 'center', int $box = 1920): array
    {
        if (!extension_loaded('gd')) {
            throw new UserError('Serwer nie ma rozszerzenia GD – skontaktuj się z administratorem strony.');
        }
        if (filesize($path) > $this->maxBytes) {
            throw new UserError('Plik jest za duży (maksymalnie ' . intdiv($this->maxBytes, 1024 * 1024) . ' MB).');
        }
        $info = @getimagesize($path);
        if ($info === false || !isset(self::TYPES[$info[2]])) {
            throw new UserError('Dozwolone są tylko zdjęcia JPG, PNG lub WebP.');
        }
        [$sw, $sh, $type] = $info;
        if ($sw * $sh > self::MAX_PIXELS) {
            throw new UserError('Zdjęcie ma zbyt dużą rozdzielczość (maksymalnie 30 megapikseli).');
        }
        self::ensureMemory($sw * $sh * 10 + 64 * 1024 * 1024);

        $source = match ($type) {
            IMAGETYPE_JPEG => @imagecreatefromjpeg($path),
            IMAGETYPE_PNG => @imagecreatefrompng($path),
            default => @imagecreatefromwebp($path),
        };
        if ($source === false) {
            throw new UserError('Nie można odczytać zdjęcia (plik uszkodzony lub animowany).');
        }
        if ($type === IMAGETYPE_JPEG) {
            $source = self::applyOrientation($source, $path);
            $sw = imagesx($source);
            $sh = imagesy($source);
        }

        $sx = $sy = $dx = $dy = 0;
        $cw = $sw;
        $ch = $sh;
        $small = false;
        if ($size === null) {
            $scale = min(1, $box / max($sw, $sh));
            $w = $dw = max(1, (int) round($sw * $scale));
            $h = $dh = max(1, (int) round($sh * $scale));
        } elseif ($fit === 'contain') {
            [$w, $h] = $size;
            $scale = min($w / $sw, $h / $sh);
            $dw = max(1, (int) round($sw * $scale));
            $dh = max(1, (int) round($sh * $scale));
            $dx = intdiv($w - $dw, 2);
            $dy = intdiv($h - $dh, 2);
            $small = $scale > 1.5;
        } else {
            [$w, $h] = $size;
            $dw = $w;
            $dh = $h;
            $scale = max($w / $sw, $h / $sh);
            $cw = max(1, min($sw, (int) round($w / $scale)));
            $ch = max(1, min($sh, (int) round($h / $scale)));
            $sx = match ($focus) {
                'left' => 0,
                'right' => $sw - $cw,
                default => intdiv($sw - $cw, 2),
            };
            $sy = match ($focus) {
                'top' => 0,
                'bottom' => $sh - $ch,
                default => intdiv($sh - $ch, 2),
            };
            $small = $scale > 1.5;
        }

        $target = imagecreatetruecolor($w, $h);
        imagealphablending($target, false);
        imagefill($target, 0, 0, imagecolorallocatealpha($target, 255, 255, 255, 127));
        imagecopyresampled($target, $source, $dx, $dy, $sx, $sy, $dw, $dh, $cw, $ch);
        imagesavealpha($target, true);

        $name = bin2hex(random_bytes(16));
        if (function_exists('imagewebp')) {
            $name .= '.webp';
            $ok = imagewebp($target, "{$this->uploadsDir}/$name", 82);
        } elseif ($type === IMAGETYPE_JPEG && $fit !== 'contain') {
            $name .= '.jpg';
            $ok = imagejpeg($target, "{$this->uploadsDir}/$name", 85);
        } else {
            $name .= '.png';
            $ok = imagepng($target, "{$this->uploadsDir}/$name", 8);
        }
        if (!$ok) {
            throw new \RuntimeException('Nie można zapisać zdjęcia w katalogu uploads.');
        }

        return ['src' => 'uploads/' . $name, 'small' => $small];
    }

    /** Zdjęcia z telefonów bywają zapisane "bokiem" z informacją o obrocie w EXIF. */
    private static function applyOrientation(\GdImage $image, string $path): \GdImage
    {
        if (!function_exists('exif_read_data')) {
            return $image;
        }
        $orientation = (int) (@exif_read_data($path)['Orientation'] ?? 1);
        if (in_array($orientation, [2, 5, 7], true)) {
            imageflip($image, IMG_FLIP_HORIZONTAL);
        } elseif ($orientation === 4) {
            imageflip($image, IMG_FLIP_VERTICAL);
        }
        $angle = match ($orientation) {
            3 => 180,
            5, 8 => 90,
            6, 7 => -90,
            default => 0,
        };

        return $angle === 0 ? $image : (imagerotate($image, $angle, 0) ?: $image);
    }

    private static function ensureMemory(int $bytes): void
    {
        $limit = ini_parse_quantity((string) ini_get('memory_limit'));
        $needed = memory_get_usage() + $bytes;
        if ($limit > 0 && $limit < $needed && ini_set('memory_limit', (string) $needed) === false) {
            throw new UserError('Zdjęcie jest zbyt duże dla tego serwera. Zmniejsz je i spróbuj ponownie.');
        }
    }
}
