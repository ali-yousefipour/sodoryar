<?php
declare(strict_types=1);

function registry_import_post(string $action): never {
    require_permission('imports.execute');
    if(!registry_import_ready())throw new RuntimeException('ابتدا مهاجرت ۰۳۸ را اجرا کنید.');
    if($action==='cancel_queue'){registry_queue_cancel((int)($_POST['queue_id']??0));redirect('registry_import','عملیات لغو شد.');}
    if($action==='reverse_import'){
        if(($_POST['confirm_reversal']??'')!=='1')throw new RuntimeException('تأیید بازیابی الزامی است.');
        registry_reverse_latest('drivers',(int)($_POST['job_id']??0),(string)($_POST['reason']??''));redirect('registry_import','بازیابی ثبت شد.');
    }
    if($action==='preview'){
        unset($_SESSION['registry_import_preview']);
        registry_mapping_stage('drivers',$_FILES['registry_file']??[],(string)($_POST['reference_date']??''));
        redirect('registry_import');
    }
    if($action==='map_columns'){$_SESSION['registry_import_preview']=registry_mapping_confirm('drivers',$_POST);redirect('registry_import');}
    if($action==='cancel'){registry_mapping_cancel_current();redirect('registry_import');}
    if($action==='apply'){
        $p=registry_mapping_preview_current($_SESSION['registry_import_preview']??null,'drivers');
        if(!is_array($p)||!hash_equals($p['token'],(string)($_POST['preview_token']??'')))throw new RuntimeException('پیش‌نمایش معتبر نیست.');
        if(($p['errors']??[])&&($_POST['accept_invalid']??'')!=='1')throw new RuntimeException('رد شدن ردیف‌های نامعتبر باید تأیید شود.');
        if(config('REGISTRY_IMPORT_WORKER_ENABLED','0')==='1'){$id=registry_queue_submit('drivers',$p);registry_mapping_preview_delete($p);unset($_SESSION['registry_import_preview']);redirect('registry_import','در صف پردازش ثبت شد: '.fa_digits($id));}
        $job=registry_import_apply($p);registry_mapping_preview_delete($p);unset($_SESSION['registry_import_preview']);
        redirect('registry_import','ایمپورت با موفقیت ثبت شد. شماره عملیات: '.fa_digits((string)$job));
    }
    throw new RuntimeException('عملیات ایمپورت نامعتبر است.');
}
function registry_import_export(): void {
    require_permission('imports.execute');
    if(($_GET['export']??'')==='template'){
        export_excel_xlsx('driver-import-template',['کد ملی','نام','نام خانوادگی','شماره تلفن همراه','خط','کد تاکسیران در خط','پلاک خودرو'],[]);
        exit;
    }
    if(($_GET['export']??'')==='errors'){
        $p=registry_mapping_preview_current($_SESSION['registry_import_preview']??null,'drivers');
        if(!$p)throw new RuntimeException('پیش‌نمایش معتبر نیست.');
        $rows=array_map(static fn($r)=>[fa_digits($r['row']),$r['reason']],$p['errors']);
        export_excel_xlsx('driver-import-errors',['ردیف','علت رد'],$rows);exit;
    }
}
function render_registry_import(): void {
    require_permission('imports.view');
    echo '<section class="card"><div class="heading"><div><h1>ورود و به‌روزرسانی اطلاعات</h1><p class="muted">بانک مشترک تاکسیرانان؛ پرونده‌ها، وابستگی و حساب‌های شرکت‌ها تغییر نمی‌کنند.</p></div></div></section>';
    echo '<section class="card"><nav>';foreach(REGISTRY_REFERENCE_LABELS as $key=>$label)echo '<a class="button-link secondary" href="?page=registry_reference&kind='.e($key).'">'.e($label).'</a> ';echo '</nav></section>';
    if(!registry_import_ready()){echo '<div class="alert error">زیرساخت پایگاه داده آماده نیست؛ مهاجرت ۰۳۸ لازم است.</div>';return;}
    registry_mapping_cleanup_expired();
    $last=query('SELECT j.*,c.name company_name FROM registry_import_state s JOIN registry_import_jobs j ON j.id=s.last_job_id LEFT JOIN companies c ON c.id=j.company_id WHERE s.dataset=?',['drivers'])->fetch();
    echo '<section class="card"><h2>آخرین به‌روزرسانی موفق بانک تاکسیرانان</h2>';
    if(!$last)echo '<p class="muted">هنوز ایمپورتی از این مرکز ثبت نشده است.</p>';
    else{
        echo '<p>'.e(jalali_datetime($last['created_at'])).' — '.e($last['company_name']??'مدیریت کل').' | تاریخ مرجع: '.e(jalali_datetime($last['reference_date'],true)).'</p><div class="stats">';
        foreach(['processed'=>'پردازش‌شده','inserted_count'=>'جدید','updated_count'=>'به‌روزرسانی','unchanged_count'=>'بدون تغییر','invalid_count'=>'نامعتبر','duplicate_count'=>'تکراری'] as $f=>$label)echo '<article class="stat"><span>'.e($label).'</span><b>'.e(fa_digits($last[$f])).'</b></article>';
        echo '</div>';
    }
    echo '</section>';
    registry_reversal_panel('drivers',$last?:null);
    registry_queue_panel('drivers');
    if(can('imports.execute')){
        $p=registry_mapping_preview_current($_SESSION['registry_import_preview']??null,'drivers');
        if(!$p)unset($_SESSION['registry_import_preview']);
        if(registry_mapping_panel('drivers')){}
        elseif(!$p){
            echo '<section class="card"><h2>۱. بارگذاری فایل بانک تاکسیرانان</h2><p class="muted">قالب XLSX یا CSV با عنوان ستون فارسی؛ حداکثر ۵ مگابایت و '.e(fa_digits(registry_import_row_limit())).' ردیف.</p><a href="?page=registry_import&amp;export=template">دریافت قالب نمونه</a><form method="post" enctype="multipart/form-data" class="form-grid">'.csrf_field().'<input type="hidden" name="action" value="preview"><label>تاریخ مرجع اطلاعات (شمسی یا میلادی)<input name="reference_date" placeholder="۱۴۰۵/۰۹/۲۵" required maxlength="10"></label><label>فایل<input type="file" name="registry_file" accept=".xlsx,.csv" required></label><div class="wide"><button>اعتبارسنجی و پیش‌نمایش</button></div></form></section>';
        }else{
            echo '<section class="card"><h2>۳ و ۴. اعتبارسنجی و پیش‌نمایش تغییرات</h2><p>تاریخ مرجع: '.e(jalali_datetime($p['reference'],true)).'</p><div class="stats">';
            foreach(['new'=>'جدید','updated'=>'به‌روزرسانی','unchanged'=>'بدون تغییر'] as $f=>$label)echo '<article class="stat"><span>'.e($label).'</span><b>'.e(fa_digits($p['counts'][$f])).'</b></article>';
            echo '<article class="stat"><span>نامعتبر</span><b>'.e(fa_digits(count($p['errors']))).'</b></article><article class="stat"><span>تکراری</span><b>'.e(fa_digits($p['duplicate_count']??0)).'</b></article></div>';
            if($p['errors']){
                echo '<p><a href="?page=registry_import&amp;export=errors">دانلود تمام خطاها</a></p><div class="table-wrap"><table><thead><tr><th>ردیف</th><th>علت</th></tr></thead><tbody>';
                foreach(array_slice($p['errors'],0,20) as $r)echo '<tr><td>'.e(fa_digits($r['row'])).'</td><td>'.e($r['reason']).'</td></tr>';
                echo '</tbody></table></div>';
            }
            echo '<form method="post">'.csrf_field().'<input type="hidden" name="action" value="apply"><input type="hidden" name="preview_token" value="'.e($p['token']).'">';
            if($p['errors'])echo '<label><input type="checkbox" name="accept_invalid" value="1" required> فقط ردیف‌های معتبر ثبت شوند.</label>';
            echo '<button>۵. تأیید و ثبت بانک مشترک</button></form><form method="post">'.csrf_field().'<input type="hidden" name="action" value="cancel"><button class="secondary">انصراف</button></form></section>';
        }
    }
    if(can('imports.history.view')){
        $ctx=registry_import_context();
        $where=is_super()?'':' WHERE j.company_id=?';
        $rows=query('SELECT j.id,j.reference_date,j.created_at,j.processed,j.inserted_count,j.updated_count,j.unchanged_count,j.invalid_count,j.duplicate_count,c.name company_name,u.full_name actor_name FROM registry_import_jobs j LEFT JOIN companies c ON c.id=j.company_id LEFT JOIN users u ON u.id=j.actor_id'.$where.' ORDER BY j.id DESC LIMIT 100',is_super()?[]:[$ctx['company']])->fetchAll();
        echo '<section class="card"><h2>سوابق ایمپورت</h2><div class="table-wrap"><table><thead><tr><th>عملیات</th><th>شرکت</th><th>کاربر</th><th>زمان</th><th>تاریخ مرجع</th><th>پردازش</th><th>جدید</th><th>تغییر</th><th>بدون تغییر</th><th>نامعتبر</th><th>تکراری</th></tr></thead><tbody>';
        foreach($rows as $r)echo '<tr><td>'.e(fa_digits($r['id'])).'</td><td>'.e($r['company_name']??'مدیریت کل').'</td><td>'.e($r['actor_name']??'—').'</td><td>'.e(jalali_datetime($r['created_at'])).'</td><td>'.e(jalali_datetime($r['reference_date'],true)).'</td><td>'.e(fa_digits($r['processed'])).'</td><td>'.e(fa_digits($r['inserted_count'])).'</td><td>'.e(fa_digits($r['updated_count'])).'</td><td>'.e(fa_digits($r['unchanged_count'])).'</td><td>'.e(fa_digits($r['invalid_count'])).'</td><td>'.e(fa_digits($r['duplicate_count'])).'</td></tr>';
        echo '</tbody></table></div></section>';
    }
}
