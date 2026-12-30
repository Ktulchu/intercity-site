<?php
namespace App\Controller;
use App\Http\PageResponder;
use App\Repository\PublicCatalog;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Authentication\AuthenticationUtils;

final class SiteController extends AbstractController
{
    #[Route('/', name: 'site_home', methods: ['GET'])]
    #[Route('/home', name: 'site_home_legacy', methods: ['GET'])]
    public function home(PageResponder $pages, PublicCatalog $catalog): Response
    {
        return $pages->render('site/home.html.twig', ['content' => $catalog->home()]);
    }
    #[Route('/individual-transfer', name: 'site_individual', methods: ['GET'])]
    public function individual(PageResponder $pages): Response
    {
        if ($this->getUser()) { return $this->redirectToRoute('booking_new'); }
        return $pages->render('site/individual.html.twig');
    }
    #[Route('/login', name: 'site_login', methods: ['GET', 'POST'])]
    #[Route('/user/login', name: 'site_login_legacy', methods: ['GET', 'POST'])]
    #[Route('/auth/login', name: 'site_login_auth', methods: ['GET'])]
    public function login(PageResponder $pages, AuthenticationUtils $auth): Response
    {
        if ($this->getUser()) { return $this->redirectToRoute('site_home'); }
        return $pages->render('site/login.html.twig', ['last_username' => $auth->getLastUsername(), 'error' => $auth->getLastAuthenticationError()]);
    }
    #[Route('/logout', name: 'site_logout', methods: ['POST'])]
    public function logout(): void { throw new \LogicException('Intercepted by security.'); }
}
