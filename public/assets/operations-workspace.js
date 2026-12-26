document.addEventListener('change', event => {
  const input = event.target;
  if (!(input instanceof HTMLInputElement) || input.type !== 'file' || !input.closest('.sy-import-form')) return;
  const name = input.closest('.sy-import-file')?.querySelector('[data-file-name]');
  if (name) name.textContent = input.files?.[0]?.name || 'فایلی انتخاب نشده است';
});

document.addEventListener('submit', event => {
  const form = event.target;
  if (!(form instanceof HTMLFormElement) || !form.matches('.sy-import-form, [data-import-action]')) return;
  if (event.submitter?.value === 'cancel') return;
  if (form.dataset.submitting === 'true') {
    event.preventDefault();
    return;
  }
  form.dataset.submitting = 'true';
  form.setAttribute('aria-busy', 'true');
  const button = event.submitter || form.querySelector('.sy-import-submit, .sy-import-action-submit');
  const loader = form.querySelector('[data-import-loader]');
  const title = loader?.querySelector('[data-import-loader-title]');
  const detail = loader?.querySelector('[data-import-loader-detail]');
  const progress = loader?.querySelector('[data-import-loader-progress]');
  const status = form.querySelector('.sy-import-feedback');
  const action = form.dataset.importAction || 'upload';
  const count = Number(form.dataset.importCount || 0);
  const persian = value => new Intl.NumberFormat('fa-IR').format(value);
  if (loader) loader.hidden = false;
  if (progress) progress.removeAttribute('value');
  if (title) title.textContent = action === 'mapping' ? 'در حال اعتبارسنجی فایل' : action === 'apply' ? 'در حال ثبت اطلاعات' : 'در حال ارسال و خواندن فایل';
  if (detail) {
    detail.textContent = action === 'mapping'
      ? `${persian(count)} ردیف برای بررسی آماده است.`
      : action === 'apply'
        ? `${persian(count)} ردیف جدید یا تغییریافته برای ثبت آماده است.`
        : 'در حال خواندن فایل و شناسایی تعداد ردیف‌ها؛ شمارش دقیق پس از بررسی فایل نمایش داده می‌شود.';
  }
  if (button) {
    button.disabled = true;
    if (!button.dataset.importOriginalText) button.dataset.importOriginalText = button.textContent;
    button.textContent = action === 'mapping' ? 'در حال اعتبارسنجی…' : action === 'apply' ? 'در حال ثبت…' : 'در حال ارسال فایل…';
  }
  if (status) status.textContent = 'فایل برای اعتبارسنجی امن در حال ارسال و خواندن است.';
});

window.addEventListener('pageshow', () => {
  document.querySelectorAll('.sy-import-form[data-submitting="true"], [data-import-action][data-submitting="true"]').forEach(form => {
    delete form.dataset.submitting;
    form.removeAttribute('aria-busy');
    const button = form.querySelector('.sy-import-submit');
    const status = form.querySelector('.sy-import-feedback');
    const loader = form.querySelector('[data-import-loader]');
    if (loader) loader.hidden = true;
    if (button) {
      button.disabled = false;
      button.textContent = 'بررسی فایل';
    }
    form.querySelectorAll('[data-import-original-text]').forEach(control => {
      control.disabled = false;
      control.textContent = control.dataset.importOriginalText;
      delete control.dataset.importOriginalText;
    });
    if (status) status.textContent = '';
  });
});

if (document.querySelector('[data-import-queue-active="true"]')) {
  window.setInterval(() => {
    if (!document.hidden) window.location.reload();
  }, 3000);
}

document.querySelectorAll('form').forEach(form => {
  const audienceMode = form.querySelector('[data-sms-audience-mode]');
  if (audienceMode) {
    const syncAudienceFields = () => {
      const mode = audienceMode.value;
      form.querySelectorAll('[data-sms-audience]').forEach(field => {
        const fieldMode = field.dataset.smsAudience;
        const visible = fieldMode === mode;
        field.hidden = !visible;
        field.querySelectorAll('input, select, textarea, button').forEach(control => {
          control.disabled = !visible;
        });
      });
    };
    audienceMode.addEventListener('change', syncAudienceFields);
    syncAudienceFields();
  }

  const enabled = form.querySelector('[data-reminder-enabled]');
  const confirmation = form.querySelector('[data-reminder-confirm]');
  const guidance = form.querySelector('[data-reminder-guidance]');
  if (enabled && confirmation) {
    const syncReminderConfirmation = () => {
      confirmation.required = enabled.checked;
      if (guidance) {
        guidance.textContent = enabled.checked
          ? 'برای فعال‌کردن یا حفظ این قانون، تأیید ارسال خودکار را هم انتخاب کنید.'
          : 'قانون غیرفعال می‌ماند مگر اینکه آن را فعال و ارسال خودکار را تأیید کنید.';
      }
    };
    enabled.addEventListener('change', syncReminderConfirmation);
    syncReminderConfirmation();
  }

  const scheduleDate = form.querySelector('[data-sms-schedule-date]');
  const scheduleTime = form.querySelector('[data-sms-schedule-time]');
  if (scheduleDate && scheduleTime) {
    const syncScheduleRequirement = () => {
      const scheduled = scheduleDate.value.trim() !== '' || scheduleTime.value !== '';
      scheduleDate.required = scheduled;
      scheduleTime.required = scheduled;
    };
    scheduleDate.addEventListener('input', syncScheduleRequirement);
    scheduleTime.addEventListener('input', syncScheduleRequirement);
    scheduleTime.addEventListener('change', syncScheduleRequirement);
    syncScheduleRequirement();
  }
});

