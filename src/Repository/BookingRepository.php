<?php
namespace App\Repository;
use App\Security\LegacyUser;
use Doctrine\DBAL\Connection;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

final class BookingRepository
{
    public function __construct(private readonly Connection $db) {}
    public function owned(int $id, ?LegacyUser $user, array $guestOrders = [], bool $lock = false): array
    {
        $permission = '1=0'; $params = ['id' => $id];
        if ($user) { $permission = 'l.user_id=:owner'; $params['owner'] = $user->id; }
        if ($guestOrders !== []) {
            $ids = array_values(array_filter(array_map('intval', $guestOrders), fn ($n) => $n > 0));
            if ($ids) { $permission = '(' . $permission . ' OR EXISTS (SELECT 1 FROM orders o WHERE o.id IN (' . implode(',', $ids) . ') AND FIND_IN_SET(l.id,REPLACE(o.bookings,\' \',\'\'))>0))'; }
        }
        $row = $this->db->fetchAssociative('SELECT l.*,c1.city_name_ru AS city_out,c2.city_name_ru AS city_in FROM leeches l LEFT JOIN cities c1 ON c1.id_city=l.city1 LEFT JOIN cities c2 ON c2.id_city=l.city2 WHERE l.id=:id AND ' . $permission . ($lock ? ' FOR UPDATE' : ''), $params);
        if (!$row) { throw new NotFoundHttpException('Заявка не найдена.'); }
        return $row;
    }
    public function passengers(int $id): array { return $this->db->fetchAllAssociative('SELECT id,user,user_id,phone,birthday FROM pasengers WHERE id_leeches=? ORDER BY id', [$id]); }
    public function canChange(array $row): bool
    {
        return in_array((int) $row['price_type'], [2,3,4], true) && (int) $row['status'] === 1 && (int) $row['driver_id'] === 0 && (int) $row['payment'] === 0
            && !$this->db->fetchOne('SELECT 1 FROM attire_booking WHERE booking_id=? LIMIT 1', [(int) $row['id']]);
    }
    public function version(array $row): string
    {
        $fields = array_intersect_key($row, array_flip(['id','user_id','status','price_type','driver_id','city1','city2','datetime1','datetime2','datetime3','adres1','adres2','person','phone','price1','price2','pasenger','service','note','payment','date_modyficle']));
        return hash('sha256', json_encode($fields, JSON_THROW_ON_ERROR));
    }
    public function listFor(LegacyUser $user, int $page, string $state, string $search = ''): array
    {
        $where = 'l.user_id=:owner'; $params = ['owner' => $user->id];
        if ($state === 'closed') { $where .= ' AND l.status=2'; }
        elseif ($state === 'unpaid') { $where .= ' AND l.status IN (1,5,6) AND (l.payment IS NULL OR l.payment=0)'; }
        else { $where .= ' AND l.status IN (1,2,5,6)'; }
        if ($search !== '') { $where .= ' AND (l.id=:search OR l.person LIKE :term OR l.adres1 LIKE :term OR l.adres2 LIKE :term)'; $params['search'] = ctype_digit($search) ? (int) $search : 0; $params['term'] = '%' . mb_substr($search, 0, 100) . '%'; }
        $total = (int) $this->db->fetchOne('SELECT COUNT(*) FROM leeches l WHERE ' . $where, $params);
        $rows = $this->db->fetchAllAssociative('SELECT l.id,l.price_type,l.status,l.datetime1,l.datetime2,l.person,l.adres1,l.adres2,l.price1,l.price2,l.payment,l.pasenger,l.driver_id,c1.city_name_ru AS city_out,c2.city_name_ru AS city_in FROM leeches l LEFT JOIN cities c1 ON c1.id_city=l.city1 LEFT JOIN cities c2 ON c2.id_city=l.city2 WHERE ' . $where . ' ORDER BY l.datetime1 DESC,l.id DESC LIMIT 20 OFFSET ' . ((max(1,$page)-1)*20), $params);
        foreach ($rows as &$row) { $row['can_edit'] = $this->canChange($row); }
        return ['rows' => $rows, 'total' => $total, 'page' => max(1,$page)];
    }
    public function statement(LegacyUser $user, int $page): array
    {
        return ['rows' => $this->db->fetchAllAssociative('SELECT payment_id,prihod,rashod,saldo,datetime,note FROM payments WHERE user_id=? ORDER BY payment_id DESC LIMIT 20 OFFSET ' . ((max(1,$page)-1)*20), [$user->id]), 'total' => (int) $this->db->fetchOne('SELECT COUNT(*) FROM payments WHERE user_id=?', [$user->id]), 'balance' => (int) $this->db->fetchOne('SELECT COALESCE(SUM(prihod-rashod),0) FROM payments WHERE user_id=?', [$user->id]), 'page' => max(1,$page)];
    }
    public function guestOrder(int $id, array $allowed): ?array
    {
        if (!in_array($id, array_map('intval', $allowed), true)) { return null; }
        return $this->db->fetchAssociative('SELECT id,email,phone,status,bookings,total,dateadded FROM orders WHERE id=?', [$id]) ?: null;
    }
}
