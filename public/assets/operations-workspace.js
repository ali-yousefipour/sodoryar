document.addEventListener('change', event => {
  const input = event.target;
  if (!(input instanceof HTMLInputElement) || input.type !== 'file' || !input.closest('.sy-import-form')) return;
  const name = input.closest('.sy-import-file')?.querySelector('[data-file-name]');
  if (name) name.textContent = input.files?.[0]?.name || 'فایلی انتخاب نشده است';
});

document.addEventListener('submit', event => {
  const form = event.target;
  if (!(form instanceof HTMLFormElement) || !form.matches('.sy-import-form')) return;
  if (form.dataset.submitting === 'true') {
    event.preventDefault();
    return;
  }
  form.dataset.submitting = 'true';
  const button = form.querySelector('.sy-import-submit');
  const status = form.querySelector('.sy-import-feedback');
  if (button) {
    button.disabled = true;
    button.textContent = 'در حال ارسال فایل…';
  }
  if (status) status.textContent = 'فایل برای اعتبارسنجی امن در حال ارسال است.';
});

window.addEventListener('pageshow', () => {
  document.querySelectorAll('.sy-import-form[data-submitting="true"]').forEach(form => {
    delete form.dataset.submitting;
    const button = form.querySelector('.sy-import-submit');
    const status = form.querySelector('.sy-import-feedback');
    if (button) {
      button.disabled = false;
      button.textContent = 'بارگذاری و ادامه';
    }
    if (status) status.textContent = '';
  });
});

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

