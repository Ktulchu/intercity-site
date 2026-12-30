<?php
namespace App\Service;
use Doctrine\DBAL\Connection;

final class IndividualPricing
{
    // Type 3 remains readable for existing orders; new orders derive type 2/4.
    public const VEHICLES = [2 => ['name' => 'Легковой автомобиль'], 3 => ['name' => 'Минивен'], 4 => ['name' => 'Микроавтобус']];
    public function __construct(private readonly Connection $db) {}
    public const MAX_PASSENGERS = 99;
    public static function passengerCount(int $passengers): int
    {
        return max(1, min(self::MAX_PASSENGERS, $passengers));
    }
    public static function vehicleType(int $passengers): int
    {
        return self::passengerCount($passengers) <= 3 ? 2 : 4;
    }
    /** Same selection as Symfony CRM OrderEditRepository::findPriceForOrderDate. */
    public function findPriceForOrderDate(int $city, int $flight): ?array
    {
        return $this->db->fetchAssociative('SELECT * FROM price WHERE city=:city AND status=1 AND date_start<:date AND date_end>:date ORDER BY id DESC LIMIT 1', ['city'=>$city, 'date'=>$flight]) ?: null;
    }
    public function quote(int $from, int $to, int $passengers, int $flight): array
    {
        if ($from < 1 || $to < 1 || $from === $to) { throw new \DomainException('Выберите разные города отправления и прибытия.'); }
        $type = self::vehicleType($passengers);
        $price = $this->findPriceForOrderDate($from === 1 ? $to : $from, $flight);
        if ($price === null) { throw new \DomainException('Прайс-лист на выбранную дату не найден.'); }
        // CRM does not subtract a company commission for an individual order.
        $value = (int) ($price['price'.$type] ?? 0);
        return ['price1'=>$value, 'price2'=>$value, 'source_price_id'=>(int)$price['id']];
    }
}
