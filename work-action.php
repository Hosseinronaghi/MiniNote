<?php
require __DIR__.'/app/bootstrap.php';
if(($_SERVER['REQUEST_METHOD']??'')!=='POST'){http_response_code(405);exit;}
verify_csrf();
if(isset($_POST['unlock'])){
    $q=$db->prepare("SELECT * FROM work_publications WHERE id=? AND status='password'");$q->execute([(int)$_POST['unlock']]);$p=$q->fetch();
    if(!$p||!work_publication_entity($db,$p)){http_response_code(404);exit;}
    $subject=(string)$p['id'];
    if(security_attempt_limited($db,$config,'work-unlock',$subject)){flash('تلاش بیش از حد؛ بعداً دوباره امتحان کنید.','error');redirect(work_url($p['slug']));}
    $pw=is_string($_POST['password']??null)?$_POST['password']:'';
    $ok=strlen($pw)<=256&&password_verify($pw,$p['password_hash']);
    security_record_attempt($db,$config,'work-unlock',$subject,$ok);
    if($ok){
        $_SESSION['work_publication_access'][$p['id']]=['until'=>time()+3600,'hash'=>hash('sha256',$p['password_hash'])];
        $_SESSION['work_publication_access']=array_slice($_SESSION['work_publication_access'],-50,null,true);
    }else flash('رمز درست نیست.','error');
    redirect(work_url($p['slug']));
}
$u=require_auth();$uid=(int)$u['id'];
$read=static fn(string $k): string=>is_string($_POST[$k]??null)?trim($_POST[$k]):'';
$action=$read('op');$kind=$read('kind');$id=(int)$read('id');$note=(int)$read('note');
$back=url('media-library');$moved=null;
try{
    if(in_array($action,['publish','attach','detach'],true)&&($kind==='note'||$note>0)){
        $note=$note?:$id;$back=url('note',['id'=>$note]);
    }
    if($action==='list-trash'){
        $map=['note'=>['notes','notes'],'checklist'=>['checklists','checklists'],'link'=>['links','links'],'favorite'=>['favorites','favorites']];
        if(!isset($map[$kind]))throw new InvalidArgumentException('نوع فهرست معتبر نیست.');
        [$module,$page]=$map[$kind];$back=url($page);
        if(!module_user_can($db,$uid,$module,'delete'))throw new InvalidArgumentException('مجوز حذف ندارید.');
        $input=$_POST['ids']??$_POST['link_ids']??[];$ids=is_array($input)?array_slice(array_unique(array_filter(array_map(static fn($v)=>is_scalar($v)?(int)$v:0,$input),static fn($i)=>$i>0)),0,100):[];
        if(!$ids)throw new InvalidArgumentException('موردی انتخاب نشده است.');
        $done=0;
        foreach($ids as $item){if($kind==='favorite'){try{$row=favorite_get($db,$uid,$item);$ok=$row&&favorite_mutate($db,$uid,['id'=>$item,'revision'=>$row['revision']],'trash');}catch(Throwable $e){$ok=false;}}else $ok=professional_trash_entity($db,$uid,$kind,$item);if($ok)$done++;}
        flash(fa_digits($done).' مورد به سطل زباله رفت؛ '.fa_digits(count($ids)-$done).' مورد انجام نشد.',$done?'success':'error');redirect($back);
    }
    db_begin_write_transaction($db);
    if($action==='save'){
        $back=$id?url('media-library',['id'=>$id]):url('media-library',['new'=>1,'kind'=>$kind==='audio'?'audio':'video']);
        if(!module_user_can($db,$uid,'files',$id?'edit':'create'))throw new InvalidArgumentException('مجوز کافی نیست.');
        $old=$id?work_media_row($db,$id,$uid):null;if($id&&!$old)throw new InvalidArgumentException('رسانه موجود نیست.');
        $title=text_substr($read('title'),0,200);$desc=text_substr($read('description'),0,5000);$transcript=text_substr($read('transcript'),0,30000);
        if($title==='')throw new InvalidArgumentException('عنوان لازم است.');
        $kind=$read('kind');if(!in_array($kind,['audio','video'],true))throw new InvalidArgumentException('نوع رسانه را انتخاب کنید.');
        $source=$read('source');$locator='';$fid=null;
        if($source==='keep'&&$old){$source=$old['source'];$locator=$old['locator'];$fid=$old['file_id'];$kind=$old['kind'];}
        elseif($source==='upload'||$source==='existing'){
            $fid=(int)$read('file_id');if($source==='upload'){
                if(!module_user_can($db,$uid,'files','create'))throw new InvalidArgumentException('اجازهٔ آپلود ندارید.');
                $f=$_FILES['media_file']??null;$tmp=(string)($f['tmp_name']??'');$size=is_uploaded_file($tmp)?(int)filesize($tmp):0;
                if(!$size||$size>effective_library_upload_limit_bytes($config))throw new InvalidArgumentException('فایل یا حجم آن معتبر نیست؛ برای فایل بزرگ از آپلود تکه‌ای «فایل‌های من» استفاده کنید.');
                $info=validate_managed_upload($tmp,safe_filename((string)$f['name']));
                if(!str_starts_with($info['mime'],$kind.'/')||!safe_inline_mime($info['mime']))throw new InvalidArgumentException('نوع فایل با صدا یا ویدیوی انتخاب‌شده سازگار نیست.');
                work_quota_check($db,$config,$uid,$size);$dir=ensure_upload_dir($config);
                $stored=bin2hex(random_bytes(18)).'.'.$info['ext'];$dest=$dir.DIRECTORY_SEPARATOR.$stored;
                if(!move_uploaded_file($tmp,$dest))throw new RuntimeException('upload failed');
                $moved=$dest;chmod($dest,0600);
                $db->prepare('INSERT INTO user_files(user_id,original_name,stored_name,file_size,file_ext,mime_type,note,created_at,updated_at) VALUES(?,?,?,?,?,?,?,?,?)')->execute([$uid,$info['name'],$stored,$size,$info['ext'],$info['mime'],'',now(),now()]);
                $fid=(int)$db->lastInsertId();
            }else{
                $q=$db->prepare('SELECT mime_type FROM user_files WHERE id=? AND user_id=?');$q->execute([$fid,$uid]);$mime=(string)$q->fetchColumn();
                if(!str_starts_with($mime,$kind.'/')||!safe_inline_mime($mime))throw new InvalidArgumentException('فایل انتخاب‌شده موجود نیست یا نوعش سازگار نیست.');
            }
            $source='file';
        }elseif(in_array($source,['auto','direct','provider','link'],true)){
            $locator=normalize_http_url($read('locator'));
            if(strlen($locator)>2048||!str_starts_with(strtolower($locator),'https://'))throw new InvalidArgumentException('نشانی HTTPS معتبر لازم است.');
            if($source==='auto'){
                $provider=work_provider($locator);
                if($provider){[$source,$locator]=$provider;$kind='video';}
                else{
                    $ext=strtolower((string)pathinfo((string)parse_url($locator,PHP_URL_PATH),PATHINFO_EXTENSION));
                    if(in_array($ext,['mp3','m4a','aac','ogg','oga','flac','wav','opus'],true)){$kind='audio';$source='direct';}
                    elseif(in_array($ext,['mp4','m4v','webm','ogv','mov','m3u8'],true)){$kind='video';$source='direct';}
                    else $source='link';
                }
            }elseif($source==='provider'){
                $provider=work_provider($locator);if(!$provider)throw new InvalidArgumentException('لینک این سرویس معتبر نیست؛ می‌توانید آن را به شکل کارت پیوند ثبت کنید.');
                [$source,$locator]=$provider;$kind='video';
            }
        }else throw new InvalidArgumentException('منبع را انتخاب کنید.');
        $captions=array_key_exists('captions_vtt',$_POST)?$read('captions_vtt'):(string)($old['captions_vtt']??'');
        if($captions!==''&&(strlen($captions)>260000||preg_match('/\A(?:\xEF\xBB\xBF)?WEBVTT(?:[ \t][^\r\n]*)?\r?\n/',$captions)!==1||!preg_match('//u',$captions)))throw new InvalidArgumentException('زیرنویس باید WebVTT معتبر و حداکثر ۲۶۰ کیلوبایت باشد.');
        if(!in_array($source,['file','direct'],true))$captions='';
        if($id)$db->prepare('UPDATE work_media SET file_id=?,kind=?,source=?,locator=?,title=?,description=?,transcript=?,captions_vtt=?,updated_at=? WHERE id=? AND user_id=?')->execute([$fid,$kind,$source,$locator,$title,$desc,$transcript,$captions,now(),$id,$uid]);
        else{$db->prepare('INSERT INTO work_media(file_id,kind,source,locator,title,description,transcript,captions_vtt,updated_at,user_id) VALUES(?,?,?,?,?,?,?,?,?,?)')->execute([$fid,$kind,$source,$locator,$title,$desc,$transcript,$captions,now(),$uid]);$id=(int)$db->lastInsertId();}
        if(isset($_POST['editor_placement'])&&module_user_can($db,$uid,'files','publish')){
            $input=work_editor_placement_input($_POST);
            if($input['status']!==''&&($input['status']!=='private'||work_publication($db,'media',$id)))
                work_save_publication($db,$uid,'media',$id,['title'=>$title],$input);
        }
        if(($noteId=(int)$read('attach_note'))>0){
            if(!module_user_can($db,$uid,'notes','edit')||!module_user_can($db,$uid,'files','view')||!owned_row($db,'notes',$noteId,$uid))
                throw new InvalidArgumentException('یادداشت برای اتصال رسانه در دسترس نیست.');
            $db->prepare('INSERT OR IGNORE INTO work_notes(note_id,media_id,position) VALUES(?,?,(SELECT COALESCE(MAX(position),-1)+1 FROM work_notes WHERE note_id=?))')->execute([$noteId,$id,$noteId]);
        }
        $back=url('media-library',['id'=>$id]);
    }elseif($action==='publish'){
        $module=['note'=>'notes','media'=>'files'][$kind]??'';
        if(!$module||!module_user_can($db,$uid,$module,'publish')||!module_user_can($db,$uid,$module,'edit'))throw new InvalidArgumentException('مجوز انتشار ندارید.');
        $entity=$kind==='note'?owned_row($db,'notes',$id,$uid):work_media_row($db,$id,$uid);
        if(!$entity)throw new InvalidArgumentException('محتوا پیدا نشد.');
        work_save_publication($db,$uid,$kind,$id,$entity,$_POST);
        if($kind==='media')$back=url('media-library',['id'=>$id]);
    }elseif($action==='attach'||$action==='detach'){
        if($action==='attach')$id=(int)$read('media_id');
        if(!module_user_can($db,$uid,'notes','edit')||!module_user_can($db,$uid,'files','view')||!owned_row($db,'notes',$note,$uid)||!work_media_row($db,$id,$uid))throw new InvalidArgumentException('یادداشت یا رسانه در دسترس نیست.');
        if($action==='attach')$db->prepare('INSERT OR IGNORE INTO work_notes(note_id,media_id,position) VALUES(?,?,(SELECT COALESCE(MAX(position),-1)+1 FROM work_notes WHERE note_id=?))')->execute([$note,$id,$note]);
        else $db->prepare('DELETE FROM work_notes WHERE note_id=? AND media_id=?')->execute([$note,$id]);
    }elseif($action==='trash'||$action==='restore'){
        if(!module_user_can($db,$uid,'files',$action==='trash'?'delete':'create'))throw new InvalidArgumentException('مجوز کافی نیست.');
        $ids=isset($_POST['ids'])&&is_array($_POST['ids'])?array_slice(array_unique(array_filter($_POST['ids'],'is_scalar')),0,100):[$id];
        $q=$db->prepare('UPDATE work_media SET deleted_at=?,updated_at=? WHERE id=? AND user_id=?');$count=0;
        foreach($ids as $item){$q->execute([$action==='trash'?now():null,now(),(int)$item,$uid]);$count+=$q->rowCount();}
        if(!$count)throw new InvalidArgumentException('موردی پیدا نشد.');
        if($action==='trash'){
            $hide=$db->prepare("UPDATE work_publications SET status='private' WHERE kind='media' AND entity_id=? AND user_id=?");
            foreach($ids as $item)$hide->execute([(int)$item,$uid]);
        }
    }else throw new InvalidArgumentException('درخواست ناشناخته است.');
    $db->commit();$moved=null;flash('تغییر ذخیره شد.');
}catch(Throwable $e){
    if($db->inTransaction())$db->rollBack();if($moved)@unlink($moved);
    if(!($e instanceof InvalidArgumentException))mininote_log_event($config,'error','Work media operation failed',['detail'=>$e->getMessage()]);
    flash($e instanceof InvalidArgumentException?$e->getMessage():'ذخیره انجام نشد؛ تغییرات اعمال نشدند.','error');
}
redirect($back);
