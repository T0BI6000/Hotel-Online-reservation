<?php
/** Short-lived, session-bound recovery for explicitly supported admin edits. */
const ADMIN_UNDO_SECONDS = 10;

function adminUndoCsrf(): string { return $_SESSION['admin_undo_csrf'] ??= bin2hex(random_bytes(32)); }
function adminUndoIdentifier(string $name): string {
    if (!preg_match('/^[a-zA-Z_][a-zA-Z0-9_]*$/D', $name)) throw new LogicException('Invalid undo identifier.');
    return '`'.$name.'`';
}
function adminUndoClean(): void {
    foreach ($_SESSION['admin_undo'] ?? [] as $token=>$entry) {
        if ($entry['expires'] <= microtime(true)) unset($_SESSION['admin_undo'][$token]);
    }
}
function adminUndoPublic(string $token, array $entry): array {
    return ['token'=>$token,'message'=>$entry['message'],'remaining_ms'=>max(0,(int)(1000*($entry['expires']-microtime(true))))];
}
function adminUndoScope(string $table, string $key, array $values, array $columns=[]): array {
    return compact('table','key','values','columns');
}
function adminUndoRows(PDO $pdo, array $scope): array {
    if (!$scope['values']) return [];
    $columns=$scope['columns'] ? implode(',',array_map('adminUndoIdentifier',$scope['columns'])) : '*';
    $q=$pdo->prepare('SELECT '.$columns.' FROM '.adminUndoIdentifier($scope['table']).' WHERE '.adminUndoIdentifier($scope['key'])
        .' IN ('.implode(',',array_fill(0,count($scope['values']),'?')).') ORDER BY '.($scope['table']==='reserva_settings'?'setting_key':'id').' FOR UPDATE');
    $q->execute($scope['values']);$rows=[];
    foreach($q->fetchAll(PDO::FETCH_ASSOC) as $row){
        $row=array_map(static fn($value)=>$value===null?null:(string)$value,$row);
        $rows[(string)($scope['table']==='reserva_settings'?$row['setting_key']:$row['id'])]=$row;
    }
    if(count($rows)>250)throw new RuntimeException('Too many records in this change. Make a smaller change and try again.');
    return $rows;
}
function adminUndoRoomGuard(PDO $pdo,array $ids): string {
    if(!$ids)return '';
    $q=$pdo->prepare('SELECT * FROM reserva_reservations WHERE room_id IN ('.implode(',',array_fill(0,count($ids),'?')).') ORDER BY id FOR UPDATE');
    $q->execute($ids);return hash('sha256',json_encode($q->fetchAll(PDO::FETCH_ASSOC),JSON_THROW_ON_ERROR));
}
function adminUndoLogGuard(PDO $pdo,array $ids): array {
    $result=[];
    foreach($ids as $id){$q=$pdo->prepare('SELECT * FROM reserva_housekeeping WHERE room_id=? ORDER BY id DESC LIMIT 1 FOR UPDATE');$q->execute([$id]);$result[(string)$id]=$q->fetch(PDO::FETCH_ASSOC)?:null;}
    return $result;
}
function adminUndoSafeDelete(PDO $pdo,string $table,int $id): void {
    // Never make reservation history disappear through a cascading inventory delete.
    if($table==='reserva_rooms'){
        $q=$pdo->prepare('SELECT id FROM reserva_reservations WHERE room_id=? LIMIT 1');$q->execute([$id]);
        if($q->fetchColumn())throw new RuntimeException('This room has booking history. Set it to Maintenance instead of deleting it.');
    }
    $q=$pdo->prepare('SELECT TABLE_NAME,COLUMN_NAME FROM information_schema.KEY_COLUMN_USAGE WHERE TABLE_SCHEMA=DATABASE() AND REFERENCED_TABLE_NAME=?');$q->execute([$table]);
    foreach($q->fetchAll(PDO::FETCH_ASSOC) as $ref){
        if($table==='reserva_rooms'&&$ref['TABLE_NAME']==='reserva_room_images')continue;
        $s=$pdo->prepare('SELECT 1 FROM '.adminUndoIdentifier($ref['TABLE_NAME']).' WHERE '.adminUndoIdentifier($ref['COLUMN_NAME']).'=? LIMIT 1');$s->execute([$id]);
        if($s->fetchColumn())throw new RuntimeException('This item is used by existing records. Disable or archive it instead of deleting it.');
    }
}
function adminUndoPlan(string $page,array $input): ?array {
    $action=(string)($input['action']??$input['catalog_action']??'');$id=(int)($input['id']??$input['room_id']??$input['catalog_id']??0);
    $scopes=[];$rooms=[];$logs=false;$message='Changes saved';$deleting=null;
    if($page==='rooms.php'&&in_array($action,['update','set_front_photo','delete_photo','set_status','set_housekeeping','delete'],true)){
        $rooms=[$id];$scopes=[adminUndoScope('reserva_rooms','id',[$id])];
        if(in_array($action,['update','set_front_photo','delete_photo','delete'],true))$scopes[]=adminUndoScope('reserva_room_images','room_id',[$id]);
        $message=$action==='delete'?'Room deleted':($action==='delete_photo'?'Photo removed':'Room updated');
        if($action==='delete')$deleting=['reserva_rooms',$id];
    }elseif($page==='addons.php'&&in_array($action,['edit','toggle','adjust_stock','delete'],true)){
        $scopes=[adminUndoScope('reserva_addons','id',[$id])];$message=$action==='delete'?'Add-on deleted':'Add-on updated';if($action==='delete')$deleting=['reserva_addons',$id];
    }elseif($page==='promotions.php'&&in_array($action,['edit','toggle','delete'],true)){
        $scopes=[adminUndoScope('reserva_promotions','id',[$id])];$message=$action==='delete'?'Promotion deleted':'Promotion updated';if($action==='delete')$deleting=['reserva_promotions',$id];
    }elseif($page==='requests.php'&&in_array($action,['edit','toggle','archive','delete'],true)){
        $scopes=[adminUndoScope('reserva_service_catalog','id',[$id])];$message='Service catalog updated';
    }elseif($page==='housekeeping.php'&&in_array($action,['update_status','assign_staff','save_note','toggle_maintenance'],true)){
        $rooms=[$id];$scopes=[adminUndoScope('reserva_rooms','id',[$id])];$logs=true;$message=$action==='save_note'?'Housekeeping note saved':'Housekeeping updated';
    }elseif($page==='ajax_request_action.php'&&in_array($action,['update_status','assign_staff','add_note','bulk_action'],true)){
        $ids=$action==='bulk_action'?array_values(array_unique(array_map('intval',(array)($input['ids']??[])))):[$id];
        if(count($ids)>100)throw new RuntimeException('Choose up to 100 requests at a time.');
        $scopes=[adminUndoScope('reserva_guest_requests','id',$ids)];$message='Guest requests updated';
    }elseif($page==='settings.php'){
        $keys=['hotel_name','hotel_email','hotel_phone','hotel_address','checkin_time','checkout_time','timezone','currency','language','date_format','cancel_policy_hours','reservation_prefix','tax_rate','deposit_percent','invoice_prefix','payment_gateway','refund_processing','cleaning_minutes'];
        if($action==='update_setting'&&in_array($input['setting_key']??'',$keys,true))$scopes=[adminUndoScope('reserva_settings','setting_key',[$input['setting_key']])];
        elseif($action==='save_short_stay_hourly_rates')$scopes=[adminUndoScope('reserva_settings','setting_key',['short_stay_hourly_rates'])];
        elseif(in_array($action,['update_name','update_phone','set_theme'],true))$scopes=[adminUndoScope('reserva_users','id',[(int)$_SESSION['user_id']],['id','name','phone','theme_pref'])];
        else return null;
        $message='Settings saved';
    }else return null;
    return compact('scopes','rooms','logs','message','action','page','deleting');
}
function adminUndoCapture(PDO $pdo,array $plan): array {
    $before=[];foreach($plan['scopes'] as $scope)$before[]=adminUndoRows($pdo,$scope);
    return ['plan'=>$plan,'before'=>$before,'logs'=>$plan['logs']?adminUndoLogGuard($pdo,$plan['rooms']):[]];
}
function adminUndoRecord(PDO $pdo,array $capture): ?array {
    $plan=$capture['plan'];$changes=[];
    foreach($plan['scopes'] as $i=>$scope){
        $after=adminUndoRows($pdo,$scope);$before=$capture['before'][$i];
        foreach(array_unique(array_merge(array_keys($before),array_keys($after))) as $key){
            if(($before[$key]??null)===($after[$key]??null))continue;
            $changes[]=['table'=>$scope['table'],'key'=>$scope['table']==='reserva_settings'?'setting_key':'id','id'=>$key,'before'=>$before[$key]??null,'after'=>$after[$key]??null];
        }
    }
    $logs=$plan['logs']?adminUndoLogGuard($pdo,$plan['rooms']):[];
    if(!$changes&&$logs===$capture['logs'])return null;
    $row=$changes[0]['before']??$changes[0]['after']??[];
    $label=$row['room_number']??$row['name']??$row['request_type']??$row['title']??$row['setting_key']??'';
    if($label!=='')$plan['message'].=' · '.mb_substr(str_replace('_',' ',(string)$label),0,64);
    return ['actor'=>(int)$_SESSION['user_id'],'expires'=>microtime(true)+ADMIN_UNDO_SECONDS,'message'=>$plan['message'],
        'changes'=>$changes,'rooms'=>$plan['rooms'],'room_guard'=>adminUndoRoomGuard($pdo,$plan['rooms']),
        'logs'=>$logs,'previous_logs'=>$capture['logs'],'plan'=>$plan];
}
function adminUndoFailure(string $message,string $page,bool $json): void {
    if($json){http_response_code(409);header('Content-Type: application/json');echo json_encode(['success'=>false,'error'=>$message,'message'=>$message]);}
    else{$_SESSION['admin_undo_error']=$message;header('Location: '.$page,true,303);}
}
function adminUndoResetIdentity(array $capture): void {
    foreach($capture['plan']['scopes'] as $i=>$scope){
        if($scope['table']!=='reserva_users')continue;
        foreach($capture['before'][$i] as $row){$_SESSION['name']=$row['name'];$_SESSION['phone']=$row['phone'];}
    }
}
function adminUndoWatch(PDO $pdo,string $page): void {
    if(($_SERVER['REQUEST_METHOD']??'')!=='POST')return;
    $json=in_array($page,['housekeeping.php','ajax_request_action.php'],true)||!empty($_POST['ajax'])||in_array($_POST['action']??'',['set_front_photo','delete_photo','set_theme'],true);
    try{
        $plan=adminUndoPlan($page,$_POST);if(!$plan)return;
        $csrf=$_SERVER['HTTP_X_ADMIN_UNDO_CSRF']??$_POST['admin_undo_csrf']??'';
        if(!is_string($csrf)||!hash_equals(adminUndoCsrf(),$csrf))throw new RuntimeException('Your form expired. Refresh the page and try again.');
        if($page==='settings.php')unset($_SESSION['admin_notice'],$_SESSION['admin_error']);
        $pdo->beginTransaction();
        $capture=adminUndoCapture($pdo,$plan);
        if($plan['deleting'])adminUndoSafeDelete($pdo,...$plan['deleting']);
    }catch(Throwable $e){if($pdo->inTransaction())$pdo->rollBack();adminUndoFailure($e instanceof PDOException?'The change could not be saved. Please try again.':$e->getMessage(),$page,$json);exit;}
    // Existing controllers still own validation and response shape. Commit only successful responses.
    ob_start(static function(string $output) use($pdo,$capture,$page,$json):string {
        $data=json_decode($output,true);$success=is_array($data)&&($data['success']??false)===true;
        foreach(headers_list() as $header){if(stripos($header,'Location:')===0){$url=parse_url(trim(substr($header,9)));parse_str($url['query']??'',$query);$success=!isset($query['error'])&&(isset($query['msg'])||($page==='settings.php'&&!empty($_SESSION['admin_notice'])&&empty($_SESSION['admin_error'])));}}
        $fatal=error_get_last();if($fatal&&in_array($fatal['type'],[E_ERROR,E_PARSE,E_CORE_ERROR,E_COMPILE_ERROR],true))$success=false;
        if(!$success||http_response_code()>=400){if($pdo->inTransaction())$pdo->rollBack();adminUndoResetIdentity($capture);return $output;}
        try{
            if(!$pdo->inTransaction())throw new RuntimeException('The change could not be safely recorded.');
            $entry=adminUndoRecord($pdo,$capture);$pdo->commit();
            if($entry){
                adminUndoClean();$token=bin2hex(random_bytes(24));$_SESSION['admin_undo'][$token]=$entry;
                while(count($_SESSION['admin_undo'])>20)array_shift($_SESSION['admin_undo']);
                if(is_array($data)){$data['undo']=adminUndoPublic($token,$entry);return json_encode($data,JSON_UNESCAPED_UNICODE);}
            }
            return $output;
        }catch(Throwable $e){
            if($pdo->inTransaction())$pdo->rollBack();adminUndoResetIdentity($capture);error_log('Admin undo capture failed: '.$e->getMessage());
            if($json){http_response_code(500);return json_encode(['success'=>false,'error'=>'The change could not be saved. Please try again.','message'=>'The change could not be saved. Please try again.']);}
            $_SESSION['admin_undo_error']='The change could not be saved. Please try again.';header('Location: '.$page,true,303);return '';
        }
    });
    $level=ob_get_level();
    register_shutdown_function(static function() use($level):void { if(ob_get_level()===$level)ob_end_flush(); });
}
function adminUndoApply(PDO $pdo,string $token): array {
    adminUndoClean();$entry=$_SESSION['admin_undo'][$token]??null;
    if(!$entry||(int)$entry['actor']!==(int)($_SESSION['user_id']??0))throw new RuntimeException('Undo has expired or is no longer available.');
    $pdo->beginTransaction();
    try{
        // Same room-first lock order used by booking and check-in services.
        foreach($entry['rooms'] as $id){$q=$pdo->prepare('SELECT id FROM reserva_rooms WHERE id=? FOR UPDATE');$q->execute([$id]);}
        if(adminUndoRoomGuard($pdo,$entry['rooms'])!==$entry['room_guard'])throw new RuntimeException('A booking changed for this room. Refresh the page before making another change.');
        if($entry['logs']&&adminUndoLogGuard($pdo,$entry['rooms'])!==$entry['logs'])throw new RuntimeException('Housekeeping changed again. The newer work has been kept.');
        foreach($entry['changes'] as $change){
            $rows=adminUndoRows($pdo,adminUndoScope($change['table'],$change['key'],[$change['id']],$change['table']==='reserva_users'?['id','name','phone','theme_pref']:[]));
            if(($rows[(string)$change['id']]??null)!==$change['after'])throw new RuntimeException('This record changed again. The newer change has been kept.');
            $uniqueColumn=['reserva_rooms'=>'room_number','reserva_promotions'=>'code'][$change['table']]??null;
            if($uniqueColumn&&$change['before']&&($change['before'][$uniqueColumn]??null)!==($change['after'][$uniqueColumn]??null)){
                $q=$pdo->prepare('SELECT id FROM '.adminUndoIdentifier($change['table']).' WHERE '.adminUndoIdentifier($uniqueColumn).'=? AND id<>? LIMIT 1 FOR UPDATE');
                $q->execute([$change['before'][$uniqueColumn],$change['id']]);
                if($q->fetchColumn())throw new RuntimeException('That room number or promotion code is now used by another record. The newer record has been kept.');
            }
        }
        if($entry['expires']<=microtime(true))throw new RuntimeException('Undo has expired.');
        // Parents are restored before children; child insertions are removed before their parent.
        foreach(array_reverse($entry['changes']) as $change){if($change['before']===null){$q=$pdo->prepare('DELETE FROM '.adminUndoIdentifier($change['table']).' WHERE '.adminUndoIdentifier($change['key']).'=?');$q->execute([$change['id']]);}}
        $theme=null;$profile=null;
        foreach($entry['changes'] as $change){
            $before=$change['before'];$after=$change['after'];if($before===null)continue;
            if($after===null){
                $q=$pdo->prepare('INSERT INTO '.adminUndoIdentifier($change['table']).' ('.implode(',',array_map('adminUndoIdentifier',array_keys($before))).') VALUES ('.implode(',',array_fill(0,count($before),'?')).')');$q->execute(array_values($before));
            }else{
                $values=[];foreach($before as $column=>$value){if($column!==$change['key']&&$column!=='updated_at'&&$column!=='created_at'&&$value!==($after[$column]??null))$values[$column]=$value;}
                if($values){$q=$pdo->prepare('UPDATE '.adminUndoIdentifier($change['table']).' SET '.implode(',',array_map(static fn($column)=>adminUndoIdentifier($column).'=?',array_keys($values))).' WHERE '.adminUndoIdentifier($change['key']).'=?');$q->execute(array_merge(array_values($values),[$change['id']]));}
            }
            if($change['table']==='reserva_users'){
                $profile=$before;
                if(($before['theme_pref']??null)!==($after['theme_pref']??null))$theme=$before['theme_pref'];
            }
            if($change['table']==='reserva_guest_requests'&&$after&&($before['status']??null)!==($after['status']??null)){
                $pdo->prepare("INSERT INTO reserva_notifications(user_id,target_role,reservation_id,message,type)VALUES(?,'user',?,?,'confirmation')")->execute([$before['user_id'],$before['reservation_id'],'Staff corrected your request status to '.str_replace('_',' ',$before['status']).'.']);
            }
        }
        foreach($entry['logs'] as $room=>$latest){
            $previous=$entry['previous_logs'][$room]??null;
            $beforeRoom=null;foreach($entry['changes'] as $change)if($change['table']==='reserva_rooms'&&(string)$change['id']===(string)$room)$beforeRoom=$change['before'];
            $status=$beforeRoom['housekeeping_status']??$previous['status']??$latest['status']??'clean';
            $note=$entry['plan']['action']==='save_note'?($previous['notes']??''):'Undo: '.$entry['message'];
            $pdo->prepare('INSERT INTO reserva_housekeeping(room_id,updated_by,old_status,status,notes)VALUES(?,?,?,?,?)')->execute([$room,$entry['actor'],$latest['status']??$status,$status,$note]);
        }
        $hasAudit=$pdo->query("SHOW TABLES LIKE 'reserva_admin_audit'")->fetchColumn();
        if($hasAudit)$pdo->prepare('INSERT INTO reserva_admin_audit(user_id,event,changes_json,ip_address)VALUES(?,?,?,?)')->execute([$entry['actor'],'admin_undo',json_encode(['page'=>$entry['plan']['page'],'action'=>$entry['plan']['action'],'records'=>array_map(static fn($c)=>[$c['table'],$c['id']],$entry['changes'])]),substr($_SERVER['REMOTE_ADDR']??'CLI',0,45)]);
        $pdo->commit();unset($_SESSION['admin_undo'][$token]);
        if($profile){$_SESSION['name']=$profile['name'];$_SESSION['phone']=$profile['phone'];}
        return ['success'=>true,'message'=>'Change undone.','theme'=>$theme];
    }catch(Throwable $e){if($pdo->inTransaction())$pdo->rollBack();throw $e;}
}
