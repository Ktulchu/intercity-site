<?php
namespace App\Service;
use App\Repository\BookingRepository;
use App\Repository\PublicCatalog;
use App\Security\LegacyUser;
use Doctrine\DBAL\Connection;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

final class IndividualBooking
{
    public function __construct(private readonly Connection $db, private readonly IndividualPricing $pricing, private readonly IndividualTransferTime $times, private readonly PublicCatalog $catalog, private readonly BookingRepository $bookings, private readonly PersonalDataCipher $cipher, #[Autowire('%env(int:BOOKING_GUEST_USER_ID)%')] private readonly int $guestId) {}
    private function transaction(callable $operation): mixed
    {
        for ($attempt=0;;++$attempt) {
            try { return $this->db->transactional($operation); }
            catch (\Doctrine\DBAL\Exception\RetryableException $e) {
                if ($attempt>=2) { throw $e; }
                usleep(random_int(20000,80000));
            }
        }
    }
    private function text(array $data, string $key, int $max = 250): string
    {
        $value = $data[$key] ?? ''; if (!is_scalar($value)) { throw new \DomainException('Некорректное поле формы.'); }
        $value = trim((string) $value);
        if (mb_strlen($value) > $max) { throw new \DomainException('Поле формы превышает допустимую длину.'); }
        return $value;
    }
    public function prepare(array $data, ?LegacyUser $user): array
    {
        foreach (['city1','city2','price_type','pasenger'] as $name) {
            $value = $this->text($data,$name,10);
            if (!ctype_digit($value)) { throw new \DomainException('Проверьте города, автомобиль и число пассажиров.'); }
            $$name = (int) $value;
        }
        if (!isset(IndividualPricing::VEHICLES[$price_type]) || $pasenger < 1 || $pasenger > IndividualPricing::VEHICLES[$price_type]['seats']) { throw new \DomainException('Выберите автомобиль с достаточным числом мест.'); }
        $cityIds = array_map('intval', array_column($this->catalog->cities(),'id_city'));
        if (!in_array($city1,$cityIds,true) || !in_array($city2,$cityIds,true) || $city1===$city2) { throw new \DomainException('Выберите разные действующие направления.'); }
        $flightText = $this->text($data,'flight_datetime',20); $flight = IndividualTransferTime::parse($flightText);
        if (!$flight || $flight->getTimestamp() < time()) { throw new \DomainException('Укажите будущие дату и время авиарейса.'); }
        if (!$user && $flight->getTimestamp() < time() + ($city1 === 1 ? 36 : 30)*3600) { throw new \DomainException('Срочная заявка оформляется через оператора: 8 910-956-0033.'); }
        if (IndividualTransferTime::isAutomatic($city1,$city2)) { $times = $this->times->calculate($city1,$city2,$flightText); }
        else { $times = ['out' => $this->text($data,'out',20), 'arrival' => $this->text($data,'arrival',20)]; }
        $out = IndividualTransferTime::parse($times['out']); $arrival = IndividualTransferTime::parse($times['arrival']);
        if (!$out || !$arrival || $arrival <= $out || $out->getTimestamp() <= time()) { throw new \DomainException('Проверьте время отправления и прибытия.'); }
        $values = [];
        foreach (['adres1','adres2','person','phone','air'] as $name) { $values[$name] = $this->text($data,$name, $name==='phone'?20:($name==='air'?50:250)); if ($values[$name]==='') { throw new \DomainException('Заполните маршрут, контактные данные и номер авиарейса.'); } }
        $values['phone'] = preg_replace('/[^+0-9]/','',$values['phone']);
        if (!preg_match('/^\+?[0-9]{10,15}$/D',$values['phone'])) { throw new \DomainException('Укажите корректный телефон.'); }
        $extraPhones=[];
        foreach (['phone2','phone3'] as $field) {
            $phone=preg_replace('/[^+0-9]/','',$this->text($data,$field,20));
            if ($phone!=='' && !preg_match('/^\+?[0-9]{10,15}$/D',$phone)) { throw new \DomainException('Проверьте дополнительный телефон.'); }
            if ($phone!=='') { $extraPhones[]=$phone; }
        }
        $values['dop_phone']=implode(', ',$extraPhones);
        $email = $this->text($data,'email',250);
        if (!$user && !filter_var($email,FILTER_VALIDATE_EMAIL)) { throw new \DomainException('Укажите корректный email.'); }
        if ($this->text($data,'policy',1)!=='1') { throw new \DomainException('Подтвердите согласие на обработку персональных данных.'); }
        $passengers = []; $inputPassengers = $data['passengers'] ?? [];
        if (!is_array($inputPassengers)) { throw new \DomainException('Проверьте данные пассажиров.'); }
        for ($i=0;$i<$pasenger;$i++) {
            $p = $inputPassengers[$i] ?? []; if (!is_array($p)) { throw new \DomainException('Проверьте данные пассажиров.'); }
            $name = $this->text($p,'name'); $passport = $this->text($p,'passport',100); $phone = $this->text($p,'phone',20); $birthday = $this->text($p,'birthday',10);
            if ($name==='' || (!$user && $i===0 && $passport==='')) { throw new \DomainException('Укажите ФИО пассажиров и паспорт первого пассажира.'); }
            $birth = $birthday!=='' ? \DateTimeImmutable::createFromFormat('!Y-m-d',$birthday,new \DateTimeZone('Europe/Moscow')) : null;
            if ($birthday!=='' && (!$birth || $birth->format('Y-m-d')!==$birthday || $birth->getTimestamp()>time())) { throw new \DomainException('Проверьте дату рождения пассажира.'); }
            $passengers[] = ['user' => $name, 'user_id' => $this->cipher->encrypt($passport), 'phone' => $phone, 'birthday' => $birth?->getTimestamp()];
        }
        $services = []; $inputServices = $data['services'] ?? [];
        if (!is_array($inputServices)) { throw new \DomainException('Проверьте услуги.'); }
        foreach ($this->catalog->services() as $service) {
            $quantity = $inputServices[$service['id']] ?? '0';
            if (!is_scalar($quantity) || !ctype_digit((string)$quantity) || (int)$quantity>8) { throw new \DomainException('Проверьте количество услуг.'); }
            if ((int)$quantity>0) { $services[$service['name']] = (int)$quantity; }
        }
        $quote = $this->pricing->quote($city1,$city2,$price_type,$pasenger,$flight->getTimestamp(),$user?->priceType ?? 2,$user?->legacyRole===10?$user->id:null);
        return ['values' => $values + ['city1'=>$city1,'city2'=>$city2,'datetime1'=>$out->getTimestamp(),'datetime2'=>$arrival->getTimestamp(),'datetime3'=>$flight->getTimestamp(),'pasenger'=>$pasenger,'price_type'=>$price_type,'price1'=>$quote['price1'],'price2'=>$quote['price2'],'service'=>$services?serialize($services):null,'note'=>$this->text($data,'note',2000)],'passengers'=>$passengers,'email'=>$email];
    }
    public function save(array $input, ?LegacyUser $user, ?int $orderId = null, ?int $editId = null, string $version = '', ?array $expectedQuote = null): array
    {
        $prepared = $this->prepare($input,$user);
        if ($expectedQuote !== null && $expectedQuote !== ['price1'=>$prepared['values']['price1'],'price2'=>$prepared['values']['price2']]) {
            throw new \DomainException('Стоимость изменилась. Проверьте заявку ещё раз перед подтверждением.');
        }
        return $this->transaction(function () use ($prepared,$user,$orderId,$editId,$version): array {
            if (!$user && !$this->db->fetchOne('SELECT id FROM `user` WHERE id=? AND role=9 AND status=10',[$this->guestId])) { throw new \DomainException('Гостевое бронирование требует проверки оператором.'); }
            $values=$prepared['values']; $now=time();
            if ($editId) {
                if (!$user) { throw new \DomainException('Войдите для изменения заявки.'); }
                $current=$this->bookings->owned($editId,$user,[],true);
                if (!$this->bookings->canChange($current)) { throw new \DomainException('После принятия или назначения заявки редактирование недоступно.'); }
                if (!hash_equals($this->bookings->version($current),$version)) { throw new \DomainException('Заявка изменилась. Обновите страницу.'); }
                $values+=['date_modyficle'=>$now,'user_modyficle'=>$user->id];
                $this->db->update('leeches',$values,['id'=>$editId,'user_id'=>$user->id,'status'=>1]); $id=$editId;
                $this->db->delete('pasengers',['id_leeches'=>$id]);
            } else {
                $values+=['user_id'=>$user?->id ?? $this->guestId,'status'=>1,'date_added'=>$now,'date_modyficle'=>$now,'user_modyficle'=>$user?->id ?? $this->guestId,'paymentTypeId'=>1];
                $this->db->insert('leeches',$values); $id=(int)$this->db->lastInsertId();
            }
            foreach ($prepared['passengers'] as $p) { $this->db->insert('pasengers',$p+['id_leeches'=>$id]); }
            if (!$user) {
                $order=$orderId ? $this->db->fetchAssociative('SELECT id,email,bookings,status FROM orders WHERE id=? FOR UPDATE',[$orderId]) : null;
                if ($order && ((int)$order['status']!==0 || mb_strtolower($order['email'])!==mb_strtolower($prepared['email']))) { throw new \DomainException('Для другого email начните новый заказ.'); }
                $ids=$order ? array_filter(array_map('intval',explode(',',$order['bookings']))) : [];
                foreach ($ids as $oldId) { $old=$this->db->fetchAssociative('SELECT price_type FROM leeches WHERE id=?',[$oldId]); if (!$old || !isset(IndividualPricing::VEHICLES[(int)$old['price_type']])) { throw new \DomainException('Исторический заказ доступен только для чтения.'); } }
                $ids[]=$id;
                $total=(int)$this->db->fetchOne('SELECT COALESCE(SUM(price1),0) FROM leeches WHERE id IN ('.implode(',',$ids).') AND status<>0');
                $data=['email'=>$prepared['email'],'phone'=>$values['phone'],'bookings'=>implode(',',$ids),'total'=>$total];
                if ($order) { $this->db->update('orders',$data,['id'=>$order['id']]); $orderId=(int)$order['id']; }
                else { $this->db->insert('orders',$data+['status'=>0,'dateadded'=>$now]); $orderId=(int)$this->db->lastInsertId(); }
            }
            return ['id'=>$id,'order_id'=>$orderId];
        });
    }
    public function cancel(int $id, ?LegacyUser $user, array $guestOrders): void
    {
        $this->transaction(function () use ($id,$user,$guestOrders): void {
            $row=$this->bookings->owned($id,$user,$guestOrders,true);
            if (!$this->bookings->canChange($row)) { throw new \DomainException('Эту заявку уже нельзя отменить на сайте. Обратитесь к оператору.'); }
            $this->db->update('leeches',['status'=>0,'date_modyficle'=>time(),'user_modyficle'=>$user?->id ?? $this->guestId],['id'=>$id,'status'=>1]);
            foreach ($guestOrders as $orderId) {
                $order=$this->db->fetchAssociative('SELECT bookings,status FROM orders WHERE id=? FOR UPDATE',[(int)$orderId]);
                if (!$order || (int)$order['status']!==0) { continue; }
                $ids=array_values(array_filter(array_map('intval',explode(',',$order['bookings'])),fn($n)=>$n>0&&$n!==$id));
                $total=$ids?(int)$this->db->fetchOne('SELECT COALESCE(SUM(price1),0) FROM leeches WHERE id IN ('.implode(',',$ids).') AND status<>0'):0;
                $this->db->update('orders',['bookings'=>implode(',',$ids),'total'=>$total],['id'=>(int)$orderId]);
            }
        });
    }
}
