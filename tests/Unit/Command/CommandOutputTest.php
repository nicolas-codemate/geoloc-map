<?php

declare(strict_types=1);

namespace App\Tests\Unit\Command;

use App\Command\CommandOutput;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Console\Input\ArrayInput;
use Symfony\Component\Console\Output\BufferedOutput;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;

class CommandOutputTest extends TestCase
{
    public function testErrorLineKeepsATextThatLooksLikeAConsoleTag(): void
    {
        $output = new BufferedOutput(decorated: true);

        CommandOutput::writeErrorLine(new SymfonyStyle(new ArrayInput([]), $output), 'Invalid value "<error>json</error>"');

        $this->assertSame("Invalid value \"<error>json</error>\"\n", $output->fetch());
    }

    public function testErrorBlockIsShownWhenQuietAndLeavesTheOutputQuiet(): void
    {
        $output = new BufferedOutput(OutputInterface::VERBOSITY_QUIET);
        $errorIo = new SymfonyStyle(new ArrayInput([]), $output);

        CommandOutput::writeErrorBlock($errorIo, 'No map was imported.');
        $errorIo->writeln('A line that -q hides');

        $this->assertStringContainsString('[ERROR] No map was imported.', $output->fetch());
        $this->assertSame(OutputInterface::VERBOSITY_QUIET, $output->getVerbosity());
    }
}
