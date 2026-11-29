#!/usr/bin/env node
/**
 * Read-only cross-browser visual audit of authenticated Sodoryar pages.
 *
 * Setup (outside the repository):
 *   npm install --no-save playwright
 *   npx playwright install chromium firefox webkit
 *   SODORYAR_STORAGE_STATE=/absolute/path/to/auth.json node scripts/visual-audit.mjs
 *
 * Obtain auth.json with a separate trusted manual login, e.g. Playwright's
 * browserContext.storageState(). Never commit session cookies or screenshots.
 */
import { chromium, firefox, webkit } from 'playwright';
import { mkdir, writeFile } from 'node:fs/promises';
import { resolve } from 'node:path';

const base = process.env.SODORYAR_BASE_URL || 'https://taxiranico.ir';
const state = process.env.SODORYAR_STORAGE_STATE;
const out = resolve(process.env.SODORYAR_AUDIT_OUT || 'visual-audit-output');
const browsers = { chromium, firefox, webkit };
const selectedBrowsers = (process.env.SODORYAR_AUDIT_BROWSERS || 'chromium,firefox,webkit')
  .split(',').map(value=>value.trim()).filter(value=>value in browsers);
const pages = [
  'dashboard','companies','branches','branch_users','bank_accounts',
  'users','roles','customers','driver_account','services','invoices',
  'invoice_manager','cashbox','expenses','expense_reports','reports',
  'finance_center','pos','bills','commissions','settings','activity',
  'profile','global_search','periods','finance_health','templates'
];
const sizes = [
  { width:320, height:740 },{ width:375,height:812 },
  { width:390,height:844 },{ width:768,height:1024 },
  { width:1024,height:768 },{ width:1440,height:900 }
].filter(size=>!process.env.SODORYAR_AUDIT_WIDTHS ||
  process.env.SODORYAR_AUDIT_WIDTHS.split(',').map(Number).includes(size.width));
const selectedPages = process.env.SODORYAR_AUDIT_PAGES
  ? pages.filter(page=>process.env.SODORYAR_AUDIT_PAGES.split(',').map(s=>s.trim()).includes(page))
  : pages;
