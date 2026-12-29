<?php
namespace App\Service;
use App\Security\LegacyUser;
use Doctrine\DBAL\Connection;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

final class AccountIdentity
{
    public function __construct(private readonly Connection $db, private readonly SiteMailer $mail, #[Autowire('%env(DEFAULT_URI)%')] private readonly string $uri, #[Autowire('%env(int:BOOKING_GUEST_USER_ID)%')] private readonly int $guestId) {}
    private function field(array $data,string $key,int $max=250): string
    {
        $v=$data[$key]??''; if (!is_string($v) || mb_strlen($v)>$max) { throw new \DomainException('Проверьте поля формы.'); } return trim($v);
    }
    private function token(): string { return bin2hex(random_bytes(24)).'_'.time(); }
    private function password(array $data,string $key): string
    {
        $value=$data[$key]??'';
        if (!is_string($value) || strlen($value)>72 || str_contains($value,"\0")) { throw new \DomainException('Проверьте пароль.'); }
        return $value;
    }
    private function fresh(string $token,int $ttl): bool
    {
        $separator=strrpos($token,'_'); $time=$separator!==false?substr($token,$separator+1):'';
        return ctype_digit($time) && (int)$time<=time() && (int)$time>=time()-$ttl;
    }
    public function register(array $data): bool
    {
        $email=$this->field($data,'email'); $phone=$this->field($data,'phone',20); $name=$this->field($data,'name',200); $inn=$this->field($data,'inn',50); $ogrn=$this->field($data,'ogrn',50); $password=$this->password($data,'password');
        if (!filter_var($email,FILTER_VALIDATE_EMAIL) || !preg_match('/^\+?[0-9 ()-]{10,20}$/D',$phone) || $name==='' || !ctype_digit($inn) || !ctype_digit($ogrn) || strlen($password)<8 || $password!==$this->password($data,'password_repeat') || $this->field($data,'policy',1)!=='1') { throw new \DomainException('Заполните данные организации, телефон, email и согласие. Пароль — от 8 символов, подтверждение должно совпадать.'); }
        $lock='site-register-'.substr(hash('sha256',mb_strtolower($email)),0,40);
        if ((int)$this->db->fetchOne('SELECT GET_LOCK(?,5)',[$lock])!==1) { throw new \DomainException('Повторите регистрацию позже.'); }
        try {
            $token=$this->token();
            $this->db->transactional(function () use ($email,$phone,$name,$inn,$ogrn,$password,$token): void {
                if ($this->db->fetchOne('SELECT id FROM `user` WHERE email=? OR username=? LIMIT 1',[$email,$email])) { throw new \DomainException('Этот email уже используется. Войдите или восстановите пароль.'); }
                $this->db->insert('user',['username'=>$email,'email'=>$email,'phone'=>$phone,'name'=>$name,'auth_key'=>bin2hex(random_bytes(16)),'password_hash'=>password_hash($password,PASSWORD_BCRYPT,['cost'=>13]),'verification_token'=>$token,'status'=>9,'role'=>10,'price_type'=>1,'created_at'=>time(),'updated_at'=>time()]);
                $id=(int)$this->db->lastInsertId();
                $this->db->insert('company',['user_id'=>$id,'name'=>$name,'inn'=>$inn,'ogrn'=>$ogrn]);
            });
        } finally { $this->db->fetchOne('SELECT RELEASE_LOCK(?)',[$lock]); }
        return $this->verificationMail($email,$token);
    }
    private function verificationMail(string $email,string $token): bool
    {
        return $this->mail->send($email,'Подтверждение email — InterCity',"Подтвердите адрес по ссылке:\n".rtrim($this->uri,'/').'/user/verify-email?token='.rawurlencode($token)."\nПосле подтверждения оператор проверит и активирует учётную запись партнёра. Ссылка действует 24 часа.");
    }
    public function resend(string $email): void
    {
        if (!filter_var($email,FILTER_VALIDATE_EMAIL)) { return; }
        $row=$this->db->fetchAssociative('SELECT id FROM `user` WHERE email=? AND role=10 AND status=9 LIMIT 1',[$email]);
        if (!$row) { return; }
        $token=$this->token(); $this->db->update('user',['verification_token'=>$token,'updated_at'=>time()],['id'=>$row['id'],'status'=>9]); $this->verificationMail($email,$token);
    }
    public function verify(string $token): void
    {
        if (!$this->fresh($token,86400)) { throw new \DomainException('Ссылка недействительна или устарела. Запросите новое письмо.'); }
        if ($this->db->executeStatement('UPDATE `user` SET verification_token=NULL,updated_at=? WHERE verification_token=? AND status=9 AND role=10',[time(),$token])!==1) { throw new \DomainException('Ссылка недействительна или уже использована.'); }
    }
    public function requestReset(string $email): void
    {
        if (!filter_var($email,FILTER_VALIDATE_EMAIL)) { return; }
        $row=$this->db->fetchAssociative('SELECT id,email FROM `user` WHERE email=? AND status=10 AND role IN (9,10) AND id<>? LIMIT 1',[$email,$this->guestId]);
        if (!$row) { return; }
        $token=$this->token();$this->db->update('user',['password_reset_token'=>$token,'updated_at'=>time()],['id'=>$row['id']]);
        $this->mail->send($row['email'],'Восстановление пароля — InterCity',"Чтобы задать новый пароль, откройте ссылку:\n".rtrim($this->uri,'/').'/user/reset-password?token='.rawurlencode($token)."\nСсылка действует 1 час. Если вы не запрашивали смену пароля, не переходите по ней.");
    }
    public function reset(string $token,string $password,string $repeat): void
    {
        if (!$this->fresh($token,3600) || strlen($password)<8 || strlen($password)>72 || str_contains($password,"\0") || $password!==$repeat) { throw new \DomainException('Проверьте ссылку и пароль: от 8 символов, подтверждение должно совпадать.'); }
        if ($this->db->executeStatement('UPDATE `user` SET password_hash=?,password_reset_token=NULL,auth_key=?,updated_at=? WHERE password_reset_token=? AND status=10 AND role IN (9,10) AND id<>?',[password_hash($password,PASSWORD_BCRYPT,['cost'=>13]),bin2hex(random_bytes(16)),time(),$token,$this->guestId])!==1) { throw new \DomainException('Ссылка недействительна или уже использована.'); }
    }
    public function profile(LegacyUser $user): array
    {
        $data=$this->db->fetchAssociative('SELECT name,email,phone FROM `user` WHERE id=?',[$user->id])?:[];
        $company=$this->db->fetchAssociative('SELECT name,inn,ogrn,boss,boss_name FROM company WHERE user_id=? LIMIT 1',[$user->id])?:[];
        return ['user'=>$data,'company'=>$company];
    }
    public function updateProfile(LegacyUser $user,array $data): void
    {
        $name=$this->field($data,'name'); $phone=$this->field($data,'phone',20); $email=$this->field($data,'email');
        if ($name==='' || !filter_var($email,FILTER_VALIDATE_EMAIL) || !preg_match('/^\+?[0-9 ()-]{10,20}$/D',$phone)) { throw new \DomainException('Проверьте имя, email и телефон.'); }
        $this->db->transactional(function () use ($user,$data,$name,$phone,$email): void {
            $current=$this->db->fetchAssociative('SELECT email,password_hash FROM `user` WHERE id=? FOR UPDATE',[$user->id]);
            if (mb_strtolower($email)!==mb_strtolower($current['email'])) {
                if (!password_verify($this->password($data,'current_password'),$current['password_hash'])) { throw new \DomainException('Для изменения email укажите текущий пароль.'); }
                if ($this->db->fetchOne('SELECT id FROM `user` WHERE (email=? OR username=?) AND id<>? LIMIT 1',[$email,$email,$user->id])) { throw new \DomainException('Этот email уже используется.'); }
            }
            $this->db->update('user',['name'=>$name,'phone'=>$phone,'email'=>$email,'password_reset_token'=>null,'updated_at'=>time()],['id'=>$user->id]);
            if ($user->legacyRole===10) {
                $company=[];foreach (['company_name'=>'name','inn'=>'inn','ogrn'=>'ogrn','boss'=>'boss','boss_name'=>'boss_name'] as $input=>$column) { $company[$column]=$this->field($data,$input,200); }
                if ($company['name']==='' || !ctype_digit($company['inn']) || !ctype_digit($company['ogrn'])) { throw new \DomainException('Проверьте название, ИНН и ОГРН организации.'); }
                $this->db->update('company',$company,['user_id'=>$user->id]);
            }
        });
    }
}
