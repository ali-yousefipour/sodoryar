'use strict';
importScripts('source-parser.js');

const REVIEW_KEY='pending-driver-review';
const TOKEN_KEY='extension-access-token';
const BUSINESS_CACHE_KEY='sodoryar-business-catalog-v2';
const LEGACY_CACHE_KEY='sodoryar-business-catalog-v1';
function identityKey(user){return ['companyId','userId','authVersion'].every(k=>Number.isSafeInteger(user?.[k])&&user[k]>0)?[user.companyId,user.userId,user.authVersion].join(':'):null;}
let authStorageQueue=Promise.resolve();
function authStorage(task){const next=authStorageQueue.then(task);authStorageQueue=next.catch(()=>{});return next;}
const TOKEN_TTL_MS=30*60*1000;
const TAXI_ORIGIN='https://taxirani.mashhad.ir';
const FREIGHT_ORIGIN='https://ftms.mashhad.ir';
const API='https://taxiranico.ir/?page=extension_api&op=';
const API_SITE_ORIGIN='https://taxiranico.ir';
const API_ORIGIN='https://taxiranico.ir/*';
const API_METHODS={challenge:'GET',login:'POST',logout:'POST',bootstrap:'POST',catalog:'POST',lookup:'POST',register_driver:'POST',preview:'POST',create:'POST',queue:'POST',queue_call:'POST'};
const UPDATE_API='https://api.github.com/repos/ali-yousefipour/sodoryar/releases/latest';
const UPDATE_STATUS_KEY='taxiranico-extension-update-status-v1';
const UPDATE_ALARM='taxiranico-daily-update-check';
const UPDATE_INTERVAL_MS=24*60*60*1000;
chrome.storage.session.setAccessLevel({accessLevel:'TRUSTED_CONTEXTS'});
if(chrome.sidePanel?.setPanelBehavior){void chrome.sidePanel.setPanelBehavior({openPanelOnActionClick:true}).catch(()=>{});}

function extensionPage(sender){return sender.id===chrome.runtime.id&&typeof sender.url==='string'&&sender.url.startsWith(chrome.runtime.getURL('/'));}
function validReview(value){
  const nationalCode=SodoryarSourceParser.asciiDigits(value?.nationalCode||'').trim();
  const firstName=String(value?.firstName||'').trim().slice(0,100);
  const lastName=String(value?.lastName||'').trim().slice(0,100);
  const driverName=String(value?.driverName||[firstName,lastName].filter(Boolean).join(' ')).trim().slice(0,180);
  return {nationalCode:SodoryarSourceParser.validIranianNationalCode(nationalCode)?nationalCode:'',firstName,lastName,driverName};
}
async function startReview(fields,openWindow,driverType='taxi'){
  const clean=validReview(fields);
  await chrome.storage.session.set({[REVIEW_KEY]:{fields:clean,driverType:driverType==='freight'?'freight':'taxi',createdAt:Date.now()}});
  await openWindow();
}

async function openInvoiceWindow(){
  const {invoiceWindowId}=await chrome.storage.session.get('invoiceWindowId');
  if(Number.isInteger(invoiceWindowId)){
    try{await chrome.windows.get(invoiceWindowId);await chrome.windows.update(invoiceWindowId,{focused:true});return;}catch{}
  }
  const created=await chrome.windows.create({url:chrome.runtime.getURL('panel.html?surface=modal'),type:'popup',width:780,height:900,focused:true});
  if(Number.isInteger(created?.id))await chrome.storage.session.set({invoiceWindowId:created.id});
}

