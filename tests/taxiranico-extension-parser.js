'use strict';
const assert = require('node:assert/strict');
const test = require('node:test');
const parser = require('../extension/taxiranico/source-parser.js');

test('normalizes Persian and Arabic digits and validates an Iranian national code', () => {
  assert.equal(parser.asciiDigits('۰۰۱۲۳۴۵۶۷۸'), '0012345678');
  assert.equal(parser.validIranianNationalCode('۱۰۰۰۰۰۰۰۰۱'), true);
  assert.equal(parser.validIranianNationalCode('۱۲۳۴۵۶۷۸۹۰'), false);
  assert.equal(parser.validIranianNationalCode('1111111111'), false);
});

test('extracts only a valid code and explicitly labeled name from selected text', () => {
  assert.deepEqual(parser.parseVisibleSelection('نام راننده: آزمایش ساختگی\nکد ملی: ۱۰۰۰۰۰۰۰۰۱'), {
    nationalCode: '1000000001', driverName: 'آزمایش ساختگی'
  });
  assert.deepEqual(parser.parseVisibleSelection('یادداشت بدون اطلاعات راننده'), {
    nationalCode: '', driverName: ''
  });
});

test('does not accept embedded or malformed national-code candidates', () => {
  assert.equal(parser.parseVisibleSelection('1200123456789').nationalCode, '');
  assert.equal(parser.parseVisibleSelection('کد ملی ۱۲۳۴۵۶۷۸۹۰').nationalCode, '');
});
