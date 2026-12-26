'use strict';
importScripts('source-parser.js');

const REVIEW_KEY = 'pending-driver-review';
const FLOW_PREFIX = 'invoice-flow:';
const FLOW_TTL_MS = 30 * 60 * 1000;
const SODORYAR_ORIGIN = 'https://taxiranico.ir';

chrome.storage.session.setAccessLevel({ accessLevel: 'TRUSTED_CONTEXTS' });

function extensionPage(sender) {
  return sender.id === chrome.runtime.id &&
    typeof sender.url === 'string' && sender.url.startsWith(chrome.runtime.getURL('/'));
}

function validFields(input) {
  const nationalCode = SodoryarSourceParser.asciiDigits(input?.nationalCode || '').trim();
  const driverName = String(input?.driverName || '').trim().slice(0, 180);
  if (!SodoryarSourceParser.validIranianNationalCode(nationalCode)) return null;
  return { nationalCode, driverName };
}

async function getReview() {
  const stored = await chrome.storage.session.get(REVIEW_KEY);
  const review = stored[REVIEW_KEY];
  if (!review || Date.now() - review.createdAt > FLOW_TTL_MS) {
    await chrome.storage.session.remove(REVIEW_KEY);
    return null;
  }
  return review;
}

chrome.action.onClicked.addListener(async tab => {
  if (!Number.isInteger(tab.id)) return;
  // Start page selection before the panel takes focus, then open the panel in
  // the same toolbar gesture before awaiting either extension API.
  const selectionRead = chrome.scripting.executeScript({
    target: { tabId: tab.id, frameIds: [0] },
    func: () => String(window.getSelection()?.toString() || '').slice(0, 4000)
  }).catch(() => null);
  const panelOpen = chrome.sidePanel.open({ tabId: tab.id }).catch(() => undefined);
  let fields = { nationalCode: '', driverName: '' };
  let readError = '';
  const result = await selectionRead;
  if (result) {
    fields = SodoryarSourceParser.parseVisibleSelection(result[0]?.result || '');
  } else {
    readError = 'از این صفحه خواندن انتخاب ممکن نیست؛ نام و کد ملی را دستی وارد کنید.';
  }
  await chrome.storage.session.set({
    [REVIEW_KEY]: { fields, readError, createdAt: Date.now() }
  });
  await panelOpen;
});

chrome.runtime.onMessage.addListener((message, sender, sendResponse) => {
  if (message?.type === 'GET_DRIVER_REVIEW' && extensionPage(sender)) {
    getReview().then(sendResponse).catch(() => sendResponse(null));
    return true;
  }
  if (message?.type === 'CLEAR_DRIVER_REVIEW' && extensionPage(sender)) {
    chrome.storage.session.remove(REVIEW_KEY).then(() => sendResponse({ cleared: true }));
    return true;
  }
  if (message?.type === 'OPEN_INVOICE_TAB' && extensionPage(sender)) {
    const fields = validFields(message.fields);
    if (!fields) {
      sendResponse({ opened: false, error: 'کد ملی ده‌رقمی معتبر وارد کنید.' });
      return;
    }
    let createdTabId;
    (async () => {
      const tab = await chrome.tabs.create({ url: 'about:blank', active: true });
      createdTabId = tab.id;
      await chrome.storage.session.set({
        [FLOW_PREFIX + tab.id]: { fields, createdAt: Date.now() }
      });
      await chrome.storage.session.remove(REVIEW_KEY);
      await chrome.tabs.update(tab.id, { url: SODORYAR_ORIGIN + '/?page=invoices' });
      sendResponse({ opened: true, tabId: tab.id });
    })().catch(async () => {
      if (Number.isInteger(createdTabId)) {
        await chrome.storage.session.remove(FLOW_PREFIX + createdTabId).catch(() => undefined);
        await chrome.tabs.remove(createdTabId).catch(() => undefined);
      }
      sendResponse({ opened: false, error: 'بازکردن تب صدوریار ناموفق بود. دوباره تلاش کنید.' });
    });
    return true;
  }
  if (message?.type === 'GET_INVOICE_FLOW' && Number.isInteger(sender.tab?.id)) {
    let allowedPage = false;
    try {
      const current = new URL(sender.url || '');
      allowedPage = current.origin === SODORYAR_ORIGIN && current.searchParams.get('page') === 'invoices';
    } catch { /* Invalid sender URL: deny. */ }
    if (!allowedPage) {
      sendResponse(null);
      return;
    }
    const key = FLOW_PREFIX + sender.tab.id;
    chrome.storage.session.get(key).then(async stored => {
      const flow = stored[key];
      await chrome.storage.session.remove(key);
      sendResponse(flow && Date.now() - flow.createdAt <= FLOW_TTL_MS ? flow.fields : null);
    }).catch(() => sendResponse(null));
    return true;
  }
  if (message?.type === 'CANCEL_INVOICE_FLOW' && Number.isInteger(sender.tab?.id)) {
    chrome.storage.session.remove(FLOW_PREFIX + sender.tab.id).then(() => sendResponse({ cleared: true }));
    return true;
  }
});

chrome.tabs.onUpdated.addListener(async (tabId, changeInfo, tab) => {
  const key = FLOW_PREFIX + tabId;
  const stored = await chrome.storage.session.get(key);
  const flow = stored[key];
  if (!flow) return;
  if (Date.now() - flow.createdAt > FLOW_TTL_MS) {
    await chrome.storage.session.remove(key);
    return;
  }
  const urlText = changeInfo.url || tab.url || '';
  let current;
  try { current = new URL(urlText); } catch { return; }
  if (current.origin !== SODORYAR_ORIGIN) {
    if (urlText !== 'about:blank') await chrome.storage.session.remove(key);
    return;
  }
  const page = current.searchParams.get('page');
  if (page === 'login' || page === 'invoices') return;
  if (page === 'dashboard' || !page) {
    await chrome.tabs.update(tabId, { url: SODORYAR_ORIGIN + '/?page=invoices' });
    return;
  }
  await chrome.storage.session.remove(key);
});

chrome.tabs.onRemoved.addListener(tabId => {
  chrome.storage.session.remove(FLOW_PREFIX + tabId);
});