function versionParts(value){
  const match=String(value||'').trim().match(/^v?(\d+)\.(\d+)\.(\d+)$/i);
  return match?match.slice(1).map(Number):null;
}
function compareVersions(left,right){
  const a=versionParts(left),b=versionParts(right);if(!a||!b)return null;
  for(let i=0;i<3;i++){if(a[i]!==b[i])return a[i]>b[i]?1:-1;}
  return 0;
}
async function checkForExtensionUpdate(force=false){
  const stored=await chrome.storage.local.get(UPDATE_STATUS_KEY),previous=stored[UPDATE_STATUS_KEY];
  if(!force&&previous&&Number.isFinite(previous.checkedAt)&&Date.now()-previous.checkedAt<UPDATE_INTERVAL_MS)return previous;
  try{
    const response=await fetch(UPDATE_API,{headers:{Accept:'application/vnd.github+json','X-GitHub-Api-Version':'2022-11-28'},cache:'no-store',credentials:'omit',redirect:'error'});
    if(!response.ok)throw new Error(`GitHub HTTP ${response.status}`);
    const release=await response.json(),latestVersion=String(release?.tag_name||'').replace(/^taxiranico-extension-v/i,'');
    const comparison=compareVersions(latestVersion,chrome.runtime.getManifest().version);
    if(comparison===null)throw new Error('GitHub release tag is not a stable extension version');
    const status={checkedAt:Date.now(),currentVersion:chrome.runtime.getManifest().version,latestVersion,available:comparison>0,
      downloadUrl:'https://github.com/ali-yousefipour/sodoryar/releases/latest/download/taxiranico-extension-latest.msi'};
    await chrome.storage.local.set({[UPDATE_STATUS_KEY]:status});return status;
  }catch{
    const status={...(previous||{}),checkedAt:Date.now(),currentVersion:chrome.runtime.getManifest().version,available:previous?.available===true};
    await chrome.storage.local.set({[UPDATE_STATUS_KEY]:status});return status;
  }
}
function scheduleUpdateCheck(){chrome.alarms.create(UPDATE_ALARM,{delayInMinutes:1440,periodInMinutes:1440});}
chrome.runtime.onInstalled.addListener(()=>{scheduleUpdateCheck();void checkForExtensionUpdate(true);});
chrome.runtime.onStartup.addListener(()=>{scheduleUpdateCheck();void checkForExtensionUpdate(false);});
chrome.alarms.onAlarm.addListener(alarm=>{if(alarm?.name===UPDATE_ALARM)void checkForExtensionUpdate(true);});

async function authenticateFromOpenWebSession(excludedTabId){
  let tabs=[];try{tabs=await chrome.tabs.query({url:`${API_SITE_ORIGIN}/*`});}catch{return false;}
  const candidates=tabs.filter(tab=>Number.isInteger(tab.id)).sort((a,b)=>Number(!!b.active)-Number(!!a.active)||(Number(b.lastAccessed)||0)-(Number(a.lastAccessed)||0));
  for(const candidate of candidates){
    if(candidate.id===excludedTabId)continue;
    if(await authenticateFromWebSession(candidate.id))return true;
  }
  return false;
}
async function authenticateFromWebSession(tabId){
  let injected;
  try{injected=await chrome.scripting.executeScript({target:{tabId,frameIds:[0]},world:'MAIN',func:async()=>{
    try{const response=await fetch('/?page=extension_api&op=web_session',{method:'POST',credentials:'same-origin',headers:{Accept:'application/json'},cache:'no-store'});
      let data=null;try{data=await response.json();}catch{}return {status:response.status,data};
    }catch{return {status:0,data:null};}
  }});}catch{return false;}
  const result=injected?.[0]?.result,data=result?.data,key=identityKey(data?.user),token=String(data?.token||''),expiresIn=Number(data?.expiresIn)||0;
  if(result?.status!==200||!key||!/^[a-f0-9]{64}$/.test(token)||expiresIn<1||expiresIn>1800)return false;
  return authStorage(async()=>{
    const previous=(await chrome.storage.session.get(TOKEN_KEY))[TOKEN_KEY];
    await chrome.storage.session.remove([BUSINESS_CACHE_KEY,LEGACY_CACHE_KEY,...(previous&&identityKey(previous.user)!==key?[REVIEW_KEY]:[])]);
    await chrome.storage.session.set({[TOKEN_KEY]:{token,expiresAt:Date.now()+expiresIn*1000,user:data.user}});return true;
  }).catch(()=>false);
}
// Must be invoked directly in the Chrome toolbar gesture, before any await.
function requestApiPermission(){try{return chrome.permissions.request({origins:[API_ORIGIN]}).catch(()=>false);}catch{return Promise.resolve(false);}}
chrome.action.onClicked.addListener(async tab=>{
  await requestApiPermission();
  let origin='';try{origin=tab.url?new URL(tab.url).origin:'';}catch{}
  if(!Number.isInteger(tab.id)){await openInvoiceWindow();return;}
  if(origin===API_SITE_ORIGIN){await authenticateFromWebSession(tab.id);await openInvoiceWindow();return;}
  const driverType=origin===FREIGHT_ORIGIN?'freight':'taxi';
  const trusted=origin===TAXI_ORIGIN||origin===FREIGHT_ORIGIN;
  if(!trusted){await chrome.storage.session.remove(REVIEW_KEY);await openInvoiceWindow();return;}
  await authenticateFromOpenWebSession(tab.id);
  const read=chrome.scripting.executeScript({target:{tabId:tab.id,frameIds:[0]},func:()=>String(window.getSelection()?.toString()||'').slice(0,4000)}).catch(()=>null);
  const result=await read;
  const parsed=result?SodoryarSourceParser.parseVisibleSelection(result[0]?.result||''):{nationalCode:'',driverName:''};
  await chrome.storage.session.set({[REVIEW_KEY]:{fields:validReview(parsed),driverType,createdAt:Date.now(),readError:result?'':'این صفحه در دسترس نبود؛ اطلاعات را دستی وارد کنید.'}});
  await openInvoiceWindow();
});

