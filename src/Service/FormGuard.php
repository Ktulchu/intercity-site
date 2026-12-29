<?php
namespace App\Service;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\Exception\BadRequestHttpException;
use Symfony\Component\HttpKernel\Exception\TooManyRequestsHttpException;
use Symfony\Component\RateLimiter\RateLimiterFactory;
use Symfony\Component\Security\Csrf\CsrfToken;
use Symfony\Component\Security\Csrf\CsrfTokenManagerInterface;

final class FormGuard
{
    public function __construct(private readonly CsrfTokenManagerInterface $csrf, #[Autowire(service: 'limiter.public_forms')] private readonly RateLimiterFactory $limiter) {}
    public function check(Request $request, string $scope): void
    {
        if (!$this->csrf->isTokenValid(new CsrfToken($scope, (string) $request->request->get('_token'))) || $request->request->get('website', '') !== '') { throw new BadRequestHttpException('Форма устарела. Обновите страницу.'); }
        if (!$this->limiter->create($scope . ':' . $request->getClientIp())->consume()->isAccepted()) { throw new TooManyRequestsHttpException(900, 'Слишком много попыток. Попробуйте позже.'); }
    }
}
