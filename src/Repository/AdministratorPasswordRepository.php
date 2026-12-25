<?php

declare(strict_types=1);

namespace App\Repository;

use App\Entity\AdministratorPassword;
use App\Exception\UnreadableDatabaseException;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\DBAL\Exception as DatabaseException;
use Doctrine\DBAL\Exception\TableNotFoundException;
use Doctrine\ORM\AbstractQuery;
use Doctrine\Persistence\ManagerRegistry;
use SensitiveParameter;

/**
 * @extends ServiceEntityRepository<AdministratorPassword>
 */
class AdministratorPasswordRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, AdministratorPassword::class);
    }

    /**
     * Runs before the migrations at container start: a missing base file or table means no stored hash.
     * The file is checked first because pdo_sqlite creates a missing base file on connect.
     */
    public function findStoredPasswordHash(): ?string
    {
        $connection = $this->getEntityManager()->getConnection();
        $databaseFilePath = $connection->getParams()['path'] ?? null;
        if (null === $databaseFilePath || !is_file($databaseFilePath)) {
            return null;
        }

        try {
            /** @var array{passwordHash: string}|null $passwordRow */
            $passwordRow = $this->createQueryBuilder('administratorPassword')
                ->select('administratorPassword.passwordHash')
                ->where('administratorPassword.id = :id')
                ->setParameter('id', AdministratorPassword::SINGLE_ROW_ID)
                ->getQuery()
                ->getOneOrNullResult(AbstractQuery::HYDRATE_ARRAY);
        } catch (TableNotFoundException) {
            return null;
        } catch (DatabaseException) {
            throw UnreadableDatabaseException::cannotBeQueried($databaseFilePath);
        }

        return $passwordRow['passwordHash'] ?? null;
    }

    /**
     * Never replaces a stored hash: the insert fails on the primary key when a row exists.
     *
     * @throws DatabaseException
     */
    public function insertPasswordHash(#[SensitiveParameter] string $passwordHash): void
    {
        $this->getEntityManager()->getConnection()->insert(AdministratorPassword::TABLE_NAME, [
            'id' => AdministratorPassword::SINGLE_ROW_ID,
            'password_hash' => $passwordHash,
        ]);
    }
}
