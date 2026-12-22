<?php

declare(strict_types=1);

namespace App\Tests\Support;

trait ConsoleTextTrait
{
    /**
     * The blocks of the console style wrap long lines, which would split a sentence, and start each line of a note with "!".
     */
    private function flattenText(string $text): string
    {
        $textWithoutNoteLineStarts = (string) preg_replace('/^ ! /m', '', $text);

        return (string) preg_replace('/\s+/', ' ', $textWithoutNoteLineStarts);
    }
}
