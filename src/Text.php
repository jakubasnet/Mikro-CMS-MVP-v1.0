<?php
declare(strict_types=1);

namespace Cms;

/**
 * Czyszczenie tekstu, walidacja linków i proste formatowanie (bez HTML od użytkownika).
 */
final class Text
{
    public static function normalize(string $s): string
    {
        if (preg_match('//u', $s) !== 1) {
            return '';
        }
        $s = str_replace(["\r\n", "\r"], "\n", $s);
        $s = preg_replace('/[\x00-\x08\x0B-\x1F\x7F]/', '', $s) ?? '';

        return trim($s);
    }

    public static function length(string $s): int
    {
        return (int) iconv_strlen($s, 'UTF-8');
    }

    /** Tekst z wnętrza elementu: <br> staje się nową linią. */
    public static function fromHtml(string $html): string
    {
        $s = preg_replace('/<!--.*?-->/s', '', $html) ?? '';
        $s = preg_replace('/[ \t\r\n\f]+/', ' ', $s) ?? '';
        $s = preg_replace('/ ?<br\b[^>]*> ?/i', "\n", $s) ?? '';

        return self::normalize(Html::decode(strip_tags($s)));
    }

    public static function toHtml(string $text): string
    {
        return str_replace("\n", '<br>', Html::escape($text));
    }

    /** HTML bloku z projektu -> zapis prosty (akapity, "- " listy, **pogrubienie**, [tekst](adres)). */
    public static function markupFromHtml(string $html): string
    {
        $s = preg_replace('/<!--.*?-->/s', '', $html) ?? '';
        $s = preg_replace('/[ \t\r\n\f]+/', ' ', $s) ?? '';
        $s = preg_replace_callback(
            '#<a\b[^>]*?\bhref\s*=\s*(["\'])(.*?)\1[^>]*>(.*?)</a>#i',
            static fn(array $m): string => '[' . strip_tags($m[3]) . '](' . $m[2] . ')',
            $s
        ) ?? '';
        $s = preg_replace('#<(strong|b)\b[^>]*>(.*?)</\1>#i', '**$2**', $s) ?? '';
        $s = preg_replace('#<br\b[^>]*>#i', "\n", $s) ?? '';
        $s = preg_replace('#<li\b[^>]*>#i', "\n- ", $s) ?? '';
        $s = preg_replace('#</?(p|ul|ol|div)\b[^>]*>#i', "\n\n", $s) ?? '';
        $s = Html::decode(strip_tags($s));
        $s = preg_replace('/^ +| +$/m', '', $s) ?? '';
        $s = preg_replace('/\n{3,}/', "\n\n", $s) ?? '';
        $s = preg_replace('/^(- .*)\n\n(?=- )/m', "$1\n", $s) ?? '';

        return self::normalize($s);
    }

    public static function markupToHtml(string $markup): string
    {
        $out = [];
        foreach (preg_split('/\n\s*\n/', self::normalize($markup)) ?: [] as $block) {
            $paragraph = [];
            $list = [];
            $flushParagraph = static function () use (&$paragraph, &$out): void {
                if ($paragraph) {
                    $out[] = '<p>' . implode('<br>', $paragraph) . '</p>';
                    $paragraph = [];
                }
            };
            $flushList = static function () use (&$list, &$out): void {
                if ($list) {
                    $out[] = '<ul><li>' . implode('</li><li>', $list) . '</li></ul>';
                    $list = [];
                }
            };
            foreach (explode("\n", $block) as $line) {
                $line = trim($line);
                if ($line === '') {
                    continue;
                }
                if (preg_match('/^[-*] +(.*)$/', $line, $m)) {
                    $flushParagraph();
                    $list[] = self::inline($m[1]);
                } else {
                    $flushList();
                    $paragraph[] = self::inline($line);
                }
            }
            $flushParagraph();
            $flushList();
        }

        return implode("\n", $out);
    }

    private static function inline(string $line): string
    {
        $parts = preg_split('/(\[[^\[\]]+\]\([^()\s]+\))/', $line, -1, PREG_SPLIT_DELIM_CAPTURE) ?: [];
        $html = '';
        $links = [];
        foreach ($parts as $i => $part) {
            if ($i % 2 === 1 && preg_match('/^\[([^\[\]]+)\]\(([^()\s]+)\)$/', $part, $m) && ($url = self::safeUrl($m[2])) !== null) {
                // znacznik zastępczy, aby ** z adresu nie trafiło do pogrubienia (\0 usuwa normalize)
                $token = "\0" . count($links) . "\0";
                $links[$token] = '<a href="' . Html::escape($url) . '">' . self::bold(Html::escape($m[1])) . '</a>';
                $html .= $token;
            } else {
                $html .= Html::escape($part);
            }
        }

        return strtr(self::bold($html), $links);
    }

    private static function bold(string $html): string
    {
        return preg_replace('/\*\*(?=\S)(.+?)(?<=\S)\*\*/', '<strong>$1</strong>', $html) ?? $html;
    }

    /** Zwraca bezpieczny adres (http, https, mailto, tel lub względny) albo null. */
    public static function safeUrl(string $url): ?string
    {
        $url = trim($url);
        if ($url === '' || strlen($url) > 2000 || preg_match('/[\x00-\x20\x7F\\\\]/', $url)) {
            return null;
        }
        if (preg_match('/^www\./i', $url)) {
            $url = 'https://' . $url;
        }
        if (preg_match('/^[a-z][a-z0-9+.\-]*:/i', $url) && !preg_match('/^(https?:\/\/|mailto:|tel:)/i', $url)) {
            return null;
        }

        return $url;
    }

    public static function isPhone(string $s): bool
    {
        return preg_match('/^\+?[\d \-()\x{00A0}]{3,25}$/u', $s) === 1 && strlen(self::digits($s)) >= 3;
    }

    public static function isEmail(string $s): bool
    {
        return filter_var($s, FILTER_VALIDATE_EMAIL, FILTER_FLAG_EMAIL_UNICODE) !== false;
    }

    public static function digits(string $s): string
    {
        return preg_replace('/\D/', '', $s) ?? '';
    }

    /** "tel", "mailto" albo "url" – na podstawie adresu z projektu. */
    public static function linkKind(string $href): string
    {
        if (stripos($href, 'tel:') === 0) {
            return 'tel';
        }

        return stripos($href, 'mailto:') === 0 ? 'mailto' : 'url';
    }

    /** Wartość pokazywana w panelu dla adresu z projektu. */
    public static function linkValue(string $href): string
    {
        return match (self::linkKind($href)) {
            'tel' => rawurldecode(substr($href, 4)),
            'mailto' => rawurldecode(explode('?', substr($href, 7))[0]),
            default => $href,
        };
    }

    /** Buduje href z wartości wpisanej przez użytkownika; null gdy niepoprawna. */
    public static function buildHref(string $value, string $originalHref): ?string
    {
        switch (self::linkKind($originalHref)) {
            case 'tel':
                if (!self::isPhone($value)) {
                    return null;
                }
                $digits = self::digits($value);
                if (str_starts_with($value, '+')) {
                    return 'tel:+' . $digits;
                }
                // 9-cyfrowy numer krajowy dziedziczy +48 z projektu
                if (strlen($digits) === 9 && str_starts_with($originalHref, 'tel:+48')) {
                    return 'tel:+48' . $digits;
                }
                return 'tel:' . $digits;
            case 'mailto':
                if (!self::isEmail($value)) {
                    return null;
                }
                $query = strstr($originalHref, '?');
                return 'mailto:' . $value . ($query === false ? '' : $query);
            default:
                return self::safeUrl($value);
        }
    }
}
