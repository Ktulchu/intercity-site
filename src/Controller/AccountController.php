<?php
namespace App\Controller;
use App\Http\PageResponder;
use App\Repository\BookingRepository;
use App\Security\LegacyUser;
use App\Service\AccountIdentity;
use App\Service\FormGuard;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

final class AccountController extends AbstractController
{
    public function __construct(private readonly PageResponder $pages) {}
    private function user(): LegacyUser { $user=$this->getUser();if (!$user instanceof LegacyUser) { throw $this->createAccessDeniedException(); } return $user; }
    #[Route('/account', name: 'account', methods: ['GET'])]
    #[Route('/user', name: 'account_user', methods: ['GET'])]
    #[Route('/user/orders', name: 'account_orders', methods: ['GET'])]
    #[Route('/user/close', name: 'account_closed', methods: ['GET'])]
    #[Route('/user/booking', name: 'account_unpaid', methods: ['GET'])]
    public function orders(Request $request, BookingRepository $bookings): Response
    {
        $state=match($request->attributes->get('_route')) {'account_closed'=>'closed','account_unpaid'=>'unpaid',default=>'all'};
        return $this->pages->render('account/orders.html.twig',$bookings->listFor($this->user(),max(1,$request->query->getInt('page',1)),$state,trim((string)$request->query->get('q','')))+['state'=>$state,'query'=>(string)$request->query->get('q','')]);
    }
    #[Route('/user/payment', name: 'account_statement', methods: ['GET'])]
    public function statement(Request $request,BookingRepository $bookings): Response { return $this->pages->render('account/statement.html.twig',$bookings->statement($this->user(),max(1,$request->query->getInt('page',1)))); }
    #[Route('/profile', name: 'profile', methods: ['GET','POST'])]
    #[Route('/user/profile', name: 'profile_legacy', methods: ['GET','POST'])]
    public function profile(Request $request,AccountIdentity $accounts,FormGuard $guard): Response
    {
        $user=$this->user();$errors=[];$profile=$accounts->profile($user);$data=$profile['user']+['company_name'=>$profile['company']['name']??'']+$profile['company'];
        if ($request->isMethod('POST')) {
            $guard->check($request,'profile');$data=$request->request->all('profile');
            try { $accounts->updateProfile($user,$data);$this->addFlash('success','Профиль сохранён.');return $this->redirectToRoute('profile'); }
            catch (\DomainException $e) { $errors[]=$e->getMessage(); }
        }
        return $this->pages->render('account/profile.html.twig',['data'=>$data,'errors'=>$errors],$errors?422:200);
    }
    #[Route('/signup', name: 'signup', methods: ['GET','POST'])]
    #[Route('/user/signup', name: 'signup_legacy', methods: ['GET','POST'])]
    public function signup(Request $request,AccountIdentity $accounts,FormGuard $guard): Response
    {
        $errors=[];$data=$request->request->all('signup');
        if ($request->isMethod('POST')) {
            $guard->check($request,'signup');
            try { $sent=$accounts->register($data);$this->addFlash('success',$sent?'Учётная запись создана. Подтвердите email по ссылке в письме. Активацию выполняет оператор.':'Учётная запись создана, но письмо пока не доставлено. Воспользуйтесь повторной отправкой.');return $this->redirectToRoute('verification_resend'); }
            catch (\DomainException $e) { $errors[]=$e->getMessage(); }
        }
        unset($data['password'],$data['password_repeat']);
        return $this->pages->render('account/signup.html.twig',['data'=>$data,'errors'=>$errors],$errors?422:200);
    }
    #[Route('/user/verify-email', name: 'verification', methods: ['GET'])]
    public function verify(Request $request,AccountIdentity $accounts): Response
    {
        try { $accounts->verify((string)$request->query->get('token',''));$this->addFlash('success','Email подтверждён. Учётную запись партнёра активирует оператор.'); }
        catch (\DomainException $e) { $this->addFlash('danger',$e->getMessage()); }
        return $this->redirectToRoute('site_login');
    }
    #[Route('/user/resend-verification-email', name: 'verification_resend', methods: ['GET','POST'])]
    #[Route('/site/resend-verification-email', name: 'verification_resend_legacy', methods: ['GET','POST'])]
    #[Route('/user/password-reset', name: 'password_request', methods: ['GET','POST'])]
    #[Route('/request-password-reset', name: 'password_request_legacy', methods: ['GET','POST'])]
    #[Route('/auth/password-reset', name: 'password_request_auth', methods: ['GET','POST'])]
    public function requestEmail(Request $request,AccountIdentity $accounts,FormGuard $guard): Response
    {
        $verification=str_contains((string)$request->attributes->get('_route'),'verification');
        if ($request->isMethod('POST')) {
            $guard->check($request,'request_email');$email=(string)$request->request->get('email','');
            if ($verification) { $accounts->resend($email); } else { $accounts->requestReset($email); }
            $this->addFlash('success','Если для этого адреса доступно действие, письмо с инструкциями будет отправлено.');
            return $this->redirectToRoute($verification?'verification_resend':'password_request');
        }
        return $this->pages->render('account/email.html.twig',['verification'=>$verification]);
    }
    #[Route('/user/reset-password', name: 'password_reset', methods: ['GET','POST'])]
    #[Route('/auth/reset-password', name: 'password_reset_auth', methods: ['GET','POST'])]
    public function reset(Request $request,AccountIdentity $accounts,FormGuard $guard): Response
    {
        $errors=[];$token=(string)$request->query->get('token','');
        if ($request->isMethod('POST')) {
            $guard->check($request,'password_reset');
            try { $accounts->reset($token,(string)$request->request->get('password',''),(string)$request->request->get('password_repeat',''));$this->addFlash('success','Пароль изменён.');return $this->redirectToRoute('site_login'); }
            catch (\DomainException $e) { $errors[]=$e->getMessage(); }
        }
        return $this->pages->render('account/reset.html.twig',['errors'=>$errors],$errors?422:200);
    }
}
