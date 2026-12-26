<?php
declare(strict_types=1);

/** Bounded reference-only import; no tenant customer or financial table writes. */
const REGISTRY_IMPORT_MAX_ROWS = 50000;
const SMS_AUDIENCE_MAX_BYTES = 5242880;
// Production imports remain capped at 50,000 rows; isolated integration fixtures may use a higher cap.
function registry_import_row_limit():int {
    $configured=function_exists('config')?config('REGISTRY_IMPORT_MAX_ROWS',(string)REGISTRY_IMPORT_MAX_ROWS):(getenv('REGISTRY_IMPORT_MAX_ROWS')?:(string)REGISTRY_IMPORT_MAX_ROWS);
    $cap=getenv('SODORYAR_INTEGRATION')==='1'?200000:50000;
    return max(5000,min($cap,(int)$configured));
}
function registry_import_display_number(int $number):string {
    return strtr((string)$number,['0'=>'۰','1'=>'۱','2'=>'۲','3'=>'۳','4'=>'۴','5'=>'۵','6'=>'۶','7'=>'۷','8'=>'۸','9'=>'۹']);
}
function registry_import_batch_size():int {
    $configured=function_exists('config')?config('REGISTRY_IMPORT_BATCH_SIZE','100'):(getenv('REGISTRY_IMPORT_BATCH_SIZE')?:'100');
    if(!is_string($configured)&&!is_int($configured))return 100;
    if(!preg_match('/^[0-9]{1,4}$/D',(string)$configured))return 100;
    return max(10,min(500,(int)$configured));
}
const REGISTRY_IMPORT_FIELDS = ['national_code','first_name','last_name','mobile','line_area','line_code','vehicle_plate'];

