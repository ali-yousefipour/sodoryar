<?php
declare(strict_types=1);

/** Independent, tenant-scoped cash/POS payments. Money is stored as whole tomans. */
function invoice_payment_ledger_ready(): bool {
    return database_table_exists('invoice_payments');
}
/** Existing invoice access is checked independently of the receiving branch. */
function invoice_assert_branch_access(int $tenant,int $invoiceId): void {
    if(!function_exists('branches_ready')||!branches_ready())return;
    $branch=query('SELECT branch_id FROM invoices WHERE company_id=? AND id=?',[$tenant,$invoiceId])->fetchColumn();
    $allowed=array_map('intval',array_column(report_branch_choices($tenant),'id'));
    if(!$branch||!in_array((int)$branch,$allowed,true))throw new RuntimeException('سند خارج از شعب مجاز شماست.');
}
function invoice_void_refunds_ready(): bool {
    return (bool)query("SELECT 1 FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='invoice_void_refunds'")->fetchColumn();
}
function invoice_credit_refunds_ready(): bool {
    return invoice_void_refunds_ready()&&(bool)query("SELECT 1 FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='invoice_void_refunds' AND COLUMN_NAME='request_key'")->fetchColumn()
        &&!(bool)query("SELECT 1 FROM information_schema.STATISTICS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='invoice_void_refunds' AND INDEX_NAME='uq_invoice_refund_payment'")->fetchColumn();
}
/** A credit exists only after a recorded, tenant-scoped operator decision. */
function invoice_credit_approvals_ready(): bool {
    static $installed=false;
    if($installed)return true;
    return $installed=database_table_exists('invoice_credit_approvals');
}
function invoice_confirm_overpayment(int $tenant,int $invoiceId,int $total,int $paid,array $input,string $reason): void {
    $surplus=max(0,$paid-$total);
    if($surplus===0){
        // Revoke any earlier consent after the surplus disappears, so it
        // cannot silently reactivate after another invoice/payment revision.
        if(invoice_credit_approvals_ready()){
            if(!db()->inTransaction())throw new LogicException('Credit revocation requires transaction.');
            query('DELETE FROM invoice_credit_approvals WHERE company_id=? AND invoice_id=?',[$tenant,$invoiceId]);
        }
        return;
    }
    if(!invoice_credit_approvals_ready())
        throw new RuntimeException('برای تأیید بستانکاری ابتدا مهاجرت ۰۳۷ را نصب کنید.');
    if(($input['approve_customer_credit']??'')!=='1')
        throw new RuntimeException('دریافتی از مبلغ فاکتور بیشتر است. آیا می‌خواهید تاکسیران بستانکار شود؟ برای ثبت، گزینه تأیید بستانکاری را انتخاب کنید؛ در غیر این صورت مبلغ دریافت را اصلاح کنید.');
    if(!db()->inTransaction())throw new LogicException('Credit approval requires transaction.');
    $actor=(int)user()['id'];
    $note=trim($reason)!==''?mb_substr(trim($reason),0,500):'تأیید آگاهانه دریافت مازاد و بستانکاری تاکسیران';
    query('INSERT INTO invoice_credit_approvals(company_id,invoice_id,approved_amount,approved_by,reason) VALUES(?,?,?,?,?)
        ON DUPLICATE KEY UPDATE approved_amount=VALUES(approved_amount),approved_by=VALUES(approved_by),approved_at=NOW(),reason=VALUES(reason)',
        [$tenant,$invoiceId,$surplus,$actor,$note]);
    audit('invoice.credit.approved',json_encode(['invoice_id'=>$invoiceId,'surplus'=>$surplus,'by'=>$actor],JSON_THROW_ON_ERROR|JSON_UNESCAPED_UNICODE),$tenant);
}
/** Returns the approved portion only; legacy overpayments are NOT auto-credited. */
function invoice_approved_credit(int $tenant,int $invoiceId,int $paid,int $total): int {
    if($paid<=$total||!invoice_credit_approvals_ready())return 0;
    $approved=query('SELECT approved_amount FROM invoice_credit_approvals WHERE company_id=? AND invoice_id=?',[$tenant,$invoiceId])->fetchColumn();
    return min(max(0,$paid-$total),max(0,(int)($approved?:0)));
}
/** SQL expression for credit and dashboard drilldowns. Caller must scope invoices by tenant. */
function invoice_approved_credit_sql(string $invoiceAlias,string $paidExpression): string {
    if(!in_array($invoiceAlias,['i','invoices'],true))throw new LogicException('Invalid invoice alias');
    if(!invoice_credit_approvals_ready())return '0';
    return 'LEAST(GREATEST(('.$paidExpression.')-'.$invoiceAlias.'.total_amount,0),COALESCE((SELECT a.approved_amount FROM invoice_credit_approvals a WHERE a.company_id='.$invoiceAlias.'.company_id AND a.invoice_id='.$invoiceAlias.'.id),0))';
}
/** SQL expression for retained money, without rewriting gross receipt history. */
function invoice_net_payment_sql(string $alias='invoice_payments',?string $exclusive=null): string {
    if(!in_array($alias,['invoice_payments','p','pm'],true))throw new LogicException('Invalid payment alias.');
    if(!invoice_void_refunds_ready())return $alias.'.amount';
    $date='';
    if($exclusive!==null){
        $parsed=DateTimeImmutable::createFromFormat('!Y-m-d',$exclusive);
        if(!$parsed||$parsed->format('Y-m-d')!==$exclusive)throw new LogicException('Invalid cutoff.');
        $date=" AND rf.refunded_at<'".$exclusive." 00:00:00'";
    }
    return '('.$alias.'.amount-COALESCE((SELECT SUM(rf.amount) FROM invoice_void_refunds rf WHERE rf.company_id='.$alias.'.company_id AND rf.payment_id='.$alias.'.id'.$date.'),0))';
}
function invoice_payment_refundable_rows(int $tenant,int $invoiceId): array {
    $rows=get_invoice_payment_rows($tenant,$invoiceId);
    if(!invoice_void_refunds_ready()){
        foreach($rows as &$p)$p['refundable']=invoice_checked_total($p['amount']);
        unset($p);return $rows;
    }
    $returned=query('SELECT payment_id,SUM(amount) refunded FROM invoice_void_refunds WHERE company_id=? AND invoice_id=? GROUP BY payment_id',[$tenant,$invoiceId])->fetchAll();
    $map=array_column($returned,'refunded','payment_id');
    foreach($rows as &$p){
        $gross=invoice_checked_total($p['amount']);$refund=invoice_checked_total($map[$p['id']]??0);
        if($refund>$gross)throw new RuntimeException('مبلغ استرداد از دریافت اولیه بیشتر است.');
        $p['refundable']=$gross-$refund;
    }
    unset($p);return $rows;
}
/** Post a confirmed actual refund in the current transaction. */
function invoice_refund_post(int $tenant,int $invoiceId,array $row,int $amount,string $reference,?string $key=null,?string $hash=null,?string $reason=null): void {
    if(!db()->inTransaction())throw new LogicException('Invoice refund requires transaction.');
    if(!invoice_void_refunds_ready()||!branches_ready()||!cashbox_ready())throw new RuntimeException('ساختار مالی استرداد آماده نیست.');
    if($amount<=0||$amount>invoice_checked_total($row['refundable'])||$reference===''||mb_strlen($reference)>120)throw new RuntimeException('مبلغ یا مرجع استرداد نامعتبر است.');
    $actor=(int)user()['id'];$receiptId=(int)$row['id'];
    accounting_assert_write_open($tenant,date('Y-m-d'));
    $receipt=query('SELECT branch_id FROM invoice_payments WHERE company_id=? AND invoice_id=? AND id=? AND voided_at IS NULL FOR UPDATE',[$tenant,$invoiceId,$receiptId])->fetch();
    if(!$receipt)throw new RuntimeException('دریافت اولیه یافت نشد.');
    $branch=branch_require($tenant,$actor,$receipt['branch_id']);
    $shift=null;$adjustment=null;$terminal=null;
    if($row['payment_method']==='cash'){
        $shift=branch_payment_shift($tenant,$actor,$branch,['method'=>'cash']);
        if($amount>cashbox_expected_cash($tenant,$shift))throw new RuntimeException('موجودی صندوق فعال شعبه برای استرداد کافی نیست.');
        query("INSERT INTO cash_shift_adjustments(company_id,shift_id,direction,amount,reason,created_by) VALUES(?,?,'out',?,?,?)",[$tenant,$shift,$amount,'استرداد فاکتور '.$invoiceId.' رسید '.$receiptId,$actor]);
        $adjustment=(int)db()->lastInsertId();
    }else{
        $terminal=(int)$row['terminal_id'];
        if(!$terminal)throw new RuntimeException('کارتخوان دریافت اولیه نامشخص است.');
        if(function_exists('bank_reconciliation_ready')&&bank_reconciliation_ready()&&!query('SELECT payment_id FROM invoice_payment_bank_snapshot WHERE company_id=? AND payment_id=?',[$tenant,$receiptId])->fetch())throw new RuntimeException('ابتدا مقصد بانکی دریافت اولیه را مستند کنید.');
        if($reference===(string)$row['tracking_number']||$reference===(string)$row['reference_number'])throw new RuntimeException('مرجع استرداد باید مستقل از مرجع دریافت اولیه باشد.');
    }
    if(query('SELECT id FROM invoice_void_refunds WHERE company_id=? AND payment_id=? AND reference=? LIMIT 1',[$tenant,$receiptId,$reference])->fetch())throw new RuntimeException('مرجع استرداد قبلاً ثبت شده است.');
    $args=[$tenant,$invoiceId,$receiptId,$branch,$amount,$row['payment_method'],$terminal,$shift,$adjustment,$reference,$actor];
    if($key!==null){
        if(!invoice_credit_refunds_ready())throw new RuntimeException('ابتدا مهاجرت ۰۳۵ را نصب کنید.');
        query('INSERT INTO invoice_void_refunds(company_id,invoice_id,payment_id,branch_id,amount,method,terminal_id,cash_shift_id,cash_adjustment_id,reference,actor_id,request_key,request_hash,reason) VALUES(?,?,?,?,?,?,?,?,?,?,?,?,?,?)',array_merge($args,[$key,$hash,$reason]));
    }else query('INSERT INTO invoice_void_refunds(company_id,invoice_id,payment_id,branch_id,amount,method,terminal_id,cash_shift_id,cash_adjustment_id,reference,actor_id) VALUES(?,?,?,?,?,?,?,?,?,?,?)',$args);
}
/** Full void refunds only the remaining amount of each original receipt. */
function invoice_refund_for_void(int $tenant,int $invoiceId,array $input): void {
    if(!db()->inTransaction())throw new LogicException('Invoice refund requires transaction.');
    $rows=array_values(array_filter(invoice_payment_refundable_rows($tenant,$invoiceId),static fn($p)=>$p['refundable']>0));
    if(!$rows)return;
    // Voiding the sale and returning money are separate financial events.
    // Without an explicitly confirmed refund, preserve original receipts and
    // leave the retained payment available for later reconciliation/credit.
    if(($input['refund_confirmed']??'')!=='1'){
        audit('invoice.void.without_refund',json_encode(['invoice_id'=>$invoiceId,'retained_receipt_count'=>count($rows)],JSON_THROW_ON_ERROR),$tenant);
        return;
    }
    $refs=$input['refund_reference']??[];
    if(!is_array($refs)||count($refs)!==count($rows))throw new RuntimeException('مرجع استرداد هر دریافت را وارد کنید.');
    foreach($rows as $row)invoice_refund_post($tenant,$invoiceId,$row,$row['refundable'],trim(ascii_digits((string)($refs[$row['id']]??''))));
    audit('invoice.refund.confirmed',json_encode(['invoice_id'=>$invoiceId,'receipt_count'=>count($rows)],JSON_THROW_ON_ERROR),$tenant);
}
/** Pay out only existing customer credit. No change to sale, original receipt or closed shift. */
function invoice_refund_credit(int $tenant,int $invoiceId,array $input): void {
    require_permission('invoices.void');require_permission('finance.reconcile');
    if(!invoice_credit_refunds_ready())throw new RuntimeException('ابتدا مهاجرت ۰۳۵ را نصب کنید.');
    $payment=filter_var($input['payment_id']??null,FILTER_VALIDATE_INT,['options'=>['min_range'=>1]]);
    $amount=invoice_payment_amount($input['amount']??'');
    $key=(string)($input['request_key']??'');$reference=trim(ascii_digits((string)($input['reference']??'')));$reason=trim((string)($input['reason']??''));
    if(!$payment||!preg_match('/^[a-f0-9]{64}$/D',$key)||$reference===''||mb_strlen($reference)>120||mb_strlen($reason)<5||mb_strlen($reason)>500||($input['refund_confirmed']??'')!=='1')throw new RuntimeException('اطلاعات و تأیید استرداد واقعی الزامی است.');
    $hash=hash('sha256',json_encode([$invoiceId,$payment,$amount,$reference,$reason,(int)user()['id']],JSON_THROW_ON_ERROR));
    db()->beginTransaction();
    try{
        query('SELECT id FROM companies WHERE id=? FOR UPDATE',[$tenant])->fetch();
        $invoice=query('SELECT * FROM invoices WHERE company_id=? AND id=? FOR UPDATE',[$tenant,$invoiceId])->fetch();
        if(!$invoice)throw new RuntimeException('فاکتور پیدا نشد.');
        require_document_owner((int)$invoice['user_id']);invoice_assert_branch_access($tenant,$invoiceId);
        $existing=query('SELECT request_hash FROM invoice_void_refunds WHERE company_id=? AND request_key=?',[$tenant,$key])->fetch();
        if($existing){if(!hash_equals($existing['request_hash'],$hash))throw new RuntimeException('درخواست تکراری مغایر است.');db()->commit();return;}
        if(query('SELECT invoice_id FROM invoice_voids WHERE company_id=? AND invoice_id=?',[$tenant,$invoiceId])->fetch())throw new RuntimeException('فاکتور ابطال شده است.');
        $summary=invoice_payment_totals($tenant,$invoiceId,invoice_checked_total($invoice['total_amount']));
        if($amount>$summary['credit'])throw new RuntimeException('مبلغ استرداد بیشتر از بستانکاری مشتری است.');
        $row=null;foreach($summary['payments'] as $p)if((int)$p['id']===$payment){$row=$p;break;}
        if(!$row)throw new RuntimeException('رسید اولیه متعلق به فاکتور نیست.');
        invoice_refund_post($tenant,$invoiceId,$row,$amount,$reference,$key,$hash,$reason);
        audit('invoice.credit.refund',json_encode(['invoice_id'=>$invoiceId,'payment_id'=>$payment,'amount'=>$amount,'reason'=>$reason],JSON_THROW_ON_ERROR|JSON_UNESCAPED_UNICODE),$tenant);
        db()->commit();
    }catch(Throwable $ex){if(db()->inTransaction())db()->rollBack();throw $ex;}
}
function invoice_checked_total(mixed $value): int {
    $total=filter_var($value,FILTER_VALIDATE_INT,['options'=>['min_range'=>0]]);
    if($total===false)throw new RuntimeException('جمع مالی خارج از محدوده مجاز است.');
    return $total;
}
function invoice_checked_sum(int $a,int $b): int {
    if($a<0||$b<0||$b>PHP_INT_MAX-$a)throw new RuntimeException('جمع مالی خارج از محدوده مجاز است.');
    return $a+$b;
}
function invoice_payment_amount(mixed $value): int {
    if (!is_string($value) && !is_int($value)) throw new RuntimeException('مبلغ پرداخت نامعتبر است.');
    $input=trim(ascii_digits((string)$value));
    $input=str_replace(['٬','،'],',',$input);
    if (!preg_match('/^(?:[0-9]+|[0-9]{1,3}(?:,[0-9]{3})+)$/D',$input)) {
        throw new RuntimeException('جداکننده‌های سه‌رقمی مبلغ پرداخت نامعتبر است.');
    }
    $digits=str_replace(',', '',$input);
    $digits=ltrim($digits,'0');
    $max=(string)PHP_INT_MAX;
    if ($digits==='' || !preg_match('/^[0-9]+$/D',$digits)
        || strlen($digits)>strlen($max)
        || (strlen($digits)===strlen($max) && strcmp($digits,$max)>0)) {
        throw new RuntimeException('مبلغ پرداخت باید عدد صحیح و معتبر باشد.');
    }
    $amount=(int)$digits;
    if ($amount<=0) throw new RuntimeException('مبلغ هر پرداخت باید بیشتر از صفر باشد.');
    return $amount;
}
function invoice_payment_rows(array $posted, int $total, bool $allowPartial=false, bool $allowApprovedExcess=false): array {
    if ($allowPartial && $posted===[]) return [];
    if (!array_is_list($posted) || !$posted || count($posted)>50) {
        throw new RuntimeException('حداقل یک و حداکثر ۵۰ تراکنش پرداخت قابل ثبت است.');
    }
    $rows=[]; $sum=0; $seenPosReferences=[];
    foreach ($posted as $entry) {
        if (!is_array($entry)) throw new RuntimeException('ساختار تراکنش نامعتبر است.');
        $method=(string)($entry['method']??'');
        if (!in_array($method,['cash','pos'],true)) throw new RuntimeException('روش پرداخت نامعتبر است.');
        $amount=invoice_payment_amount($entry['amount']??'');
        if (!$allowApprovedExcess && $amount>$total-$sum) throw new RuntimeException('مجموع تراکنش‌ها بیشتر از مبلغ فاکتور است؛ ابتدا تأیید بستانکاری را انتخاب کنید.');
        $terminalValue=trim(ascii_digits((string)($entry['terminal']??'')));
        if ($terminalValue!=='' && !preg_match('/^[1-9][0-9]{0,18}$/D',$terminalValue)) throw new RuntimeException('شناسه کارتخوان نامعتبر است.');
        if ($terminalValue!=='' && (strlen($terminalValue)>strlen((string)PHP_INT_MAX)
            || (strlen($terminalValue)===strlen((string)PHP_INT_MAX) && strcmp($terminalValue,(string)PHP_INT_MAX)>0))) {
            throw new RuntimeException('شناسه کارتخوان خارج از محدوده مجاز است.');
        }
        $terminal=$method==='pos' && $terminalValue!==''?(int)$terminalValue:null;
        $tracking=trim(ascii_digits((string)($entry['tracking']??'')));
        $reference=trim(ascii_digits((string)($entry['reference']??'')));
        if (mb_strlen($tracking)>120 || mb_strlen($reference)>120) throw new RuntimeException('شناسه پیگیری یا مرجع طولانی است.');
        if ($method==='pos' && $tracking==='') throw new RuntimeException('شماره پیگیری کارتخوان الزامی است.');
        if ($method==='pos' && $tracking!=='') {
            // Same device and tracking number cannot represent two payments on this invoice.
            // Tracking numbers may legitimately repeat across different terminals.
            foreach ($seenPosReferences as $seen) {
                if ($seen['tracking']===$tracking && ($terminal!==null && $seen['terminal']===$terminal)) {
                    throw new RuntimeException('شماره پیگیری تکراری برای این کارتخوان ثبت شده است.');
                }
            }
            $seenPosReferences[]=['terminal'=>$terminal,'tracking'=>$tracking];
        }
        $rows[]=['method'=>$method,'amount'=>$amount,'tracking'=>$method==='pos'?$tracking:'','reference'=>$method==='pos'?$reference:'','terminal'=>$terminal];
        $sum=invoice_checked_sum($sum,$amount);
    }
    if (!$allowPartial && $sum<$total) {
        throw new RuntimeException('برای ثبت فاکتور باید جمع پرداخت‌ها با مبلغ نهایی برابر باشد.');
    }
    if ($sum>$total && !$allowApprovedExcess) {
        throw new RuntimeException('دریافتی مازاد تنها با تأیید صریح بستانکاری مجاز است.');
    }
    return $rows;
}
function create_invoice_payment_rows(int $tenant,int $invoiceId,int $creator,array $rows): void {
    $branch=null;
    if (function_exists('branches_ready') && branches_ready()) {
        $branch=(int)query('SELECT branch_id FROM invoices WHERE company_id=? AND id=? FOR UPDATE',[$tenant,$invoiceId])->fetchColumn();
        branch_require($tenant,$creator,$branch);
    }
    foreach ($rows as $row) {
        assert_unique_invoice_pos_receipt($tenant,$row);
        if ($branch!==null) {
            $cashShift=branch_payment_shift($tenant,$creator,$branch,$row);
            query('INSERT INTO invoice_payments(company_id,invoice_id,branch_id,payment_method,amount,terminal_id,tracking_number,reference_number,paid_at,created_by,cash_shift_id) VALUES(?,?,?,?,?,?,?,?,NOW(),?,?)',
                [$tenant,$invoiceId,$branch,$row['method'],$row['amount'],$row['terminal']??null,$row['tracking']?:null,$row['reference']?:null,$creator,$cashShift]);
            if(function_exists('bank_snapshot_pos_receipt'))bank_snapshot_pos_receipt($tenant,$invoiceId,(int)db()->lastInsertId(),$creator,$row);
            continue;
        }
        $terminal=$row['terminal']??null;
        if ($terminal!==null && !query('SELECT id FROM pos_settings WHERE id=? AND company_id=? AND is_active=1',[$terminal,$tenant])->fetch()) {
            throw new RuntimeException('کارتخوان انتخاب‌شده معتبر یا متعلق به این شرکت نیست.');
        }
        $cashShift=function_exists('cashbox_active_shift')?cashbox_active_shift($tenant,$creator):null;
        if ($cashShift!==null) {
            query('INSERT INTO invoice_payments (company_id,invoice_id,payment_method,amount,terminal_id,tracking_number,reference_number,paid_at,created_by,cash_shift_id) VALUES (?,?,?,?,?,?,?,NOW(),?,?)',
                [$tenant,$invoiceId,$row['method'],$row['amount'],$terminal,$row['tracking']!==''?$row['tracking']:null,$row['reference']?:null,$creator,$cashShift]);
        } else {
            query('INSERT INTO invoice_payments (company_id,invoice_id,payment_method,amount,terminal_id,tracking_number,reference_number,paid_at,created_by) VALUES (?,?,?,?,?,?,?,NOW(),?)',
                [$tenant,$invoiceId,$row['method'],$row['amount'],$terminal,$row['tracking']!==''?$row['tracking']:null,$row['reference']?:null,$creator]);
        }
        if(function_exists('bank_snapshot_pos_receipt'))bank_snapshot_pos_receipt($tenant,$invoiceId,(int)db()->lastInsertId(),$creator,$row);
    }
}
/** Company lock serializes receipt checks across different invoices and sessions. */
function assert_unique_invoice_pos_receipt(int $tenant,array $row,?string $paidAt=null,?int $excludeInvoice=null): void {
    if ($row['method']!=='pos') return;
    if (trim((string)($row['tracking']??''))==='') throw new RuntimeException('شماره پیگیری کارتخوان الزامی است.');
    if (!db()->inTransaction()) throw new LogicException('Receipt validation requires a transaction.');
    query('SELECT id FROM companies WHERE id=? FOR UPDATE',[$tenant])->fetch();
    $terminal=$row['terminal']??null;
    if($terminal===null)return; // Unknown device cannot prove a duplicate receipt.
    $day=new DateTimeImmutable($paidAt??'today',new DateTimeZone('Asia/Tehran'));
    $day=$day->setTime(0,0);
    $excluded=$excludeInvoice===null?'':' AND p.invoice_id<>'.(int)$excludeInvoice;
    $activeInvoiceOnly=database_table_exists('invoice_voids')
        ? ' AND NOT EXISTS (SELECT 1 FROM invoice_voids v WHERE v.company_id=p.company_id AND v.invoice_id=p.invoice_id)'
        : '';
    $duplicate=query('SELECT p.id FROM invoice_payments p WHERE p.company_id=? AND p.payment_method=\'pos\'
        AND p.tracking_number=? AND p.voided_at IS NULL AND p.terminal_id=?'
        .$activeInvoiceOnly.' AND p.paid_at>=? AND p.paid_at<?'.$excluded.' LIMIT 1 FOR UPDATE',
        [$tenant,$row['tracking'],$terminal,$day->format('Y-m-d').' 00:00:00',$day->modify('+1 day')->format('Y-m-d').' 00:00:00'])->fetch();
    if ($duplicate) throw new RuntimeException('این فیش کارتخوان قبلاً در شرکت ثبت شده است؛ شماره پیگیری تکراری است.');
}
function get_invoice_payment_rows(int $tenant,int $invoiceId): array {
    if (!invoice_payment_ledger_ready()) return [];
    return query('SELECT id,payment_method,amount,terminal_id,tracking_number,reference_number,paid_at FROM invoice_payments WHERE company_id=? AND invoice_id=? AND voided_at IS NULL ORDER BY id',
        [$tenant,$invoiceId])->fetchAll();
}
function invoice_payment_totals(int $tenant,int $invoiceId,int $total): array {
    // Historical canceled receipts remain auditable but never contribute to totals.
    $voided=database_table_exists('invoice_voids') &&
        (bool)query('SELECT 1 FROM invoice_voids WHERE company_id=? AND invoice_id=? LIMIT 1',[$tenant,$invoiceId])->fetchColumn();
    if($voided)return ['payments'=>[],'paid'=>0,'gross_paid'=>0,'refunded'=>0,'remaining'=>0,'credit'=>0,'unapproved_excess'=>0,'voided'=>true];
    $payments=invoice_payment_refundable_rows($tenant,$invoiceId);
    $paid=0;$gross=0;foreach($payments as $p){$gross=invoice_checked_sum($gross,invoice_checked_total($p['amount']));$paid=invoice_checked_sum($paid,$p['refundable']);}
    $credit=invoice_approved_credit($tenant,$invoiceId,$paid,$total);
    return ['payments'=>$payments,'paid'=>$paid,'gross_paid'=>$gross,'refunded'=>$gross-$paid,'remaining'=>max(0,$total-$paid),
        'credit'=>$credit,'unapproved_excess'=>max(0,$paid-$total-$credit),'voided'=>false];
}

