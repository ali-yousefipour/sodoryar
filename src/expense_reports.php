<?php
declare(strict_types=1);
function expense_dashboard(int $tenant,string $monthStart,string $today): void {
    if(!expense_manager()||!expenses_ready())return;
    try{
        foreach(['expense_branch','expense_from','expense_to'] as $key)if(isset($_GET[$key])&&!is_string($_GET[$key]))throw new RuntimeException('ساختار فیلتر داشبورد نامعتبر است.');
        $input=['report'=>'daily','branch'=>(string)((int)($_GET['expense_branch']??0)?:''),'from'=>(string)($_GET['expense_from']??jalali_datetime($monthStart,true)),'to'=>(string)($_GET['expense_to']??jalali_datetime($today,true))];
        $filter=expense_center_filters($input);$branches=branch_choices($tenant,(int)user()['id']);
        if($filter['branch']!=='')branch_require($tenant,(int)user()['id'],$filter['branch']);
        [$where,$args]=expense_center_where($tenant,$filter);
        $summary=query("SELECT COUNT(*) documents,COUNT(DISTINCT branch_id) branches,
          COALESCE(SUM(approval_status='pending'),0) pending,COALESCE(SUM(approval_status='rejected'),0) rejected,COALESCE(SUM(approval_status='void'),0) voided,
          COALESCE(SUM(CASE WHEN approval_status='approved' AND classification='expense' THEN total_amount ELSE 0 END),0) cost FROM expenses e WHERE ".$where,$args)->fetch();
        $cost=expense_report_add(0,$summary['cost']);
        [$scope,$scopeArgs]=expense_scope($tenant);if($filter['branch']!==''){$scope.=' AND e.branch_id=?';$scopeArgs[]=$filter['branch'];}
        $calendar=query("SELECT COALESCE(SUM(CASE WHEN expense_date=? THEN total_amount ELSE 0 END),0) today,
          COALESCE(SUM(CASE WHEN expense_date BETWEEN ? AND ? THEN total_amount ELSE 0 END),0) month FROM expenses e WHERE ".$scope." AND approval_status='approved' AND classification='expense'",array_merge([$today,$monthStart,$today],$scopeArgs))->fetch();
        $length=(new DateTimeImmutable($filter['from_iso']))->diff(new DateTimeImmutable($filter['to_iso']))->days+1;
        $previousTo=(new DateTimeImmutable($filter['from_iso']))->modify('-1 day');$previousFrom=$previousTo->modify('-'.($length-1).' days');
        $previous=query("SELECT COALESCE(SUM(total_amount),0) FROM expenses e WHERE ".$scope." AND approval_status='approved' AND classification='expense' AND expense_date BETWEEN ? AND ?",array_merge($scopeArgs,[$previousFrom->format('Y-m-d'),$previousTo->format('Y-m-d')]))->fetchColumn();
        $previous=expense_report_add(0,$previous);$difference=expense_report_add($cost,-$previous);
        $payments=[];
        foreach(['cash','bank','personal'] as $method){
            [$paymentWhere,$paymentArgs]=expense_center_where($tenant,$filter,'DATE(p.posted_at)');
            $payments[$method]=query("SELECT COALESCE(SUM(p.amount),0) FROM expense_payments p JOIN expenses e ON e.id=p.expense_id AND e.company_id=p.company_id WHERE ".$paymentWhere." AND p.posted_at IS NOT NULL AND e.approval_status='approved' AND p.method=?",array_merge($paymentArgs,[$method]))->fetchColumn();
        }
        $debtRows=expense_center_rows($tenant,array_replace($filter,['report'=>'liabilities']));$debt=expense_center_totals($debtRows,['amount'=>'بدهی'])['amount'];
        $invoiceWhere='i.company_id=? AND COALESCE(i.invoice_date,DATE(i.created_at)) BETWEEN ? AND ?';$invoiceArgs=[$tenant,$filter['from_iso'],$filter['to_iso']];
        if($filter['branch']!==''){$invoiceWhere.=' AND i.branch_id=?';$invoiceArgs[]=$filter['branch'];}
        if(database_table_exists('invoice_voids'))$invoiceWhere.=' AND NOT EXISTS(SELECT 1 FROM invoice_voids v WHERE v.company_id=i.company_id AND v.invoice_id=i.id)';
        $sales=expense_report_add(0,query('SELECT COALESCE(SUM(i.total_amount),0) FROM invoices i WHERE '.$invoiceWhere,$invoiceArgs)->fetchColumn());
        $link=static function(string $type,array $extra=[])use($filter):string{return '?'.http_build_query(array_merge(['page'=>'expense_reports','report'=>$type,'branch'=>$filter['branch'],'from'=>$filter['from'],'to'=>$filter['to']],$extra));};
        $cards=[
            ['هزینه‌های امروز',money_toman($calendar['today']),$link('daily',['from'=>jalali_datetime($today,true),'to'=>jalali_datetime($today,true)]),'هزینه جاری تأییدشده'],
            ['هزینه‌های ماه جاری',money_toman($calendar['month']),$link('monthly',['from'=>jalali_datetime($monthStart,true),'to'=>jalali_datetime($today,true)]),'بر مبنای ماه'],
            ['هزینه‌های دوره انتخاب‌شده',money_toman($cost),$link('daily'),'هزینه جاری تأییدشده'],
            ['هزینه‌های شعب',money_toman($cost),$link('branches'),fa_digits($summary['branches']).' شعبه دارای سند در بازه'],
            ['پرداخت نقدی اسناد',money_toman($payments['cash']),$link('cash',['status'=>'approved']),'بر مبنای تاریخ قطعی‌شدن پرداخت'],
            ['پرداخت بانکی اسناد',money_toman($payments['bank']),$link('bank',['status'=>'approved']),'گردش مستند؛ نه مانده بانکی'],
            ['پرداخت شخصی کارکنان',money_toman($payments['personal']),$link('personal',['status'=>'approved']),'پرداخت شخصی، خروج وجه شرکت نیست'],
            ['بدهی تسویه‌نشده کارکنان',money_toman($debt),$link('liabilities'),'بدهی اسناد همین بازه پس از برگشت تسویه'],
            ['تعداد اسناد هزینه',money($summary['documents']),'?'.http_build_query(['page'=>'expenses','branch'=>$filter['branch'],'from'=>$filter['from'],'to'=>$filter['to']]),'تمام وضعیت‌ها در بازه'],
            ['در انتظار تأیید',money($summary['pending']),$link('pending'),'فاقد اثر مالی قطعی'],
            ['هزینه‌های ردشده',money($summary['rejected']),$link('rejected'),'با حفظ دلیل و سابقه'],
            ['هزینه‌های ابطال‌شده',money($summary['voided']),$link('void'),'ابطال، دریافت وجه نیست'],
            ['هزینه دوره قبل',money_toman($previous),$link('daily',['from'=>jalali_datetime($previousFrom->format('Y-m-d'),true),'to'=>jalali_datetime($previousTo->format('Y-m-d'),true)]),'تغییر دوره جاری: '.money_toman($difference)],
            ['خالص عملکرد پس از هزینه',money_toman(expense_report_add($sales,-$cost)),$link('performance'),'فروش معتبر منهای هزینه جاری؛ نه سود خالص'],
        ];
    }catch(Throwable $ex){echo '<div class="alert error">'.e(public_operation_error($ex)).'</div>';return;}
    ?>
    <section class="card"><div class="heading"><h2>هزینه‌ها و گردش مالی شعب</h2><a href="?page=expense_reports">مرکز گزارش هزینه‌ها</a></div>
    <form method="get" class="form-grid"><input type="hidden" name="page" value="dashboard"><label>شعبه<select name="expense_branch"><option value="0">تمام شعب مجاز</option><?php foreach($branches as $b):?><option value="<?=e($b['id'])?>" <?=$filter['branch']===(string)$b['id']?'selected':''?>><?=e($b['name'])?></option><?php endforeach;?></select></label><label>از تاریخ<input name="expense_from" inputmode="numeric" data-jalali-text value="<?=e(fa_digits((string)$filter['from']))?>" required></label><label>تا تاریخ<input name="expense_to" inputmode="numeric" data-jalali-text value="<?=e(fa_digits((string)$filter['to']))?>" required></label><button>اعمال بازه هزینه‌ها</button></form>
    <div class="stats"><?php foreach($cards as [$title,$value,$url,$description]):?><article class="stat"><a href="<?=e($url)?>"><span><?=e($title)?></span><strong><?=e($value)?></strong></a><small><?=e($description)?></small></article><?php endforeach;?></div></section>
    <?php
}
function expense_settlement_labels(): array {
    return ['none'=>'فاقد تسویه شخصی','unpaid'=>'تسویه‌نشده','partial'=>'تسویه جزئی','settled'=>'تسویه کامل'];
}
/** One batched financial projection for the list, detail, print and workbook.
 * Only approved documents affect cost and outstanding employee balances.
 * Historic payments and returns remain visible separately even after cancellation.
 */
function expense_document_facts(int $tenant,array $rows): array {
    if($tenant!==tenant_id())throw new RuntimeException('شرکت مجاز نیست.');
    $facts=[];$ids=[];
    foreach($rows as $x){
        if((int)$x['company_id']!==$tenant)throw new RuntimeException('سند شرکت نامعتبر است.');
        $id=(int)$x['id'];$ids[]=$id;$facts[$id]=['cash'=>0,'bank'=>0,'personal'=>0,'paid'=>0,'settled_gross'=>0,'settlement_return'=>0,'returns'=>0,'due'=>0,'settled'=>0,'methods'=>'','settlement'=>'none','cost'=>0];
    }
    $extensions=expense_extensions_ready();$returns=expense_returns_ready();
    foreach(array_chunk($ids,500) as $chunk){
        $in=implode(',',array_fill(0,count($chunk),'?'));$params=array_merge([$tenant],$chunk);
        foreach(query("SELECT expense_id,method,COALESCE(SUM(CASE WHEN posted_at IS NOT NULL THEN amount ELSE 0 END),0) amount FROM expense_payments WHERE company_id=? AND expense_id IN ($in) GROUP BY expense_id,method",$params)->fetchAll() as $p){
            $id=(int)$p['expense_id'];$m=$p['method'];$facts[$id][$m]=expense_report_add(0,$p['amount']);
            $facts[$id]['methods'].=($facts[$id]['methods']!==''?'، ':'').expense_method($m);
        }
        if($extensions)foreach(query("SELECT expense_id,SUM(amount) amount FROM expense_settlements WHERE company_id=? AND expense_id IN ($in) GROUP BY expense_id",$params)->fetchAll() as $p)$facts[(int)$p['expense_id']]['settled_gross']=expense_report_add(0,$p['amount']);
        if($returns)foreach(query("SELECT expense_id,SUM(amount) amount,SUM(CASE WHEN settlement_id IS NOT NULL THEN amount ELSE 0 END) settled FROM expense_returns WHERE company_id=? AND expense_id IN ($in) GROUP BY expense_id",$params)->fetchAll() as $p){
            $id=(int)$p['expense_id'];$facts[$id]['returns']=expense_report_add(0,$p['amount']);$facts[$id]['settlement_return']=expense_report_add(0,$p['settled']);
        }
    }
    foreach($rows as $x){
        $f=&$facts[$x['id']];$f['paid']=expense_report_add(expense_report_add($f['cash'],$f['bank']),$f['personal']);
        $f['settled']=expense_report_add($f['settled_gross'],-$f['settlement_return']);
        if($x['approval_status']==='approved'){
            $f['cost']=$x['classification']==='expense'?expense_report_add(0,$x['total_amount']):0;
            $f['due']=expense_report_add($f['personal'],-$f['settled']);
            if($f['due']<0||$f['settled']<0)throw new RuntimeException('مغایرت تسویه سند هزینه؛ بررسی مالی لازم است.');
            if($f['personal']>0)$f['settlement']=$f['due']===0?'settled':($f['settled']>0?'partial':'unpaid');
        }
        if($f['methods']==='')$f['methods']='—';unset($f);
    }
    return $facts;
}
function expense_list_summary(array $rows,array $facts): array {
    $totals=array_fill_keys(['count','registered','approved','pending','void','cost','cash','bank','personal','settled_gross','settled','due','returns'],0);$groups=['branch'=>[],'category'=>[]];
    foreach($rows as $x){
        $f=$facts[$x['id']];$totals['count']++;
        $totals['registered']=expense_report_add($totals['registered'],$x['total_amount']);
        if(in_array($x['approval_status'],['approved','pending','void'],true))$totals[$x['approval_status']]=expense_report_add($totals[$x['approval_status']],$x['total_amount']);
        foreach(['cost','due','settled_gross','settled','returns'] as $key)$totals[$key]=expense_report_add($totals[$key],$f[$key]);
        if($x['approval_status']==='approved')foreach(['cash','bank','personal'] as $key)$totals[$key]=expense_report_add($totals[$key],$f[$key]);
        foreach(['branch'=>['branch_id','branch_name'],'category'=>['category_id','category_name']] as $key=>[$id,$label]){
            $group=(string)$x[$id];if(!isset($groups[$key][$group]))$groups[$key][$group]=['name'=>$x[$label],'cost'=>0];
            $groups[$key][$group]['cost']=expense_report_add($groups[$key][$group]['cost'],$f['cost']);
        }
    }
    return [$totals,$groups];
}
function expense_summary_labels(): array {
    return ['count'=>'تعداد اسناد','registered'=>'کل ثبت‌ها (شامل ابطال، صرفاً اطلاع)','approved'=>'اسناد تأییدشده','pending'=>'در انتظار تأیید','void'=>'اسناد ابطال‌شده (اطلاع)','cost'=>'هزینه جاری معتبر','cash'=>'پرداخت نقدی اسناد معتبر','bank'=>'پرداخت بانکی اسناد معتبر','personal'=>'پرداخت شخصی اسناد معتبر','settled_gross'=>'مجموع تسویه واقعی','settled'=>'تسویه خالص پس از برگشت','due'=>'مانده بدهی کارکنان','returns'=>'برگشت واقعی وجه'];
}
function expense_list_context(int $tenant,array $filter): array {
    $context=expense_center_context($tenant,$filter);$context['title']='گزارش هزینه‌های شرکت';
    $parts=[];
    foreach(['q'=>'جستجو','category_id'=>'دسته‌بندی','user_id'=>'ثبت‌کننده','method'=>'روش پرداخت','status'=>'وضعیت','settlement'=>'تسویه'] as $key=>$label){
        $value=$filter[$key];if($value==='')continue;
        $value=match($key){
            'method'=>expense_method($value),'status'=>expense_status($value),'settlement'=>expense_settlement_labels()[$value],
            'category_id'=>(string)query('SELECT name FROM expense_categories WHERE company_id=? AND id=?',[$tenant,$value])->fetchColumn(),
            'user_id'=>(string)query('SELECT full_name FROM users WHERE company_id=? AND id=?',[$tenant,$value])->fetchColumn(),
            default=>$value,
        };$parts[]=$label.': '.($value!==''?$value:'—');
    }
    $context['filters']=$parts?implode(' | ',$parts):'همه';$context['generated']=jalali_datetime(date('Y-m-d H:i:s'));
    return $context;
}

/** Keyset pages keep a large workbook export bounded and stable within its read transaction. */
function expense_export_batch(int $tenant,array $filter,?array $cursor=null,int $limit=500): array {
    $limit=max(1,min(1000,$limit));[$where,$args]=expense_list_where($tenant,$filter);
    if($cursor!==null){$where.=' AND (e.expense_date<? OR (e.expense_date=? AND e.id<?))';array_push($args,$cursor['date'],$cursor['date'],$cursor['id']);}
    return query('SELECT e.*,b.name branch_name,c.name category_name,u.full_name FROM expenses e JOIN branches b ON b.id=e.branch_id AND b.company_id=e.company_id JOIN expense_categories c ON c.id=e.category_id AND c.company_id=e.company_id JOIN users u ON u.id=e.created_by AND u.company_id=e.company_id WHERE '.$where.' ORDER BY e.expense_date DESC,e.id DESC LIMIT '.$limit,$args)->fetchAll();
}
function expense_export_summary(int $tenant,array $filter): array {
    [$totals,$groups]=expense_list_summary([],[]);$cursor=null;
    while($batch=expense_export_batch($tenant,$filter,$cursor)){
        $facts=expense_document_facts($tenant,$batch);[$nextTotals,$nextGroups]=expense_list_summary($batch,$facts);
        foreach($totals as $key=>$value)$totals[$key]=expense_report_add($value,$nextTotals[$key]);
        foreach($nextGroups as $type=>$entries)foreach($entries as $id=>$entry){
            if(!isset($groups[$type][$id]))$groups[$type][$id]=['name'=>$entry['name'],'cost'=>0];
            $groups[$type][$id]['cost']=expense_report_add($groups[$type][$id]['cost'],$entry['cost']);
        }
        $last=$batch[array_key_last($batch)];$cursor=['date'=>$last['expense_date'],'id'=>(string)$last['id']];
    }
    return [$totals,$groups];
}
function expense_export_list_rows(int $tenant,array $filter,array $context,array $totals): \Generator {
    $cursor=null;$number=0;
    while($batch=expense_export_batch($tenant,$filter,$cursor)){
        $facts=expense_document_facts($tenant,$batch);
        foreach($batch as $x){$number++;$f=$facts[$x['id']];yield [$number,(string)$x['id'],jalali_datetime($x['expense_date'],true),jalali_datetime($x['created_at']),$context['company'],$x['branch_name'],$x['title'],$x['category_name'],$x['full_name'],$x['subtotal']??$x['total_amount'],$x['extra_amount']??0,$x['discount_amount']??0,$x['total_amount'],$f['methods'],$f['settled'],$f['due'],$f['returns'],expense_status($x['approval_status']),expense_settlement_labels()[$f['settlement']],$x['notes']??''];}
        $last=$batch[array_key_last($batch)];$cursor=['date'=>$last['expense_date'],'id'=>(string)$last['id']];
    }
    if($number===0)yield ['هیچ سندی مطابق فیلترها یافت نشد.'];
    $last=array_fill(0,20,'');$last[0]='جمع کل ثبت‌ها';$last[12]=$totals['registered'];$last[14]=$totals['settled'];$last[15]=$totals['due'];$last[16]=$totals['returns'];yield $last;
}
function expense_export_item_rows(int $tenant,array $filter,int $itemCount): \Generator {
    if($itemCount===0){yield ['قلمی مطابق فیلترها یافت نشد.'];return;}
    [$where,$args]=expense_list_where($tenant,$filter);$lastId='0';
    while(true){
        $batch=query('SELECT it.id,it.expense_id,e.title expense_title,it.title,it.description,it.quantity,it.unit,it.unit_price,it.line_total FROM expense_items it JOIN expenses e ON e.id=it.expense_id AND e.company_id=it.company_id WHERE '.$where.' AND it.id>? ORDER BY it.id LIMIT 2000',array_merge($args,[$lastId]))->fetchAll();
        if(!$batch)break;
        foreach($batch as $item)yield [(string)$item['expense_id'],$item['expense_title'],$item['title'],$item['description']??'',$item['quantity'],$item['unit'],$item['unit_price'],$item['line_total']];
        $lastId=(string)$batch[array_key_last($batch)]['id'];
    }
}
function expense_export(int $tenant): never {
    if(!expenses_ready())throw new RuntimeException('ساختار هزینه‌ها آماده نیست.');
    require_permission('expenses.view');require_permission('expenses.export');
    db()->beginTransaction();$xlsxPath=null;
    try{
        $filter=expense_list_filters($_GET);[$totals,$groups]=expense_export_summary($tenant,$filter);$context=expense_list_context($tenant,$filter);
        $titles=['گزارش هزینه‌های شرکت','شرکت: '.$context['company'].' | '.$context['branch'].' | '.$context['period'],'زمان تهیه: '.$context['generated'].' | فیلترها: '.$context['filters']];
        $documentLimit=1048576-count($titles)-2;
        if($totals['count']>$documentLimit)throw new RuntimeException('تعداد اسناد از سقف فنی یک برگه XLSX بیشتر است؛ گزارش را با فیلترهای محدودتر در چند فایل دریافت کنید.');
        [$where,$whereArgs]=expense_list_where($tenant,$filter);
        $itemCount=(int)query('SELECT COUNT(*) FROM expense_items it JOIN expenses e ON e.id=it.expense_id AND e.company_id=it.company_id WHERE '.$where,$whereArgs)->fetchColumn();
        if($itemCount>1048575)throw new RuntimeException('تعداد ریزاقلام از سقف فنی یک برگه XLSX بیشتر است؛ گزارش را با فیلترهای محدودتر در چند فایل دریافت کنید.');
        $summary=[['شرکت',$context['company'],''],['بازه',$context['period'],''],['شعبه',$context['branch'],''],['فیلترها',$context['filters'],''],['زمان تهیه',$context['generated'],''],['واحد','تومان','']];
        foreach(expense_summary_labels() as $key=>$label)$summary[]=[$label,'',$totals[$key]];
        foreach($groups as $type=>$entries)foreach($entries as $group)$summary[]=[$type==='branch'?'هزینه معتبر شعبه':'هزینه معتبر دسته‌بندی',$group['name'],$group['cost']];
        $rows=static fn(): \Generator=>expense_export_list_rows($tenant,$filter,$context,$totals);
        $items=static fn(): \Generator=>expense_export_item_rows($tenant,$filter,$itemCount);
        $additional=[
            ['name'=>'ریز اقلام هزینه‌ها','headers'=>['شماره سند','عنوان هزینه','کالا یا خدمت','شرح','تعداد','واحد','قیمت واحد','مبلغ کل قلم'],'rows'=>$items,'numeric'=>[4,6,7]],
            ['name'=>'خلاصه گزارش','headers'=>['شاخص','شرح','مقدار'],'rows'=>$summary,'numeric'=>[2]]
        ];
        $xlsxPath=build_excel_xlsx_file(['ردیف','شماره سند','تاریخ هزینه','تاریخ ثبت','شرکت','شعبه','عنوان هزینه','دسته‌بندی','ثبت‌کننده','جمع اقلام','هزینه جانبی','تخفیف','مبلغ نهایی (تومان)','روش پرداخت','تسویه خالص','مانده قابل پرداخت','برگشت وجه','وضعیت سند','وضعیت تسویه','توضیحات'],$rows,[0,9,10,11,12,14,15,16],$additional,'فهرست هزینه‌ها',$titles,true);
        db()->commit();
    }catch(Throwable $ex){if(db()->inTransaction())db()->rollBack();if($xlsxPath!==null)@unlink($xlsxPath);throw $ex;}
    send_excel_xlsx_file($xlsxPath,'sodoryar-expenses','گزارش هزینه‌ها - '.$context['company'].' - '.$context['period']);
}
