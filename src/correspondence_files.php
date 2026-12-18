<?php
declare(strict_types=1);
const CORRESPONDENCE_ATTACHMENT_MAX=5242880;
function correspondence_attachment_templates_ready():bool {
    try{query('SELECT 1 FROM correspondence_attachment_templates LIMIT 0');return true;}
    catch(PDOException $e){if($e->getCode()==='42S02')return false;throw $e;}
}
function correspondence_attachment_type(string $path,string $name):string {
    $ext=strtolower(pathinfo($name,PATHINFO_EXTENSION));$mime=(new finfo(FILEINFO_MIME_TYPE))->file($path);
    $allowed=['pdf'=>'application/pdf','png'=>'image/png','jpg'=>'image/jpeg','jpeg'=>'image/jpeg','docx'=>'application/vnd.openxmlformats-officedocument.wordprocessingml.document','xlsx'=>'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet'];
    if(!isset($allowed[$ext]))throw new RuntimeException('فرمت پیوست مجاز نیست.');
    if(in_array($ext,['docx','xlsx'],true)){
        if(!in_array($mime,[$allowed[$ext],'application/zip','application/x-zip'],true))throw new RuntimeException('نوع واقعی پیوست نامعتبر است.');
        $zip=new ZipArchive();if($zip->open($path)!==true)throw new RuntimeException('ساختار سند نامعتبر است.');
        try{
            if($zip->numFiles>1000)throw new RuntimeException('تعداد اجزای سند بیش از حد مجاز است.');
            $total=0;
            for($i=0;$i<$zip->numFiles;$i++){
                $s=$zip->statIndex($i);if(!$s||($total+=$s['size'])>41943040)throw new RuntimeException('حجم بازشده سند بیش از حد مجاز است.');
                $entry=strtolower(str_replace('\\','/',$s['name']));
                if(str_contains($entry,'../')||str_starts_with($entry,'/')||str_contains($entry,'vbaproject')||str_contains($entry,'/embeddings/')||str_contains($entry,'/activex/'))throw new RuntimeException('محتوای فعال یا ساختار غیرمجاز در سند.');
            }
            if($zip->locateName('[Content_Types].xml')===false||$zip->locateName($ext==='docx'?'word/document.xml':'xl/workbook.xml')===false)throw new RuntimeException('ساختار سند معتبر نیست.');
        }finally{$zip->close();}
    }elseif($mime!==$allowed[$ext])throw new RuntimeException('نوع واقعی فایل با پسوند مطابقت ندارد.');
    return $allowed[$ext];
}
function correspondence_scan_reply(string $reply):bool {
    $reply=trim($reply,"\0\r\n ");
    if($reply==='stream: OK')return true;
    if(str_starts_with($reply,'stream: ')&&str_ends_with($reply,' FOUND'))return false;
    throw new RuntimeException('پاسخ سرویس اسکن پیوست نامعتبر است.');
}
function correspondence_scan_attachment(string $path):void {
    $mode=config('CORRESPONDENCE_MALWARE_SCAN','off');
    if($mode==='off')return;
    if($mode!=='required')throw new RuntimeException('تنظیمات اسکن پیوست نامعتبر است.');
    $socket=config('CORRESPONDENCE_CLAMD_SOCKET','/run/clamav/clamd.ctl');
    if(!preg_match('~^/[A-Za-z0-9_./-]+$~D',$socket)||str_contains($socket,'..'))throw new RuntimeException('مسیر سرویس اسکن نامعتبر است.');
    $stream=@stream_socket_client('unix://'.$socket,$errno,$errstr,3,STREAM_CLIENT_CONNECT);
    if(!$stream)throw new RuntimeException('سرویس اسکن پیوست در دسترس نیست؛ بارگذاری متوقف شد.');
    $file=fopen($path,'rb');
    if(!$file){fclose($stream);throw new RuntimeException('خواندن پیوست ناموفق است.');}
    stream_set_timeout($stream,5);
    $deadline=microtime(true)+15;
    $write=static function(string $bytes)use($stream,$deadline):void{
        $offset=0;while($offset<strlen($bytes)){
            if(microtime(true)>$deadline)throw new RuntimeException('مهلت اسکن پیوست پایان یافت.');
            $n=@fwrite($stream,substr($bytes,$offset));if(!$n)throw new RuntimeException('ارسال داده به سرویس اسکن ناموفق است.');$offset+=$n;
        }
    };
    try{
        $write("zINSTREAM\0");
        while(!feof($file)){$chunk=fread($file,65536);if($chunk===false)throw new RuntimeException('خواندن پیوست ناموفق است.');if($chunk!=='')$write(pack('N',strlen($chunk)).$chunk);}
        $write(pack('N',0));$reply='';
        while(!feof($stream)&&strlen($reply)<4096&&microtime(true)<$deadline){$chunk=fread($stream,1024);if($chunk===false||$chunk==='')break;$reply.=$chunk;if(str_contains($reply,"\0")||str_contains($reply,"\n"))break;}
        if(!correspondence_scan_reply($reply))throw new RuntimeException('پیوست توسط سرویس امنیتی رد شد.');
    }finally{fclose($file);fclose($stream);}
}
function correspondence_attachment_add(string $scope,int $uid,int $id,array $upload):void {
    require_permission('automation.create');
    if(($upload['error']??UPLOAD_ERR_NO_FILE)!==UPLOAD_ERR_OK||!is_uploaded_file((string)($upload['tmp_name']??'')))throw new RuntimeException('بارگذاری ناموفق است.');
    $path=$upload['tmp_name'];$size=filesize($path);
    if(!$size||$size>CORRESPONDENCE_ATTACHMENT_MAX)throw new RuntimeException('حداکثر حجم هر پیوست ۵ مگابایت است.');
    $name=correspondence_text(basename(str_replace('\\','/',(string)$upload['name'])),255);
    if(preg_match('/[\r\n]/',$name))throw new RuntimeException('نام فایل نامعتبر است.');
    $mime=correspondence_attachment_type($path,$name);correspondence_scan_attachment($path);$bytes=file_get_contents($path);
    if($bytes===false||strlen($bytes)!==$size)throw new RuntimeException('خواندن فایل ناموفق است.');
    $pdo=db();$pdo->beginTransaction();
    try{
        $d=correspondence_get($id,$scope,$uid,true);
        if($d['status']!=='draft'||$d['sender_scope']!==$scope||(int)$d['created_by']!==$uid)throw new RuntimeException('فقط ایجادکننده پیش‌نویس می‌تواند پیوست اضافه کند.');
        if((int)query('SELECT COUNT(*) FROM correspondence_attachments WHERE correspondence_id=?',[$id])->fetchColumn()>=5)throw new RuntimeException('حداکثر ۵ پیوست برای هر نامه مجاز است.');
        query('INSERT INTO correspondence_attachments(correspondence_id,original_name,mime_type,byte_size,sha256,file_data,uploaded_by) VALUES(?,?,?,?,?,?,?)',[$id,$name,$mime,$size,hash('sha256',$bytes),$bytes,$uid]);
        query('UPDATE correspondences SET revision=revision+1 WHERE id=?',[$id]);correspondence_event($id,$scope,$uid,'attachment_added');$pdo->commit();
    }catch(Throwable $e){if($pdo->inTransaction())$pdo->rollBack();throw $e;}
}
function correspondence_attachment_remove(string $scope,int $uid,int $id,int $attachment):void {
    require_permission('automation.create');$pdo=db();$pdo->beginTransaction();
    try{
        $d=correspondence_get($id,$scope,$uid,true);
        if($d['status']!=='draft'||$d['sender_scope']!==$scope||(int)$d['created_by']!==$uid)throw new RuntimeException('پیوست نامه صادرشده قابل حذف نیست.');
        if(query('DELETE FROM correspondence_attachments WHERE correspondence_id=? AND id=?',[$id,$attachment])->rowCount()!==1)throw new RuntimeException('پیوست یافت نشد.');
        query('UPDATE correspondences SET revision=revision+1 WHERE id=?',[$id]);correspondence_event($id,$scope,$uid,'attachment_removed');$pdo->commit();
    }catch(Throwable $e){if($pdo->inTransaction())$pdo->rollBack();throw $e;}
}
function correspondence_attachment_template_add(string $scope,int $uid,array $input,array $upload):void {
    require_permission('automation.create');
    if(!correspondence_attachment_templates_ready())throw new RuntimeException('برای مدیریت الگوهای پیوست، مهاجرت ۰۵۵ لازم است.');
    if(($upload['error']??UPLOAD_ERR_NO_FILE)!==UPLOAD_ERR_OK||!is_uploaded_file((string)($upload['tmp_name']??'')))throw new RuntimeException('بارگذاری ناموفق است.');
    $path=(string)$upload['tmp_name'];$size=filesize($path);
    if(!$size||$size>CORRESPONDENCE_ATTACHMENT_MAX)throw new RuntimeException('حداکثر حجم هر الگوی پیوست ۵ مگابایت است.');
    $name=correspondence_text(basename(str_replace('\\','/',(string)($upload['name']??''))),255);
    if(preg_match('/[\r\n]/',$name))throw new RuntimeException('نام فایل نامعتبر است.');
    $title=correspondence_text($input['template_title']??null,120);
    $mime=correspondence_attachment_type($path,$name);correspondence_scan_attachment($path);$bytes=file_get_contents($path);
    if($bytes===false||strlen($bytes)!==$size)throw new RuntimeException('خواندن فایل ناموفق است.');
    $hash=hash('sha256',$bytes);
    try{query('INSERT INTO correspondence_attachment_templates(scope_key,template_title,original_name,mime_type,byte_size,sha256,file_data,created_by) VALUES(?,?,?,?,?,?,?,?)',[$scope,$title,$name,$mime,$size,$hash,$bytes,$uid]);}
    catch(PDOException $e){if((string)$e->getCode()==='23000')throw new RuntimeException('نام یا محتوای این الگو قبلاً در این محدوده ثبت شده است.');throw $e;}
    audit('correspondence.attachment_template.create','Attachment template created',correspondence_scope_company($scope));
}
function correspondence_attachment_template_delete(string $scope,int $uid,int $templateId):void {
    require_permission('automation.create');
    if(!correspondence_attachment_templates_ready())throw new RuntimeException('برای مدیریت الگوهای پیوست، مهاجرت ۰۵۵ لازم است.');
    $deleted=query('DELETE FROM correspondence_attachment_templates WHERE id=? AND scope_key=?',[$templateId,$scope])->rowCount();
    if($deleted!==1)throw new RuntimeException('الگوی پیوست در محدوده شما یافت نشد.');
    audit('correspondence.attachment_template.delete','Attachment template deleted',correspondence_scope_company($scope));
}
function correspondence_attachment_template_use(string $scope,int $uid,int $id,int $templateId):void {
    require_permission('automation.create');
    if(!correspondence_attachment_templates_ready())throw new RuntimeException('برای استفاده از الگوهای پیوست، مهاجرت ۰۵۵ لازم است.');
    $template=query('SELECT template_title,original_name,mime_type,byte_size,sha256,file_data FROM correspondence_attachment_templates WHERE id=? AND scope_key=? LIMIT 1',[$templateId,$scope])->fetch();
    if(!$template||(int)$template['byte_size']>CORRESPONDENCE_ATTACHMENT_MAX||strlen($template['file_data'])!==(int)$template['byte_size']||!hash_equals($template['sha256'],hash('sha256',$template['file_data'])))throw new RuntimeException('الگوی پیوست یافت نشد یا صحت فایل تأیید نشد.');
    $temp=tempnam(sys_get_temp_dir(),'sodoryar-attachment-');
    if($temp===false||is_link($temp))throw new RuntimeException('مسیر موقت بررسی پیوست در دسترس نیست.');
    try{
        if(file_put_contents($temp,$template['file_data'],LOCK_EX)!==(int)$template['byte_size'])throw new RuntimeException('بررسی فایل الگو ناموفق است.');
        $mime=correspondence_attachment_type($temp,$template['original_name']);correspondence_scan_attachment($temp);
    }finally{@unlink($temp);}
    $pdo=db();$pdo->beginTransaction();
    try{
        $d=correspondence_get($id,$scope,$uid,true);
        if($d['status']!=='draft'||$d['sender_scope']!==$scope||(int)$d['created_by']!==$uid)throw new RuntimeException('فقط ایجادکننده پیش‌نویس می‌تواند پیوست اضافه کند.');
        if((int)query('SELECT COUNT(*) FROM correspondence_attachments WHERE correspondence_id=?',[$id])->fetchColumn()>=5)throw new RuntimeException('حداکثر ۵ پیوست برای هر نامه مجاز است.');
        query('INSERT INTO correspondence_attachments(correspondence_id,original_name,mime_type,byte_size,sha256,file_data,uploaded_by) VALUES(?,?,?,?,?,?,?)',[$id,$template['original_name'],$mime,(int)$template['byte_size'],$template['sha256'],$template['file_data'],$uid]);
        query('UPDATE correspondences SET revision=revision+1 WHERE id=?',[$id]);correspondence_event($id,$scope,$uid,'attachment_template_used');$pdo->commit();
    }catch(Throwable $e){if($pdo->inTransaction())$pdo->rollBack();throw $e;}
    audit('correspondence.attachment_template.use','Attachment template used',correspondence_scope_company($scope));
}
function correspondence_attachment_template_download(string $scope,int $templateId):never {
    require_permission('automation.view');
    if(!correspondence_attachment_templates_ready())throw new RuntimeException('برای دسترسی به الگوهای پیوست، مهاجرت ۰۵۵ لازم است.');
    $a=query('SELECT original_name,mime_type,byte_size,sha256,file_data FROM correspondence_attachment_templates WHERE id=? AND scope_key=? LIMIT 1',[$templateId,$scope])->fetch();
    if(!$a||strlen($a['file_data'])!==(int)$a['byte_size']||!hash_equals($a['sha256'],hash('sha256',$a['file_data'])))throw new RuntimeException('الگوی پیوست یافت نشد یا صحت فایل تأیید نشد.');
    header('Content-Type: application/octet-stream');header('Content-Disposition: attachment; filename="attachment-template-'.(int)$templateId.'"; filename*=UTF-8\'\''.rawurlencode($a['original_name']));
    header('Content-Length: '.(int)$a['byte_size']);header('Cache-Control: private, no-store');header('X-Content-Type-Options: nosniff');echo $a['file_data'];exit;
}
function correspondence_attachment_download(string $scope,int $uid,int $id,int $attachment):never {
    correspondence_get($id,$scope,$uid);
    $a=query('SELECT original_name,mime_type,byte_size,sha256,file_data FROM correspondence_attachments WHERE correspondence_id=? AND id=?',[$id,$attachment])->fetch();
    if(!$a||strlen($a['file_data'])!==(int)$a['byte_size']||!hash_equals($a['sha256'],hash('sha256',$a['file_data'])))throw new RuntimeException('پیوست یافت نشد یا صحت فایل تأیید نشد.');
    header('Content-Type: application/octet-stream');header('Content-Disposition: attachment; filename="attachment-'.(int)$attachment.'"; filename*=UTF-8\'\''.rawurlencode($a['original_name']));
    header('Content-Length: '.(int)$a['byte_size']);header('Cache-Control: private, no-store');header('X-Content-Type-Options: nosniff');echo $a['file_data'];exit;
}
function correspondence_attachment_panel(array $d,string $scope,int $uid):void {
    $id=(int)$d['id'];$editable=$d['status']==='draft'&&$d['sender_scope']===$scope&&(int)$d['created_by']===$uid&&can('automation.create');
    echo '<section class="card correspondence-attachments" id="correspondenceAttachments"><h2>پیوست‌ها</h2>';
    foreach(query('SELECT id,original_name,byte_size FROM correspondence_attachments WHERE correspondence_id=? ORDER BY id',[$id])->fetchAll() as $a){
        echo '<p><a href="?page=correspondence&id='.$id.'&export=attachment&attachment_id='.(int)$a['id'].'">'.e($a['original_name']).'</a> — '.e(fa_digits((int)ceil($a['byte_size']/1024))).' کیلوبایت</p>';
        if($editable)echo '<form method="post">'.csrf_field().'<input type="hidden" name="id" value="'.$id.'"><input type="hidden" name="attachment_id" value="'.(int)$a['id'].'"><button class="secondary small" name="action" value="remove_attachment">حذف پیوست</button></form>';
    }
    if($editable)echo '<form method="post" enctype="multipart/form-data">'.csrf_field().'<input type="hidden" name="id" value="'.$id.'"><label>پیوست (PDF، DOCX، XLSX، PNG یا JPG)<input type="file" name="attachment" accept=".pdf,.docx,.xlsx,.png,.jpg,.jpeg" required></label><p>حداکثر ۵ فایل، هر فایل ۵ مگابایت.</p><button name="action" value="add_attachment">افزودن پیوست</button></form>';
    if($editable&&correspondence_attachment_templates_ready()){
        $templates=query('SELECT id,template_title,original_name FROM correspondence_attachment_templates WHERE scope_key=? ORDER BY template_title LIMIT 100',[$scope])->fetchAll();
        if($templates){echo '<form method="post" class="form-grid">'.csrf_field().'<input type="hidden" name="id" value="'.$id.'"><label>افزودن از الگوی پیوست<select name="template_id" required><option value="">انتخاب الگو</option>';foreach($templates as $template)echo '<option value="'.(int)$template['id'].'">'.e($template['template_title']).' · '.e($template['original_name']).'</option>';echo '</select></label><button name="action" value="use_attachment_template">افزودن الگو به نامه</button></form>';}
    }
    echo '</section>';
}
function correspondence_export_metadata(array $d):array {
    $company=correspondence_scope_company($d['sender_scope']);
    $name=$company===null?'مدیریت کل صدوریار':(string)query('SELECT name FROM companies WHERE id=?',[$company])->fetchColumn();
    $recipientNames=[];
    foreach(query('SELECT DISTINCT recipient_scope,recipient_kind FROM correspondence_recipients WHERE correspondence_id=? ORDER BY recipient_kind,recipient_scope',[$d['id']])->fetchAll() as $r){
        $cid=correspondence_scope_company($r['recipient_scope']);$label=$cid===null?'مدیریت کل صدوریار':(string)query('SELECT name FROM companies WHERE id=?',[$cid])->fetchColumn();
        $recipientNames[]=($r['recipient_kind']==='cc'?'رونوشت: ':'گیرنده: ').$label;
    }
    $priorityLabels=['normal'=>'عادی','urgent'=>'فوری','immediate'=>'آنی'];$confidentialityLabels=['normal'=>'عادی','confidential'=>'محرمانه','secret'=>'سری'];
    $classification='فوریت: '.($priorityLabels[$d['priority']]??'عادی').' · محرمانگی: '.($confidentialityLabels[$d['confidentiality']]??'عادی');if(!empty($d['paper_circulation']))$classification.=' · دارای گردش کاغذی';
    $lines=[$name,$d['letter_kind']==='internal'?'نامه داخلی بدون شماره دبیرخانه':'شماره: '.fa_digits($d['number']),'تاریخ: '.jalali_datetime($d['issued_at'],true),'موضوع: '.$d['subject'],$classification];
    if(!empty($d['abstract'])){$lines[]='چکیده: '.$d['abstract'];}
    $lines=array_merge($lines,$recipientNames,['',$d['body']]);
    if($d['number']){$lines[]='';$lines[]='شناسه اصالت: '.correspondence_verification($d)['code'];$lines[]='تأیید داخلی ثبت‌شده در سامانه — فاقد امضای دیجیتال رمزنگاری‌شده';}
    return ['company'=>$name,'company_id'=>$company,'document_title'=>$d['letter_kind']==='internal'?'نامه داخلی سازمانی':'مکاتبه رسمی','body_html'=>correspondence_rich_html($d),'plain_body'=>$d['body'],'lines'=>$lines];
}

