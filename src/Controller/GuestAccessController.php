<?php
namespace App\Controller;
use App\Http\PageResponder;
use App\Service\FormGuard;
use App\Service\SiteMailer;
use Doctrine\DBAL\Connection;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

final class GuestAccessController extends AbstractController
{
    #[Route('/guest/print', name: 'guest_print', methods: ['GET','POST'])]
    #[Route('/steps/print', name: 'guest_print_legacy', methods: ['GET','POST'])]
    public function access(Request $r,PageResponder $pages,FormGuard $guard,SiteMailer $mail,Connection $db): Response
    {
        $errors=[];$session=$r->getSession();$challenge=$session->get('order_challenge');
        if ($r->isMethod('POST')) {
            $guard->check($r,'guest_access');
            if ($r->request->has('code')) {
                $code=(string)$r->request->get('code','');
                if (!$challenge || $challenge['expires']<time() || $challenge['attempts']>=5) { $errors[]='Код устарел. Запросите новый.';$session->remove('order_challenge');$challenge=null; }
                else {
                    ++$challenge['attempts'];$session->set('order_challenge',$challenge);
                    if (hash_equals($challenge['hash'],hash('sha256',$challenge['salt'].$code)) && $challenge['order']>0) {
                        $allowed=$session->get('guest_orders',[]);$allowed[]=$challenge['order'];$session->set('guest_orders',array_values(array_unique($allowed)));$session->set('current_guest_order',$challenge['order']);$session->remove('order_challenge');
                        return $this->redirect('/guest?order='.$challenge['order']);
                    }
                    $errors[]='Код не подошёл. Проверьте письмо.';
                }
            } else {
                $id=(int)$r->request->get('order_id',0);$email=trim((string)$r->request->get('email',''));
                $order=filter_var($email,FILTER_VALIDATE_EMAIL)?$db->fetchAssociative('SELECT id,email FROM orders WHERE id=? AND email=?',[$id,$email]):false;
                $code=(string)random_int(100000,999999);$salt=bin2hex(random_bytes(16));
                $challenge=['hash'=>hash('sha256',$salt.$code),'salt'=>$salt,'expires'=>time()+600,'attempts'=>0,'order'=>$order?(int)$order['id']:0];$session->set('order_challenge',$challenge);
                if ($order) { $mail->send($order['email'],'Код доступа к заказу — InterCity','Код доступа к заказу №'.$id.': '.$code."\nОн действует 10 минут. Никому не сообщайте код."); }
                $this->addFlash('success','Если заказ и email совпадают, код доступа отправлен на указанный адрес.');
                return $this->redirectToRoute('guest_print');
            }
        }
        return $pages->render('booking/access.html.twig',['challenge'=>$challenge!==null,'errors'=>$errors],$errors?422:200);
    }
}