const pauseMs = Math.min(3000,Math.max(0,Number(process.env.SODORYAR_AUDIT_DELAY_MS || 250) || 0));
const findings=[];
const safeName = s => s.replace(/[^a-z0-9_-]/gi,'_').slice(0,80);
const record = item => findings.push(item);
await mkdir(out,{recursive:true});
if (!state || !selectedBrowsers.length || !selectedPages.length || !sizes.length) {
  console.error('A valid SODORYAR_STORAGE_STATE and non-empty browser/page/width selection are required.');
  process.exitCode=2;
} else {
  for (const browserName of selectedBrowsers) {
    const launcher=browsers[browserName];
    let browser;
    try {
      browser=await launcher.launch({headless:true});
      const context=await browser.newContext({
        storageState:state, locale:'fa-IR', timezoneId:'Asia/Tehran',
        reducedMotion:'reduce', acceptDownloads:false
      });
      for (const size of sizes) {
        const page=await context.newPage();
        await page.setViewportSize(size);
        page.setDefaultTimeout(6000);
        const errors=[];
        page.on('pageerror',error=>errors.push(error.message));
        for (const section of selectedPages) {
          if(pauseMs)await new Promise(done=>setTimeout(done,pauseMs));
          const target=new URL(base);
          target.searchParams.set('page',section);
          const name=safeName(browserName+'-'+size.width+'-'+section);
          try {
            const response=await page.goto(target.href,{waitUntil:'domcontentloaded',timeout:25000});
            await page.locator('body').waitFor({state:'visible'});
            // An authentication redirect is not visual test coverage.
            const redirected=page.url().includes('page=login') ||
              !!(await page.locator('.login-wrap').count());
            if(redirected) {
              record({browser:browserName,size:size.width,section,status:'blocked-login'});
              continue;
            }
            const metrics=await page.evaluate(()=>({
              viewport:document.documentElement.clientWidth,
              documentWidth:document.documentElement.scrollWidth,
              pageTitle:document.title,
              dialogs:document.querySelectorAll('dialog').length,
              expandedGroups:[...document.querySelectorAll('#primaryNav [data-nav-group][aria-expanded="true"]')]
                .map(el=>el.dataset.navGroup),
              collapsedSidebar:!!document.querySelector('.app-shell.sidebar-is-collapsed'),
              unnamedDialogs:[...document.querySelectorAll('dialog')].filter(el=>
                !el.getAttribute('aria-label') &&
                !(el.getAttribute('aria-labelledby') &&
                  document.getElementById(el.getAttribute('aria-labelledby')))).length
            }));
            const overflow=metrics.documentWidth>metrics.viewport+2;
            if(metrics.expandedGroups.length>1){
              record({browser:browserName,size:size.width,section,
                status:'sidebar-multiple-groups-open',
                groups:metrics.expandedGroups});
            }
            if(metrics.unnamedDialogs){
              record({browser:browserName,size:size.width,section,
                status:'unlabeled-dialogs',count:metrics.unnamedDialogs});
            }
            record({browser:browserName,size:size.width,section,
              status:!response?.ok()?'http-error':overflow?'page-overflow':'captured',
              httpStatus:response?.status()??null,overflow,...metrics});
            await page.screenshot({path:resolve(out,name+'.png'),fullPage:true,
              animations:'disabled'});
            if(!response?.ok()) continue;
            // Open only declarative dialogs. Never submit or mutate financial data.
            const openers=page.locator('[data-dialog-open]');
            const count=Math.min(await openers.count(),20);
            for(let i=0;i<count;i++){
              const opener=openers.nth(i);
              const id=await opener.getAttribute('data-dialog-open');
              if(!id)continue;
              try {
                await opener.scrollIntoViewIfNeeded();
                await opener.click({timeout:2000});
                const dialog=page.locator('dialog[open]').first();
                if(await dialog.count()) {
                  const dm=await dialog.evaluate(el=>({
                    width:el.clientWidth,scrollWidth:el.scrollWidth,
                    height:el.clientHeight,scrollHeight:el.scrollHeight,
                    title:el.querySelector('h1,h2,h3')?.textContent?.trim()||'',
                    accessibleName:!!(el.getAttribute('aria-label') ||
                      (el.getAttribute('aria-labelledby') &&
                       document.getElementById(el.getAttribute('aria-labelledby'))))
                  }));
                  record({browser:browserName,size:size.width,section,
                    status:dm.scrollWidth>dm.width+2?'dialog-overflow':
                      !dm.accessibleName?'dialog-missing-label':'dialog-captured',
                    dialogId:id,...dm});
                  await page.screenshot({path:resolve(out,name+'-dialog-'+i+'.png'),
                    animations:'disabled'});
                  await dialog.evaluate(el=>el.close());
                }
              }catch(error){
                record({browser:browserName,size:size.width,section,
                  status:'dialog-error',dialogId:id,error:String(error).slice(0,200)});
              }
            }
          }catch(error){
            record({browser:browserName,size:size.width,section,
              status:'navigation-error',error:String(error).slice(0,300)});
          } finally {
            if(errors.length){
              record({browser:browserName,size:size.width,section,
                status:'javascript-error',errors:[...errors]});
              errors.length=0;
            }
          }
        }
        await page.close();
      }
      await context.close();
    }catch(error){
      record({browser:browserName,status:'browser-error',error:String(error)});
    }finally{await browser?.close();}
  }
  await writeFile(resolve(out,'findings.json'),JSON.stringify({
    generatedAt:new Date().toISOString(),base,findings
  },null,2));
  const blocked=findings.filter(f=>!['captured','dialog-captured'].includes(f.status));
  console.log(JSON.stringify({checks:findings.length,issues:blocked.length,
    report:resolve(out,'findings.json')}));
  if(blocked.length)process.exitCode=1;
}
