<?php
declare(strict_types=1);

namespace Cms;

/**
 * Szablon = zwykły plik HTML projektanta z atrybutami data-cms*.
 * Definiuje listę pól do edycji i wstawia do nich zapisane treści.
 */
final class Template
{
    private const MARKERS = [
        'data-cms' => 'text',
        'data-cms-rich' => 'rich',
        'data-cms-href' => 'link',
        'data-cms-content' => 'meta',
        'data-cms-img' => 'image',
        'data-cms-bg' => 'bg',
        'data-cms-gallery' => 'gallery',
    ];
    public const KEY_PATTERN = '/^[a-z0-9_-]+(\.[a-z0-9_-]+)*$/';
    private const DEFAULT_LIMITS = ['text' => 200, 'multiline' => 1000, 'rich' => 10000, 'link' => 500, 'meta' => 300];
    private const IMAGE_LINK = '/\.(jpe?g|png|webp|gif|svg|avif)(\?.*)?$/i';

    private Node $root;

    public function __construct(private readonly string $source, private readonly string $publicDir)
    {
        $this->root = Html::parse($source);
    }

    public function pageTitle(): ?string
    {
        foreach ($this->root->walk() as $node) {
            if ($node->has('data-cms-page')) {
                return $node->attr('data-cms-page');
            }
        }
        return null;
    }

    /**
     * @return array<int, array{node: Node, type: string, key: string}>
     */
    private function occurrences(): array
    {
        $found = [];
        $visit = function (Node $node) use (&$visit, &$found): void {
            foreach (self::MARKERS as $attr => $type) {
                $key = $node->attr($attr);
                if ($key !== null && preg_match(self::KEY_PATTERN, $key)) {
                    $found[] = ['node' => $node, 'type' => $type, 'key' => $key];
                }
            }
            // wnętrze galerii obsługuje sama galeria
            if (!$node->has('data-cms-gallery')) {
                foreach ($node->children as $child) {
                    $visit($child);
                }
            }
        };
        foreach ($this->root->children as $child) {
            $visit($child);
        }

        return $found;
    }

    /** @return array<string, array<string, mixed>> */
    public function fields(): array
    {
        $fields = [];
        foreach ($this->occurrences() as ['node' => $node, 'type' => $type, 'key' => $key]) {
            if (!isset($fields[$key])) {
                $fields[$key] = $this->field($node, $type, $key);
            }
        }

        return $fields;
    }

    /** @return array<string, mixed> */
    private function field(Node $node, string $type, string $key): array
    {
        $field = [
            'key' => $key,
            'type' => $type,
            'label' => $node->attr('data-cms-label') ?? ucfirst(str_replace(['.', '_', '-'], [' › ', ' ', ' '], $key)),
            'section' => $this->section($node),
            'optional' => $node->has('data-cms-optional'),
        ];
        $inner = $this->inner($node);

        switch ($type) {
            case 'text':
                $field['default'] = Text::fromHtml($inner);
                $field['multiline'] = $node->name !== 'title'
                    && ($node->has('data-cms-multiline') || str_contains($field['default'], "\n"));
                $field['sync'] = $this->syncKind($node, $field['default']);
                break;
            case 'rich':
                $field['default'] = Text::markupFromHtml($inner);
                break;
            case 'link':
                $href = $node->attr('href') ?? '';
                $field['kind'] = Text::linkKind($href);
                $field['default'] = Text::linkValue($href);
                $field['href'] = $href;
                break;
            case 'meta':
                $field['default'] = Text::normalize($node->attr('content') ?? '');
                break;
            case 'image':
                $field['default'] = ['src' => $node->attr('src') ?? '', 'alt' => $node->attr('alt') ?? ''];
                $field['size'] = $this->imageSize($node, $node->attr('src'));
                $field['fit'] = $node->attr('data-cms-fit') === 'contain' ? 'contain' : 'cover';
                break;
            case 'bg':
                $src = preg_match('/url\(\s*(["\']?)(.*?)\1\s*\)/i', $node->attr('style') ?? '', $m) ? $m[2] : '';
                $field['default'] = ['src' => $src, 'alt' => ''];
                $field['size'] = $this->imageSize($node, $src);
                $field['fit'] = 'cover';
                break;
            case 'gallery':
                $field += $this->galleryField($node);
                break;
        }

        if (isset(self::DEFAULT_LIMITS[$type])) {
            $limit = (int) ($node->attr('data-cms-max') ?? 0);
            $field['max'] = $limit > 0 ? $limit : self::DEFAULT_LIMITS[!empty($field['multiline']) ? 'multiline' : $type];
        }

        return $field;
    }

    private function inner(Node $node): string
    {
        return substr($this->source, $node->openEnd, $node->innerEnd - $node->openEnd);
    }