function registry_import_digits(string $s): string {
    return str_replace(['۰','۱','۲','۳','۴','۵','۶','۷','۸','۹','٠','١','٢','٣','٤','٥','٦','٧','٨','٩'],str_split('01234567890123456789'),$s);
}
function registry_import_text(string $s): string {
    return trim(preg_replace('/\s+/u',' ',str_replace(['ي','ك'],['ی','ک'],registry_import_digits($s))) ?? '');
}
function registry_import_valid_code(string $s): bool {
    if (!preg_match('/^[0-9]{10}$/D',$s) || count(array_unique(str_split($s)))===1) return false;
    $sum=0; for($i=0;$i<9;$i++) $sum+=(int)$s[$i]*(10-$i);
    $r=$sum%11; return (int)$s[9]===($r<2?$r:11-$r);
}
function registry_import_mobile(string $s): string {
    $s=preg_replace('/[\s()-]+/u','',registry_import_digits(trim($s)))??'';
    if (preg_match('/^(?:\+98|0098)9[0-9]{9}$/D',$s)) $s='0'.substr($s,-10);
    return $s;
}
function registry_import_map(array $header): array {
    $aliases=[
        'national_code'=>['کد ملی','کدملی','national_code'],
        'first_name'=>['نام','first_name'],
        'last_name'=>['نام خانوادگی','نام‌خانوادگی','last_name'],
        'mobile'=>['شماره تلفن همراه','شماره همراه','تلفن همراه','موبایل','mobile'],
        'line_area'=>['خط','نام خط','محدوده خط','line_area'],
        'line_code'=>['کد تاکسیران در خط','کد خط','line_code'],
        'vehicle_plate'=>['پلاک خودرو','شماره پلاک','پلاک','vehicle_plate']
    ];
    $map=[];
    foreach($header as $i=>$name) {
        $name=registry_import_text(ltrim((string)$name,"\xEF\xBB\xBF"));
        foreach($aliases as $field=>$labels) if(in_array($name,$labels,true)) {
            if(isset($map[$field])) throw new RuntimeException('ستون هویتی یا اطلاعاتی تکراری است.');
            $map[$field]=$i;
        }
    }
    foreach(['national_code','first_name','last_name'] as $field) if(!isset($map[$field])) throw new RuntimeException('ستون‌های کد ملی، نام و نام خانوادگی الزامی هستند.');
    return $map;
}
function registry_import_normalize(array $raw,array $map): array {
    $row=[];
    foreach(REGISTRY_IMPORT_FIELDS as $field) {
        $v=isset($map[$field])?($raw[$map[$field]]??''):'';
        if(is_int($v) && $v>=0 && $field==='national_code') $v=str_pad((string)$v,10,'0',STR_PAD_LEFT);
        if(is_int($v) && $field==='mobile' && strlen((string)$v)===10) $v='0'.$v;
        $row[$field]=registry_import_text((string)$v);
        if(preg_match('/[\x00-\x1F\x7F]/u',$row[$field])) throw new InvalidArgumentException('نویسه غیرمجاز');
    }
    if(!registry_import_valid_code($row['national_code'])) throw new InvalidArgumentException('کد ملی نامعتبر');
    if($row['first_name']==='' || $row['last_name']==='') throw new InvalidArgumentException('نام یا نام خانوادگی خالی');
    $row['mobile']=registry_import_mobile($row['mobile']);
    if($row['mobile']!=='' && !preg_match('/^09[0-9]{9}$/D',$row['mobile'])) throw new InvalidArgumentException('شماره همراه نامعتبر');
    foreach(['first_name'=>100,'last_name'=>100,'line_area'=>180,'line_code'=>60,'vehicle_plate'=>80] as $f=>$max) {
        if(!preg_match('//u',$row[$f]) || preg_match('/^.{0,'.$max.'}$/usD',$row[$f])!==1) throw new InvalidArgumentException('طول یا کدگذاری ستون نامعتبر');
    }
    return $row;
}
function registry_import_fingerprint(array $rows): string {
    ksort($rows,SORT_STRING);
    return hash('sha256',json_encode(array_values($rows),JSON_THROW_ON_ERROR|JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES));
}
function registry_import_xml(string $xml): DOMXPath {
    if(preg_match('/<!DOCTYPE|<!ENTITY/i',$xml)) throw new RuntimeException('ساختار XML غیرمجاز است.');
    $doc=new DOMDocument();
    if(!@$doc->loadXML($xml,LIBXML_NONET|LIBXML_COMPACT)) throw new RuntimeException('ساختار فایل اکسل معتبر نیست.');
    return new DOMXPath($doc);
}
/** Extract one bounded ZIP member to a private temporary file and stream its XML elements. */
function registry_import_xml_elements(ZipArchive $zip,string $entry,string $element):Generator {
    $stat=$zip->statName($entry);
    if(!$stat)throw new RuntimeException('بخش موردنیاز فایل اکسل پیدا نشد.');
    $path=tempnam(sys_get_temp_dir(),'sy-xlsx-');if($path===false)throw new RuntimeException('فضای موقت اکسل در دسترس نیست.');
    $reader=null;$in=null;$out=null;
    try{
        @chmod($path,0600);
        $in=$zip->getStream($entry);$out=fopen($path,'wb');
        if(!$in||!$out||stream_copy_to_stream($in,$out)!==(int)$stat['size'])throw new RuntimeException('خواندن جزء اکسل ناموفق است.');
        fclose($in);$in=null;fclose($out);$out=null;
        $reader=new XMLReader();
        if(!@$reader->open($path,null,LIBXML_NONET|LIBXML_COMPACT|LIBXML_NOERROR|LIBXML_NOWARNING))throw new RuntimeException('ساختار XML اکسل معتبر نیست.');
        $reader->setParserProperty(XMLReader::LOADDTD,false);
        $reader->setParserProperty(XMLReader::SUBST_ENTITIES,false);
        $old=libxml_use_internal_errors(true);libxml_clear_errors();
        try{
            while($reader->read()){
                if(in_array($reader->nodeType,[XMLReader::DOC_TYPE,XMLReader::ENTITY,XMLReader::ENTITY_REF],true))throw new RuntimeException('ساختار XML غیرمجاز است.');
                if($reader->nodeType===XMLReader::ELEMENT&&$reader->localName===$element){
                    $raw=$reader->readOuterXml();
                    if(strlen($raw)>2097152)throw new RuntimeException('حجم ردیف یا رشته اکسل بیش از حد مجاز است.');
                    yield registry_import_xml($raw);
                }
            }
            foreach(libxml_get_errors() as $error)if($error->level>=LIBXML_ERR_ERROR)throw new RuntimeException('ساختار XML اکسل ناقص یا نامعتبر است.');
        }finally{libxml_clear_errors();libxml_use_internal_errors($old);}
    }finally{
        if($reader)$reader->close();
        if(is_resource($in))fclose($in);if(is_resource($out))fclose($out);@unlink($path);
    }
}
/** Stream sheet and shared strings rather than loading the complete sheet DOM. */
function registry_import_xlsx(string $path): Generator {
    if(!class_exists('ZipArchive')||!class_exists('DOMDocument')||!class_exists('XMLReader'))throw new RuntimeException('افزونه خواندن اکسل در سرور فعال نیست.');
    $zip=new ZipArchive();if($zip->open($path)!==true)throw new RuntimeException('فایل اکسل معتبر نیست.');
    try{
        if($zip->numFiles>300)throw new RuntimeException('ساختار فایل اکسل بیش از حد بزرگ است.');
        for($i=0;$i<$zip->numFiles;$i++){
            $stat=$zip->statIndex($i);
            if(!$stat)throw new RuntimeException('ساختار فایل اکسل معتبر نیست.');
            if(str_contains(strtolower($stat['name']),'vbaproject'))throw new RuntimeException('فایل دارای ماکرو مجاز نیست.');
        }
        $shared=[];
        if($zip->locateName('xl/sharedStrings.xml')!==false){
            foreach(registry_import_xml_elements($zip,'xl/sharedStrings.xml','si') as $xp){
                $s='';foreach($xp->query('//*[local-name()="t"]') as $t)$s.=$t->textContent;
                $shared[]=$s;
                if(count($shared)>200000)throw new RuntimeException('تعداد رشته‌های مشترک اکسل بیش از حد مجاز است.');
            }
        }
        if($zip->locateName('xl/worksheets/sheet1.xml')===false)throw new RuntimeException('برگه اول اکسل موجود نیست.');
        // The rightmost formula-bearing column is an export/calculation column, not import data.
        // Discover it before streaming rows so its header and values are all consistently omitted.
        $ignoredFormulaColumn=0;
        foreach(registry_import_xml_elements($zip,'xl/worksheets/sheet1.xml','row') as $formulaRow){
            foreach($formulaRow->query('/*[local-name()="row"]/*[local-name()="c"]') as $formulaCell){
                if($formulaRow->query('./*[local-name()="f"]',$formulaCell)->length===0)continue;
                if(!preg_match('/^([A-Z]{1,3})[0-9]+$/D',$formulaCell->getAttribute('r'),$formulaAddress))throw new RuntimeException('آدرس سلول اکسل نامعتبر است.');
                $formulaColumn=0;foreach(str_split($formulaAddress[1]) as $ch)$formulaColumn=$formulaColumn*26+ord($ch)-64;
                if($formulaColumn>100)throw new RuntimeException('ستون تکراری یا بیش از حد مجاز.');
                $ignoredFormulaColumn=max($ignoredFormulaColumn,$formulaColumn);
            }
        }
        $line=0;
        foreach(registry_import_xml_elements($zip,'xl/worksheets/sheet1.xml','row') as $xp){
            $rowNode=$xp->query('/*[local-name()="row"]')->item(0);
            $physical=$rowNode?->getAttribute('r')??'';
            if($physical==='')$target=$line+1;
            elseif(!preg_match('/^[1-9][0-9]{0,6}$/D',$physical))throw new RuntimeException('شماره ردیف اکسل نامعتبر است.');
            else $target=(int)$physical;
            if($target<=$line)throw new RuntimeException('شماره ردیف '.$physical.' در فایل اکسل تکراری یا نامرتب است. فایل را در اکسل باز کنید و دوباره ذخیره کنید.');
            $maxRow=registry_import_row_limit()+1;
            $overLimit=$target>$maxRow;
            while(!$overLimit&&++$line<$target)yield [];
            $row=[];$seenColumns=[];
            foreach($xp->query('/*[local-name()="row"]/*[local-name()="c"]') as $c){
                if(!preg_match('/^([A-Z]{1,3})[0-9]+$/D',$c->getAttribute('r'),$m))throw new RuntimeException('آدرس سلول اکسل نامعتبر است.');
                $col=0;foreach(str_split($m[1]) as $ch)$col=$col*26+ord($ch)-64;
                if($col>100||isset($seenColumns[$col]))throw new RuntimeException('ستون تکراری یا بیش از حد مجاز.');
                $seenColumns[$col]=true;
                if($col===$ignoredFormulaColumn)continue;
                $hasFormula=$xp->query('./*[local-name()="f"]',$c)->length>0;
                if($hasFormula&&$xp->query('./*[local-name()="v"]',$c)->length===0)throw new RuntimeException('مقدار ذخیره‌شده برای فرمول سلول '.$c->getAttribute('r').' وجود ندارد؛ فایل را در اکسل محاسبه و ذخیره کنید.');
                $v=$xp->evaluate('string(./*[local-name()="v"])',$c);$type=$c->getAttribute('t');
                if($type==='s'){
                    if(!preg_match('/^[0-9]+$/D',$v)||!array_key_exists((int)$v,$shared))throw new RuntimeException('ارجاع رشته اکسل نامعتبر است.');
                    $v=$shared[(int)$v];
                }elseif($type==='inlineStr'){
                    $v='';foreach($xp->query('.//*[local-name()="t"]',$c) as $t)$v.=$t->textContent;
                }elseif(($type===''||$type==='n')&&preg_match('/^[0-9]{1,10}$/D',$v))$v=(int)$v;
                elseif($type==='e')throw new RuntimeException('سلول دارای خطای اکسل است.');
                if(strlen((string)$v)>10000)throw new RuntimeException('محتوای سلول بیش از حد مجاز است.');
                $row[$col-1]=$v;
            }
            if($overLimit){
                if(!array_filter($row,static fn($value)=>trim((string)$value)!==''))continue;
                throw new RuntimeException('فایل تا ردیف '.$physical.' ادامه دارد؛ سقف فعلی '.registry_import_display_number(registry_import_row_limit()).' ردیف داده است. ردیف‌های خالی انتهای فایل نادیده گرفته شدند؛ برای افزایش سقف با مدیر سامانه تماس بگیرید.');
            }
            $line=$target;
            if($row){$values=array_fill(0,max(array_keys($row))+1,'');foreach($row as $i=>$v)$values[$i]=$v;yield $values;}else yield [];
        }
    }finally{$zip->close();}
}
function registry_import_csv(string $path): Generator {
    $f=fopen($path,'rb');if(!$f)throw new RuntimeException('خواندن فایل ممکن نیست.');
    try { while(($row=fgetcsv($f,0,',','"',''))!==false)yield $row; } finally{fclose($f);}
}
function registry_import_parse(iterable $input): array {
    $map=null;$rows=[];$errors=[];$processed=0;$duplicates=0;$line=0;
    foreach($input as $raw) {
        $line++;
        if($line>registry_import_row_limit()+1)throw new RuntimeException('تعداد ردیف بیش از سقف تنظیم‌شده است.');
        if(count($raw)>100)throw new RuntimeException('تعداد ستون‌ها بیش از حد مجاز است.');
        if(!array_filter($raw,static fn($v)=>trim((string)$v)!==''))continue;
        if($map===null){$map=registry_import_map($raw);continue;}
        $processed++;
        try{$row=registry_import_normalize($raw,$map);}catch(InvalidArgumentException $ex){$errors[]=['row'=>$line,'reason'=>$ex->getMessage()];continue;}
        $id=$row['national_code'];
        if(isset($rows[$id])){
            if($rows[$id]!==$row)throw new RuntimeException('کد ملی تکراری با اطلاعات متعارض؛ فایل را اصلاح کنید.');
            $duplicates++;continue;
        }
        $rows[$id]=$row;
    }
    if($map===null||!$rows)throw new RuntimeException('هیچ ردیف معتبر برای ایمپورت یافت نشد.');
    ksort($rows,SORT_STRING);
    return ['rows'=>$rows,'errors'=>$errors,'processed'=>$processed,'duplicate_count'=>$duplicates,'content_hash'=>registry_import_fingerprint($rows)];
}
function registry_import_existing(array $rows,bool $lock=false): array {
    $found=[];
    foreach(array_chunk(array_keys($rows),250) as $ids){
        $q='SELECT national_code,first_name,last_name,mobile,line_area,line_code,vehicle_plate,imported_at,national_code_valid,source_name FROM global_drivers WHERE national_code IN ('.implode(',',array_fill(0,count($ids),'?')).') ORDER BY national_code'.($lock?' FOR UPDATE':'');
        foreach(query($q,$ids)->fetchAll() as $row)$found[$row['national_code']]=$row;
    }
    ksort($found,SORT_STRING);return $found;
}
function registry_import_plan(array $rows,array $existing): array {
    $changes=[];$new=0;$updated=0;$unchanged=0;
    foreach($rows as $id=>$row){
        $before=$existing[$id]??null;$after=$row;
        if($before!==null){
            foreach(REGISTRY_IMPORT_FIELDS as $f)if($after[$f]==='')$after[$f]=$before[$f];
            $old=array_intersect_key($before,array_flip(REGISTRY_IMPORT_FIELDS));
            // A blank optional incoming field preserves null as well as non-empty data.
            if($old===$after){$unchanged++;continue;}
            $updated++;
        }else{$new++;foreach(['mobile','line_area','line_code','vehicle_plate'] as $f)if($after[$f]==='')$after[$f]=null;}
        $changes[$id]=['before'=>$before,'after'=>$after];
    }
    return ['changes'=>$changes,'new'=>$new,'updated'=>$updated,'unchanged'=>$unchanged];
}
function registry_import_ready(): bool {
    foreach(['registry_import_state','registry_import_jobs','registry_import_changes'] as $table){
        try{query('SELECT 1 FROM '.$table.' LIMIT 0');}catch(PDOException $e){if($e->getCode()==='42S02')return false;throw $e;}
    }
    return true;
}
function registry_import_context(): array {
    $u=require_login();
    return ['actor'=>(int)$u['id'],'company'=>is_super()&&empty($_SESSION['selected_company'])?null:tenant_id()];
}
function registry_import_reference(string $date): string {
    $date=registry_import_digits(trim($date));
    if(preg_match('/^1[34]\d{2}[\/-]/D',$date))$date=jalali_to_gregorian_date($date);
    $dt=DateTimeImmutable::createFromFormat('!Y-m-d',$date);
    if(!$dt||$dt->format('Y-m-d')!==$date||$date>date('Y-m-d'))throw new RuntimeException('تاریخ مرجع معتبر و غیرآتی وارد کنید.');
    return $date;
}
function registry_import_today():string {
    return (new DateTimeImmutable('today',new DateTimeZone('Asia/Tehran')))->format('Y-m-d');
}
function registry_import_upload_error(array $upload):string {
    $error=(int)($upload['error']??UPLOAD_ERR_NO_FILE);
    if($error===UPLOAD_ERR_NO_FILE){
        $postLimit=(string)ini_get('post_max_size');$contentLength=(int)($_SERVER['CONTENT_LENGTH']??0);
        if($contentLength>0&&preg_match('/^\s*([0-9]+)\s*([KMG])?\s*$/iD',$postLimit,$m)){
            $factor=match(strtoupper($m[2]??'')){'K'=>1024,'M'=>1048576,'G'=>1073741824,default=>1};
            if((int)$m[1]>0&&$contentLength>(int)$m[1]*$factor)$error=UPLOAD_ERR_INI_SIZE;
        }
    }
    return match($error){
        UPLOAD_ERR_INI_SIZE,UPLOAD_ERR_FORM_SIZE=>'سرور فایل را به‌دلیل محدودیت بارگذاری PHP نپذیرفت؛ مقدار upload_max_filesize و post_max_size باید در تنظیمات هاست افزایش یابد.',
        UPLOAD_ERR_PARTIAL=>'بارگذاری فایل کامل نشد؛ دوباره تلاش کنید.',
        UPLOAD_ERR_NO_FILE=>'فایلی انتخاب نشده است.',
        default=>'بارگذاری فایل ناموفق است.'
    };
}
function registry_import_check_version(array $state,string $date,string $file,string $content): void {
    $dup=query('SELECT id FROM registry_import_jobs WHERE dataset=? AND (file_hash=? OR content_hash=?) LIMIT 1',['drivers',$file,$content])->fetchColumn();
    if($dup)throw new RuntimeException('این فایل یا محتوای آن قبلاً با موفقیت ثبت شده است؛ شماره عملیات: '.fa_digits((string)$dup));
    if($state['reference_date']!==null && $date<$state['reference_date'])throw new RuntimeException('تاریخ مرجع نمی‌تواند از آخرین نسخه ثبت‌شده قدیمی‌تر باشد.');
    if($state['reference_date']===null){
        // Legacy records have no authoritative source date; use a conservative floor.
        $floor=query('SELECT MAX(DATE(imported_at)) FROM global_drivers')->fetchColumn();
        if($floor && $date<$floor)throw new RuntimeException('تاریخ مرجع از تاریخ آخرین ثبت بانک موجود قدیمی‌تر است.');
    }
}
function registry_import_preview(array $upload,string $reference): array {
    $ctx=registry_import_context();
    if(($upload['error']??UPLOAD_ERR_NO_FILE)!==UPLOAD_ERR_OK)throw new RuntimeException(registry_import_upload_error($upload));
    if(!is_uploaded_file((string)($upload['tmp_name']??'')))throw new RuntimeException('فایل بارگذاری‌شده معتبر نیست.');
    $path=$upload['tmp_name'];$size=filesize($path);
    if(!$size)throw new RuntimeException('فایل بارگذاری‌شده خالی است.');
    $ext=strtolower(pathinfo((string)$upload['name'],PATHINFO_EXTENSION));
    if(!in_array($ext,['csv','xlsx'],true))throw new RuntimeException('فقط فایل CSV یا XLSX مجاز است.');
    $reference=registry_import_today();
    $file=hash_file('sha256',$path);
    return registry_import_preview_rows($ext==='csv'?registry_import_csv($path):registry_import_xlsx($path),$reference,$file);
}
function registry_import_preview_rows(iterable $input,string $reference,string $file):array {
    $ctx=registry_import_context();$p=registry_import_parse($input);
    $state=query('SELECT reference_date,last_job_id FROM registry_import_state WHERE dataset=?',['drivers'])->fetch();
    if(!$state)throw new RuntimeException('مهاجرت ایمپورت کامل نشده است.');
    registry_import_check_version($state,$reference,$file,$p['content_hash']);
    $existing=registry_import_existing($p['rows']);
    $plan=registry_import_plan($p['rows'],$existing);
    if(!$plan['changes'])throw new RuntimeException('فایل هیچ تغییر معتبری ایجاد نمی‌کند.');
    return $p+['context'=>$ctx,'file_hash'=>$file,'reference'=>$reference,'state'=>$state,'snapshot'=>hash('sha256',json_encode($existing,JSON_THROW_ON_ERROR)),'counts'=>array_intersect_key($plan,array_flip(['new','updated','unchanged'])),'token'=>bin2hex(random_bytes(24)),'expires'=>time()+900];
}
function registry_import_apply(array $p): int {
    require_permission('imports.execute');return registry_import_apply_context($p,registry_import_context());
}
function registry_import_apply_context(array $p,array $ctx,?callable $finish=null,?callable $progress=null): int {
    if($p['context']!==$ctx||$p['expires']<time())throw new RuntimeException('پیش‌نمایش منقضی شده یا متعلق به نشست دیگری است.');
    $db=db();$db->beginTransaction();
    try{
        $state=query('SELECT reference_date,last_job_id FROM registry_import_state WHERE dataset=? FOR UPDATE',['drivers'])->fetch();
        if(!$state||$state!==$p['state'])throw new RuntimeException('بانک اطلاعات در فاصله پیش‌نمایش تغییر کرده است؛ دوباره بررسی کنید.');
        registry_import_check_version($state,$p['reference'],$p['file_hash'],$p['content_hash']);
        $existing=registry_import_existing($p['rows'],true);
        if(!hash_equals($p['snapshot'],hash('sha256',json_encode($existing,JSON_THROW_ON_ERROR))))throw new RuntimeException('اطلاعات بانک بعد از پیش‌نمایش تغییر کرده است.');
        $plan=registry_import_plan($p['rows'],$existing);
        query('INSERT INTO registry_import_jobs(dataset,company_id,actor_id,reference_date,file_hash,content_hash,processed,inserted_count,updated_count,unchanged_count,invalid_count,duplicate_count) VALUES(?,?,?,?,?,?,?,?,?,?,?,?)',['drivers',$ctx['company'],$ctx['actor'],$p['reference'],$p['file_hash'],$p['content_hash'],$p['processed'],$plan['new'],$plan['updated'],$plan['unchanged'],count($p['errors']),(int)($p['duplicate_count']??0)]);
        $job=(int)$db->lastInsertId();
        $inserts=[];$updates=[];$logs=[];
        foreach($plan['changes'] as $id=>$change){
            $after=$change['after'];
            $write=$after+['national_code_valid'=>1,'source_name'=>'registry_import'];
            if($change['before']===null)$inserts[]=array_values($write);
            else $updates[$id]=$write;
            $logs[]=[$job,(string)$id,$change['before']===null?null:json_encode($change['before'],JSON_THROW_ON_ERROR|JSON_UNESCAPED_UNICODE),json_encode($after,JSON_THROW_ON_ERROR|JSON_UNESCAPED_UNICODE)];
        }
        $done=0;$advance=static function(int $count)use(&$done,$progress,$plan):void{$done+=$count;if($progress)$progress($done,count($plan['changes']));};
        if($progress)$progress(0,count($plan['changes']));
        registry_batch_insert('global_drivers',[...REGISTRY_IMPORT_FIELDS,'national_code_valid','source_name'],$inserts,$advance);
        registry_batch_update('global_drivers','national_code',[...array_slice(REGISTRY_IMPORT_FIELDS,1),'national_code_valid','source_name'],$updates,null,$advance);
        registry_batch_insert('registry_import_changes',['job_id','national_code','before_data','after_data'],$logs);
        // Completion timestamp is the watermark for conservative reversal conflict checks.
        query('UPDATE registry_import_jobs SET created_at=NOW() WHERE id=?',[$job]);
        query('UPDATE registry_import_state SET reference_date=?,last_job_id=? WHERE dataset=?',[$p['reference'],$job,'drivers']);
        query('INSERT INTO activity_logs(company_id,user_id,action,details) VALUES(?,?,?,?)',[$ctx['company'],$ctx['actor'],'registry.import','job_id='.$job]);
        if($finish)$finish($job);
        $db->commit();return $job;
    }catch(Throwable $e){if($db->inTransaction())$db->rollBack();throw $e;}
}

