<?php

declare(strict_types=1);

namespace Quire\Head;

/**
 * The tags of a page's <head> that `{{ quire_head() }}` prints: meta tags, links and structured data.
 *
 * Every tag has a key, so a page never has two of the same: setting a key again replaces the tag where
 * it was, and null removes it. Head contributors (see {@see \Quire\Extend\Head}) fill it in order of
 * priority, so a later one can change what an earlier one set:
 *
 *     $head->meta('description', 'Hand-made greeting cards');   // key "meta:description"
 *     $head->metaList('citation_author', ['Ada Lovelace', 'Grace Hopper']); // keys "meta:citation_author#0", "#1"
 *     $head->property('og:image', 'https://example.com/card.png'); // key "property:og:image"
 *     $head->link('canonical', 'https://example.com/cards');      // key "link:canonical"
 *     $head->link('alternate', 'https://example.com/de/karten', ['hreflang' => 'de'], key: 'alternate:de');
 *     $head->jsonLd('website', ['@context' => 'https://schema.org', '@type' => 'WebSite', ...]);
 *
 * The page's <title> isn't here: the layout's `title` block prints it.
 *
 * @api
 */
final class Head
{
    /** @var array<string, array{element: 'meta'|'link', attributes: array<string, string>}|array{element: 'json-ld', data: array<mixed>}> */
    private array $tags = [];

    /**
     * `<meta name="…" content="…">`, key "meta:<name>". Null or "" removes it. It replaces a list
     * of that name ({@see metaList()}), where the list was.
     */
    public function meta(string $name, ?string $content): self
    {
        return $this->metaTags($name, null === $content ? [] : [$content], single: true);
    }

    /**
     * One `<meta name="…" content="…">` per value, in order, for the names a page has several of
     * (Highwire Press's "citation_author", one per author), keys "meta:<name>#0", "meta:<name>#1", …
     * It replaces every earlier tag of that name, single or listed, where the first of them was; no
     * values, or only empty ones, remove them. `remove('meta:<name>')` removes them all.
     *
     * @param list<string> $values
     */
    public function metaList(string $name, array $values): self
    {
        return $this->metaTags($name, $values, single: false);
    }

    /**
     * @param list<string> $values
     */
    private function metaTags(string $name, array $values, bool $single): self
    {
        $key = 'meta:'.$name;
        $tags = [];
        foreach (array_values(array_filter($values, static fn (string $value): bool => '' !== $value)) as $n => $value) {
            $tags[$single ? $key : $key.'#'.$n] = ['element' => 'meta', 'attributes' => ['name' => $name, 'content' => $value]];
        }

        return $this->replace($key, $tags);
    }

    /**
     * `<meta property="…" content="…">`, as Open Graph writes its tags (e.g. "og:title"), key
     * "property:<property>". Null or "" removes it.
     */
    public function property(string $property, ?string $content): self
    {
        return $this->set('property:'.$property, null === $content || '' === $content ? null : ['element' => 'meta', 'attributes' => ['property' => $property, 'content' => $content]]);
    }

    /**
     * `<link rel="…" href="…">`, key "link:<rel>", or "link:<key>" for a rel a page has several of
     * (e.g. one "alternate" per language). Null removes it.
     *
     * @param array<string, string> $attributes More attributes, e.g. ['hreflang' => 'de']
     */
    public function link(string $rel, ?string $href, array $attributes = [], ?string $key = null): self
    {
        return $this->set('link:'.($key ?? $rel), null === $href ? null : ['element' => 'link', 'attributes' => ['rel' => $rel, 'href' => $href, ...$attributes]]);
    }

    /**
     * Structured data (JSON-LD), printed as its own `<script type="application/ld+json">`, key
     * "json-ld:<key>". Null removes it.
     *
     * @param array<mixed>|null $data E.g. a schema.org object with "@context" and "@type"
     */
    public function jsonLd(string $key, ?array $data): self
    {
        return $this->set('json-ld:'.$key, null === $data ? null : ['element' => 'json-ld', 'data' => $data]);
    }

    /**
     * Removes a tag by its key, e.g. "meta:robots".
     */
    public function remove(string $key): self
    {
        return str_starts_with($key, 'meta:') && !str_contains($key, '#') ? $this->replace($key, []) : $this->set($key, null);
    }

    /**
     * Whether the page has the tag: for "meta:<name>", one tag of that name or a list of them.
     */
    public function has(string $key): bool
    {
        if (isset($this->tags[$key])) {
            return true;
        }

        return str_starts_with($key, 'meta:') && !str_contains($key, '#')
            && array_any(array_keys($this->tags), static fn (string $existing): bool => 1 === preg_match('/^'.preg_quote($key, '/').'#\d+$/', $existing));
    }

    /**
     * The tag's attributes (for meta and link tags) or data (for structured data), or null. A list's
     * items are read by their own keys ("meta:<name>#0", …, see keys()).
     *
     * @return array<mixed>|null
     */
    public function get(string $key): ?array
    {
        $tag = $this->tags[$key] ?? null;

        return match (true) {
            null === $tag => null,
            'json-ld' === $tag['element'] => $tag['data'],
            default => $tag['attributes'],
        };
    }

    /**
     * The keys of the tags, in the order they're printed.
     *
     * @return list<string>
     */
    public function keys(): array
    {
        return array_keys($this->tags);
    }

    /**
     * The tags as HTML, one per line, with every value escaped.
     */
    public function toHtml(): string
    {
        $lines = [];

        foreach ($this->tags as $tag) {
            if ('json-ld' === $tag['element']) {
                // Escaped so the data can't close the script element.
                $lines[] = '<script type="application/ld+json">'.json_encode($tag['data'], \JSON_HEX_TAG | \JSON_HEX_AMP | \JSON_UNESCAPED_SLASHES | \JSON_UNESCAPED_UNICODE | \JSON_THROW_ON_ERROR).'</script>';

                continue;
            }

            $attributes = '';

            foreach ($tag['attributes'] as $name => $value) {
                $attributes .= \sprintf(' %s="%s"', htmlspecialchars($name), htmlspecialchars($value));
            }

            $lines[] = \sprintf('<%s%s>', $tag['element'], $attributes);
        }

        return [] === $lines ? '' : implode("\n", $lines)."\n";
    }

    /**
     * Replaces the tag at $key and its list ("$key#0", …) with $tags, where the first of them was, or
     * at the end.
     *
     * @param array<string, array{element: 'meta', attributes: array<string, string>}> $tags
     */
    private function replace(string $key, array $tags): self
    {
        $replaced = [];
        $placed = false;
        foreach ($this->tags as $existing => $tag) {
            if ($existing === $key || 1 === preg_match('/^'.preg_quote($key, '/').'#\d+$/', $existing)) {
                if (!$placed) {
                    $replaced += $tags;
                    $placed = true;
                }

                continue;
            }
            $replaced[$existing] = $tag;
        }
        $this->tags = $placed ? $replaced : [...$replaced, ...$tags];

        return $this;
    }

    /**
     * @param array{element: 'meta'|'link', attributes: array<string, string>}|array{element: 'json-ld', data: array<mixed>}|null $tag
     */
    private function set(string $key, ?array $tag): self
    {
        if (null === $tag) {
            unset($this->tags[$key]);
        } else {
            $this->tags[$key] = $tag;
        }

        return $this;
    }
}
