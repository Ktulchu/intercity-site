<?php
require dirname(__DIR__).'/vendor/autoload.php';
use App\Service\MailRetryQueue;
use App\Service\SiteMailer;
use Psr\Log\NullLogger;
use Symfony\Component\Mailer\MailerInterface;
use Symfony\Component\Mailer\Envelope;
use Symfony\Component\Mailer\Exception\TransportException;
use Symfony\Component\Mime\RawMessage;

$directory=sys_get_temp_dir().'/intercity-mail-test-'.bin2hex(random_bytes(8));
$queue=new MailRetryQueue($directory);
$transport=new class implements MailerInterface {
    public bool $available=false;
    public int $sent=0;
    public function send(RawMessage $message, ?Envelope $envelope=null): void {
        if (!$this->available) { throw new TransportException('Deliberate isolated SMTP failure.'); }
        ++$this->sent;
    }
};
$mailer=new SiteMailer($transport,new NullLogger(),'qa@example.invalid',$queue);
try {
    if ($mailer->send('recipient@example.invalid','Test notification','TEST ONLY')) { throw new RuntimeException('Outage was not reported.'); }
    if (count(glob($directory.'/*.json'))!==1 || $queue->retry($transport)['pending']!==1) { throw new RuntimeException('Failed message not durable.'); }
    $transport->available=true;
    if ($queue->retry($transport)['sent']!==1 || $transport->sent!==1 || $queue->retry($transport)['sent']!==0) { throw new RuntimeException('Retry does not consume delivery.'); }
    $mailer->send('recipient@example.invalid','Test direct delivery','TEST ONLY');
    if ($transport->sent!==2 || glob($directory.'/*.json')) { throw new RuntimeException('Successful mail was queued.'); }
    $queue->enqueue((new Symfony\Component\Mime\Email())->from('qa@example.invalid')->to('recipient@example.invalid')->subject('Expired code')->text('TEST'),-1);
    if ($queue->retry($transport)['expired']!==1 || $transport->sent!==2) { throw new RuntimeException('Expired code delivered.'); }
    echo "PASS: SMTP outage, durable retry, single consumption, direct delivery, expired-code discard.\n";
} finally {
    foreach (glob($directory.'/*.json')?:[] as $file) { unlink($file); }
    if (is_dir($directory)) { rmdir($directory); }
}
