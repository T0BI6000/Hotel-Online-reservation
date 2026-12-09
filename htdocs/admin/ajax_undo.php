<?php
require_once __DIR__.'/../config/db.php';
require_once __DIR__.'/../includes/auth.php';
require_once __DIR__.'/../includes/admin_undo.php';
header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');
$user=isLoggedIn()?getCurrentUser($pdo):null;
if(!$user||$user['role']!=='admin'){http_response_code(403);echo json_encode(['success'=>false,'error'=>'Administrator access required.']);exit;}
adminUndoClean();
if($_SERVER['REQUEST_METHOD']==='GET'){
    $notices=[];foreach($_SESSION['admin_undo']??[] as $token=>$entry){if((int)$entry['actor']===(int)$user['id'])$notices[]=adminUndoPublic($token,$entry);}
    $error=$_SESSION['admin_undo_error']??null;unset($_SESSION['admin_undo_error']);
    echo json_encode(['success'=>true,'notices'=>$notices,'error'=>$error]);exit;
}
if($_SERVER['REQUEST_METHOD']!=='POST'){http_response_code(405);echo json_encode(['success'=>false,'error'=>'Method not allowed.']);exit;}
try{
    $csrf=$_SERVER['HTTP_X_ADMIN_UNDO_CSRF']??$_POST['admin_undo_csrf']??'';
    if(!is_string($csrf)||!hash_equals(adminUndoCsrf(),$csrf))throw new RuntimeException('Your form expired. Refresh the page and try again.');
    $token=$_POST['token']??'';
    if(!is_string($token)||!preg_match('/^[a-f0-9]{48}$/D',$token))throw new RuntimeException('Undo is no longer available.');
    echo json_encode(adminUndoApply($pdo,$token),JSON_UNESCAPED_UNICODE);
}catch(Throwable $e){
    http_response_code($e instanceof PDOException?500:409);
    if($e instanceof PDOException)error_log('Admin undo failed: '.$e->getMessage());
    echo json_encode(['success'=>false,'error'=>$e instanceof PDOException?'Unable to undo this change. Refresh the page and check the record.':$e->getMessage()]);
}
