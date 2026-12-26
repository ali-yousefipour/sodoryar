'use strict';

chrome.runtime.sendMessage({ type: 'GET_INVOICE_FLOW' }).then(fields => {
  if (!fields) return;
  const openButton = document.getElementById('invoiceWizardOpen');
  const input = document.querySelector('#invoiceCreateForm input[name="driver_national_code"]');
  if (!openButton || !input) {
    chrome.runtime.sendMessage({ type: 'CANCEL_INVOICE_FLOW' });
    return;
  }

  // Open the existing accessible invoice wizard and let its own lookup logic run.
  openButton.click();
  if (fields.driverName) {
    const sourceName = document.createElement('p');
    sourceName.className = 'sodoryar-driver-source-note';
    sourceName.setAttribute('role', 'note');
    sourceName.textContent = 'نام خوانده‌شده در مبدأ: ' + fields.driverName;
    input.closest('.invoice-driver-wrap')?.append(sourceName);

    const manualDialog = document.getElementById('invoiceDriverCreate');
    if (manualDialog) {
      const observer = new MutationObserver(() => {
        if (!manualDialog.open) return;
        const parts = fields.driverName.trim().split(/\s+/).filter(Boolean);
        const firstName = parts.length > 1 ? parts.slice(0, -1).join(' ') : (parts[0] || '');
        const lastName = parts.length > 1 ? parts[parts.length - 1] : '';
        const firstField = manualDialog.querySelector('[name="new_driver[first_name]"]');
        const lastField = manualDialog.querySelector('[name="new_driver[last_name]"]');
        if (firstField && !firstField.value) firstField.value = firstName;
        if (lastField && !lastField.value) lastField.value = lastName;
        observer.disconnect();
      });
      observer.observe(manualDialog, { attributes: true, attributeFilter: ['open'] });
      setTimeout(() => observer.disconnect(), 60000);
    }
  }
  input.value = fields.nationalCode;
  input.dispatchEvent(new Event('input', { bubbles: true }));
  input.dispatchEvent(new Event('change', { bubbles: true }));
  input.focus();
  input.scrollIntoView({ block: 'center' });
  const status = document.getElementById('invoiceDriverStatus');
  if (status) status.textContent = 'کد ملی از افزونه منتقل شد؛ نتیجه جست‌وجو و نام راننده را بررسی کنید.';
});
