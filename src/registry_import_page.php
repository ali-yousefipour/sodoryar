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
        if(config('REGISTRY_IMPORT_WORKER_ENABLED','0')==='1'){$id=registry_queue_submit('drivers',$p);registry_mapping_preview_delete($p);unset($_SESSION['registry_import_preview']);registry_import_result_redirect('drivers',$id,true);}
        $job=registry_import_apply($p);registry_mapping_preview_delete($p);unset($_SESSION['registry_import_preview']);
        registry_import_result_redirect('drivers',$job,false);
    }
    throw new RuntimeException('عملیات ایمپورت نامعتبر است.');
}
function registry_import_result_redirect(string $kind,int $jobId,bool $queued):never {
    $_SESSION['registry_import_result']=['kind'=>$kind,'job_id'=>$jobId,'queued'=>$queued,'expires'=>time()+300];
    $target=$kind==='drivers'?'?page=registry_import':'?page=registry_reference&kind='.rawurlencode($kind);
    header('Location: '.$target);exit;
}
function registry_import_take_result(string $kind):?array {
    $result=$_SESSION['registry_import_result']??null;unset($_SESSION['registry_import_result']);
    if(!is_array($result)||($result['kind']??null)!==$kind||(int)($result['expires']??0)<time())return null;
    return $result;
}
function registry_import_completion_notice(?array $result):void {
    if(!$result)return;
    $title=!empty($result['queued'])?'درخواست در صف پردازش ثبت شد':'به‌روزرسانی با موفقیت ثبت شد';
    echo '<section class="card sy-import-completion" role="status"><div><strong>'.e($title).'</strong><p>شماره عملیات: '.e(fa_digits((string)$result['job_id'])).(!empty($result['queued'])?' — وضعیت ادامه کار را در بخش صف پیگیری کنید.':' — نتیجه در سابقه بانک ثبت شد.').'</p></div></section>';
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
function registry_import_kinds():array {
    return ['drivers'=>'بانک اطلاعات تاکسیرانان']+REGISTRY_REFERENCE_LABELS;
}
function registry_import_stepper(int $current):void {
    $steps=['انتخاب بانک و فایل','تطبیق ستون‌ها','اعتبارسنجی','پیش‌نمایش تغییرات','تأیید نهایی','نتیجه پردازش'];
    echo '<nav class="sy-import-progress" aria-label="مراحل ورود اطلاعات"><ol>';
    foreach($steps as $index=>$label){$number=$index+1;$state=$number===$current?'current':($number<$current?'complete':'upcoming');echo '<li class="sy-import-step is-'.e($state).'"'.($number===$current?' aria-current="step"':'').'><span class="sy-import-step__number">'.e(fa_digits((string)$number)).'</span><span class="sy-import-step__label">'.e($label).'</span></li>';}
    echo '</ol></nav>';
}
function registry_import_upload_form(string $kind,bool $hubRow=true):void {
    $labels=registry_import_kinds();if(!isset($labels[$kind]))throw new InvalidArgumentException('نوع اطلاعات نامعتبر است.');
    $isDriver=$kind==='drivers';$label=$labels[$kind];$template=$isDriver?'?page=registry_import&amp;export=template':'?page=registry_reference&amp;kind='.e($kind).'&amp;export=template';
    $target=$isDriver?'?page=registry_import':'?page=registry_reference&amp;kind='.e($kind);
    $description=match($kind){'drivers'=>'به‌روزرسانی بانک مشترک تاکسیرانان','vehicles'=>'پلاک، VIN، شماره شاسی و مشخصات خودرو','taxi_license'=>'شماره هوشمند، مشخصات دارنده و تاریخ‌های پروانه','operation_license'=>'کد بهره‌برداری، راننده، خودرو و بازه اعتبار','insurance'=>'شماره و تاریخ اعتبار بیمه‌نامه','inspection'=>'شماره و تاریخ اعتبار معاینه فنی',default=>'بارگذاری فایل اطلاعات مرجع'};
    static $referenceReady=null;
    if(!$isDriver&&$referenceReady===null)$referenceReady=registry_reference_ready();
    if(!$isDriver&&!$referenceReady){
        echo '<div class="sy-import-row-form is-blocked"><div class="sy-import-row__dataset"><strong>'.e($label).'</strong><small>'.e($description).'</small></div><p class="sy-import-row__blocked" role="status">پس از اجرای مهاجرت ۰۴۲ فعال می‌شود.</p></div>';return;
    }
    if(!can('imports.execute')){
        $href=$isDriver?'?page=registry_import#driverImportStatus':'?page=registry_reference&amp;kind='.e($kind);
        echo '<div class="sy-import-row-form is-view-only"><div class="sy-import-row__dataset"><strong>'.e($label).'</strong><small>'.e($description).'</small></div><a class="button-link secondary" href="'.$href.'">مشاهده سابقه</a></div>';return;
    }
    echo '<form class="sy-import-row-form sy-import-form" method="post" action="'.$target.'" enctype="multipart/form-data">';
    echo csrf_field().'<input type="hidden" name="action" value="preview">';if(!$isDriver)echo '<input type="hidden" name="kind" value="'.e($kind).'">';
    if($hubRow)echo '<div class="sy-import-row__dataset"><strong>'.e($label).'</strong><small>'.e($description).'</small><a class="sy-import-template" href="'.$template.'">دریافت قالب نمونه</a></div>';
    else echo '<div class="sy-import-row__dataset"><strong>بارگذاری فایل</strong><small>فایل اکسل یا CSV را همراه با تاریخ مرجع انتخاب کنید.</small><a class="sy-import-template" href="'.$template.'">دریافت قالب نمونه</a></div>';
    echo '<label class="sy-import-reference">تاریخ مرجع این بارگذاری<input name="reference_date" placeholder="۱۴۰۵/۰۹/۲۵" inputmode="numeric" maxlength="10" required></label>';
    echo '<label class="sy-import-file"><span class="sy-import-file__button">انتخاب فایل اکسل</span><input class="sy-import-file__input" type="file" name="registry_file" accept=".xlsx,.csv" required><span class="sy-import-file__name" data-file-name>فایلی انتخاب نشده است</span></label>';
    echo '<button class="sy-import-submit" type="submit">بررسی فایل</button><span class="sy-import-feedback" aria-live="polite"></span><div class="sy-import-loader" data-import-loader hidden role="status" aria-live="polite"><span class="sy-import-loader__spinner" aria-hidden="true"></span><div><strong data-import-loader-title>در حال ارسال فایل</strong><small data-import-loader-detail></small><progress data-import-loader-progress max="100" value="0" aria-label="پیشرفت ارسال فایل"></progress></div></div></form>';
}
function registry_import_upload_hub():void {
    $sources=[
        'taxi_license'=>['title'=>'۱. پروانه‌های تاکسیرانی','icon'=>'پ','hint'=>'فایل «گزارش پروانه‌های تاکسیرانی»'],
        'operation_license'=>['title'=>'۲. پروانه‌های بهره‌برداری','icon'=>'ب','hint'=>'فایل «گزارش پروانه‌های بهره‌برداری»'],
        'vehicles'=>['title'=>'۳. خودرو و مدارک وابسته','icon'=>'خ','hint'=>'فایل «گزارش خودروها»؛ شامل اطلاعات بیمه و معاینه فنی'],
    ];
    echo '<section class="card sy-import-hub"><div class="sy-import-hub__heading"><div><h2>ورود اطلاعات از سه گزارش سامانه جامع تاکسیرانی</h2><p>هر گزارش را در کارت مربوط به خودش بارگذاری کنید. ستون‌ها به‌صورت خودکار تشخیص داده می‌شوند و پیش از ثبت، تعداد ردیف‌ها و تغییرات را می‌بینید.</p></div><span class="sy-import-limit">حداکثر '.e(fa_digits(registry_import_row_limit())).' ردیف در هر فایل</span></div><div class="sy-import-source-grid">';
    foreach($sources as $kind=>$source){
        echo '<article class="sy-import-source-card"><div class="sy-import-source-card__heading"><span class="sy-import-source-card__icon" aria-hidden="true">'.e($source['icon']).'</span><div><h3>'.e($source['title']).'</h3><p>'.e($source['hint']).'</p></div></div>';
        registry_import_upload_form($kind);
        if($kind==='vehicles')echo '<div class="sy-import-related"><strong>بیمه و معاینه فنی</strong><p>در همین فایل ستون‌های شماره و اعتبار بیمه‌نامه و معاینه فنی وجود دارد. برای ثبت آن‌ها در بانک مستقل هر مدرک، همان فایل را یک‌بار دیگر در مرحله مربوطه انتخاب کنید:</p><nav aria-label="ورود مدارک خودرو"><a href="?page=registry_reference&amp;kind=insurance">ورود بیمه‌نامه</a><a href="?page=registry_reference&amp;kind=inspection">ورود معاینه فنی</a></nav></div>';
        echo '</article>';
    }
    echo '</div><p class="sy-import-security-note">اطلاعات ابتدا اعتبارسنجی و پیش‌نمایش می‌شود؛ تا زمان تأیید نهایی، هیچ ردیفی در بانک ثبت نمی‌شود.</p><details class="sy-import-other"><summary>ورود بانک مشترک تاکسیرانان و مشاهده سایر انواع فایل</summary><div class="sy-import-list">';
    registry_import_upload_form('drivers');
    echo '<div class="sy-import-other__links"><a href="?page=registry_reference&amp;kind=insurance">بارگذاری بیمه</a><a href="?page=registry_reference&amp;kind=inspection">بارگذاری معاینه فنی</a></div></div></details></section>';
}
function render_registry_import(): void {
    require_permission('imports.view');
    echo '<section class="card sy-module-heading"><div><h1>ورود و به‌روزرسانی اطلاعات</h1><p class="muted">مرکز ورود کنترل‌شدهٔ پروانه‌ها، خودروها و مدارک وابسته از گزارش‌های سامانه جامع تاکسیرانی</p></div></section>';
    if(!registry_import_ready()){echo '<div class="alert error" role="alert">زیرساخت پایگاه داده آماده نیست؛ مهاجرت ۰۳۸ لازم است.</div>';return;}
    registry_mapping_cleanup_expired();
    $mapping=registry_mapping_current('drivers');
    $p=registry_mapping_preview_current($_SESSION['registry_import_preview']??null,'drivers');
    if(!$p)unset($_SESSION['registry_import_preview']);
    $result=registry_import_take_result('drivers');
    if($mapping||$p||$result)registry_import_stepper($result?6:($mapping?2:4));
    registry_import_completion_notice($result);
    $last=query('SELECT j.*,c.name company_name,u.full_name actor_name FROM registry_import_state s JOIN registry_import_jobs j ON j.id=s.last_job_id LEFT JOIN companies c ON c.id=j.company_id LEFT JOIN users u ON u.id=j.actor_id WHERE s.dataset=?',['drivers'])->fetch();
    if(can('imports.execute')){
        if($mapping){echo '<section class="card sy-import-selected"><h2>بانک انتخاب‌شده: تاکسیرانان</h2><p>برای تغییر بانک، این مرحله را لغو کنید و از فهرست بانک‌ها انتخاب تازه‌ای انجام دهید.</p></section>';registry_mapping_panel('drivers');}
        elseif(!$p){registry_import_upload_hub();}
        else{
            echo '<section class="card sy-import-preview"><h2>۴. پیش‌نمایش تغییرات بانک تاکسیرانان</h2><p>تاریخ مرجع: '.e(jalali_datetime($p['reference'],true)).'</p><div class="stats">';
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
    }else{registry_import_upload_hub();}
    echo '<section class="card sy-import-latest" id="driverImportStatus"><h2>آخرین به‌روزرسانی بانک تاکسیرانان</h2>';
    if(!$last)echo '<p class="muted">هنوز ایمپورتی از این مرکز ثبت نشده است.</p>';
    else{
        echo '<p class="sy-import-latest__meta">'.e(jalali_datetime($last['created_at'])).' <span>شرکت: '.e($last['company_name']??'مدیریت کل').'</span><span>کاربر: '.e($last['actor_name']??'—').'</span><span>تاریخ مرجع: '.e(jalali_datetime($last['reference_date'],true)).'</span></p><div class="stats">';
        foreach(['processed'=>'پردازش‌شده','inserted_count'=>'جدید','updated_count'=>'به‌روزرسانی','unchanged_count'=>'بدون تغییر','invalid_count'=>'نامعتبر','duplicate_count'=>'تکراری'] as $f=>$label)echo '<article class="stat"><span>'.e($label).'</span><b>'.e(fa_digits($last[$f])).'</b></article>';
        echo '</div>';
    }
    echo '</section>';
    registry_reversal_panel('drivers',$last?:null);
    registry_queue_panel('drivers');
    if(can('imports.history.view')){
        $ctx=registry_import_context();
        $where=is_super()?'':' WHERE j.company_id=?';
        $rows=query('SELECT j.id,j.reference_date,j.created_at,j.processed,j.inserted_count,j.updated_count,j.unchanged_count,j.invalid_count,j.duplicate_count,c.name company_name,u.full_name actor_name FROM registry_import_jobs j LEFT JOIN companies c ON c.id=j.company_id LEFT JOIN users u ON u.id=j.actor_id'.$where.' ORDER BY j.id DESC LIMIT 100',is_super()?[]:[$ctx['company']])->fetchAll();
        echo '<section class="card"><h2>سوابق ایمپورت</h2><div class="table-wrap"><table><thead><tr><th>عملیات</th><th>شرکت</th><th>کاربر</th><th>زمان</th><th>تاریخ مرجع</th><th>پردازش</th><th>جدید</th><th>تغییر</th><th>بدون تغییر</th><th>نامعتبر</th><th>تکراری</th></tr></thead><tbody>';
        foreach($rows as $r)echo '<tr><td>'.e(fa_digits($r['id'])).'</td><td>'.e($r['company_name']??'مدیریت کل').'</td><td>'.e($r['actor_name']??'—').'</td><td>'.e(jalali_datetime($r['created_at'])).'</td><td>'.e(jalali_datetime($r['reference_date'],true)).'</td><td>'.e(fa_digits($r['processed'])).'</td><td>'.e(fa_digits($r['inserted_count'])).'</td><td>'.e(fa_digits($r['updated_count'])).'</td><td>'.e(fa_digits($r['unchanged_count'])).'</td><td>'.e(fa_digits($r['invalid_count'])).'</td><td>'.e(fa_digits($r['duplicate_count'])).'</td></tr>';
        echo '</tbody></table></div></section>';
    }
}
