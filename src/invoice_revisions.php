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
    $hash=hash('sha256',json_encode([$invoiceId,$actor,$version,$date,$rows,(string)($input['total_amount']??''),$override,$reason],JSON_THROW_ON_ERROR));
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
        $after=[];$total=0;
        foreach($rows as $row){
            if(!is_array($row))throw new RuntimeException('ردیف اصلاحیه نامعتبر است.');
            if(($row['remove']??'')==='1')continue;
            $sid=trim(ascii_digits((string)($row['service_id']??'')));$title=trim((string)($row['title']??''));$raw=trim((string)($row['price']??''));
            if($sid===''&&$title===''&&$raw==='')continue;
            if($sid!==''){
                $id=filter_var($sid,FILTER_VALIDATE_INT,['options'=>['min_range'=>1]]);
                $service=$id?query('SELECT id,title,price FROM services WHERE company_id=? AND id=?',[$tenant,$id])->fetch():false;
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
        $paid=invoice_payment_totals($tenant,$invoiceId,(int)$invoice['total_amount'])['paid'];
        // An overpayment becomes a customer credit, never a fictitious cash movement.
        query('INSERT INTO invoice_revisions(company_id,invoice_id,actor_id,request_key,request_hash,before_total,after_total,before_date,after_date,before_items,after_items,reason) VALUES(?,?,?,?,?,?,?,?,?,?,?,?)',[$tenant,$invoiceId,$actor,$key,$hash,$invoice['total_amount'],$total,$beforeDate,$date,json_encode($before,JSON_THROW_ON_ERROR|JSON_UNESCAPED_UNICODE),json_encode($after,JSON_THROW_ON_ERROR|JSON_UNESCAPED_UNICODE),$reason]);
        $revisionId=(int)db()->lastInsertId();
        query('DELETE FROM invoice_items WHERE company_id=? AND invoice_id=?',[$tenant,$invoiceId]);
        foreach($after as $row)query('INSERT INTO invoice_items(company_id,invoice_id,service_id,service_title,price) VALUES(?,?,?,?,?)',[$tenant,$invoiceId,$row['service_id'],$row['service_title'],$row['price']]);
        query('UPDATE invoices SET total_amount=?,invoice_date=? WHERE company_id=? AND id=?',[$total,$date,$tenant,$invoiceId]);
        audit('invoice.revision',json_encode(['invoice_id'=>$invoiceId,'revision_id'=>$revisionId,'before'=>$invoice['total_amount'],'after'=>$total,'received'=>$paid,'customer_credit'=>max(0,$paid-$total),'tariff_override'=>$override,'reason'=>$reason],JSON_THROW_ON_ERROR|JSON_UNESCAPED_UNICODE),$tenant);
        db()->commit();
    }catch(Throwable $ex){if(db()->inTransaction())db()->rollBack();throw $ex;}
}
function render_invoice_revision(int $tenant,array $invoice,bool $voided): void {
    if(!invoice_revisions_ready())return;
    $id=(int)$invoice['id'];
    $revisions=query('SELECT before_total,after_total,before_date,after_date,reason,created_at FROM invoice_revisions WHERE company_id=? AND invoice_id=? ORDER BY id DESC',[$tenant,$id])->fetchAll();
    if($revisions){
        echo '<section class="card"><h2>اصلاحیه‌های مالی فاکتور</h2><div class="table-wrap"><table><thead><tr><th>زمان</th><th>مبلغ قبلی</th><th>مبلغ اصلاح‌شده</th><th>دلیل</th></tr></thead><tbody>';
        foreach($revisions as $r)echo '<tr><td>'.e(jalali_datetime($r['created_at'])).'</td><td>'.money_toman($r['before_total']).'</td><td>'.money_toman($r['after_total']).'</td><td>'.e($r['reason']).'</td></tr>';
        echo '</tbody></table></div></section>';
    }
    if($voided||!can('invoices.payment_edit')||!can('finance.reconcile'))return;
    render_invoice_revision_form($tenant,$invoice,false);
}