/** Follow-up collections require 017 and execute under the caller's locked invoice transaction. */
function invoice_followup_ready(): bool {
    static $ready=null;
    if ($ready===null) $ready=invoice_payment_ledger_ready()
        && (bool)query("SHOW COLUMNS FROM invoice_payments LIKE 'request_key'")->fetch();
    return $ready;
}
function invoice_followup_record(int $tenant,int $invoiceId,int $creator,array $row,string $key): int {
    if (!invoice_followup_ready()) throw new RuntimeException('برای دریافت مانده، ابتدا مهاجرت دیتابیس ۰۱۷ را اجرا کنید.');
    if (!preg_match('/^[a-f0-9]{64}$/D',$key)) throw new RuntimeException('شناسه یکتای عملیات دریافت نامعتبر است.');
    if (function_exists('branches_ready') && branches_ready()) {
        $branch=branch_require($tenant,$creator,$_POST['receiving_branch_id']??null);
        assert_unique_invoice_pos_receipt($tenant,$row);
        $shift=branch_payment_shift($tenant,$creator,$branch,$row);
        query('INSERT INTO invoice_payments(company_id,invoice_id,branch_id,payment_method,amount,terminal_id,tracking_number,reference_number,paid_at,created_by,request_key,cash_shift_id) VALUES(?,?,?,?,?,?,?,?,NOW(),?,?,?)',
            [$tenant,$invoiceId,$branch,$row['method'],$row['amount'],$row['terminal']??null,$row['tracking']?:null,$row['reference']?:null,$creator,$key,$shift]);
        $paymentId=(int)db()->lastInsertId();
        if(function_exists('bank_snapshot_pos_receipt'))bank_snapshot_pos_receipt($tenant,$invoiceId,$paymentId,$creator,$row);
        return $paymentId;
    }
    $terminal=$row['terminal']??null;
    if ($terminal!==null && !query('SELECT id FROM pos_settings WHERE id=? AND company_id=? AND is_active=1',[$terminal,$tenant])->fetch()) {
        throw new RuntimeException('دستگاه کارتخوان متعلق به شرکت یا فعال نیست.');
    }
    assert_unique_invoice_pos_receipt($tenant,$row);
    $cashShift=function_exists('cashbox_active_shift')?cashbox_active_shift($tenant,$creator):null;
    if ($cashShift!==null) {
        query('INSERT INTO invoice_payments (company_id,invoice_id,payment_method,amount,terminal_id,tracking_number,reference_number,paid_at,created_by,request_key,cash_shift_id) VALUES (?,?,?,?,?,?,?,NOW(),?,?,?)',
            [$tenant,$invoiceId,$row['method'],$row['amount'],$terminal,$row['tracking']!==''?$row['tracking']:null,$row['reference']?:null,$creator,$key,$cashShift]);
    } else {
        query('INSERT INTO invoice_payments (company_id,invoice_id,payment_method,amount,terminal_id,tracking_number,reference_number,paid_at,created_by,request_key) VALUES (?,?,?,?,?,?,?,NOW(),?,?)',
            [$tenant,$invoiceId,$row['method'],$row['amount'],$terminal,$row['tracking']!==''?$row['tracking']:null,$row['reference']?:null,$creator,$key]);
    }
    $paymentId=(int)db()->lastInsertId();
        if(function_exists('bank_snapshot_pos_receipt'))bank_snapshot_pos_receipt($tenant,$invoiceId,$paymentId,$creator,$row);
        return $paymentId;
}

