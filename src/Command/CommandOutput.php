<?php

declare(strict_types=1);

namespace App\Command;

use Symfony\Component\Console\Formatter\OutputFormatter;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;

final class CommandOutput
{
    /**
     * One raw line, the same as in the documentation, so that a search in the container logs finds it. It is written with a quiet SHELL_VERBOSITY too.
     */
    public static function writeErrorLine(SymfonyStyle $io, string $message): void
    {
        $io->getErrorStyle()->writeln($message, OutputInterface::OUTPUT_RAW | OutputInterface::VERBOSITY_QUIET);
    }

    /**
     * Shown with -q too, which hides every output but the errors.
     *
     * @param SymfonyStyle $errorIo the error style of the command, so that the block follows the lines already written on it
     */
    public static function writeErrorBlock(SymfonyStyle $errorIo, string $message): void
    {
        $verbosity = $errorIo->getVerbosity();
        if ($errorIo->isQuiet()) {
            $errorIo->setVerbosity(OutputInterface::VERBOSITY_NORMAL);
        }

        $errorIo->error($message);
        $errorIo->setVerbosity($verbosity);
    }

    /**
     * SymfonyStyle::listing() does not escape its lines: a name or a value holding "<" would be read as a tag.
     *
     * @param list<string> $lines
     */
    public static function writeListing(SymfonyStyle $io, array $lines): void
    {
        $io->listing(array_map(OutputFormatter::escape(...), $lines));
    }
}
