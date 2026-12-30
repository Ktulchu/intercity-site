<?php
namespace App\Security;
use Symfony\Component\Security\Core\User\PasswordAuthenticatedUserInterface;
use Symfony\Component\Security\Core\User\UserInterface;
final class LegacyUser implements UserInterface, PasswordAuthenticatedUserInterface
{
    public function __construct(public readonly int $id, public readonly string $username, private readonly string $passwordHash, public readonly string $name, public readonly int $status, public readonly int $legacyRole, public readonly string $email = '', public readonly string $phone = '', public readonly int $priceType = 2) {}
    public function getUserIdentifier(): string { return $this->username; }
    public function getPassword(): string { return $this->passwordHash; }
    public function getRoles(): array { return ['ROLE_USER', $this->legacyRole === 10 ? 'ROLE_PARTNER' : 'ROLE_CUSTOMER']; }
    public function eraseCredentials(): void {}
}
