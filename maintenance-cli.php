<?php
if(PHP_SAPI!=='cli'){http_response_code(404);exit;}
require __DIR__.'/app/bootstrap.php';
$task=$argv[1]??'scheduled';$exitCode=0;
if(!in_array($task,['scheduled','backup','maintain','links','all'],true)){fwrite(STDERR,"Usage: php maintenance-cli.php [scheduled|backup|maintain|links|all]\n");exit(2);}
if(in_array($task,['scheduled','backup','all'],true)){$result=maintenance_backup($db,$config,$task!=='scheduled');fwrite(STDOUT,($result['ok']?'OK: ':'FAILED: ').$result['message'].PHP_EOL);if(!$result['ok'])$exitCode=1;}
if(in_array($task,['maintain','all'],true)){
    try{$count=function_exists('storage_cleanup_deleted_temp')?storage_cleanup_deleted_temp($config):0;$pruned=professional_prune_old_data($db,$config);fwrite(STDOUT,"Maintenance completed; temporary files: $count\n");}catch(Throwable $e){mininote_log_event($config,'error','Maintenance failed',['detail'=>$e->getMessage()]);fwrite(STDERR,"Maintenance failed; inspect private logs.\n");$exitCode=1;}
}
if(in_array($task,['links','all'],true)){
    $q=$db->query("SELECT id,user_id,url FROM links WHERE last_checked_at IS NULL OR last_checked_at<datetime('now','-7 day') ORDER BY COALESCE(last_checked_at,'') LIMIT 10");foreach($q->fetchAll() as $row){$result=check_link_health($row['url']);apply_link_health_result($db,(int)$row['user_id'],(int)$row['id'],$result);}fwrite(STDOUT,"Link batch completed.\n");
}
exit($exitCode);