    private function section(Node $node): string
    {
        if ($node->name === 'title' || $node->name === 'meta') {
            return 'Wyszukiwarka Google (SEO)';
        }
        for ($n = $node; $n !== null; $n = $n->parent) {
            if ($n->has('data-cms-section')) {
                return $n->attr('data-cms-section') ?: 'Pozostałe';
            }
        }

        return 'Pozostałe';
    }

    /** Link tel:/mailto:, którego treścią jest ten sam numer/e-mail – aktualizujemy oba naraz. */
    private function syncKind(Node $node, string $text): ?string
    {
        $href = $node->attr('href');
        if ($href === null || $node->has('data-cms-href')) {
            return null;
        }
        $kind = Text::linkKind($href);
        if ($kind === 'tel' && Text::isPhone($text) && str_ends_with(Text::digits($href), Text::digits($text))) {
            return 'tel';
        }
        if ($kind === 'mailto' && strcasecmp(Text::linkValue($href), $text) === 0) {
            return 'mailto';
        }

        return null;
    }

    /** @return array{0: int, 1: int}|null */
    private function imageSize(Node $node, ?string $src): ?array
    {
        $size = null;
        if (preg_match('/^\s*(\d+)\s*x\s*(\d+)\s*$/i', $node->attr('data-cms-size') ?? '', $m)) {
            $size = [(int) $m[1], (int) $m[2]];
        } elseif (ctype_digit($node->attr('width') ?? '') && ctype_digit($node->attr('height') ?? '')) {
            $size = [(int) $node->attr('width'), (int) $node->attr('height')];
        } elseif ($src !== null && $src !== '' && !str_contains($src, '://') && !str_contains($src, '..')) {
            $file = $this->publicDir . '/' . ltrim(explode('?', $src)[0], '/');
            $info = is_file($file) ? @getimagesize($file) : false;
            if ($info !== false) {
                $size = [$info[0], $info[1]];
            }
        }
        if ($size === null || $size[0] < 1 || $size[1] < 1) {
            return null;
        }
        $scale = min(1, 4000 / max($size));

        return [max(1, (int) round($size[0] * $scale)), max(1, (int) round($size[1] * $scale))];
    }

    /** @return array{img: ?Node, link: ?Node, caption: ?Node} */
    private static function itemParts(Node $item): array
    {
        $nodes = [$item, ...iterator_to_array($item->walk(), false)];
        $img = $link = $caption = null;
        foreach ($nodes as $n) {
            if ($img === null && $n->name === 'img') {
                $img = $n;
            }
            if ($caption === null && $n->has('data-cms-caption')) {
                $caption = $n;
            }
        }
        for ($n = $img?->parent; $n !== null; $n = $n->parent) {
            if ($n->name === 'a' && preg_match(self::IMAGE_LINK, $n->attr('href') ?? '')) {
                $link = $n;
                break;
            }
            if ($n === $item) {
                break;
            }
        }

        return ['img' => $img, 'link' => $link, 'caption' => $caption];
    }

    /** @return array<string, mixed> */
    private function galleryField(Node $container): array
    {
        $items = [];
        $sizes = [];
        $hasCaption = false;
        $hasFull = false;
        foreach ($container->children as $child) {
            ['img' => $img, 'link' => $link, 'caption' => $caption] = self::itemParts($child);
            if ($img === null) {
                continue;
            }
            $hasCaption = $hasCaption || $caption !== null;
            $hasFull = $hasFull || $link !== null;
            $items[] = [
                'src' => $img->attr('src') ?? '',
                'alt' => $img->attr('alt') ?? '',
                'full' => $link?->attr('href') ?? '',
                'caption' => $caption === null ? '' : Text::fromHtml($this->inner($caption)),
            ];
            $sizes[] = $this->imageSize($container, null) ?? $this->imageSize($img, $img->attr('src'));
        }

        $count = count($items);
        $limit = (int) ($container->attr('data-cms-max-items') ?? 0);
        $dynamic = $limit > 0;
        $min = $dynamic ? max(0, (int) ($container->attr('data-cms-min-items') ?? 1)) : $count;

        return [
            'default' => $items,
            'sizes' => $sizes,
            'hasCaption' => $hasCaption,
            'hasFull' => $hasFull,
            'min' => $min,
            'max' => $dynamic ? max($limit, $min) : $count,
            'fit' => $container->attr('data-cms-fit') === 'contain' ? 'contain' : 'cover',
        ];
    }

