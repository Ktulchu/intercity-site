<?php
namespace App\Command;
use App\Service\MailRetryQueue;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Mailer\MailerInterface;

#[AsCommand(name: 'app:mail:retry', description: 'Retry at most 100 deferred notifications; discard expired access links.')]
final class RetryMailCommand extends Command
{
    public function __construct(private readonly MailRetryQueue $queue, private readonly MailerInterface $mailer) { parent::__construct(); }
    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $result=$this->queue->retry($this->mailer);
        $output->writeln(json_encode($result, JSON_THROW_ON_ERROR));
        return $result['pending'] ? Command::FAILURE : Command::SUCCESS;
    }
}
