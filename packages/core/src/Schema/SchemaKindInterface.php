<?php

declare(strict_types=1);

namespace Quire\Schema;

use Quire\Extend\ExtenderInterface;

/**
 * A kind of document made in the admin, e.g. content types (core's "content-type") or an extension's forms.
 * Registered with {@see \Quire\Extend\SchemaKinds}, it says what its documents may hold, checks the parts
 * that are its own, and turns a document into the extenders code would use, so the build checks it as code.
 *
 * Core checks what every document shares first: the format, its ID and name (unique per kind), and its
 * fields' IDs, names, types, labels, help, "required", options, former names and "retired". A document of a
 * kind no enabled extension registers is left out of the build and reported, never a site that doesn't start.
 *
 * Implementations run while the site is built, before services exist: they take no constructor arguments
 * and keep no state.
 *
 * @experimental until the form builder has shipped once
 */
interface SchemaKindInterface
{
    /**
     * The kind's name as documents give it, e.g. "content-type".
     */
    public function name(): string;

    /**
     * Keys a document of this kind may have besides "quire-schema", "kind", "id", "name" and "fields".
     *
     * @return list<string>
     */
    public function documentKeys(): array;

    /**
     * Keys a field may have besides those every field may have.
     *
     * @return list<string>
     */
    public function fieldKeys(): array;

    /**
     * The field types its documents may use, by name, e.g. "string".
     *
     * @return list<string>
     */
    public function fieldTypes(): array;

    /**
     * Names a field can't have, e.g. a content item's own properties.
     *
     * @return list<string>
     */
    public function reservedNames(): array;

    /**
     * What's wrong with the document's own parts (its keys and its fields' keys of this kind), as untrusted
     * input: an empty list when it may be built.
     *
     * @param array<string, mixed> $document
     * @param string               $where    How messages name the document, e.g. '"event"'
     *
     * @return list<string>
     */
    public function problems(array $document, string $where): array;

    /**
     * The extenders a checked document is built with. Retired fields are left out: their values are kept,
     * unbuilt, until they're purged or the field is back.
     *
     * @param array<string, mixed> $document
     *
     * @return list<ExtenderInterface>
     */
    public function extenders(array $document): array;
}
