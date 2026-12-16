<?php
declare(strict_types=1);
const CORRESPONDENCE_ATTACHMENT_MAX=5242880;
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
function correspondence_attachment_add(string $scope,int $uid,int $id,array $upload):void {
    require_permission('automation.create');
    if(($upload['error']??UPLOAD_ERR_NO_FILE)!==UPLOAD_ERR_OK||!is_uploaded_file((string)($upload['tmp_name']??'')))throw new RuntimeException('بارگذاری ناموفق است.');
    $path=$upload['tmp_name'];$size=filesize($path);
    if(!$size||$size>CORRESPONDENCE_ATTACHMENT_MAX)throw new RuntimeException('حداکثر حجم هر پیوست ۵ مگابایت است.');
    $name=correspondence_text(basename(str_replace('\\','/',(string)$upload['name'])),255);
    if(preg_match('/[\r\n]/',$name))throw new RuntimeException('نام فایل نامعتبر است.');
    $mime=correspondence_attachment_type($path,$name);$bytes=file_get_contents($path);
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
function correspondence_attachment_download(string $scope,int $uid,int $id,int $attachment):never {
    correspondence_get($id,$scope,$uid);
    $a=query('SELECT original_name,mime_type,byte_size,sha256,file_data FROM correspondence_attachments WHERE correspondence_id=? AND id=?',[$id,$attachment])->fetch();
    if(!$a||strlen($a['file_data'])!==(int)$a['byte_size']||!hash_equals($a['sha256'],hash('sha256',$a['file_data'])))throw new RuntimeException('پیوست یافت نشد یا صحت فایل تأیید نشد.');
    header('Content-Type: application/octet-stream');header('Content-Disposition: attachment; filename="attachment-'.(int)$attachment.'"; filename*=UTF-8\'\''.rawurlencode($a['original_name']));
    header('Content-Length: '.(int)$a['byte_size']);header('Cache-Control: private, no-store');header('X-Content-Type-Options: nosniff');echo $a['file_data'];exit;
}
function correspondence_attachment_panel(array $d,string $scope,int $uid):void {
    $id=(int)$d['id'];$editable=$d['status']==='draft'&&$d['sender_scope']===$scope&&(int)$d['created_by']===$uid&&can('automation.create');
    echo '<section class="card"><h2>پیوست‌ها</h2>';
    foreach(query('SELECT id,original_name,byte_size FROM correspondence_attachments WHERE correspondence_id=? ORDER BY id',[$id])->fetchAll() as $a){
        echo '<p><a href="?page=correspondence&id='.$id.'&export=attachment&attachment_id='.(int)$a['id'].'">'.e($a['original_name']).'</a> — '.e(fa_digits((int)ceil($a['byte_size']/1024))).' کیلوبایت</p>';
        if($editable)echo '<form method="post">'.csrf_field().'<input type="hidden" name="id" value="'.$id.'"><input type="hidden" name="attachment_id" value="'.(int)$a['id'].'"><button class="secondary small" name="action" value="remove_attachment">حذف پیوست</button></form>';
    }
    if($editable)echo '<form method="post" enctype="multipart/form-data">'.csrf_field().'<input type="hidden" name="id" value="'.$id.'"><label>پیوست (PDF، DOCX، XLSX، PNG یا JPG)<input type="file" name="attachment" accept=".pdf,.docx,.xlsx,.png,.jpg,.jpeg" required></label><p>حداکثر ۵ فایل، هر فایل ۵ مگابایت.</p><button name="action" value="add_attachment">افزودن پیوست</button></form>';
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
    return ['company'=>$name,'company_id'=>$company,'body_html'=>correspondence_rich_html($d),'plain_body'=>$d['body'],'lines'=>[$name,'شماره: '.fa_digits($d['number']),'تاریخ: '.jalali_datetime($d['issued_at'],true),'موضوع: '.$d['subject'],...$recipientNames,'',$d['body'],'','تأیید داخلی ثبت‌شده در سامانه — فاقد امضای دیجیتال رمزنگاری‌شده']];
}
function correspondence_docx_bytes(array $lines):string {
    $path=tempnam(sys_get_temp_dir(),'sy-docx-');if($path===false)throw new RuntimeException('فضای موقت در دسترس نیست.');
    try{
        $zip=new ZipArchive();if($zip->open($path,ZipArchive::OVERWRITE)!==true)throw new RuntimeException('ایجاد Word ناموفق است.');
        try{
            $xml='<?xml version="1.0" encoding="UTF-8" standalone="yes"?><w:document xmlns:w="http://schemas.openxmlformats.org/wordprocessingml/2006/main"><w:body>';
            foreach($lines as $line)foreach(preg_split('/\R/u',(string)$line)?:[''] as $p){
                $safe=htmlspecialchars($p,ENT_XML1|ENT_QUOTES|ENT_SUBSTITUTE,'UTF-8');
                $xml.='<w:p><w:pPr><w:bidi/><w:jc w:val="right"/></w:pPr><w:r><w:rPr><w:rFonts w:ascii="Vazirmatn" w:hAnsi="Vazirmatn" w:cs="Vazirmatn"/><w:rtl/><w:sz w:val="24"/><w:szCs w:val="24"/></w:rPr><w:t xml:space="preserve">'.$safe.'</w:t></w:r></w:p>';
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
    $pdf->SetDirectionality('rtl');$pdf->SetTitle($meta['company'].' — مکاتبه رسمی');
    $html='<html lang="fa" dir="rtl"><body style="font-family:vazirmatn;direction:rtl">';
    if($meta['company_id']!==null&&function_exists('expense_pdf_company_logo')){
        $logo=expense_pdf_company_logo($meta['company_id']);if($logo!=='')$html.='<img src="'.e($logo).'" style="max-width:30mm;max-height:20mm">';
    }
    $used=false;foreach($meta['lines'] as $line){if(!$used&&isset($meta['body_html'],$meta['plain_body'])&&$line===$meta['plain_body']){$html.=$meta['body_html'];$used=true;}else $html.='<p>'.nl2br(e($line)).'</p>';}
    $pdf->WriteHTML($html.'</body></html>');return $pdf->OutputBinaryData();
}
function correspondence_export():void {
    require_permission('automation.view');if(!correspondence_ready())throw new RuntimeException('مهاجرت اتوماسیون لازم است.');
    [$scope,$uid]=correspondence_context();$id=(int)($_GET['id']??0);$type=(string)($_GET['export']??'');
    if($type==='attachment')correspondence_attachment_download($scope,$uid,$id,(int)($_GET['attachment_id']??0));
    $d=correspondence_get($id,$scope,$uid);
    if($d['status']!=='issued')throw new RuntimeException('خروجی رسمی فقط برای نامه صادرشده مجاز است.');
    $meta=correspondence_export_metadata($d);
    if($type==='docx'){$bytes=correspondence_docx_bytes($meta['lines']);$mime='application/vnd.openxmlformats-officedocument.wordprocessingml.document';$ext='docx';}
    elseif(in_array($type,['pdf','print'],true)){$bytes=correspondence_pdf_bytes($meta);$mime='application/pdf';$ext='pdf';}
    else throw new RuntimeException('نوع خروجی نامعتبر است.');
    header('Content-Type: '.$mime);header('Content-Disposition: '.($type==='print'?'inline':'attachment').'; filename="letter-'.$id.'.'.$ext.'"');
    header('Content-Length: '.strlen($bytes));header('Cache-Control: private, no-store');header('X-Content-Type-Options: nosniff');echo $bytes;exit;
}
