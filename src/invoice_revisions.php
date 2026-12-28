<?php
declare(strict_types=1);

function invoice_revisions_ready(): bool {
    static $ready=null;
    return $ready??=(bool)query("SELECT 1 FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='invoice_revisions'")->fetchColumn();
}
function invoice_revision_items(int $tenant,int $invoiceId): array {
    return query('SELECT service_id,service_title,price FROM invoice_items WHERE company_id=? AND invoice_id=? ORDER BY id',[$tenant,$invoiceId])->fetchAll();
}
function invoice_revision_version(array $invoice,array $items): string {
    return hash('sha256',json_encode([(string)$invoice['total_amount'],(string)($invoice['invoice_date']?:substr($invoice['created_at'],0,10)),$items],JSON_THROW_ON_ERROR));
}
/** Reconcile a directly edited invoice total to the item ledger without touching receipts. */
function invoice_revision_reconcile_total(array $after,int $sum,mixed $requested,bool $override): array {
    $raw=trim((string)$requested);
    if($raw==='')return [$after,$sum];
    $desired=invoice_payment_amount($raw);
    if($desired===$sum)return [$after,$sum];
    if(!$after)throw new RuntimeException('حداقل یک قلم فاکتور الزامی است.');
    $last=count($after)-1;
    $adjusted=$after[$last]['price']+($desired-$sum);
    if($adjusted<=0)throw new RuntimeException('مبلغ کل از جمع سایر اقلام کمتر است؛ ابتدا مبلغ یا تعداد اقلام را اصلاح کنید.');
    if($after[$last]['service_id']!==null&&!$override)
        throw new RuntimeException('تغییر مبلغ کل، تعرفه آخرین خدمت را تغییر می‌دهد؛ تأیید استثنای تعرفه الزامی است.');
    $after[$last]['price']=$adjusted;
    return [$after,$desired];
}
/** Current receipt fingerprint guards against overwriting concurrent receipt edits. */
function invoice_revision_payment_version(array $payments): string {
    $rows=[];
    foreach($payments as $p)$rows[]=[
        (int)$p['id'],(string)$p['payment_method'],(string)$p['amount'],
        (string)($p['terminal_id']??''),(string)($p['tracking_number']??''),
        (string)($p['reference_number']??''),(string)$p['paid_at']
    ];
    return hash('sha256',json_encode($rows,JSON_THROW_ON_ERROR|JSON_UNESCAPED_UNICODE));
}
/** An optional evidence upload is stored in the database, never in the web document root. */
function invoice_revision_evidence_ready(): bool {
    static $ready=null;
    return $ready??=(bool)query("SELECT 1 FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='invoice_revision_evidence'")->fetchColumn();
}
function invoice_revision_upload_hash(array $file): string {
    if(($file['error']??UPLOAD_ERR_NO_FILE)!==UPLOAD_ERR_OK)throw new RuntimeException('بارگذاری مستند با خطا مواجه شد.');
    $size=(int)($file['size']??0);
    $tmp=(string)($file['tmp_name']??'');
    if($size<1||$size>5*1024*1024||!is_uploaded_file($tmp))throw new RuntimeException('فایل مستند باید معتبر و حداکثر ۵ مگابایت باشد.');
    $type=(new finfo(FILEINFO_MIME_TYPE))->file($tmp);
    if(!in_array($type,['application/pdf','image/jpeg','image/png'],true))throw new RuntimeException('مستند فقط با قالب PDF، JPG یا PNG پذیرفته می‌شود.');
    return hash_file('sha256',$tmp);
}
function invoice_revision_store_evidence(int $tenant,int $invoiceId,int $revisionId,int $actor,array $file,string $sha): void {
    $tmp=(string)$file['tmp_name'];
    $mime=(new finfo(FILEINFO_MIME_TYPE))->file($tmp);
    $name=trim((string)($file['name']??''));
    $name=mb_substr(preg_replace('/[\\\\\/\x00-\x1f\x7f]+/u','-',basename($name))??'document',0,180);
    if($name==='')$name='document';
    $bytes=file_get_contents($tmp);
    if($bytes===false||hash('sha256',$bytes)!==$sha)throw new RuntimeException('صحت فایل مستند تأیید نشد.');
    query('INSERT INTO invoice_revision_evidence(company_id,invoice_id,revision_id,uploaded_by,file_name,mime_type,content_sha256,file_size,file_bytes) VALUES(?,?,?,?,?,?,?,?,?)',
        [$tenant,$invoiceId,$revisionId,$actor,$name,$mime,$sha,strlen($bytes),$bytes]);
}
/** Apply only actual changes to original receipt metadata inside the same transaction. */
function invoice_revision_correct_receipts(int $tenant,int $invoiceId,mixed $posted,string $reason): array {
    if($posted===null)return [];
    if(!is_array($posted)||!array_is_list($posted))throw new RuntimeException('ساختار تراکنش‌ها معتبر نیست.');
    $old=get_invoice_payment_rows($tenant,$invoiceId);
    if(count($posted)!==count($old))throw new RuntimeException('تعداد دریافت‌های ثبت‌شده قابل تغییر نیست.');
    $newAmountSum=0;$changed=false;
    foreach($old as $i=>$row){
        $candidate=$posted[$i]??null;
        if(!is_array($candidate)||(int)($candidate['id']??0)!==(int)$row['id'])
            throw new RuntimeException('ترتیب یا شناسه رسیدهای فاکتور تغییر کرده است.');
        // Validate every requested receipt amount as an actual corrected receipt,
        // not as a change to the invoice total or as an invented second payment.
        $newAmountSum=invoice_checked_sum($newAmountSum,invoice_payment_amount($candidate['amount']??''));
        foreach(['method'=>'payment_method','amount'=>'amount','tracking'=>'tracking_number',
                 'reference'=>'reference_number','terminal'=>'terminal_id'] as $field=>$oldField){
            $v=trim(ascii_digits((string)($candidate[$field]??'')));
            if($field==='amount'){
                $v=(string)invoice_payment_amount($v);
            }
            if($v!==trim(ascii_digits((string)($row[$oldField]??''))))$changed=true;
        }
    }
    if(!$changed)return [];
    $replacement=invoice_payment_rows(array_map(static function($row){
        unset($row['id']);return $row;
    },$posted),$newAmountSum);
    $changes=correct_invoice_payment_rows($tenant,$invoiceId,$old,$replacement,$reason,true);
    $current=get_invoice_payment_rows($tenant,$invoiceId);
    $first=$current[0]??null;
    if($first){
        query('UPDATE invoices SET payment_type=?,pos_ref=? WHERE company_id=? AND id=?',
            [$first['payment_method'],count($current)===1&&$first['payment_method']==='pos'?$first['tracking_number']:null,$tenant,$invoiceId]);
    }
    return $changes;
}
/** Correct an open-period sale without rewriting actual receipt movements. */
function invoice_revision_save(int $tenant,int $invoiceId,array $input): void {
    require_permission('invoices.payment_edit');require_permission('finance.reconcile');
    if(!invoice_revisions_ready()||!invoice_payment_ledger_ready())throw new RuntimeException('مهاجرت‌های ۰۱۶ و ۰۳۳ لازم است.');
    $actor=(int)user()['id'];$reason=trim((string)($input['reason']??''));
    $key=(string)($input['request_key']??'');$version=(string)($input['version']??'');
    $date=ascii_digits(trim((string)($input['invoice_date']??'')));$parsed=DateTimeImmutable::createFromFormat('!Y-m-d',$date);
    $rows=$input['items']??null;
    if(!$invoiceId||!$parsed||$parsed->format('Y-m-d')!==$date||$date>date('Y-m-d')||mb_strlen($reason)<5||mb_strlen($reason)>500||!preg_match('/^[a-f0-9]{64}$/D',$key)||!preg_match('/^[a-f0-9]{64}$/D',$version)||!is_array($rows)||!array_is_list($rows)||count($rows)>1000)throw new RuntimeException('اطلاعات اصلاحیه نامعتبر است.');
    $override=($input['tariff_override']??'')==='1';
    $evidenceRef=trim((string)($input['evidence_reference']??''));
    if(mb_strlen($evidenceRef)>200)throw new RuntimeException('مشخصات مستند بیش از حد طولانی است.');
    // Supporting reference and upload are optional; only the change reason is mandatory.
    if($evidenceRef!==''&&mb_strlen($evidenceRef)<3)
        throw new RuntimeException('عنوان مستند در صورت ثبت باید حداقل سه نویسه باشد.');
    $storedReason=$evidenceRef!==''?$reason.' | مستند: '.$evidenceRef:$reason;
    if(mb_strlen($storedReason)>500)throw new RuntimeException('مجموع توضیح و عنوان مستند نباید از ۵۰۰ نویسه بیشتر باشد.');
    $file=$_FILES['revision_evidence']??null;
    $hasFile=is_array($file)&&($file['error']??UPLOAD_ERR_NO_FILE)!==UPLOAD_ERR_NO_FILE;
    if($hasFile&&!invoice_revision_evidence_ready())throw new RuntimeException('برای پیوست فایل مستند، مهاجرت ۰۳۶ باید نصب شود.');
    $fileHash=$hasFile?invoice_revision_upload_hash($file):'';
    $hash=hash('sha256',json_encode([$invoiceId,$actor,$version,$date,$rows,(string)($input['total_amount']??''),$input['payments']??null,(string)($input['payment_version']??''),$override,$reason,$evidenceRef,$fileHash],JSON_THROW_ON_ERROR));
    db()->beginTransaction();
    try{
        query('SELECT id FROM companies WHERE id=? FOR UPDATE',[$tenant])->fetch();
        $invoice=query('SELECT * FROM invoices WHERE company_id=? AND id=? FOR UPDATE',[$tenant,$invoiceId])->fetch();
        if(!$invoice)throw new RuntimeException('فاکتور پیدا نشد.');
        require_document_owner((int)$invoice['user_id']);invoice_assert_branch_access($tenant,$invoiceId);
        $previous=query('SELECT request_hash FROM invoice_revisions WHERE company_id=? AND request_key=?',[$tenant,$key])->fetch();
        if($previous){if(!hash_equals($previous['request_hash'],$hash))throw new RuntimeException('درخواست تکراری مغایر است.');db()->commit();return;}
        if(query('SELECT invoice_id FROM invoice_voids WHERE company_id=? AND invoice_id=?',[$tenant,$invoiceId])->fetch())throw new RuntimeException('سند ابطال‌شده قابل اصلاح نیست.');
        $beforeDate=$invoice['invoice_date']?:substr($invoice['created_at'],0,10);
        foreach(array_unique([$beforeDate,$date,date('Y-m-d')]) as $day)accounting_assert_write_open($tenant,$day);
        $before=invoice_revision_items($tenant,$invoiceId);
        if(!hash_equals(invoice_revision_version($invoice,$before),$version))throw new RuntimeException('فاکتور پس از باز شدن فرم تغییر کرده است؛ صفحه را تازه‌سازی کنید.');
        if(isset($input['payments'])){
            $receiptVersion=(string)($input['payment_version']??'');
            if(!preg_match('/^[a-f0-9]{64}$/D',$receiptVersion) ||
                !hash_equals(invoice_revision_payment_version(get_invoice_payment_rows($tenant,$invoiceId)),$receiptVersion))
                throw new RuntimeException('دریافت‌های فاکتور پس از باز شدن فرم تغییر کرده‌اند؛ صفحه را تازه‌سازی کنید.');
        }
        $after=[];$total=0;
        foreach($rows as $row){
            if(!is_array($row))throw new RuntimeException('ردیف اصلاحیه نامعتبر است.');
            if(($row['remove']??'')==='1')continue;
            $sid=trim(ascii_digits((string)($row['service_id']??'')));$title=trim((string)($row['title']??''));$raw=trim((string)($row['price']??''));
            if($sid===''&&$title===''&&$raw==='')continue;
            if($sid!==''){
                $id=filter_var($sid,FILTER_VALIDATE_INT,['options'=>['min_range'=>1]]);
                $service=$id?query('SELECT id,title,price FROM services WHERE company_id=? AND id=?'.(branch_service_rates_ready()&&!empty($invoice['branch_id'])?' AND (branch_id=? OR id IN (SELECT service_id FROM invoice_items WHERE company_id=? AND invoice_id=?))':''),
                    branch_service_rates_ready()&&!empty($invoice['branch_id'])?[$tenant,$id,$invoice['branch_id'],$tenant,$invoiceId]:[$tenant,$id])->fetch():false;
                if(!$service)throw new RuntimeException('خدمت متعلق به این شرکت نیست.');
                $rate=service_rates_ready()?query('SELECT service_title,rate FROM service_rate_versions WHERE company_id=? AND service_id=? AND effective_from<=? ORDER BY effective_from DESC,id DESC LIMIT 1',[$tenant,$id,$date])->fetch():false;
                $expected=invoice_checked_total($rate['rate']??$service['price']);
                $price=$raw===''?$expected:invoice_payment_amount($raw);
                if($price!==$expected&&!$override)throw new RuntimeException('مبلغ خدمت با تعرفه تاریخ سند متفاوت است؛ تأیید صریح استثنای تعرفه لازم است.');
                $title=(string)($rate['service_title']??$service['title']);
            }else{
                $id=null;$price=invoice_payment_amount($raw);
                if($title===''||mb_strlen($title)>200)throw new RuntimeException('عنوان آیتم موردی معتبر نیست.');
            }
            $total=invoice_checked_sum($total,$price);
            $after[]=['service_id'=>$id,'service_title'=>$title,'price'=>$price];
        }
        if(!$after||$total<=0)throw new RuntimeException('حداقل یک آیتم معتبر لازم است.');
        [$after,$total]=invoice_revision_reconcile_total($after,$total,$input['total_amount']??'',(bool)$override);
        $paymentChanges=invoice_revision_correct_receipts($tenant,$invoiceId,$input['payments']??null,$reason);
        // Keep monetary before/after visible in the immutable revision history,
        // in addition to the complete structured audit record below.
        $amountCorrections=[];
        foreach($paymentChanges as $change){
            if((int)$change['before']['amount']===(int)$change['after']['amount'])continue;
            $amountCorrections[]='رسید '.(int)$change['before']['id'].': '
                .(int)$change['before']['amount'].' ← '.(int)$change['after']['amount'];
        }
        if($amountCorrections){
            $summary=' | اصلاح مبالغ دریافت: '.implode('؛ ',array_slice($amountCorrections,0,6));
            if(count($amountCorrections)>6)$summary.='؛ و '.(count($amountCorrections)-6).' رسید دیگر';
            if(mb_strlen($storedReason.$summary)>500)
                throw new RuntimeException('برای ثبت سابقه قبل و بعد مبالغ، توضیح اصلاحیه را کوتاه‌تر کنید.');
            $storedReason.=$summary;
        }
        $paid=invoice_payment_totals($tenant,$invoiceId,(int)$invoice['total_amount'])['paid'];
        // Never create a customer credit implicitly after changing the invoice total
        // or actual receipt amounts. The operator must explicitly approve it.
        invoice_confirm_overpayment($tenant,$invoiceId,$total,$paid,$input,$reason);
        // Keep the gross receipt history and approval as distinct audit events.
        query('INSERT INTO invoice_revisions(company_id,invoice_id,actor_id,request_key,request_hash,before_total,after_total,before_date,after_date,before_items,after_items,reason) VALUES(?,?,?,?,?,?,?,?,?,?,?,?)',[$tenant,$invoiceId,$actor,$key,$hash,$invoice['total_amount'],$total,$beforeDate,$date,json_encode($before,JSON_THROW_ON_ERROR|JSON_UNESCAPED_UNICODE),json_encode($after,JSON_THROW_ON_ERROR|JSON_UNESCAPED_UNICODE),$storedReason]);
        $revisionId=(int)db()->lastInsertId();
        if($hasFile)invoice_revision_store_evidence($tenant,$invoiceId,$revisionId,$actor,$file,$fileHash);
        query('DELETE FROM invoice_items WHERE company_id=? AND invoice_id=?',[$tenant,$invoiceId]);
        foreach($after as $row)query('INSERT INTO invoice_items(company_id,invoice_id,service_id,service_title,price) VALUES(?,?,?,?,?)',[$tenant,$invoiceId,$row['service_id'],$row['service_title'],$row['price']]);
        query('UPDATE invoices SET total_amount=?,invoice_date=? WHERE company_id=? AND id=?',[$total,$date,$tenant,$invoiceId]);
        $auditPayload=['invoice_id'=>$invoiceId,'revision_id'=>$revisionId,'before'=>$invoice['total_amount'],'after'=>$total,
            'received'=>$paid,'customer_credit'=>max(0,$paid-$total),'tariff_override'=>$override,
            'receipt_changes'=>$paymentChanges,'evidence_reference'=>$evidenceRef,
            'evidence_sha256'=>$fileHash?:null,'reason'=>$reason];
        audit('invoice.revision',json_encode($auditPayload,JSON_THROW_ON_ERROR|JSON_UNESCAPED_UNICODE),$tenant);
        db()->commit();
    }catch(Throwable $ex){if(db()->inTransaction())db()->rollBack();throw $ex;}
}
function render_invoice_revision(int $tenant,array $invoice,bool $voided): void {
    if(!invoice_revisions_ready())return;
    $id=(int)$invoice['id'];
    $revisions=query('SELECT r.id,r.before_total,r.after_total,r.before_date,r.after_date,r.reason,r.created_at,u.full_name actor
        FROM invoice_revisions r LEFT JOIN users u ON u.id=r.actor_id AND u.company_id=r.company_id
        WHERE r.company_id=? AND r.invoice_id=? ORDER BY r.id DESC',[$tenant,$id])->fetchAll();
    if($revisions){
        echo '<section class="card"><h2>اصلاحیه‌های مالی فاکتور</h2><div class="table-wrap"><table><thead><tr><th>زمان</th><th>کاربر</th><th>مبلغ قبلی</th><th>مبلغ اصلاح‌شده</th><th>دلیل و مستند</th></tr></thead><tbody>';
        $attachments=[];
        if(invoice_revision_evidence_ready()){
            $attachments=query('SELECT id,revision_id,file_name FROM invoice_revision_evidence WHERE company_id=? AND invoice_id=? ORDER BY id',[$tenant,$id])->fetchAll();
            $attachments=array_column($attachments,null,'revision_id');
        }
        foreach($revisions as $r){
            echo '<tr><td>'.e(jalali_datetime($r['created_at'])).'</td><td>'.e((string)($r['actor']??'—')).'</td><td>'.money_toman($r['before_total']).'</td><td>'.money_toman($r['after_total']).'</td><td>'.e($r['reason']);
            if(isset($attachments[$r['id']]))echo ' <a href="?page=invoice_manager&amp;revision_evidence='.(int)$attachments[$r['id']]['id'].'">دریافت پیوست: '.e($attachments[$r['id']]['file_name']).'</a>';
            echo '</td></tr>';
        }
        echo '</tbody></table></div></section>';
    }
    if($voided||!can('invoices.payment_edit')||!can('finance.reconcile'))return;
    render_invoice_revision_form($tenant,$invoice,false);
}

/** The same audited amount editor is used by detail pages and invoice modals. */
function render_invoice_revision_form(int $tenant,array $invoice,bool $embedded=false): void {
    if(!invoice_revisions_ready()||!invoice_payment_ledger_ready()
       ||!can('invoices.payment_edit')||!can('finance.reconcile'))return;
    $id=(int)$invoice['id'];
    $items=invoice_revision_items($tenant,$id);
    $customer=query('SELECT national_code,first_name,last_name,line_area FROM customers WHERE company_id=? AND id=?',
        [$tenant,$invoice['customer_id']])->fetch();
    $branch='';
    if(function_exists('branches_ready')&&branches_ready()&&!empty($invoice['branch_id'])){
        $branch=(string)query('SELECT name FROM branches WHERE company_id=? AND id=?',[$tenant,$invoice['branch_id']])->fetchColumn();
    }
    $branchScope=branch_service_rates_ready()&&!empty($invoice['branch_id']);
    $options=query('SELECT id,title FROM services WHERE company_id=? AND is_active=1'.($branchScope?' AND branch_id=?':'').' ORDER BY title',
        $branchScope?[$tenant,$invoice['branch_id']]:[$tenant])->fetchAll();
    $known=array_column($options,null,'id');
    foreach($items as $item){
        $sid=(int)($item['service_id']??0);
        if($sid&&!isset($known[$sid])){
            $historical=query('SELECT id,title FROM services WHERE company_id=? AND id=?',[$tenant,$sid])->fetch();
            if($historical){$options[]=$historical;$known[$sid]=$historical;}
        }
    }
    $payments=get_invoice_payment_rows($tenant,$id);
    $paid=invoice_payment_totals($tenant,$id,(int)$invoice['total_amount'])['paid'];
    $terminals=query('SELECT id,brand FROM pos_settings WHERE company_id=? ORDER BY brand,id',[$tenant])->fetchAll();
    $invoiceDate=(string)($invoice['invoice_date']?:substr($invoice['created_at'],0,10));
    echo '<section class="'.($embedded?'invoice-edit-section invoice-amount-editor invoice-document-editor':'card invoice-document-editor').'"'.($embedded?'':' id="invoiceRevision"').'>';
    echo '<form method="post" enctype="multipart/form-data" class="stack" data-invoice-revision-form data-revision-paid="'.$paid.'">'
        .csrf_field().'<input type="hidden" name="action" value="revise_invoice">'
        .'<input type="hidden" name="invoice_id" value="'.$id.'">'
        .'<input type="hidden" name="version" value="'.e(invoice_revision_version($invoice,$items)).'">'
        .'<input type="hidden" name="request_key" value="'.bin2hex(random_bytes(32)).'">'
        .'<input type="hidden" name="payment_version" value="'.e(invoice_revision_payment_version($payments)).'">'
        .'<input type="hidden" name="approve_customer_credit" value="0" data-credit-approval>'
        .'<input type="hidden" name="invoice_date" value="'.e($invoiceDate).'" data-invoice-date-value>';
    echo '<section class="invoice-edit-card invoice-edit-summary"><h3>مشخصات سند و تاکسیران</h3><div class="invoice-edit-overview">'
        .'<div><small>شماره فاکتور</small><strong>'.e((string)$invoice['invoice_number']).'</strong></div>'
        .'<div><small>تاکسیران</small><strong>'.e(trim((string)($customer['first_name']??'').' '.(string)($customer['last_name']??''))).'</strong></div>'
        .'<div><small>کد ملی</small><strong>'.e(fa_digits((string)($customer['national_code']??''))).'</strong></div>'
        .'<div><small>خط فعالیت</small><strong>'.e((string)($customer['line_area']??'—')).'</strong></div>'
        .'<div><small>شعبه صادرکننده</small><strong>'.e($branch?:'ثبت نشده').'</strong></div>'
        .'<div><small>تاریخ فعلی سند</small><strong>'.e(jalali_datetime($invoiceDate)).'</strong></div>'
        .'</div><p class="muted">هویت تاکسیران و شعبه صادرکننده برای حفظ گردش مالی و سوابق دریافت در این اصلاحیه تغییر نمی‌کنند.</p></section>';
    if(!$embedded){
        echo '<section class="invoice-edit-card"><h3>تاریخ سند</h3>'
            .'<div class="jalali-field"><input type="hidden" data-jalali-iso value="'.e($invoiceDate).'">'
            .'<button type="button" class="secondary jalali-picker-button" data-jalali-open>انتخاب تاریخ فاکتور</button></div></section>';
    }
    echo '<section class="invoice-edit-card"><div class="invoice-edit-card-heading"><div><h3>خدمات و اقلام فاکتور</h3><p class="muted">تمام ردیف‌های ثبت‌شده نمایش داده شده‌اند. مبلغ هر ردیف را اصلاح یا ردیف جدید اضافه کنید.</p></div></div>';
    echo '<div class="invoice-edit-items" data-revision-items>';
    $rows=array_merge($items,[['service_id'=>null,'service_title'=>'','price'=>'']]);
    foreach($rows as $i=>$r){
        $name='items['.$i.']';$selected=(int)($r['service_id']??0);
        echo '<div class="invoice-edit-item" data-revision-row data-original-service="'.$selected.'" data-original-price="'.e((string)$r['price']).'"><span class="invoice-edit-row-number">'.e(fa_digits((string)($i+1))).'</span>'
            .'<label>خدمت<select name="'.$name.'[service_id]" data-revision-service><option value="">آیتم موردی</option>';
        $known=false;
        foreach($options as $o){
            $yes=(int)$o['id']===$selected;$known=$known||$yes;
            echo '<option value="'.(int)$o['id'].'"'.($yes?' selected':'').'>'.e($o['title']).'</option>';
        }
        if($selected&&!$known)echo '<option value="'.$selected.'" selected>'.e((string)$r['service_title']).' (غیرفعال)</option>';
        echo '</select></label>'
            .'<label>شرح آیتم<input name="'.$name.'[title]" maxlength="200" value="'.e($selected?'':(string)$r['service_title']).'" placeholder="شرح خدمت یا هزینه موردی"></label>'
            .'<label>مبلغ (تومان)<input name="'.$name.'[price]" inputmode="numeric" data-money-input value="'.e((string)$r['price']).'"></label>'
            .'<label class="invoice-edit-remove"><input type="checkbox" name="'.$name.'[remove]" value="1"> حذف این ردیف</label></div>';
    }
    echo '</div><button type="button" class="secondary small" data-revision-add-item>افزودن قلم جدید</button>';
    echo '<label class="invoice-revision-total-label">مبلغ کل جدید فاکتور (تومان)'
        .'<input type="text" name="total_amount" data-revision-total data-money-input inputmode="numeric" autocomplete="off" required value="'.e((string)$invoice['total_amount']).'"></label>'
        .'<p class="muted" data-revision-preview role="status" aria-live="polite"></p>'
        .'<label class="choice"><input type="checkbox" name="tariff_override" value="1">'
        .' در صورت تفاوت با تعرفه رسمی، اصلاح مستند مبلغ خدمت را تأیید می‌کنم.</label></section>';
    echo '<section class="invoice-edit-card"><h3>دریافت‌های ثبت‌شده</h3>'
        .'<p class="muted">مبلغ و زمان دریافت واقعی ثابت می‌ماند. مشخصات کارتخوان و مرجع فیش را در صورت نیاز همین‌جا اصلاح کنید.</p>';
    if(!$payments){
        echo '<p class="muted">برای این سند دریافت مالی ثبت نشده است.</p>';
    }else{
        echo '<p class="muted" id="receipt-amount-edit-guidance">مبلغ ثبت‌شده هر فیش قابل اصلاح است. با ثبت مستند، اصل دریافت و تغییرات قبل/بعد در سابقه مالی ثبت می‌شود. اصلاح فیش تطبیق‌یافته با بانک یا صندوق تسویه‌شده مجاز نیست.</p><div class="invoice-edit-payments">';
        foreach($payments as $i=>$p){
            $name='payments['.$i.']';$method=(string)$p['payment_method'];
            echo '<div class="invoice-edit-payment" data-original-method="'.e($method).'" data-original-terminal="'.(int)($p['terminal_id']??0).'" data-original-tracking="'.e((string)($p['tracking_number']??'')).'" data-original-amount="'.e((string)$p['amount']).'"><input type="hidden" name="'.$name.'[id]" value="'.(int)$p['id'].'">'
                .'<label>روش دریافت<select name="'.$name.'[method]" data-revision-method>'
                .'<option value="cash"'.($method==='cash'?' selected':'').'>نقدی</option>'
                .'<option value="pos"'.($method==='pos'?' selected':'').'>کارتخوان</option></select></label>'
                .'<label>مبلغ دریافت‌شده (تومان)<input name="'.$name.'[amount]" data-money-input inputmode="numeric" required value="'.e((string)$p['amount']).'" aria-describedby="receipt-amount-edit-guidance"></label>'
                .'<label>کارتخوان<select name="'.$name.'[terminal]" data-revision-terminal><option value="">بدون دستگاه</option>';
            $hasTerminal=false;
            foreach($terminals as $t){
                $yes=(int)$t['id']===(int)($p['terminal_id']??0);
                $hasTerminal=$hasTerminal||$yes;
                echo '<option value="'.(int)$t['id'].'"'.($yes?' selected':'').'>'.e($t['brand']).' #'.e(fa_digits((string)$t['id'])).'</option>';
            }
            if(!empty($p['terminal_id'])&&!$hasTerminal)
                echo '<option value="'.(int)$p['terminal_id'].'" selected>دستگاه قبلی #'.(int)$p['terminal_id'].'</option>';
            echo '</select></label>'
                .'<label>شماره پیگیری<input name="'.$name.'[tracking]" maxlength="120" value="'.e((string)($p['tracking_number']??'')).'"></label>'
                .'<label>شماره مرجع<input name="'.$name.'[reference]" maxlength="120" value="'.e((string)($p['reference_number']??'')).'"></label>'
                .'<small class="muted">تاریخ دریافت: '.e(jalali_datetime($p['paid_at'])).'</small></div>';
        }
        echo '</div>';
    }
    echo '<div class="invoice-edit-finance"><span>مبلغ قبلی فاکتور: <strong>'.money_toman($invoice['total_amount']).'</strong></span>'
        .'<span>دریافتی قبلی: <strong>'.money_toman($paid).'</strong></span>'
        .'<span data-revision-receipt-summary aria-live="polite">جمع دریافت‌ها پس از اصلاح محاسبه می‌شود.</span>'
        .'<span data-revision-balance aria-live="polite">مانده یا بستانکاری پس از اصلاح محاسبه می‌شود.</span></div></section>';
    echo '<section class="invoice-edit-card"><h3>علت و مستند اصلاحیه</h3>'
        .'<label>توضیح تغییرات <span aria-hidden="true">*</span><textarea name="reason" minlength="5" maxlength="500" required placeholder="دلیل اصلاح و اقلام تغییرکرده را توضیح دهید."></textarea></label>'
        .'<label>شماره یا عنوان مستند (اختیاری)<input name="evidence_reference" minlength="3" maxlength="200" placeholder="در صورت وجود: نامه شماره ۱۲۳ یا تأیید مدیر"></label>';
    if(invoice_revision_evidence_ready()){
        echo '<label>پیوست فایل مستند (اختیاری؛ PDF یا تصویر، حداکثر ۵ مگابایت)<input type="file" name="revision_evidence" accept="application/pdf,image/jpeg,image/png"></label>';
    }else{
        echo '<p class="muted">شماره یا عنوان مستند ثبت و در لاگ مالی نگهداری می‌شود. برای پیوست فایل، مهاجرت ۰۳۶ باید نصب شود.</p>';
    }
    echo '</section><div class="invoice-edit-actions"><span class="muted">پس از ذخیره، نسخه قبل و بعد فاکتور و نام ثبت‌کننده در سوابق باقی می‌ماند.</span>'
        .'<button type="submit">ذخیره اصلاحات با مستند</button></div></form></section>';
}
