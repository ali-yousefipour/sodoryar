<?php
declare(strict_types=1);

/** Defaults for a new company, in its creation transaction; never changes existing categories. */
function expense_initialize_categories(int $tenant): void {
    if(!db()->inTransaction())throw new LogicException('Category provisioning requires a transaction.');
    $defaults=['خرید ملزومات مصرفی'=>'expense','پذیرایی و مواد غذایی'=>'expense','لوازم اداری'=>'expense','تعمیرات و نگهداری'=>'expense','تجهیزات سرمایه‌ای'=>'asset','خدمات'=>'expense','حمل‌ونقل'=>'expense','آب، برق، گاز و تلفن'=>'expense','اینترنت و ارتباطات'=>'expense','اجاره'=>'expense','سایر هزینه‌ها'=>'expense','موجودی کالا'=>'inventory','پیش‌پرداخت'=>'prepayment'];
    foreach($defaults as $name=>$classification)query('INSERT INTO expense_categories(company_id,name,classification) SELECT ?,?,? WHERE NOT EXISTS(SELECT 1 FROM expense_categories WHERE company_id=? AND name=?)',[$tenant,$name,$classification,$tenant,$name]);
}
function expenses_ready(): bool {
    if(!branches_ready() || (int)query("SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME IN ('expenses','expense_items','expense_payments','expense_categories','expense_events','company_bank_accounts')")->fetchColumn()!==6)return false;
    // Another development branch uses the same table names with an incompatible schema.
    return (int)query("SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=DATABASE() AND (
        (TABLE_NAME='expenses' AND COLUMN_NAME IN ('request_hash','classification','review_note')) OR
        (TABLE_NAME='expense_items' AND COLUMN_NAME='quantity') OR
        (TABLE_NAME='expense_payments' AND COLUMN_NAME IN ('account_id','tracking')) OR
        (TABLE_NAME='expense_events' AND COLUMN_NAME='event_type') OR
        (TABLE_NAME='expense_categories' AND COLUMN_NAME='classification'))")->fetchColumn()===8;
}
function expense_manager(): bool {return in_array(user()['role'],['company_admin','superadmin'],true);}
function expense_items_normalize(array $input): array {
    if(!$input||count($input)>100)throw new RuntimeException('حداقل یک و حداکثر صد قلم وارد کنید.');
    $items=[];$total=0;
    foreach($input as $r){
        if(!is_array($r))throw new RuntimeException('قلم نامعتبر است.');
        $title=trim((string)($r['title']??''));$unit=trim((string)($r['unit']??'عدد'));$desc=trim((string)($r['description']??''));
        if($title===''||mb_strlen($title)>180||$unit===''||mb_strlen($unit)>40||mb_strlen($desc)>500)throw new RuntimeException('مشخصات قلم نامعتبر است.');
        $q=invoice_payment_amount($r['quantity']??'');$p=invoice_payment_amount($r['price']??'');
        if($q>1000000||$p>intdiv(PHP_INT_MAX-$total,$q))throw new RuntimeException('مبلغ خارج از محدوده است.');
        $line=$q*$p;$total+=$line;$items[]=[$title,$desc,$q,$unit,$p,$line];
    }
    return [$items,$total];
}
function expense_event(int $tenant,int $id,string $event,string $reason=''): void {
    query('INSERT INTO expense_events(company_id,expense_id,actor_id,event_type,reason) VALUES(?,?,?,?,?)',[$tenant,$id,(int)user()['id'],$event,$reason]);
}
/** Posted documents require a company manager; unposted documents may be corrected by their owner. */
function expense_can_edit(array $x): bool {
    return can('expenses.create') && isset($x['version'])
        && in_array($x['approval_status'],['draft','rejected','pending','approved'],true)
        && (expense_manager() || ((int)$x['created_by']===(int)user()['id'] && $x['approval_status']!=='approved'));
}
function expense_allocation_key(array $alloc): array {
    $keys=array_map(static fn($p)=>json_encode([$p[0],(string)$p[1],$p[2]===null?null:(int)$p[2],(string)$p[3]],JSON_THROW_ON_ERROR),$alloc);
    sort($keys,SORT_STRING);return $keys;
}
function expense_saved_allocations(array $rows): array {
    return array_map(static fn($p)=>[$p['method'],invoice_checked_total($p['amount']),$p['method']==='cash'?(int)$p['cash_shift_id']:($p['method']==='bank'?(int)$p['account_id']:null),(string)($p['tracking']??'')],$rows);
}
/** Keep audit entries small enough for the existing TEXT column, including maximum-size documents. */
function expense_revision_audit(int $tenant,int $id,int $version,string $phase,array $document,array $items,array $payments): void {
    foreach(['document'=>[$document],'item'=>$items,'payment'=>$payments] as $kind=>$rows)
        foreach($rows as $row) audit('expense.revision.'.$phase,json_encode(['expense_id'=>$id,'version'=>$version,'kind'=>$kind,'data'=>$row],JSON_UNESCAPED_UNICODE|JSON_THROW_ON_ERROR),$tenant);
}
function expense_create(array $input): int {
    require_login();
    require_permission('expenses.create');
    if(!expenses_ready())throw new RuntimeException('ساختار هزینه‌ها آماده نیست.');
    $tenant=tenant_id();$actor=(int)user()['id'];
    if(is_super()&&(int)($input['id']??0)<=0)throw new RuntimeException('ثبت هزینه باید توسط کاربر همان شرکت انجام شود.');
    $branch=branch_require($tenant,$actor,$input['branch_id']??null);
    $category=filter_var($input['category_id']??null,FILTER_VALIDATE_INT,['options'=>['min_range'=>1]]);
    $date=jalali_to_gregorian_date((string)($input['expense_date']??''));$d=DateTimeImmutable::createFromFormat('!Y-m-d',$date);
    $title=trim((string)($input['title']??''));$notes=trim((string)($input['notes']??''));
    $key=(string)($input['request_key']??'');
    $mode=(string)($input['mode']??'submit');$edit=(int)($input['id']??0);$version=(int)($input['version']??0);
    $workflow=expense_workflow_ready();$reason=trim((string)($input['edit_reason']??''));
    if(mb_strlen($reason)>500)throw new RuntimeException('دلیل اصلاح حداکثر ۵۰۰ نویسه است.');
    if(!in_array($mode,['draft','submit'],true)||(($edit>0||$mode==='draft')&&!$workflow))throw new RuntimeException('گردش پیش‌نویس نیازمند مهاجرت ۰۲۹ است.');
    if(!$category||!$d||$d->format('Y-m-d')!==$date||$date>date('Y-m-d')||$title===''||mb_strlen($title)>180||mb_strlen($notes)>4000||!preg_match('/^[a-f0-9]{64}$/D',$key))throw new RuntimeException('اطلاعات سند معتبر نیست.');
    [$items,$subtotal]=expense_items_normalize((array)($input['items']??[]));
    [$total,$extra,$discount]=expense_totals($subtotal,$input['extra_amount']??'0',$input['discount_amount']??'0');
    if(!$workflow&&($extra||$discount))throw new RuntimeException('تخفیف و هزینه جانبی نیازمند مهاجرت ۰۲۹ است.');
    $payments=(array)($input['payments']??[]);if(($mode!=='draft'&&!$payments)||count($payments)>30)throw new RuntimeException('روش پرداخت را مشخص کنید.');
    $alloc=[];$sum=0;
    foreach($payments as $p){
        if(!is_array($p))throw new RuntimeException('پرداخت نامعتبر است.');
        $method=(string)($p['method']??'');$amount=invoice_payment_amount($p['amount']??'');
        if(!in_array($method,['cash','bank','personal'],true)||$amount>$total-$sum)throw new RuntimeException('جمع یا روش پرداخت نامعتبر است.');
        $source=filter_var($p['source']??null,FILTER_VALIDATE_INT);$tracking=trim(ascii_digits((string)($p['tracking']??'')));
        if(mb_strlen($tracking)>120||($method!=='personal'&&!$source)||($method==='bank'&&$tracking===''))throw new RuntimeException('منبع پرداخت معتبر نیست.');
        if($method==='bank')foreach($alloc as $previous)if($previous[0]==='bank'&&(int)$previous[2]===(int)$source&&$previous[3]===$tracking)throw new RuntimeException('مرجع پرداخت بانکی در همین سند تکراری است.');
        $alloc[]=[$method,$amount,$method==='personal'?null:$source,$tracking];$sum+=$amount;
    }
    if($mode!=='draft'&&$sum!==$total)throw new RuntimeException('جمع پرداخت‌ها باید برابر مبلغ هزینه باشد.');
    $hashPayload=[$branch,$category,$date,$title,$notes,$items,$alloc,$extra,$discount,$mode,$edit,$version];
    // Preserve the established create-request hash for safe retries across deployment.
    if($edit>0)array_push($hashPayload,$actor,$reason,(string)($input['correction_confirmed']??''));
    $hash=hash('sha256',json_encode($hashPayload,JSON_THROW_ON_ERROR));
    db()->beginTransaction();
    try{
        query('SELECT id FROM companies WHERE id=? FOR UPDATE',[$tenant])->fetch();
        $old=query('SELECT id,request_hash FROM expenses WHERE company_id=? AND created_by=? AND request_key=?',[$tenant,$actor,$key])->fetch();
        if($old){if(!hash_equals($old['request_hash'],$hash))throw new RuntimeException('شناسه درخواست تکراری است.');db()->commit();return (int)$old['id'];}
        if($workflow){
            $old=query('SELECT expense_id,request_hash FROM expense_mutation_requests WHERE company_id=? AND request_key=?',[$tenant,$key])->fetch();
            if($old){if(!hash_equals($old['request_hash'],$hash))throw new RuntimeException('درخواست تکراری مغایر است.');db()->commit();return (int)$old['expense_id'];}
        }
        accounting_assert_write_open($tenant,$date);
        $cat=query('SELECT classification,is_active FROM expense_categories WHERE id=? AND company_id=?',[$category,$tenant])->fetch();
        if(!$cat)throw new RuntimeException('دسته‌بندی معتبر نیست.');
        $approval=expense_approval_status(expense_policy($tenant),$total,$mode);
        $keepPayments=false;$postedCorrection=false;$paymentOwner=$actor;
        if($edit>0){
            $original=query('SELECT * FROM expenses WHERE company_id=? AND id=? FOR UPDATE',[$tenant,$edit])->fetch();
            if(!$original||!expense_can_edit($original)||(int)$original['version']!==$version)throw new RuntimeException('سند قابل ویرایش نیست یا نسخه آن تغییر کرده است.');
            branch_require($tenant,$actor,(int)$original['branch_id']);
            accounting_assert_write_open($tenant,$original['expense_date']);
            if(!$cat['is_active']&&(int)$original['category_id']!==$category)throw new RuntimeException('دسته‌بندی غیرفعال است.');
            if((int)$original['category_id']===$category)$cat['classification']=$original['classification'];
            if(mb_strlen($reason)<5)throw new RuntimeException('دلیل اصلاح سند حداقل ۵ نویسه باشد.');
            $id=$edit;$paymentOwner=(int)$original['created_by'];
            $oldPayments=query('SELECT * FROM expense_payments WHERE company_id=? AND expense_id=? ORDER BY id FOR UPDATE',[$tenant,$id])->fetchAll();
            $oldItems=query('SELECT * FROM expense_items WHERE company_id=? AND expense_id=? ORDER BY id FOR UPDATE',[$tenant,$id])->fetchAll();
            expense_revision_audit($tenant,$id,$version,'before',$original,$oldItems,$oldPayments);
            if($original['approval_status']==='approved'){
                if($mode!=='submit'||($input['correction_confirmed']??null)!=='1')throw new RuntimeException('اصلاح سند قطعی نیازمند تأیید صحت مستندات واقعی است.');
                $approval='approved';
                $keepPayments=$branch===(int)$original['branch_id']&&expense_allocation_key($alloc)===expense_allocation_key(expense_saved_allocations($oldPayments));
                foreach($oldPayments as $oldPayment)if($oldPayment['posted_at']===null)throw new RuntimeException('پرداخت سند قطعی ناسازگار است.');
                if(!$keepPayments&&$branch===(int)$original['branch_id']&&expense_extensions_ready()&&expense_returns_ready()){
                    // A corrected employee expense may change the liability, not the actual
                    // historical settlement. Preserve all original cash/bank rows and the
                    // personal allocation ID/date whenever only one personal amount changes.
                    $oldPersonal=array_values(array_filter($oldPayments,static fn($p)=>$p['method']==='personal'));
                    $newPersonal=array_values(array_filter($alloc,static fn($p)=>$p[0]==='personal'));
                    $oldOther=array_values(array_filter(expense_saved_allocations($oldPayments),static fn($p)=>$p[0]!=='personal'));
                    $newOther=array_values(array_filter($alloc,static fn($p)=>$p[0]!=='personal'));
                    if(count($oldPersonal)===1&&count($newPersonal)===1&&expense_allocation_key($oldOther)===expense_allocation_key($newOther)){
                        $p=$oldPersonal[0];$new=$newPersonal[0];
                        if(query('SELECT payment_id FROM expense_reversals WHERE company_id=? AND expense_id=? LIMIT 1',[$tenant,$id])->fetch())throw new RuntimeException('سند دارای ابطال پرداخت قابل اصلاح نیست.');
                        if(query('SELECT id FROM expense_returns WHERE company_id=? AND payment_id=? LIMIT 1',[$tenant,$p['id']])->fetch())throw new RuntimeException('پرداخت شخصی دارای برگشت قابل بازنویسی نیست.');
                        $previous=invoice_checked_total($p['amount']);$due=expense_employee_due($tenant,$id);
                        if($due>$previous)throw new RuntimeException('مانده تسویه نامعتبر است.');
                        $netSettled=$previous-$due;
                        if($new[1]<$netSettled)throw new RuntimeException('مبلغ اصلاح‌شده کمتر از تسویه واقعی خالص است؛ ابتدا اضافه‌پرداخت را با ثبت برگشت واقعی تعیین تکلیف کنید.');
                        accounting_assert_write_open($tenant,date('Y-m-d'));accounting_assert_write_open($tenant,substr($p['posted_at'],0,10));
                        query('UPDATE expense_payments SET amount=?,tracking=? WHERE company_id=? AND expense_id=? AND id=?',[$new[1],$new[3]?:null,$tenant,$id,$p['id']]);
                        $keepPayments=true;$postedCorrection=true;
                    }
                }
                if(!$keepPayments){
                    if(!expense_extensions_ready()||!expense_returns_ready())throw new RuntimeException('زیرساخت کنترل سوابق مالی آماده نیست.');
                    foreach(['expense_settlements','expense_returns','expense_reversals'] as $table)
                        if(query('SELECT expense_id FROM '.$table.' WHERE company_id=? AND expense_id=? LIMIT 1',[$tenant,$id])->fetch())throw new RuntimeException('اصلاح پرداخت سند دارای تسویه، برگشت یا ابطال فقط از مسیر اصلاح مالی مستند مجاز است.');
                    accounting_assert_write_open($tenant,date('Y-m-d'));
                    foreach($oldPayments as $oldPayment){
                        accounting_assert_write_open($tenant,substr($oldPayment['posted_at'],0,10));
                        if($oldPayment['method']==='cash'){
                            // Correct erroneous bookkeeping only in an open shift, never reopen a settled shift.
                            $offset=expense_cash_entry($tenant,(int)$original['branch_id'],(int)$oldPayment['cash_shift_id'],invoice_checked_total($oldPayment['amount']),'in','اصلاح ثبت صندوق هزینه '.$id);
                            audit('expense.revision.cash_offset',json_encode(['expense_id'=>$id,'version'=>$version,'payment_id'=>$oldPayment['id'],'adjustment_id'=>$offset],JSON_THROW_ON_ERROR),$tenant);
                        }
                    }
                    $postedCorrection=true; // Retain original owner's cash shifts for corrections.
                }
            }elseif(array_filter($oldPayments,static fn($p)=>$p['posted_at']!==null)){
                throw new RuntimeException('سند دارای پرداخت قطعی ناسازگار است.');
            }
            query('UPDATE expenses SET branch_id=?,category_id=?,expense_date=?,title=?,notes=?,classification=?,total_amount=?,approval_status=?,version=version+1'.($original['approval_status']==='approved'?'':',reviewed_by=NULL,reviewed_at=NULL,review_note=NULL').' WHERE company_id=? AND id=?',[$branch,$category,$date,$title,$notes,$cat['classification'],$total,$approval,$tenant,$id]);
            if($original['approval_status']==='approved'&&$postedCorrection){
                // A manager's explicit, audited confirmation is the re-approval of the correction.
                query('UPDATE expenses SET reviewed_by=?,reviewed_at=NOW(),review_note=? WHERE company_id=? AND id=?',[$actor,$reason,$tenant,$id]);
            }
            query('DELETE FROM expense_items WHERE company_id=? AND expense_id=?',[$tenant,$id]);
            if(!$keepPayments)query('DELETE FROM expense_payments WHERE company_id=? AND expense_id=?',[$tenant,$id]);
        }else{
            if(!$cat['is_active'])throw new RuntimeException('دسته‌بندی غیرفعال است.');
            query('INSERT INTO expenses(company_id,branch_id,category_id,created_by,expense_date,title,notes,classification,total_amount,request_key,request_hash,approval_status) VALUES(?,?,?,?,?,?,?,?,?,?,?,?)',[$tenant,$branch,$category,$actor,$date,$title,$notes,$cat['classification'],$total,$key,$hash,$approval]);
            $id=(int)db()->lastInsertId();
        }
        if($workflow)query('UPDATE expenses SET subtotal=?,extra_amount=?,discount_amount=? WHERE company_id=? AND id=?',[$subtotal,$extra,$discount,$tenant,$id]);
        foreach($items as $r)query('INSERT INTO expense_items(company_id,expense_id,title,description,quantity,unit,unit_price,line_total) VALUES(?,?,?,?,?,?,?,?)',array_merge([$tenant,$id],$r));
        if(!$keepPayments)foreach($alloc as [$method,$amount,$source,$tracking]){
            if($method==='cash'&&!query("SELECT s.id FROM cash_shifts s JOIN cash_registers r ON r.id=s.register_id AND r.company_id=s.company_id WHERE s.id=? AND s.company_id=? AND s.operator_id=? AND s.status='open' AND r.branch_id=? AND r.is_active=1 FOR UPDATE",[$source,$tenant,$paymentOwner,$branch])->fetch())throw new RuntimeException('صندوق فعال متعلق به شما و شعبه نیست.');
            if($method==='bank'&&!query('SELECT id FROM company_bank_accounts WHERE id=? AND company_id=? AND is_active=1 AND (branch_id IS NULL OR branch_id=?)',[$source,$tenant,$branch])->fetch())throw new RuntimeException('حساب مجاز نیست.');
            if($method==='bank'&&query("SELECT p.id FROM expense_payments p JOIN expenses e ON e.id=p.expense_id AND e.company_id=p.company_id WHERE p.company_id=? AND p.method='bank' AND p.account_id=? AND p.tracking=? AND p.expense_id<>? AND (p.posted_at IS NOT NULL OR e.approval_status='pending') LIMIT 1 FOR UPDATE",[$tenant,$source,$tracking,$id])->fetch())throw new RuntimeException('مرجع بانکی در سند دیگری ثبت شده است.');
            query('INSERT INTO expense_payments(company_id,expense_id,method,amount,account_id,cash_shift_id,tracking) VALUES(?,?,?,?,?,?,?)',[$tenant,$id,$method,$amount,$method==='bank'?$source:null,$method==='cash'?$source:null,$tracking?:null]);
        }
        if($approval==='approved'&&!$keepPayments)expense_post_payments($tenant,['id'=>$id,'branch_id'=>$branch,'created_by'=>$paymentOwner,'expense_date'=>$date],$actor);
        if($edit>0){
            expense_revision_audit($tenant,$id,$version+1,'after',query('SELECT * FROM expenses WHERE company_id=? AND id=?',[$tenant,$id])->fetch(),query('SELECT * FROM expense_items WHERE company_id=? AND expense_id=? ORDER BY id',[$tenant,$id])->fetchAll(),query('SELECT * FROM expense_payments WHERE company_id=? AND expense_id=? ORDER BY id',[$tenant,$id])->fetchAll());
        }
        if($workflow)query('INSERT INTO expense_mutation_requests(company_id,request_key,request_hash,expense_id) VALUES(?,?,?,?)',[$tenant,$key,$hash,$id]);
        expense_event($tenant,$id,$edit>0?($postedCorrection?'payment.corrected':'document.updated'):($mode==='draft'?'draft.saved':'submitted'),$reason);db()->commit();return $id;
    }catch(Throwable $ex){if(db()->inTransaction())db()->rollBack();throw $ex;}
}
function expense_post_payments(int $tenant,array $x,int $actor): void {
    if(!db()->inTransaction()||$tenant!==tenant_id()||$actor!==(int)user()['id'])throw new LogicException('Expense posting requires an authorized transaction');
    $id=(int)$x['id'];
            accounting_assert_write_open($tenant,$x['expense_date']);accounting_assert_write_open($tenant,date('Y-m-d'));
            $rows=query('SELECT * FROM expense_payments WHERE company_id=? AND expense_id=? ORDER BY id FOR UPDATE',[$tenant,$id])->fetchAll();
            foreach($rows as $p){
                if($p['posted_at']!==null)throw new RuntimeException('پرداخت قبلاً قطعی شده است.');
                $adjustment=null;
                if($p['method']==='cash'){
                    $s=query("SELECT s.* FROM cash_shifts s JOIN cash_registers r ON r.id=s.register_id AND r.company_id=s.company_id WHERE s.id=? AND s.company_id=? AND s.status='open' AND r.branch_id=? AND r.is_active=1 FOR UPDATE",[$p['cash_shift_id'],$tenant,$x['branch_id']])->fetch();
                    if(!$s||(int)$s['operator_id']!==(int)$x['created_by'])throw new RuntimeException('شیفت اولیه صندوق دیگر فعال نیست.');
                    if(invoice_checked_total($p['amount'])>cashbox_expected_cash($tenant,(int)$s['id']))throw new RuntimeException('موجودی نقدی کافی نیست.');
                    query("INSERT INTO cash_shift_adjustments(company_id,shift_id,direction,amount,reason,created_by) VALUES(?,?,'out',?,?,?)",[$tenant,$s['id'],$p['amount'],'سند هزینه '.$id,$actor]);$adjustment=(int)db()->lastInsertId();
                }elseif($p['method']==='bank'&&!query('SELECT id FROM company_bank_accounts WHERE company_id=? AND id=? AND is_active=1 AND (branch_id IS NULL OR branch_id=?) FOR UPDATE',[$tenant,$p['account_id'],$x['branch_id']])->fetch())throw new RuntimeException('حساب پرداخت دیگر مجاز نیست.');
                query('UPDATE expense_payments SET posted_at=NOW(),cash_adjustment_id=? WHERE company_id=? AND id=?',[$adjustment,$tenant,$p['id']]);
            }
}
function expense_review(int $id,string $decision,string $reason): void {
    require_login();require_permission('expenses.view');$tenant=tenant_id();$actor=(int)user()['id'];
    if(!in_array($decision,['approved','rejected'],true)||mb_strlen($reason)>500||($decision==='rejected'&&mb_strlen($reason)<5))throw new RuntimeException('تصمیم یا دلیل معتبر نیست.');
    db()->beginTransaction();
    try{
        query('SELECT id FROM companies WHERE id=? FOR UPDATE',[$tenant])->fetch();
        $x=query('SELECT * FROM expenses WHERE company_id=? AND id=? FOR UPDATE',[$tenant,$id])->fetch();
        if(!$x||$x['approval_status']!=='pending')throw new RuntimeException('سند در انتظار تأیید نیست.');
        branch_require($tenant,$actor,(int)$x['branch_id']);
        if(!expense_can_review($x))throw new RuntimeException('مجوز یا سقف تأیید این شعبه را ندارید.');
        if($decision==='approved')expense_post_payments($tenant,$x,$actor);
        query('UPDATE expenses SET approval_status=?,reviewed_by=?,reviewed_at=NOW(),review_note=?'.(expense_workflow_ready()?',version=version+1':'').' WHERE company_id=? AND id=?',[$decision,$actor,$reason,$tenant,$id]);
        expense_event($tenant,$id,$decision,$reason);db()->commit();
    }catch(Throwable $ex){if(db()->inTransaction())db()->rollBack();throw $ex;}
}
