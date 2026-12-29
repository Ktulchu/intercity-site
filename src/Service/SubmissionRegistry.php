<?php
namespace App\Service;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

/** Durable fail-closed submission journal, outside public and outside shared CRM schema. */
final class SubmissionRegistry
{
    public function __construct(#[Autowire('%kernel.project_dir%/var/submissions')] private readonly string $directory) {}
    private function persist($handle, array $state): void
    {
        $json=json_encode($state,JSON_THROW_ON_ERROR);
        rewind($handle);
        // Keep the pending bytes until the result has been written. A disk failure
        // must never turn an uncertain committed operation into an empty journal.
        if (fwrite($handle,$json)!==strlen($json) || !ftruncate($handle,strlen($json)) || !fflush($handle) || !fsync($handle)) { throw new \RuntimeException('Не удалось подтвердить результат отправки. Обратитесь к оператору.'); }
    }
    public function run(string $context, string $token, callable $submit): array
    {
        if (!preg_match('/^[a-f0-9]{64}$/D', $token)) { throw new \DomainException('Форма устарела. Обновите страницу.'); }
        if (!is_dir($this->directory) && !mkdir($this->directory, 0700, true) && !is_dir($this->directory)) { throw new \RuntimeException('Не удалось сохранить заявку.'); }
        $handle = fopen($this->directory . '/' . hash('sha256', $context . ':' . $token) . '.json', 'c+');
        if (!$handle || !flock($handle, LOCK_EX)) { throw new \RuntimeException('Не удалось сохранить заявку.'); }
        try {
            $previous = stream_get_contents($handle);
            if ($previous !== '') {
                $data = json_decode($previous, true, flags: JSON_THROW_ON_ERROR);
                if (($data['state'] ?? '') === 'done') { return $data['result'] + ['replayed' => true]; }
                throw new \DomainException('Результат предыдущей отправки проверяется. Не отправляйте заявку повторно, обратитесь к оператору.');
            }
            $this->persist($handle,['state'=>'pending']);
            try { $result = $submit(); }
            catch (\DomainException $e) { rewind($handle); ftruncate($handle, 0); fflush($handle); throw $e; }
            // Unknown failure remains pending: a retry cannot create a duplicate after an uncertain commit.
            $this->persist($handle,['state'=>'done','result'=>$result]);
            return $result;
        } finally { flock($handle, LOCK_UN); fclose($handle); }
    }
}
