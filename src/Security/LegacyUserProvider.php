<?php
namespace App\Security;
use Doctrine\DBAL\Connection;
use Symfony\Component\Security\Core\Exception\UserNotFoundException;
use Symfony\Component\Security\Core\User\UserInterface;
use Symfony\Component\Security\Core\User\UserProviderInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
final class LegacyUserProvider implements UserProviderInterface
{
    public function __construct(private readonly Connection $connection, #[Autowire('%env(int:BOOKING_GUEST_USER_ID)%')] private readonly int $guestId) {}
    public function loadUserByIdentifier(string $identifier): UserInterface
    {
        $rows = $this->connection->fetchAllAssociative('SELECT id,username,password_hash,name,status,role,email,phone,price_type FROM `user` WHERE (username=:identifier OR email=:identifier) AND role IN (9,10) AND status=10 AND id<>:guest LIMIT 2', ['identifier' => trim($identifier), 'guest' => $this->guestId]);
        if (count($rows) !== 1) { throw new UserNotFoundException('Пользователь не найден.'); }
        $row = $rows[0];
        return new LegacyUser((int)$row['id'], (string)$row['username'], (string)$row['password_hash'], (string)($row['name'] ?: $row['username']), (int)$row['status'], (int)$row['role'], (string)$row['email'], (string)$row['phone'], (int)$row['price_type']);
    }
    public function refreshUser(UserInterface $user): UserInterface
    {
        if (!$user instanceof LegacyUser) { throw new \Symfony\Component\Security\Core\Exception\UnsupportedUserException(); }
        return $this->loadUserByIdentifier($user->getUserIdentifier());
    }
    public function supportsClass(string $class): bool { return is_a($class, LegacyUser::class, true); }
}
