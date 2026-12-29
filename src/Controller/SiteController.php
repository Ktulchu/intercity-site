<?php
namespace App\Controller;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Authentication\AuthenticationUtils;
use Twig\Environment;
final class SiteController
{
    #[Route('/', name: 'site_home', methods: ['GET'])]
    public function home(Environment $twig): Response { return new Response($twig->render('site/home.html.twig')); }
    #[Route('/login', name: 'site_login', methods: ['GET', 'POST'])]
    public function login(Environment $twig, AuthenticationUtils $auth, Security $security): Response
    {
        if ($security->getUser()) { return new RedirectResponse('/account'); }
        return new Response($twig->render('site/login.html.twig', ['last_username' => $auth->getLastUsername(), 'error' => $auth->getLastAuthenticationError()]));
    }
    #[Route('/account', name: 'account', methods: ['GET'])]
    public function account(Environment $twig): Response
    {
        $response = new Response($twig->render('site/account.html.twig'));
        $response->headers->set('Cache-Control', 'private, no-store');
        return $response;
    }
    #[Route('/logout', name: 'site_logout', methods: ['POST'])]
    public function logout(): void { throw new \LogicException('Intercepted by Symfony security firewall.'); }
}
