<?php
namespace App\Command;

use App\Repository\BlogCatalog;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;

#[AsCommand(name: 'app:blog:slug', description: 'Suggest a permanent slug for a NEW category; no database writes.')]
final class BlogSlugCommand extends Command
{
    public function __construct(private readonly BlogCatalog $blog) { parent::__construct(); }
    protected function configure(): void
    {
        $this->addArgument('category-id', InputArgument::REQUIRED)->addArgument('title', InputArgument::REQUIRED);
    }
    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $id = (string)$input->getArgument('category-id');
        if (!ctype_digit($id)) { throw new \InvalidArgumentException('Category ID must be a positive integer.'); }
        $output->writeln($this->blog->newSlug((string)$input->getArgument('title'), (int)$id));
        return Command::SUCCESS;
    }
}
