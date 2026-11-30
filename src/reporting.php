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
    return array_fill_keys(['date_from','date_to','national_code','invoice_number','payment_type','user_id','branch_id','terminal_id','bank_id','cash_register_id'],'');
}

function report_filters(): array {
    $filters=[];
    foreach (['date_from','date_to','national_code','invoice_number','payment_type','user_id','branch_id','terminal_id','bank_id','cash_register_id'] as $key) {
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
    $rows=query('SELECT i.id,i.invoice_number,COALESCE(i.invoice_date, DATE(i.created_at)) AS invoice_date,i.created_at,i.payment_type,i.pos_ref,i.total_amount,c.national_code,CONCAT(c.first_name,\' \',c.last_name) customer,COALESCE(u.full_name,\'—\') operator_name '.$sql.' ORDER BY i.id DESC LIMIT '.(int)$limit,$params)->fetchAll();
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
    if ($filter['invoice_number']!=='') {$sql.=' AND i.invoice_number LIKE ?';$params[]='%'.$filter['invoice_number'].'%';}
    if ($filter['payment_type']!=='') {$sql.=' AND p.payment_method=?';$params[]=$filter['payment_type'];}
    if ($filter['user_id']!=='') {$sql.=' AND p.created_by=?';$params[]=(int)$filter['user_id'];}
    $summary=query('SELECT COUNT(p.id) transaction_count, COALESCE(SUM(CASE WHEN p.payment_method=\'cash\' THEN '.invoice_net_payment_sql('p').' ELSE 0 END),0) cash_paid,COALESCE(SUM(CASE WHEN p.payment_method=\'pos\' THEN '.invoice_net_payment_sql('p').' ELSE 0 END),0) pos_paid'.$sql,$params)->fetch();
    $net=invoice_net_payment_sql('p');
    $rows=query('SELECT p.id,p.payment_method,p.amount,'.$net.' net_amount,(p.amount-'.$net.') refunded_amount,p.tracking_number,p.reference_number,p.paid_at,p.terminal_id,i.invoice_number,i.id invoice_id,c.national_code,CONCAT(c.first_name,\' \',c.last_name) customer,COALESCE(u.full_name,\'—\') operator_name'.$sql.' ORDER BY p.paid_at DESC,p.id DESC LIMIT '.(int)$limit,$params)->fetchAll();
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
    $overpaid=query(
        'SELECT i.id,i.invoice_number,i.total_amount,COALESCE(SUM('.invoice_net_payment_sql('p').'),0) paid
         FROM invoices i JOIN invoice_payments p ON p.invoice_id=i.id AND p.company_id=i.company_id AND p.voided_at IS NULL
         WHERE i.company_id=? AND i.invoice_date>=? AND i.invoice_date<?'.$scope.$active.'
         GROUP BY i.id,i.invoice_number,i.total_amount HAVING paid>i.total_amount
         ORDER BY i.id DESC LIMIT '.(int)$limit,
        [$tenant,$dateFrom,$toExclusive]
    )->fetchAll();
    foreach ($overpaid as $row) {
        $issues[]=['kind'=>'دریافت مازاد','invoice'=>$row['invoice_number'],
            'detail'=>'دریافتی '.money_toman($row['paid']).' در برابر مبلغ فاکتور '.money_toman($row['total_amount'])];
    }
    $missingTracking=query(
        'SELECT i.invoice_number,p.id,p.amount FROM invoice_payments p
         JOIN invoices i ON i.id=p.invoice_id AND i.company_id=p.company_id
         WHERE p.company_id=? AND p.payment_method=\'pos\' AND p.voided_at IS NULL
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
    // Track retained funds after a valid cancellation as a liability, not
    // as proof of a missing mandatory refund. Refund posting is optional.
    if(database_table_exists('invoice_voids')){
        $refundCheck=invoice_void_refunds_ready()?' AND '.invoice_net_payment_sql('p').'>0':'';
        $legacy=query("SELECT i.invoice_number,p.id,p.amount FROM invoice_payments p JOIN invoices i ON i.id=p.invoice_id AND i.company_id=p.company_id JOIN invoice_voids v ON v.invoice_id=i.id AND v.company_id=i.company_id WHERE p.company_id=? AND p.voided_at IS NULL AND v.voided_at>=? AND v.voided_at<?".$paymentScope.$refundCheck." ORDER BY p.id DESC LIMIT ".(int)$limit,[$tenant,$dateFrom.' 00:00:00',$toExclusive.' 00:00:00'])->fetchAll();
        foreach($legacy as $row)$issues[]=['kind'=>'وجه مستردنشده فاکتور ابطالی','invoice'=>$row['invoice_number'],'detail'=>'بستانکاری قابل پیگیری؛ رسید '.fa_digits((string)$row['id']).' — '.money_toman($row['amount'])];
    }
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
    if(function_exists('branches_ready')&&branches_ready()){
        // Cashbox tables may not exist on installations awaiting migration 018.
        // Never reference absent tables: still audit missing POS terminals.
        $cashboxAvailable=function_exists('cashbox_ready')&&cashbox_ready();
        $cashboxJoins=$cashboxAvailable
            ? ' LEFT JOIN cash_shifts s ON s.id=p.cash_shift_id AND s.company_id=p.company_id LEFT JOIN cash_registers r ON r.id=s.register_id AND r.company_id=s.company_id'
            : '';
        $invalidCash=$cashboxAvailable
            ? "(p.payment_method='cash' AND (s.id IS NULL OR p.branch_id IS NULL OR r.branch_id IS NULL OR r.branch_id<>p.branch_id)) OR "
            : '';
        $bad=query("SELECT i.invoice_number,p.id,p.amount FROM invoice_payments p JOIN invoices i ON i.id=p.invoice_id AND i.company_id=p.company_id".$cashboxJoins." WHERE p.company_id=? AND p.voided_at IS NULL AND p.paid_at>=? AND p.paid_at<? AND (".$invalidCash."(p.payment_method='pos' AND p.terminal_id IS NULL))".$paymentScope.$active." ORDER BY p.id DESC LIMIT ".(int)$limit,[$tenant,$dateFrom.' 00:00:00',$toExclusive.' 00:00:00'])->fetchAll();
        foreach($bad as $row)$issues[]=['kind'=>'منبع دریافت ناقص یا مغایر','invoice'=>$row['invoice_number'],'detail'=>'رسید '.fa_digits((string)$row['id']).' — '.money_toman($row['amount'])];
    }
    $items=query('SELECT i.invoice_number,i.total_amount,COALESCE(SUM(it.price),0) item_total FROM invoices i LEFT JOIN invoice_items it ON it.company_id=i.company_id AND it.invoice_id=i.id WHERE i.company_id=? AND i.invoice_date>=? AND i.invoice_date<?'.$scope.$active.' GROUP BY i.id,i.invoice_number,i.total_amount HAVING item_total<>i.total_amount ORDER BY i.id DESC LIMIT '.(int)$limit,[$tenant,$dateFrom,$toExclusive])->fetchAll();
    foreach($items as $row)$issues[]=['kind'=>'عدم تطابق اقلام و جمع فاکتور','invoice'=>$row['invoice_number'],'detail'=>'اقلام '.money_toman($row['item_total']).' / فاکتور '.money_toman($row['total_amount'])];
    if(function_exists('bank_reconciliation_ready')&&bank_reconciliation_ready()){
        $bankIssues=query("SELECT i.invoice_number,p.id,p.amount,s.payment_id,COALESCE(m.matched,0) matched FROM invoice_payments p JOIN invoices i ON i.id=p.invoice_id AND i.company_id=p.company_id LEFT JOIN invoice_payment_bank_snapshot s ON s.company_id=p.company_id AND s.payment_id=p.id LEFT JOIN (SELECT company_id,event_id,SUM(amount) matched FROM bank_reconciliation_links WHERE event_type='invoice_pos' GROUP BY company_id,event_id) m ON m.company_id=p.company_id AND m.event_id=p.id WHERE p.company_id=? AND p.payment_method='pos' AND p.voided_at IS NULL AND p.paid_at>=? AND p.paid_at<? AND (s.payment_id IS NULL OR COALESCE(m.matched,0)<p.amount)".$paymentScope.$active." ORDER BY p.id DESC LIMIT ".(int)$limit,[$tenant,$dateFrom.' 00:00:00',$toExclusive.' 00:00:00'])->fetchAll();
        foreach($bankIssues as $row)$issues[]=['kind'=>$row['payment_id']===null?'مقصد بانکی نامستند':'تطبیق بانکی تکمیل نشده','invoice'=>$row['invoice_number'],'detail'=>'رسید '.fa_digits((string)$row['id']).' — مبلغ '.money_toman($row['amount']).' — تطبیق '.money_toman($row['matched'])];
    }
    return $issues;
}

function activity_report(int $tenant, array $filter, int $limit=200): array {
    $sql='FROM activity_logs l LEFT JOIN users u ON u.id=l.user_id AND (u.company_id=l.company_id OR u.role=\'superadmin\') WHERE l.company_id=?';
    $params=[$tenant];
    if (document_scope()==='own') { $sql.=' AND l.user_id=?'; $params[]=(int)user()['id']; }
    if ($filter['date_from']!=='') { $sql.=' AND l.created_at>=?'; $params[]=$filter['date_from'].' 00:00:00'; }
    if ($filter['date_to']!=='') { $sql.=' AND l.created_at<?'; $params[]=(new DateTimeImmutable($filter['date_to']))->modify('+1 day')->format('Y-m-d').' 00:00:00'; }
    if ($filter['user_id']!=='') { $sql.=' AND l.user_id=?'; $params[]=(int)$filter['user_id']; }
    return query('SELECT l.created_at,COALESCE(u.full_name,\'—\') full_name,l.action,l.details '.$sql.' ORDER BY l.id DESC LIMIT '.(int)$limit,$params)->fetchAll();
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

/** Native XLSX with styled RTL header; does not need Composer or a third-party package. */
function export_excel_xlsx(string $name, array $headers, array $rows, array $numericColumns=[]): never {
    if (!class_exists(ZipArchive::class)) throw new RuntimeException('برای خروجی XLSX باید افزونه ZIP در PHP هاست فعال باشد.');
    if (!$headers || count($headers)>26) throw new RuntimeException('ساختار ستون‌های گزارش نامعتبر است.');
    $tmp=tempnam(sys_get_temp_dir(),'sodoryar_xlsx_');
    if ($tmp===false) throw new RuntimeException('امکان ساخت فایل موقت گزارش وجود ندارد.');
    $zip=new ZipArchive();
    if ($zip->open($tmp,ZipArchive::OVERWRITE)!==true) { @unlink($tmp); throw new RuntimeException('ساخت فایل اکسل ناموفق بود.'); }
    $xml=static fn(mixed $value): string=>htmlspecialchars((string)($value??''),ENT_XML1|ENT_QUOTES,'UTF-8');
    $line=static function(array $cells,int $number,bool $header=false) use($xml,$numericColumns): string {
        $result='<row r="'.$number.'">';
        foreach(array_values($cells) as $index=>$value) {
            $cell=chr(65+$index).$number;
            // Excel stores only 15 significant integer digits; larger financial values must stay exact text.
            if (!$header && in_array($index,$numericColumns,true) && is_numeric($value) && !preg_match('/^-?[0-9]{16,}$/D',(string)$value)) {
                $result.='<c r="'.$cell.'" s="2" t="n"><v>'.$xml($value).'</v></c>';
            } else {
                $result.='<c r="'.$cell.'" s="'.($header?'1':'0').'" t="inlineStr"><is><t xml:space="preserve">'.$xml($value).'</t></is></c>';
            }
        }
        return $result.'</row>';
    };
    $sheet='<?xml version="1.0" encoding="UTF-8" standalone="yes"?><worksheet xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main"><sheetViews><sheetView rightToLeft="1" workbookViewId="0"><pane ySplit="1" topLeftCell="A2" activePane="bottomLeft" state="frozen"/></sheetView></sheetViews><sheetFormatPr defaultRowHeight="22"/><cols>';
    foreach($headers as $i=>$header) $sheet.='<col min="'.($i+1).'" max="'.($i+1).'" width="25" customWidth="1"/>';
    $sheet.='</cols><sheetData>'.$line($headers,1,true);
    foreach($rows as $i=>$row) $sheet.=$line(array_values($row),$i+2);
    $sheet.='</sheetData><autoFilter ref="A1:'.chr(64+count($headers)).(count($rows)+1).'"/></worksheet>';
    $zip->addFromString('[Content_Types].xml','<?xml version="1.0" encoding="UTF-8" standalone="yes"?><Types xmlns="http://schemas.openxmlformats.org/package/2006/content-types"><Default Extension="rels" ContentType="application/vnd.openxmlformats-package.relationships+xml"/><Default Extension="xml" ContentType="application/xml"/><Override PartName="/xl/workbook.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.sheet.main+xml"/><Override PartName="/xl/worksheets/sheet1.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.worksheet+xml"/><Override PartName="/xl/styles.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.styles+xml"/></Types>');
    $zip->addFromString('_rels/.rels','<?xml version="1.0" encoding="UTF-8" standalone="yes"?><Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships"><Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/officeDocument" Target="xl/workbook.xml"/></Relationships>');
    $zip->addFromString('xl/workbook.xml','<?xml version="1.0" encoding="UTF-8" standalone="yes"?><workbook xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main" xmlns:r="http://schemas.openxmlformats.org/officeDocument/2006/relationships"><sheets><sheet name="گزارش صدوریار" sheetId="1" r:id="rId1"/></sheets></workbook>');
    $zip->addFromString('xl/_rels/workbook.xml.rels','<?xml version="1.0" encoding="UTF-8" standalone="yes"?><Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships"><Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/worksheet" Target="worksheets/sheet1.xml"/><Relationship Id="rId2" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/styles" Target="styles.xml"/></Relationships>');
    $zip->addFromString('xl/styles.xml','<?xml version="1.0" encoding="UTF-8" standalone="yes"?><styleSheet xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main"><fonts count="2"><font><sz val="11"/><name val="Vazirmatn"/></font><font><b/><sz val="11"/><color rgb="FFFFFFFF"/><name val="Vazirmatn"/></font></fonts><fills count="3"><fill><patternFill patternType="none"/></fill><fill><patternFill patternType="gray125"/></fill><fill><patternFill patternType="solid"><fgColor rgb="FF125B6A"/><bgColor indexed="64"/></patternFill></fill></fills><borders count="1"><border><left/><right/><top/><bottom/><diagonal/></border></borders><cellStyleXfs count="1"><xf numFmtId="0" fontId="0" fillId="0" borderId="0"/></cellStyleXfs><cellXfs count="3"><xf numFmtId="0" fontId="0" fillId="0" borderId="0" xfId="0"/><xf numFmtId="0" fontId="1" fillId="2" borderId="0" xfId="0" applyFont="1" applyFill="1"/><xf numFmtId="3" fontId="0" fillId="0" borderId="0" xfId="0" applyNumberFormat="1"/></cellXfs></styleSheet>');
    $zip->addFromString('xl/worksheets/sheet1.xml',$sheet);
    if (!$zip->close()) { @unlink($tmp); throw new RuntimeException('ذخیره فایل اکسل ناموفق بود.'); }
    header('Content-Type: application/vnd.openxmlformats-officedocument.spreadsheetml.sheet');
    header('Content-Disposition: attachment; filename="'.$name.'.xlsx"');
    header('Content-Length: '.filesize($tmp));
    header('Cache-Control: private, no-store');
    readfile($tmp); @unlink($tmp); exit;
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
        render_branch_report_select((int)tenant_id(),$filter['branch_id']??'');
        render_payment_resource_filters((int)tenant_id(),$filter);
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
