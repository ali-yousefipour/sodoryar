(function (root) {
  'use strict';

  const digitMap = { '۰':'0','۱':'1','۲':'2','۳':'3','۴':'4','۵':'5','۶':'6','۷':'7','۸':'8','۹':'9',
    '٠':'0','١':'1','٢':'2','٣':'3','٤':'4','٥':'5','٦':'6','٧':'7','٨':'8','٩':'9' };

  function asciiDigits(value) {
    return String(value ?? '').replace(/[۰-۹٠-٩]/g, digit => digitMap[digit]);
  }

  function validIranianNationalCode(value) {
    const code = asciiDigits(value).trim();
    if (!/^\d{10}$/.test(code) || /^(\d)\1{9}$/.test(code)) return false;
    const check = Number(code[9]);
    let sum = 0;
    for (let i = 0; i < 9; i++) sum += Number(code[i]) * (10 - i);
    const remainder = sum % 11;
    return remainder < 2 ? check === remainder : check === 11 - remainder;
  }

  function parseVisibleSelection(selection) {
    const text = String(selection ?? '').trim();
    const candidates = asciiDigits(text).match(/(?<!\d)\d{10}(?!\d)/g) || [];
    const nationalCode = candidates.find(validIranianNationalCode) || '';
    const nameMatch = text.match(/(?:نام(?:\s*و\s*نام\s*خانوادگی)?|نام\s*راننده)\s*[:：]\s*([^\r\n]+)/i);
    const driverName = nameMatch ? nameMatch[1].trim().slice(0, 180) : '';
    return { nationalCode, driverName };
  }

  const api = { asciiDigits, validIranianNationalCode, parseVisibleSelection };
  root.SodoryarSourceParser = api;
  if (typeof module !== 'undefined' && module.exports) module.exports = api;
})(globalThis);
