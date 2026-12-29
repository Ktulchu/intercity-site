<?php
namespace App\Security;
use Doctrine\DBAL\Connection;
use Symfony\Component\Security\Core\Exception\UserNotFoundException;
use Symfony\Component\Security\Core\User\UserInterface;
use Symfony\Component\Security\Core\User\UserProviderInterface;
final class LegacyUserProvider implements UserProviderInterface
{
    public function __construct(private readonly Connection $connection) {}
    public function loadUserByIdentifier(string $identifier): UserInterface
    {
        $row = $this->connection->fetchAssociative('SELECT id, username, password_hash, name, status, role FROM `user` WHERE username = :username AND role = :role LIMIT 1', ['username' => $identifier, 'role' => 9]);
        if (!$row) { throw new UserNotFoundException('Пользователь не найден.'); }
        return new LegacyUser((int)$row['id'], (string)$row['username'], (string)$row['password_hash'], (string)($row['name'] ?: $row['username']), (int)$row['status'], (int)$row['role']);
    }
    public function refreshUser(UserInterface $user): UserInterface
    {
        if (!$user instanceof LegacyUser) { throw new \Symfony\Component\Security\Core\Exception\UnsupportedUserException(); }
        return $this->loadUserByIdentifier($user->getUserIdentifier());
    }
    public function supportsClass(string $class): bool { return is_a($class, LegacyUser::class, true); }
}
