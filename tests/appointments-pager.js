const test = require('node:test');
const assert = require('node:assert/strict');
const vm = require('node:vm');
const fs = require('node:fs');
const code = fs.readFileSync('public/assets/appointments.js','utf8');
const flush = async () => { for(let i=0;i<12;i++) await Promise.resolve(); };
function harness({voices=[{lang:'fa-IR',name:'Persian'}], lease=true, lock=true, stored=null, mode='pager', recorded=false}={}) {
 const elements={};
 class El {
  constructor(){this.textContent='';this.value='';this.hidden=false;this.children=[];this.listeners={};}
  addEventListener(n,fn){this.listeners[n]=fn;}
  append(el){this.children.push(el);}
  replaceChildren(){this.children=[];}
  click(){return this.listeners.click?.();}
 }
 const root=new El();root.dataset={queueToken:'synthetic',queueMode:mode,queueCursor:'10',queueAudioMode:recorded?'recorded':'speech'};
 root.querySelector=s=>elements[s]??=new El();
 const storage=new Map(stored?[['sodoryar-pager-state-synthetic',stored]]:[]);
 const utterances=[],timers=[],recordings=[];let events=[];
 const context={document:{querySelector:()=>root,createElement:()=>new El()},localStorage:{getItem:k=>storage.get(k)??null,setItem:(k,v)=>storage.set(k,v)},crypto:{randomUUID:()=> 'a'.repeat(32)},navigator:{locks:{request:(n,o,fn)=>Promise.resolve(fn(lock?{}:null))}},URLSearchParams,SpeechSynthesisUtterance:class{constructor(text){this.text=text;}},clearTimeout:()=>{},window:{speechSynthesis:{getVoices:()=>voices,addEventListener:()=>{},resume:()=>{},cancel:()=>{},speak:u=>utterances.push(u)},setTimeout:()=>1,setInterval:fn=>timers.push(fn)},fetch:async url=>url.includes('heartbeat')?{ok:lease,status:lease?200:409}:{ok:true,json:async()=>({events,current:[]})}};
 if(recorded)context.window.SodoryarQueueAudio={create:()=>({test:()=>new Promise((resolve,reject)=>recordings.push({resolve,reject})),announce:event=>new Promise((resolve,reject)=>recordings.push({event,resolve,reject}))})};
 vm.runInNewContext(code,context);
 return {elements,storage,utterances,timers,recordings,setEvents:v=>{events=v;}};
}
const call={id:11,number:'A-۰۰۱',booth:'۲',status:'called'};
test('call received before audio activation remains queued and is acknowledged only after spoken completion',async()=>{
 const h=harness();await flush();h.setEvents([call]);await h.timers[0]();
 assert.equal(h.utterances.length,0);assert.equal(JSON.parse(h.storage.get('sodoryar-pager-state-synthetic')).pending.length,1);
 h.elements['[data-queue-enable]'].click();assert.equal(h.utterances.length,1);h.utterances[0].onend();
 assert.equal(h.utterances.length,2);assert.match(h.utterances[1].text,/شماره نوبت 1/);assert.match(h.utterances[1].text,/باجه 2/);
 assert.equal(JSON.parse(h.storage.get('sodoryar-pager-state-synthetic')).pending.length,1);
 h.utterances[1].onend();assert.equal(JSON.parse(h.storage.get('sodoryar-pager-state-synthetic')).pending.length,0);
 await h.timers[0]();assert.equal(h.utterances.length,2);
});
test('failed speech survives refresh and can be retried explicitly',async()=>{
 const h=harness();await flush();h.setEvents([call]);await h.timers[0]();h.elements['[data-queue-enable]'].click();h.utterances[0].onend();h.utterances[1].onerror();
 const state=h.storage.get('sodoryar-pager-state-synthetic');assert.equal(JSON.parse(state).pending.length,1);
 const restored=harness({stored:state});await flush();restored.elements['[data-queue-enable]'].click();restored.utterances[0].onend();assert.equal(restored.utterances.length,2);
});
test('absent Persian voice never reports sound enabled or discards calls',async()=>{
 const h=harness({voices:[{lang:'en-US',name:'English'}]});await flush();h.setEvents([call]);await h.timers[0]();h.elements['[data-queue-enable]'].click();assert.equal(h.utterances.length,0);assert.equal(JSON.parse(h.storage.get('sodoryar-pager-state-synthetic')).pending.length,1);assert.match(h.elements['[data-queue-audio]'].textContent,/صدای فارسی/);
});
test('another pager device or browser tab prevents call playback',async()=>{
 for(const options of [{lease:false},{lock:false}]){
  const h=harness(options);await flush();h.setEvents([call]);await h.timers[0]();h.elements['[data-queue-enable]'].click();if(options.lock===false){assert.equal(h.utterances.length,0);assert.equal(h.storage.has('sodoryar-pager-state-synthetic'),false);}else{h.utterances[0].onend();assert.equal(h.utterances.length,1);assert.equal(JSON.parse(h.storage.get('sodoryar-pager-state-synthetic')).pending.length,1);}
 }
});
test('a second tab cannot overwrite the active pager queue state',async()=>{
 const state=JSON.stringify({last:11,pending:[call]});
 const h=harness({lock:false,stored:state});await flush();h.setEvents([{...call,id:12}]);await h.timers[0]();
 assert.equal(h.storage.get('sodoryar-pager-state-synthetic'),state);
});
test('the public display never rewrites pager playback storage',async()=>{
 const state=JSON.stringify({last:11,pending:[call]});
 const h=harness({mode:'public',stored:state});await flush();h.setEvents([{...call,id:12}]);await h.timers[0]();
 assert.equal(h.storage.get('sodoryar-pager-state-synthetic'),state);
 assert.equal(JSON.parse(h.storage.get('sodoryar-display-state-synthetic')).last,12);
 assert.equal(h.utterances.length,0);
});
test('recorded mode works without system voices and acknowledges only completed audio',async()=>{
 const h=harness({voices:[],recorded:true});await flush();h.setEvents([call]);await h.timers[0]();
 h.elements['[data-queue-enable]'].click();h.recordings[0].resolve();await flush();
 assert.equal(h.recordings[1].event.id,call.id);assert.equal(h.utterances.length,0);
 h.recordings[1].reject(new Error('synthetic playback failure'));await flush();
 assert.equal(JSON.parse(h.storage.get('sodoryar-pager-state-synthetic')).pending.length,1);
 h.elements['[data-queue-enable]'].click();h.recordings[2].resolve();await flush();h.recordings[3].resolve();await flush();
 assert.equal(JSON.parse(h.storage.get('sodoryar-pager-state-synthetic')).pending.length,0);
});
