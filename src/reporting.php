<?php
declare(strict_types=1);


/** Historical branches stay reportable after deactivation; membership never grants document ownership. */
function report_branch_choices(int $tenant): array {
    if (!function_exists('branches_ready') || !branches_ready()) return [];
    if (in_array(user()['role'],['company_admin','superadmin'],true))
        return query('SELECT id,name FROM branches WHERE company_id=? ORDER BY branch_number',[$tenant])->fetchAll();
    return query('SELECT b.id,b.name FROM branches b JOIN user_branch_assignments a ON a.branch_id=b.id AND a.company_id=b.company_id WHERE b.company_id=? AND a.user_id=? AND a.is_active=1 ORDER BY b.branch_number',[$tenant,(int)user()['id']])->fetchAll();
}
function report_branch_sql(int $tenant,string $column,mixed $requested=null): string {
    if (!function_exists('branches_ready') || !branches_ready()) {
        if ($requested!==null && $requested!=='') throw new RuntimeException('ساختار شعب آماده نیست.');
        return '';
    }
    if (!in_array($column,['i.branch_id','p.branch_id','invoices.branch_id','r.branch_id'],true)) throw new LogicException('Invalid branch report column');
    $choices=report_branch_choices($tenant);
    $ids=array_map(static fn($row)=>(int)$row['id'],$choices);
    if ($requested!==null && $requested!=='') {
        $id=filter_var($requested,FILTER_VALIDATE_INT,['options'=>['min_range'=>1]]);
        if (!$id || !in_array($id,$ids,true)) throw new RuntimeException('شعبه گزارش معتبر یا مجاز نیست.');
        return ' AND '.$column.'='.(int)$id;
    }
    if (in_array(user()['role'],['company_admin','superadmin'],true)) return '';
    return $ids?' AND '.$column.' IN ('.implode(',',$ids).')':' AND 1=0';
}
/**
 * Invoice listing only: preserve visibility of legacy unassigned invoices for
 * their original issuer, without granting access to another user's documents
 * or to a different tenant. Other financial reports keep their own scope.
 */
function invoice_listing_branch_sql(int $tenant,string $column='i.branch_id',mixed $requested=''): string {
    if (!in_array($column,['i.branch_id','invoices.branch_id'],true)) {
        throw new LogicException('Unsupported invoice branch scope');
    }
    $sql=report_branch_sql($tenant,$column,$requested);
    // Selecting a specific branch may never match old NULL branch documents.
    // An unrestricted manager already sees every invoice in their company.
    if ($requested!=='' && $requested!==null) return $sql;
    if ($sql==='' || $sql===' AND 1=0')return $sql;
    if (!str_starts_with($sql,' AND ')) throw new LogicException('Unexpected invoice branch scope');
    $alias=$column==='i.branch_id'?'i':'invoices';
    return ' AND (('.substr($sql,5).') OR ('.$column.' IS NULL AND '.$alias.'.user_id='.(int)user()['id'].'))';
}

function render_branch_report_select(int $tenant,mixed $selected=''): void {
    if (!function_exists('branches_ready') || !branches_ready()) return;
    echo '<label>شعبه<select name="branch_id"><option value="">تمام شعب مجاز</option>';
    foreach(report_branch_choices($tenant) as $branch) echo '<option value="'.(int)$branch['id'].'"'.((string)$selected===(string)$branch['id']?' selected':'').'>'.e($branch['name']).'</option>';
    echo '</select></label>';
}

/** Resource predicates use EXISTS so one receipt can never multiply report totals. */
function report_payment_resources(array $filter,string $alias='p'): array {
    if (!in_array($alias,['p','pm'],true)) throw new LogicException('Invalid receipt alias');
    $sql='';$params=[];
    foreach(['terminal_id','bank_id','cash_register_id'] as $key){
        $value=$filter[$key]??'';
        if($value==='')continue;
        $id=filter_var($value,FILTER_VALIDATE_INT,['options'=>['min_range'=>1]]);
        if(!$id)throw new RuntimeException('فیلتر دستگاه، بانک یا صندوق نامعتبر است.');
        if($key==='terminal_id')$sql.=' AND '.$alias.'.terminal_id=?';
        elseif($key==='bank_id'){
            if(!database_table_exists('pos_account_registry') || !database_table_exists('company_bank_accounts'))throw new RuntimeException('ساختار حساب بانکی آماده نیست.');
            if(function_exists('bank_reconciliation_ready')&&bank_reconciliation_ready())$sql.=' AND EXISTS (SELECT 1 FROM invoice_payment_bank_snapshot pr JOIN company_bank_accounts ba ON ba.id=pr.account_id AND ba.company_id=pr.company_id WHERE pr.company_id='.$alias.'.company_id AND pr.payment_id='.$alias.'.id AND ba.bank_id=?)';
            else $sql.=' AND EXISTS (SELECT 1 FROM pos_account_registry pr JOIN company_bank_accounts ba ON ba.id=pr.account_id AND ba.company_id=pr.company_id WHERE pr.company_id='.$alias.'.company_id AND pr.terminal_id='.$alias.'.terminal_id AND ba.bank_id=?)';
        }else{
            if(!function_exists('cashbox_ready') || !cashbox_ready())throw new RuntimeException('ساختار صندوق آماده نیست.');
            $sql.=' AND EXISTS (SELECT 1 FROM cash_shifts cs WHERE cs.company_id='.$alias.'.company_id AND cs.id='.$alias.'.cash_shift_id AND cs.register_id=?)';
        }
        $params[]=$id;
    }
    return [$sql,$params];
}
function render_payment_resource_filters(int $tenant,array $filter): void {
    $terminalScope='';
    if(function_exists('branches_ready') && branches_ready())$terminalScope=' AND EXISTS (SELECT 1 FROM pos_branch_assignments p WHERE p.company_id=t.company_id AND p.terminal_id=t.id'.report_branch_sql($tenant,'p.branch_id',$filter['branch_id']??'').')';
    $lists=['terminal_id'=>['کارتخوان',query('SELECT t.id,t.brand name FROM pos_settings t WHERE t.company_id=?'.$terminalScope.' ORDER BY t.brand,t.id',[$tenant])->fetchAll()]];
    if(database_table_exists('company_bank_accounts'))$lists['bank_id']=['بانک حساب فعلی کارتخوان',query('SELECT DISTINCT b.id,b.name FROM banks b JOIN company_bank_accounts a ON a.bank_id=b.id WHERE a.company_id=? ORDER BY b.name',[$tenant])->fetchAll()];
    if(function_exists('cashbox_ready') && cashbox_ready()){
        $branchScope=report_branch_sql($tenant,'r.branch_id',$filter['branch_id']??'');
        $lists['cash_register_id']=['صندوق نقدی',query('SELECT r.id,r.name FROM cash_registers r WHERE r.company_id=?'.$branchScope.' ORDER BY r.name',[$tenant])->fetchAll()];
    }
    foreach($lists as $key=>[$label,$rows]){
        echo '<label>'.e($label).'<select name="'.e($key).'"><option value="">همه</option>';
        foreach($rows as $row)echo '<option value="'.(int)$row['id'].'"'.((string)($filter[$key]??'')===(string)$row['id']?' selected':'').'>'.e($row['name']).'</option>';
        echo '</select></label>';
    }
}

function report_filters_default(): array {
    return array_fill_keys(['date_from','date_to','national_code','invoice_number','payment_type','driver_type','user_id','branch_id','terminal_id','bank_id','cash_register_id'],'');
}

