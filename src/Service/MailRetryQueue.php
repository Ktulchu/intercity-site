<?php
namespace App\Service;

use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\Mailer\MailerInterface;
use Symfony\Component\Mailer\Exception\TransportExceptionInterface;
use Symfony\Component\Mime\Email;

/** Local durable mail spool, outside the web root; no database schema changes. */
final class MailRetryQueue
{
    public function __construct(#[Autowire('%kernel.project_dir%/var/mail-retry')] private readonly string $directory) {}

    public function enqueue(Email $email, int $ttl): void
    {
        if (!is_dir($this->directory) && !mkdir($this->directory, 0700, true) && !is_dir($this->directory)) { throw new \RuntimeException('Mail retry directory unavailable.'); }
        $file = $this->directory.'/'.bin2hex(random_bytes(24)).'.json';
        $payload = json_encode(['expires'=>time()+$ttl, 'from'=>$email->getFrom()[0]->getAddress(), 'to'=>$email->getTo()[0]->getAddress(), 'reply'=>($email->getReplyTo()[0] ?? null)?->getAddress() ?? null, 'subject'=>$email->getSubject(), 'text'=>$email->getTextBody()], JSON_THROW_ON_ERROR);
        $handle = fopen($file, 'x');
        if (!$handle) { throw new \RuntimeException('Mail retry write failed.'); }
        try { chmod($file, 0600); if (fwrite($handle, $payload)!==strlen($payload)) { throw new \RuntimeException('Mail retry write incomplete.'); } fflush($handle); }
        finally { fclose($handle); }
    }

    /** At-least-once delivery; a crash after SMTP accepts a message can repeat it. */
    public function retry(MailerInterface $mailer): array
    {
        $result = ['sent'=>0, 'pending'=>0, 'expired'=>0];
        foreach (array_slice(glob($this->directory.'/*.json') ?: [], 0, 100) as $file) {
            $handle = fopen($file, 'r+');
            if (!$handle) { continue; }
            try {
                if (!flock($handle, LOCK_EX|LOCK_NB)) { continue; }
                $data = json_decode(stream_get_contents($handle), true);
                if (!is_array($data) || ($data['expires'] ?? 0)<time()) { unlink($file); ++$result['expired']; continue; }
                $email = (new Email())->from($data['from'])->to($data['to'])->subject($data['subject'])->text($data['text']);
                if ($data['reply']) { $email->replyTo($data['reply']); }
                try { $mailer->send($email); unlink($file); ++$result['sent']; }
                catch (TransportExceptionInterface) { ++$result['pending']; }
            } finally { fclose($handle); }
        }
        return $result;
    }
}