function correspondence_word_run(string $text,array $fmt=[]):string {
    if($text==='')return '';
    $font=['tahoma'=>'Tahoma','arial'=>'Arial','serif'=>'Times New Roman','vazirmatn'=>'Vazirmatn'][$fmt['font']??'vazirmatn']??'Vazirmatn';$size=max(10,min(32,(int)($fmt['size']??12)))*2;
    $props='<w:rFonts w:ascii="'.$font.'" w:hAnsi="'.$font.'" w:cs="'.$font.'"/>'.(($fmt['direction']??'rtl')==='ltr'?'':'<w:rtl/>').'<w:sz w:val="'.$size.'"/><w:szCs w:val="'.$size.'"/>';
    if(isset($fmt['color'])&&preg_match('/^[A-F0-9]{6}$/D',$fmt['color']))$props.='<w:color w:val="'.$fmt['color'].'"/>';
    if(in_array($fmt['highlight']??'', ['yellow','green','blue'],true))$props.='<w:highlight w:val="'.$fmt['highlight'].'"/>';
    if(in_array($fmt['vertical']??'', ['subscript','superscript'],true))$props.='<w:vertAlign w:val="'.$fmt['vertical'].'"/>';
    foreach(['b'=>'<w:b/><w:bCs/>','i'=>'<w:i/><w:iCs/>','u'=>'<w:u w:val="single"/>','s'=>'<w:strike/>'] as $key=>$xml)if(!empty($fmt[$key]))$props.=$xml;
    $out='';foreach(preg_split('/\R/u',$text)?:[''] as $i=>$part){if($i)$out.='<w:br/>';$out.='<w:t xml:space="preserve">'.htmlspecialchars($part,ENT_XML1|ENT_QUOTES|ENT_SUBSTITUTE,'UTF-8').'</w:t>';}
    return '<w:r><w:rPr>'.$props.'</w:rPr>'.$out.'</w:r>';
}
function correspondence_word_paragraph(string $runs,string $align='right',bool $heading=false):string {
    if(!in_array($align,['right','center','left','both'],true))$align='right';
    return '<w:p><w:pPr><w:bidi/><w:jc w:val="'.$align.'"/>'.($heading?'<w:keepNext/>':'').'</w:pPr>'.$runs.'</w:p>';
}
/** Convert only our already sanitized formatting subset; never emit external relationships. */
function correspondence_word_rich(string $html):string {
    $safe=correspondence_clean_html($html)['html'];
    $doc=new DOMDocument('1.0','UTF-8');
    if(!@$doc->loadHTML('<?xml encoding="UTF-8"><html><body>'.$safe.'</body></html>',LIBXML_NONET|LIBXML_NOERROR|LIBXML_NOWARNING))throw new RuntimeException('ساختار Word نامعتبر است.');
    $align=static function(DOMElement $el):string{if(preg_match('/\bletter-align-(right|left|center|justify)\b/',$el->getAttribute('class'),$m))return $m[1]==='justify'?'both':$m[1];return 'right';};
    $inline=function(DOMNode $node,array $fmt=[])use(&$inline):string{
        if($node instanceof DOMText)return correspondence_word_run($node->nodeValue,$fmt);
        if(!$node instanceof DOMElement)return '';
        $tag=strtolower($node->tagName);$classes=preg_split('/\s+/',trim($node->getAttribute('class')))?:[];
        foreach($classes as $class){
            if(preg_match('/^letter-size-(10|12|14|16|18|20|24|28|32)$/D',$class,$m))$fmt['size']=(int)$m[1];
            if(preg_match('/^letter-font-(tahoma|arial|serif)$/D',$class,$m))$fmt['font']=$m[1];
            if(preg_match('/^letter-color-(black|navy|blue|red|green|gray|purple)$/D',$class,$m))$fmt['color']=['black'=>'000000','navy'=>'1F3A5F','blue'=>'1565C0','red'=>'C62828','green'=>'2E7D32','gray'=>'616161','purple'=>'6A1B9A'][$m[1]];
            if(preg_match('/^letter-highlight-(yellow|green|blue)$/D',$class,$m))$fmt['highlight']=$m[1];
            if(preg_match('/^letter-dir-(rtl|ltr)$/D',$class,$m))$fmt['direction']=$m[1];
        }
        if($tag==='br')return '<w:r><w:br/></w:r>';
        $k=match($tag){'b','strong','h2','h3'=>'b','i','em'=>'i','u','a'=>'u','s'=>'s','sub'=>'vertical','sup'=>'vertical',default=>null};if($k)$fmt[$k]=$tag==='sub'?'subscript':($tag==='sup'?'superscript':true);
        $result='';foreach($node->childNodes as $child)$result.=$inline($child,$fmt);
        return $result;
    };
    $block=function(DOMNode $container)use(&$block,$inline,$align):string{
        $out='';$runs='';
        foreach($container->childNodes as $node){
            if(!$node instanceof DOMElement){$runs.=$inline($node);continue;}
            $tag=strtolower($node->tagName);
            if($tag==='hr'){
                if($runs!==''){$out.=correspondence_word_paragraph($runs);$runs='';}
                if(str_contains($node->getAttribute('class'),'letter-page-break'))$out.='<w:p><w:r><w:br w:type="page"/></w:r></w:p>';
                else $out.='<w:p><w:pPr><w:pBdr><w:bottom w:val="single" w:sz="4" w:space="1"/></w:pBdr></w:pPr></w:p>';
                continue;
            }
            if(in_array($tag,['p','div','h2','h3','blockquote','ul','ol','table'],true)){
                if($runs!==''){$out.=correspondence_word_paragraph($runs);$runs='';}
                if($tag==='ul'||$tag==='ol'){
                    $n=0;foreach($node->childNodes as $li)if($li instanceof DOMElement&&strtolower($li->tagName)==='li'){
                        $n++;$text=correspondence_word_run($tag==='ul'?'• ':$n.'. ');$text.=$inline($li);$out.=correspondence_word_paragraph($text,$align($li));
                    }
                }elseif($tag==='table'){
                    $table='<w:tbl><w:tblPr><w:bidiVisual/><w:tblW w:w="5000" w:type="pct"/><w:tblBorders><w:top w:val="single" w:sz="4"/><w:left w:val="single" w:sz="4"/><w:bottom w:val="single" w:sz="4"/><w:right w:val="single" w:sz="4"/><w:insideH w:val="single" w:sz="4"/><w:insideV w:val="single" w:sz="4"/></w:tblBorders></w:tblPr>';
                    $rowCount=0;
                    foreach($node->getElementsByTagName('tr') as $row){
                        if(++$rowCount>200)throw new RuntimeException('جدول نامه بیش از حد بزرگ است.');
                        $cells='';foreach($row->childNodes as $cell)if($cell instanceof DOMElement&&in_array(strtolower($cell->tagName),['td','th'],true)){
                            $content=$block($cell);if($content==='')$content=correspondence_word_paragraph('');
                            $span=max(1,min(20,(int)$cell->getAttribute('colspan')));
                            $cells.='<w:tc><w:tcPr><w:tcW w:w="0" w:type="auto"/>'.($span>1?'<w:gridSpan w:val="'.$span.'"/>':'').'</w:tcPr>'.$content.'</w:tc>';
                        }
                        if($cells!=='')$table.='<w:tr>'.$cells.'</w:tr>';
                    }
                    if($rowCount)$out.=$table.'</w:tbl>'.correspondence_word_paragraph('');
                }else{
                    $nested=false;foreach($node->childNodes as $child)if($child instanceof DOMElement&&in_array(strtolower($child->tagName),['div','p','ul','ol','table'],true)){$nested=true;break;}
                    $out.=$nested?$block($node):correspondence_word_paragraph($inline($node),$align($node),in_array($tag,['h2','h3'],true));
                }
            }else $runs.=$inline($node);
        }
        if($runs!=='')$out.=correspondence_word_paragraph($runs);
        return $out;
    };
    $body=$doc->getElementsByTagName('body')->item(0);return $body?$block($body):'';
}