function report_filters(): array {
    $filters=[];
    foreach (['date_from','date_to','national_code','invoice_number','payment_type','driver_type','user_id','branch_id','terminal_id','bank_id','cash_register_id'] as $key) {
        if(isset($_GET[$key])&&!is_string($_GET[$key]))throw new RuntimeException('ساختار فیلتر گزارش نامعتبر است.');
        $filters[$key]=ascii_digits(trim((string)($_GET[$key]??'')));
    }
    foreach (['date_from','date_to'] as $dateKey) {
        if ($filters[$dateKey]!=='') {
            $date=DateTimeImmutable::createFromFormat('!Y-m-d',$filters[$dateKey]);
            if (!preg_match('/^\d{4}-\d{2}-\d{2}$/',$filters[$dateKey]) || !$date || $date->format('Y-m-d')!==$filters[$dateKey]) throw new RuntimeException('فرمت بازه تاریخ نامعتبر است.');
        }
    }
    if ($filters['date_from']!=='' && $filters['date_to']!=='' && $filters['date_from']>$filters['date_to']) throw new RuntimeException('تاریخ شروع باید قبل از تاریخ پایان باشد.');
    if ($filters['national_code']!=='' && !preg_match('/^[0-9]{1,10}$/',$filters['national_code'])) throw new RuntimeException('کد ملی باید عددی باشد.');
    if (mb_strlen($filters['invoice_number'])>60) throw new RuntimeException('شماره فاکتور طولانی است.');
    if ($filters['payment_type']!=='' && !in_array($filters['payment_type'],['cash','pos'],true)) throw new RuntimeException('نوع پرداخت نامعتبر است.');
    if ($filters['driver_type']!=='' && !in_array($filters['driver_type'],['taxi','freight'],true)) throw new RuntimeException('نوع راننده نامعتبر است.');
    if ($filters['user_id']!=='' && (!ctype_digit($filters['user_id']) || (int)$filters['user_id']<1)) throw new RuntimeException('شناسه کاربر نامعتبر است.');
    report_branch_sql((int)tenant_id(),'i.branch_id',$filters['branch_id']);
    report_payment_resources($filters);
    return $filters;
}