    /**
     * Aktualne zdjęcia galerii. Przy stałej liczbie zdjęć decyduje projekt.
     *
     * @param array<string, mixed> $field
     * @return array<int, array{src: string, alt: string, full: string, caption: string}>
     */
    public static function galleryItems(array $field, mixed $stored): array
    {
        if (!is_array($stored)) {
            return $field['default'];
        }
        $empty = ['src' => '', 'alt' => '', 'full' => '', 'caption' => ''];
        $items = [];
        foreach (array_values($stored) as $item) {
            if (is_array($item) && is_string($item['src'] ?? null) && $item['src'] !== '') {
                $items[] = array_map(static fn($v): string => is_string($v) ? $v : '', array_intersect_key($item, $empty) + $empty);
            }
        }
        if ($field['min'] === $field['max']) {
            $fixed = [];
            foreach ($field['default'] as $i => $default) {
                $fixed[] = $items[$i] ?? $default;
            }
            return $fixed;
        }

        return array_slice($items, 0, $field['max']);
    }

    /** @param array<string, mixed> $values zapisane treści (klucz => wartość) */
    public function render(array $values): string
    {
        $fields = $this->fields();
        $edits = [];
        $skipUntil = 0;

        foreach ($this->root->walk() as $node) {
            if ($node->start < $skipUntil || !$node->isMarked()) {
                continue;
            }
            $set = [];
            $remove = [];
            $inner = null;

            $key = $node->attr('data-cms');
            if ($key !== null && isset($fields[$key]) && is_string($values[$key] ?? null)) {
                $value = $values[$key];
                $inner = $node->name === 'title' ? Html::escape($value) : Text::toHtml($value);
                $sync = $this->syncKind($node, Text::fromHtml($this->inner($node)));
                if ($sync !== null && ($href = Text::buildHref($value, $node->attr('href') ?? '')) !== null) {
                    $set['href'] = $href;
                }
            }
            $key = $node->attr('data-cms-rich');
            if ($key !== null && is_string($values[$key] ?? null)) {
                $inner = Text::markupToHtml($values[$key]);
            }
            $key = $node->attr('data-cms-href');
            if ($key !== null && is_string($values[$key] ?? null)) {
                $href = Text::buildHref($values[$key], $node->attr('href') ?? '');
                if ($href !== null) {
                    $set['href'] = $href;
                }
            }
            $key = $node->attr('data-cms-content');
            if ($key !== null && is_string($values[$key] ?? null)) {
                $set['content'] = $values[$key];
            }
            $key = $node->attr('data-cms-img');
            if ($key !== null && is_string($values[$key]['src'] ?? null)) {
                $set['src'] = $values[$key]['src'];
                $set['alt'] = (string) ($values[$key]['alt'] ?? '');
                $remove = ['srcset', 'sizes'];
            }
            $key = $node->attr('data-cms-bg');
            if ($key !== null && is_string($values[$key]['src'] ?? null) && $values[$key]['src'] !== ($fields[$key]['default']['src'] ?? null)) {
                $set['style'] = self::backgroundStyle($node->attr('style') ?? '', $values[$key]['src']);
            }
            $key = $node->attr('data-cms-gallery');
            if ($key !== null && ($fields[$key]['type'] ?? null) === 'gallery' && is_array($values[$key] ?? null)) {
                $inner = $this->renderGallery($node, self::galleryItems($fields[$key], $values[$key]));
                $skipUntil = $node->end;
            }

            $edits[] = [$node->start, $node->openEnd, Html::openTag($node, $set, $remove)];
            if ($inner !== null && !Html::isVoid($node->name)) {
                $edits[] = [$node->openEnd, $node->innerEnd, $inner];
                $skipUntil = max($skipUntil, $node->end);
            }
        }

        return Html::splice($this->source, $edits);
    }

    private static function backgroundStyle(string $style, string $src): string
    {
        $url = "url('" . str_replace(['\\', "'", "\n", "\r"], ['%5C', '%27', '', ''], $src) . "')";
        // podmiana samego url() zachowuje np. gradient nałożony na zdjęcie
        $count = 0;
        $new = preg_replace_callback('/url\(\s*(["\']?).*?\1\s*\)/i', static fn(): string => $url, $style, 1, $count);
        if ($count > 0) {
            return (string) $new;
        }
        $style = rtrim(trim($style), ';');

        return ($style === '' ? '' : $style . '; ') . 'background-image: ' . $url;
    }

