<?php
declare(strict_types=1);

function bank_reconciliation_ready(): bool {
    return (int)query("SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME IN ('invoice_payment_bank_snapshot','bank_statement_entries','bank_reconciliation_links','company_bank_accounts','pos_account_registry','invoice_void_refunds','expense_payments','expense_settlements','expense_returns')")->fetchColumn()===9;
}
function bank_reconciliation_guard(): int {
    require_permission('reports.view');require_permission('finance.reconcile');
    if(!bank_reconciliation_ready())throw new RuntimeException('ابتدا مهاجرت ۰۳۴ را اجرا کنید.');
    return tenant_id();
}
function bank_account_require(int $tenant,int $id): array {
    $row=query('SELECT * FROM company_bank_accounts WHERE company_id=? AND id=?',[$tenant,$id])->fetch();
    if(!$row)throw new RuntimeException('حساب بانکی متعلق به شرکت نیست.');
    if($row['branch_id']!==null&&!in_array((int)$row['branch_id'],array_map('intval',array_column(report_branch_choices($tenant),'id')),true))throw new RuntimeException('شعبه حساب بانکی مجاز نیست.');
    return $row;
}
/** Freeze the currently configured destination at the time the receipt is posted. */
function bank_snapshot_pos_receipt(int $tenant,int $invoiceId,int $paymentId,int $actor,array $row): void {
    if(!bank_reconciliation_ready()||$row['method']!=='pos'||empty($row['terminal']))return;
    $registry=query('SELECT pr.account_id,pr.terminal_number FROM pos_account_registry pr JOIN company_bank_accounts a ON a.company_id=pr.company_id AND a.id=pr.account_id WHERE pr.company_id=? AND pr.terminal_id=? AND a.is_active=1 FOR UPDATE',[$tenant,$row['terminal']])->fetch();
    if(!$registry)return; // Legacy manual device remains explicitly unmapped, never guessed.
    query("INSERT INTO invoice_payment_bank_snapshot(company_id,payment_id,invoice_id,account_id,terminal_number,source,actor_id) VALUES(?,?,?,?,?,'posting',?)",[$tenant,$paymentId,$invoiceId,$registry['account_id'],$registry['terminal_number'],$actor]);
}
function bank_receipt_is_matched(int $tenant,int $paymentId): bool {
    return bank_reconciliation_ready()&&(bool)query("SELECT id FROM bank_reconciliation_links WHERE company_id=? AND event_type='invoice_pos' AND event_id=? LIMIT 1",[$tenant,$paymentId])->fetch();
}
/** Historical mapping requires separate affirmative evidence, not today's device configuration. */
function bank_map_legacy_receipt(array $input): void {
    $tenant=bank_reconciliation_guard();$actor=(int)user()['id'];
    $id=filter_var($input['payment_id']??null,FILTER_VALIDATE_INT);$account=filter_var($input['account_id']??null,FILTER_VALIDATE_INT);
    $number=trim(ascii_digits((string)($input['terminal_number']??'')));$evidence=trim((string)($input['evidence']??''));
    if(!$id||!$account||!preg_match('/^[0-9]{1,64}$/D',$number)||mb_strlen($evidence)<5||mb_strlen($evidence)>500)throw new RuntimeException('مقصد تاریخی و مستند آن را وارد کنید.');
    db()->beginTransaction();
    try{
        query('SELECT id FROM companies WHERE id=? FOR UPDATE',[$tenant])->fetch();
        $p=query("SELECT p.* FROM invoice_payments p WHERE p.company_id=? AND p.id=? AND p.payment_method='pos' AND p.voided_at IS NULL FOR UPDATE",[$tenant,$id])->fetch();
        if(!$p)throw new RuntimeException('دریافت کارتخوان پیدا نشد.');
        if(database_table_exists('invoice_voids')&&query('SELECT 1 FROM invoice_voids WHERE company_id=? AND invoice_id=?',[$tenant,$p['invoice_id']])->fetchColumn())
            throw new RuntimeException('فاکتور ابطال‌شده در تطبیق مالی جدید لحاظ نمی‌شود.');
        invoice_assert_branch_access($tenant,(int)$p['invoice_id']);
        $a=bank_account_require($tenant,$account);
        if($a['branch_id']!==null&&(int)$a['branch_id']!==(int)$p['branch_id'])throw new RuntimeException('حساب مقصد متعلق به شعبه دریافت نیست.');
        query("INSERT INTO invoice_payment_bank_snapshot(company_id,payment_id,invoice_id,account_id,terminal_number,source,evidence,actor_id) VALUES(?,?,?,?,?,'manual_evidence',?,?)",[$tenant,$id,$p['invoice_id'],$account,$number,$evidence,$actor]);
        audit('bank.receipt.destination',json_encode(['payment_id'=>$id,'account_id'=>$account,'evidence'=>$evidence],JSON_THROW_ON_ERROR|JSON_UNESCAPED_UNICODE),$tenant);
        db()->commit();
    }catch(Throwable $e){if(db()->inTransaction())db()->rollBack();throw $e;}
}
/** Expected bank movements are separate from observed statements. */
function bank_expected_sql(): string {
    $valid=database_table_exists('invoice_voids')?
        " AND NOT EXISTS(SELECT 1 FROM invoice_voids v WHERE v.company_id=p.company_id AND v.invoice_id=p.invoice_id)":"";
    return "SELECT p.company_id,s.account_id,'invoice_pos' event_type,p.id event_id,DATE(p.paid_at) event_date,'credit' direction,p.amount,CONVERT(COALESCE(p.tracking_number,'') USING utf8mb4) COLLATE utf8mb4_unicode_ci reference
        FROM invoice_payments p JOIN invoice_payment_bank_snapshot s ON s.company_id=p.company_id AND s.payment_id=p.id WHERE p.payment_method='pos' AND p.voided_at IS NULL".$valid."
        UNION ALL SELECT rf.company_id,s.account_id,'invoice_refund',rf.id,DATE(rf.refunded_at),'debit',rf.amount,CONVERT(rf.reference USING utf8mb4) COLLATE utf8mb4_unicode_ci FROM invoice_void_refunds rf JOIN invoice_payment_bank_snapshot s ON s.company_id=rf.company_id AND s.payment_id=rf.payment_id WHERE rf.method='pos'".(database_table_exists('invoice_voids')?
            " AND NOT EXISTS (SELECT 1 FROM invoice_voids v WHERE v.company_id=rf.company_id AND v.invoice_id=rf.invoice_id)":"")."
        UNION ALL SELECT p.company_id,p.account_id,'expense_payment',p.id,DATE(p.posted_at),'debit',p.amount,CONVERT(COALESCE(p.tracking,'') USING utf8mb4) COLLATE utf8mb4_unicode_ci FROM expense_payments p WHERE p.method='bank' AND p.posted_at IS NOT NULL
        UNION ALL SELECT s.company_id,s.account_id,'expense_settlement',s.id,DATE(s.created_at),'debit',s.amount,CAST(s.id AS CHAR CHARACTER SET utf8mb4) COLLATE utf8mb4_unicode_ci FROM expense_settlements s WHERE s.method='bank'
        UNION ALL SELECT r.company_id,r.account_id,'expense_return',r.id,r.return_date,'credit',r.amount,CONVERT(r.reference USING utf8mb4) COLLATE utf8mb4_unicode_ci FROM expense_returns r WHERE r.method='bank'";
}
function bank_statement_add(array $input): void {
    $tenant=bank_reconciliation_guard();$actor=(int)user()['id'];
    $account=filter_var($input['account_id']??null,FILTER_VALIDATE_INT);$date=jalali_to_gregorian_date((string)($input['entry_date']??''));
    $direction=(string)($input['direction']??'');$amount=invoice_payment_amount($input['amount']??'');$reference=trim(ascii_digits((string)($input['reference']??'')));$desc=trim((string)($input['description']??''));
    if(!$account||$date>date('Y-m-d')||!in_array($direction,['credit','debit'],true)||$reference===''||mb_strlen($reference)>120||mb_strlen($desc)<5||mb_strlen($desc)>500||($input['confirmed']??'')!=='1')throw new RuntimeException('اطلاعات و تأیید گردش واقعی بانک الزامی است.');
    db()->beginTransaction();
    try{
        query('SELECT id FROM companies WHERE id=? FOR UPDATE',[$tenant])->fetch();
        bank_account_require($tenant,$account);
        $old=query('SELECT amount,description FROM bank_statement_entries WHERE company_id=? AND account_id=? AND entry_date=? AND direction=? AND reference=?',[$tenant,$account,$date,$direction,$reference])->fetch();
        if($old){if((string)$old['amount']!==(string)$amount||$old['description']!==$desc)throw new RuntimeException('مرجع تکراری با اطلاعات مغایر است.');db()->commit();return;}
        // Bank observations are evidence, not retroactive postings to the operational ledger.
        query('INSERT INTO bank_statement_entries(company_id,account_id,entry_date,direction,amount,reference,description,actor_id) VALUES(?,?,?,?,?,?,?,?)',[$tenant,$account,$date,$direction,$amount,$reference,$desc,$actor]);
        audit('bank.statement.record',$reference,$tenant);db()->commit();
    }catch(Throwable $e){if(db()->inTransaction())db()->rollBack();throw $e;}
}
function bank_match_statement(array $input): void {
    $tenant=bank_reconciliation_guard();$actor=(int)user()['id'];
    $statement=filter_var($input['statement_id']??null,FILTER_VALIDATE_INT);$event=(string)($input['event']??'');$key=(string)($input['request_key']??'');$amount=invoice_payment_amount($input['amount']??'');
    if(!$statement||!preg_match('/^(invoice_pos|invoice_refund|expense_payment|expense_settlement|expense_return):([1-9][0-9]*)$/D',$event,$parts)||!preg_match('/^[a-f0-9]{64}$/D',$key))throw new RuntimeException('اطلاعات تطبیق نامعتبر است.');
    $type=$parts[1];$id=filter_var($parts[2],FILTER_VALIDATE_INT);if(!$id)throw new RuntimeException('شناسه رویداد نامعتبر است.');
    $hash=hash('sha256',json_encode([$statement,$type,$id,$amount,$actor],JSON_THROW_ON_ERROR));
    db()->beginTransaction();
    try{
        query('SELECT id FROM companies WHERE id=? FOR UPDATE',[$tenant])->fetch();
        $s=query('SELECT * FROM bank_statement_entries WHERE company_id=? AND id=? FOR UPDATE',[$tenant,$statement])->fetch();
        if(!$s)throw new RuntimeException('گردش بانکی پیدا نشد.');
        bank_account_require($tenant,(int)$s['account_id']);
        $old=query('SELECT request_hash FROM bank_reconciliation_links WHERE company_id=? AND request_key=?',[$tenant,$key])->fetch();
        if($old){if(!hash_equals($old['request_hash'],$hash))throw new RuntimeException('درخواست تکراری مغایر است.');db()->commit();return;}
        $e=query('SELECT * FROM ('.bank_expected_sql().') x WHERE x.company_id=? AND x.event_type=? AND x.event_id=?',[$tenant,$type,$id])->fetch();
        if(!$e||(int)$e['account_id']!==(int)$s['account_id']||$e['direction']!==$s['direction'])throw new RuntimeException('حساب یا جهت گردش سند و بانک یکسان نیست.');
        $stmtPaid=invoice_checked_total(query('SELECT COALESCE(SUM(amount),0) FROM bank_reconciliation_links WHERE company_id=? AND statement_id=?',[$tenant,$statement])->fetchColumn());
        $eventPaid=invoice_checked_total(query('SELECT COALESCE(SUM(amount),0) FROM bank_reconciliation_links WHERE company_id=? AND event_type=? AND event_id=?',[$tenant,$type,$id])->fetchColumn());
        if($amount>invoice_checked_total($s['amount'])-$stmtPaid||$amount>invoice_checked_total($e['amount'])-$eventPaid)throw new RuntimeException('مبلغ تطبیق بیشتر از مانده گردش یا سند است.');
        query('INSERT INTO bank_reconciliation_links(company_id,account_id,statement_id,event_type,event_id,amount,actor_id,request_key,request_hash) VALUES(?,?,?,?,?,?,?,?,?)',[$tenant,$s['account_id'],$statement,$type,$id,$amount,$actor,$key,$hash]);
        audit('bank.reconcile',json_encode(['statement_id'=>$statement,'event'=>$event,'amount'=>$amount],JSON_THROW_ON_ERROR),$tenant);db()->commit();
    }catch(Throwable $e){if(db()->inTransaction())db()->rollBack();throw $e;}
}
function render_bank_reconciliation(int $tenant): void {
    bank_reconciliation_guard();
    $accounts=query('SELECT id,title,branch_id FROM company_bank_accounts WHERE company_id=? ORDER BY title',[$tenant])->fetchAll();
    $allowed=array_map('intval',array_column(report_branch_choices($tenant),'id'));
    $accounts=array_values(array_filter($accounts,static fn($a)=>$a['branch_id']===null||in_array((int)$a['branch_id'],$allowed,true)));
    echo '<div class="heading"><h1>تطبیق گردش بانکی</h1><a href="?page=finance_center">مرکز گزارش‌ها</a></div><p>گردش واقعی از صورتحساب بانک به‌صورت دستی ثبت می‌شود. دریافت‌های داخلی به تنهایی تأیید بانکی نیستند؛ کارمزد یا اختلاف تسویه به‌صورت مانده تطبیق‌نشده باقی می‌ماند.</p>';
    if(!$accounts){echo '<p>ابتدا حساب بانکی تعریف کنید.</p>';return;}
    $account=(int)($_GET['account_id']??$accounts[0]['id']);bank_account_require($tenant,$account);
    $from=jalali_to_gregorian_date((string)($_GET['bank_from']??jalali_datetime(date('Y-m-d',strtotime('-30 days')),true)));$to=jalali_to_gregorian_date((string)($_GET['bank_to']??jalali_datetime(date('Y-m-d'),true)));
    if($from>$to||(new DateTimeImmutable($from))->diff(new DateTimeImmutable($to))->days>366)throw new RuntimeException('بازه گردش باید حداکثر یک سال باشد.');
    echo '<form method="get" class="form-grid"><input type="hidden" name="page" value="finance_center"><input type="hidden" name="bank_reconciliation" value="1"><label>حساب<select name="account_id">';
    foreach($accounts as $a)echo '<option value="'.(int)$a['id'].'"'.((int)$a['id']===$account?' selected':'').'>'.e($a['title']).'</option>';
    echo '</select></label><label>از تاریخ شمسی<input name="bank_from" value="'.e(jalali_datetime($from,true)).'"></label><label>تا تاریخ شمسی<input name="bank_to" value="'.e(jalali_datetime($to,true)).'"></label><button>فیلتر</button></form>';
    echo '<section class="card"><h2>ثبت گردش واقعی بانک</h2><form method="post" class="form-grid">'.csrf_field().'<input type="hidden" name="action" value="bank_statement_add"><input type="hidden" name="account_id" value="'.$account.'"><label>تاریخ شمسی<input name="entry_date" required value="'.e(jalali_datetime(date('Y-m-d'),true)).'"></label><label>جهت<select name="direction"><option value="credit">واریز</option><option value="debit">برداشت</option></select></label><label>مبلغ تومان<input name="amount" inputmode="numeric" required data-money-input></label><label>مرجع صورتحساب<input name="reference" maxlength="120" required></label><label>شرح مستند<input name="description" minlength="5" maxlength="500" required></label><label class="choice"><input type="checkbox" name="confirmed" value="1" required> با صورتحساب واقعی بانک تطبیق داده شد.</label><button>ثبت گردش بانکی</button></form></section>';
    $expected=query('SELECT x.*,COALESCE(m.matched,0) matched FROM ('.bank_expected_sql().') x LEFT JOIN (SELECT company_id,event_type,event_id,SUM(amount) matched FROM bank_reconciliation_links WHERE company_id=? GROUP BY company_id,event_type,event_id) m ON m.company_id=x.company_id AND m.event_type=x.event_type AND m.event_id=x.event_id WHERE x.company_id=? AND x.account_id=? AND x.event_date BETWEEN ? AND ? ORDER BY x.event_date DESC,x.event_id DESC LIMIT 1001',[$tenant,$tenant,$account,$from,$to])->fetchAll();
    $actual=query('SELECT s.*,COALESCE(m.matched,0) matched FROM bank_statement_entries s LEFT JOIN (SELECT company_id,statement_id,SUM(amount) matched FROM bank_reconciliation_links WHERE company_id=? GROUP BY company_id,statement_id) m ON m.company_id=s.company_id AND m.statement_id=s.id WHERE s.company_id=? AND s.account_id=? AND s.entry_date BETWEEN ? AND ? ORDER BY s.entry_date DESC,s.id DESC LIMIT 1001',[$tenant,$tenant,$account,$from,$to])->fetchAll();
    if(count($expected)>1000||count($actual)>1000){echo '<p class="alert error">بازه را محدود کنید؛ بیش از هزار گردش وجود دارد.</p>';return;}
    $labels=['invoice_pos'=>'دریافت کارتخوان','invoice_refund'=>'استرداد فاکتور','expense_payment'=>'پرداخت هزینه','expense_settlement'=>'تسویه کارکنان','expense_return'=>'برگشت هزینه'];
    echo '<section class="card"><h2>گردش مورد انتظار سامانه</h2><div class="table-wrap"><table><thead><tr><th>نوع / شناسه</th><th>تاریخ</th><th>مرجع</th><th>جهت</th><th>مبلغ</th><th>مانده تطبیق</th></tr></thead><tbody>';
    foreach($expected as $x)echo '<tr><td>'.e($labels[$x['event_type']]).' #'.fa_digits((string)$x['event_id']).'</td><td>'.e(jalali_datetime($x['event_date'],true)).'</td><td>'.e(display_financial_reference($x['reference'])).'</td><td>'.($x['direction']==='credit'?'واریز':'برداشت').'</td><td>'.money_toman($x['amount']).'</td><td>'.money_toman(invoice_checked_total($x['amount'])-invoice_checked_total($x['matched'])).'</td></tr>';
    echo '</tbody></table></div></section><section class="card"><h2>صورتحساب واقعی و تطبیق</h2>';
    foreach($actual as $s){
        $remaining=invoice_checked_total($s['amount'])-invoice_checked_total($s['matched']);
        echo '<details><summary>'.e(jalali_datetime($s['entry_date'],true)).' — '.e(display_financial_reference($s['reference'])).' — '.money_toman($s['amount']).' | مانده '.money_toman($remaining).'</summary>';
        if($remaining>0){
            echo '<form method="post" class="form-grid">'.csrf_field().'<input type="hidden" name="action" value="bank_match"><input type="hidden" name="account_id" value="'.$account.'"><input type="hidden" name="statement_id" value="'.(int)$s['id'].'"><input type="hidden" name="request_key" value="'.bin2hex(random_bytes(32)).'"><label>رویداد<select name="event" required><option value="">انتخاب رویداد</option>';
            foreach($expected as $x)if($x['direction']===$s['direction']&&invoice_checked_total($x['amount'])>invoice_checked_total($x['matched']))echo '<option value="'.e($x['event_type'].':'.$x['event_id']).'">'.e($labels[$x['event_type']].' #'.fa_digits((string)$x['event_id'])).' — '.money_toman(invoice_checked_total($x['amount'])-invoice_checked_total($x['matched'])).'</option>';
            echo '</select></label><label>مبلغ تطبیق<input name="amount" inputmode="numeric" required value="'.e((string)$remaining).'" data-money-input></label><button>ثبت تطبیق</button></form>';
        }
        echo '</details>';
    }
    echo '</section>';
    $legacy=query("SELECT p.id,p.tracking_number,p.amount,p.paid_at FROM invoice_payments p LEFT JOIN invoice_payment_bank_snapshot s ON s.company_id=p.company_id AND s.payment_id=p.id WHERE p.company_id=? AND p.payment_method='pos' AND p.voided_at IS NULL AND s.payment_id IS NULL AND DATE(p.paid_at) BETWEEN ? AND ?".report_branch_sql($tenant,'p.branch_id')." ORDER BY p.id DESC LIMIT 101",[$tenant,$from,$to])->fetchAll();
    echo '<section class="card"><h2>دریافت‌های فاقد مقصد بانکی مستند</h2>';
    if(count($legacy)>100)echo '<p>صد مورد اول؛ برای بررسی کامل بازه را کوچک کنید.</p>';
    foreach(array_slice($legacy,0,100) as $p)echo '<details><summary>رسید '.fa_digits((string)$p['id']).' — '.money_toman($p['amount']).' — '.e(display_financial_reference($p['tracking_number']??'')).'</summary><form method="post" class="form-grid">'.csrf_field().'<input type="hidden" name="action" value="bank_map_receipt"><input type="hidden" name="account_id" value="'.$account.'"><input type="hidden" name="payment_id" value="'.(int)$p['id'].'"><label>شماره پایانه تاریخی<input name="terminal_number" required inputmode="numeric"></label><label>مستند مقصد تاریخی در حساب انتخاب‌شده<input name="evidence" required minlength="5" maxlength="500"></label><button>ثبت مقصد مستند</button></form></details>';
    echo '</section>';
}
