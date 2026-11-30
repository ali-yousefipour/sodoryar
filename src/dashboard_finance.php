<?php
declare(strict_types=1);

/** Current financial dashboard values use actual receipt timestamps, not invoice dates. */
function dashboard_financial_snapshot(int $tenant): array {
    require_permission('reports.view');
    $day=new DateTimeImmutable('today',new DateTimeZone('Asia/Tehran'));
    $today=$day->format('Y-m-d');
    $tomorrow=$day->modify('+1 day')->format('Y-m-d');
    [$jy,$jm]=gregorian_to_jalali((int)$day->format('Y'),(int)$day->format('n'),(int)$day->format('j'));
    $monthStart=jalali_to_gregorian_date(sprintf('%04d/%02d/01',$jy,$jm));
    $empty=[
        'receipts_today'=>0,'cash_today'=>0,'pos_today'=>0,
        'receipts_month'=>0,'cash_month'=>0,'pos_month'=>0,
        'due_total'=>0,'credit_total'=>0,'unsettled_count'=>0,
        'open_cashboxes'=>0,'pending_cashboxes'=>0,'unreviewed_issues'=>0,
        'ledger_ready'=>invoice_payment_ledger_ready()
    ];
    if(!invoice_payment_ledger_ready())return $empty;
    $scope=document_scope()==='own'?' AND i.user_id='.(int)user()['id']:'';
    $scope.=invoice_listing_branch_sql($tenant,'i.branch_id',$_GET['branch_id']??'');
    $receiptScope=(document_scope()==='own'?' AND p.created_by='.(int)user()['id']:'').report_branch_sql($tenant,'p.branch_id',$_GET['branch_id']??'');
    $activeInvoice=database_table_exists('invoice_voids')?
       ' AND NOT EXISTS (SELECT 1 FROM invoice_voids v WHERE v.invoice_id=i.id AND v.company_id=i.company_id)':'';
    // Monthly window uses the Solar Hijri calendar; collections belong to the
    // actual receipt day, not the invoice's issuance day. Net amounts account
    // for real refunds without inventing receipts for pre-ledger documents.
    $receipt=query('SELECT
        COALESCE(SUM(CASE WHEN p.payment_method=\'cash\' AND p.paid_at>=? THEN '.invoice_net_payment_sql('p').' ELSE 0 END),0) cash_today,
        COALESCE(SUM(CASE WHEN p.payment_method=\'pos\' AND p.paid_at>=? THEN '.invoice_net_payment_sql('p').' ELSE 0 END),0) pos_today,
        COALESCE(SUM(CASE WHEN p.payment_method=\'cash\' THEN '.invoice_net_payment_sql('p').' ELSE 0 END),0) cash_month,
        COALESCE(SUM(CASE WHEN p.payment_method=\'pos\' THEN '.invoice_net_payment_sql('p').' ELSE 0 END),0) pos_month
        FROM invoice_payments p JOIN invoices i ON i.id=p.invoice_id AND i.company_id=p.company_id
        WHERE p.company_id=? AND p.voided_at IS NULL
        AND p.paid_at>=? AND p.paid_at<?'.$receiptScope,
        [$today.' 00:00:00',$today.' 00:00:00',$tenant,$monthStart.' 00:00:00',$tomorrow.' 00:00:00'])->fetch();
    $due=query('SELECT
        COALESCE(SUM(GREATEST(i.total_amount-COALESCE(pay.paid,0),0)),0) total_due,
         COALESCE(SUM(GREATEST(COALESCE(pay.paid,0)-i.total_amount,0)),0) total_credit,
        COALESCE(SUM(CASE WHEN COALESCE(pay.paid,0)<i.total_amount THEN 1 ELSE 0 END),0) unsettled
        FROM invoices i LEFT JOIN
        (SELECT company_id,invoice_id,SUM('.invoice_net_payment_sql().') paid FROM invoice_payments
         WHERE company_id=? AND voided_at IS NULL GROUP BY company_id,invoice_id) pay
        ON pay.company_id=i.company_id AND pay.invoice_id=i.id
        WHERE i.company_id=?'.$scope.$activeInvoice,[$tenant,$tenant])->fetch();
    // Both methods are final receipts on successful posting; no bank approval state.
    foreach (['cash_today','pos_today','cash_month','pos_month'] as $key) {
        $empty[$key]=invoice_checked_total($receipt[$key]);
    }
    $empty['receipts_today']=invoice_checked_sum($empty['cash_today'],$empty['pos_today']);
    $empty['receipts_month']=invoice_checked_sum($empty['cash_month'],$empty['pos_month']);
    $empty['due_total']=invoice_checked_total($due['total_due']);
    $empty['credit_total']=invoice_checked_total($due['total_credit']);
    // Invoices that were voided without an actual refund still leave money
    // owed to the customer. Their net unrefunded receipts are customer credit.
    if(database_table_exists('invoice_voids')){
        $voidCredit=query('SELECT COALESCE(SUM('.invoice_net_payment_sql('p').'),0)
            FROM invoice_payments p JOIN invoices i ON i.id=p.invoice_id AND i.company_id=p.company_id
            JOIN invoice_voids v ON v.company_id=i.company_id AND v.invoice_id=i.id
            WHERE i.company_id=? AND p.voided_at IS NULL'.$scope,
            [$tenant])->fetchColumn();
        $empty['credit_total']=invoice_checked_sum($empty['credit_total'],invoice_checked_total($voidCredit));
    }
    $empty['unsettled_count']=(int)$due['unsettled'];
    if(function_exists('cashbox_ready')&&cashbox_ready()){
        $operatorScope=document_scope()==='own'||!can('cashbox.manage')?
            ' AND s.operator_id='.(int)user()['id']:'';
        $cashbox=query("SELECT
            COALESCE(SUM(s.status='open'),0) open_boxes,
            COALESCE(SUM(s.status='pending'),0) pending_boxes
            FROM cash_shifts s JOIN cash_registers r ON r.id=s.register_id AND r.company_id=s.company_id WHERE s.company_id=?".$operatorScope.report_branch_sql($tenant,'r.branch_id',$_GET['branch_id']??''),[$tenant])->fetch();
        $empty['open_cashboxes']=(int)$cashbox['open_boxes'];
        $empty['pending_cashboxes']=(int)$cashbox['pending_boxes'];
    }
    $issues=financial_control_exceptions($tenant,[
        'date_from'=>(new DateTimeImmutable('today'))->modify('-30 days')->format('Y-m-d'),
        'date_to'=>$today
    ],100);
    if(function_exists('financial_issue_latest_reviews')){
        $reviews=financial_issue_latest_reviews($tenant,$issues);
        foreach($issues as $issue){
            $key=financial_issue_fingerprint($tenant,$issue);
            if(!isset($reviews[$key]))$empty['unreviewed_issues']++;
        }
    }else{$empty['unreviewed_issues']=count($issues);}
    return $empty;
}

/** Detail rows use the same tenant, document scope, dates and active-record filters as dashboard totals. */
function dashboard_detail(int $tenant,string $key,string $today,string $monthStart): array {
    require_permission('reports.view');
    $scope=document_scope()==='own'?' AND i.user_id='.(int)user()['id']:'';
    $scope.=invoice_listing_branch_sql($tenant,'i.branch_id',$_GET['branch_id']??'');
    $receiptScope=(document_scope()==='own'?' AND p.created_by='.(int)user()['id']:'').report_branch_sql($tenant,'p.branch_id',$_GET['branch_id']??'');
    $valid=database_table_exists('invoice_voids')?' AND NOT EXISTS (SELECT 1 FROM invoice_voids v WHERE v.company_id=i.company_id AND v.invoice_id=i.id)':'';
    $invoiceDate='COALESCE(i.invoice_date,DATE(i.created_at))';
    $customer=" LEFT JOIN customers c ON c.id=i.customer_id AND c.company_id=i.company_id ";
    $person="COALESCE(CONCAT(c.first_name,' ',c.last_name),'—')";
    $next=(new DateTimeImmutable($today))->modify('+1 day')->format('Y-m-d');
    $headers=[];$rows=[];
    if(in_array($key,['today_count','month_count','today_total','month_total','invoices','revenue'],true)){
        $headers=['شماره فاکتور','تاریخ صدور','تاکسیران','مبلغ (تومان)'];
        $sql="SELECT i.invoice_number,$invoiceDate invoice_day,$person customer,i.total_amount FROM invoices i".$customer."WHERE i.company_id=?".$scope.$valid;
        $params=[$tenant];
        if(str_starts_with($key,'today_')){$sql.=" AND $invoiceDate=?";$params[]=$today;}
        elseif(str_starts_with($key,'month_')){$sql.=" AND $invoiceDate BETWEEN ? AND ?";$params[]=$monthStart;$params[]=$today;}
        foreach(query($sql.' ORDER BY i.id DESC',$params)->fetchAll() as $r)$rows[]=[display_financial_reference($r['invoice_number']),jalali_datetime($r['invoice_day']),$r['customer'],money($r['total_amount'])];
    }elseif(in_array($key,['receipts_today','cash_today','pos_today','receipts_month','cash_month','pos_month'],true)){
        if(!invoice_payment_ledger_ready())return [[],[]];
        $headers=['شماره فاکتور','زمان وصول','تاکسیران','روش','شماره پیگیری','دریافت خالص (تومان)'];
        $net=invoice_net_payment_sql('p');
        $sql="SELECT i.invoice_number,p.paid_at,$person customer,p.payment_method,p.tracking_number,$net AS amount FROM invoice_payments p JOIN invoices i ON i.id=p.invoice_id AND i.company_id=p.company_id".$customer."WHERE p.company_id=? AND p.voided_at IS NULL AND p.paid_at>=? AND p.paid_at<?".$receiptScope.$valid;
        $isMonth=str_ends_with($key,'_month');
        $params=[$tenant,($isMonth?$monthStart:$today).' 00:00:00',$next.' 00:00:00'];
        if(!str_starts_with($key,'receipts_')){$sql.=' AND p.payment_method=?';$params[]=str_starts_with($key,'cash_')?'cash':'pos';}
        foreach(query($sql.' ORDER BY p.paid_at DESC,p.id DESC',$params)->fetchAll() as $r)$rows[]=[display_financial_reference($r['invoice_number']),jalali_datetime($r['paid_at'],true),$r['customer'],$r['payment_method']==='cash'?'نقدی':'کارتخوان',display_financial_reference($r['tracking_number']??''),money($r['amount'])];
    }elseif(in_array($key,['due_total','credit_total','unsettled_count'],true)){
        if(!invoice_payment_ledger_ready())return [[],[]];
        $headers=['شماره فاکتور','تاکسیران','مبلغ فاکتور','دریافتی',$key==='credit_total'?'بستانکاری (تومان)':'مانده (تومان)'];
        $sql="SELECT i.invoice_number,$person customer,i.total_amount,COALESCE(pay.paid,0) paid FROM invoices i".$customer." LEFT JOIN (SELECT company_id,invoice_id,SUM(".invoice_net_payment_sql().") paid FROM invoice_payments WHERE company_id=? AND voided_at IS NULL GROUP BY company_id,invoice_id) pay ON pay.company_id=i.company_id AND pay.invoice_id=i.id WHERE i.company_id=? AND COALESCE(pay.paid,0)".($key==='credit_total'?'>':'<')."i.total_amount".$scope.$valid;
        foreach(query($sql.' ORDER BY i.id DESC',[$tenant,$tenant])->fetchAll() as $r)$rows[]=[display_financial_reference($r['invoice_number']),$r['customer'],money($r['total_amount']),money($r['paid']),money(abs(invoice_checked_total($r['total_amount'])-invoice_checked_total($r['paid'])))];
    }elseif(in_array($key,['open_cashboxes','pending_cashboxes'],true)){
        if(!cashbox_ready())return [[],[]];
        $headers=['شناسه صندوق','اپراتور','زمان شروع','موجودی اولیه (تومان)'];
        $operatorScope=document_scope()==='own'||!can('cashbox.manage')?' AND s.operator_id='.(int)user()['id']:'';
        foreach(query("SELECT s.id,s.operator_id,s.started_at,s.opening_cash,COALESCE(u.full_name,'—') operator_name FROM cash_shifts s JOIN cash_registers r ON r.id=s.register_id AND r.company_id=s.company_id LEFT JOIN users u ON u.id=s.operator_id AND (u.company_id=s.company_id OR u.role='superadmin') WHERE s.company_id=? AND s.status=?".$operatorScope.report_branch_sql($tenant,'r.branch_id',$_GET['branch_id']??'').' ORDER BY s.id DESC',[$tenant,$key==='open_cashboxes'?'open':'pending'])->fetchAll() as $r)$rows[]=[fa_digits((string)$r['id']),$r['operator_name'],jalali_datetime($r['started_at'],true),money($r['opening_cash'])];
    }elseif($key==='unreviewed_issues'){
        $headers=['نوع مغایرت','شماره فاکتور','جزئیات'];
        $issues=financial_control_exceptions($tenant,['date_from'=>(new DateTimeImmutable($today))->modify('-30 days')->format('Y-m-d'),'date_to'=>$today],100);
        $reviews=financial_issue_latest_reviews($tenant,$issues);
        foreach($issues as $r)if(!isset($reviews[financial_issue_fingerprint($tenant,$r)]))$rows[]=[$r['kind'],display_financial_reference($r['invoice']),$r['detail']];
    }elseif($key==='customers'){
        $headers=['نام','نام خانوادگی','کد ملی'];
        foreach(query('SELECT first_name,last_name,national_code FROM customers WHERE company_id=? ORDER BY id DESC',[$tenant])->fetchAll() as $r)$rows[]=[$r['first_name'],$r['last_name'],fa_digits($r['national_code'])];
    }elseif($key==='services'){
        $headers=['عنوان خدمت'];
        foreach(query('SELECT * FROM services WHERE company_id=? AND is_active=1 ORDER BY id DESC',[$tenant])->fetchAll() as $r)$rows[]=[$r['title']??$r['name']??fa_digits((string)$r['id'])];
    }
    return [$headers,$rows];
}
function render_dashboard_stat(string $key,string $title,mixed $value,string $note=''): void {
    echo '<article class="stat dashboard-stat-card" role="button" tabindex="0" data-dashboard-detail="'.e($key).'" aria-haspopup="dialog"><span>'.e($title).'</span><b>'.money($value).'</b>';
    if($note!=='')echo '<small>'.e($note).'</small>';
    echo '</article>';
}
