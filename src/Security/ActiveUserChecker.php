<?php
namespace App\Security;
use Symfony\Component\Security\Core\Exception\CustomUserMessageAccountStatusException;
use Symfony\Component\Security\Core\User\UserCheckerInterface;
use Symfony\Component\Security\Core\User\UserInterface;
final class ActiveUserChecker implements UserCheckerInterface
{
    public function checkPreAuth(UserInterface $user): void
    {
        if ($user instanceof LegacyUser && $user->status !== 10) { throw new CustomUserMessageAccountStatusException('Учетная запись неактивна.'); }
    }
    public function checkPostAuth(UserInterface $user): void {}
}