function invoice_report(int $tenant, array $filter, int $limit=200): array {
    $sql='FROM invoices i LEFT JOIN customers c ON c.id=i.customer_id AND c.company_id=i.company_id LEFT JOIN users u ON u.id=i.user_id AND (u.company_id=i.company_id OR u.role=\'superadmin\') WHERE i.company_id=?';
    if (database_table_exists('invoice_voids')) $sql.=' AND NOT EXISTS (SELECT 1 FROM invoice_voids v WHERE v.invoice_id=i.id AND v.company_id=i.company_id)';
    $params=[$tenant];
    $sql.=($filter['branch_id']??'')!=='' ? report_branch_sql($tenant,'i.branch_id',$filter['branch_id']) : invoice_listing_branch_sql($tenant,'i.branch_id');
    if (document_scope()==='own') { $sql.=' AND i.user_id=?'; $params[]=(int)user()['id']; }
    if ($filter['date_from']!=='') { $sql.=' AND COALESCE(i.invoice_date, DATE(i.created_at))>=?'; $params[]=$filter['date_from']; }
    if ($filter['date_to']!=='') { $sql.=' AND COALESCE(i.invoice_date, DATE(i.created_at))<=?'; $params[]=$filter['date_to']; }
    if ($filter['national_code']!=='') { $sql.=' AND c.national_code LIKE ?'; $params[]=$filter['national_code'].'%'; }
    if (($filter['driver_type']??'')!=='') { $sql.=' AND i.driver_type=?'; $params[]=$filter['driver_type']; }
    if ($filter['invoice_number']!=='') { $sql.=' AND i.invoice_number LIKE ?'; $params[]='%'.$filter['invoice_number'].'%'; }
    $ledger=database_table_exists('invoice_payments');
    [$resourceSql,$resourceParams]=report_payment_resources($filter,'pm');
    if ($filter['payment_type']!=='' || $resourceSql!=='') {
        if($ledger){
            $sql.=' AND (EXISTS (SELECT 1 FROM invoice_payments pm WHERE pm.company_id=i.company_id AND pm.invoice_id=i.id AND pm.voided_at IS NULL'.$resourceSql;
            array_push($params,...$resourceParams);
            if($filter['payment_type']!==''){$sql.=' AND pm.payment_method=?';$params[]=$filter['payment_type'];}
            $sql.=')';
            if($resourceSql==='' && $filter['payment_type']!==''){
                // Historical invoice method is only a fallback when no active receipt exists.
                // A corrected cash-to-POS receipt must never inflate the cash document report.
                $sql.=' OR (i.payment_type=? AND NOT EXISTS (SELECT 1 FROM invoice_payments original_pm WHERE original_pm.company_id=i.company_id AND original_pm.invoice_id=i.id AND original_pm.voided_at IS NULL))';
                $params[]=$filter['payment_type'];
            }
            $sql.=')';
        }else{
            if($resourceSql!=='')throw new RuntimeException('دفتر دریافت‌ها آماده نیست.');
            $sql.=' AND i.payment_type=?';$params[]=$filter['payment_type'];
        }
    }
    if ($filter['user_id']!=='') { $sql.=' AND i.user_id=?'; $params[]=(int)$filter['user_id']; }
    $total=query('SELECT COUNT(*) qty,COALESCE(SUM(i.total_amount),0) total '.$sql,$params)->fetch();
    $rows=query('SELECT i.id,i.invoice_number,i.driver_type,COALESCE(i.invoice_date, DATE(i.created_at)) AS invoice_date,i.created_at,i.payment_type,i.pos_ref,i.total_amount,c.national_code,CONCAT(c.first_name,\' \',c.last_name) customer,COALESCE(u.full_name,\'—\') operator_name '.$sql.' ORDER BY i.id DESC LIMIT '.(int)$limit,$params)->fetchAll();
    if ($ledger) {
        // Apply the exact invoice filters, including tenant and document scope, before payment aggregation.
        $sourceSql='SELECT i.id,i.company_id '.$sql;
        $aggregateSql='SELECT COALESCE(SUM(CASE WHEN p.payment_method=\'cash\' THEN '.invoice_net_payment_sql('p').' ELSE 0 END),0) cash_paid,COALESCE(SUM(CASE WHEN p.payment_method=\'pos\' THEN '.invoice_net_payment_sql('p').' ELSE 0 END),0) pos_paid,COUNT(p.id) transaction_count FROM ('.$sourceSql.') matched JOIN invoice_payments p ON p.invoice_id=matched.id AND p.company_id=matched.company_id AND p.voided_at IS NULL';
        $aggregateParams=$params;
        [$paidResourceSql,$paidResourceParams]=report_payment_resources($filter);
        $aggregateSql.=$paidResourceSql;array_push($aggregateParams,...$paidResourceParams);
        if ($filter['payment_type']!=='') { $aggregateSql.=' AND p.payment_method=?'; $aggregateParams[]=$filter['payment_type']; }
        $aggregate=query($aggregateSql,$aggregateParams)->fetch();
        $total=array_merge($total,$aggregate);
        if($rows){
            $ids=array_map(static fn($row)=>(int)$row['id'],$rows);
            $marks=implode(',',array_fill(0,count($ids),'?'));
            $parts=query('SELECT invoice_id,COUNT(DISTINCT payment_method) method_count,MIN(payment_method) single_method
                FROM invoice_payments WHERE company_id=? AND voided_at IS NULL AND invoice_id IN ('.$marks.')
                GROUP BY invoice_id',array_merge([$tenant],$ids))->fetchAll();
            $methodByInvoice=[];
            foreach($parts as $part)$methodByInvoice[(int)$part['invoice_id']]=$part;
            foreach($rows as &$row){
                $methods=$methodByInvoice[(int)$row['id']]??null;
                if($methods!==null){
                    if((int)$methods['method_count']>1)$row['payment_type']='mixed';
                    else $row['payment_type']=$methods['single_method'];
                }
            }
            unset($row);
        }
    }
    return ['summary'=>$total,'rows'=>$rows];
}

/**
 * Cash/POS receipts are independent ledger events. Dates use actual paid_at,
 * not invoice issue date; no join ever multiplies invoice sales totals.
 */
function invoice_payment_report(int $tenant,array $filter,int $limit=200): array {
    if (!database_table_exists('invoice_payments')) return [
        'summary'=>['transaction_count'=>0,'cash_paid'=>0,'pos_paid'=>0],
        'rows'=>[]
    ];
    $sql=' FROM invoice_payments p JOIN invoices i ON i.id=p.invoice_id AND i.company_id=p.company_id LEFT JOIN customers c ON c.id=i.customer_id AND c.company_id=i.company_id LEFT JOIN users u ON u.id=p.created_by AND (u.company_id=i.company_id OR u.role=\'superadmin\') WHERE p.company_id=? AND p.voided_at IS NULL';
    $params=[$tenant];
    [$resourceSql,$resourceParams]=report_payment_resources($filter);
    $sql.=$resourceSql;array_push($params,...$resourceParams);
    $sql.=report_branch_sql($tenant,'p.branch_id',$filter['branch_id']??'');
    if (database_table_exists('invoice_voids')) $sql.=' AND NOT EXISTS (SELECT 1 FROM invoice_voids v WHERE v.invoice_id=i.id AND v.company_id=i.company_id)';
    if (document_scope()==='own') {$sql.=' AND p.created_by=?';$params[]=(int)user()['id'];}
    if ($filter['date_from']!=='') {$sql.=' AND p.paid_at>=?';$params[]=$filter['date_from'].' 00:00:00';}
    if ($filter['date_to']!=='') {$sql.=' AND p.paid_at<?';$params[]=(new DateTimeImmutable($filter['date_to']))->modify('+1 day')->format('Y-m-d').' 00:00:00';}
    if ($filter['national_code']!=='') {$sql.=' AND c.national_code LIKE ?';$params[]=$filter['national_code'].'%';}
    if (($filter['driver_type']??'')!=='') {$sql.=' AND i.driver_type=?';$params[]=$filter['driver_type'];}
    if ($filter['invoice_number']!=='') {$sql.=' AND i.invoice_number LIKE ?';$params[]='%'.$filter['invoice_number'].'%';}
    if ($filter['payment_type']!=='') {$sql.=' AND p.payment_method=?';$params[]=$filter['payment_type'];}
    if ($filter['user_id']!=='') {$sql.=' AND p.created_by=?';$params[]=(int)$filter['user_id'];}
    $summary=query('SELECT COUNT(p.id) transaction_count, COALESCE(SUM(CASE WHEN p.payment_method=\'cash\' THEN '.invoice_net_payment_sql('p').' ELSE 0 END),0) cash_paid,COALESCE(SUM(CASE WHEN p.payment_method=\'pos\' THEN '.invoice_net_payment_sql('p').' ELSE 0 END),0) pos_paid'.$sql,$params)->fetch();
    $net=invoice_net_payment_sql('p');
    $rows=query('SELECT p.id,p.payment_method,p.amount,'.$net.' net_amount,(p.amount-'.$net.') refunded_amount,p.tracking_number,p.reference_number,p.paid_at,p.terminal_id,i.invoice_number,i.driver_type,i.id invoice_id,c.national_code,CONCAT(c.first_name,\' \',c.last_name) customer,COALESCE(u.full_name,\'—\') operator_name'.$sql.' ORDER BY p.paid_at DESC,p.id DESC LIMIT '.(int)$limit,$params)->fetchAll();
    return ['summary'=>$summary,'rows'=>$rows];
}

/**
 * Tenant-scoped financial control exceptions.
 * Posted cash/POS receipts are final in the internal ledger; reconciliation is independent.
 */
function financial_control_exceptions(int $tenant,array $filter,int $limit=100): array {
    if (!invoice_payment_ledger_ready()) return [];
    $limit=max(1,min(200,$limit));
    $dateFrom=$filter['date_from']!==''?$filter['date_from']:(new DateTimeImmutable('today'))->modify('-30 days')->format('Y-m-d');
    $dateTo=$filter['date_to']!==''?$filter['date_to']:(new DateTimeImmutable('today'))->format('Y-m-d');
    $toExclusive=(new DateTimeImmutable($dateTo))->modify('+1 day')->format('Y-m-d');
    $scope=document_scope()==='own'?' AND i.user_id='.(int)user()['id']:'';
    $scope.=report_branch_sql($tenant,'i.branch_id',$filter['branch_id']??($_GET['branch_id']??''));
    $paymentScope=(document_scope()==='own'?' AND p.created_by='.(int)user()['id']:'').report_branch_sql($tenant,'p.branch_id',$filter['branch_id']??($_GET['branch_id']??''));
    $issues=[];
    $active=database_table_exists('invoice_voids')?' AND NOT EXISTS (SELECT 1 FROM invoice_voids v WHERE v.company_id=i.company_id AND v.invoice_id=i.id)':'';
    // A positive balance after reducing a fully/partially collected invoice
    // is customer credit, not a financial mismatch. It is already reflected
    // in the dashboard's credit_total and customer-credit refund workflow.
    // The audit still checks for actual mismatches in the underlying items,
    // cash movements and duplicate POS receipts.
    $missingTracking=query(
        'SELECT i.invoice_number,p.id,p.amount FROM invoice_payments p
         JOIN invoices i ON i.id=p.invoice_id AND i.company_id=p.company_id
         WHERE p.company_id=? AND p.payment_method=\'pos\' AND p.voided_at IS NULL
           AND p.legacy_invoice_id IS NULL
           AND (p.tracking_number IS NULL OR p.tracking_number=\'\')
           AND p.paid_at>=? AND p.paid_at<?'.$paymentScope.$active.'
         ORDER BY p.id DESC LIMIT '.(int)$limit,
        [$tenant,$dateFrom.' 00:00:00',$toExclusive.' 00:00:00']
    )->fetchAll();
    foreach ($missingTracking as $row) {
        $issues[]=['kind'=>'بدون شماره پیگیری کارتخوان','invoice'=>$row['invoice_number'],
            'detail'=>'شناسه دریافت: '.fa_digits((string)$row['id']).'، مبلغ: '.money_toman($row['amount'])];
    }
    // A tracking number is unique only within a known terminal and payment day.
    // Unknown terminals are data-quality findings, not proven duplicate payments.
    $valid=database_table_exists('invoice_voids')?
        ' AND NOT EXISTS (SELECT 1 FROM invoice_voids v WHERE v.company_id=i.company_id AND v.invoice_id=i.id)':'';
    $duplicates=query(
        "SELECT p.terminal_id,p.tracking_number,DATE(p.paid_at) payment_day,
                MIN(i.invoice_number) invoice_number,COUNT(*) receipt_count,
                GROUP_CONCAT(DISTINCT i.invoice_number ORDER BY i.invoice_number SEPARATOR ', ') invoice_numbers
         FROM invoice_payments p JOIN invoices i ON i.id=p.invoice_id AND i.company_id=p.company_id
         WHERE p.company_id=? AND p.payment_method='pos' AND p.voided_at IS NULL
           AND p.terminal_id IS NOT NULL AND p.tracking_number IS NOT NULL AND p.tracking_number<>''
           AND p.paid_at>=? AND p.paid_at<?".$paymentScope.$valid."
         GROUP BY p.terminal_id,p.tracking_number,DATE(p.paid_at) HAVING COUNT(*)>1
         ORDER BY payment_day DESC,p.terminal_id,p.tracking_number LIMIT ".(int)$limit,
        [$tenant,$dateFrom.' 00:00:00',$toExclusive.' 00:00:00']
    )->fetchAll();
    foreach ($duplicates as $row) {
        $issues[]=['kind'=>'شماره پیگیری تکراری','invoice'=>$row['invoice_number'],
            'detail'=>'کارتخوان '.fa_digits((string)$row['terminal_id']).'، پیگیری '.display_financial_reference($row['tracking_number'])
                .'، تاریخ '.jalali_datetime($row['payment_day']).'، تعداد '.fa_digits((string)$row['receipt_count'])
                .'، فاکتورها: '.display_financial_reference($row['invoice_numbers'])];
    }
    // Cancellation without refund is a customer liability, already counted
    // under dashboard credit_total. Optional refunds are not financial errors.
    // Verify the physical cash movement backing each recorded refund independently.
    // A voided sale may have a valid refund: it must not be excluded by $active.
    if(invoice_void_refunds_ready() && function_exists('cashbox_ready') && cashbox_ready()){
        $refundIssues=query("SELECT i.invoice_number,rf.id,rf.amount,rf.cash_shift_id,
               rf.cash_adjustment_id,a.id adjustment_id
            FROM invoice_void_refunds rf
            JOIN invoices i ON i.id=rf.invoice_id AND i.company_id=rf.company_id
            LEFT JOIN cash_shift_adjustments a ON a.id=rf.cash_adjustment_id
                AND a.company_id=rf.company_id AND a.shift_id=rf.cash_shift_id
                AND a.direction='out'
            WHERE rf.company_id=? AND rf.method='cash'
                AND rf.refunded_at>=? AND rf.refunded_at<?
                AND (rf.cash_shift_id IS NULL OR rf.cash_adjustment_id IS NULL
                     OR a.id IS NULL OR a.amount<>rf.amount)".$scope."
            ORDER BY rf.id DESC LIMIT ".(int)$limit,
            [$tenant,$dateFrom.' 00:00:00',$toExclusive.' 00:00:00'])->fetchAll();
        foreach($refundIssues as $row){
            $issues[]=['kind'=>'استرداد نقدی بدون خروج وجه معتبر',
                'invoice'=>$row['invoice_number'],
                'detail'=>'استرداد '.fa_digits((string)$row['id']).' — '.money_toman($row['amount'])
                    .'؛ ارتباط سند استرداد با گردش صندوق ناقص یا مغایر است.'];
        }
    }
    // Incomplete attribution is not proof of a monetary discrepancy:
    // historical cash receipts may have no shift and POS receipts may have
    // no terminal. Modern branch_payment_shift() prevents such omissions.
    // Alert only when a *recorded* cash shift demonstrably belongs to a
    // different branch than the receipt (a real contradictory attribution).
    if(function_exists('branches_ready')&&branches_ready()
       &&function_exists('cashbox_ready')&&cashbox_ready()){
        $bad=query("SELECT i.invoice_number,p.id,p.amount
            FROM invoice_payments p
            JOIN invoices i ON i.id=p.invoice_id AND i.company_id=p.company_id
            JOIN cash_shifts s ON s.id=p.cash_shift_id AND s.company_id=p.company_id
            JOIN cash_registers r ON r.id=s.register_id AND r.company_id=s.company_id
            WHERE p.company_id=? AND p.payment_method='cash' AND p.voided_at IS NULL
              AND p.branch_id IS NOT NULL AND r.branch_id IS NOT NULL
              AND r.branch_id<>p.branch_id
              AND p.paid_at>=? AND p.paid_at<?".$paymentScope.$active."
            ORDER BY p.id DESC LIMIT ".(int)$limit,
            [$tenant,$dateFrom.' 00:00:00',$toExclusive.' 00:00:00'])->fetchAll();
        foreach($bad as $row)$issues[]=[
            'kind'=>'تعارض شعبه دریافت نقدی با صندوق',
            'invoice'=>$row['invoice_number'],
            'detail'=>'رسید '.fa_digits((string)$row['id']).' — '.money_toman($row['amount'])
                .'؛ شعبه سند دریافت با شعبه صندوق ثبت‌شده متفاوت است.'
        ];
    }
    // Legacy invoices may legitimately have no invoice_items snapshot. Zero
    // rows are missing detail, not evidence that a recorded total is wrong.
    // Only compare amounts when at least one item was actually recorded.
    $items=query('SELECT i.invoice_number,i.total_amount,COALESCE(SUM(it.price),0) item_total FROM invoices i LEFT JOIN invoice_items it ON it.company_id=i.company_id AND it.invoice_id=i.id WHERE i.company_id=? AND i.invoice_date>=? AND i.invoice_date<?'.$scope.$active.' GROUP BY i.id,i.invoice_number,i.total_amount HAVING COUNT(it.id)>0 AND item_total<>i.total_amount ORDER BY i.id DESC LIMIT '.(int)$limit,[$tenant,$dateFrom,$toExclusive])->fetchAll();
    foreach($items as $row)$issues[]=['kind'=>'عدم تطابق اقلام و جمع فاکتور','invoice'=>$row['invoice_number'],'detail'=>'اقلام '.money_toman($row['item_total']).' / فاکتور '.money_toman($row['total_amount'])];
    // An unmatched POS transaction is pending reconciliation, not proof of
    // an accounting mismatch. Migration 034 intentionally has no historical
    // bank destination backfill. The bank reconciliation worklist handles it.
    // Never invent matches or change posted collections in an audit.
    return $issues;
}

function activity_action_label(string $action): string {
    static $labels=[
        'appointment.booth'=>'تعیین باجه کاربر شعبه','appointment.settings'=>'تغییر تنظیمات نمایشگر و پیجر شعبه','appointment.sms_route'=>'تعیین کد پیامکی خدمت شعبه','appointment.sms.confirm'=>'تأیید دستی پیامک و صدور نوبت','appointment.report.export'=>'دریافت خروجی اکسل نوبت‌ها','company.resources.branch_users.appointment_booth'=>'تعیین شماره باجه کاربر در شعبه',
        'login'=>'ورود به سامانه','auth.logout_all'=>'خروج از همه نشست‌ها','auth.reauth'=>'تأیید دوباره هویت','auth.reauth.failed'=>'تأیید هویت ناموفق',
        'company.create'=>'ایجاد شرکت','company.update'=>'ویرایش شرکت','company.activate'=>'فعال‌سازی شرکت','company.deactivate'=>'غیرفعال‌سازی شرکت','company.archive'=>'بایگانی شرکت','company.restore'=>'بازیابی شرکت','company.services.defaults'=>'افزودن خدمات پیش‌فرض شرکت',
        'user.create'=>'ایجاد کاربر','user.update'=>'ویرایش کاربر','user.activate'=>'فعال‌سازی کاربر','user.deactivate'=>'غیرفعال‌سازی کاربر','user.archive'=>'بایگانی کاربر','user.restore'=>'بازیابی کاربر','user.permissions.update'=>'تغییر دسترسی‌های کاربر','user.document_scope.update'=>'تغییر محدوده اسناد کاربر','user.role.assign'=>'تغییر نقش کاربر','user.photo.update'=>'تغییر تصویر کاربر','password.admin_reset'=>'بازنشانی رمز عبور توسط مدیر','password.change'=>'تغییر رمز عبور',
        'customer.create'=>'ثبت راننده در شرکت','customer.link_global'=>'افزودن تاکسیران از بانک مرکزی','global_driver.create'=>'ثبت تاکسیران در بانک مرکزی',
        'service.create'=>'ایجاد خدمت','service.update'=>'ویرایش خدمت','service.rate.change'=>'تغییر تعرفه خدمت','service.activation.change'=>'تغییر وضعیت خدمت','service.branch.copy'=>'کپی خدمات بین شعب',
        'invoice.create'=>'صدور فاکتور','invoice.create.extension'=>'صدور فاکتور از افزونه','invoice.payment.collect'=>'ثبت دریافت فاکتور','invoice.payment.update'=>'ویرایش دریافت فاکتور','invoice.payments.replace'=>'جایگزینی دریافت‌های فاکتور','invoice.date.update'=>'ویرایش تاریخ فاکتور','invoice.void'=>'ابطال فاکتور','invoice.revision'=>'ویرایش فاکتور','invoice.credit.approved'=>'تأیید بستانکاری فاکتور','invoice.refund.confirmed'=>'ثبت استرداد وجه','invoice.credit.refund'=>'استرداد بستانکاری','invoice.void.without_refund'=>'ابطال فاکتور بدون استرداد',
        'expense.policy.update'=>'تغییر سیاست هزینه‌ها','expense.approver.update'=>'تغییر تأییدکننده هزینه','finance.issue.review'=>'بازبینی مغایرت مالی','accounting.period.lock'=>'بستن دوره مالی',
        'cashbox.shift.start'=>'آغاز شیفت صندوق','cashbox.shift.close'=>'بستن شیفت صندوق','cashbox.shift.review'=>'بازبینی شیفت صندوق','cashbox.adjust'=>'اصلاح صندوق','cashbox.register.create'=>'ایجاد صندوق','bank.reconcile'=>'تطبیق گردش بانکی','bank.statement.record'=>'ثبت گردش بانکی','bank.receipt.destination'=>'تعیین حساب مقصد دریافت',
        'registry.import'=>'ورود اطلاعات بانک رانندگان','appointment.issue'=>'صدور نوبت','appointment.call'=>'فراخوان نوبت','appointment.start'=>'شروع خدمت نوبت','appointment.complete'=>'اتمام خدمت نوبت','appointment.no_show'=>'ثبت عدم حضور نوبت','appointment.cancel'=>'لغو نوبت','appointment.recall'=>'فراخوان دوباره نوبت','appointment.return'=>'بازگرداندن نوبت به صف',
        'settings.update'=>'به‌روزرسانی تنظیمات شرکت','template.edit'=>'ویرایش قالب چاپ','template.default'=>'انتخاب قالب پیش‌فرض','template.create'=>'ایجاد قالب چاپ','template.delete'=>'حذف قالب چاپ','pos.create'=>'ثبت دستگاه کارتخوان','pos.register.manual'=>'ثبت پایانه کارتخوان',
        'correspondence.template.save'=>'ذخیره قالب مکاتبه','correspondence.template.delete'=>'حذف قالب مکاتبه','correspondence.message.send'=>'ثبت ارسال مکاتبه','correspondence.registry.update'=>'تغییر تنظیمات مکاتبه','correspondence.organization.update'=>'تغییر اطلاعات سازمان مکاتبه','correspondence.archive.folder'=>'ایجاد پوشه مکاتبات',
    ];
    if(isset($labels[$action]))return $labels[$action];
    if(preg_match('/^(.+)\.(create|update|delete|archive|restore|activate|deactivate|send|use|status|default)$/D',$action,$m)){
        $areas=['sms'=>'پیامک','role'=>'نقش','bill'=>'قبض','expense'=>'هزینه','correspondence'=>'مکاتبه','company'=>'شرکت','user'=>'کاربر','invoice'=>'فاکتور','service'=>'خدمت'];
        $verbs=['create'=>'ایجاد','update'=>'ویرایش','delete'=>'حذف','archive'=>'بایگانی','restore'=>'بازیابی','activate'=>'فعال‌سازی','deactivate'=>'غیرفعال‌سازی','send'=>'ارسال','use'=>'استفاده','status'=>'تغییر وضعیت','default'=>'انتخاب پیش‌فرض'];
        return ($areas[$m[1]]??'مدیریت '.$m[1]).'؛ '.$verbs[$m[2]];
    }
    return 'عملیات ثبت‌شده در سامانه';
}

function activity_details_label(string $details): string {
    if($details==='')return '—';
    $keys=['id'=>'شناسه','user_id'=>'شناسه کاربر','company_id'=>'شناسه شرکت','branch_id'=>'شناسه شعبه','invoice_id'=>'شناسه فاکتور','payment_id'=>'شناسه دریافت','expense_id'=>'شناسه هزینه','service_id'=>'شناسه خدمت','job_id'=>'شناسه عملیات','record_id'=>'شناسه رکورد','amount'=>'مبلغ (تومان)','expected'=>'مبلغ مورد انتظار (تومان)','declared'=>'مبلغ اعلام‌شده (تومان)','difference'=>'اختلاف (تومان)','reason'=>'دلیل','note'=>'یادداشت','event'=>'رویداد','before'=>'مقدار قبلی','after'=>'مقدار جدید','source_branch_id'=>'شناسه شعبه مبدأ','target_branch_id'=>'شناسه شعبه مقصد','copied'=>'تعداد کپی‌شده','payment_type'=>'روش پرداخت','payment_method'=>'روش پرداخت','pos_ref'=>'شناسه پایانه','receipts'=>'دریافت‌ها','kind'=>'نوع','version'=>'نسخه','status'=>'وضعیت','actor'=>'عامل','branch'=>'شعبه'];
    $renderValue=static function(mixed $value)use(&$renderValue,$keys):string{
        if(is_array($value)){$parts=[];foreach($value as $key=>$nested){$label=$keys[(string)$key]??'جزئیات';$parts[]=$label.': '.$renderValue($nested);}return implode('، ',$parts);}
        if(is_bool($value))return $value?'بله':'خیر';
        if($value===null)return '—';
        $enums=['cash'=>'نقدی','pos'=>'کارتخوان','completed'=>'تکمیل‌شده','waiting'=>'در انتظار','called'=>'فراخوان‌شده','serving'=>'در حال خدمت','failed'=>'ناموفق','success'=>'موفق','approved'=>'تأییدشده','rejected'=>'ردشده'];
        if(is_string($value)&&isset($enums[$value]))return $enums[$value];
        if(is_scalar($value)&&preg_match('/\b(?:created|updated|deleted|sent|failed|success|invoice|expense|company|user|branch|payment|status|before|after)\b/i',(string)$value))return 'ثبت شد';
        return is_scalar($value)?(string)$value:'—';
    };
    $decoded=json_decode($details,true);
    if(is_array($decoded)){
        $parts=[];
        foreach($decoded as $key=>$value){$label=$keys[(string)$key]??'جزئیات';$parts[]=$label.': '.$renderValue($value);}
        return implode('؛ ',$parts);
    }
    $digits=static fn(string $value):string=>strtr($value,['0'=>'۰','1'=>'۱','2'=>'۲','3'=>'۳','4'=>'۴','5'=>'۵','6'=>'۶','7'=>'۷','8'=>'۸','9'=>'۹']);
    if(preg_match('/^job_id=([0-9]+)$/D',$details,$m))return 'شناسه عملیات: '.$digits($m[1]);
    if(preg_match('/^[0-9]+$/D',$details))return 'شناسه: '.$digits($details);
    if(preg_match('/^source=([a-z_]+)$/D',$details,$m))return 'منشأ: '.(['invoice'=>'فاکتور','extension'=>'افزونه','import'=>'ورود اطلاعات'][$m[1]]??'سامانه');
    if(preg_match('/[A-Za-z]{3}/',$details))return 'جزئیات ثبت‌شده';
    return $details;
}

function activity_report(int $tenant, array $filter, int $limit=200): array {
    $sql='FROM activity_logs l LEFT JOIN users u ON u.id=l.user_id AND (u.company_id=l.company_id OR u.role=\'superadmin\') WHERE l.company_id=?';
    $params=[$tenant];
    if (document_scope()==='own') { $sql.=' AND l.user_id=?'; $params[]=(int)user()['id']; }
    if ($filter['date_from']!=='') { $sql.=' AND l.created_at>=?'; $params[]=$filter['date_from'].' 00:00:00'; }
    if ($filter['date_to']!=='') { $sql.=' AND l.created_at<?'; $params[]=(new DateTimeImmutable($filter['date_to']))->modify('+1 day')->format('Y-m-d').' 00:00:00'; }
    if ($filter['user_id']!=='') { $sql.=' AND l.user_id=?'; $params[]=(int)$filter['user_id']; }
    $rows=query('SELECT l.created_at,COALESCE(u.full_name,\'—\') full_name,l.action,l.details '.$sql.' ORDER BY l.id DESC LIMIT '.(int)$limit,$params)->fetchAll();
    foreach($rows as &$row){$row['action_label']=activity_action_label((string)$row['action']);$row['details_label']=activity_details_label((string)($row['details']??''));}unset($row);
    return $rows;
}

function export_excel_xml(string $name, array $headers, array $rows): never {
    header('Content-Type: application/vnd.ms-excel; charset=UTF-8');
    header('Content-Disposition: attachment; filename="'.$name.'.xls"');
    header('X-Content-Type-Options: nosniff');
    header('Cache-Control: private, no-store');
    $escape=static fn(mixed $v): string=>htmlspecialchars((string)($v??''),ENT_XML1|ENT_QUOTES,'UTF-8');
    echo '<?xml version="1.0" encoding="UTF-8"?>';
    echo '<Workbook xmlns="urn:schemas-microsoft-com:office:spreadsheet" xmlns:ss="urn:schemas-microsoft-com:office:spreadsheet"><Styles><Style ss:ID="head"><Font ss:Bold="1" ss:Color="#FFFFFF"/><Interior ss:Color="#106C78" ss:Pattern="Solid"/></Style><Style ss:ID="body"><Font ss:Color="#183B46"/></Style></Styles><Worksheet ss:Name="Report"><Table>';
    echo '<Row>'; foreach($headers as $header) echo '<Cell ss:StyleID="head"><Data ss:Type="String">'.$escape($header).'</Data></Cell>'; echo '</Row>';
    foreach($rows as $row) { echo '<Row>'; foreach($row as $value) echo '<Cell ss:StyleID="body"><Data ss:Type="String">'.$escape($value).'</Data></Cell>'; echo '</Row>'; }
    echo '</Table></Worksheet></Workbook>'; exit;
}

/** Build a native XLSX workbook with bounded memory; row providers may be arrays or factories. */
function build_excel_xlsx_file(array $headers,mixed $rows,array $numericColumns=[],array $additionalSheets=[],string $firstSheetName='گزارش صدوریار',array $presentationRows=[],bool $totalRow=false): string {
    if(!class_exists(ZipArchive::class))throw new RuntimeException('برای خروجی XLSX باید افزونه ZIP در PHP هاست فعال باشد.');
    if(!$headers||count($headers)>26)throw new RuntimeException('ساختار ستون‌های گزارش نامعتبر است.');
    $tmp=tempnam(sys_get_temp_dir(),'sodoryar_xlsx_');
    if($tmp===false)throw new RuntimeException('امکان ساخت فایل موقت گزارش وجود ندارد.');
    $zip=new ZipArchive();$sheetFiles=[];$zipOpen=false;
    $xml=static function(mixed $value): string {
        $text=(string)($value??'');$text=preg_replace('/[^\x{9}\x{A}\x{D}\x{20}-\x{D7FF}\x{E000}-\x{FFFD}\x{10000}-\x{10FFFF}]/u','',$text)??'';
        return htmlspecialchars($text,ENT_XML1|ENT_QUOTES,'UTF-8');
    };
    $columnName=static fn(int $zeroBased): string=>chr(65+$zeroBased);
    $addXml=static function(ZipArchive $archive,string $path,string $contents): void {
        if(!$archive->addFromString($path,$contents))throw new RuntimeException('ذخیره بخش اکسل ناموفق بود.');
    };
    $buildSheet=static function(array $sheetHeaders,mixed $sheetRows,array $sheetNumeric,array $titles,bool $autoFilter,bool $hasTotalRow)use(&$sheetFiles,$xml,$columnName): string {
        $columnCount=count($sheetHeaders);
        if(!$sheetHeaders||$columnCount>26)throw new RuntimeException('ستون‌های برگه نامعتبر است.');
        $iterable=$sheetRows instanceof Closure?$sheetRows():$sheetRows;
        if(!is_iterable($iterable))throw new RuntimeException('ردیف‌های برگه نامعتبر است.');
        if(count($titles)>10)throw new RuntimeException('سربرگ برگه اکسل طولانی است.');
        foreach($titles as $title)if(!is_scalar($title))throw new RuntimeException('سربرگ برگه اکسل نامعتبر است.');
        $dataPath=tempnam(sys_get_temp_dir(),'sodoryar_rows_');$sheetPath=tempnam(sys_get_temp_dir(),'sodoryar_sheet_');
        if($dataPath===false||$sheetPath===false){if($dataPath!==false)@unlink($dataPath);if($sheetPath!==false)@unlink($sheetPath);throw new RuntimeException('امکان ساخت برگه موقت اکسل وجود ندارد.');}
        $sheetFiles[]=$dataPath;$sheetFiles[]=$sheetPath;
        $data=fopen($dataPath,'wb');
        if($data===false)throw new RuntimeException('نوشتن برگه موقت اکسل ناموفق بود.');
        $widths=array_fill(0,$columnCount,8.0);
        $measure=static function(mixed $value): float {
            $parts=preg_split('/\R/u',(string)($value??''))?:[(string)($value??'')];$width=0.0;
            foreach($parts as $part)$width=max($width,function_exists('mb_strwidth')?(float)mb_strwidth($part,'UTF-8'):(float)strlen($part));
            return $width;
        };
        $rowNo=1;
        foreach($titles as $index=>$title){
            $style=$index===0?3:4;$height=$index===0?'28':'22';
            $line='<row r="'.$rowNo.'" ht="'.$height.'" customHeight="1"><c r="A'.$rowNo.'" s="'.$style.'" t="inlineStr"><is><t xml:space="preserve">'.$xml($title).'</t></is></c></row>';
            if(fwrite($data,$line)===false){fclose($data);throw new RuntimeException('نوشتن سربرگ اکسل ناموفق بود.');}
            $rowNo++;
        }
        $headerRow=$rowNo;
        foreach(array_values($sheetHeaders) as $index=>$header)$widths[$index]=max($widths[$index],$measure($header));
        $header='<row r="'.$headerRow.'" ht="30" customHeight="1">';
        foreach(array_values($sheetHeaders) as $index=>$headerValue)$header.='<c r="'.$columnName($index).$headerRow.'" s="1" t="inlineStr"><is><t xml:space="preserve">'.$xml($headerValue).'</t></is></c>';
        $header.='</row>';
        if(fwrite($data,$header)===false){fclose($data);throw new RuntimeException('نوشتن سربرگ ستون‌های اکسل ناموفق بود.');}
        $rowNo=$headerRow+1;
        foreach($iterable as $row){
            if(!is_array($row)||count($row)>$columnCount){fclose($data);throw new RuntimeException('تعداد ستون‌های یکی از ردیف‌های اکسل معتبر نیست.');}
            if($rowNo>1048576){fclose($data);throw new RuntimeException('تعداد ردیف‌ها از سقف فنی برگه XLSX بیشتر است.');}
            $cells='<row r="'.$rowNo.'">';
            foreach(array_values($row) as $index=>$value){
                $text=(string)($value??'');$widths[$index]=max($widths[$index],$measure($text));$cell=$columnName($index).$rowNo;
                // Excel retains only 15 significant digits; longer financial integers stay exact text.
                if(in_array($index,$sheetNumeric,true)&&is_numeric($value)&&!preg_match('/^-?[0-9]{16,}$/D',$text))$cells.='<c r="'.$cell.'" s="2" t="n"><v>'.$xml($text).'</v></c>';
                else $cells.='<c r="'.$cell.'" s="0" t="inlineStr"><is><t xml:space="preserve">'.$xml($text).'</t></is></c>';
            }
            $cells.='</row>';
            if(fwrite($data,$cells)===false){fclose($data);throw new RuntimeException('نوشتن داده‌های اکسل ناموفق بود.');}
            $rowNo++;
        }
        if(!fclose($data))throw new RuntimeException('بستن فایل موقت اکسل ناموفق بود.');
        $stream=fopen($sheetPath,'wb');
        if($stream===false)throw new RuntimeException('ساخت ساختار برگه اکسل ناموفق بود.');
        $freeze=$headerRow;$nextRow=$headerRow+1;
        $prefix='<?xml version="1.0" encoding="UTF-8" standalone="yes"?><worksheet xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main"><sheetViews><sheetView rightToLeft="1" workbookViewId="0"><pane ySplit="'.$freeze.'" topLeftCell="A'.$nextRow.'" activePane="bottomLeft" state="frozen"/></sheetView></sheetViews><sheetFormatPr defaultRowHeight="22"/><cols>';
        foreach($widths as $index=>$width)$prefix.='<col min="'.($index+1).'" max="'.($index+1).'" width="'.number_format(min(62,max(10,$width+2)),1,'.','').'" customWidth="1"/>';
        $prefix.='</cols><sheetData>';
        if(fwrite($stream,$prefix)===false){fclose($stream);throw new RuntimeException('ساخت ساختار برگه اکسل ناموفق بود.');}
        $data=fopen($dataPath,'rb');
        if($data===false){fclose($stream);throw new RuntimeException('خواندن داده‌های موقت اکسل ناموفق بود.');}
        $copied=stream_copy_to_stream($data,$stream);fclose($data);
        if($copied===false){fclose($stream);throw new RuntimeException('انتقال داده‌های برگه اکسل ناموفق بود.');}
        $suffix='</sheetData>';
        if($autoFilter){$last=$rowNo-1;if($hasTotalRow&&$last>$headerRow)$last--;$last=max($headerRow,$last);$suffix.='<autoFilter ref="A'.$headerRow.':'.$columnName($columnCount-1).$last.'"/>' ;}
        if($titles){$suffix.='<mergeCells count="'.count($titles).'">';foreach(array_keys($titles) as $index)$suffix.='<mergeCell ref="A'.($index+1).':'.$columnName($columnCount-1).($index+1).'"/>';$suffix.='</mergeCells>';}
        $suffix.='</worksheet>';
        $written=fwrite($stream,$suffix);$closed=fclose($stream);
        if($written===false||!$closed)throw new RuntimeException('بستن برگه اکسل ناموفق بود.');
        return $sheetPath;
    };
    try{
        if($zip->open($tmp,ZipArchive::OVERWRITE)!==true)throw new RuntimeException('ساخت فایل اکسل ناموفق بود.');
        $zipOpen=true;
        $sheets=array_merge([['name'=>$firstSheetName,'headers'=>$headers,'rows'=>$rows,'numeric'=>$numericColumns,'presentation_rows'=>$presentationRows,'total_row'=>$totalRow]],$additionalSheets);
        if(count($sheets)>10)throw new RuntimeException('تعداد برگه‌های گزارش نامعتبر است.');
        $overrides='';$sheetTags='';$relationships='';
        foreach($sheets as $index=>$sheet){
            $id=$index+1;$sheetName=(string)($sheet['name']??'');
            if($sheetName===''||mb_strlen($sheetName)>31||preg_match('/[\\\\\/?*:\[\]]/u',$sheetName))throw new RuntimeException('نام برگه اکسل معتبر نیست.');
            $overrides.='<Override PartName="/xl/worksheets/sheet'.$id.'.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.worksheet+xml"/>';
            $sheetTags.='<sheet name="'.$xml($sheetName).'" sheetId="'.$id.'" r:id="rId'.$id.'"/>';
            $relationships.='<Relationship Id="rId'.$id.'" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/worksheet" Target="worksheets/sheet'.$id.'.xml"/>';
            $sheetFile=$buildSheet((array)($sheet['headers']??[]),$sheet['rows']??[],(array)($sheet['numeric']??[]),(array)($sheet['presentation_rows']??[]),(bool)($sheet['auto_filter']??true),(bool)($sheet['total_row']??false));
            if(!$zip->addFile($sheetFile,'xl/worksheets/sheet'.$id.'.xml'))throw new RuntimeException('ساخت برگه اکسل ناموفق بود.');
        }
        $styleId=count($sheets)+1;
        $addXml($zip,'[Content_Types].xml','<?xml version="1.0" encoding="UTF-8" standalone="yes"?><Types xmlns="http://schemas.openxmlformats.org/package/2006/content-types"><Default Extension="rels" ContentType="application/vnd.openxmlformats-package.relationships+xml"/><Default Extension="xml" ContentType="application/xml"/><Override PartName="/xl/workbook.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.sheet.main+xml"/>'.$overrides.'<Override PartName="/xl/styles.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.styles+xml"/></Types>');
        $addXml($zip,'_rels/.rels','<?xml version="1.0" encoding="UTF-8" standalone="yes"?><Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships"><Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/officeDocument" Target="xl/workbook.xml"/></Relationships>');
        $addXml($zip,'xl/workbook.xml','<?xml version="1.0" encoding="UTF-8" standalone="yes"?><workbook xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main" xmlns:r="http://schemas.openxmlformats.org/officeDocument/2006/relationships"><sheets>'.$sheetTags.'</sheets></workbook>');
        $addXml($zip,'xl/_rels/workbook.xml.rels','<?xml version="1.0" encoding="UTF-8" standalone="yes"?><Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships">'.$relationships.'<Relationship Id="rId'.$styleId.'" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/styles" Target="styles.xml"/></Relationships>');
        $addXml($zip,'xl/styles.xml','<?xml version="1.0" encoding="UTF-8" standalone="yes"?><styleSheet xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main"><fonts count="3"><font><sz val="11"/><name val="Vazirmatn"/></font><font><b/><sz val="11"/><color rgb="FFFFFFFF"/><name val="Vazirmatn"/></font><font><b/><sz val="15"/><color rgb="FF26234D"/><name val="Vazirmatn"/></font></fonts><fills count="4"><fill><patternFill patternType="none"/></fill><fill><patternFill patternType="gray125"/></fill><fill><patternFill patternType="solid"><fgColor rgb="FF125B6A"/><bgColor indexed="64"/></patternFill></fill><fill><patternFill patternType="solid"><fgColor rgb="FFF1EFF8"/><bgColor indexed="64"/></patternFill></fill></fills><borders count="2"><border><left/><right/><top/><bottom/><diagonal/></border><border><left/><right/><top/><bottom style="thin"><color rgb="FFDAE0E8"/></bottom><diagonal/></border></borders><cellStyleXfs count="1"><xf numFmtId="0" fontId="0" fillId="0" borderId="0"/></cellStyleXfs><cellXfs count="5"><xf numFmtId="0" fontId="0" fillId="0" borderId="1" xfId="0" applyAlignment="1"><alignment horizontal="right" vertical="center" wrapText="1"/></xf><xf numFmtId="0" fontId="1" fillId="2" borderId="1" xfId="0" applyFont="1" applyFill="1" applyAlignment="1"><alignment horizontal="right" vertical="center" wrapText="1"/></xf><xf numFmtId="3" fontId="0" fillId="0" borderId="1" xfId="0" applyNumberFormat="1" applyAlignment="1"><alignment horizontal="right" vertical="center" wrapText="1"/></xf><xf numFmtId="0" fontId="2" fillId="3" borderId="1" xfId="0" applyFont="1" applyFill="1" applyAlignment="1"><alignment horizontal="right" vertical="center" wrapText="1"/></xf><xf numFmtId="0" fontId="0" fillId="3" borderId="1" xfId="0" applyFill="1" applyAlignment="1"><alignment horizontal="right" vertical="center" wrapText="1"/></xf></cellXfs></styleSheet>');
        if(!$zip->close())throw new RuntimeException('ذخیره فایل اکسل ناموفق بود.');
        $zipOpen=false;
        return $tmp;
    }catch(Throwable $ex){
        if($zipOpen)$zip->close();
        @unlink($tmp);
        foreach($sheetFiles as $file)@unlink($file);
        throw $ex;
    }finally{
        foreach($sheetFiles as $file)@unlink($file);
    }
}

function send_excel_xlsx_file(string $tmp,string $name,string $downloadLabel=''): never {
    if(!is_file($tmp))throw new RuntimeException('فایل اکسل برای دریافت آماده نیست.');
    $safeName=preg_replace('/[^A-Za-z0-9._-]+/','-',basename($name))?:'sodoryar-report';
    header('Content-Type: application/vnd.openxmlformats-officedocument.spreadsheetml.sheet');
    header('Content-Disposition: attachment; filename="'.$safeName.'.xlsx"'.($downloadLabel!==''?"; filename*=UTF-8''".rawurlencode($downloadLabel.'.xlsx'):''));
    header('Content-Length: '.filesize($tmp));header('Cache-Control: private, no-store');header('X-Content-Type-Options: nosniff');
    readfile($tmp);@unlink($tmp);exit;
}

/** Native XLSX; text cells remain inline strings to prevent formula injection. */
function export_excel_xlsx(string $name,array $headers,mixed $rows,array $numericColumns=[],array $additionalSheets=[],string $downloadLabel='',string $firstSheetName='گزارش صدوریار',array $presentationRows=[],bool $totalRow=false): never {
    $tmp=build_excel_xlsx_file($headers,$rows,$numericColumns,$additionalSheets,$firstSheetName,$presentationRows,$totalRow);
    send_excel_xlsx_file($tmp,$name,$downloadLabel);
}

function render_report_filters(string $page, array $filter, bool $invoice=true): void {
    $scope=document_scope();
    $users=query('SELECT id,full_name FROM users WHERE company_id=? AND is_active=1'.($scope==='own'?' AND id=?':'').' ORDER BY full_name',$scope==='own'?[tenant_id(),user()['id']]:[tenant_id()])->fetchAll();
    echo '<form method="get" class="card report-filter" data-report-filter-form><input type="hidden" name="page" value="'.e($page).'"><div class="form-grid">';
    echo '<label>از تاریخ<span class="jalali-field"><input type="hidden" name="date_from" value="'.e($filter['date_from']).'" data-jalali-iso><button type="button" class="jalali-picker-button secondary" data-jalali-open>انتخاب تاریخ</button><button type="button" class="jalali-clear secondary" data-jalali-clear aria-label="پاک کردن تاریخ شروع">×</button></span></label><label>تا تاریخ<span class="jalali-field"><input type="hidden" name="date_to" value="'.e($filter['date_to']).'" data-jalali-iso><button type="button" class="jalali-picker-button secondary" data-jalali-open>انتخاب تاریخ</button><button type="button" class="jalali-clear secondary" data-jalali-clear aria-label="پاک کردن تاریخ پایان">×</button></span></label>';
    echo '<label>کاربر<select name="user_id"><option value="">همه کاربران</option>';
    foreach($users as $u) echo '<option value="'.e($u['id']).'"'.($filter['user_id']===(string)$u['id']?' selected':'').'>'.e($u['full_name']).'</option>';
    echo '</select></label>';
    if ($invoice) {
        if (can('users.manage') && (!function_exists('branches_ready') || !branches_ready())) {
            echo '<p class="alert wide" role="status">فیلتر شعبه تا اجرای مهاجرت دیتابیس ۰۲۴ فعال نمی‌شود؛ گزارش کل شرکت همچنان در دسترس است.</p>';
        }
        render_branch_report_select((int)tenant_id(),$filter['branch_id']??'');
        render_payment_resource_filters((int)tenant_id(),$filter);
        if (function_exists('freight_workflows_enabled') && freight_workflows_enabled((int)tenant_id())) {
            echo '<label>نوع راننده<select name="driver_type"><option value="">همه</option><option value="taxi"'.(($filter['driver_type']??'')==='taxi'?' selected':'').'>تاکسیرانی</option><option value="freight"'.(($filter['driver_type']??'')==='freight'?' selected':'').'>حمل‌ونقل بار</option></select></label>';
        }
        echo '<label>نوع پرداخت<select name="payment_type"><option value="">همه</option><option value="cash"'.($filter['payment_type']==='cash'?' selected':'').'>نقدی</option><option value="pos"'.($filter['payment_type']==='pos'?' selected':'').'>کارتخوان</option></select></label>';
        echo '<label>کد ملی راننده<input name="national_code" inputmode="numeric" maxlength="10" value="'.e($filter['national_code']).'"></label>';
        echo '<label>شماره فاکتور<input name="invoice_number" maxlength="60" value="'.e($filter['invoice_number']).'"></label>';
    }
    echo '</div><div class="filter-actions"><button>نمایش نتایج</button>';
    if (can($page === 'reports' ? 'reports.export' : 'activity.export')) {
        echo '<button type="submit" name="export" value="excel" class="secondary">خروجی اکسل</button>';
    }
    echo '<a class="button-link" href="?page='.e($page).'">پاک‌کردن فیلترها</a><span class="report-progress" data-report-progress role="status" aria-live="polite" hidden></span></div></form>';
}
