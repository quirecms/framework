<?php

declare(strict_types=1);

namespace Quire\Admin\Tests;

use PHPUnit\Framework\TestCase;
use Quire\Admin\Intent\Words;

final class WordsTest extends TestCase
{
    public function testWhatTheWordsName(): void
    {
        self::assertSame(Words::SAME, Words::score('hide my site from google', 'How do I hide my site from Google?'));
        self::assertSame(Words::IN_THEM, Words::score('Time zone', 'time zone of berlin'));
        self::assertSame(Words::STARTS, Words::score('Time zone', 'tim'));
        self::assertSame(0, Words::score('Site title', 'hide my site from google'), 'Not every word of the name.');
        self::assertSame(0, Words::score('Site title', 'the'), 'Fillers name nothing.');
        self::assertSame(0, Words::score('', 'title'));
        self::assertSame(Words::SAME, Words::best(['Look', 'themes'], 'themes'));
        self::assertSame(['zeitzone'], Words::of('Wo ist die Zeitzone?'), 'German too.');
    }
}
