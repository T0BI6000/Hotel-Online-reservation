<?php
require_once __DIR__.'/../config/db.php';
require_once __DIR__.'/auth.php';
require_once __DIR__.'/stays.php';
header('Content-Type: application/json; charset=utf-8');header('Cache-Control: no-store');
// A fetch must receive JSON, not the HTML login page after a session expires.
if(!isLoggedIn()) {
    http_response_code(401);
    echo json_encode(['error'=>'Your session has expired. Sign in again to check availability.','error_code'=>'authentication_required']);
    exit;
}
try {
    $roomId=(int)($_GET['room_id']??0);$walkin=$roomId===0;
    if($walkin && !isAdmin()) { http_response_code(403);throw new RuntimeException('Administrator access required.'); }
    if(!$walkin && ($_GET['stay_type']??'overnight')==='short') { http_response_code(403);throw new RuntimeException('Short stays are walk-in only. Please visit the front desk.'); }
    $s=$pdo->prepare('SELECT * FROM reserva_rooms'.($roomId?' WHERE id=?':''));$s->execute($roomId?[$roomId]:[]);$rooms=[];
    $roomRows=$s->fetchAll(PDO::FETCH_ASSOC);
    $adminSnapshot=null;
    if($walkin){require_once __DIR__.'/admin_operations.php';$adminSnapshot=adminRoomSnapshot($pdo,$roomRows);}
    foreach($roomRows as $room) {
        try {
            $q=stayQuote($pdo,$room,$_GET,$walkin);
            $q+=stayAmounts($pdo,$q,$_GET,$walkin);
            $available=$room['status']!=='maintenance' && stayConflict($pdo,(int)$room['id'],$q)===null;
            $message=$available?'Available for selected stay':'Reserved for selected time, including its cleaning interval';
            if($walkin && $q['check_in']===stayNow()->format('Y-m-d')) {
                $state=$adminSnapshot['states'][(int)$room['id']];
                if(!$state['available']){$available=false;$message=$state['reason'];}
            }
            $rooms[]=['id'=>(int)$room['id'],'available'=>$available,'quote'=>$q,'message'=>$message];
        }catch(PDOException $e){throw $e;}
        catch(RuntimeException $e){$rooms[]=['id'=>(int)$room['id'],'available'=>false,'message'=>$e->getMessage()];}
    }
    echo json_encode(['rooms'=>$rooms]);
}catch(PDOException $e){
    // Do not expose SQL/schema details as a room-unavailable message.
    error_log('[RESERVA availability] Database failure, SQLSTATE '.$e->getCode());
    http_response_code(503);
    echo json_encode(['error'=>'The booking service is temporarily unavailable. Please try again.','error_code'=>'availability_unavailable']);
}catch(RuntimeException $e){
    http_response_code(http_response_code()>=400?http_response_code():422);
    echo json_encode(['error'=>$e->getMessage(),'error_code'=>'invalid_stay']);
}catch(Throwable $e){
    error_log('[RESERVA availability] Unexpected '.get_class($e));
    http_response_code(500);
    echo json_encode(['error'=>'The booking service could not check this stay. Please try again.','error_code'=>'availability_unavailable']);
}
