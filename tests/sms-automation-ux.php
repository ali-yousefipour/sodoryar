<?php
declare(strict_types=1);
/** SMS and reminder workspace contracts: progressive disclosure, recovery and responsive access. */
$root=dirname(__DIR__);
$center=(string)file_get_contents($root.'/src/sms_center_page.php');
$reminders=(string)file_get_contents($root.'/src/sms_reminders.php');
$css=(string)file_get_contents($root.'/public/assets/operations-workspace.css');
$js=(string)file_get_contents($root.'/public/assets/operations-workspace.js');
require $root.'/src/sms_reminders.php';

foreach([
    'data-sms-audience-mode',
    'data-sms-audience="manual"',
    'data-sms-audience="lines"',
    'data-sms-audience="search"',
    'maxlength="50000" inputmode="tel" autocomplete="off" dir="ltr"',
    'e($draftValue(',
    'برای چندانتخابی در رایانه Ctrl یا Command را نگه دارید؛ در موبایل گزینه‌ها را جداگانه انتخاب کنید.',
    'type="time" step="60" name="schedule_time" data-sms-schedule-time',
    'data-sms-schedule-date',
    'data-sms-schedule-time',
    'static function(string $key,string $default=',
    'aria-describedby="sms-schedule-help"',
    'برای ارسال فوری، تاریخ و ساعت را خالی بگذارید',
    'class="table-wrap sy-sms-preview-table" tabindex="0" role="region"',
    'aria-label="جدول سوابق ارسال پیامک"',
    '<th>شماره عملیات</th>',
    '<th>اقدام‌ها</th>',
] as $fragment) {
    if(!str_contains($center,$fragment))throw new RuntimeException('SMS center UX contract missing: '.$fragment);
}
foreach([
    'type="time" step="60" name="send_time" required dir="ltr"',
    'aria-describedby="sms-reminder-lines-help"',
    'data-reminder-enabled',
    'data-reminder-confirm',
    'aria-describedby="sms-reminder-confirm-help-',
    'aria-live="polite"',
] as $fragment) {
    if(!str_contains($reminders,$fragment))throw new RuntimeException('Reminder automation UX contract missing: '.$fragment);
}
if(sms_reminder_target_date('2026-12-31',7)!=='2027-01-07'
    ||sms_reminder_target_date('2026-01-02',-2)!=='2025-12-31') {
    throw new RuntimeException('Reminder date offsets must cross calendar boundaries correctly.');
}
foreach([
    '.sy-sms-nav .sy-sms-nav__link{min-height:44px}',
    '.sy-sms-history .small{min-height:44px',
    '.sy-sms-history .table-wrap:focus-visible',
    '.sy-sms-audience-field[hidden]{display:none!important}',
] as $fragment) {
    if(!str_contains($css,$fragment))throw new RuntimeException('SMS responsive style missing: '.$fragment);
}
foreach([
    'syncAudienceFields',
    'const visible = fieldMode === mode',
    'control.disabled = !visible',
    'syncReminderConfirmation',
    'confirmation.required = enabled.checked',
    'syncScheduleRequirement',
    'scheduleTime.required = scheduled',
] as $fragment) {
    if(!str_contains($js,$fragment))throw new RuntimeException('SMS interaction contract missing: '.$fragment);
}
echo "PASS: SMS audience recovery, scheduling guidance, accessible tables, and explicit automation opt-in\n";

