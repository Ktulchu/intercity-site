<?php
namespace App\Service;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

final class PersonalDataCipher
{
    public function __construct(#[Autowire('%env(PASSENGER_DATA_KEY)%')] private readonly string $encodedKey) {}
    private function key(): string
    {
        $key = base64_decode($this->encodedKey, true);
        if ($key === false || strlen($key) !== SODIUM_CRYPTO_SECRETBOX_KEYBYTES) { throw new \RuntimeException('Ключ защиты персональных данных не настроен. Обратитесь к оператору.'); }
        return $key;
    }
    public function encrypt(string $value): ?string
    {
        if ($value === '') { return null; }
        $nonce = random_bytes(SODIUM_CRYPTO_SECRETBOX_NONCEBYTES);
        return 'enc:v1:' . base64_encode($nonce . sodium_crypto_secretbox($value, $nonce, $this->key()));
    }
    public function decrypt(?string $value): string
    {
        if (!$value || !str_starts_with($value, 'enc:v1:')) { return $value ?? ''; }
        $payload = base64_decode(substr($value, 7), true);
        if ($payload === false || strlen($payload) <= SODIUM_CRYPTO_SECRETBOX_NONCEBYTES + SODIUM_CRYPTO_SECRETBOX_MACBYTES) { throw new \RuntimeException('Документ временно недоступен. Обратитесь к оператору.'); }
        $plain = sodium_crypto_secretbox_open(substr($payload, SODIUM_CRYPTO_SECRETBOX_NONCEBYTES), substr($payload, 0, SODIUM_CRYPTO_SECRETBOX_NONCEBYTES), $this->key());
        if ($plain === false) { throw new \RuntimeException('Документ временно недоступен. Обратитесь к оператору.'); }
        return $plain;
    }
}
