<?php
namespace App\Service;
use Doctrine\DBAL\Connection;

final class IndividualPricing
{
    public const VEHICLES = [2 => ['name' => 'Легковой автомобиль', 'seats' => 4], 3 => ['name' => 'Минивен', 'seats' => 5], 4 => ['name' => 'Микроавтобус', 'seats' => 8]];
    public function __construct(private readonly Connection $db) {}
    public function quote(int $from, int $to, int $type, int $passengers, int $flight, int $tier, ?int $partnerId = null): array
    {
        if (!isset(self::VEHICLES[$type]) || $passengers < 1 || $passengers > self::VEHICLES[$type]['seats']) { throw new \DomainException('Выберите автомобиль с достаточным числом мест.'); }
        if ($from < 1 || $to < 1 || $from === $to) { throw new \DomainException('Выберите разные города отправления и прибытия.'); }
        $city = $from === 1 ? $to : $from;
        $price = $this->db->fetchAssociative('SELECT id,price2,price3,price4 FROM price WHERE city=:city AND price_type=:tier AND status=1 AND date_start<:date AND date_end>:date ORDER BY id DESC LIMIT 1', ['city' => $city, 'tier' => $tier, 'date' => $flight]);
        if (!$price || (int) $price['price' . $type] <= 0) { throw new \DomainException('Прайс-лист на выбранную дату не найден. Для оформления свяжитесь с оператором.'); }
        $retail = (int) $price['price' . $type]; $discount = 0;
        if ($partnerId !== null) {
            $company = $this->db->fetchAssociative('SELECT price2,price3,price4 FROM company WHERE user_id=? LIMIT 1', [$partnerId]);
            if (!$company) { throw new \DomainException('Данные партнёра не найдены. Обратитесь к оператору.'); }
            $discount = (int) $company['price' . [2 => 2, 3 => 4, 4 => 3][$type]];
        }
        if ($discount < 0 || $discount > $retail) { throw new \DomainException('Условия тарифа требуют проверки оператором.'); }
        return ['price1' => $retail, 'price2' => $retail - $discount, 'source_price_id' => (int) $price['id']];
    }
}
