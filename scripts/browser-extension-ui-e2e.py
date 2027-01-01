#!/usr/bin/env python3
"""Run the real extension panel in Chromium with an isolated, deterministic API double."""
import os
from pathlib import Path
from playwright.sync_api import sync_playwright

panel = Path(__file__).resolve().parents[1] / "extension/taxiranico/panel.html"
mock = r"""
(() => {
  const user={name:'کاربر آزمایشی',companyId:1,userId:1,authVersion:1}, token='a'.repeat(64);
  const session={}; const events={}; let allowed=false;
  window.calls=[]; window.registered={}; window.resolveOld=null;
  window.chrome={
    runtime:{getManifest:()=>({version:'0.6.10'}),sendMessage:async m=>{
      if(m.type==='GET_DRIVER_REVIEW')return null;
      if(m.type==='GET_EXTENSION_TOKEN')return {token,user};
      if(m.type==='GET_EXTENSION_UPDATE_STATUS')return null;
      if(m.type==='SET_BUSINESS_CACHE')return {saved:true};
      if(m.type==='CLEAR_DRIVER_REVIEW')return {cleared:true};
      if(m.type==='CLEAR_EXTENSION_TOKEN')return {cleared:true};
      if(m.type!=='SODORYAR_API_REQUEST')throw Error(m.type);
      calls.push(m.op);
      if(!allowed)throw Error('API request before permission');
      const ok=data=>({status:200,data});
      if(m.op==='bootstrap')return ok({user,branches:[{id:1,name:'شعبه آزمایشی'}],branchRequired:true,defaultBranchId:1,terminals:[],today:'2026-12-28',canViewPrint:true});
      if(m.op==='catalog')return ok({services:[{id:5,branch_id:1,title:'خدمت آزمایشی',price:1000}]});
      if(m.op==='lookup'){
        const code=m.body.nationalCode;
        if(code==='1000000001')return new Promise(resolve=>{window.resolveOld=()=>resolve(ok({found:true,driver:{national_code:code,first_name:'قديم',last_name:'آزمايشی'}}));});
        return ok(registered[code]?{found:true,driver:registered[code]}:{found:false,lines:['خط یک','خط دو']});
      }
      if(m.op==='register_driver'){
        const {nationalCode,first_name,last_name,mobile,line_area}=m.body;
        if(mobile!=='09123456789'||line_area!=='خط دو')return {status:422,data:{error:'اطلاعات ناقص'}};
        const driver={national_code:nationalCode,first_name,last_name};
        registered[nationalCode]=driver;return ok({found:true,driver,duplicate:false});
      }
      throw Error(m.op);
    }},
    permissions:{contains:async()=>allowed,request:async()=>{allowed=true;return true;},onRemoved:{addListener:fn=>events.removed=fn}},
    storage:{session:{get:async key=>({[key]:session[key]})},onChanged:{addListener:fn=>events.storage=fn}},
    tabs:{create:async()=>{}}
  };
  window.revokePermission=()=>{allowed=false;events.removed({origins:['https://taxiranico.ir/*']});};
})();
"""
with sync_playwright() as pw:
    options = {"headless":True,"args":["--no-sandbox"]}
    if os.environ.get("CHROMIUM_PATH"):
        options["executable_path"]=os.environ["CHROMIUM_PATH"]
    browser=pw.chromium.launch(**options)
    for width,height in [(360,720),(780,900)]:
        context=browser.new_context(viewport={"width":width,"height":height})
        context.add_init_script(mock)
        page=context.new_page()
        errors=[]
        page.on("pageerror",lambda error:errors.append(str(error)))
        page.goto(panel.as_uri())
        page.locator("#permissionView").wait_for(state="visible")
        assert page.evaluate("calls.length") == 0
        page.locator("#grantApiAccess").click()
        page.locator("#invoiceView").wait_for(state="visible")
        code=page.locator("#nationalCode")
        code.fill("1111111111")
        page.wait_for_timeout(400)
        assert page.evaluate("calls.filter(x=>x==='lookup').length") == 0
        code.fill("1000000001")
        page.wait_for_function("typeof resolveOld==='function'")
        # Valid different ID before previous response arrives: only newest may be displayed.
        new_code=page.evaluate("(()=>{for(let i=1000000010;i<1000000050;i++){if(SodoryarSourceParser.validIranianNationalCode(String(i)))return String(i)}})()")
        code.fill(new_code.translate(str.maketrans("0123456789","۰۱۲۳۴۵۶۷۸۹")))
        dialog=page.locator("#newDriverDialog")
        dialog.wait_for(state="visible")
        page.evaluate("resolveOld()")
        assert page.locator("#newDriverCode").input_value()==new_code
        assert page.locator("#driverName").input_value()==""
        assert page.locator("#firstName").evaluate("(el)=>document.activeElement===el")
        assert page.locator("#lineArea option").count()==3
        assert page.evaluate("document.documentElement.scrollWidth<=innerWidth")
        assert dialog.evaluate("(el)=>el.scrollWidth<=el.clientWidth+1")
        page.keyboard.press("Escape")
        dialog.wait_for(state="hidden")
        assert page.evaluate("calls.filter(x=>x==='register_driver').length")==0
        page.locator("#lookupButton").click()
        dialog.wait_for(state="visible")
        page.locator("#firstName").fill("راننده")
        page.locator("#lastName").fill("آزمایشی")
        page.locator("#mobile").fill("123")
        page.locator("#saveDriver").click()
        assert "معتبر" in page.locator("#newDriverStatus").inner_text()
        assert page.evaluate("calls.filter(x=>x==='register_driver').length")==0
        page.locator("#mobile").fill("۰۹۱۲۳۴۵۶۷۸۹")
        page.locator("#lineArea").select_option("خط دو")
        page.locator("#saveDriver").click()
        dialog.wait_for(state="hidden")
        assert page.locator("#driverName").input_value()=="راننده آزمایشی"
        assert page.evaluate("calls.filter(x=>x==='register_driver').length")==1
        page.locator("#nextButton").click()
        page.locator('[data-stage="1"]').wait_for(state="visible")
        assert page.locator("#serviceList input").count()==1
        page.evaluate("""() => {
          document.getElementById('queueRows').textContent='Synthetic previous account queue';
          queueRows.push({id:99,status:'waiting'});queueKeys.set('old-account','synthetic');
          document.getElementById('queuePanel').open=true;
          revokePermission();
        }""")
        page.locator("#permissionView").wait_for(state="visible")
        assert page.locator("#invoiceView").is_hidden()
        assert page.locator('#queueRows').inner_text()==''
        assert page.locator('#queueBranch option').count()==0
        assert page.evaluate('queueRows.length===0&&queueKeys.size===0&&!document.getElementById("queuePanel").open')
        assert not errors, errors
        context.close()
    browser.close()
print("PASS extension responsive permission gate, automatic lookup, stale response isolation, registration modal, validation and continuation")