    /** @param array<int, array{src: string, alt: string, full: string, caption: string}> $items */
    private function renderGallery(Node $container, array $items): string
    {
        $prototypes = array_values(array_filter($container->children, static fn(Node $c): bool => self::itemParts($c)['img'] !== null));
        if (!$prototypes) {
            return $this->inner($container);
        }
        $lead = substr($this->source, $container->openEnd, $prototypes[0]->start - $container->openEnd);
        $trail = substr($this->source, end($prototypes)->end, $container->innerEnd - end($prototypes)->end);

        $html = [];
        foreach ($items as $i => $item) {
            $proto = $prototypes[$i % count($prototypes)];
            $fragment = substr($this->source, $proto->start, $proto->end - $proto->start);
            $root = Html::parse($fragment)->children[0];
            ['img' => $img, 'link' => $link, 'caption' => $caption] = self::itemParts($root);

            $edits = [];
            foreach ([$root, ...iterator_to_array($root->walk(), false)] as $n) {
                $set = [];
                $remove = [];
                if ($n === $img) {
                    $set = ['src' => $item['src'], 'alt' => $item['alt']];
                    $remove = ['srcset', 'sizes'];
                } elseif ($n === $link) {
                    $set = ['href' => $item['full'] !== '' ? $item['full'] : $item['src']];
                } elseif (!$n->isMarked()) {
                    continue;
                }
                $edits[] = [$n->start, $n->openEnd, Html::openTag($n, $set, $remove)];
                if ($n === $caption) {
                    $edits[] = [$n->openEnd, $n->innerEnd, Text::toHtml($item['caption'])];
                }
            }
            $html[] = Html::splice($fragment, $edits);
        }

        return $lead . implode($lead !== '' ? $lead : "\n", $html) . $trail;
    }

    /**
     * Błędy i ostrzeżenia dla twórcy strony.
     *
     * @return array<int, array{0: string, 1: string}> [poziom, komunikat]
     */
    public function problems(): array
    {
        $problems = [];
        $types = [];
        foreach ($this->root->walk() as $node) {
            foreach (self::MARKERS as $attr => $type) {
                $key = $node->attr($attr);
                if ($key === null) {
                    continue;
                }
                $where = "<{$node->name} {$attr}=\"{$key}\">";
                if (!preg_match(self::KEY_PATTERN, $key)) {
                    $problems[] = ['błąd', "$where: niedozwolony klucz (dozwolone: a-z 0-9 _ - oraz kropki)"];
                    continue;
                }
                if (isset($types[$key]) && $types[$key] !== $type) {
                    $problems[] = ['błąd', "$where: klucz użyty już dla innego typu pola"];
                }
                $types[$key] = $type;
                if (!$node->closed) {
                    $problems[] = ['błąd', "$where: brak znacznika zamykającego"];
                }
                if (in_array($type, ['text', 'rich', 'gallery'], true) && Html::isVoid($node->name)) {
                    $problems[] = ['błąd', "$where: element nie może mieć treści"];
                }
                if ($type === 'image' && $node->name !== 'img') {
                    $problems[] = ['błąd', "$where: data-cms-img tylko na <img>"];
                }
                if ($type === 'image' && $node->parent?->name === 'picture') {
                    $problems[] = ['błąd', "$where: <picture> nie jest obsługiwane"];
                }
                if ($type === 'link' && !$node->has('href')) {
                    $problems[] = ['błąd', "$where: brak atrybutu href"];
                }
                if ($type === 'meta' && !$node->has('content')) {
                    $problems[] = ['błąd', "$where: brak atrybutu content"];
                }
                if ($type === 'rich' && preg_match('/^(p|span|a|h[1-6])$/', $node->name)) {
                    $problems[] = ['błąd', "$where: data-cms-rich tylko na kontenerze (div, section, article)"];
                }
                if (in_array($type, ['text', 'rich'], true)) {
                    $allowed = $type === 'text' ? ['br'] : ['p', 'ul', 'li', 'strong', 'b', 'br', 'a'];
                    foreach ($node->walk() as $child) {
                        if ($child->isMarked() || !in_array($child->name, $allowed, true)) {
                            $problems[] = ['błąd', "$where: element <{$child->name}> wewnątrz zostanie utracony po edycji"];
                            break;
                        }
                    }
                }
                if ($type === 'gallery') {
                    foreach ($node->children as $child) {
                        if (self::itemParts($child)['img'] === null) {
                            $problems[] = ['błąd', "$where: każdy bezpośredni element galerii musi zawierać <img>"];
                            break;
                        }
                    }
                    if (!$node->children) {
                        $problems[] = ['błąd', "$where: galeria wymaga co najmniej jednego przykładowego elementu"];
                    }
                }
            }
        }
        foreach ($this->fields() as $key => $field) {
            $missing = match ($field['type']) {
                'image', 'bg' => $field['size'] === null,
                'gallery' => in_array(null, $field['sizes'], true),
                default => false,
            };
            if ($missing) {
                $problems[] = ['uwaga', "$key: nie można ustalić wymiarów zdjęcia – dodaj data-cms-size=\"SZERxWYS\""];
            }
        }

        return $problems;
    }
}
