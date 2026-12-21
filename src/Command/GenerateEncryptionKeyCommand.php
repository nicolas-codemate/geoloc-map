<?php

declare(strict_types=1);

namespace App\Command;

use App\Service\GeolocEncryptionKeyGenerator;
use App\Service\GeolocEncryptionKeySource;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Output\ConsoleOutputInterface;
use Symfony\Component\Console\Output\OutputInterface;

/**
 * Prints only the key on stdout, so that it can be piped; the advice goes to stderr.
 */
#[AsCommand(name: 'app:encryption:generate-key', description: 'Prints a new key for GEOLOC_ENCRYPTION_KEY')]
final readonly class GenerateEncryptionKeyCommand
{
    public function __construct(
        private GeolocEncryptionKeyGenerator $geolocEncryptionKeyGenerator,
    ) {
    }

    public function __invoke(OutputInterface $output): int
    {
        $encodedEncryptionKey = $this->geolocEncryptionKeyGenerator->generateEncodedKey();

        $output->writeln($encodedEncryptionKey);

        if ($output instanceof ConsoleOutputInterface) {
            $output->getErrorOutput()->writeln(sprintf(
                'Set this key in GEOLOC_ENCRYPTION_KEY, or in database mode write it to <GEOLOC_DATA_DIR>/%s, readable by its owner only (chmod 600). Keep a copy outside the backups of the data directory: without the key, the stored API keys cannot be read, and a backup stored with its key is not protected.',
                GeolocEncryptionKeySource::KEY_FILE_NAME,
            ), OutputInterface::OUTPUT_RAW);
        }

        return Command::SUCCESS;
    }
}
