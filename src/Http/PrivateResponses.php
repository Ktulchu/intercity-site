<?php
namespace App\Http;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;
use Symfony\Component\HttpKernel\Event\ResponseEvent;
use Symfony\Component\HttpKernel\KernelEvents;

final class PrivateResponses implements EventSubscriberInterface
{
    public static function getSubscribedEvents(): array { return [KernelEvents::RESPONSE=>'protect']; }
    public function protect(ResponseEvent $event): void
    {
        $response=$event->getResponse();$response->headers->set('Cache-Control','private, no-store');$response->headers->set('X-Content-Type-Options','nosniff');$response->headers->set('X-Frame-Options','SAMEORIGIN');
        if ($response->getStatusCode()>=400 || preg_match('~^/(?:account|user|transfer|guest|steps|profile|login|signup|auth|request-password-reset|reset-password|resend-verification-email)(?:/|$)~',$event->getRequest()->getPathInfo())) { $response->headers->set('X-Robots-Tag','noindex, nofollow'); }
    }
}