chrome.runtime.onMessage.addListener((message,sender,sendResponse)=>{
  if(message?.type==='GET_EXTENSION_UPDATE_STATUS'&&extensionPage(sender)){
    checkForExtensionUpdate(false).then(sendResponse).catch(()=>sendResponse(null));return true;
  }
  if(message?.type==='SODORYAR_API_REQUEST'&&extensionPage(sender)){
    const op=String(message.op||''),method=API_METHODS[op];
    if(!method||method!==message.method){sendResponse({networkError:false,status:400,data:{error:'درخواست افزونه معتبر نیست.'}});return;}
    const token=String(message.token||'');
    if(op!=='challenge'&&op!=='login'&&!/^[a-f0-9]{64}$/.test(token)){sendResponse({networkError:false,status:401,data:{error:'نشست افزونه منقضی است؛ دوباره وارد شوید.'}});return;}
    const headers={Accept:'application/json'};let body=message.body;
    if(method==='POST'){
      body=body&&typeof body==='object'?{...body}:{};
      if(token)body.extensionToken=token;
      headers['Content-Type']='text/plain;charset=UTF-8';
    }
    chrome.permissions.contains({origins:[API_ORIGIN]}).then(allowed=>{
      if(!allowed){sendResponse({permissionMissing:true,networkError:false,status:0,data:null});return;}
      const controller=new AbortController(),timeout=setTimeout(()=>controller.abort(),15000);
      fetch(API+encodeURIComponent(op),{method,headers,body:method==='POST'?JSON.stringify(body):undefined,credentials:'omit',cache:'no-store',redirect:'error',signal:controller.signal})
        .then(async response=>{let data;try{data=await response.json();}catch{return {networkError:false,status:response.status,data:null};}return {networkError:false,status:response.status,data};})
        .then(sendResponse)
        .catch(error=>sendResponse({networkError:true,networkCode:error?.name==='AbortError'?'TimeoutError':String(error?.name||'NetworkError'),status:0,data:null}))
        .finally(()=>clearTimeout(timeout));
    }).catch(error=>sendResponse({networkError:true,networkCode:String(error?.name||'PermissionCheckError'),status:0,data:null}));
    return true;
  }
  if(message?.type==='START_INVOICE_FROM_TAXI'||message?.type==='START_FREIGHT_INVOICE'){
    const expected=message.type==='START_FREIGHT_INVOICE'?FREIGHT_ORIGIN:TAXI_ORIGIN;
    let trusted=false;try{trusted=new URL(sender.url||'').origin===expected;}catch{}
    if(!trusted||!Number.isInteger(sender.tab?.id)){sendResponse({ok:false});return;}
    requestApiPermission().then(async()=>{await authenticateFromOpenWebSession(sender.tab.id);await startReview(message.fields,()=>openInvoiceWindow(),message.type==='START_FREIGHT_INVOICE'?'freight':'taxi');}).then(()=>sendResponse({ok:true})).catch(()=>sendResponse({ok:false}));return true;
  }
  if(message?.type==='AUTHENTICATE_FROM_OPEN_WEB_SESSION'&&extensionPage(sender)){
    authenticateFromOpenWebSession().then(authenticated=>sendResponse({authenticated})).catch(()=>sendResponse({authenticated:false}));return true;
  }
  if(message?.type==='GET_DRIVER_REVIEW'&&extensionPage(sender)){
    chrome.storage.session.get(REVIEW_KEY).then(stored=>{
      const review=stored[REVIEW_KEY];sendResponse(review&&Date.now()-review.createdAt<=TOKEN_TTL_MS?review:null);
    }).catch(()=>sendResponse(null));return true;
  }
  if(message?.type==='CLEAR_DRIVER_REVIEW'&&extensionPage(sender)){
    chrome.storage.session.remove(REVIEW_KEY).then(()=>sendResponse({cleared:true}));return true;
  }
  if(message?.type==='GET_EXTENSION_TOKEN'&&extensionPage(sender)){
    authStorage(async()=>{const stored=await chrome.storage.session.get(TOKEN_KEY);const token=stored[TOKEN_KEY];
      if(!token||!identityKey(token.user)||Date.now()>=token.expiresAt){await chrome.storage.session.remove([TOKEN_KEY,BUSINESS_CACHE_KEY,LEGACY_CACHE_KEY,...(token?[REVIEW_KEY]:[])]);return null;}return token;
    }).then(sendResponse).catch(()=>sendResponse(null));return true;
  }
  if(message?.type==='SET_EXTENSION_TOKEN'&&extensionPage(sender)){
    const token=String(message.token||'');const expiresIn=Math.max(0,Math.min(1800,Number(message.expiresIn)||0)),key=identityKey(message.user);
    if(!/^[a-f0-9]{64}$/.test(token)||!expiresIn||!key){sendResponse({saved:false});return;}
    authStorage(async()=>{const old=(await chrome.storage.session.get(TOKEN_KEY))[TOKEN_KEY];
      await chrome.storage.session.remove([BUSINESS_CACHE_KEY,LEGACY_CACHE_KEY,...(old&&identityKey(old.user)!==key?[REVIEW_KEY]:[])]);
      await chrome.storage.session.set({[TOKEN_KEY]:{token,expiresAt:Date.now()+expiresIn*1000,user:message.user}});return {saved:true};
    }).then(sendResponse).catch(()=>sendResponse({saved:false}));return true;
  }
  if(message?.type==='SET_BUSINESS_CACHE'&&extensionPage(sender)){
    authStorage(async()=>{const current=(await chrome.storage.session.get(TOKEN_KEY))[TOKEN_KEY];
      if(!current||current.token!==message.token||Date.now()>=current.expiresAt||identityKey(current.user)!==message.identity)return {saved:false};
      await chrome.storage.session.set({[BUSINESS_CACHE_KEY]:{identity:message.identity,data:message.data,savedAt:Date.now()}});return {saved:true};
    }).then(sendResponse).catch(()=>sendResponse({saved:false}));return true;
  }
  if(message?.type==='CLEAR_EXTENSION_TOKEN'&&extensionPage(sender)){
    authStorage(async()=>{const current=(await chrome.storage.session.get(TOKEN_KEY))[TOKEN_KEY];
      if(current&&current.token!==message.token)return {cleared:false};
      await chrome.storage.session.remove([TOKEN_KEY,BUSINESS_CACHE_KEY,LEGACY_CACHE_KEY,REVIEW_KEY]);return {cleared:true};
    }).then(sendResponse).catch(()=>sendResponse({cleared:false}));return true;
  }
});

