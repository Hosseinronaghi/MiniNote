<?php
const NOTE_HTML_INPUT_LIMIT = 8388608;
const NOTE_HTML_OUTPUT_LIMIT = 12582912;

function note_html_schema(PDO $db): void
{
    $db->exec('CREATE TABLE IF NOT EXISTS note_html_documents (
        note_id INTEGER PRIMARY KEY REFERENCES notes(id) ON DELETE CASCADE,
        filename TEXT NOT NULL, markup TEXT NOT NULL, updated_at TEXT NOT NULL
    )');
}

function note_html_utf8(string $text): string
{
    $text=preg_replace('/^\xEF\xBB\xBF/','',$text) ?? $text;
    if(str_contains($text,"\0") || preg_match('//u',$text)!==1)
        throw new InvalidArgumentException('فایل HTML و CSS باید با رمزگذاری UTF-8 ذخیره شده باشند.');
    return $text;
}

function note_html_upload(array $file, array $config, bool $editable): array
{
    $path=is_string($file['tmp_name']??null)?$file['tmp_name']:'';
    if(($file['error']??null)!==UPLOAD_ERR_OK || !is_uploaded_file($path) ||
       !($size=filesize($path)) || $size>min(NOTE_HTML_INPUT_LIMIT,effective_library_upload_limit_bytes($config)))
        throw new InvalidArgumentException('فایل بارگذاری نشد یا حجم آن بیشتر از حد مجاز است.');
    $name=safe_filename((string)($file['name']??''));
    $ext=strtolower(pathinfo($name,PATHINFO_EXTENSION));
    if(in_array($ext,['html','htm'],true)){
        $files=[$name=>(string)file_get_contents($path)];$entry=$name;
    }elseif($ext==='zip'){
        [$entry,$files]=note_html_zip($path);
    }else throw new InvalidArgumentException('فایل باید HTML، HTM یا ZIP باشد.');
    return [$name,note_html_compile($entry,$files,$editable)];
}

function note_html_zip(string $path): array
{
    if(!class_exists(ZipArchive::class))throw new InvalidArgumentException('برای باز کردن ZIP، افزونهٔ ZipArchive روی سرور لازم است.');
    $zip=new ZipArchive();
    if($zip->open($path,ZipArchive::RDONLY)!==true)throw new InvalidArgumentException('فایل ZIP خوانده نشد.');
    try{
        if($zip->numFiles>160)throw new InvalidArgumentException('بستهٔ ZIP بیش از ۱۶۰ ورودی دارد.');
        $size=0;$files=[];$pages=[];
        for($i=0;$i<$zip->numFiles;$i++){
            $s=$zip->statIndex($i);$name=$s['name']??'';
            if($name==='' || strlen($name)>512 || preg_match('~(^/|[[:cntrl:]\\\\:]|(?:^|/)\.{1,2}(?:/|$)|//)~',$name))
                throw new InvalidArgumentException('مسیر یکی از فایل‌های ZIP معتبر نیست.');
            if(str_ends_with($name,'/'))continue;
            if($zip->getExternalAttributesIndex($i,$system,$attr)&&$system===ZipArchive::OPSYS_UNIX&&(($attr>>16)&0170000)===0120000)
                throw new InvalidArgumentException('بسته نباید پیوند نمادین داشته باشد.');
            if(str_starts_with($name,'__MACOSX/')||str_starts_with(basename($name),'.'))continue;
            $ext=strtolower(pathinfo($name,PATHINFO_EXTENSION));
            if(!in_array($ext,['html','htm','css','jpg','jpeg','png','gif','webp','avif','ico','svg','woff','woff2','ttf','otf'],true))continue;
            $bytes=(int)($s['size']??-1);
            if($bytes<0||isset($files[$name])||($size+=$bytes)>NOTE_HTML_INPUT_LIMIT)
                throw new InvalidArgumentException('اندازه یا نام فایل‌های درون بسته معتبر نیست.');
            $data=$zip->getFromIndex($i,max(1,$bytes));
            if($data===false||strlen($data)!==$bytes)throw new InvalidArgumentException('خواندن یکی از فایل‌های بسته ناموفق بود.');
            $files[$name]=$data;
            if(in_array($ext,['html','htm'],true))$pages[]=$name;
        }
        if(!$pages)throw new InvalidArgumentException('فایل HTML در ZIP پیدا نشد.');
        if(count($pages)===1)return [$pages[0],$files];
        $indexes=array_values(array_filter($pages,static fn($p)=>in_array(strtolower(basename($p)),['index.html','index.htm'],true)));
        if($indexes){
            usort($indexes,static fn($a,$b)=>substr_count($a,'/')<=>substr_count($b,'/'));
            if(count($indexes)===1||substr_count($indexes[0],'/')<substr_count($indexes[1],'/'))return [$indexes[0],$files];
        }
        throw new InvalidArgumentException('بسته چند صفحه دارد. صفحهٔ اصلی را با نام index.html در ریشهٔ ZIP بگذارید.');
    }finally{$zip->close();}
}

