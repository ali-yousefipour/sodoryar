'use strict';
(() => {
  const dateFormat=new Intl.DateTimeFormat('en-u-ca-persian-nu-latn',{timeZone:'UTC',year:'numeric',month:'numeric',day:'numeric'});
  const longFormat=new Intl.DateTimeFormat('fa-IR-u-ca-persian',{timeZone:'UTC',year:'numeric',month:'long'});
  const monthNames=['فروردین','اردیبهشت','خرداد','تیر','مرداد','شهریور','مهر','آبان','آذر','دی','بهمن','اسفند'];
  const weekdays=['شنبه','یکشنبه','دوشنبه','سه‌شنبه','چهارشنبه','پنجشنبه','جمعه'];
  function parts(date){const out={};for(const p of dateFormat.formatToParts(date))if(p.type!=='literal')out[p.type]=Number(p.value);return out;}
  function isoDate(date){return `${date.getUTCFullYear()}-${String(date.getUTCMonth()+1).padStart(2,'0')}-${String(date.getUTCDate()).padStart(2,'0')}`;}
  function formatIso(iso){if(!/^\d{4}-\d{2}-\d{2}$/.test(String(iso||'')))return '';const p=parts(new Date(`${iso}T12:00:00Z`));return `${String(p.year).padStart(4,'0')}/${String(p.month).padStart(2,'0')}/${String(p.day).padStart(2,'0')}`.replace(/[0-9]/g,n=>'۰۱۲۳۴۵۶۷۸۹'[n]);}
  function toIso(year,month,day){year=Number(year);month=Number(month);day=Number(day);if(!Number.isInteger(year)||year<1200||year>1600||month<1||month>12||day<1||day>31)throw new Error('تاریخ شمسی معتبر نیست.');const start=Date.UTC(year+621,0,1,12),end=Date.UTC(year+623,0,1,12);for(let t=start;t<end;t+=86400000){const d=new Date(t),p=parts(d);if(p.year===year&&p.month===month&&p.day===day)return isoDate(d);}throw new Error('روز انتخاب‌شده در این ماه وجود ندارد.');}
  function parse(value){const ascii=String(value||'').replace(/[۰-۹]/g,c=>String('۰۱۲۳۴۵۶۷۸۹'.indexOf(c))).replace(/[٠-٩]/g,c=>String('٠١٢٣٤٥٦٧٨٩'.indexOf(c))).trim();const m=ascii.match(/^(\d{4})[\/\-.](\d{1,2})[\/\-.](\d{1,2})$/);if(!m)throw new Error('تاریخ را به شکل سال/ماه/روز شمسی وارد کنید.');return toIso(+m[1],+m[2],+m[3]);}
  function monthLength(year,month){for(let day=31;day>=29;day--)try{toIso(year,month,day);return day;}catch{}return 0;}
  function monthTitle(year,month){return `${monthNames[month-1]} ${new Intl.NumberFormat('fa-IR').format(year)}`;}
  function weekdayOffset(iso){return (new Date(`${iso}T12:00:00Z`).getUTCDay()+1)%7;}
  function todayIso(now=new Date()){const formatter=new Intl.DateTimeFormat('en-CA',{timeZone:'Asia/Tehran',year:'numeric',month:'2-digit',day:'2-digit'}),p={};for(const part of formatter.formatToParts(now))if(part.type!=='literal')p[part.type]=part.value;return `${p.year}-${p.month}-${p.day}`;}
  globalThis.SodoryarJalali={formatIso,parse,toIso,monthLength,monthTitle,weekdayOffset,weekdays,todayIso};
})();
