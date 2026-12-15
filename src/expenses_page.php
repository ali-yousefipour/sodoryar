<?php
declare(strict_types=1);
function expense_scope(int $tenant): array {
    if($tenant!==tenant_id())throw new RuntimeException('شرکت معتبر نیست.');
    $sql='e.company_id=?';$args=[$tenant];
    if(!expense_manager()){
        $sql.=' AND (e.created_by=?';$args[]=(int)user()['id'];
        if(expense_workflow_ready()){$sql.=" OR EXISTS(SELECT 1 FROM expense_branch_approvers ap JOIN expense_policies pol ON pol.company_id=ap.company_id AND pol.approval_mode='branch' WHERE ap.company_id=e.company_id AND ap.branch_id=e.branch_id AND ap.user_id=? AND ap.approval_limit>=e.total_amount)";$args[]=(int)user()['id'];}
        $sql.=') AND EXISTS(SELECT 1 FROM user_branch_assignments a JOIN branches b ON b.id=a.branch_id AND b.company_id=a.company_id WHERE a.company_id=e.company_id AND a.branch_id=e.branch_id AND a.user_id=? AND a.is_active=1 AND b.is_active=1)';$args[]=(int)user()['id'];
    }
    return [$sql,$args];
}
function expense_handle_post(string $action): never {
    require_permission('expenses.view');
    if($action==='policy'){expense_policy_save(tenant_id(),$_POST);redirect('expenses','سیاست تأیید ذخیره شد.');}
    if($action==='approver'){expense_branch_approver_save(tenant_id(),$_POST);redirect('expenses','مجوز تأیید شعبه به‌روزرسانی شد.');}
    if($action==='change'){
        $reason=trim((string)($_POST['reason']??''));if(mb_strlen($reason)<5||mb_strlen($reason)>500)throw new RuntimeException('دلیل درخواست اصلاح بین ۵ تا ۵۰۰ نویسه باشد.');
        [$scope,$args]=expense_scope(tenant_id());$args[]=(int)($_POST['id']??0);
        $x=query('SELECT e.id FROM expenses e WHERE '.$scope.' AND e.id=?',$args)->fetch();if(!$x)throw new RuntimeException('سند مجاز نیست.');
        expense_event(tenant_id(),(int)$x['id'],'change.requested',$reason);redirect('expenses','درخواست اصلاح ثبت شد. اطلاعات مالی تغییر نکرد.');
    }
    if($action==='create'){if(is_super()&&isset($_FILES['receipt'])&&($_FILES['receipt']['error']??UPLOAD_ERR_NO_FILE)!==UPLOAD_ERR_NO_FILE)throw new RuntimeException('افزودن پیوست جدید باید توسط کاربر شرکت انجام شود.');$id=expense_create($_POST);if(isset($_FILES['receipt'])&&($_FILES['receipt']['error']??UPLOAD_ERR_NO_FILE)!==UPLOAD_ERR_NO_FILE)expense_attach(tenant_id(),$id,$_FILES['receipt']);if(isset($_POST['print'])){header('Location: ?page=expenses&detail='.$id.'&print=1');exit;}$state=(string)query('SELECT approval_status FROM expenses WHERE company_id=? AND id=?',[tenant_id(),$id])->fetchColumn();redirect('expenses',(int)($_POST['id']??0)>0?'اصلاحات سند هزینه ذخیره شد.':($state==='draft'?'پیش‌نویس هزینه ذخیره شد.':($state==='approved'?'هزینه قطعی ثبت شد.':'هزینه در انتظار تأیید ثبت شد.')));}
    if($action==='review'){expense_review((int)($_POST['id']??0),(string)($_POST['decision']??''),trim((string)($_POST['reason']??'')));redirect('expenses','تصمیم ثبت شد.');}
    if($action==='settle'){expense_settle((int)($_POST['id']??0),$_POST);redirect('expenses','تسویه ثبت شد.');}
    if($action==='return'){expense_return((int)($_POST['id']??0),$_POST);redirect('expenses','دریافت برگشت وجه با حفظ سند اولیه ثبت شد.');}
    if($action==='void'){expense_void((int)($_POST['id']??0),trim((string)($_POST['reason']??'')));redirect('expenses','سند با حفظ سوابق باطل شد.');}
    if($action==='category'){
        require_admin();$tenant=tenant_id();$name=trim((string)($_POST['name']??''));$class=(string)($_POST['classification']??'');
        if($name===''||mb_strlen($name)>160||!in_array($class,['expense','asset','inventory','prepayment'],true))throw new RuntimeException('دسته‌بندی نامعتبر است.');
        $id=(int)($_POST['id']??0);
        if($id>0)query('UPDATE expense_categories SET name=?,is_active=? WHERE company_id=? AND id=?',[$name,isset($_POST['active'])?1:0,$tenant,$id]);
        else query('INSERT INTO expense_categories(company_id,name,classification) VALUES(?,?,?)',[$tenant,$name,$class]);
        redirect('expenses','دسته‌بندی ذخیره شد.');
    }
    throw new RuntimeException('عملیات نامعتبر است.');
}
function expense_status(string $s): string {return ['pending'=>'در انتظار تأیید','approved'=>'تأییدشده','rejected'=>'ردشده','draft'=>'پیش‌نویس','void'=>'ابطال‌شده'][$s]??$s;}
function expense_method(string $s): string {return ['cash'=>'صندوق نقدی','bank'=>'حساب بانکی','personal'=>'پرداخت شخصی'][$s]??$s;}
function expense_list_filters(array $input): array {
    $input=array_intersect_key($input,array_flip(['q','branch','from','to','status','category_id','user_id','method','settlement']));
    foreach(['branch','category_id','user_id'] as $key)if(($input[$key]??'')==='0')$input[$key]='';
    $filter=expense_center_filters($input);
    $filter['settlement']=(string)($input['settlement']??'');
    if(!in_array($filter['settlement'],['','none','unpaid','partial','settled'],true))throw new RuntimeException('وضعیت تسویه نامعتبر است.');
    return $filter;
}
function expense_list_where(int $tenant,array $filter): array {
    [$where,$args]=expense_center_where($tenant,$filter);
    if($filter['settlement']!==''){
        if(!expense_extensions_ready())throw new RuntimeException('زیرساخت تسویه هزینه آماده نیست.');
        $personal="COALESCE((SELECT SUM(p.amount) FROM expense_payments p WHERE p.company_id=e.company_id AND p.expense_id=e.id AND p.method='personal' AND p.posted_at IS NOT NULL),0)";
        $net="COALESCE((SELECT SUM(s.amount) FROM expense_settlements s WHERE s.company_id=e.company_id AND s.expense_id=e.id),0)";
        if(expense_returns_ready())$net.="-COALESCE((SELECT SUM(r.amount) FROM expense_returns r WHERE r.company_id=e.company_id AND r.expense_id=e.id AND r.settlement_id IS NOT NULL),0)";
        $where.=' AND '.match($filter['settlement']){
            'none'=>" (e.approval_status<>'approved' OR $personal=0)",
            'unpaid'=>" (e.approval_status='approved' AND $personal>0 AND ($net)=0)",
            'partial'=>" (e.approval_status='approved' AND ($net)>0 AND ($net)<$personal)",
            'settled'=>" (e.approval_status='approved' AND $personal>0 AND ($net)=$personal)",
        };
    }
    return [$where,$args];
}
function expense_rows(int $tenant,int $limit=500,int $offset=0): array {
    $limit=max(1,min(10001,$limit));$offset=max(0,$offset);
    [$where,$args]=expense_list_where($tenant,expense_list_filters($_GET));
    return query('SELECT e.*,b.name branch_name,c.name category_name,u.full_name FROM expenses e JOIN branches b ON b.id=e.branch_id AND b.company_id=e.company_id JOIN expense_categories c ON c.id=e.category_id AND c.company_id=e.company_id JOIN users u ON u.id=e.created_by AND u.company_id=e.company_id WHERE '.$where.' ORDER BY e.expense_date DESC,e.id DESC LIMIT '.$limit.' OFFSET '.$offset,$args)->fetchAll();
}
function render_expenses(int $tenant): void {
    require_permission('expenses.view');
    if(!expenses_ready()){echo '<div class="card">ساختار هزینه‌ها آماده نیست؛ مهاجرت ۰۲۶ بررسی شود.</div>';return;}
    $actor=(int)user()['id'];$branches=branch_choices($tenant,$actor);$editReady=expense_workflow_ready();
    $cats=query('SELECT * FROM expense_categories WHERE company_id=? ORDER BY name',[$tenant])->fetchAll();
    $edit=(int)($_GET['edit']??0);$draft=null;$draftData=null;
    if($edit){
        if(!$editReady){echo '<div class="card" role="alert">برای فعال شدن ویرایش، مهاجرت ۰۲۹ گردش هزینه باید کامل نصب شود. <a href="?page=finance_health">بررسی سلامت مالی</a> · <a href="?page=expenses">بازگشت</a></div>';return;}
        if(!can('expenses.create')){echo '<div class="card" role="alert">مجوز ویرایش سند ندارید. <a href="?page=expenses">بازگشت</a></div>';return;}
        [$scope,$args]=expense_scope($tenant);$args[]=$edit;
        $draft=query('SELECT e.* FROM expenses e WHERE '.$scope.' AND e.id=?',$args)->fetch();
        if(!$draft||!expense_can_edit($draft)){echo '<div class="card">سند قابل ویرایش یافت نشد.</div>';return;}
        branch_require($tenant,$actor,(int)$draft['branch_id']);
        $draftData=['total'=>(string)$draft['total_amount'],'status'=>$draft['approval_status'],'items'=>query('SELECT * FROM expense_items WHERE company_id=? AND expense_id=? ORDER BY id',[$tenant,$edit])->fetchAll(),'payments'=>query('SELECT * FROM expense_payments WHERE company_id=? AND expense_id=? ORDER BY id',[$tenant,$edit])->fetchAll()];
    }
    $detail=(int)($_GET['detail']??0);
    if($detail){
        [$scope,$args]=expense_scope($tenant);$args[]=$detail;
        $x=query('SELECT e.*,b.name branch_name,c.name category_name,u.full_name FROM expenses e JOIN branches b ON b.id=e.branch_id AND b.company_id=e.company_id JOIN expense_categories c ON c.id=e.category_id AND c.company_id=e.company_id JOIN users u ON u.id=e.created_by AND u.company_id=e.company_id WHERE '.$scope.' AND e.id=?',$args)->fetch();
        if(!$x){echo '<div class="card">سند یافت نشد یا دسترسی مجاز نیست.</div>';return;}
        $items=query('SELECT * FROM expense_items WHERE company_id=? AND expense_id=? ORDER BY id',[$tenant,$detail])->fetchAll();
        $payments=query('SELECT * FROM expense_payments WHERE company_id=? AND expense_id=? ORDER BY id',[$tenant,$detail])->fetchAll();
        ?>
        <?php $financial=expense_document_facts($tenant,[$x])[$detail];$company=(string)query('SELECT name FROM companies WHERE id=?',[$tenant])->fetchColumn(); ?>
        <article class="receipt card expense-document" dir="rtl">
        <div class="expense-document-heading"><div><small><?=e($company)?> | <?=e($x['branch_name'])?></small><h1>سند هزینه <?=fa_digits($detail)?></h1><p><?=e($x['title'])?> <span class="expense-status" data-state="<?=e($x['approval_status'])?>"><?=e(expense_status($x['approval_status']))?></span></p></div>
        <div class="expense-row-actions"><a href="?page=expenses">بازگشت</a><a class="expense-edit-link" href="?page=expenses&amp;export=print&amp;detail=<?=e($detail)?>" target="_blank" rel="noopener">چاپ سند</a></div></div>
        <div class="expense-metrics"><?php foreach(['مبلغ نهایی'=>$x['total_amount'],'پرداخت قطعی'=>$financial['paid'],'تسویه خالص'=>$financial['settled'],'مانده قابل تسویه'=>$financial['due'],'برگشت واقعی'=>$financial['returns']] as $label=>$value):?><div><small><?=e($label)?></small><strong><?=money_toman($value)?></strong></div><?php endforeach;?></div>
        <h3>مشخصات سند</h3><dl class="expense-document-meta"><?php foreach(['دسته‌بندی'=>$x['category_name'],'شعبه'=>$x['branch_name'],'ثبت‌کننده'=>$x['full_name'],'تاریخ هزینه'=>jalali_datetime($x['expense_date'],true),'تاریخ ثبت'=>jalali_datetime($x['created_at']),'روش پرداخت'=>$financial['methods'],'وضعیت تسویه'=>expense_settlement_labels()[$financial['settlement']],'نسخه سند'=>fa_digits($x['version']??1)] as $label=>$value):?><div><dt><?=e($label)?></dt><dd><?=e($value)?></dd></div><?php endforeach;?></dl>
        <?php if($x['notes']):?><p class="expense-document-notes"><?=e($x['notes'])?></p><?php endif;?>
        <h3>اقلام هزینه</h3><div class="table-wrap"><table><thead><tr><th>ردیف</th><th>قلم و شرح</th><th>تعداد</th><th>واحد</th><th>قیمت واحد</th><th>جمع</th></tr></thead><tbody><?php foreach($items as $i=>$it):?><tr><td><?=fa_digits($i+1)?></td><td><?=e($it['title'])?><?php if($it['description']):?><small class="expense-item-desc"><?=e($it['description'])?></small><?php endif;?></td><td><?=fa_digits($it['quantity'])?></td><td><?=e($it['unit'])?></td><td><?=money_toman($it['unit_price'])?></td><td><?=money_toman($it['line_total'])?></td></tr><?php endforeach;?></tbody></table></div>
        <dl class="expense-document-meta"><?php foreach(['جمع اقلام'=>$x['subtotal']??$x['total_amount'],'هزینه جانبی'=>$x['extra_amount']??0,'تخفیف'=>$x['discount_amount']??0,'مبلغ نهایی'=>$x['total_amount']] as $label=>$value):?><div><dt><?=e($label)?></dt><dd><?=money_toman($value)?></dd></div><?php endforeach;?></dl>
        <h3>اطلاعات پرداخت</h3><?php if(!$payments):?><p>پرداختی ثبت نشده است.</p><?php else:?><div class="table-wrap"><table><thead><tr><th>روش</th><th>مبلغ</th><th>پیگیری</th><th>وضعیت</th></tr></thead><tbody><?php foreach($payments as $p):?><tr><td><?=e(expense_method($p['method']))?></td><td><?=money_toman($p['amount'])?></td><td><?=e(display_financial_reference($p['tracking']??''))?></td><td><?=$p['posted_at']===null?'غیرقطعی':'ثبت‌شده'?></td></tr><?php endforeach;?></tbody></table></div><?php endif;?></article>
        <?php if(expense_can_review($x)&&$x['approval_status']==='pending'):?><form method="post" class="card form-grid"><?=csrf_field()?><input type="hidden" name="action" value="review"><input type="hidden" name="id" value="<?=e($detail)?>"><label>توضیح تصمیم<input name="reason" maxlength="500"></label><button name="decision" value="approved">تأیید و ثبت آثار مالی</button><button name="decision" value="rejected">رد هزینه</button></form><?php endif;?>
        <?php if($editReady): ?>
        <?php if(expense_can_edit($x)):?><a class="expense-edit-link" href="?page=expenses&amp;edit=<?=e($detail)?>">ویرایش هزینه</a><?php elseif($x['approval_status']!=='void'):?><p>ویرایش این سند با سطح دسترسی فعلی مجاز نیست.</p><?php endif; ?>
        <section class="card"><h3>پیوست‌ها</h3><?php foreach(query('SELECT id,original_name FROM expense_attachments WHERE company_id=? AND expense_id=? ORDER BY id',[$tenant,$detail])->fetchAll() as $a):?><p><a href="?page=expense_attachment&amp;id=<?=e($a['id'])?>"><?=e($a['original_name'])?></a></p><?php endforeach; ?></section>
        <?php elseif(expense_manager()):?><p role="alert">ویرایش هزینه نیازمند نصب کامل مهاجرت ۰۲۹ است. <a href="?page=finance_health">بررسی سلامت مالی</a></p><?php endif; ?>
        <details class="card"><summary>درخواست اصلاح سند</summary><form method="post" class="form-grid"><?=csrf_field()?><input type="hidden" name="action" value="change"><input type="hidden" name="id" value="<?=e($detail)?>"><label>دلیل درخواست<textarea name="reason" required minlength="5" maxlength="500"></textarea></label><button>ثبت درخواست اصلاح</button></form></details>
        <?php render_expense_financial_actions($tenant,$x); ?>
        <?php if(isset($_GET['print'])):?><span data-expense-auto-print hidden></span><?php endif;return;
    }
    $filter=expense_list_filters($_GET);[$listWhere,$listArgs]=expense_list_where($tenant,$filter);
    $count=(int)query('SELECT COUNT(*) FROM expenses e WHERE '.$listWhere,$listArgs)->fetchColumn();
    $listPage=max(1,min(max(1,(int)ceil($count/100)),(int)($_GET['list_page']??1)));
    $rows=expense_rows($tenant,100,($listPage-1)*100);$facts=expense_document_facts($tenant,$rows);
    $totals=null;if($count<=10000){$summaryRows=$count<=100?$rows:expense_rows($tenant,10001);$summaryFacts=$count<=100?$facts:expense_document_facts($tenant,$summaryRows);[$totals]=expense_list_summary($summaryRows,$summaryFacts);}
    $queryFilters=array_intersect_key($_GET,array_flip(['q','branch','from','to','status','category_id','user_id','method','settlement']));
    $reportLink='?'.http_build_query(array_merge($queryFilters,['page'=>'expenses','export'=>'xlsx']));
    $printLink='?'.http_build_query(array_merge($queryFilters,['page'=>'expenses','export'=>'print']));
    [$userWhere,$userArgs]=expense_scope($tenant);
    $people=query('SELECT DISTINCT u.id,u.full_name FROM expenses e JOIN users u ON u.id=e.created_by AND u.company_id=e.company_id WHERE '.$userWhere.' ORDER BY u.full_name',$userArgs)->fetchAll();
    $allowedBranches=implode(',',array_map('intval',array_column($branches,'id')))?:'0';
    $shifts=query("SELECT s.id,r.name,r.branch_id FROM cash_shifts s JOIN cash_registers r ON r.id=s.register_id AND r.company_id=s.company_id WHERE s.company_id=? AND s.operator_id=? AND s.status='open' AND r.is_active=1 AND r.branch_id IN (".$allowedBranches.")",[$tenant,$draft?(int)$draft['created_by']:$actor])->fetchAll();
    $accounts=query('SELECT id,title,branch_id FROM company_bank_accounts WHERE company_id=? AND is_active=1 AND (branch_id IS NULL OR branch_id IN ('.$allowedBranches.')) ORDER BY title',[$tenant])->fetchAll();
    if($draft&&$draft['approval_status']==='approved'){
        foreach($draftData['payments'] as $payment){
            if($payment['method']==='cash'&&!in_array((int)$payment['cash_shift_id'],array_map('intval',array_column($shifts,'id')),true)){
                $oldSource=query('SELECT s.id,r.name,r.branch_id FROM cash_shifts s JOIN cash_registers r ON r.id=s.register_id AND r.company_id=s.company_id WHERE s.company_id=? AND s.id=?',[$tenant,$payment['cash_shift_id']])->fetch();
                if($oldSource){$oldSource['name'].=' (منبع اولیه سند)';$shifts[]=$oldSource;}
            }
            if($payment['method']==='bank'&&!in_array((int)$payment['account_id'],array_map('intval',array_column($accounts,'id')),true)){
                $oldSource=query('SELECT id,title,branch_id FROM company_bank_accounts WHERE company_id=? AND id=?',[$tenant,$payment['account_id']])->fetch();
                if($oldSource){$oldSource['title'].=' (منبع اولیه سند)';$accounts[]=$oldSource;}
            }
        }
    }
    ?>
    <div class="sy-tabset" data-sy-tabs><div class="sy-tabs" role="group" aria-label="مدیریت هزینه‌ها"><button type="button" data-sy-tab="list">فهرست هزینه‌ها</button><?php if(expense_manager()):?><button type="button" data-sy-tab="categories">دسته‌بندی‌ها</button><button type="button" data-sy-tab="policy">سیاست تأیید</button><?php endif;?></div><section class="card expense-list-workspace" data-sy-panel="list"><div class="expense-list-heading"><h1>هزینه‌ها</h1></div><div class="expense-list-actions" role="group" aria-label="عملیات فهرست هزینه‌ها"><a class="expense-action-report" href="?page=expense_reports">گزارش‌های تخصصی هزینه‌ها</a> <?php if(can('expenses.export')):?><a href="<?=e($reportLink)?>" class="expense-edit-link expense-action-link">خروجی اکسل</a><?php endif;?> <a class="expense-edit-link expense-action-link" href="<?=e($printLink)?>" target="_blank" rel="noopener">چاپ گزارش</a> <a class="expense-action-clear" href="?page=expenses">پاک کردن فیلترها</a><?php if($branches&&!is_super()&&can('expenses.create')):?><button type="button" id="expenseOpen">ثبت هزینه جدید</button><?php else:?><p class="expense-action-note">برای ثبت هزینه، کاربر شرکت باید به شعبه فعال تخصیص داشته باشد.</p><?php endif;?></div>
    <?php if(!$editReady&&expense_manager()):?><p class="expense-edit-notice" role="alert">ویرایش هزینه‌ها هنوز در دیتابیس آماده نیست. مهاجرت ۰۲۹ گردش هزینه را کامل نصب کنید. <a href="?page=finance_health">بررسی سلامت مالی</a></p><?php endif;?>
    <form method="get" class="form-grid"><input type="hidden" name="page" value="expenses"><label>جستجو<input name="q" value="<?=e($_GET['q']??'')?>"></label><label>شعبه<select name="branch"><option value="0">همه شعب مجاز</option><?php foreach($branches as $b):?><option value="<?=e($b['id'])?>" <?=((int)($_GET['branch']??0)===(int)$b['id'])?'selected':''?>><?=e($b['name'])?></option><?php endforeach;?></select></label><label>از تاریخ<input name="from" inputmode="numeric" data-jalali-text placeholder="۱۴۰۵/۰۸/۰۱" value="<?=e(fa_digits((string)($_GET['from']??'')))?>"></label><label>تا تاریخ<input name="to" inputmode="numeric" data-jalali-text value="<?=e(fa_digits((string)($_GET['to']??'')))?>"></label><label>وضعیت<select name="status"><option value="">همه</option><?php foreach(['draft','pending','approved','rejected','void'] as $s):?><option value="<?=e($s)?>" <?=($_GET['status']??'')===$s?'selected':''?>><?=e(expense_status($s))?></option><?php endforeach;?></select></label><details class="wide" <?=($filter['category_id']!==''||$filter['user_id']!==''||$filter['method']!==''||$filter['settlement']!=='')?'open':''?>><summary>فیلترهای پیشرفته</summary><div class="form-grid"><label>دسته‌بندی<select name="category_id"><option value="">همه</option><?php foreach($cats as $c):?><option value="<?=e($c['id'])?>" <?=((string)$c['id']===$filter['category_id'])?'selected':''?>><?=e($c['name'])?></option><?php endforeach;?></select></label><label>ثبت‌کننده<select name="user_id"><option value="">همه</option><?php foreach($people as $person):?><option value="<?=e($person['id'])?>" <?=((string)$person['id']===$filter['user_id'])?'selected':''?>><?=e($person['full_name'])?></option><?php endforeach;?></select></label><label>روش پرداخت<select name="method"><option value="">همه</option><?php foreach(['cash','bank','personal'] as $m):?><option value="<?=e($m)?>" <?=$filter['method']===$m?'selected':''?>><?=e(expense_method($m))?></option><?php endforeach;?></select></label><?php if(expense_extensions_ready()):?><label>وضعیت تسویه<select name="settlement"><option value="">همه</option><?php foreach(expense_settlement_labels() as $k=>$label):?><option value="<?=e($k)?>" <?=$filter['settlement']===$k?'selected':''?>><?=e($label)?></option><?php endforeach;?></select></label><?php endif;?></div></details><button>فیلتر</button></form>
    <?php if($totals!==null):?><div class="expense-metrics"><?php foreach(['cost','approved','pending','cash','bank','due'] as $key):?><div><small><?=e(expense_summary_labels()[$key])?></small><strong><?=money_toman($totals[$key])?></strong></div><?php endforeach;?></div><?php else:?><p>برای نمایش خلاصه مالی، فیلتر را به حداکثر ۱۰٬۰۰۰ سند محدود کنید.</p><?php endif;?>
    <div class="table-wrap"><table><thead><tr><th>سند</th><th>تاریخ</th><th>شعبه</th><th>عنوان</th><th>دسته‌بندی</th><th>کاربر</th><th>مبلغ</th><th>وضعیت</th><th>روش پرداخت</th><th>تسویه</th><th>عملیات</th></tr></thead><tbody><?php foreach($rows as $x):?><tr><td><?=fa_digits($x['id'])?></td><td><?=e(jalali_datetime($x['expense_date'],true))?></td><td><?=e($x['branch_name'])?></td><td><?=e($x['title'])?></td><td><?=e($x['category_name'])?></td><td><?=e($x['full_name'])?></td><td><?=money_toman($x['total_amount'])?></td><td><span class="expense-status" data-state="<?=e($x['approval_status'])?>"><?=e(expense_status($x['approval_status']))?></span></td><td><?=e($facts[$x['id']]['methods'])?></td><td><?=e(expense_settlement_labels()[$facts[$x['id']]['settlement']])?></td><td><div class="expense-row-actions"><a class="expense-edit-link" href="?page=expenses&amp;detail=<?=e($x['id'])?>">مشاهده جزئیات</a><a class="expense-edit-link" href="?page=expenses&amp;export=print&amp;detail=<?=e($x['id'])?>" target="_blank" rel="noopener">چاپ سند</a><?php if($editReady&&expense_can_edit($x)):?><a class="expense-edit-link" href="?page=expenses&amp;edit=<?=e($x['id'])?>">ویرایش</a><?php elseif(!$editReady&&expense_manager()&&$x['approval_status']!=='void'):?><span class="expense-edit-unavailable" title="مهاجرت ۰۲۹ لازم است">ویرایش غیرفعال</span><?php endif;?></div></td></tr><?php endforeach;?><?php if(!$rows):?><tr><td colspan="11">هیچ سندی مطابق فیلترها یافت نشد.</td></tr><?php endif;?></tbody></table></div><div class="expense-row-actions"><span><?=fa_digits($count)?> سند | صفحه <?=fa_digits($listPage)?> از <?=fa_digits(max(1,(int)ceil($count/100)))?></span><?php foreach(['قبل'=>$listPage-1,'بعد'=>$listPage+1] as $label=>$p):if($p<1||$p>(int)ceil($count/100))continue;?><a href="<?=e('?'.http_build_query(array_merge($queryFilters,['page'=>'expenses','list_page'=>$p])))?>"><?=e($label)?></a><?php endforeach;?></div></section>
    <?php if(expense_manager()):?><section class="card" data-sy-panel="categories"><div class="heading"><h2>مدیریت دسته‌بندی‌ها</h2><button type="button" data-dialog-open="syExpenseCategoryCreate">+ دسته‌بندی جدید</button></div><?php foreach($cats as $c):?><form method="post" class="form-grid"><?=csrf_field()?><input type="hidden" name="action" value="category"><input type="hidden" name="id" value="<?=e($c['id'])?>"><input type="hidden" name="classification" value="<?=e($c['classification'])?>"><label>نام<input name="name" value="<?=e($c['name'])?>" required></label><label><input type="checkbox" name="active" <?=$c['is_active']?'checked':''?>> فعال</label><button>ذخیره</button></form><?php endforeach;?><dialog class="app-dialog sy-resource-dialog" id="syExpenseCategoryCreate" aria-labelledby="syExpenseCategoryTitle"><div class="heading"><h2 id="syExpenseCategoryTitle">دسته‌بندی جدید</h2><button type="button" class="secondary small" data-dialog-close>بستن</button></div><form method="post" class="form-grid"><?=csrf_field()?><input type="hidden" name="action" value="category"><label>نام جدید<input name="name" required></label><label>طبقه‌بندی<select name="classification"><option value="expense">هزینه جاری</option><option value="asset">دارایی</option><option value="inventory">موجودی</option><option value="prepayment">پیش‌پرداخت</option></select></label><div class="wide dialog-actions"><button type="button" class="secondary" data-dialog-close>انصراف</button><button>افزودن</button></div></form></dialog></section><?php endif;?>
    <section data-sy-panel="policy"><?php render_expense_policy_settings($tenant,$branches); ?></section></div>
    <dialog id="expenseDialog" class="expense-dialog" aria-labelledby="expenseDialogTitle" dir="rtl"><form method="post" id="expenseForm" enctype="multipart/form-data"><?=csrf_field()?><input type="hidden" name="action" value="create"><input type="hidden" name="request_key" value="<?=e(bin2hex(random_bytes(32)))?>"><input type="hidden" name="id" value="<?=e($draft['id']??0)?>"><input type="hidden" name="version" value="<?=e($draft['version']??0)?>"><header class="expense-wizard-heading"><div><h2 id="expenseDialogTitle"><?=$draft?'ویرایش سند هزینه '.fa_digits($draft['id']):'ثبت هزینه جدید'?></h2><p id="expenseStep" role="status" aria-live="polite" tabindex="-1"></p></div><button type="button" class="expense-wizard-close" data-expense-close aria-label="بستن پنجره ثبت هزینه" title="بستن">×</button></header><p id="expenseWizardError" class="expense-wizard-error" role="alert" tabindex="-1" hidden></p>
    <section data-exp-step="0" class="form-grid"><label>شعبه<select name="branch_id" id="expenseBranch" required><?php foreach($branches as $b):?><option value="<?=e($b['id'])?>" <?=((int)($draft['branch_id']??0)===(int)$b['id'])?'selected':''?>><?=e($b['name'])?></option><?php endforeach;?></select></label><label>تاریخ<input name="expense_date" inputmode="numeric" data-jalali-text value="<?=e(jalali_datetime($draft['expense_date']??date('Y-m-d'),true))?>" required></label><label>دسته‌بندی<select name="category_id" required><?php foreach($cats as $c):if(!$c['is_active']&&(int)($draft['category_id']??0)!==(int)$c['id'])continue;?><option value="<?=e($c['id'])?>" <?=((int)($draft['category_id']??0)===(int)$c['id'])?'selected':''?>><?=e($c['name'])?></option><?php endforeach;?></select></label><label>عنوان<input name="title" required maxlength="180" value="<?=e($draft['title']??'')?>"></label><label>توضیحات<textarea name="notes" maxlength="4000"><?=e($draft['notes']??'')?></textarea></label><?php if($draft):?><label>دلیل اصلاح سند<textarea name="edit_reason" minlength="5" maxlength="500" required></textarea></label><?php endif;?><?php if($editReady&&!is_super()):?><label>تصویر رسید / PDF (حداکثر ۵ مگابایت)<input type="file" name="receipt" accept="image/jpeg,image/png,application/pdf"></label><?php endif;?></section>
    <section data-exp-step="1" hidden><div id="expenseItems"></div><button type="button" id="expenseAddItem">افزودن قلم</button><?php if(expense_workflow_ready()):?><div class="form-grid"><label>هزینه جانبی (تومان)<input name="extra_amount" id="expenseExtra" inputmode="numeric" value="<?=e(money($draft['extra_amount']??0))?>"></label><label>تخفیف (تومان)<input name="discount_amount" id="expenseDiscount" inputmode="numeric" value="<?=e(money($draft['discount_amount']??0))?>"></label></div><?php endif;?><p>جمع اقلام: <strong id="expenseTotal">۰</strong> تومان</p></section>
    <section data-exp-step="2" hidden><div id="expensePayments"></div><button type="button" id="expenseAddPayment">افزودن روش پرداخت</button><p>جمع پرداخت: <strong id="expensePaid">۰</strong> تومان</p></section>
    <section data-exp-step="3" hidden><h3>بررسی نهایی</h3><pre id="expensePreview" class="expense-preview"></pre><?php if($draft&&$draft['approval_status']==='approved'):?><p>این سند قطعی است. اصلاح پرداخت صرفاً برای تصحیح ثبت اشتباه مطابق مستند واقعی مجاز است؛ برگشت واقعی وجه باید جداگانه ثبت شود. پرداخت دارای تسویه یا برگشت و صندوق بسته قابل بازنویسی نیست.</p><label><input type="checkbox" name="correction_confirmed" value="1" required> صحت اصلاحات و انطباق با مستند واقعی را تأیید می‌کنم.</label><?php else:?><p>قطعی‌شدن سند مطابق سیاست تأیید شرکت انجام می‌شود؛ پیش‌نویس اثر مالی ندارد.</p><?php endif;?></section>
    <footer class="expense-wizard-actions"><button type="button" id="expenseCancel">انصراف</button><button type="button" id="expenseBack">مرحله قبل</button><button type="button" id="expenseNext">مرحله بعد</button><?php if(expense_workflow_ready()&&(!$draft||$draft['approval_status']!=='approved')):?><button type="submit" id="expenseDraft" name="mode" value="draft" hidden>ذخیره پیش‌نویس</button><?php endif;?><button type="submit" id="expenseSave" hidden><?=$draft?'ذخیره اصلاحات':'ذخیره هزینه'?></button><button type="submit" name="print" value="1" id="expensePrint" hidden>ذخیره و چاپ</button></footer></form></dialog>
    <script type="application/json" id="expenseSources"><?=json_encode(['cash'=>$shifts,'bank'=>$accounts,'draft'=>$draftData],JSON_HEX_TAG|JSON_HEX_AMP|JSON_HEX_APOS|JSON_HEX_QUOT|JSON_THROW_ON_ERROR)?></script>
    <script src="assets/expenses.js?v=<?=e(substr(hash_file('sha256',__DIR__.'/expenses_page.php'),0,16))?>" defer></script>
    <?php
}
