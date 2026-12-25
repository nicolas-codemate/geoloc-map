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
     * @param list<string> $detailLines what explains the error, e.g. the objects that cannot be decrypted
     */
    public static function writeErrorBlock(SymfonyStyle $io, string $message, array $detailLines = [], ?string $detailTitle = null): void
    {
        $errorIo = $io->getErrorStyle();
        $verbosity = $errorIo->getVerbosity();
        if ($errorIo->isQuiet()) {
            $errorIo->setVerbosity(OutputInterface::VERBOSITY_NORMAL);
        }

        if (null !== $detailTitle) {
            $errorIo->section($detailTitle);
        }

        if ([] !== $detailLines) {
            self::writeListing($errorIo, $detailLines);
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