/** Fixed internal table/column names; values are always prepared parameters. */
function registry_batch_insert(string $table,array $cols,array $rows,?callable $progress=null):void {
    if(!$rows)return;
    if(!in_array($table,['global_drivers','registry_import_changes','registry_reference_records','registry_reference_changes'],true))throw new LogicException('Invalid batch table');
    foreach($cols as $col)if(!preg_match('/^[a-z_]+$/D',$col))throw new LogicException('Invalid batch column');
    $width=count($cols);$tuple='('.implode(',',array_fill(0,$width,'?')).')';
    foreach(array_chunk($rows,registry_import_batch_size()) as $chunk){
        $params=[];
        foreach($chunk as $row){if(count($row)!==$width)throw new LogicException('Invalid batch width');array_push($params,...array_values($row));}
        query('INSERT INTO '.$table.'('.implode(',',$cols).') VALUES '.implode(',',array_fill(0,count($chunk),$tuple)),$params);
        if($progress)$progress(count($chunk));
    }
}
function registry_batch_update(string $table,string $key,array $fields,array $rows,?string $dataset=null,?callable $progress=null):void {
    if(!$rows)return;
    if(!(($table==='global_drivers'&&$key==='national_code'&&$dataset===null)||($table==='registry_reference_records'&&$key==='identity_key'&&$dataset!==null)))throw new LogicException('Invalid batch target');
    foreach($fields as $field)if(!preg_match('/^[a-z_]+$/D',$field))throw new LogicException('Invalid update column');
    foreach(array_chunk($rows,registry_import_batch_size(),true) as $chunk){
        $params=[];$sets=[];
        foreach($fields as $field){
            $cases=[];foreach($chunk as $id=>$row){$cases[]='WHEN ? THEN ?';array_push($params,(string)$id,$row[$field]);}
            $sets[]=$field.'=CASE '.$key.' '.implode(' ',$cases).' ELSE '.$field.' END';
        }
        $where=$key.' IN ('.implode(',',array_fill(0,count($chunk),'?')).')';
        foreach(array_keys($chunk) as $id)$params[]=(string)$id;
        if($dataset!==null){$where.=' AND dataset=?';$params[]=$dataset;}
        query('UPDATE '.$table.' SET '.implode(',',$sets).' WHERE '.$where,$params);
        if($progress)$progress(count($chunk));
    }
}
