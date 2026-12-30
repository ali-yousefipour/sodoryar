<?php
declare(strict_types=1);
function sms_settings_post(string $action): never {
    require_permission('sms.settings.manage');
    $tenant=tenant_id();
    if(!sms_settings_ready())throw new RuntimeException('ابتدا مهاجرت ۰۳۹ را اجرا کنید.');
    if($action==='save'){sms_settings_save($tenant,(int)user()['id'],$_POST);redirect('sms_settings','تنظیمات پیامک شرکت ذخیره شد.');}
    if($action==='save_budget'){sms_budget_save($tenant,(int)user()['id'],$_POST);redirect('sms_settings','سیاست سقف هزینه ذخیره شد.');}
    if($action==='check'){
        $ok=sms_settings_check($tenant);
        if(!$ok)throw new RuntimeException('احراز اتصال تأیید نشد. مشخصات ورود، شماره خط و TLS سرور را بررسی کنید.');
        redirect('sms_settings','اتصال و اطلاعات حساب از وب‌سرویس تأیید شد.');
    }
    throw new RuntimeException('عملیات تنظیمات پیامک معتبر نیست.');
}
function render_sms_settings(?int $tenant): void {
    require_permission('sms.settings.view');
    echo '<link rel="stylesheet" href="assets/sms-center.css?v='.e((string)filemtime(SODORYAR_APP_ROOT.'/assets/sms-center.css')).'">';
    echo '<section class="card"><h1>تنظیمات وب‌سرویس پیامک</h1><p class="muted">حساب مستقل شرکت در وب‌سرویس نگین / الماس؛ مشخصات ورود در پاسخ صفحه نمایش داده نمی‌شوند.</p></section>';
    if(!sms_settings_ready()){echo '<div class="alert error">ابتدا مهاجرت ۰۳۹ اجرا شود.</div>';return;}
    $labels=['unchecked'=>'بررسی‌نشده','checking'=>'در حال بررسی','verified'=>'تأییدشده','failed'=>'تأییدنشده'];
    if($tenant===null){
        if(!is_super())return;
        echo '<section class="card"><h2>وضعیت اتصال شرکت‌ها</h2><div class="table-wrap"><table><thead><tr><th>شرکت</th><th>سرویس</th><th>اتصال</th><th>آخرین آزمون</th></tr></thead><tbody>';
        foreach(query('SELECT c.name,s.enabled,s.connection_status,s.last_check_at FROM companies c LEFT JOIN company_sms_settings s ON s.company_id=c.id WHERE c.is_active=1 ORDER BY c.name LIMIT 500')->fetchAll() as $r){
            echo '<tr><td>'.e($r['name']).'</td><td>'.e($r['enabled']===null?'تنظیم نشده':((int)$r['enabled']===1?'فعال':'غیرفعال')).'</td><td>'.e($labels[$r['connection_status']]??'—').'</td><td>'.e(jalali_datetime($r['last_check_at'])).'</td></tr>';
        }
        echo '</tbody></table></div><p class="muted">برای مدیریت حساب، شرکت موردنظر را در داشبورد مدیریت کل انتخاب کنید.</p></section>';return;
    }
    $s=sms_settings_public($tenant);
    echo '<section class="card"><h2>وضعیت حساب شرکت</h2><div class="stats"><article class="stat"><span>سرویس</span><b>'.($s&&(int)$s['enabled']===1?'فعال':'غیرفعال').'</b></article><article class="stat"><span>اتصال</span><b>'.e($labels[$s['connection_status']??'unchecked']).'</b></article><article class="stat"><span>اعتبار گزارش‌شده (ریال)</span><b>'.e(!isset($s['credit_rial'])?'—':fa_digits((string)$s['credit_rial'])).'</b></article></div><p>خط اعلام‌شده توسط ارائه‌دهنده: '.e(fa_digits((string)($s['provider_line']??'—'))).' | آخرین آزمون: '.e(jalali_datetime($s['last_check_at']??null)).'</p></section>';
    $workerEnabled=config('SMS_WORKER_ENABLED','0')==='1';
    echo '<section class="card sy-sms-worker-card"><h2>پردازش صف ارسال</h2><p><strong class="'.($workerEnabled?'is-ready':'is-warning').'">'.($workerEnabled?'پردازشگر در تنظیمات فعال است':'پردازشگر ارسال غیرفعال است').'</strong></p><p class="muted">ارسال‌های در انتظار فقط با اجرای منظم worker خط فرمان از هاست انجام می‌شوند. مسیر اجرا: <code>_private/src/sms_worker_cli.php</code>. زمان‌بند را با فاصله یک دقیقه و بدون اجرای هم‌زمان تنظیم کنید؛ سپس SMS_WORKER_ENABLED را در فایل محیطی خصوصی روی ۱ قرار دهید. این تنظیم به‌صورت خودکار زمان‌بند هاست را ایجاد نمی‌کند.</p></section>';
    if(!can('sms.settings.manage'))return;
    echo '<section class="card"><h2>پیکربندی حساب مستقل</h2><form method="post" class="form-grid">'.csrf_field().'<input type="hidden" name="action" value="save"><label>ارائه‌دهنده<input value="نگین / الماس" readonly></label><label>نام کاربری جدید<input name="username" autocomplete="off" dir="ltr" maxlength="256"'.($s?'':' required').'></label><label>رمز جدید<input type="password" name="password" autocomplete="new-password" maxlength="512"'.($s?'':' required').'></label><label>شماره خط مورد انتظار (اختیاری)<input name="expected_line" dir="ltr" inputmode="tel" maxlength="33" value="'.e($s['expected_line']??'').'"></label><label class="choice"><input type="checkbox" name="enabled" value="1"'.($s&&(int)$s['enabled']===1?' checked':'').'> سرویس فعال باشد</label><p class="wide muted">نام کاربری و رمز را برای حفظ اطلاعات موجود خالی بگذارید. خط واقعی را حساب وب‌سرویس تعیین می‌کند.</p><div class="wide"><button>ذخیره تنظیمات پیامک</button></div></form>';
    if($s && (int)$s['enabled']===1 && $s['connection_status']==='verified')echo '<p><a class="button-link secondary" href="?page=sms_center&amp;tab=test">ارسال پیامک آزمایشی</a></p>';
    if($s)echo '<form method="post">'.csrf_field().'<input type="hidden" name="action" value="check"><button class="secondary">آزمون اتصال و دریافت اعتبار</button></form>';
    if($s&&sms_budget_ready()){
        $budget=sms_budget_get($tenant);
        echo '</section><section class="card"><h2>کنترل اعتبار و سقف برآورد هزینه</h2><p>تعرفه واقعی باید از قرارداد نگین تأیید شود. مبلغ حداکثری به‌ازای هر بخش را با مالیات و هزینه احتمالی وارد کنید. با فعال‌سازی، صف و اعتبار قبل از ارسال کنترل می‌شود. تغییر سیاست، پیش‌نمایش و ارسال‌های قدیمی را نامعتبر می‌کند.</p><form method="post" class="form-grid">'.csrf_field().'<input type="hidden" name="action" value="save_budget"><label>حداکثر هزینه هر بخش (ریال)<input name="segment_ceiling_rial" required inputmode="numeric" value="'.e(fa_digits($budget['segment_ceiling_rial']??'')).'"></label><label>سقف روزانه (ریال)<input name="daily_ceiling_rial" required inputmode="numeric" value="'.e(fa_digits($budget['daily_ceiling_rial']??'')).'"></label><label class="choice"><input type="checkbox" name="budget_enabled" value="1" '.(!empty($budget['enabled'])?'checked':'').'>فعال</label><label class="choice"><input type="checkbox" name="confirm_rial" value="1">واحد اعتبار ارائه‌دهنده و تعرفه حداکثری به ریال تأیید شده است.</label><button>ذخیره سیاست هزینه</button></form>';
    }
    echo '</section>';
}