function correspondence_docx_bytes(array $lines,?string $rich=null,?string $plain=null):string {
    $path=tempnam(sys_get_temp_dir(),'sy-docx-');if($path===false)throw new RuntimeException('فضای موقت در دسترس نیست.');
    try{
        $zip=new ZipArchive();if($zip->open($path,ZipArchive::OVERWRITE)!==true)throw new RuntimeException('ایجاد Word ناموفق است.');
        try{
            $xml='<?xml version="1.0" encoding="UTF-8" standalone="yes"?><w:document xmlns:w="http://schemas.openxmlformats.org/wordprocessingml/2006/main"><w:body>';
            $used=false;foreach($lines as $line){
                if(!$used&&$rich!==null&&$plain!==null&&$line===$plain){$xml.=correspondence_word_rich($rich);$used=true;continue;}
                foreach(preg_split('/\R/u',(string)$line)?:[''] as $part)$xml.=correspondence_word_paragraph(correspondence_word_run($part));
            }
            $xml.='<w:sectPr><w:pgSz w:w="11906" w:h="16838"/><w:pgMar w:top="1440" w:right="1440" w:bottom="1440" w:left="1440"/><w:bidi/></w:sectPr></w:body></w:document>';
            if(!$zip->addFromString('[Content_Types].xml','<?xml version="1.0" encoding="UTF-8"?><Types xmlns="http://schemas.openxmlformats.org/package/2006/content-types"><Default Extension="rels" ContentType="application/vnd.openxmlformats-package.relationships+xml"/><Default Extension="xml" ContentType="application/xml"/><Override PartName="/word/document.xml" ContentType="application/vnd.openxmlformats-officedocument.wordprocessingml.document.main+xml"/></Types>')||!$zip->addFromString('_rels/.rels','<?xml version="1.0" encoding="UTF-8"?><Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships"><Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/officeDocument" Target="word/document.xml"/></Relationships>')||!$zip->addFromString('word/document.xml',$xml))throw new RuntimeException('ساخت سند Word ناموفق است.');
        }finally{$zip->close();}
        $bytes=file_get_contents($path);if($bytes===false||$bytes==='')throw new RuntimeException('خروجی Word ناموفق است.');return $bytes;
    }finally{@unlink($path);}
}
function correspondence_pdf_bytes(array $meta):string {
    $autoload=dirname(__DIR__).'/vendor/autoload.php';if(!is_file($autoload))throw new RuntimeException('کتابخانه PDF نصب نشده است.');
    require_once $autoload;
    $temp=dirname(__DIR__).'/storage/pdf-cache';
    if((!is_dir($temp)&&!@mkdir($temp,0700,true)&&!is_dir($temp))||!is_writable($temp)||is_link($temp))throw new RuntimeException('مسیر موقت PDF در دسترس نیست.');
    $pdf=new \Mpdf\Mpdf(['mode'=>'utf-8','format'=>'A4','tempDir'=>$temp,'fontDir'=>[__DIR__.'/fonts'],'fontdata'=>['vazirmatn'=>['R'=>'Vazirmatn-Regular.ttf','B'=>'Vazirmatn-Bold.ttf','useOTL'=>0xFF,'useKashida'=>75]],'default_font'=>'vazirmatn','default_font_size'=>12,'margin_top'=>20,'margin_bottom'=>20]);
    $pdf->SetDirectionality('rtl');$pdf->SetTitle($meta['company'].' — '.($meta['document_title']??'مکاتبه رسمی'));
    $html='<html lang="fa" dir="rtl"><head><style>.letter-align-right{text-align:right}.letter-align-left{text-align:left}.letter-align-center{text-align:center}.letter-align-justify{text-align:justify}.letter-dir-rtl{direction:rtl}.letter-dir-ltr{direction:ltr}.letter-size-10{font-size:10pt}.letter-size-12{font-size:12pt}.letter-size-14{font-size:14pt}.letter-size-16{font-size:16pt}.letter-size-18{font-size:18pt}.letter-size-20{font-size:20pt}.letter-size-24{font-size:24pt}.letter-size-28{font-size:28pt}.letter-size-32{font-size:32pt}.letter-font-tahoma{font-family:Tahoma}.letter-font-arial{font-family:Arial}.letter-font-serif{font-family:serif}.letter-color-black{color:#000}.letter-color-navy{color:#1f3a5f}.letter-color-blue{color:#1565c0}.letter-color-red{color:#c62828}.letter-color-green{color:#2e7d32}.letter-color-gray{color:#616161}.letter-color-purple{color:#6a1b9a}.letter-highlight-yellow{background-color:#fff59d}.letter-highlight-green{background-color:#c8e6c9}.letter-highlight-blue{background-color:#bbdefb}.letter-line-compact{line-height:1.4}.letter-line-normal{line-height:1.8}.letter-line-relaxed{line-height:2}.letter-page-break{page-break-after:always}.letter-divider{border-top:1px solid #888}</style></head><body style="font-family:vazirmatn;direction:rtl">';
    if($meta['company_id']!==null&&function_exists('expense_pdf_company_logo')){
        $logo=expense_pdf_company_logo($meta['company_id']);if($logo!=='')$html.='<img src="'.e($logo).'" style="max-width:30mm;max-height:20mm">';
    }
    $used=false;foreach($meta['lines'] as $line){if(!$used&&isset($meta['body_html'],$meta['plain_body'])&&$line===$meta['plain_body']){$html.=$meta['body_html'];$used=true;}else $html.='<p>'.nl2br(e($line)).'</p>';}
    $pdf->WriteHTML($html.'</body></html>');return $pdf->OutputBinaryData();
}
function correspondence_export():void {
    require_permission('automation.view');if(!correspondence_ready())throw new RuntimeException('مهاجرت اتوماسیون لازم است.');
    [$scope,$uid]=correspondence_context();$id=(int)($_GET['id']??0);$type=(string)($_GET['export']??'');
    if($type==='attachment_template')correspondence_attachment_template_download($scope,(int)($_GET['template_id']??0));
    if($type==='attachment')correspondence_attachment_download($scope,$uid,$id,(int)($_GET['attachment_id']??0));
    $d=correspondence_get($id,$scope,$uid);
    if($d['status']!=='issued')throw new RuntimeException('خروجی رسمی فقط برای نامه صادرشده مجاز است.');
    $meta=correspondence_export_metadata($d);
    if($type==='docx'){$bytes=correspondence_docx_bytes($meta['lines'],$meta['body_html'],$meta['plain_body']);$mime='application/vnd.openxmlformats-officedocument.wordprocessingml.document';$ext='docx';}
    elseif(in_array($type,['pdf','print'],true)){$bytes=correspondence_pdf_bytes($meta);$mime='application/pdf';$ext='pdf';}
    else throw new RuntimeException('نوع خروجی نامعتبر است.');
    header('Content-Type: '.$mime);header('Content-Disposition: '.($type==='print'?'inline':'attachment').'; filename="letter-'.$id.'.'.$ext.'"');
    header('Content-Length: '.strlen($bytes));header('Cache-Control: private, no-store');header('X-Content-Type-Options: nosniff');echo $bytes;exit;
}
