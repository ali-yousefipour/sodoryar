<?php
declare(strict_types=1);
/** Rebuild an allowlisted fragment; never preserve arbitrary attributes, styles, URLs or active content. */
function correspondence_clean_html(string $input):array {
    if(strlen($input)>300000||!preg_match('//u',$input)||preg_match('/<!DOCTYPE|<!ENTITY/i',$input))throw new RuntimeException('محتوای نامه نامعتبر یا بیش از حد مجاز است.');
    $doc=new DOMDocument('1.0','UTF-8');
    if(!@$doc->loadHTML('<?xml encoding="UTF-8"><!DOCTYPE html><html><body>'.$input.'</body></html>',LIBXML_NONET|LIBXML_NOERROR|LIBXML_NOWARNING))throw new RuntimeException('ساختار متن نامه نامعتبر است.');
    $body=$doc->getElementsByTagName('body')->item(0);$count=0;
    $safeTags=['p','div','br','b','strong','i','em','u','s','sub','sup','ul','ol','li','table','tbody','thead','tr','th','td','h2','h3','blockquote','span','hr','font'];
    $drop=['script','style','iframe','object','embed','svg','math','template','form','input','button','textarea','select','noscript','meta','link','base','img','video','audio'];
    $walk=function(DOMNode $node,int $depth=0)use(&$walk,&$count,$safeTags,$drop):string {
        if(++$count>15000||$depth>40)throw new RuntimeException('ساختار متن بیش از حد پیچیده است.');
        if($node instanceof DOMText)return htmlspecialchars($node->nodeValue,ENT_QUOTES|ENT_SUBSTITUTE,'UTF-8');
        if(!$node instanceof DOMElement)return '';
        $tag=strtolower($node->tagName);
        if(in_array($tag,$drop,true))return '';
        $inside='';foreach($node->childNodes as $child)$inside.=$walk($child,$depth+1);
        if($tag==='a'){
            $url=$node->getAttribute('href');
            if(strlen($url)<=2048&&filter_var($url,FILTER_VALIDATE_URL)&&strtolower((string)parse_url($url,PHP_URL_SCHEME))==='https'&&!parse_url($url,PHP_URL_USER))return '<a href="'.htmlspecialchars($url,ENT_QUOTES|ENT_SUBSTITUTE,'UTF-8').'" rel="noopener noreferrer">'.$inside.'</a>';
            return $inside;
        }
        if(!in_array($tag,$safeTags,true))return $inside;
        if($tag==='br')return '<br>';
        $style=$node->getAttribute('style');$classes=[];
        $allowedClasses=['letter-align-(?:right|left|center|justify)','letter-dir-(?:rtl|ltr)','letter-size-(?:10|12|14|16|18|20|24|28|32)','letter-font-(?:tahoma|arial|serif)','letter-color-(?:black|navy|blue|red|green|gray|purple)','letter-highlight-(?:yellow|green|blue)','letter-line-(?:compact|normal|relaxed)','letter-page-break','letter-divider'];
        foreach(preg_split('/\s+/',trim($node->getAttribute('class')))?:[] as $class){
            foreach($allowedClasses as $pattern)if(preg_match('/^'.$pattern.'$/D',$class)){$classes[]=$class;break;}
        }
        $align=$node->getAttribute('align');$direction=strtolower($node->getAttribute('dir'));
        if(preg_match('/(?:^|;)\s*text-align\s*:\s*(right|left|center|justify)\s*(?:;|$)/i',$style,$m))$align=strtolower($m[1]);
        if(preg_match('/(?:^|;)\s*direction\s*:\s*(rtl|ltr)\s*(?:;|$)/i',$style,$m))$direction=strtolower($m[1]);
        if(in_array($align,['right','left','center','justify'],true))$classes[]='letter-align-'.$align;
        if(in_array($direction,['rtl','ltr'],true))$classes[]='letter-dir-'.$direction;
        $fontFace=strtolower(trim($node->getAttribute('face')));
        if(preg_match('/(?:^|;)\s*font-family\s*:\s*["\']?\s*(tahoma|arial|serif)\b/i',$style,$m))$fontFace=strtolower($m[1]);
        if(in_array($fontFace,['tahoma','arial','serif'],true))$classes[]='letter-font-'.$fontFace;
        $fontSize=$node->getAttribute('size');
        if(preg_match('/(?:^|;)\s*font-size\s*:\s*(10|12|14|16|18|20|24|28|32)(?:px|pt)\s*(?:;|$)/i',$style,$m))$fontSize=$m[1];
        if(preg_match('/^(10|12|14|16|18|20|24|28|32)$/D',$fontSize))$classes[]='letter-size-'.$fontSize;
        $palette=['black'=>['#000000','rgb(0, 0, 0)'],'navy'=>['#1f3a5f','rgb(31, 58, 95)'],'blue'=>['#1565c0','rgb(21, 101, 192)'],'red'=>['#c62828','rgb(198, 40, 40)'],'green'=>['#2e7d32','rgb(46, 125, 50)'],'gray'=>['#616161','rgb(97, 97, 97)'],'purple'=>['#6a1b9a','rgb(106, 27, 154)']];
        $color=strtolower(trim($node->getAttribute('color')));$background=strtolower(trim($node->getAttribute('data-letter-highlight')));
        if(preg_match('/(?:^|;)\s*color\s*:\s*([^;]+)\s*(?:;|$)/i',$style,$m))$color=strtolower(trim($m[1]));
        if(preg_match('/(?:^|;)\s*background-color\s*:\s*([^;]+)\s*(?:;|$)/i',$style,$m))$background=strtolower(trim($m[1]));
        foreach($palette as $name=>$values){if(in_array($color,$values,true))$classes[]='letter-color-'.$name;if(in_array($background,$values,true))$classes[]='letter-highlight-'.$name;}
        if(in_array($background,['yellow','#fff59d','rgb(255, 245, 157)'],true))$classes[]='letter-highlight-yellow';
        if(in_array($background,['#c8e6c9','rgb(200, 230, 201)'],true))$classes[]='letter-highlight-green';
        if(in_array($background,['#bbdefb','rgb(187, 222, 251)'],true))$classes[]='letter-highlight-blue';
        if(preg_match('/(?:^|;)\s*line-height\s*:\s*(1\.4|1\.8|2)\s*(?:;|$)/i',$style,$m))$classes[]='letter-line-'.(['1.4'=>'compact','1.8'=>'normal','2'=>'relaxed'][$m[1]]??'normal');
        $classes=array_values(array_unique($classes));$attr=$classes?' class="'.implode(' ',$classes).'"':'';
        if(in_array($tag,['td','th'],true))foreach(['colspan','rowspan'] as $key){$v=$node->getAttribute($key);if(preg_match('/^[1-9][0-9]?$/D',$v)&&(int)$v<=20)$attr.=' '.$key.'="'.(int)$v.'"';}
        if($tag==='hr')return '<hr'.(str_contains($attr,'letter-page-break')?' class="letter-page-break"':' class="letter-divider"').'>';
        if($tag==='font')$tag='span';
        if(preg_match('/(?:^|;)\s*font-weight\s*:\s*(?:bold|[6-9]00)\s*(?:;|$)/i',$style,$m)&&!in_array($node->tagName,['b','strong'],true))$inside='<strong>'.$inside.'</strong>';
        if(preg_match('/(?:^|;)\s*font-style\s*:\s*italic\s*(?:;|$)/i',$style,$m)&&!in_array($node->tagName,['i','em'],true))$inside='<em>'.$inside.'</em>';
        if(preg_match('/(?:^|;)\s*text-decoration(?:-line)?\s*:\s*[^;]*(underline|line-through)/i',$style,$m)&&!in_array($node->tagName,['u','s'],true))$inside=$m[1]==='underline'?'<u>'.$inside.'</u>':'<s>'.$inside.'</s>';
        return '<'.$tag.$attr.'>'.$inside.'</'.$tag.'>';
    };
    $html='';if($body)foreach($body->childNodes as $node)$html.=$walk($node);
    $plain=html_entity_decode(strip_tags(preg_replace('/<\/(?:p|div|li|tr|h2|h3|blockquote)>|<br\s*\/?\s*>|<hr\b[^>]*>/i',"\n",$html)),ENT_QUOTES|ENT_HTML5,'UTF-8');
    $plain=trim(preg_replace('/\n{3,}/',"\n\n",$plain)??'');
    if($plain===''||mb_strlen($plain)>50000)throw new RuntimeException('متن نامه خالی یا طولانی است.');
    return ['html'=>$html,'plain'=>$plain];
}
function correspondence_rich_html(array $d):string {
    $html=query('SELECT html FROM correspondence_rich_content WHERE correspondence_id=?',[$d['id']])->fetchColumn();
    return $html===false?'<p>'.nl2br(e($d['body'])).'</p>':(string)$html;
}
function correspondence_rich_editor(?array $d,?string $initialHtml=null,?string $plainOverride=null):void {
    $plain=$plainOverride??(string)($d['body']??'');
    if($initialHtml!==null){
        try{$clean=correspondence_clean_html($initialHtml);$html=$clean['html'];if(trim($plain)==='')$plain=$clean['plain'];}
        catch(Throwable){$html='<p><br></p>';}
    }else $html=$d?correspondence_rich_html($d):'<p><br></p>';
    echo '<label id="letterBodyLabel" class="wide correspondence-editor-label" for="letterBodyPlain">متن نامه</label><div class="letter-editor wide" data-letter-editor><div class="letter-toolbar" role="toolbar" aria-label="قالب‌بندی نامه">';
    $groups=[
        'ویرایش'=>['newPage'=>'صفحه تازه','cut'=>'برش','copy'=>'رونوشت','paste'=>'چسباندن متن','pasteWord'=>'چسباندن از Word','undo'=>'واگرد','redo'=>'ازنو','find'=>'یافتن','replace'=>'جایگزینی','selectAll'=>'انتخاب همه','formatPainter'=>'قلم‌مو','removeFormat'=>'پاک‌کردن قالب'],
        'قالب متن'=>['bold'=>'پررنگ','italic'=>'مورب','underline'=>'زیرخط','strikeThrough'=>'خط‌خورده','subscript'=>'زیرنویس','superscript'=>'بالانویس'],
        'چیدمان'=>['insertUnorderedList'=>'فهرست نشانه‌دار','insertOrderedList'=>'فهرست شماره‌دار','indent'=>'افزایش تورفتگی','outdent'=>'کاهش تورفتگی','justifyRight'=>'راست‌چین','justifyCenter'=>'وسط‌چین','justifyLeft'=>'چپ‌چین','justifyFull'=>'تمام‌چین','direction-rtl'=>'جهت راست به چپ','direction-ltr'=>'جهت چپ به راست'],
        'افزودن'=>['link'=>'پیوند HTTPS','table'=>'جدول ۲×۲','horizontalRule'=>'خط جداکننده','pageBreak'=>'پایان صفحه','special'=>'نشانه ویژه','attachment'=>'پیوست تصویر'],
        'نمایش'=>['maximize'=>'بزرگ‌نمایی ویرایشگر','showBlocks'=>'نمایش بلوک‌ها'],
    ];
    foreach($groups as $group=>$buttons){echo '<div class="letter-toolbar__group" role="group" aria-label="'.e($group).'">';foreach($buttons as $cmd=>$label)echo '<button type="button" class="secondary small" data-letter-cmd="'.e($cmd).'">'.e($label).'</button>';echo '</div>';}
    echo '<div class="letter-toolbar__group letter-toolbar__selects" role="group" aria-label="تنظیم قلم و رنگ"><label>قلم<select aria-label="قلم متن" data-letter-select="font"><option value="tahoma">تاهوما</option><option value="arial">Arial</option><option value="serif">سریف</option></select></label><label>اندازه<select aria-label="اندازه قلم" data-letter-select="size"><option value="14">۱۴</option><option value="16">۱۶</option><option value="18">۱۸</option><option value="20">۲۰</option><option value="24">۲۴</option><option value="28">۲۸</option><option value="32">۳۲</option></select></label><label>رنگ<select aria-label="رنگ متن" data-letter-select="color"><option value="black">مشکی</option><option value="navy">سرمه‌ای</option><option value="blue">آبی</option><option value="red">قرمز</option><option value="green">سبز</option><option value="gray">خاکستری</option><option value="purple">بنفش</option></select></label><label>برجسته‌سازی<select aria-label="رنگ زمینه متن" data-letter-select="highlight"><option value="">بدون زمینه</option><option value="yellow">زرد</option><option value="green">سبز</option><option value="blue">آبی</option></select></label><label>فاصله سطر<select aria-label="فاصله خطوط" data-letter-select="line"><option value="normal">معمولی</option><option value="compact">فشرده</option><option value="relaxed">باز</option></select></label><label>سبک بند<select aria-label="سبک بند" data-letter-select="block"><option value="p">بند عادی</option><option value="h2">عنوان</option><option value="h3">زیرعنوان</option><option value="blockquote">نقل‌قول</option></select></label></div>';
    echo '</div><textarea id="letterBodyPlain" name="body" rows="10" maxlength="50000" required data-letter-plain>'.e($plain).'</textarea><div contenteditable="true" role="textbox" aria-multiline="true" aria-labelledby="letterBodyLabel" lang="fa" dir="rtl" spellcheck="true" data-letter-content hidden>'.$html.'</div><input type="hidden" name="body_html" data-letter-html value=""><p class="letter-editor-status" role="status" aria-live="polite" data-letter-status></p></div>';
}
function correspondence_notice(int $id,string $scope,int $uid,string $kind,string $key):void {
    query('INSERT INTO correspondence_notifications(correspondence_id,scope_key,user_id,event_kind,event_key) VALUES(?,?,?,?,?) ON DUPLICATE KEY UPDATE id=id',[$id,$scope,$uid,$kind,$key]);
}
function correspondence_notice_for(int $id,string $scope,int $uid,string $kind,string $suffix):void {
    correspondence_notice($id,$scope,$uid,$kind,$id.':'.$kind.':'.$suffix);
}
function correspondence_notice_rows(string $scope,int $uid,int $limit=100):array {
    $limit=max(1,min(100,$limit));
    return query('SELECT n.id,n.correspondence_id,n.event_kind,n.read_at,n.created_at FROM correspondence_notifications n JOIN correspondences d ON d.id=n.correspondence_id JOIN correspondence_mailbox m ON m.correspondence_id=d.id AND m.scope_key=n.scope_key AND m.user_id=n.user_id WHERE '.correspondence_access_sql().' AND m.deleted_at IS NULL ORDER BY n.id DESC LIMIT '.$limit,[$scope,$uid,can('automation.view_confidential')?1:0])->fetchAll();
}
function correspondence_notice_render(string $scope,int $uid):void {
    $labels=['received'=>'نامه جدید','urgent'=>'نامه فوری','approval'=>'درخواست تأیید','signature'=>'درخواست صدور','referral'=>'ارجاع جدید','rejected'=>'نامه بازگردانده شد','response'=>'پاسخ جدید','voided'=>'ابطال نامه'];
    echo '<section class="card"><h2>اعلان‌های کارتابل</h2><div class="table-wrap"><table><thead><tr><th>رویداد</th><th>زمان</th><th>وضعیت</th><th>نامه</th></tr></thead><tbody>';
    foreach(correspondence_notice_rows($scope,$uid) as $r)echo '<tr><td>'.e($labels[$r['event_kind']]??'رویداد نامه').'</td><td>'.e(jalali_datetime($r['created_at'])).'</td><td>'.($r['read_at']?'خوانده‌شده':'جدید').'</td><td><a href="?page=correspondence&id='.(int)$r['correspondence_id'].'">مشاهده نامه</a></td></tr>';
    echo '</tbody></table></div></section>';
    $today=(new DateTimeImmutable('now',new DateTimeZone('Asia/Tehran')))->format('Y-m-d');$until=(new DateTimeImmutable($today))->modify('+3 days')->format('Y-m-d');
    $rows=query("SELECT DISTINCT d.id,r.due_at FROM correspondence_referrals r JOIN correspondences d ON d.id=r.correspondence_id JOIN correspondence_mailbox m ON m.correspondence_id=d.id WHERE ".correspondence_access_sql().' AND r.scope_key=m.scope_key AND r.to_user=m.user_id AND r.completed_at IS NULL AND r.due_at<=? AND m.deleted_at IS NULL ORDER BY r.due_at LIMIT 100',[$scope,$uid,can('automation.view_confidential')?1:0,$until])->fetchAll();
    echo '<section class="card"><h2>یادآوری مهلت اقدامات</h2>';
    foreach($rows as $r)echo '<p><a href="?page=correspondence&id='.(int)$r['id'].'">'.($r['due_at']<$today?'مهلت گذشته':'نزدیک به مهلت').' — '.e(jalali_datetime($r['due_at'],true)).'</a></p>';
    if(!$rows)echo '<p>اقدام نزدیک به مهلت یا معوق وجود ندارد.</p>';
    echo '</section>';
}
function correspondence_read_receipts(array $d,string $scope,int $uid):void {
    if($d['sender_scope']!==$scope||(int)$d['created_by']!==$uid||!in_array($d['status'],['issued','voided'],true))return;
    $rows=query("SELECT r.recipient_scope,COUNT(*) total,COALESCE(SUM(m.read_at IS NOT NULL),0) seen,MAX(m.read_at) last_seen FROM correspondence_recipients r LEFT JOIN correspondence_mailbox m ON m.correspondence_id=r.correspondence_id AND m.scope_key=r.recipient_scope AND m.user_id=r.recipient_user_id WHERE r.correspondence_id=? GROUP BY r.recipient_scope",[$d['id']])->fetchAll();
    echo '<section class="card"><h2>وضعیت دریافت و مشاهده گیرندگان</h2>';
    foreach($rows as $r){$cid=correspondence_scope_company($r['recipient_scope']);$name=$cid===null?'مدیریت کل':(string)query('SELECT name FROM companies WHERE id=?',[$cid])->fetchColumn();echo '<p>'.e($name).' — '.e(fa_digits($r['seen'])).' از '.e(fa_digits($r['total'])).' مشاهده — '.e(jalali_datetime($r['last_seen'])).'</p>';}
    echo '</section>';
}
