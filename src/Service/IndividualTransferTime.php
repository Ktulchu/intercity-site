<?php
namespace App\Service;

final class IndividualTransferTime
{
    public static function parse(string $value): ?\DateTimeImmutable
    {
        $zone = new \DateTimeZone('Europe/Moscow');
        foreach (['!Y-m-d\TH:i' => 'Y-m-d\TH:i', '!d.m.Y H:i' => 'd.m.Y H:i'] as $format => $output) {
            $date = \DateTimeImmutable::createFromFormat($format, $value, $zone);
            if ($date && $date->format($output) === $value) { return $date; }
        }
        return null;
    }
    public function calculate(int $from, int $to, string $flight): array
    {
        $date = self::parse($flight);
        if (!$date) { throw new \DomainException('Укажите корректные дату и время авиарейса.'); }
        if ($from === $to || !in_array($from, [1, 996], true) || !in_array($to, [1, 996], true)) { throw new \DomainException('Для этого направления укажите время отправления и прибытия вручную.'); }
        return ['out' => $date->modify($from === 1 ? '+1 hour' : '-9 hours')->format('Y-m-d\TH:i'), 'arrival' => $date->modify($from === 1 ? '+7 hours' : '-3 hours')->format('Y-m-d\TH:i')];
    }
}
