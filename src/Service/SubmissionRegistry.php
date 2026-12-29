<?php
namespace App\Service;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

/** Durable fail-closed submission journal, outside public and outside shared CRM schema. */
final class SubmissionRegistry
{
    public function __construct(#[Autowire('%kernel.project_dir%/var/submissions')] private readonly string $directory) {}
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
            fwrite($handle, json_encode(['state' => 'pending'], JSON_THROW_ON_ERROR)); fflush($handle); fsync($handle);
            try { $result = $submit(); }
            catch (\DomainException $e) { rewind($handle); ftruncate($handle, 0); fflush($handle); throw $e; }
            // Unknown failure remains pending: a retry cannot create a duplicate after an uncertain commit.
            rewind($handle); ftruncate($handle, 0);
            fwrite($handle, json_encode(['state' => 'done', 'result' => $result], JSON_THROW_ON_ERROR)); fflush($handle); fsync($handle);
            return $result;
        } finally { flock($handle, LOCK_UN); fclose($handle); }
    }
}
