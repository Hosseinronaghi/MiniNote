<?php
function today_capture(PDO $db,int $uid,array $quick): void {
    echo '<header class="day-heading"><h1>امروز</h1><span>'.e(jalali_today_label()).'</span></header>';
    echo '<section class="capture">';
    if(module_user_can($db,$uid,'inbox','create')&&module_user_can($db,$uid,'inbox','view')){
        $q=$db->prepare("SELECT count(*) FROM inbox_items WHERE user_id=? AND status='new'");$q->execute([$uid]);
        echo '<form method="post" class="day-entry">'.csrf_field().'<input type="hidden" name="action" value="save_inbox_item"><input type="hidden" name="today_capture" value="1"><label for="capture-text">ثبت سریع</label><textarea id="capture-text" name="body" rows="2" placeholder="یک فکر، پیوند یا کاری که نباید فراموش شود…" required maxlength="10000"></textarea><div><button class="btn primary">ثبت در صندوق</button><a href="'.url('inbox').'">'.fa_digits($q->fetchColumn()).' مورد در انتظار بررسی</a></div></form>';
    }
    if($quick)echo '<nav aria-label="ساخت سریع" class="day-shortcuts">'.implode('',$quick).'</nav>';
    echo '</section>';
}
function today_agenda(array $items,string $today): void {
    $groups=['گذشته'=>[],'امروز'=>[]];
    foreach($items as $row)$groups[substr($row['reminder_at'],0,10)<$today?'گذشته':'امروز'][]=$row;
    echo '<section class="day-agenda"><h2>برنامهٔ روز</h2>';
    if(!$items)echo '<p class="muted">برای امروز یادآوری ثبت نشده است.</p>';
    foreach($groups as $label=>$rows){
        if(!$rows)continue;
        $truncated=count($rows)>20;
        $rows=array_slice($rows,0,20);
        echo '<h3>'.($label==='گذشته'?'عقب‌افتاده':'امروز').' · '.fa_digits(count($rows)).($truncated?' یا بیشتر':'').'</h3>';
        foreach($rows as $i=>$r){
            if($i===4)echo '<details><summary>'.fa_digits(count($rows)-4).' مورد دیگر</summary>';
            [$page,$id,$context]=match($r['_kind']){
                'stage'=>['project',$r['project_id'],$r['project_title']],
                'item'=>['checklist',$r['checklist_id'],$r['checklist_title']],
                'project'=>['project',$r['id'],'پروژه'],
                default=>['checklist',$r['id'],'چک‌لیست']
            };
            $time=substr($r['reminder_at'],11,5);
            echo '<a class="day-task" href="'.e(url($page,['id'=>$id])).'"><time dir="ltr">'.e(fa_digits($time)).($label==='گذشته'?'<small>'.e(fa_digits(jalali_date_only($r['reminder_at']))).'</small>':'').'</time><span><b>'.e($r['title']).'</b><small>'.e($context).'</small></span></a>';
        }
        if(count($rows)>4)echo '</details>';
        if($truncated)echo '<p class="muted">فقط ۲۰ یادآوری اول نمایش داده شده است.</p>';
    }
    echo '</section>';
}