function note_html_asset_path(string $value,string $from): ?string
{
    $value=rawurldecode(preg_split('/[?#]/',trim($value),2)[0]);
    if($value===''||str_starts_with($value,'//')||preg_match('~[[:cntrl:]\\\\:]~',$value))return null;
    $parts=!str_starts_with($value,'/')&&str_contains($from,'/')?explode('/',dirname($from)):[];
    foreach(explode('/',trim($value,'/')) as $part){
        if($part===''||$part==='.')continue;
        if($part==='..'){if(!$parts)return null;array_pop($parts);}
        else $parts[]=$part;
    }
    return implode('/',$parts);
}

function note_html_compile(string $entry,array $files,bool $editable): string
{
    if(!class_exists(DOMDocument::class))throw new InvalidArgumentException('برای ورود HTML، افزونهٔ DOM روی سرور لازم است.');
    $html=note_html_utf8($files[$entry]);
    if($html===''||strlen($html)>2097152)throw new InvalidArgumentException('صفحهٔ HTML باید غیرخالی و حداکثر ۲ مگابایت باشد.');
    $dom=new DOMDocument('1.0','UTF-8');
    if(!$dom->loadHTML('<?xml encoding="UTF-8">'.$html,LIBXML_NONET|LIBXML_NOERROR|LIBXML_NOWARNING|LIBXML_COMPACT))
        throw new InvalidArgumentException('خواندن فایل HTML ناموفق بود.');
    $body=$dom->getElementsByTagName('body')->item(0);
    if(!$body){
        $root=$dom->documentElement;
        if(!$root||strtolower($root->tagName)!=='html')throw new InvalidArgumentException('بدنهٔ قابل نمایش در فایل پیدا نشد.');
        $body=$dom->createElement('body');
        foreach(iterator_to_array($root->childNodes) as $node){
            if($node instanceof DOMElement&&in_array(strtolower($node->tagName),['head','style','title','meta','link','base'],true))continue;
            $body->appendChild($node);
        }
        $root->appendChild($body);
    }
    if($parsedHead=$dom->getElementsByTagName('head')->item(0)){
        $first=$body->firstChild;
        foreach(iterator_to_array($parsedHead->childNodes) as $node){
            if($node instanceof DOMElement&&!in_array(strtolower($node->tagName),['title','meta','link','style','base','script','noscript'],true))
                $body->insertBefore($node,$first);
        }
    }
    if($editable){
        $result=note_html_editable($body);
        if(trim(strip_tags($result))==='')throw new InvalidArgumentException('متن قابل ورود پیدا نشد؛ برای نمایش تصویر و طرح، حالت حفظ ظاهر را انتخاب کنید.');
        return $result;
    }
    $used=0;
    $asset=static function(string $value,string $from)use($files,&$used): string {
        if(preg_match('~^data:(?:image/(?:png|jpeg|gif|webp|avif|svg\+xml|x-icon)|font/(?:woff2?|ttf|otf)|application/(?:font-woff|octet-stream));base64,[A-Za-z0-9+/=\s]+$~iD',$value)){
            $ref=preg_replace('/\s+/','',$value);
        }else{
            $name=note_html_asset_path($value,$from);
            if(!isset($files[$name]))return '';
            $ext=strtolower(pathinfo($name,PATHINFO_EXTENSION));
            $mime=match($ext){'png'=>'image/png','jpg','jpeg'=>'image/jpeg','gif'=>'image/gif','webp'=>'image/webp','avif'=>'image/avif','ico'=>'image/x-icon','svg'=>'image/svg+xml','woff'=>'font/woff','woff2'=>'font/woff2','ttf'=>'font/ttf','otf'=>'font/otf',default=>''};
            if($mime==='')return '';
            $ref='data:'.$mime.';base64,'.base64_encode($files[$name]);
        }
        if(($used+=strlen($ref))>NOTE_HTML_OUTPUT_LIMIT)throw new InvalidArgumentException('حجم تصویرها و فونت‌های استفاده‌شده بیش از حد مجاز است.');
        return $ref;
    };
    $cssVisits=0;$cssWork=0;
    $css=static function(string $source,string $from,array $trail=[])use($asset,$files,&$css,&$cssVisits,&$cssWork): string {
        if((strtolower(pathinfo($from,PATHINFO_EXTENSION))==='css'&&++$cssVisits>160)||count($trail)>12)
            throw new InvalidArgumentException('تعداد یا عمق فایل‌های CSS بیش از حد مجاز است.');
        if(($cssWork+=strlen($source))>NOTE_HTML_OUTPUT_LIMIT)throw new InvalidArgumentException('حجم CSS بسته بیش از حد مجاز است.');
        $source=note_html_utf8($source);
        $source=preg_replace_callback('~@import\s+(?:url\(\s*)?(?:"([^"]+)"|\'([^\']+)\'|([^\s;)]+))\s*\)?([^;]*);~i',static function(array $m)use($from,$trail,$files,&$css): string {
            $value=($m[1]??'')!==''?$m[1]:(($m[2]??'')!==''?$m[2]:$m[3]);
            $path=note_html_asset_path($value,$from);
            if(!isset($files[$path])||in_array($path,[$from,...$trail],true)||strtolower(pathinfo($path,PATHINFO_EXTENSION))!=='css')return '';
            $child=$css($files[$path],$path,[$from,...$trail]);
            $media=trim($m[4]??'');
            return $media===''?$child:'@media '.$media.'{'.$child.'}';
        },$source)??'';
        $source=preg_replace_callback('~\burl\(\s*(?:"([^"]*)"|\'([^\']*)\'|([^()]*?))\s*\)~i',static function(array $m)use($asset,$from): string {
            $value=trim(($m[1]??'')!==''?$m[1]:(($m[2]??'')!==''?$m[2]:($m[3]??'')));
            if(str_starts_with($value,'#')&&preg_match('/^#[a-zA-Z0-9_-]+$/D',$value))return 'url("'.$value.'")';
            if(str_starts_with($value,'data:'))return $m[0];
            $ref=$asset($value,$from);
            return 'url("'.($ref!==''?$ref:'data:,').'")';
        },$source)??'';
        return str_ireplace('</style','< /style',$source);
    };
    $styleBytes=0;
    foreach(iterator_to_array($dom->getElementsByTagName('*')) as $node){
        $tag=strtolower($node->tagName);
        if($tag==='link' && strtolower(trim($node->getAttribute('rel')))==='stylesheet'){
            $name=note_html_asset_path($node->getAttribute('href'),$entry);
            if(isset($files[$name])&&strtolower(pathinfo($name,PATHINFO_EXTENSION))==='css'){
                $style=$dom->createElement('style');$style->appendChild($dom->createTextNode($css($files[$name],$name)));
                if(($styleBytes+=strlen($style->textContent))>NOTE_HTML_OUTPUT_LIMIT)throw new InvalidArgumentException('حجم CSS بسته بیش از حد مجاز است.');
                if($node->hasAttribute('media'))$style->setAttribute('media',$node->getAttribute('media'));
                $node->parentNode->replaceChild($style,$node);
                continue;
            }
        }
        if(in_array($tag,['head','html','body'],true)){
            // Keep the document structure; the charset and viewport are inserted below.
        }elseif(in_array($tag,['script','noscript','iframe','frame','frameset','object','embed','template','form','input','button','textarea','select','meta','base','link','audio','video','track','portal'],true)){
            $node->parentNode?->removeChild($node);continue;
        }
        foreach(iterator_to_array($node->attributes) as $attr){
            $key=strtolower($attr->name);$value=$attr->value;
            if($key==='style')$node->setAttribute('style',$css($value,$entry));
            elseif($tag==='img'&&$key==='src'){
                $ref=$asset($value,$entry);
                if($ref!=='')$node->setAttribute('src',$ref);else $node->removeAttributeNode($attr);
            }elseif(($tag==='a'||$tag==='use') && $key==='href' && str_starts_with($value,'#'))continue;
            elseif(!preg_match('/^(?:class|id|title|lang|dir|role|alt|width|height|colspan|rowspan|start|value|open|name|media|disabled|hidden|align|valign|scope|data-[a-z0-9_-]+|aria-[a-z0-9_-]+|viewbox|d|fill|stroke|stroke-width|points|cx|cy|r|rx|ry|x|y|x1|y1|x2|y2|transform|preserveaspectratio)$/Di',$key))
                $node->removeAttributeNode($attr);
        }
        if($tag==='style'){
            $new=$css($node->textContent,$entry);
            if(($styleBytes+=strlen($new))>NOTE_HTML_OUTPUT_LIMIT)throw new InvalidArgumentException('حجم CSS بسته بیش از حد مجاز است.');
            $node->textContent=$new;
        }
    }
    $root=$dom->documentElement;$head=$dom->getElementsByTagName('head')->item(0);
    if(!$head){$head=$dom->createElement('head');$root->insertBefore($head,$root->firstChild);}
    $viewport=$dom->createElement('meta');$viewport->setAttribute('name','viewport');$viewport->setAttribute('content','width=device-width, initial-scale=1');
    $charset=$dom->createElement('meta');$charset->setAttribute('charset','utf-8');
    $head->insertBefore($viewport,$head->firstChild);$head->insertBefore($charset,$head->firstChild);
    $out='<!doctype html>'.$dom->saveHTML($root);
    if(strlen($out)>NOTE_HTML_OUTPUT_LIMIT)throw new InvalidArgumentException('حجم خروجی HTML بیشتر از حد مجاز است.');
    return $out;
}

