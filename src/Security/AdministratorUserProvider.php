<?php

declare(strict_types=1);

namespace App\Security;

use Symfony\Component\Security\Core\Exception\UnsupportedUserException;
use Symfony\Component\Security\Core\Exception\UserNotFoundException;
use Symfony\Component\Security\Core\User\InMemoryUser;
use Symfony\Component\Security\Core\User\UserInterface;
use Symfony\Component\Security\Core\User\UserProviderInterface;

/**
 * The only user is "admin". Its hash is read at each call, so a hash stored while the workers run is used without a restart.
 *
 * @implements UserProviderInterface<InMemoryUser>
 */
final readonly class AdministratorUserProvider implements UserProviderInterface
{
    private const string ADMINISTRATOR_IDENTIFIER = 'admin';

    private const string ADMINISTRATOR_ROLE = 'ROLE_ADMIN';

    public function __construct(
        private AdministratorPasswordHash $administratorPasswordHash,
    ) {
    }

    public function loadUserByIdentifier(string $identifier): InMemoryUser
    {
        if (self::ADMINISTRATOR_IDENTIFIER !== $identifier) {
            throw new UserNotFoundException();
        }

        $recognizedHash = $this->administratorPasswordHash->findRecognizedHash();
        if (null === $recognizedHash) {
            throw new UserNotFoundException();
        }

        return new InMemoryUser(self::ADMINISTRATOR_IDENTIFIER, $recognizedHash, [self::ADMINISTRATOR_ROLE]);
    }

    public function refreshUser(UserInterface $user): InMemoryUser
    {
        if (!$user instanceof InMemoryUser) {
            throw new UnsupportedUserException(sprintf('Instances of "%s" are not supported.', get_debug_type($user)));
        }

        return $this->loadUserByIdentifier($user->getUserIdentifier());
    }

    public function supportsClass(string $class): bool
    {
        return InMemoryUser::class === $class;
    }
}
