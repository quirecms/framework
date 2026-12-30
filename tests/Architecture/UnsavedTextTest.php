<?php

declare(strict_types=1);

namespace Quire\Tests\Architecture;

use PHPUnit\Framework\TestCase;
use Symfony\Component\Finder\Finder;

/**
 * The admin asks before typed text is lost, in every form (see unsaved.js). A form that opts out, or whose text is
 * never kept, is listed here, so that it's a decision and not a copied attribute.
 */
final class UnsavedTextTest extends TestCase
{
    /** Why it's left alone */
    private const array OFF = [
        'admin/templates/_preferences.html.twig' => 'saves at each choice',
        'admin/templates/confirm.html.twig' => 'a password, asked for on the way',
        'admin/templates/content/edit.html.twig' => 'the editor saves by itself',
        'admin/templates/content/list.html.twig' => 'a selection, with no text',
        'admin/templates/users/form.html.twig' => 'the button that shows the admin as them',
        'media/templates/admin/library.html.twig' => 'an upload, and texts that save on leaving',
    ];

    private const array IS_PRIVATE = ['admin/templates/personal_data/new.html.twig'];

    public function testTheFormsLeftAloneAreTheseOnly(): void
    {
        self::assertSame(array_keys(self::OFF), $this->templatesWith('data-unsaved="off"'));
        self::assertSame(self::IS_PRIVATE, $this->templatesWith('data-unsaved="private"'));
    }

    /**
     * Text goes into rows by position, so a form of rows says which version it was made on.
     */
    public function testAFormOfRowsHasAVersion(): void
    {
        $rows = $this->templatesWith('data-unsaved="rows"');

        self::assertNotSame([], $rows);
        self::assertSame([], array_diff($rows, $this->templatesWith('data-unsaved-version')));
    }

    /**
     * @return list<string>
     */
    private function templatesWith(string $attribute): array
    {
        $root = \dirname(__DIR__, 2).'/packages/';
        $found = [];

        foreach (new Finder()->files()->in($root.'*/templates')->name('*.twig')->contains($attribute) as $file) {
            $found[] = substr($file->getPathname(), \strlen($root));
        }

        sort($found);

        return $found;
    }
}
