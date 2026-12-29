<?php
namespace App\Service;
use Psr\Log\LoggerInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\Mailer\MailerInterface;
use Symfony\Component\Mime\Email;
use Symfony\Component\Mailer\Exception\TransportExceptionInterface;

final class SiteMailer
{
    public function __construct(private readonly MailerInterface $mailer, private readonly LoggerInterface $logger, #[Autowire('%env(MAIL_FROM)%')] private readonly string $from, private readonly MailRetryQueue $queue) {}
    public function send(string $to, string $subject, string $text, ?string $replyTo = null): bool
    {
        if (!filter_var($to, FILTER_VALIDATE_EMAIL)) { return false; }
        $email = (new Email())->from($this->from)->to($to)->subject($subject)->text($text);
        if ($replyTo && filter_var($replyTo, FILTER_VALIDATE_EMAIL)) { $email->replyTo($replyTo); }
        try { $this->mailer->send($email); return true; }
        catch (TransportExceptionInterface) {
            try { $this->queue->enqueue($email, str_contains($subject, 'Код доступа') ? 600 : (str_contains($subject, 'Восстановление') ? 3600 : 86400)); }
            catch (\RuntimeException) { $this->logger->critical('Public site mail retry storage unavailable.'); }
            $this->logger->error('Public site email delivery deferred; no personal message content logged.');
            return false;
        }
    }
}
