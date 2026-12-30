<?php
namespace App\Controller;
use App\Http\PageResponder;
use App\Repository\BookingRepository;
use App\Repository\PublicCatalog;
use App\Security\LegacyUser;
use App\Service\FormGuard;
use App\Service\IndividualBooking;
use App\Service\IndividualPricing;
use App\Service\IndividualTransferTime;
use App\Service\TariffNotFound;
use App\Service\PersonalDataCipher;
use App\Service\SiteMailer;
use App\Service\SubmissionRegistry;
use Doctrine\DBAL\Connection;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Twig\Environment;

final class BookingController extends AbstractController
{
    public function __construct(private readonly PageResponder $pages,private readonly PublicCatalog $catalog,private readonly BookingRepository $bookings,private readonly IndividualBooking $booking,private readonly IndividualPricing $pricing,private readonly IndividualTransferTime $times,private readonly PersonalDataCipher $cipher,private readonly SubmissionRegistry $submissions,private readonly SiteMailer $mail,private readonly Connection $db,#[Autowire('%env(CRM_BASE_URI)%')] private readonly string $crmUri) {}
    private function identity(): ?LegacyUser { $user=$this->getUser();return $user instanceof LegacyUser?$user:null; }
    private function allowed(Request $r): array { return $r->getSession()->get('guest_orders',[]); }
    private function context(Request $r): string
    {
        if ($user=$this->identity()) { return 'user:'.$user->id; }
        $session=$r->getSession(); if (!$session->has('guest_context')) { $session->set('guest_context',bin2hex(random_bytes(32))); }
        return 'guest:'.$session->get('guest_context');
    }
    #[Route('/transfer/individual', name: 'booking_new', methods: ['GET','POST'])]
    #[Route('/transfer/create', name: 'booking_create_legacy', methods: ['GET','POST'])]
    #[Route('/guest/create', name: 'guest_booking', methods: ['GET','POST'])]
    #[Route('/steps/create', name: 'guest_booking_legacy', methods: ['GET','POST'])]
    #[Route('/transfer/update', name: 'booking_edit', methods: ['GET','POST'])]
    #[Route('/steps/step1', name: 'booking_step1', methods: ['GET','POST'])]
    #[Route('/steps/step2', name: 'booking_step2', methods: ['GET','POST'])]
    #[Route('/steps/step3', name: 'booking_step3', methods: ['GET','POST'])]
    public function form(Request $r,FormGuard $guard): Response
    {
        if (!$this->identity()) {
            if ($r->isMethod('POST')) { return $this->json(['code'=>'authentication_required','error'=>'Оформление на сайте доступно после входа в личный кабинет.'],403,['Cache-Control'=>'private, no-store']); }
            $response=$this->redirectToRoute('site_individual');$response->headers->set('Cache-Control','private, no-store');return $response;
        }
        $type=$r->query->getInt('type',2);if (!isset(IndividualPricing::VEHICLES[$type])) { throw $this->createNotFoundException(); }
        $user=$this->identity();$route=(string)$r->attributes->get('_route');$step=str_starts_with($route,'booking_step')?(int)substr($route,-1):0;
        $editId=$route==='booking_edit'?$r->query->getInt('id'):null;$row=null;$version='';$errors=[];$session=$r->getSession();
        $origin=$r->query->getInt('city',996);
        if (!in_array($origin,array_map('intval',array_column($this->catalog->cities(),'id_city')),true)) { throw $this->createNotFoundException(); }
        $data=['city1'=>(string)$origin,'city2'=>$origin===1?'996':'1','price_type'=>(string)$type,'pasenger'=>'1','person'=>$user?->name??'','phone'=>$user?->phone??'','email'=>$user?->email??''];
        if ($editId) {
            $row=$this->bookings->owned($editId,$user);if (!isset(IndividualPricing::VEHICLES[(int)$row['price_type']])) { throw $this->createNotFoundException(); }
            if (!$this->bookings->canChange($row)) { throw $this->createAccessDeniedException('После принятия заявки редактирование недоступно.'); }
            $version=$this->bookings->version($row);$data=$row;
            foreach (['datetime3'=>'flight_datetime','datetime1'=>'out','datetime2'=>'arrival'] as $timestamp=>$field) { $data[$field]=(new \DateTimeImmutable('@'.$row[$timestamp]))->setTimezone(new \DateTimeZone('Europe/Moscow'))->format('Y-m-d\TH:i'); }
            $data['passengers']=array_map(fn($p)=>['name'=>$p['user'],'passport'=>$this->cipher->decrypt($p['user_id']),'phone'=>$p['phone'],'birthday'=>$p['birthday']?(new \DateTimeImmutable('@'.$p['birthday']))->setTimezone(new \DateTimeZone('Europe/Moscow'))->format('Y-m-d'):''],$this->bookings->passengers($editId));
            $phones=explode(', ',(string)($row['dop_phone']??''));$data['phone2']=$phones[0]??'';$data['phone3']=$phones[1]??'';
            $services=$row['service']?@unserialize($row['service'],['allowed_classes'=>false]):[];
            foreach ($this->catalog->services() as $service) { $data['services'][$service['id']]=is_array($services)?($services[$service['name']]??0):0; }
        } elseif ($step>1) {
            if (!$session->has('booking_draft') || $session->get('booking_draft_expires',0)<time()) { return $this->redirectToRoute('booking_step1'); }
            $data=$session->get('booking_draft');
        }
        $context=$this->context($r);$nonce=bin2hex(random_bytes(32));
        if ($r->isMethod('POST')) {
            $guard->check($r,'booking');$nonce=(string)$r->request->get('_submission','');
            $completed=$session->get('booking_completed',[]);
            if (isset($completed[$nonce]) && $completed[$nonce]['context']===$context) { return $this->afterSubmit($completed[$nonce]['result'],$r); }
            $preview=$session->get('booking_preview',[]);
            $confirm=(string)$r->request->get('_preview','');
            if ($confirm!=='') {
                if (!isset($preview['token'],$preview['nonce']) || ($preview['expires']??0)<time() || !hash_equals($preview['token'],$confirm) || !hash_equals($preview['nonce'],$nonce) || $preview['context']!==$context || ($preview['edit_id']??null)!==$editId) { throw $this->createAccessDeniedException('Подтверждение формы устарело.'); }
                $data=$preview['data'];$version=$preview['version'];
            } else { $data=array_replace($data,$r->request->all('booking'));$version=(string)$r->request->get('_version',$version); }
            try {
                if ($step===1 && $confirm==='') {
                    $ids=array_map('intval',array_column($this->catalog->cities(),'id_city'));
                    if (!in_array((int)($data['city1']??0),$ids,true) || !in_array((int)($data['city2']??0),$ids,true) || $data['city1']==$data['city2'] || trim((string)($data['adres1']??''))==='' || trim((string)($data['adres2']??''))==='') { throw new \DomainException('Заполните маршрут.'); }
                    $session->set('booking_draft',$data);$session->set('booking_draft_expires',time()+1800);return $this->redirectToRoute('booking_step2');
                }
                if ($step===2 && $confirm==='') { $checked=$data;$checked['policy']='1';$this->booking->prepare($checked,$user);$session->set('booking_draft',$data);$session->set('booking_draft_expires',time()+1800);return $this->redirectToRoute('booking_step3'); }
                $prepared=$this->booking->prepare($data,$user);
                $data['price_type']=(string)$prepared['values']['price_type'];$data['pasenger']=(string)$prepared['values']['pasenger'];
                $quote=['price1'=>$prepared['values']['price1'],'price2'=>$prepared['values']['price2']];
                if ($confirm==='' || $quote!==$preview['quote']) {
                    if ($confirm!=='') { $errors[]='Стоимость изменилась. Проверьте обновлённую сумму и подтвердите заявку.'; }
                    $preview=['expires'=>time()+900,'token'=>bin2hex(random_bytes(32)),'nonce'=>$nonce,'context'=>$context,'data'=>$data,'quote'=>$quote,'edit_id'=>$editId,'version'=>$version];$session->set('booking_preview',$preview);
                    return $this->pages->render('booking/review.html.twig',['data'=>$data,'summary'=>$prepared['values'],'passengers'=>$prepared['passengers'],'preview'=>$preview,'errors'=>$errors]);
                }
                $orderId=!$user?$session->get('current_guest_order'):null;
                $result=$this->submissions->run($context,$nonce,fn()=>$this->booking->save($data,$user,$orderId,$editId,$version,$quote));
                if (!$user) { $allowed=$this->allowed($r);$allowed[]=$result['order_id'];$session->set('guest_orders',array_values(array_unique($allowed)));$session->set('current_guest_order',$result['order_id']); }
                $completed[$nonce]=['context'=>$context,'result'=>$result];$session->set('booking_completed',array_slice($completed,-10,null,true));$session->remove('booking_draft');
                if (empty($result['replayed'])) {
                    $email=$user?->email??(string)$data['email'];
                    $text='Заявка №'.$result['id'].' '.($editId?'изменена':'получена').".\nОператор проверит и подтвердит поездку.\nТелефон: 8 910-956-0033.\n".rtrim($this->getParameter('site_uri'),'/').($user?'/user/orders':'/guest/print');
                    if (!$this->mail->send($email,'Заявка №'.$result['id'].' — InterCity',$text)) { $this->addFlash('warning','Заявка сохранена, но письмо пока не доставлено. Номер заявки: '.$result['id']); }
                    $this->mail->send((string)($this->catalog->settings()['email']??''),'Заявка с публичного сайта №'.$result['id'],'Получена индивидуальная заявка №'.$result['id'].".\nОткройте карточку, проверьте данные и примите заявку:\n".rtrim($this->crmUri,'/').'/orders/'.$result['id']."/edit\nДо принятия заявка не входит в основной список активных заказов CRM.");
                }
                $this->addFlash('success','Заявка №'.$result['id'].' сохранена. Ожидайте подтверждения оператором.');return $this->afterSubmit($result,$r);
            } catch (\DomainException $e) { $errors[]=$e->getMessage(); }
        }
        $data['price_type']=IndividualPricing::vehicleType((int)($data['pasenger']??1));
        return $this->pages->render('booking/form.html.twig',['data'=>$data,'errors'=>$errors,'cities'=>$this->catalog->cities(),'stops'=>$this->catalog->stops(),'services'=>$this->catalog->services(),'vehicles'=>IndividualPricing::VEHICLES,'nonce'=>$nonce,'version'=>$version,'edit_id'=>$editId,'step'=>$step],$errors?422:200);
    }
    private function afterSubmit(array $result,Request $r): Response { return $this->redirect($this->identity()?'/user/orders':'/guest?order='.$result['order_id']); }
    #[Route('/guest', name: 'guest_orders', methods: ['GET'])]
    #[Route('/guest/index', name: 'guest_orders_index', methods: ['GET'])]
    #[Route('/steps/index', name: 'guest_orders_legacy', methods: ['GET'])]
    public function guest(Request $r): Response
    {
        $id=$r->query->getInt('order',(int)$r->getSession()->get('current_guest_order',0));$order=$this->bookings->guestOrder($id,$this->allowed($r));$rows=[];
        if ($order) { foreach (array_filter(array_map('intval',explode(',',$order['bookings']))) as $bookingId) { $row=$this->bookings->owned($bookingId,null,[$id]);if (!isset(IndividualPricing::VEHICLES[(int)$row['price_type']])) { throw $this->createNotFoundException(); }if ((int)$row['status']!==0) { $row['can_edit']=$this->bookings->canChange($row);$row['passengers']=$this->bookings->passengers($bookingId);$rows[]=$row; } } }
        return $this->pages->render('booking/guest.html.twig',['order'=>$order,'rows'=>$rows]);
    }
    #[Route('/transfer/delete', name: 'booking_cancel', methods: ['GET','POST'])]
    #[Route('/guest/del', name: 'guest_cancel', methods: ['GET','POST'])]
    #[Route('/steps/del', name: 'guest_cancel_legacy', methods: ['GET','POST'])]
    public function cancel(Request $r,FormGuard $guard): Response
    {
        $id=$r->query->getInt('id');$user=$this->identity();$row=$this->bookings->owned($id,$user,$this->allowed($r));
        if (!isset(IndividualPricing::VEHICLES[(int)$row['price_type']])) { throw $this->createNotFoundException(); }
        $errors=[];
        if ($r->isMethod('POST')) { $guard->check($r,'cancel_'.$id);try { $this->booking->cancel($id,$user,$this->allowed($r));$this->addFlash('success','Заявка отменена.');return $this->redirect($user?'/user/orders':'/guest'); } catch (\DomainException $e) { $errors[]=$e->getMessage(); } }
        return $this->pages->render('booking/cancel.html.twig',['booking'=>$row,'can_cancel'=>$this->bookings->canChange($row),'errors'=>$errors],$errors?409:200);
    }
    #[Route('/guest/setprice', name: 'guest_quote', methods: ['GET'])]
    #[Route('/steps/setprice', name: 'guest_quote_legacy', methods: ['GET'])]
    #[Route('/transfer/price', name: 'partner_quote', methods: ['GET'])]
    public function quote(Request $r): Response
    {
        try {
            if ($r->attributes->get('_route')==='partner_quote' && $r->query->has('city')) {
                $user=$this->identity();$date=$r->query->has('date')?IndividualTransferTime::parse((string)$r->query->get('date')):new \DateTimeImmutable('now',new \DateTimeZone('Europe/Moscow'));
                if (!$user || !$date) { throw new \DomainException('Проверьте параметры прайса.'); }
                $row=$this->pricing->findPriceForOrderDate($r->query->getInt('city'),$date->getTimestamp());
                if (!$row) { throw new TariffNotFound(); }
                return $this->json(array_map('intval',array_intersect_key($row,array_flip(['price2','price3','price4']))));
            }
            $date=IndividualTransferTime::parse((string)$r->query->get('date',''));if (!$date) { throw new \DomainException('Укажите дату и время авиарейса.'); }
            $cityIds=array_map('intval',array_column($this->catalog->cities(),'id_city'));
            if (!in_array($r->query->getInt('city1'),$cityIds,true) || !in_array($r->query->getInt('city2'),$cityIds,true)) { throw new \DomainException('Выберите действующие направления.'); }
            $from=$r->query->getInt('city1');$to=$r->query->getInt('city2');
            $departure=IndividualTransferTime::isAutomatic($from,$to)
                ? IndividualTransferTime::parse($this->times->calculate($from,$to,$date->format('Y-m-d\TH:i'))['out'])
                : IndividualTransferTime::parse((string)$r->query->get('out',''));
            if (!$departure) { throw new \DomainException('Укажите дату и время отправления трансфера.'); }
            $result=$this->pricing->quote($from,$to,$r->query->getInt('passenger',1),$departure->getTimestamp());
            return $this->json(['price'=>$result['price1'],'price1'=>$result['price1'],'price2'=>$result['price2'],'price_type'=>IndividualPricing::vehicleType($r->query->getInt('passenger',1)),'departure'=>$departure->format('Y-m-d\TH:i')]);
        } catch (TariffNotFound $e) {
            return $this->json(['code'=>'tariff_not_found','error'=>$e->getMessage(),'departure'=>isset($departure)?$departure->format('Y-m-d\TH:i'):null],422);
        } catch (\DomainException $e) { return $this->json(['code'=>'invalid_parameters','error'=>$e->getMessage()],422); }
    }
    #[Route('/guest/setcartime', name: 'guest_time', methods: ['GET'])]
    #[Route('/steps/setcartime', name: 'guest_time_legacy', methods: ['GET'])]
    #[Route('/api/setcar', name: 'individual_time_legacy', methods: ['GET'])]
    public function time(Request $r): Response
    {
        try { $from=$r->query->getInt('city1');$result=$this->times->calculate($from,$r->query->getInt('city2',$from===1?996:1),(string)$r->query->get('dateair',$r->query->get('datetime','')));return $this->json(['out'=>$result['out'],'from'=>$result['arrival'],'arrival'=>$result['arrival']]); }
        catch (\DomainException $e) { return $this->json(['error'=>$e->getMessage()],422); }
    }
    #[Route('/transfer/ticket', name: 'ticket_pdf', methods: ['GET'])]
    #[Route('/guest/ticket', name: 'guest_ticket', methods: ['GET'])]
    #[Route('/steps/ticket', name: 'guest_ticket_legacy', methods: ['GET'])]
    #[Route('/transfer/ticket-html', name: 'ticket_html', methods: ['GET'])]
    public function ticket(Request $r,Environment $twig): Response
    {
        $row=$this->bookings->owned($r->query->getInt('id'),$this->identity(),$this->allowed($r));
        if (!isset(IndividualPricing::VEHICLES[(int)$row['price_type']]) || (int)$row['status']===0) { throw $this->createNotFoundException(); }
        $passengers=$this->bookings->passengers((int)$row['id']);foreach ($passengers as &$p) { $p['passport']=$this->cipher->decrypt($p['user_id']); }
        $requisites=$this->db->fetchAssociative('SELECT name,inn,ogrn,adres FROM requisites WHERE id=1')?:[];$memo=$this->catalog->byId(2);
        $html=$twig->render('booking/ticket.html.twig',['booking'=>$row,'passengers'=>$passengers,'requisites'=>$requisites,'memo'=>preg_replace('~<img\b[^>]*>~iu','',$this->catalog->html($memo['description']??''))]);
        $headers=['Cache-Control'=>'private, no-store','X-Content-Type-Options'=>'nosniff'];
        if ($r->attributes->get('_route')==='ticket_html') { return new Response($html,200,$headers); }
        $pdf=new \Mpdf\Mpdf(['tempDir'=>$this->getParameter('kernel.project_dir').'/var/mpdf','default_font'=>'dejavusans']);$pdf->WriteHTML($html);
        return new Response($pdf->Output('',\Mpdf\Output\Destination::STRING_RETURN),200,$headers+['Content-Type'=>'application/pdf','Content-Disposition'=>'inline; filename="ticket-'.(int)$row['id'].'.pdf"']);
    }
}