/** The same audited amount editor is used by detail pages and invoice modals. */
function render_invoice_revision_form(int $tenant,array $invoice,bool $embedded=false): void {
    if(!invoice_revisions_ready() || !invoice_payment_ledger_ready() || !can('invoices.payment_edit') || !can('finance.reconcile'))return;
    $id=(int)$invoice['id'];
    $items=invoice_revision_items($tenant,$id);
    static $serviceOptions=[];
    if(!isset($serviceOptions[$tenant]))
        $serviceOptions[$tenant]=query('SELECT id,title FROM services WHERE company_id=? AND is_active=1 ORDER BY title',[$tenant])->fetchAll();
    $options=$serviceOptions[$tenant];
    echo '<section class="'.($embedded?'invoice-edit-section invoice-amount-editor':'card').'"'.($embedded?'':' id="invoiceRevision"').'><h2>اصلاح مبلغ و اقلام فاکتور</h2><p>مبلغ کل را مستقیماً تغییر دهید یا اقلام را اصلاح کنید. مبلغ دریافتی قبلی تغییر نمی‌کند و اختلاف به مانده یا بستانکاری منتقل می‌شود.</p><form method="post" class="stack" data-invoice-revision-form>'.csrf_field().'<input type="hidden" name="action" value="revise_invoice"><input type="hidden" name="invoice_id" value="'.$id.'"><input type="hidden" name="version" value="'.e(invoice_revision_version($invoice,$items)).'"><input type="hidden" name="request_key" value="'.bin2hex(random_bytes(32)).'">';
    $invoiceDate=(string)($invoice['invoice_date']?:substr($invoice['created_at'],0,10));
    if($embedded){
        echo '<input type="hidden" name="invoice_date" value="'.e($invoiceDate).'"><p class="muted">تاریخ سند: '.e(jalali_datetime($invoiceDate)).' — برای تغییر تاریخ از تب «تاریخ فاکتور» استفاده کنید.</p>';
    }else{
        echo '<label>تاریخ فاکتور<span class="jalali-field"><input type="hidden" data-jalali-iso name="invoice_date" value="'.e($invoiceDate).'"><button type="button" class="secondary" data-jalali-open>انتخاب تاریخ</button></span></label>';
    }
    echo '<label class="invoice-revision-total-label">مبلغ کل جدید فاکتور (تومان)<input type="text" name="total_amount" data-revision-total data-money-input inputmode="numeric" autocomplete="off" required value="'.e((string)$invoice['total_amount']).'"></label><p class="muted" data-revision-preview role="status" aria-live="polite">در صورت اختلاف مبلغ کل و جمع اقلام، اختلاف به مبلغ آخرین قلم منتقل می‌شود؛ اصلاح تعرفه نیازمند تأیید استثناست.</p><div class="table-wrap"><table><thead><tr><th>خدمت</th><th>عنوان آیتم موردی</th><th>مبلغ (تومان)</th><th>حذف</th></tr></thead><tbody>';
    $rows=array_merge($items,array_fill(0,$embedded?1:5,['service_id'=>null,'service_title'=>'','price'=>'']));
    foreach($rows as $i=>$r){
        $name='items['.$i.']';
        echo '<tr><td><select name="'.$name.'[service_id]"><option value="">موردی / بدون خدمت</option>';
        $selected=(int)($r['service_id']??0);$known=false;
        foreach($options as $o){$yes=(int)$o['id']===$selected;$known=$known||$yes;echo '<option value="'.(int)$o['id'].'"'.($yes?' selected':'').'>'.e($o['title']).'</option>';}
        if($selected&&!$known)echo '<option value="'.$selected.'" selected>'.e($r['service_title']).' (غیرفعال)</option>';
        echo '</select></td><td><input name="'.$name.'[title]" maxlength="200" value="'.e($selected?'':$r['service_title']).'"></td><td><input name="'.$name.'[price]" inputmode="numeric" data-money-input value="'.e((string)$r['price']).'"></td><td><input type="checkbox" name="'.$name.'[remove]" value="1" aria-label="حذف ردیف"></td></tr>';
    }
    echo '</tbody></table></div><label class="choice"><input type="checkbox" name="tariff_override" value="1"> در صورت اختلاف با تعرفه، استثنای تعرفه را با دلیل زیر تأیید می‌کنم.</label><label>دلیل اصلاحیه<textarea name="reason" required minlength="5" maxlength="500"></textarea></label><button type="submit" data-confirm="اصلاحیه ثبت شود؟">ثبت اصلاحیه مالی</button></form></section>';
}
