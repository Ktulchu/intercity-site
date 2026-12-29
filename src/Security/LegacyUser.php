<?php
namespace App\Security;
use Symfony\Component\Security\Core\User\PasswordAuthenticatedUserInterface;
use Symfony\Component\Security\Core\User\UserInterface;
final class LegacyUser implements UserInterface, PasswordAuthenticatedUserInterface
{
    public function __construct(public readonly int $id, public readonly string $username, private readonly string $passwordHash, public readonly string $name, public readonly int $status, private readonly int $legacyRole) {}
    public function getUserIdentifier(): string { return $this->username; }
    public function getPassword(): string { return $this->passwordHash; }
    public function getRoles(): array { return ['ROLE_USER']; }
    public function eraseCredentials(): void {}
}
