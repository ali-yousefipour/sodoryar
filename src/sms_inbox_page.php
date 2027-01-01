<?php
declare(strict_types=1);
function render_sms_inbox(int $tenant): void {
    require_admin();
    require_permission('sms.settings.manage');
    if(!appointment_intake_ready()){echo '<p class="alert">ابتدا مهاجرت ۰۶۵ را اجرا کنید.</p>';return;}
    $enabled=config('SMS_INBOX_ENABLED','0')==='1';
    $state=[];foreach(query("SELECT setting_key,setting_value FROM app_settings WHERE company_id=? AND setting_key IN ('sms_inbox_worker_state','sms_inbox_last_poll','sms_inbox_last_count')",[$tenant])->fetchAll() as $entry)$state[$entry['setting_key']]=$entry['setting_value'];
    $last=(int)($state['sms_inbox_last_poll']??0);$health=(string)($state['sms_inbox_worker_state']??'');
    echo '<section class="card"><h2>وضعیت پردازشگر دریافت</h2><p>'.($enabled?'مجوز دریافت در تنظیمات فعال است؛ اجرای زمان‌بند جداگانه لازم است.':'مجوز دریافت در تنظیمات غیرفعال است.').'</p><p>آخرین تلاش: '.($last?e(fa_digits(date('Y-m-d H:i',$last))):'هنوز اجرا نشده').'</p><p>'.($health==='error'?'دریافت یا پردازش قبلی کامل نشد؛ صندوق سرویس‌دهنده و پیام‌های محلی را بررسی کنید.':($last&&time()-$last>180?'پردازشگر بیش از سه دقیقه اجرا نشده؛ زمان‌بند هاست را بررسی کنید.':($health==='ok'?'اجرای قبلی کامل شد.':'در انتظار اجرای تأییدشده'))).'</p></section>';
    echo '<section class="card"><h2>صندوق ورودی و نوبت پیامکی</h2><p>'.($enabled?'دریافت پیامک فعال است.':'دریافت پیامک در هاست غیرفعال است؛ SMS_INBOX_ENABLED و زمان‌بند خصوصی باید تنظیم شوند.').'</p><p>متن پیامک فقط عدد خدمت باشد. کد هر خدمت و شعبه را در تنظیمات نوبت‌دهی تعیین کنید. این بخش پیامک خروجی ارسال نمی‌کند.</p><form method="post">'.csrf_field().'<input type="hidden" name="action" value="inbox_receive"><button'.(!$enabled?' disabled':'').'>دریافت از صندوق سرویس‌دهنده</button></form><p>دریافت ممکن است پیام را در پنل سرویس‌دهنده خوانده‌شده کند. در نتیجهٔ نامشخص، ابتدا صندوق سرویس‌دهنده و وضعیت محلی را بررسی کنید.</p></section>';
    $branches=branch_choices($tenant,(int)user()['id']);$ids=array_map(static fn($b)=>(int)$b['id'],$branches);
    if(!$ids){echo '<p>شعبهٔ مجاز فعالی وجود ندارد.</p>';return;}
    $params=[$tenant,...$ids];$marks=implode(',',array_fill(0,count($ids),'?'));
    $rows=query('SELECT id,branch_id,appointment_id,sender,message_text,status,status_reason,imported_at FROM sms_inbox_messages WHERE company_id=? AND (branch_id IS NULL OR branch_id IN ('.$marks.')) ORDER BY id DESC LIMIT 100',$params)->fetchAll();
    $labels=['pending'=>'در انتظار پردازش','issued'=>'نوبت صادر شد','invalid'=>'متن نامعتبر','unmatched'=>'کد خدمت نامشخص','review'=>'نیازمند بررسی'];
    foreach($rows as $row){echo '<section class="card"><h3>پیام ورودی '.fa_digits((string)$row['id']).'</h3><p>از '.e($row['sender']).' · '.e($row['imported_at']).'</p><p>'.e($row['message_text']).'</p><strong>'.e($labels[$row['status']]??'نامشخص').'</strong><p>'.e($row['status_reason']).'</p>';
        if(!$row['appointment_id']){echo '<form method="post" class="form-grid">'.csrf_field().'<input type="hidden" name="action" value="inbox_confirm"><input type="hidden" name="message_id" value="'.(int)$row['id'].'"><label>خدمت و شعبه<select name="route" required><option value="">انتخاب خدمت و شعبه…</option>';
            $routes=query('SELECT r.branch_id,r.service_id,s.title,b.name FROM appointment_sms_routes r JOIN appointment_services s ON s.id=r.service_id AND s.company_id=r.company_id AND s.branch_id=r.branch_id JOIN branches b ON b.id=r.branch_id AND b.company_id=r.company_id WHERE r.company_id=? AND r.branch_id IN ('.$marks.') AND r.is_active=1 ORDER BY b.name,s.title',$params)->fetchAll();
            foreach($routes as $r)echo '<option value="'.(int)$r['branch_id'].':'.(int)$r['service_id'].'">'.e($r['name'].' · '.$r['title']).'</option>';
            echo '</select></label><button>تأیید و صدور نوبت</button></form>';
        }echo '</section>';
    }
}
function sms_inbox_post(int $tenant,string $action): bool {
    require_admin();
    require_permission('sms.settings.manage');
    if(!appointment_intake_ready())throw new RuntimeException('ابتدا مهاجرت ۰۶۵ را اجرا کنید.');
    if($action==='inbox_receive'){sms_inbox_receive($tenant);return true;}
    if($action==='inbox_confirm'){
        if(!preg_match('/^([1-9][0-9]*):([1-9][0-9]*)$/D',(string)($_POST['route']??''),$m))throw new RuntimeException('خدمت و شعبه را انتخاب کنید.');
        $branch=appointment_scope($tenant,$m[1]);$id=(int)($_POST['message_id']??0);sms_inbox_process($tenant,$id,$branch,(int)$m[2]);audit('appointment.sms.confirm',json_encode(['branch_id'=>$branch,'record_id'=>$id],JSON_THROW_ON_ERROR),$tenant);return true;
    }
    return false;
}
