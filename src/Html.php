<?php
declare(strict_types=1);

namespace Cms;

/**
 * Element odnaleziony w źródle HTML wraz z pozycjami (w bajtach).
 */
final class Node
{
    /** @var Node[] */
    public array $children = [];
    /** @var array<string, array{raw: string, value: string}> */
    public array $attrs = [];
    public int $openEnd = 0;
    public int $innerEnd = 0;
    public int $end = 0;
    public bool $closed = false;
    public bool $selfClosing = false;

    public function __construct(
        public readonly string $name,
        public readonly string $tag,
        public readonly int $start,
        public readonly ?Node $parent,
    ) {
    }

    public function attr(string $name): ?string
    {
        return isset($this->attrs[$name]) ? $this->attrs[$name]['value'] : null;
    }

    public function has(string $name): bool
    {
        return isset($this->attrs[$name]);
    }

    public function isMarked(): bool
    {
        foreach ($this->attrs as $name => $_) {
            if (Html::isCmsAttr($name)) {
                return true;
            }
        }
        return false;
    }

    /** @return \Generator<Node> */
    public function walk(): \Generator
    {
        foreach ($this->children as $child) {
            yield $child;
            foreach ($child->walk() as $descendant) {
                yield $descendant;
            }
        }
    }
}

/**
 * Minimalny skaner HTML. Nie przepisuje dokumentu – zwraca tylko pozycje elementów,
 * dzięki czemu wszystko poza edytowanymi miejscami zostaje bajt w bajt jak w projekcie.
 */
final class Html
{
    private const VOID = ['area', 'base', 'br', 'col', 'embed', 'hr', 'img', 'input', 'link', 'meta', 'source', 'track', 'wbr'];
    private const RAW_TEXT = ['script', 'style', 'textarea', 'title'];

    public static function isCmsAttr(string $name): bool
    {
        return $name === 'data-cms' || str_starts_with($name, 'data-cms-');
    }

    public static function isVoid(string $name): bool
    {
        return in_array($name, self::VOID, true);
    }

    public static function parse(string $src): Node
    {
        $root = new Node('#root', '', 0, null);
        $stack = [$root];
        $len = strlen($src);
        $pos = 0;

        while ($pos < $len && ($pos = strpos($src, '<', $pos)) !== false) {
            if (substr($src, $pos, 4) === '<!--') {
                $e = strpos($src, '-->', $pos + 4);
                $pos = $e === false ? $len : $e + 3;
                continue;
            }
            $next = $src[$pos + 1] ?? '';
            if ($next === '!' || $next === '?') {
                $e = strpos($src, '>', $pos);
                $pos = $e === false ? $len : $e + 1;
                continue;
            }
            if ($next === '/' && preg_match('#\G</([a-zA-Z][^\s/>]*+)[^>]*+>#', $src, $m, 0, $pos)) {
                $name = strtolower($m[1]);
                $after = $pos + strlen($m[0]);
                for ($i = count($stack) - 1; $i > 0; $i--) {
                    if ($stack[$i]->name === $name) {
                        break;
                    }
                }
                if ($i > 0) {
                    while (count($stack) > $i + 1) {
                        $n = array_pop($stack);
                        $n->innerEnd = $n->end = $pos;
                    }
                    $n = array_pop($stack);
                    $n->innerEnd = $pos;
                    $n->end = $after;
                    $n->closed = true;
                }
                $pos = $after;
                continue;
            }
            $open = '#\G<([a-zA-Z][^\s/>]*+)((?:\s++|/(?!>)|[^\s"\'<>/=]++(?:\s*+=\s*+(?:"[^"]*+"|\'[^\']*+\'|[^\s>]++))?+)*+)(/?)>#';
            if (!preg_match($open, $src, $m, 0, $pos)) {
                $pos++;
                continue;
            }

            $name = strtolower($m[1]);
            $top = $stack[count($stack) - 1];
            if (($name === 'li' || $name === 'p') && $top->name === $name) {
                $top->innerEnd = $top->end = $pos;
                array_pop($stack);
            }
            $parent = $stack[count($stack) - 1];
            $node = new Node($name, $m[1], $pos, $parent);
            $node->selfClosing = $m[3] === '/';
            preg_match_all('#([^\s"\'<>/=]++)(?:\s*+=\s*+(?:"([^"]*+)"|\'([^\']*+)\'|([^\s>]++)))?+#', $m[2], $attrs, PREG_SET_ORDER);
            foreach ($attrs as $a) {
                $key = strtolower($a[1]);
                $node->attrs[$key] ??= [
                    'raw' => $a[0],
                    'value' => self::decode(($a[2] ?? '') . ($a[3] ?? '') . ($a[4] ?? '')),
                ];
            }
            $parent->children[] = $node;
            $node->openEnd = $pos + strlen($m[0]);
            $pos = $node->openEnd;

            if ($node->selfClosing || self::isVoid($name)) {
                $node->innerEnd = $node->end = $node->openEnd;
                $node->closed = true;
            } elseif (in_array($name, self::RAW_TEXT, true)) {
                if (preg_match('#</' . $name . '(?=[\s/>])[^>]*+>#i', $src, $c, PREG_OFFSET_CAPTURE, $pos)) {
                    $node->innerEnd = $c[0][1];
                    $node->end = $c[0][1] + strlen($c[0][0]);
                    $node->closed = true;
                } else {
                    $node->innerEnd = $node->end = $len;
                }
                $pos = $node->end;
            } else {
                $stack[] = $node;
            }
        }

        while (count($stack) > 1) {
            $n = array_pop($stack);
            $n->innerEnd = $n->end = $len;
        }
        $root->innerEnd = $root->end = $len;

        return $root;
    }

    public static function escape(string $s): string
    {
        return htmlspecialchars($s, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    }

    public static function decode(string $s): string
    {
        return html_entity_decode($s, ENT_QUOTES | ENT_HTML5, 'UTF-8');
    }

    /**
     * Buduje znacznik otwierający: zmienia wskazane atrybuty, usuwa data-cms*.
     * Atrybuty data-cms-form* zostają dla ContactForm, który usuwa je przez $remove.
     *
     * @param array<string, string> $set
     * @param string[] $remove
     */
    public static function openTag(Node $node, array $set = [], array $remove = []): string
    {
        $out = '<' . $node->tag;
        foreach ($node->attrs as $name => $attr) {
            if ((self::isCmsAttr($name) && !str_starts_with($name, 'data-cms-form')) || in_array($name, $remove, true)) {
                continue;
            }
            $out .= ' ' . (array_key_exists($name, $set) ? $name . '="' . self::escape($set[$name]) . '"' : $attr['raw']);
        }
        foreach (array_diff_key($set, $node->attrs) as $name => $value) {
            $out .= ' ' . $name . '="' . self::escape($value) . '"';
        }

        return $out . ($node->selfClosing ? ' />' : '>');
    }

    /**
     * @param array<int, array{0: int, 1: int, 2: string}> $edits nienakładające się [od, do, treść]
     */
    public static function splice(string $src, array $edits): string
    {
        usort($edits, static fn(array $a, array $b): int => [$b[0], $b[1]] <=> [$a[0], $a[1]]);
        foreach ($edits as [$from, $to, $text]) {
            $src = substr_replace($src, $text, $from, $to - $from);
        }

        return $src;
    }
}
