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
