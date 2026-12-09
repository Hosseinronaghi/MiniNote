<?php
function favorite_tmdb_request(array $config,string $path,array $query=[]): array {
    $token=trim((string)($config['tmdb_read_token']??getenv('MININOTE_TMDB_READ_TOKEN')?:''));
    if($token==='')throw new InvalidArgumentException('برای دریافت خودکار، مدیر باید توکن خواندن TMDB را در تنظیمات سرور ثبت کند. ثبت دستی همیشه در دسترس است.');
    if(!function_exists('curl_init'))throw new InvalidArgumentException('دریافت خودکار به افزونه cURL روی هاست نیاز دارد.');
    if(!preg_match('~^/(?:search/(?:movie|tv)|find/tt\d+|(?:movie|tv)/\d+|tv/\d+/season/\d+)$~D',$path))throw new InvalidArgumentException('درخواست اطلاعات معتبر نیست.');
    $url='https://api.themoviedb.org/3'.$path.'?'.http_build_query($query);$ch=curl_init($url);$body='';
    curl_setopt_array($ch,[CURLOPT_HTTPHEADER=>['Authorization: Bearer '.$token,'Accept: application/json'],CURLOPT_RETURNTRANSFER=>false,CURLOPT_FOLLOWLOCATION=>false,CURLOPT_PROTOCOLS=>CURLPROTO_HTTPS,CURLOPT_SSL_VERIFYPEER=>true,CURLOPT_SSL_VERIFYHOST=>2,CURLOPT_CONNECTTIMEOUT=>4,CURLOPT_TIMEOUT=>12,CURLOPT_WRITEFUNCTION=>static function($ch,$chunk)use(&$body){if(strlen($body)+strlen($chunk)>2097152)return 0;$body.=$chunk;return strlen($chunk);}]);
    $ok=curl_exec($ch);$status=(int)curl_getinfo($ch,CURLINFO_HTTP_CODE);curl_close($ch);
    if($ok===false||$status!==200)throw new InvalidArgumentException($status===401?'توکن TMDB معتبر نیست؛ تنظیمات سرور را بررسی کن.':($status===429?'سرویس اطلاعات موقتاً شلوغ است؛ کمی بعد تلاش کن.':'دریافت اطلاعات از TMDB ممکن نشد؛ ثبت دستی در دسترس است.'));
    $data=json_decode($body,true);if(!is_array($data))throw new InvalidArgumentException('پاسخ سرویس اطلاعات معتبر نیست.');return $data;
}
function favorite_tmdb_locator(string $query,string $kind): array {
    $query=trim($query);if(!in_array($kind,['movie','tv'],true))throw new InvalidArgumentException('نوع فیلم یا سریال را انتخاب کن.');
    if(preg_match('/^tt\d{5,12}$/D',$query))return ['find','/find/'.$query,['external_source'=>'imdb_id']];
    if(preg_match('~^https?://~i',$query)){
        $p=parse_url($query);$host=strtolower((string)($p['host']??''));$path=(string)($p['path']??'');
        if(in_array($host,['imdb.com','www.imdb.com','m.imdb.com'],true)&&preg_match('~^/title/(tt\d{5,12})(?:/|$)~',$path,$m))return ['find','/find/'.$m[1],['external_source'=>'imdb_id']];
        if(in_array($host,['themoviedb.org','www.themoviedb.org'],true)&&preg_match('~^/(movie|tv)/(\d+)(?:[-/]|$)~',$path,$m)){if($m[1]!==$kind)throw new InvalidArgumentException('نوع انتخابی با لینک متفاوت است.');return ['detail','/'.$kind.'/'.$m[2],[]];}
        throw new InvalidArgumentException('لینک معتبر عنوان IMDb یا TMDB وارد کن.');
    }
    if($query===''||text_len($query)>300)throw new InvalidArgumentException('نام اثر یا لینک را وارد کن.');return ['search','/search/'.$kind,['query'=>$query,'include_adult'=>'false']];
}
function favorite_tmdb_card(array $r,string $kind): array {
    $path=(string)($r['poster_path']??'');return ['id'=>(int)($r['id']??0),'kind'=>$kind,'title'=>(string)($r['title']??$r['name']??''),'original_title'=>(string)($r['original_title']??$r['original_name']??''),'year'=>substr((string)($r['release_date']??$r['first_air_date']??''),0,4),'poster_url'=>preg_match('~^/[a-zA-Z0-9._-]+$~D',$path)?'https://image.tmdb.org/t/p/w342'.$path:'','summary'=>(string)($r['overview']??'')];
}
function favorite_tmdb_search(array $config,string $query,string $kind): array {
    [$mode,$path,$params]=favorite_tmdb_locator($query,$kind);$r=favorite_tmdb_request($config,$path,$params+['language'=>'fa-IR']);
    $rows=match($mode){'detail'=>[$r],'find'=>$r[$kind==='movie'?'movie_results':'tv_results']??[],default=>$r['results']??[]};
    return array_map(fn($v)=>favorite_tmdb_card($v,$kind),array_slice($rows,0,12));
}
function favorite_tmdb_detail(array $config,int $id,string $kind): array {
    if($id<1||!in_array($kind,['movie','tv'],true))throw new InvalidArgumentException('شناسه اثر معتبر نیست.');
    $r=favorite_tmdb_request($config,'/'.$kind.'/'.$id,['language'=>'fa-IR','append_to_response'=>'credits,external_ids']);$out=favorite_tmdb_card($r,$kind);
    $crew=$r['credits']['crew']??[];$directors=array_filter($crew,fn($v)=>($v['job']??'')==='Director');if($kind==='tv')$directors=$r['created_by']??[];
    $out['director']=implode('، ',array_column($directors,'name'));$out['cast']=implode('، ',array_column(array_slice($r['credits']['cast']??[],0,10),'name'));$out['genres']=implode('، ',array_column($r['genres']??[],'name'));
    $imdb=(string)($r['imdb_id']??$r['external_ids']['imdb_id']??'');$out['imdb_id']=preg_match('/^tt\d+$/D',$imdb)?$imdb:'';
    $out['tmdb_id']=(string)$id;$out['tmdb_rating']=(string)($r['vote_average']??'');$out['links']='https://www.themoviedb.org/'.$kind.'/'.$id.($out['imdb_id']!==''?"\nhttps://www.imdb.com/title/".$out['imdb_id'].'/':'');return $out;
}
function favorite_metadata_action(PDO $db,int $uid,array $config,array $data): void {
    $action=(string)($data['action']??'');if(!in_array($action,['favorite_metadata_search','favorite_metadata_detail','favorite_metadata_season'],true))return;
    action_require_module($db,$uid,'favorites','view');$ability=(int)($data['favorite_id']??0)>0?'edit':'create';action_require_module($db,$uid,'favorites',$ability);
    if((int)($data['favorite_id']??0)>0&&!favorite_get($db,$uid,(int)$data['favorite_id']))action_json(['ok'=>false,'error'=>'دسترسی مجاز نیست.'],403);
    if(security_attempt_limited($db,$config,'favorite_metadata',(string)$uid,30,100,600))action_json(['ok'=>false,'error'=>'درخواست‌ها زیاد شده؛ کمی بعد تلاش کن.'],429);security_record_attempt($db,$config,'favorite_metadata',(string)$uid,false);
    try{if($action==='favorite_metadata_season'){$favorite=favorite_get($db,$uid,(int)($data['favorite_id']??0));$details=$favorite?(json_decode($favorite['details_json'],true)?:[]):[];$tmdb=(string)($details['tmdb_id']??'');$season=filter_var($data['season']??null,FILTER_VALIDATE_INT);if(!$favorite||$favorite['kind']!=='tv'||!preg_match('/^[1-9]\d*$/D',$tmdb)||$season===false||$season<0||$season>999)throw new InvalidArgumentException('سریال، شناسه TMDB و فصل معتبر لازم است.');$result=favorite_tmdb_request($config,'/tv/'.$tmdb.'/season/'.$season,['language'=>'fa-IR']);action_json(['ok'=>true,'season'=>['number'=>$season,'title'=>(string)($result['name']??''),'episodes'=>count($result['episodes']??[])]]);}$kind=favorite_text($data,'kind',10);$out=$action==='favorite_metadata_search'?['results'=>favorite_tmdb_search($config,favorite_text($data,'query',500),$kind)]:['metadata'=>favorite_tmdb_detail($config,(int)($data['id']??0),$kind)];action_json(['ok'=>true]+$out);}
    catch(Throwable $e){if(!$e instanceof InvalidArgumentException)mininote_log_event($config,'error','Favorite metadata failed',['detail'=>$e->getMessage()]);action_json(['ok'=>false,'error'=>$e instanceof InvalidArgumentException?$e->getMessage():'دریافت اطلاعات انجام نشد.'],422);}
}
