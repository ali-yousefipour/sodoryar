const test=require('node:test');
const assert=require('node:assert/strict');
const fs=require('node:fs');
const crypto=require('node:crypto');
const audio=require('../public/assets/queue-recorded.js');
test('every supported queue number has a complete, integrity-checked owner-supplied recording plan',()=>{
 const manifest=JSON.parse(fs.readFileSync('public/assets/queue-audio/manifest.json','utf8'));
 for(const [name,hash] of Object.entries(manifest)){
  const bytes=fs.readFileSync(`public/assets/queue-audio/${name}`);
  assert.equal(bytes.toString('ascii',0,4),'RIFF');assert.equal(bytes.toString('ascii',8,12),'WAVE');
  assert.ok(bytes.length<3*16000*2+100,`${name} contains an unexpected long announcement`);
  assert.equal(crypto.createHash('sha256').update(bytes).digest('hex'),hash);
 }
 for(let n=1;n<=9999;n++)for(const clip of audio.plan({number:`Q-${n}`,booth:'۲'}))assert.ok(manifest[`${clip}.wav`],`${n}: ${clip}`);
 assert.deepEqual(audio.integerClips(55),['50','and','5']);
 assert.deepEqual(audio.integerClips(7101),['7','1000','and','100-join','1']);
 assert.throws(()=>audio.plan({number:'Q-10000',booth:'1'}));assert.throws(()=>audio.plan({number:'Q-1',booth:'main'}));
});
test('recorded announcement completes only after every local clip ends and preserves playback errors',async()=>{
 const players=[];global.Audio=class{constructor(){players.push(this);}play(){return Promise.resolve();}pause(){}};
 const player=audio.create();let completed=false;
 const result=player.announce({number:'Q-1',booth:'۲'}).then(()=>{completed=true;});
 const instance=players[0],played=[];
 for(let i=0;i<5;i++){assert.equal(completed,false);played.push(instance.src);instance.onended();}
 await result;assert.equal(completed,true);assert.equal(played.length,5);assert.match(played[2],/booth\.wav$/);
 const failure=player.test();instance.onerror();await assert.rejects(failure,/پخش فایل صوتی/);
 delete global.Audio;
});

test('buffered playback downloads all parts before one uninterrupted source and waits for its end',async t=>{
 const requests=[],sources=[];
 global.window={AudioContext:class{
  constructor(){this.sampleRate=16000;this.destination={};}
  resume(){return Promise.resolve();}
  decodeAudioData(){return Promise.resolve({length:16,getChannelData:()=>new Float32Array(16).fill(0.2)});}
  createBuffer(channels,length,rate){return {duration:length/rate,getChannelData:()=>new Float32Array(length)};}
  createBufferSource(){const node={connect(){},disconnect(){},stop(){},start(){assert.equal(requests.length,5);}};sources.push(node);return node;}
 }};
 global.fetch=async url=>{requests.push(url);return {ok:true,arrayBuffer:async()=>new ArrayBuffer(32)};};
 t.after(()=>{delete global.window;delete global.fetch;});
 const player=audio.create();let acknowledged=false;
 const result=player.announce({number:'Q-1',booth:'2'}).then(()=>{acknowledged=true;});
 await new Promise(resolve=>setImmediate(resolve));
 assert.equal(sources.length,1);assert.equal(acknowledged,false);
 sources[0].onended();await result;assert.equal(acknowledged,true);
});