/** Corrections are not new collections. Keep receipt identity, timestamp, creator and shift.
 * Caller holds invoice lock and transaction; each original receipt is edited once.
 */
function correct_invoice_payment_rows(int $tenant,int $invoiceId,array $old,array $replacement,string $reason,bool $allowAmountChange=false): array {
    if(!db()->inTransaction())throw new LogicException('Receipt correction requires a transaction.');
    if(invoice_void_refunds_ready()&&query('SELECT id FROM invoice_void_refunds WHERE company_id=? AND invoice_id=? LIMIT 1',[$tenant,$invoiceId])->fetch())throw new RuntimeException('دریافت دارای سند استرداد قابل اصلاح نیست.');
    if(!$old || count($old)!==count($replacement))throw new RuntimeException('تعداد تراکنش‌های قبلی در اصلاح فیش قابل تغییر نیست.');
    if(mb_strlen($reason)<5||mb_strlen($reason)>500)throw new RuntimeException('دلیل اصلاح نامعتبر است.');
    query('SELECT id FROM companies WHERE id=? FOR UPDATE',[$tenant])->fetch();
    $seen=[];$changes=[];
    foreach($old as $index=>$before){
        $after=$replacement[$index];
        $amountBefore=invoice_checked_total($before['amount']);
        $amountAfter=invoice_checked_total($after['amount']);
        $amountChanged=$amountBefore!==$amountAfter;
        if($amountChanged&&!$allowAmountChange)throw new RuntimeException('اصلاح مبلغ دریافت فقط از طریق اصلاحیه مالی مستند مجاز است.');
        if($amountChanged&&!can('finance.reconcile'))throw new RuntimeException('اصلاح مبلغ دریافت نیازمند مجوز تطبیق مالی است.');
        $paidAt=(string)$before['paid_at'];
        accounting_assert_write_open($tenant,substr($paidAt,0,10));
        $terminal=$after['terminal']??null;
        if(function_exists('bank_reconciliation_ready')&&bank_reconciliation_ready()){
            $changedMethod=$before['payment_method']!==$after['method']||(int)($before['terminal_id']??0)!==(int)($terminal??0);
            $changedReference=(string)($before['tracking_number']??'')!==(string)($after['tracking']??'')||(string)($before['reference_number']??'')!==(string)($after['reference']??'');
            if(bank_receipt_is_matched($tenant,(int)$before['id'])&&($changedMethod||$changedReference||$amountChanged))throw new RuntimeException('مبلغ یا مشخصات دریافت تطبیق‌یافته با بانک قابل تغییر مستقیم نیست؛ ابتدا مغایرت را از گردش تطبیق بانکی اصلاح کنید.');
            if($changedMethod&&query('SELECT payment_id FROM invoice_payment_bank_snapshot WHERE company_id=? AND payment_id=?',[$tenant,$before['id']])->fetch())throw new RuntimeException('مقصد بانکی مستند دریافت قابل تغییر مستقیم نیست.');
        }
        if(function_exists('branches_ready')&&branches_ready()){
            $receipt=query('SELECT branch_id,cash_shift_id,created_by FROM invoice_payments WHERE company_id=? AND invoice_id=? AND id=? FOR UPDATE',[$tenant,$invoiceId,$before['id']])->fetch();
            if(!$receipt)throw new RuntimeException('دریافت اولیه یافت نشد.');
            branch_require($tenant,(int)user()['id'],$receipt['branch_id']);
            $newShift=$receipt['cash_shift_id'];
            if($amountChanged&&$before['payment_method']==='cash'&&$receipt['cash_shift_id']!==null){
                $cashStatus=query('SELECT status FROM cash_shifts WHERE company_id=? AND id=? FOR UPDATE',
                    [$tenant,$receipt['cash_shift_id']])->fetchColumn();
                if($cashStatus!=='open')throw new RuntimeException('صندوق این فیش تسویه یا بسته شده است؛ تغییر مبلغ فقط با سند تعدیل صندوق مجاز است.');
            }
            if($before['payment_method']!==$after['method']){
                if($after['method']==='cash'){
                    $historical=query("SELECT s.id FROM cash_shifts s JOIN cash_registers r ON r.id=s.register_id AND r.company_id=s.company_id WHERE s.company_id=? AND s.operator_id=? AND r.branch_id=? AND s.status='open' AND s.started_at<=? ORDER BY s.id DESC LIMIT 1 FOR UPDATE",[$tenant,$receipt['created_by'],$receipt['branch_id'],$paidAt])->fetch();
                    if(!$historical)throw new RuntimeException('صندوق باز و معتبر در زمان دریافت یافت نشد؛ اصلاح مستقیم مجاز نیست.');
                    $newShift=(int)$historical['id'];
                }else{
                    if(!$newShift||cashbox_expected_cash($tenant,(int)$newShift)<(int)$before['amount'])throw new RuntimeException('اصلاح نوع دریافت، موجودی صندوق را نامعتبر می‌کند.');
                    $newShift=null;
                }
            }
            if($after['method']==='pos' && (!$terminal||!query('SELECT a.terminal_id FROM pos_branch_assignments a WHERE a.company_id=? AND a.terminal_id=? AND a.branch_id=? AND a.effective_from<=? AND (a.effective_until IS NULL OR a.effective_until>?) FOR UPDATE',[$tenant,$terminal,$receipt['branch_id'],$paidAt,$paidAt])->fetch()))throw new RuntimeException('کارتخوان در تاریخ دریافت متعلق به شعبه نبوده است.');
        }
        if($terminal!==null && !query('SELECT id FROM pos_settings WHERE id=? AND company_id=? AND (is_active=1 OR id=?)',[$terminal,$tenant,$before['terminal_id']])->fetch())throw new RuntimeException('دستگاه کارتخوان نامعتبر است.');
        if($after['method']==='pos' && $terminal!==null){
            $key=json_encode([$terminal,$after['tracking'],substr($paidAt,0,10)],JSON_THROW_ON_ERROR);
            if(isset($seen[$key]))throw new RuntimeException('شماره پیگیری تکراری برای دستگاه و تاریخ دریافت.');
            $seen[$key]=true;
        }
        assert_unique_invoice_pos_receipt($tenant,$after,$paidAt,$invoiceId);
        $new=['id'=>(int)$before['id'],'payment_method'=>$after['method'],'amount'=>$amountAfter,'terminal_id'=>$terminal,'tracking_number'=>$after['tracking']!==''?$after['tracking']:null,'reference_number'=>$after['reference']!==''?$after['reference']:null,'paid_at'=>$paidAt];
        if(isset($receipt)){$before['cash_shift_id']=$receipt['cash_shift_id'];$new['cash_shift_id']=$newShift;}
        $changes[]=['before'=>$before,'after'=>$new];
    }
    foreach($changes as $change){
        $new=$change['after'];
        if(array_key_exists('cash_shift_id',$new)){
            query('UPDATE invoice_payments SET payment_method=?,amount=?,terminal_id=?,tracking_number=?,reference_number=?,cash_shift_id=? WHERE id=? AND company_id=? AND invoice_id=? AND voided_at IS NULL',[$new['payment_method'],$new['amount'],$new['terminal_id'],$new['tracking_number'],$new['reference_number'],$new['cash_shift_id'],$new['id'],$tenant,$invoiceId]);
            foreach(array_unique(array_filter([$change['before']['cash_shift_id'],$new['cash_shift_id']])) as $shift)
                if(cashbox_expected_cash($tenant,(int)$shift)<0)throw new RuntimeException('اصلاح دریافت موجب منفی شدن صندوق می‌شود.');
        }else query('UPDATE invoice_payments SET payment_method=?,amount=?,terminal_id=?,tracking_number=?,reference_number=? WHERE id=? AND company_id=? AND invoice_id=? AND voided_at IS NULL',
            [$new['payment_method'],$new['amount'],$new['terminal_id'],$new['tracking_number'],$new['reference_number'],$new['id'],$tenant,$invoiceId]);
    }
    return $changes;
}
