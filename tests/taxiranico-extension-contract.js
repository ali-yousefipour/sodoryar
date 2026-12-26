'use strict';
const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const test = require('node:test');
const vm = require('node:vm');

const root=path.join(__dirname,'..','extension','taxiranico');
const manifest=JSON.parse(fs.readFileSync(path.join(root,'manifest.json'),'utf8'));
const read=name=>fs.readFileSync(path.join(root,name),'utf8');

test('MV3 extension is limited to the approved taxi source and SodorYar origins',()=>{
  assert.equal(manifest.manifest_version,3);
  assert.equal(manifest.version,'0.3.0');
  assert.deepEqual(manifest.host_permissions,['https://taxiranico.ir/*','https://taxirani.mashhad.ir/*']);
  assert.deepEqual(manifest.content_scripts[0].matches,['https://taxirani.mashhad.ir/*']);
  assert.deepEqual([...manifest.permissions].sort(),['activeTab','scripting','sidePanel','storage']);
  assert.equal(manifest.minimum_chrome_version,'116');
});

test('taxi driver fields are read only in the explicit invoice-button click handler',async()=>{
  const source=read('taxi-invoice-button.js');
  const requestButton={innerText:'درخواست جدید',textContent:'درخواست جدید',className:'action',offsetWidth:30,offsetHeight:20,
    getClientRects:()=>[{}],getAttribute:()=>null,insertAdjacentElement:(where,node)=>{assert.equal(where,'afterend');installed=node;}};
  const fields=[
    {value:'۱۰۰۰۰۰۰۰۰۱',name:'driver_national_code',id:'code',labels:[{innerText:'کد ملی'}],closest:()=>null,getAttribute:()=>null,offsetWidth:20,getClientRects:()=>[{}]},
    {value:'راننده',name:'first_name',id:'first',labels:[{innerText:'نام'}],closest:()=>null,getAttribute:()=>null,offsetWidth:20,getClientRects:()=>[{}]},
    {value:'آزمایشی',name:'last_name',id:'last',labels:[{innerText:'نام خانوادگی'}],closest:()=>null,getAttribute:()=>null,offsetWidth:20,getClientRects:()=>[{}]},
    {value:'5555555555',name:'unrelated',id:'other',labels:[{innerText:'شماره محرمانه'}],closest:()=>null,getAttribute:()=>null,offsetWidth:20,getClientRects:()=>[{}]}
  ];
  let installed=null,readCount=0,sent=null;
  const document={documentElement:{},querySelector:()=>null,querySelectorAll:selector=>{
    if(selector.includes('input:')){readCount++;return fields;}
    return [requestButton];
  },createElement:()=>({className:'',style:{cssText:''},setAttribute(){},addEventListener(type,fn){this.handler=fn;},textContent:'',disabled:false})};
  const context={document,MutationObserver:class{observe(){}},getComputedStyle:()=>({visibility:'visible'}),
    chrome:{runtime:{sendMessage:async message=>{sent=message;return {ok:true};}}}};
  vm.runInNewContext(source,context);
  assert.ok(installed);
  assert.equal(installed.textContent,'صدور فاکتور');
  assert.equal(readCount,0,'page inputs must not be read while adding the button');
  await installed.handler();
  assert.ok(readCount>0);
  assert.deepEqual(JSON.parse(JSON.stringify(sent)),{type:'START_INVOICE_FROM_TAXI',fields:{nationalCode:'۱۰۰۰۰۰۰۰۰۱',firstName:'راننده',lastName:'آزمایشی',driverName:'راننده آزمایشی'}});
  assert.equal(JSON.stringify(sent).includes('5555555555'),false,'unrelated data must not be transferred');
});

test('extension keeps auth and temporary driver data in session memory and never reads browser cookies',()=>{
  const worker=read('service-worker.js');const panel=read('panel.js');
  assert.match(worker,/chrome\.storage\.session/);
  assert.match(worker,/sender\.url[\s\S]*TAXI_ORIGIN/);
  assert.match(worker,/chrome\.sidePanel\.open/);
  assert.doesNotMatch(worker,/storage\.(local|sync)|chrome\.cookies/);
  assert.match(panel,/credentials:'omit'/);
  assert.match(panel,/Authorization='Bearer '/);
  assert.doesNotMatch(panel,/storage\.(local|sync)|chrome\.cookies/);
  assert.match(panel,/addEventListener\('click',async\(\)=>\{/);
  assert.match(panel,/request\('create'/,'invoice creation is initiated by the final user confirmation button');
});

test('invoice API enforces login, tenant, permission, current tariff, branch and idempotent final creation',()=>{
  const api=fs.readFileSync(path.join(__dirname,'..','src','extension_invoice_api.php'),'utf8');
  assert.match(api,/password_verify\(\$password/);
  assert.match(api,/login_is_limited/);
  assert.match(api,/expires_at>NOW\(\)/);
  assert.match(api,/auth_version/);
  assert.match(api,/tenant_id\(\).*can\('invoices\.create'\)/s);
  assert.match(api,/effective_service_rows/);
  assert.match(api,/branch_require/);
  assert.match(api,/invoice_payment_rows/);
  assert.match(api,/invoice_create_requests/);
  assert.match(api,/quoteDigest/);
  assert.match(api,/register_missing_driver/);
  assert.match(api,/invoice_confirm_overpayment/);
  assert.match(api,/audit\('invoice\.create\.extension'/);
  assert.doesNotMatch(api,/\$_COOKIE|HTTP_COOKIE|error_log\([^\n]*(nationalCode|password|token)/i);
  assert.match(fs.readFileSync(path.join(__dirname,'..','src','modules.php'),'utf8'),/audit\('global_driver\.create','source=invoice'\)/);
});

test('side panel does not submit without the explicit final registration click',()=>{
  const panel=read('panel.js');
  assert.match(panel,/\$\('createButton'\)\.addEventListener\('click'/);
  assert.doesNotMatch(panel,/form\.submit\(|requestSubmit\(/);
  assert.match(panel,/پیش‌نمایش فاکتور/);
  assert.match(read('panel.html'),/تأیید و ثبت فاکتور/);
  assert.match(read('panel.html'),/id="createButton"/);
});
