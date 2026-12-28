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
  assert.match(manifest.version,/^\d+\.\d+\.\d+$/);
  assert.deepEqual(manifest.host_permissions,['https://taxirani.mashhad.ir/*','https://api.github.com/*']);
  assert.deepEqual(manifest.optional_host_permissions,['https://taxiranico.ir/*']);
  assert.deepEqual(manifest.content_scripts[0].matches,['https://taxirani.mashhad.ir/*']);
  assert.deepEqual([...manifest.permissions].sort(),['activeTab','alarms','scripting','storage','windows']);
  assert.equal(manifest.side_panel,undefined);
  assert.equal(manifest.minimum_chrome_version,'102');
  assert.ok(manifest.icons?.['128']);
  assert.ok(manifest.action?.default_icon?.['16']);
  assert.deepEqual(manifest.web_accessible_resources,[{resources:['fonts/Vazirmatn-Regular.ttf'],matches:['https://taxirani.mashhad.ir/*']}]);
});

test('Chrome side panel package is isolated from the Windows 7 compatible manifest',()=>{
  const sidepanel=JSON.parse(read('manifest.sidepanel.json'));
  const worker=read('service-worker.js');
  const panel=read('panel.js');
  const html=read('panel.html');
  assert.equal(manifest.minimum_chrome_version,'102');
  assert.equal(sidepanel.minimum_chrome_version,'114');
  assert.ok(sidepanel.permissions.includes('sidePanel'));
  assert.equal(sidepanel.side_panel.default_path,'panel.html');
  assert.equal(sidepanel.version,manifest.version);
  assert.match(worker,/if\(chrome\.sidePanel\?\.setPanelBehavior\)\{void chrome\.sidePanel\.setPanelBehavior\(\{openPanelOnActionClick:true\}\)/);
  assert.match(worker,/AUTHENTICATE_FROM_OPEN_WEB_SESSION[\s\S]*?authenticateFromOpenWebSession\(\)/);
  assert.match(panel,/type:'AUTHENTICATE_FROM_OPEN_WEB_SESSION'/,'opening the panel must reuse an active Sodoryar web session before showing login');
  assert.match(panel,/chrome\.sidePanel\?\.open/);
  assert.match(html,/id="pinSidePanel"/);
  assert.match(html,/taxiranico-extension-latest-sidepanel\.zip/);
  assert.match(read('panel.css'),/font-family:\s*Vazirmatn/);
  assert.ok(fs.existsSync(path.join(root,'fonts','Vazirmatn-Regular.ttf')));
  assert.ok(fs.existsSync(path.join(root,'fonts','Vazirmatn-Bold.ttf')));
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
  },createElement:()=>({className:'',style:{cssText:''},dataset:{},setAttribute(){},addEventListener(type,fn){this.handler=fn;},textContent:'',disabled:false})};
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

test('a stale taxi page gives a safe refresh hint after extension context invalidation',async()=>{
  const source=read('taxi-invoice-button.js');
  const requestButton={innerText:'درخواست جدید',textContent:'درخواست جدید',className:'action',offsetWidth:30,offsetHeight:20,
    getClientRects:()=>[{}],getAttribute:()=>null,insertAdjacentElement:(where,node)=>{installed=node;}};
  let installed=null;
  const document={documentElement:{},querySelector:()=>null,querySelectorAll:selector=>selector.includes('input:')?[]:[requestButton],
    createElement:()=>({className:'',style:{cssText:''},dataset:{},attributes:{},setAttribute(name,value){this.attributes[name]=value;},addEventListener(type,fn){this.handler=fn;},textContent:'',disabled:false})};
  const context={document,MutationObserver:class{observe(){}},getComputedStyle:()=>({visibility:'visible'}),
    chrome:{runtime:{sendMessage(){throw new Error('Extension context invalidated.');}}}};
  vm.runInNewContext(source,context);
  await assert.doesNotReject(installed.handler());
  assert.equal(installed.textContent,'صفحه را تازه کنید');
  assert.equal(installed.dataset.contextInvalidated,'true');
  assert.equal(installed.disabled,true,'stale button should stop sending repeated messages until page refresh');
  assert.match(installed.attributes['aria-label'],/صفحهٔ تاکسیرانی را تازه کنید/);
});

test('extension keeps auth and temporary driver data in session memory and never reads browser cookies',()=>{
  const worker=read('service-worker.js');const panel=read('panel.js');
  assert.match(worker,/chrome\.storage\.session/);
  assert.match(worker,/sender\.url[\s\S]*TAXI_ORIGIN/);
  assert.match(worker,/chrome\.windows\.create/);
  assert.match(worker,/type:'popup'/);
  assert.match(worker,/TimeoutError/);
  assert.doesNotMatch(panel,/storage\.(local|sync)|chrome\.cookies/);
  assert.match(worker,/chrome\.storage\.local\.get\(UPDATE_STATUS_KEY/);
  assert.match(worker,/taxiranico-extension-update-status-v1/);
  assert.doesNotMatch(worker,/chrome\.storage\.local\.(get|set)\([^)]*(TOKEN_KEY|REVIEW_KEY)/);
  assert.match(worker,/SODORYAR_API_REQUEST/);
  assert.match(worker,/credentials:'omit'/);
  assert.match(worker,/authenticateFromWebSession/);
  assert.match(worker,/authenticateFromOpenWebSession/);
  assert.match(worker,/for\(const candidate of candidates\)[\s\S]*?authenticateFromWebSession\(candidate\.id\)/,'every open Sodoryar tab must be tried until an authenticated session is found');
  assert.match(worker,/authenticateFromOpenWebSession\(sender\.tab\.id\)/,'the taxi-site invoice button must also reuse an open Sodoryar session');
  assert.match(worker,/chrome\.tabs\.query\(\{url:/);
  assert.match(worker,/world:'MAIN'/);
  assert.match(worker,/op=web_session/);
  assert.match(worker,/chrome\.permissions\.contains/);
  assert.match(panel,/chrome\.permissions\.request/);
  assert.match(panel,/در حال آزمون ارتباط امن با صدوریار/);
  assert.match(panel,/networkCode/);
  assert.match(worker,/API_METHODS/);
  assert.match(worker,/headers\['Content-Type'\]='text\/plain;charset=UTF-8'/);
  assert.match(worker,/body\.extensionToken=token/);
  assert.doesNotMatch(worker,/headers\.Authorization/);
  assert.doesNotMatch(panel,/storage\.(local|sync)|chrome\.cookies/);
  assert.match(panel,/addEventListener\('click',async\(\)=>\{/);
  assert.match(panel,/request\('create'/,'invoice creation is initiated by the final user confirmation button');
});

test('invoice API enforces login, tenant, permission, current tariff, branch and idempotent final creation',()=>{
  const api=fs.readFileSync(path.join(__dirname,'..','src','extension_invoice_api.php'),'utf8');
  assert.match(api,/auth_login_user\(\$login,\$password,true\)/);
  assert.match(fs.readFileSync(path.join(__dirname,'..','src','auth.php'),'utf8'),/password_verify\(\$password/);
  assert.match(api,/\$_SESSION\['auth_version'\]/);
  assert.match(api,/function extension_api_web_session/);
  assert.match(fs.readFileSync(path.join(__dirname,'..','src','auth.php'),'utf8'),/\$_GET\['op'\].*web_session/);
  assert.match(api,/\$input\['extensionToken'\]/);
  assert.match(api,/op==='web_session'/);
  assert.match(api,/function extension_api_bootstrap\(\): never \{[\s\S]*?REQUEST_METHOD[\s\S]*?'POST'/);
  assert.match(api,/function extension_api_catalog\(\): never \{[\s\S]*?effective_service_rows/);
  assert.match(api,/defaultBranchId/);
  assert.match(api,/a\.is_default=1 AND b\.is_active=1/);
  assert.match(api,/canViewPrint'=>can\('invoices\.view'\)&&can\('invoices\.print'\)/);
  assert.match(api,/extension_api_pow_valid/);
  assert.match(api,/difficulty/);
  assert.match(api,/auth_rate_reserve\('login',\$login\)/);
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

test('expired extension token automatically renews from any authenticated Sodoryar tab',()=>{
  const panel=read('panel.js');
  assert.match(panel,/async function loadInvoiceView\(tokenData,allowSessionRecovery=true\)/);
  assert.match(panel,/error\.message==='نشست افزونه منقضی شده است\.'&&allowSessionRecovery/);
  assert.match(panel,/type:'AUTHENTICATE_FROM_OPEN_WEB_SESSION'[\s\S]*?type:'GET_EXTENSION_TOKEN'[\s\S]*?loadInvoiceView\(renewed,false\)/);
  assert.match(panel,/AUTHENTICATE_FROM_OPEN_WEB_SESSION[\s\S]*?let tokenData=await chrome\.runtime\.sendMessage\(\{type:'GET_EXTENSION_TOKEN'\}\)/,'each panel open must prefer the active web account before reusing a cached extension token');
  const worker=read('service-worker.js');
  assert.match(worker,/chrome\.tabs\.query\(\{url:/);
  assert.match(worker,/for\(const candidate of candidates\)[\s\S]*?authenticateFromWebSession\(candidate\.id\)/);
});

test('driver bank lookup is global and branch-independent while company attachment remains tenant-scoped',()=>{
  const api=fs.readFileSync(path.join(__dirname,'..','src','extension_invoice_api.php'),'utf8');
  const modules=fs.readFileSync(path.join(__dirname,'..','src','modules.php'),'utf8');
  const lookup=api.match(/function extension_api_driver\([\s\S]*?\n\}/)?.[0]||'';
  const attach=modules.match(/function attach_global_driver\([\s\S]*?\n\}/)?.[0]||'';
  assert.match(lookup,/FROM global_drivers WHERE national_code=\?/);
  assert.doesNotMatch(lookup,/company_id|branch_id|customers/);
  assert.match(attach,/FROM global_drivers WHERE national_code=\?/);
  assert.match(attach,/INSERT INTO customers\(company_id,national_code/);
  assert.match(attach,/\$tenant/);
});

test('login uses proof of work instead of a trivially solvable arithmetic answer',async()=>{
  const worker=read('pow-worker.js');const panel=read('panel.js');const html=read('panel.html');
  assert.match(panel,/solveProof\(challengeId,challengeDifficulty\)/);
  assert.match(panel,/proof\}\}\)/);
  assert.doesNotMatch(panel,/challengeAnswer|c\.first|c\.second/);
  assert.doesNotMatch(html,/challengeAnswer|پاسخ امنیتی/);
  const context={self:{postMessage(message){if(message.type==='solved')solved=message;}},TextEncoder,DataView,Uint8Array,setTimeout,clearTimeout};
  let solved=null;
  vm.runInNewContext(`${worker}\nglobalThis.__sha256=sha256;`,context);
  assert.equal(context.__sha256('abc'),'ba7816bf8f01cfea414140de5dae2223b00361a396177a9cb410ff61f20015ad');
  await new Promise((resolve,reject)=>{
    const timer=setTimeout(()=>reject(new Error('Proof-of-work solver timed out.')),5000);
    context.self.postMessage=message=>{if(message.type==='solved'){solved=message;clearTimeout(timer);resolve();}};
    context.self.onmessage({data:{type:'solve',jobId:'test',challenge:'a'.repeat(64),difficulty:18}});
  });
  assert.ok(solved);
  const digest=require('node:crypto').createHash('sha256').update(`${'a'.repeat(64)}:${solved.counter}`).digest('hex');
  assert.match(digest,/^0{4}[0-3]/,'the solved counter must meet the server difficulty');
});

test('modal invoice window explains automatic challenge state and exposes accessible form feedback',()=>{
  const html=read('panel.html');const panel=read('panel.js');const css=read('panel.css');
  assert.match(html,/autocomplete="username"/);
  assert.match(html,/autocomplete="current-password"/);
  assert.match(html,/نیازی به واردکردن پاسخ نیست/);
  assert.match(panel,/بررسی راننده/);
  assert.match(panel,/showChallengeStatus\(message,error=false\)/);
  assert.match(panel,/aria-busy/);
  assert.match(panel,/driverStatus'\)\.dataset\.error='true';showStatus\(''\);if\(error\.permissionRequired\)/,'driver lookup errors should remain beside the lookup control and expose permission help when needed');
  assert.match(panel,/پس از Reload افزونه، صفحهٔ تاکسیرانی و پنل را هم تازه کنید/);
  assert.match(panel,/SodoryarJalali\.parse/);
  assert.match(read('panel.html'),/تقویم شمسی/);
  assert.match(read('panel.html'),/id="grantApiAccess"/);
  assert.doesNotMatch(read('panel.html'),/id="invoiceDate" type="date"/);
  assert.match(html,/id="downloadExtension"/);
  assert.doesNotMatch(html,/MSI ویندوز ۶۴ بیتی/);
  assert.doesNotMatch(html,/MSI ویندوز ۳۲ بیتی/);
  assert.match(panel,/getHighEntropyValues\(\['architecture','bitness'\]\)/);
  assert.match(panel,/taxiranico-extension-latest-\$\{arch\}\.msi/);
  assert.match(html,/releases\/latest\/download\/taxiranico-extension-latest-manual\.zip/);
  assert.match(panel,/defaultBranchId/);
  assert.match(panel,/serviceSearch/);
  assert.match(panel,/serviceTotal/);
  assert.match(panel,/createPrintButton/);
  assert.match(panel,/createNextButton/);
  assert.match(css,/Vazirmatn/);
  assert.match(html,/icons\/sodoryar\.png/);
  assert.match(html,/ذخیره و ثبت سند جدید/);
  assert.match(html,/ذخیره و چاپ/);
  assert.match(read('panel.html'),/دانلود نصب‌کننده Windows/);
  assert.match(read('panel.html'),/ZIP نصب دستی/);
  assert.match(css,/grid-template-columns: minmax\(0, 1fr\)/);
  assert.match(css,/max-width: 380px/);
  assert.match(css,/min-width: 0/);
  assert.match(html,/id="updateBanner"/);
  assert.match(html,/id="extensionVersion"/);
  assert.match(html,/دانلود و به‌روزرسانی/);
  assert.match(panel,/GET_EXTENSION_UPDATE_STATUS/);
  assert.match(panel,/getManifest\(\)\.version/);
  assert.match(read('service-worker.js'),/delayInMinutes:1440,periodInMinutes:1440/);
  assert.match(css,/position:\s*sticky/);
  assert.match(css,/min-height:\s*44px/);
  assert.match(css,/prefers-reduced-motion:\s*reduce/);
});

test('Windows installer copies an unpacked extension to a stable per-user folder and opens the update guide',()=>{
  const index=fs.readFileSync(path.join(__dirname,'..','public','index.php'),'utf8');
  const bootstrap=fs.readFileSync(path.join(__dirname,'..','src','bootstrap.php'),'utf8');
  const deployWorkflow=fs.readFileSync(path.join(__dirname,'..','.github','workflows','deploy-shared-host.yml'),'utf8');
  assert.match(index,/__SODORYAR_RELEASE_SHA__/);
  assert.match(index,/SODORYAR_APP_ROOT/);
  assert.match(bootstrap,/sodoryar_app_root\(\)/);
  assert.match(deployWorkflow,/releases\/\$GITHUB_SHA/);
  assert.match(deployWorkflow,/os\.environ\["GITHUB_SHA"\]/);
  assert.match(deployWorkflow,/exclude.*bootstrap.*auth.*subscriptions/);
  const setup=path.join(__dirname,'..','setup');
  const wix=fs.readFileSync(path.join(setup,'TaxiranicoInstaller.wxs'),'utf8');
  const project=fs.readFileSync(path.join(setup,'TaxiranicoInstaller.wixproj'),'utf8');
  const guide=fs.readFileSync(path.join(setup,'InstallerGuide.html'),'utf8');
  const release=fs.readFileSync(path.join(__dirname,'..','.github','workflows','taxiranico-extension-release.yml'),'utf8');
  const build=fs.readFileSync(path.join(setup,'build-installer.ps1'),'utf8');
  assert.match(wix,/Scope="perUser"/);
  assert.match(wix,/Name="Sodoryar Taxiranico Chrome Extension"/);
  assert.match(wix,/Open the Persian update guide when setup finishes/);
  assert.doesNotMatch(wix,/[\u0080-\uFFFF]/,'MSI database strings must remain representable in its ANSI code page');
  assert.match(wix,/LocalAppDataFolder/);
  assert.match(wix,/Name="TaxiranicoChromeExtension"/);
  assert.match(wix,/<RegistryValue Root="HKCU"[^>]+KeyPath="yes"/);
  assert.match(wix,/<RemoveFolder Id="RemoveExtensionDirectory" Directory="INSTALLFOLDER" On="uninstall"\s*\/>/);
  assert.doesNotMatch(wix,/<Files Include=/,'per-user components need explicit HKCU registry key paths');
  assert.doesNotMatch(wix,/<Component Id="[^"]+" Guid="\*"/,'per-user registry-keyed components require stable explicit GUIDs');
  assert.match(wix,/WixShellExec/);
  assert.match(wix,/WIXUI_EXITDIALOGOPTIONALCHECKBOXTEXT/);
  assert.match(guide,/chrome:\/\/extensions/);
  assert.match(guide,/Remove/);
  assert.match(guide,/Load unpacked/);
  assert.match(guide,/%LOCALAPPDATA%\\Sodoryar\\TaxiranicoChromeExtension/);
  assert.match(build,/dotnet build/);
  assert.match(project,/<InstallerPlatform>\$\(Platform\)<\/InstallerPlatform>/);
  assert.match(project,/<OutputName>taxiranico-extension-installer-\$\(Platform\)<\/OutputName>/);
  assert.match(build,/foreach \(\$platform in @\('x64', 'x86'\)\)/);
  assert.match(build,/taxiranico-extension-\$version-\$platform\.msi/);
  assert.match(build,/taxiranico-extension-\$version-manual\.zip/);
  assert.match(build,/Compress-Archive/);
  assert.match(release,/runs-on: windows-latest/);
  assert.match(release,/taxiranico-extension-latest\.msi/);
  assert.match(release,/workflow_run:/);
  assert.match(release,/github\.event\.workflow_run\.event == 'pull_request'/);
  assert.match(release,/github\.event\.workflow_run\.conclusion == 'success'/);
  assert.match(release,/--json state,isDraft,headRefOid,baseRefName/);
  assert.match(release,/Pull request does not target main/);
  assert.match(release,/compare\/\$base_sha\.\.\.\$head_sha/);
  assert.match(release,/all\(\.\[\];/);
  assert.match(release,/previous_filename/);
  assert.match(release,/length == \$count/);
  assert.match(release,/manual review required/);
  assert.match(release,/required_workflows=\("PHP syntax check" "Taxiranico MSI checks" "Deploy Sodoryar to shared Linux host"\)/);
  assert.match(release,/gh pr merge "\$pr_url" --squash --match-head-commit "\$head_sha"/);
  assert.match(release,/actions: read/);
  assert.match(release,/branches: \[main\]/);
  assert.match(release,/ref: \$\{\{ github.sha \}\}/);
  assert.match(release,/git merge-base --is-ancestor/);
  assert.match(release,/git push origin "refs\/tags\/\$tag"/);
  assert.match(release,/--verify-tag --draft/);
  assert.match(release,/ProductVersion/);
  assert.match(release,/gh release edit \$tag --draft=false/);
  assert.doesNotMatch(release,/git push origin HEAD:main/);
  assert.match(release,/taxiranico-extension-\$env:RELEASE_VERSION-manual\.zip/);
  assert.match(release,/taxiranico-extension-latest-x64\.msi/);
  assert.match(release,/taxiranico-extension-latest-x86\.msi/);
  assert.match(release,/taxiranico-extension-latest-manual\.zip/);
});

test('Jalali calendar converts Persian dates to the ISO Gregorian dates required by the invoice API',()=>{
  const context={Intl,Date,globalThis:{}};
  vm.runInNewContext(read('jalali-calendar.js'),context);
  const jalali=context.globalThis.SodoryarJalali;
  assert.equal(jalali.formatIso('2024-03-20'),'۱۴۰۳/۰۱/۰۱');
  assert.equal(jalali.parse('۱۴۰۳/۰۱/۰۱'),'2024-03-20');
  assert.equal(jalali.parse('۱۴۰۴/۰۱/۰۱'),'2025-03-21');
  assert.equal(jalali.parse('1405/01/01'),'2026-03-21');
  assert.equal(jalali.todayIso(new Date('2024-03-20T20:30:00Z')),'2024-03-21','today should follow the Tehran timezone');
  assert.equal(jalali.todayIso(new Date('2026-12-26T16:11:48Z')),'2026-12-26','today must reflect the current Tehran date');
  assert.equal(jalali.formatIso(jalali.todayIso(new Date('2026-12-26T16:11:48Z'))),'۱۴۰۵/۱۰/۰۵');
  const panel=read('panel.js');
  const loadStart=panel.indexOf('async function loadInvoiceView');
  const dateSetup=panel.indexOf('setInvoiceDate(SodoryarJalali.todayIso())',loadStart);
  const bootstrap=panel.indexOf("request('bootstrap'",loadStart);
  assert.ok(dateSetup>loadStart&&dateSetup<bootstrap,'visible Jalali invoice date should be initialized before a network bootstrap can fail');
  assert.match(panel,/شعب و کارتخوان‌ها آماده‌اند؛ خدمات هم‌زمان در پس‌زمینه دریافت می‌شوند/);
  assert.equal(jalali.monthLength(1403,12),30);
  assert.throws(()=>jalali.parse('۱۴۰۳/۱۳/۰۱'));
  assert.throws(()=>jalali.parse('۱۴۰۳/۱۲/۳۰۱'));
});

test('service worker limits API proxy calls to extension pages and distinguishes HTTP from network failures',async()=>{
  const worker=read('service-worker.js');let onMessage=null,lastFetch=null,fetchMode='http',apiPermission=true;const localStore={},sessionStore={};
  const nextVersion=manifest.version.replace(/^(\d+\.\d+)\.(\d+)$/,(_,base,patch)=>`${base}.${Number(patch)+1}`);
  const chrome={runtime:{id:'test-extension',getURL:path=>`chrome-extension://test-extension${path}`,getManifest:()=>({version:manifest.version}),onMessage:{addListener:fn=>{onMessage=fn;}},onInstalled:{addListener(){}},onStartup:{addListener(){}}},permissions:{contains:async()=>apiPermission},storage:{session:{setAccessLevel:async()=>{},get:async key=>({[key]:sessionStore[key]}),set:async value=>Object.assign(sessionStore,value),remove:async keys=>{for(const key of [].concat(keys))delete sessionStore[key];}},local:{get:async key=>({[key]:localStore[key]}),set:async value=>Object.assign(localStore,value)},onChanged:{addListener(){}}},alarms:{create(){},onAlarm:{addListener(){}}},windows:{create:async()=>({id:1}),get:async()=>({id:1}),update:async()=>({id:1})},action:{onClicked:{addListener(){}}}};
  const context={chrome,AbortController,setTimeout,clearTimeout,Date,importScripts(){context.SodoryarSourceParser={};},fetch:async(url,options)=>{lastFetch={url,options};if(url==='https://api.github.com/repos/ali-yousefipour/sodoryar/releases/latest')return {ok:true,json:async()=>({tag_name:`taxiranico-extension-v${nextVersion}`})};if(fetchMode==='network')throw new Error('network');return {status:401,json:async()=>({error:'expired'})};}};
  vm.runInNewContext(worker,context,{timeout:1000});
  const update=await context.checkForExtensionUpdate(true);
  assert.equal(update.available,true);assert.equal(update.latestVersion,nextVersion);assert.equal(lastFetch.options.credentials,'omit');
  const updateCached=await context.checkForExtensionUpdate(false);assert.equal(updateCached.latestVersion,nextVersion);
  const sender={id:'test-extension',url:'chrome-extension://test-extension/panel.html'};
  const invoke=(message,from=sender)=>new Promise(resolve=>{assert.equal(onMessage(message,from,resolve),true);});
  const aUser={companyId:1,userId:2,authVersion:1},bUser={companyId:3,userId:4,authVersion:2};
  const aToken='a'.repeat(64),bToken='b'.repeat(64);
  assert.equal((await invoke({type:'SET_EXTENSION_TOKEN',token:aToken,expiresIn:1800,user:aUser})).saved,true);
  assert.equal((await invoke({type:'SET_BUSINESS_CACHE',token:aToken,identity:'1:2:1',data:{services:['A private tariff']}})).saved,true);
  assert.equal((await invoke({type:'SET_EXTENSION_TOKEN',token:bToken,expiresIn:1800,user:bUser})).saved,true);
  assert.equal(sessionStore['sodoryar-business-catalog-v2'],undefined,'account switch clears previous company cache');
  assert.equal((await invoke({type:'SET_BUSINESS_CACHE',token:aToken,identity:'1:2:1',data:{services:['stale A']}})).saved,false,'old background response cannot repopulate cache');
  assert.equal((await invoke({type:'CLEAR_EXTENSION_TOKEN',token:aToken})).cleared,false,'late old logout cannot clear newer account');
  assert.equal((await invoke({type:'GET_EXTENSION_TOKEN'})).token,bToken);
  assert.equal((await invoke({type:'CLEAR_EXTENSION_TOKEN',token:bToken})).cleared,true);
  assert.equal(await invoke({type:'GET_EXTENSION_TOKEN'}),null);
  const http=await invoke({type:'SODORYAR_API_REQUEST',op:'lookup',method:'POST',body:{nationalCode:'0000000000'},token:'a'.repeat(64)});
  assert.equal(http.status,401);assert.equal(http.networkError,false);assert.equal(lastFetch.options.credentials,'omit');assert.equal(lastFetch.options.headers['Content-Type'],'text/plain;charset=UTF-8');assert.equal(JSON.parse(lastFetch.options.body).extensionToken,'a'.repeat(64));
  fetchMode='network';const network=await invoke({type:'SODORYAR_API_REQUEST',op:'lookup',method:'POST',body:{},token:'a'.repeat(64)});
  assert.equal(network.networkError,true);assert.equal(network.status,0);
  apiPermission=false;const permission=await invoke({type:'SODORYAR_API_REQUEST',op:'challenge',method:'GET',body:null,token:null});
  assert.equal(permission.permissionMissing,true);assert.equal(lastFetch.options.method,'POST','a withheld host permission must be detected before fetch');
  apiPermission=true;
  const rejected=await invoke({type:'SODORYAR_API_REQUEST',op:'create',method:'GET',body:null,token:'a'.repeat(64)});
  assert.equal(rejected.status,400);
  const updateMessage=await invoke({type:'GET_EXTENSION_UPDATE_STATUS'});assert.equal(updateMessage.available,true);
  await new Promise(resolve=>{onMessage({type:'SODORYAR_API_REQUEST',op:'challenge',method:'GET',body:null,token:null},{id:'untrusted',url:'https://example.com'},resolve);setTimeout(resolve,10);}).then(()=>{});
  assert.equal(lastFetch.options.method,'POST','messages from an untrusted page must not start another API request');
});

test('modal invoice window does not submit without the explicit final registration click',()=>{
  const panel=read('panel.js');
  assert.match(panel,/\$\('createButton'\)\.addEventListener\('click'/);
  assert.doesNotMatch(panel,/form\.submit\(|requestSubmit\(/);
  assert.match(panel,/پیش‌نمایش فاکتور/);
  assert.match(read('panel.html'),/ذخیره فاکتور/);
  assert.match(read('panel.html'),/id="createButton"/);
  assert.match(panel,/request\('create'/);
  assert.match(panel,/async function openSavedReceipt/);
});


test('driver registration is explicit, scoped, transactional and available independently of invoice creation',()=>{
  const html=read('panel.html'),panel=read('panel.js'),worker=read('service-worker.js');
  const api=fs.readFileSync(path.join(__dirname,'..','src','extension_invoice_api.php'),'utf8');
  assert.match(worker,/register_driver:'POST'/);
  assert.match(worker,/chrome\.action\.onClicked\.addListener\(async tab=>\{\s*await requestApiPermission\(\)/);
  assert.match(panel,/if\(!await chrome\.permissions\.contains\(/);
  assert.match(html,/<dialog id="newDriverDialog"[^>]+aria-labelledby/);
  assert.match(html,/<form id="newDriverForm"/);
  assert.match(panel,/\$\('newDriverForm'\)\.addEventListener\('submit'/);
  assert.match(panel,/request\('register_driver'/);
  assert.match(panel,/id===driverRequestId&&nationalCodeValue\(\)===code/);
  assert.match(panel,/setTimeout\(lookupDriver,350\)/);
  assert.match(panel,/dialog\.showModal\(\)/);
  assert.match(api,/\$op==='register_driver'[\s\S]*?REQUEST_METHOD[\s\S]*?extension_api_limit_driver_lookup\(\$tokenHash\)/);
  assert.match(api,/function extension_api_register_driver[\s\S]*?extension_api_valid_national_code[\s\S]*?normalize_invoice_driver_mobile[\s\S]*?beginTransaction\(\)[\s\S]*?auth_version_matches[\s\S]*?extension_access_tokens[\s\S]*?FOR UPDATE[\s\S]*?register_missing_driver\(\$tenant,\$code,\$fields,true\)[\s\S]*?commit\(\)/);
  assert.match(api,/SELECT DISTINCT TRIM\(line_area\)/);
});


test('legacy Windows and x86 compatibility targets dual MSI and manual ZIP packages',()=>{
  assert.equal(manifest.minimum_chrome_version,'102');
  assert.match(manifest.version,/^\d+\.\d+\.\d+$/);
  const worker=read('service-worker.js');
  assert.match(worker,/chrome\.storage\.session\.setAccessLevel/);
  assert.match(worker,/chrome\.scripting\.executeScript/);
  const project=fs.readFileSync(path.join(__dirname,'..','setup','TaxiranicoInstaller.wixproj'),'utf8');
  const build=fs.readFileSync(path.join(__dirname,'..','setup','build-installer.ps1'),'utf8');
  const workflow=fs.readFileSync(path.join(__dirname,'..','.github','workflows','taxiranico-msi-check.yml'),'utf8');
  assert.match(project,/<InstallerPlatform>\$\(Platform\)<\/InstallerPlatform>/);
  assert.match(project,/<OutputName>taxiranico-extension-installer-\$\(Platform\)<\/OutputName>/);
  assert.match(build,/foreach \(\$platform in @\('x64', 'x86'\)\)/);
  assert.match(build,/taxiranico-extension-\$version-\$platform\.msi/);
  assert.match(build,/taxiranico-extension-\$version-manual\.zip/);
  assert.match(build,/Compress-Archive/);
  assert.match(workflow,/foreach \(\$architecture in @\('x64','x86'\)\)/);
  assert.match(workflow,/manifest\.json/);
});
