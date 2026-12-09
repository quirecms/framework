<?php

declare(strict_types=1);

namespace Quire\Content\Internal;

use Quire\Content\Content;
use Quire\Content\ContentRenderer;
use Quire\Content\Permalink\Permalinks;
use Quire\Content\Type\ContentTypeDefinition;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;

/**
 * A listing's Atom feed (RFC 4287): its newest items, with title, address, dates and summary, and their
 * text when the site sets "quire.feeds.full_text".
 *
 * Addresses are the site's configured one, never the request's (the feed is cached publicly); without
 * one they're relative, which Atom resolves against the feed's own address. Text comes without its
 * shortcodes: what they show depends on who's looking (a form, a file for those who may edit), and a
 * feed is read elsewhere, by anyone.
 *
 * @internal
 */
final readonly class AtomFeed
{
    public const string FULL_TEXT_SETTING = 'quire.feeds.full_text';

    /** How many items a feed has: the newest */
    public const int SIZE = 20;

    public const string CONTENT_TYPE = 'application/atom+xml; charset=utf-8';

    public function __construct(
        private Permalinks $permalinks,
        private ContentRenderer $renderer,
    ) {
    }

    /**
     * @param list<Content> $items     Newest first, as the listing orders them
     * @param string|null   $site      The configured address, e.g. "https://example.com"; null for none
     * @param string        $siteTitle Whom the feed is by
     */
    public function render(ContentTypeDefinition $type, array $items, ?string $site, string $siteTitle, string $locale, bool $fullText, \DateTimeImmutable $now): string
    {
        $listing = (string) $this->permalinks->listingPath($type->id);
        $self = rtrim($listing, '/').'/feed.atom';
        $absolute = static fn (string $path): string => ($site ?? '').$path;

        $xml = new \XMLWriter();
        $xml->openMemory();
        $xml->setIndent(true);
        $xml->startDocument('1.0', 'UTF-8');
        $xml->startElementNs(null, 'feed', 'http://www.w3.org/2005/Atom');
        $xml->writeAttribute('xml:lang', $locale);
        // An Atom ID is an absolute IRI: the listing's address, or the type's name under the site's.
        $xml->writeElement('id', null === $site ? 'urn:quire:listing:'.$type->id : $absolute($listing));
        $xml->writeElement('title', $siteTitle.': '.$type->pluralLabel);
        $xml->writeElement('updated', $this->date($items[0]->updatedAt ?? $now));
        $this->link($xml, 'self', $absolute($self), 'application/atom+xml');
        $this->link($xml, 'alternate', $absolute($listing), 'text/html');
        $xml->startElement('author');
        $xml->writeElement('name', $siteTitle);
        $xml->endElement();

        foreach ($items as $item) {
            $url = $absolute($this->permalinks->url($item, UrlGeneratorInterface::ABSOLUTE_PATH));
            $xml->startElement('entry');
            $xml->writeElement('id', 'urn:uuid:'.$item->id);
            $xml->writeElement('title', $item->title);
            $this->link($xml, 'alternate', $url, 'text/html');
            $xml->writeElement('published', $this->date($item->publishedAt ?? $item->createdAt));
            $xml->writeElement('updated', $this->date($item->updatedAt));
            $summary = $this->renderer->excerpt($item);

            if ('' !== $summary) {
                $xml->writeElement('summary', $summary);
            }

            if ($fullText) {
                $xml->startElement('content');
                $xml->writeAttribute('type', 'html');
                $xml->text($this->renderer->bodyWithoutShortcodes($item));
                $xml->endElement();
            }

            $xml->endElement();
        }

        $xml->endElement();
        $xml->endDocument();

        return $xml->outputMemory();
    }

    private function link(\XMLWriter $xml, string $rel, string $href, string $type): void
    {
        $xml->startElement('link');
        $xml->writeAttribute('rel', $rel);
        $xml->writeAttribute('type', $type);
        $xml->writeAttribute('href', $href);
        $xml->endElement();
    }

    private function date(\DateTimeImmutable $date): string
    {
        return $date->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d\TH:i:s\Z');
    }
}
