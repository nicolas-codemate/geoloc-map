<?php

declare(strict_types=1);

namespace App\Entity;

use App\Repository\AdministratorPasswordRepository;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;

/**
 * One row at most. No foreign key and outside the configuration tables: no import, restore, export or backup touches it.
 */
#[ORM\Entity(repositoryClass: AdministratorPasswordRepository::class)]
#[ORM\Table(name: self::TABLE_NAME)]
class AdministratorPassword
{
    public const string TABLE_NAME = 'administrator_password';

    public const int SINGLE_ROW_ID = 1;

    #[ORM\Id]
    #[ORM\Column]
    private int $id = self::SINGLE_ROW_ID;

    #[ORM\Column(type: Types::TEXT)]
    private string $passwordHash;

    public function __construct(string $passwordHash)
    {
        $this->passwordHash = $passwordHash;
    }
}