function note_html_editable(DOMNode $node): string
{
    if($node instanceof DOMText)return e($node->nodeValue);
    if(!($node instanceof DOMElement))return '';
    $tag=strtolower($node->tagName);
    if(in_array($tag,['script','style','head','template','noscript','iframe','object','embed'],true))return '';
    $body='';
    foreach($node->childNodes as $child)$body.=note_html_editable($child);
    if($tag==='a'){
        $href=normalize_http_url($node->getAttribute('href'));
        return $href!==''?'<a href="'.e($href).'">'.$body.'</a>':$body;
    }
    if($tag==='br')return '<br>';
    if($tag==='img')return e($node->getAttribute('alt'));
    if($tag==='h1')$tag='h2';
    if(in_array($tag,['h4','h5','h6'],true))$tag='h3';
    if(in_array($tag,['p','strong','b','em','i','u','h2','h3','ul','ol','li','blockquote'],true))return '<'.$tag.'>'.$body.'</'.$tag.'>';
    if(in_array($tag,['article','section','div','header','footer','tr'],true))return '<br>'.$body.'<br>';
    if(in_array($tag,['td','th'],true))return $body.' ';
    return $body;
}

function note_html_inline(string $markup): string
{
    if(!class_exists(DOMDocument::class))return '';
    $dom=new DOMDocument('1.0','UTF-8');
    if(!$dom->loadHTML('<?xml encoding="UTF-8">'.$markup,LIBXML_NONET|LIBXML_NOERROR|LIBXML_NOWARNING|LIBXML_COMPACT))return '';
    $body=$dom->getElementsByTagName('body')->item(0);
    if(!$body)return '';
    // A shadow root keeps article selectors away from MiniNote. Only document tags
    // and inert attributes are emitted; source markup is never embedded verbatim.
    $allowed=array_fill_keys(explode(' ','article section main header footer aside nav div p span h1 h2 h3 h4 h5 h6 small strong b em i u s mark sub sup abbr time cite q blockquote br hr wbr a img figure figcaption picture ul ol li dl dt dd table caption colgroup col thead tbody tfoot tr th td pre code kbd samp details summary address svg g path rect circle ellipse line polyline polygon defs lineargradient radialgradient stop text tspan use'),true);
    $attrs='~^(?:id|class|title|lang|dir|role|alt|width|height|colspan|rowspan|start|value|open|hidden|align|valign|scope|media|data-[a-z0-9_-]+|aria-[a-z0-9_-]+|viewbox|d|fill|stroke|stroke-width|points|cx|cy|r|rx|ry|x|y|x1|y1|x2|y2|transform|preserveaspectratio)$~iD';
    $data='~^data:(?:image/(?:png|jpeg|gif|webp|avif|svg\+xml|x-icon));base64,[A-Za-z0-9+/=]+$~iD';
    $css=static function(string $value)use($data): string {
        // Preserve the document design while restricting resource loads to embedded images.
        $value=preg_replace('~/\*.*?\*/~s','',$value)??'';
        $value=preg_replace('~@font-face\s*\{[^{}]*\}~i','',$value)??'';
        if(str_contains($value,'\\')||preg_match('~(?:@import|@font-face|@namespace|:host|::slotted|::part|(?:image-set|image|src|paint)\s*\()~i',$value))return '';
        $expected=preg_match_all('~\burl\(~i',$value);
        $value=preg_replace_callback('~\burl\(\s*(?:"([^"]*)"|\'([^\']*)\'|([^()]*?))\s*\)~i',static function(array $m)use($data): string {
            $v=trim(($m[1]??'')!==''?$m[1]:(($m[2]??'')!==''?$m[2]:($m[3]??'')));
            return (preg_match($data,$v)||preg_match('/^#[\w-]+$/D',$v))?'url("'.$v.'")':'url("data:,")';
        },$value,-1,$replaced)??'';
        if($expected!==$replaced)return '';
        // Font overrides in imported declarations, including inline !important, belong to the site.
        $value=preg_replace('~(^|[;{])\s*(?:font(?:-family)?|overflow(?:-[xy]|-block|-inline)?|scroll-snap-type)\s*:[^;}]*~i','$1',$value)??'';
        $value=preg_replace('~position\s*:\s*fixed\b~i','position:absolute',$value)??'';
        return str_replace('<','',$value);
    };
    $styles='';
    foreach($dom->getElementsByTagName('style') as $style){
        $sheet=$css($style->textContent);
        if($sheet==='')continue;
        // Adapt selectors for the old page wrapper, now represented by an in-flow section.
        $sheet=preg_replace_callback('~(^|[{}])([^{}]+)(?=\{)~',static function($m){
            if(str_starts_with(ltrim($m[2]),'@'))return $m[0];
            $selector=preg_replace('~(^|[\s>,+\x7e\x28])(?::root|html|body)(?![\w-])~i','$1.mn-doc-root',$m[2]);
            return $m[1].preg_replace('~(?<![\w.#-])h1(?![\w-])~i','[data-mn-heading]',$selector??$m[2]);
        },$sheet)??$sheet;
        $sheet=str_replace('.mn-doc-root .mn-doc-root','.mn-doc-root',$sheet);
        $media=$style->getAttribute('media');
        $styles.=($media!==''&&preg_match('~^[\w\s():.,/-]+$~D',$media)?'@media '.$media.'{'.$sheet.'}':$sheet)."\n";
    }
    $attributes=static function(DOMElement $node,string $tag)use($attrs,$data,$css): string {
        $out='';
        foreach($node->attributes as $attr){
            $key=strtolower($attr->name);$value=$attr->value;
            if(str_starts_with($key,'data-mn-'))continue;
            if($key==='style'){$value=$css($value);if($value==='')continue;}
            elseif($tag==='img'&&$key==='src'){if(!preg_match($data,$value))continue;}
            elseif(($tag==='a'||$tag==='use')&&$key==='href'){
                if(!preg_match('/^#[^\s<>"\']+$/uD',$value))continue;
                if($tag==='a'){$out.=' data-mn-fragment="'.e(substr($value,1)).'"';continue;}
            }elseif(!preg_match($attrs,$key))continue;
            elseif(in_array($key,['fill','stroke'],true)&&str_contains($value,'(')&&!preg_match('/^url\(#[\w-]+\)$/D',$value))continue;
            if($key==='viewbox')$key='viewBox';
            if($key==='preserveaspectratio')$key='preserveAspectRatio';
            $out.=' '.$key.'="'.e($value).'"';
        }
        return $out;
    };
    $walk=static function(DOMNode $node,int $depth=0)use(&$walk,$allowed,$attributes): string {
        if($node instanceof DOMText)return e($node->nodeValue);
        if(!($node instanceof DOMElement)||$depth>120)return '';
        $tag=strtolower($node->tagName);
        if(in_array($tag,['head','script','style','template','iframe','object','embed','form','textarea','select','button','title','noscript'],true))return '';
        $children='';
        if(!in_array($tag,['img','br','hr','col','wbr'],true))
            foreach($node->childNodes as $child)$children.=$walk($child,$depth+1);
        if(!isset($allowed[$tag]))return $children;
        $heading=$tag==='h1';if($heading)$tag='h2';
        $open='<'.$tag.($heading?' data-mn-heading':'').$attributes($node,$tag).'>';
        return $open.(in_array($tag,['img','br','hr','col','wbr'],true)?'':$children.'</'.$tag.'>');
    };
    $content='';foreach($body->childNodes as $node)$content.=$walk($node);
    if($content==='')return '';
    $siteCss=':host{display:block;max-inline-size:100%;min-inline-size:0;contain:layout paint;isolation:isolate} .mn-doc-root,.mn-doc-root *{font-family:var(--mn-document-font,Vazirmatn,sans-serif)!important} .mn-doc-root{max-inline-size:100%!important;min-inline-size:0!important;block-size:auto!important;max-block-size:none!important;overflow:visible!important;margin-inline:auto;overflow-wrap:anywhere} .mn-doc-root img,.mn-doc-root svg{max-inline-size:100%;height:auto} .mn-doc-root pre{white-space:pre-wrap} a[data-mn-fragment]{cursor:pointer;text-decoration:underline}';
    $rootAttrs=$attributes($body,'body');
    $rootClass=trim($body->getAttribute('class').' '.($dom->documentElement?->getAttribute('class')??''));
    $rootAttrs=preg_replace('/\sclass="[^"]*"/','',$rootAttrs)??$rootAttrs;
    return '<div class="mn-document-inline"><template shadowrootmode="open"><style>'.$styles.$siteCss.'</style><div class="mn-doc-root '.e($rootClass).'"'.$rootAttrs.'>'.$content.'</div></template></div>';
}

