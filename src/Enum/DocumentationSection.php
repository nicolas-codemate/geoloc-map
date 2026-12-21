<?php

declare(strict_types=1);

namespace App\Enum;

enum DocumentationSection
{
    case EncryptionKey;
    case PasswordHashDollarSign;
    case CopiesOutsideTheServer;
    case BackupByEmail;
    case DatabaseModeStartup;
    case DataDirectory;
    case NotConfiguredYet;

    private const string OPERATIONS_GUIDE = 'docs/operations.md';

    private const string INSTALLATION_GUIDE = 'docs/installation.md';

    public function guidePath(): string
    {
        return match ($this) {
            self::EncryptionKey, self::CopiesOutsideTheServer, self::BackupByEmail => self::OPERATIONS_GUIDE,
            self::PasswordHashDollarSign, self::DatabaseModeStartup, self::DataDirectory, self::NotConfiguredYet => self::INSTALLATION_GUIDE,
        };
    }

    public function sectionTitle(): string
    {
        return match ($this) {
            self::EncryptionKey => 'Encryption key',
            self::PasswordHashDollarSign => 'The "$" in the hash',
            self::CopiesOutsideTheServer => 'Copies outside the server',
            self::BackupByEmail => 'By e-mail',
            self::DatabaseModeStartup => 'Startup in `database` mode',
            self::DataDirectory => 'Data directory',
            self::NotConfiguredYet => 'Not configured yet',
        };
    }

    public function pointer(): string
    {
        return sprintf('%s, section "%s"', $this->guidePath(), $this->sectionTitle());
    }
}
