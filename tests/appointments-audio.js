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
