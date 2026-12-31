<?php
require dirname(__DIR__).'/vendor/autoload.php';
$url=getenv('DATABASE_URL')?:'';
if (parse_url($url,PHP_URL_PATH)!=='/site_qa' || parse_url($url,PHP_URL_HOST)!=='mysql' || getenv('APP_ENV')!=='test') { throw new RuntimeException('Fixture must run only in isolated site_qa test environment.'); }
$db=\Doctrine\DBAL\DriverManager::getConnection(['url'=>$url]);
if ($db->fetchOne('SELECT DATABASE()')!=='site_qa' || !str_starts_with($db->fetchOne('SELECT VERSION()'),'5.7.13')) { throw new RuntimeException('Exact isolated MySQL 5.7.13 required.'); }
$schema=[
 'user'=>'id INT AUTO_INCREMENT PRIMARY KEY,username VARCHAR(255) NOT NULL UNIQUE,name VARCHAR(250),auth_key VARCHAR(32) NOT NULL,password_hash VARCHAR(255) NOT NULL,password_reset_token VARCHAR(255) NULL,verification_token VARCHAR(255) NULL,email VARCHAR(255) NOT NULL,phone VARCHAR(20) NOT NULL,status SMALLINT NOT NULL DEFAULT 10,role INT NOT NULL,price_type INT NOT NULL DEFAULT 1,created_at INT NOT NULL,updated_at INT NOT NULL',
 'company'=>'id INT AUTO_INCREMENT PRIMARY KEY,user_id INT NOT NULL,name VARCHAR(200),inn VARCHAR(50),ogrn VARCHAR(50),boss VARCHAR(200),boss_name VARCHAR(200),price1 INT NOT NULL DEFAULT 0,price2 INT NOT NULL DEFAULT 0,price3 INT NOT NULL DEFAULT 0,price4 INT NOT NULL DEFAULT 0',
 'cities'=>'id_city INT PRIMARY KEY,city_name_ru VARCHAR(255),status INT,city_order INT',
 'basstop'=>'id_bus INT PRIMARY KEY,id_city INT,name VARCHAR(200),status INT',
 'service'=>'id INT PRIMARY KEY,name VARCHAR(500),status INT',
 'price'=>'id INT AUTO_INCREMENT PRIMARY KEY,city INT,price_type INT,price1 INT,price2 INT,price3 INT,price4 INT,date_start INT,date_end INT,status INT',
 'leeches'=>'id INT AUTO_INCREMENT PRIMARY KEY,user_id INT NOT NULL,driver_id INT NULL,city1 INT NOT NULL,city2 INT NOT NULL,datetime1 INT NOT NULL,datetime2 INT NOT NULL,datetime3 INT NOT NULL,datetime4 DATE NULL,adres1 VARCHAR(250) NOT NULL,adres2 VARCHAR(250) NOT NULL,person VARCHAR(250) NOT NULL,phone VARCHAR(20) NOT NULL,dop_phone TEXT NULL,pasenger INT NOT NULL,kinder INT NULL,price1 INT NOT NULL,price2 INT NOT NULL,payment INT NULL,payment_type VARCHAR(500) NULL,paymentTypeId INT NULL,note TEXT NOT NULL,service TEXT NULL,air VARCHAR(50) NULL,price_type INT NOT NULL,user_modyficle INT NULL,date_modyficle INT NULL,date_added INT NOT NULL,status INT NOT NULL',
 'pasengers'=>'id INT AUTO_INCREMENT PRIMARY KEY,id_leeches INT NOT NULL,user VARCHAR(250),user_id VARCHAR(255),phone VARCHAR(20),birthday INT',
 'orders'=>'id INT AUTO_INCREMENT PRIMARY KEY,email VARCHAR(250) NOT NULL,phone VARCHAR(15),status INT NOT NULL,bookings TEXT NOT NULL,total INT NOT NULL,round INT NOT NULL DEFAULT 0,dateadded INT NOT NULL',
 'attire_booking'=>'id INT AUTO_INCREMENT PRIMARY KEY,booking_id INT NOT NULL,attire_id INT',
 'payments'=>'payment_id INT AUTO_INCREMENT PRIMARY KEY,user_id INT,saldo INT,prihod INT,rashod INT,datetime INT,note TEXT,date_modificle INT,user_modificle INT,sber INT',
 'config'=>'id INT PRIMARY KEY,name VARCHAR(200),email VARCHAR(200),phone VARCHAR(200),city VARCHAR(100),adress VARCHAR(200),geolocation VARCHAR(500),brend VARCHAR(255),logo VARCHAR(200),description VARCHAR(255),politika TEXT',
 'settings'=>'id INT AUTO_INCREMENT PRIMARY KEY,param VARCHAR(128),value TEXT,`default` TEXT',
 'category'=>'id INT PRIMARY KEY,parent_id INT,seourl VARCHAR(512),name VARCHAR(512),image VARCHAR(250),settings VARCHAR(1024),top_menu CHAR(1),sort_order INT,status INT',
 'content'=>'category_id INT PRIMARY KEY,anons TEXT,description LONGTEXT,meta_description VARCHAR(255),meta_keywords VARCHAR(255),title VARCHAR(512),h1 VARCHAR(255)',
 'alias'=>'id INT AUTO_INCREMENT PRIMARY KEY,node INT,url VARCHAR(500),controller VARCHAR(100),action VARCHAR(100),date_modyficle DATE',
 'requisites'=>'id INT PRIMARY KEY,name VARCHAR(500),inn VARCHAR(100),ogrn VARCHAR(100),adres VARCHAR(500)',
 'payment_types'=>'id INT PRIMARY KEY,name VARCHAR(100),status INT',
 'schedule'=>'id INT PRIMARY KEY,date_start INT,date_end INT,status INT',
 'flights'=>'id INT PRIMARY KEY,id_schedule INT,city1 INT,city2 INT,time1 TIME,time2 TIME',
 'max_payment_evidence'=>'id INT PRIMARY KEY,max_id BIGINT,status VARCHAR(50),viewed_at DATETIME NULL,received_at DATETIME',
 'profile'=>'id INT PRIMARY KEY,max_id BIGINT,is_driver INT,person TEXT,first_name VARCHAR(100),last_name VARCHAR(100),phone VARCHAR(30)',
];
foreach ($schema as $table=>$columns) { $db->executeStatement('DROP TABLE IF EXISTS `'.$table.'`');$db->executeStatement('CREATE TABLE `'.$table.'` ('.$columns.') ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci'); }
$hash=password_hash('LocalTestOnly!234',PASSWORD_BCRYPT,['cost'=>4]);
$db->executeStatement('ALTER TABLE leeches ADD tgram BIGINT NULL');
$db->insert('payment_types',['id'=>1,'name'=>'Наличные','status'=>10]);
foreach ([[3,9,10,'guest-system'],[10,10,10,'qa-partner'],[11,10,10,'qa-other'],[12,10,9,'qa-inactive'],[13,9,10,'qa-customer'],[20,20,10,'qa-admin']] as [$id,$role,$status,$username]) {
 $db->insert('user',['id'=>$id,'username'=>$username,'name'=>'TEST ONLY '.$id,'email'=>$username.'@example.invalid','phone'=>'+70000000000','auth_key'=>str_repeat('x',32),'password_hash'=>$hash,'status'=>$status,'role'=>$role,'price_type'=>$role===9?2:1,'created_at'=>time(),'updated_at'=>time()]);
 if ($role===10) { $db->insert('company',['user_id'=>$id,'name'=>'TEST ORGANIZATION','inn'=>'0000000000','ogrn'=>'0000000000000','price2'=>200,'price3'=>400,'price4'=>300]); }
}
foreach ([[1,'Москва'],[990,'Волгореченск'],[991,'Галич'],[996,'Кострома'],[997,'Красное-на-Волге'],[2530,'Ярославль']] as [$id,$name]) { $db->insert('cities',['id_city'=>$id,'city_name_ru'=>$name,'status'=>1,'city_order'=>$id]); }
$db->insert('basstop',['id_bus'=>1,'id_city'=>1,'name'=>'Тестовая остановка','status'=>1]);$db->insert('service',['id'=>1,'name'=>'Детское кресло','status'=>1]);
foreach ([1,2] as $tier) { $db->insert('price',['city'=>996,'price_type'=>$tier,'price1'=>900,'price2'=>$tier===1?10000:11000,'price3'=>13000,'price4'=>16000,'date_start'=>1700000000,'date_end'=>2000000000,'status'=>1]); }
$db->insert('config',['id'=>1,'name'=>'InterCity','email'=>'office@example.invalid','phone'=>'+70000000000','city'=>'Кострома','adress'=>'Тестовый адрес','geolocation'=>'','brend'=>'/images/InterCity.png','logo'=>'','description'=>'Тестовый публичный контент','politika'=>'<p>Тестовое согласие на обработку данных.</p>']);
foreach ([[1,'Главная','home','/'],[2,'Памятка','','/pamyatka-passazhiru'],[9,'Контакты','','/contact'],[13,'Правила','','/pravila'],[19,'Цены','','/ceny'],[21,'Расписание','','/raspisanie'],[4,'Оплата','','/oplata'],[14,'Пользовательское соглашение','','/user-soglashenie']] as [$id,$name,$settings,$url]) {
 $db->insert('category',['id'=>$id,'parent_id'=>0,'name'=>$name,'image'=>'','settings'=>$settings,'top_menu'=>'1','sort_order'=>$id,'status'=>1]);
 $db->insert('content',['category_id'=>$id,'title'=>$name,'h1'=>$name,'description'=>'<p>Информационная страница: '.$name.'.</p><p><a href="/transfer/groupe">Групповой заказ</a></p><script>window.bad=true</script>','anons'=>'','meta_description'=>'Описание '.$name,'meta_keywords'=>'']);
 $db->insert('alias',['node'=>$id,'url'=>$url,'controller'=>'category','action'=>'view','date_modyficle'=>'2026-12-29']);
}
$db->insert('requisites',['id'=>1,'name'=>'ТЕСТОВЫЙ ПЕРЕВОЗЧИК','inn'=>'0000000000','ogrn'=>'0000000000000','adres'=>'Тестовый адрес']);
$base=['user_id'=>10,'city1'=>996,'city2'=>1,'datetime1'=>time()+400000,'datetime2'=>time()+430000,'datetime3'=>time()+440000,'adres1'=>'Тест отправление','adres2'=>'Тест прибытие','person'=>'TEST PASSENGER','phone'=>'+70000000000','pasenger'=>1,'price1'=>10000,'price2'=>9800,'note'=>'TEST ONLY','air'=>'QA123','price_type'=>2,'status'=>1,'date_added'=>time(),'date_modyficle'=>time()];
foreach ([101=>['price_type'=>1,'status'=>2],102=>['status'=>5],103=>['user_id'=>11],104=>[],105=>['driver_id'=>1]] as $id=>$override) { $db->insert('leeches',['id'=>$id]+$override+$base);$db->insert('pasengers',['id_leeches'=>$id,'user'=>'TEST PASSENGER','user_id'=>'TEST DOCUMENT','phone'=>'','birthday'=>0]); }
$db->insert('attire_booking',['booking_id'=>105,'attire_id'=>1]);
$db->insert('payments',['user_id'=>10,'prihod'=>20000,'rashod'=>10000,'saldo'=>10000,'datetime'=>time(),'note'=>'TEST ONLY']);
echo "Isolated MySQL 5.7.13 fixtures initialized. No CRM data was read or changed.\n";