function note_html_markup(PDO $db,int $id): string
{
    $q=$db->prepare('SELECT markup FROM note_html_documents WHERE note_id=?');$q->execute([$id]);return (string)$q->fetchColumn();
}

function note_html_render(PDO $db,int $id): string
{
    $markup=note_html_markup($db,$id);
    return $markup!==''?note_html_inline($markup):'';
}

function note_html_editor(PDO $db,int $id): void
{
    echo '<details class="panel mn-html-import"><summary>وارد کردن فایل HTML</summary><div class="stack">'
        .'<label>فایل HTML یا ZIP <input type="file" name="note_html" accept=".html,.htm,.zip,text/html,application/zip" form="studio-note"></label>'
        .'<label>روش ورود<select name="note_html_mode" form="studio-note"><option value="original">حفظ ظاهر فایل</option><option value="editable">افزودن متن قابل‌ویرایش به انتهای یادداشت</option></select></label>'
        .'<p class="muted">برای حفظ طرح و عکس‌ها، HTML و فایل‌های همراه را در ZIP با همان زیرپوشه‌ها بگذارید. فونت از سایت می‌آید. اگر یادداشت منتشر باشد، فایل پس از ذخیره در صفحهٔ انتشار هم نمایش داده می‌شود.</p>'
        .'<div class="head-actions"><button type="submit" class="btn" form="studio-note" formaction="'.e(app_base_url().'/note-html.php').'" formtarget="_blank" name="note_html_preview" value="1" data-note-html-preview>پیش‌نمایش پیش از ذخیره</button>'
        .'<button type="submit" class="btn primary" form="studio-note">ذخیرهٔ یادداشت و ورود فایل</button></div>'
        .'<div hidden class="mn-html-draft" data-html-draft aria-label="پیش‌نمایش فایل پیش از ذخیره"></div><p data-html-preview-status role="status" hidden></p></div></details>';
    if(!$id)return;
    $preview=note_html_render($db,$id);
    if($preview==='')return;
    echo $preview.'<label class="mn-html-remove"><input type="checkbox" name="note_html_remove" value="1" form="studio-note"> برداشتن پیش‌نمایش فایل با ذخیرهٔ بعدی</label>';
}

function note_edit_revision(PDO $db,array $n): string
{
    $p=work_publication($db,'note',(int)$n['id']);
    return hash('sha256',serialize([$n['title'],$n['body'],$n['category'],$n['updated_at'],$p,hash('sha256',note_html_markup($db,(int)$n['id']))]));
}
