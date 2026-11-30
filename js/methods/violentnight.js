let vnStarted=false, vnT=0, vnIdx=0, VN=null, vnShake=0;

// ---- VIOLENT NIGHT ----
// Santa, having a gloomy drink on a rooftop, watches a gang of mercenaries take the whole city hostage.
// They're all on the naughty list. He finds a sledgehammer and gets involved: bonking mercenaries
// across the city, popping up and down chimneys, surviving everything the boss fires at him (a few
// buildings don't), and finally launching the boss out of the city. Cartoon violence only: people
// get bonked and fly off; nobody is hurt in any detail. Colours are literal hex modes.
const VN_BEATS=[
  {key:'drink',   cap:"CHRISTMAS EVE. A SLIGHTLY GRUMPY SANTA IS HAVING A DRINK ON A ROOFTOP, WONDERING IF ANY OF THIS IS STILL WORTH IT."},
  {key:'gang',    cap:"THEN A GANG OF MERCENARIES IN BALACLAVAS ROLLS IN AND TAKES THE WHOLE CITY HOSTAGE.", long:true},
  {key:'naughty', cap:"THEY ARE ALL, WITHOUT EXCEPTION, ON THE NAUGHTY LIST."},
  {key:'hammer',  cap:"SANTA FINDS A SLEDGEHAMMER. HE DECIDES TO GET INVOLVED."},
  {key:'fight',   cap:"WHAT FOLLOWS IS NOT VERY FESTIVE.", long:true},
  {key:'chimney', cap:"HE GOES UP ONE CHIMNEY AND DOWN ANOTHER, TURNING UP WHEREVER THEY LEAST EXPECT HIM.", long:true},
  {key:'boss',    cap:"THE GANG'S BOSS FIRES EVERYTHING HE'S GOT. A FEW BUILDINGS DON'T SURVIVE IT. SANTA DOES.", long:true},
  {key:'swing',   cap:"ONE LAST SWING OF THE HAMMER. THE BOSS IS LAUNCHED OUT OF THE CITY, STRAIGHT ONTO THE NAUGHTY LIST."},
  {key:'saved',   cap:"THE CITY IS SAVED. MOSTLY. SANTA FINISHES HIS DRINK, DELIVERS THE PRESENTS, AND DECIDES IT'S WORTH IT AFTER ALL.", say:"MERRY CHRISTMAS"}
];
const VN_HOLD="THE CITY IS SAVED. MOSTLY. \u2014 press RESET";

const VN_SANTA=["  *  "," /#\\ ","(o.o)","{~~~}","/###\\"," | | "];
const VN_MERC=["(:)","/#\\-","/ \\"];
const VN_HOSTAGE=[" o ","\\|/","/ \\"];
const VN_VAN=["[____]>","(o)--(o)"];
const VN_TANK=["   __===","_|##|__ ","(O)(O)(O)"];
const VN_FIRE=['#ff5020','#ff9500','#ffd040','#ffffff'];

function vnDur(beat){ const read=Math.max(40, Math.ceil(beat.cap.length*0.8)); return beat.long ? Math.max(read, 100) : read; }
function vnRand(a){ return a[(Math.random()*a.length)|0]; }
function vnPlace(grid,mg,art,left,top,col){
  for(let i=0;i<art.length;i++){
    const r=Math.round(top)+i; if(r<0||r>=ROWS) continue;
    for(let j=0;j<art[i].length;j++){
      const ch=art[i][j], c=Math.round(left)+j; if(ch===" "||c<0||c>=COLS) continue;
      setCh(grid,r,c,ch); setMode(mg,r,c,typeof col==='function'?col(ch,i,j):col);
    }
  }
}
function vnText(s,x,y,col,life,rise){ VN.texts.push({s,x,y,col:col||'#ffffff',life:life||20,rise:rise!==false}); }
function vnBubble(grid,mg,x,top,text){ const len=text.length+4; mtDrawBubble(grid,mg,Math.max(Math.ceil(len/2),Math.min(COLS-1-Math.ceil(len/2),Math.round(x))),Math.round(top),text); }
function vnPart(o){ VN.parts.push(Object.assign({vx:0,vy:0,g:0,life:20,col:'#ffffff',ch:'*'},o)); }
function vnDownShare(){ return VN.buildings.length ? VN.buildings.filter(b=>b.down).length/VN.buildings.length : 1; }
function vnBoom(x,y,n){ for(let k=0;k<(n||16);k++) vnPart({x,y,vx:(Math.random()-0.5)*2.4,vy:-Math.random()*1.4,g:0.09,ch:vnRand(['#','*','%','.']),col:vnRand(VN_FIRE.concat(['#8a8f99'])),life:14}); }
// a rocket hits a building: up to about 35% of the city can go this way
function vnHit(b){
  if(b.down || vnDownShare()>=0.35){ vnBoom((b.l+b.r)/2,streetRow-6,10); return; }
  b.down=true; let top=streetRow;
  for(let c=b.l;c<=b.r;c++){ for(let r=0;r<streetRow;r++) if(cityGridArr[r][c]!==" "){ top=Math.min(top,r); setCh(cityGridArr,r,c," "); } if(Math.random()<0.6) setCh(cityGridArr,streetRow-1,c,vnRand([".",",","_","#"])); }
  vnShake=Math.max(vnShake,5); vnText("*KA-BOOM*",(b.l+b.r)/2,Math.max(1,top-1),'#ffd040',16); vnBoom((b.l+b.r)/2,top+2,22);
}
// bonk: a mercenary goes flying off the screen
function vnBonk(m){
  m.out=true; vnShake=Math.max(vnShake,2);
  vnText(vnRand(["*BONK*","*THWACK*","*KER-DONK*","*CLANG*"]),m.x+1,streetRow-6,'#ffd040',12);
  vnPart({x:m.x+1,y:streetRow-2,vx:(Math.random()<0.5?-1:1)*(1.4+Math.random()*1.2),vy:-1.2-Math.random(),g:0.05,ch:"x",col:'#8a8a98',life:60,merc:true});
}

function vnInit(){
  vnStarted=true; vnT=0; vnIdx=0; vnShake=0;
  if(cityGridArr.length!==ROWS){ cityGridArr=buildCity(); }
  const spans=cityBuildingSpans();
  // the rooftop Santa's drinking on: the tallest building in the left third
  let roof={c:Math.round(COLS*0.15), top:streetRow-8};
  for(const [l,r] of spans){ if((l+r)/2>COLS*0.33) continue; let top=streetRow; for(let c=l;c<=r;c++) for(let rr=0;rr<streetRow;rr++) if(cityGridArr[rr][c]!==" "){ top=Math.min(top,rr); break; } if(top<roof.top && top>=8) roof={c:Math.round((l+r)/2), top}; }
  VN={ buildings:spans.map(([l,r])=>({l,r,down:false})), santa:{x:roof.c-2, y:roof.top-1, armed:false, swing:0}, roof,
       mercs:[], hostages:[], vans:[], tank:null, boss:null, list:false, sleigh:null, parts:[], texts:[] };
  document.body.style.background="#06081a";
}

function vnRender(beat,f){
  if(cityGridArr.length!==ROWS){ cityGridArr=buildCity(); }
  const key=beat?beat.key:'hold', V=VN, grid=cityGridArr.slice(), mg=modeGridFill(ROWS,COLS,'city');
  for(const v of V.vans) vnPlace(grid,mg,VN_VAN,v.x,streetRow-2,(ch)=>ch==='o'?'#c8ccd4':'#4a4a58');
  for(const h of V.hostages) vnPlace(grid,mg,h.free?[" o ","\\|/"," | "]:VN_HOSTAGE,h.x,streetRow-3,(ch,i)=>i===0?'#f0c8a0':h.col);
  for(const m of V.mercs) if(!m.out) vnPlace(grid,mg,VN_MERC,m.x,streetRow-3,(ch,i)=>ch===':'?'#ff3030':ch==='-'?'#c8ccd4':'#6a6a78');
  if(V.tank) vnPlace(grid,mg,VN_TANK,V.tank.x,streetRow-3,(ch)=>ch==='O'?'#c8ccd4':'#5a6a4a');
  // Santa (and, once he has it, his sledgehammer: raised, or mid-swing)
  if(V.santa && !V.santa.hidden){
    const S=V.santa, top=Math.round(S.y)-VN_SANTA.length+1;
    vnPlace(grid,mg,VN_SANTA,S.x,top,(ch,i)=>i===0||i===3?'#ffffff':i===2?'#f0c8a0':'#e02020');
    if(S.armed) vnPlace(grid,mg,S.swing>0?["    ","----[#]"]:["[#]"," | "," | "],S.x+5,top+(S.swing>0?3:1),(ch)=>ch==='#'||ch==='['||ch===']'?'#c8ccd4':'#8a5a30');
    if(!S.armed && key==='drink') vnPlace(grid,mg,["U"],S.x+5,top+3,'#c8a070');
  }
  if(V.list) vnPlace(grid,mg,["+----- NAUGHTY -----+","| every single one |","+-------------------+"],Math.round(COLS/2-10),2,(ch,i)=>i===0&&/[A-Z]/.test(ch)?'#ff3030':'#f0f0e8');
  if(V.sleigh) vnPlace(grid,mg,["  o   ","\\[##]/"],V.sleigh.x,Math.round(V.sleigh.y),(ch,i)=>i===0?'#f0c8a0':ch==='#'?'#e02020':'#ffd040');
  for(const p of V.parts){ const r=Math.round(p.y), c=Math.round(p.x); if(r>=0&&r<ROWS&&c>=0&&c<COLS){ setCh(grid,r,c,p.ch); setMode(mg,r,c,p.col); } }
  for(const t of V.texts){ const r=Math.round(t.y); if(r<0||r>=ROWS) continue; const l=Math.max(0,Math.min(COLS-t.s.length,Math.round(t.x-t.s.length/2))); for(let j=0;j<t.s.length;j++){ setCh(grid,r,l+j,t.s[j]); setMode(mg,r,l+j,t.col); } }
  if(beat && beat.say && f>0.35 && f<0.97 && V.santa && !V.santa.hidden) vnBubble(grid,mg,V.santa.x+2,Math.round(V.santa.y)-VN_SANTA.length+1,beat.say);
  scene.innerHTML=paint(grid,mg,'city');
}

function vnStep(){
  const V=VN;
  for(const p of V.parts){
    p.x+=p.vx; p.y+=p.vy; p.vy+=p.g; p.life--;
    if(p.rocket){ p.age=(p.age||0)+1; vnPart({x:p.x-Math.sign(p.vx),y:p.y,vx:0,vy:0,ch:"~",col:'#9aa0b0',life:5});
      // it only goes off once it has actually flown to the building it was (badly) aimed at
      const b=p.target; if(b && p.age>4 && p.x>=b.l && p.x<=b.r){ p.life=0; vnHit(b); } }
  }
  V.parts=V.parts.filter(p=>p.life>0 && p.x>=-2 && p.x<COLS+2 && p.y>=-4 && p.y<ROWS);
  for(const t of V.texts){ t.life--; if(t.rise && t.life%3===0) t.y--; }
  V.texts=V.texts.filter(t=>t.life>0);
  if(V.santa && V.santa.swing>0) V.santa.swing--;
}
// Santa walks to the nearest mercenary still standing and bonks them
function vnHunt(speed){
  const V=VN, S=V.santa, left=V.mercs.filter(m=>!m.out); if(!left.length) return false;
  const m=left.reduce((a,q)=>Math.abs(q.x-S.x)<Math.abs(a.x-S.x)?q:a);
  const tx=m.x+(m.x>S.x?-7:4);
  if(Math.abs(tx-S.x)>1) S.x+=Math.sign(tx-S.x)*Math.min(Math.abs(tx-S.x),speed);
  else { S.swing=4; vnBonk(m); }
  return true;
}
// a mercenary (or the boss) fires a rocket at Santa; it tends to miss and hit a building instead
function vnRocket(fromX,targetX){
  const dir=Math.sign(targetX-fromX)||1, b=VN.buildings.filter(q=>!q.down).sort((a,q)=>Math.abs((a.l+a.r)/2-(targetX+dir*6))-Math.abs((q.l+q.r)/2-(targetX+dir*6)))[0];
  const tx=b?(b.l+b.r)/2:targetX+dir*10, t=Math.max(8,Math.abs(tx-fromX)/1.4);
  vnPart({x:fromX,y:streetRow-3,vx:(tx-fromX)/t,vy:-0.6,g:0.04,ch:dir>0?">":"<",col:'#ff9500',life:Math.round(t)+30,rocket:true,target:b||null});
}

function __m110_loop(){
  if(phase==='vn_run'){
    if(!vnStarted) vnInit();
    const beat=VN_BEATS[vnIdx], dur=vnDur(beat), f=vnT/Math.max(1,dur-1), key=beat.key, V=VN, S=V.santa;

    if(key==='drink'){ if(vnT%18===6) vnText(vnRand(["*sigh*","*sip*","bah"]),S.x+2,S.y-7,'#c8ccd4',12); }
    if(key==='gang'){
      // vans roll in, mercenaries pile out, and everyone on the street puts their hands up
      if(vnT===0){ V.vans=[{x:-9},{x:COLS+2}]; for(let i=0;i<Math.max(5,Math.round(COLS/12));i++) V.hostages.push({x:Math.round(3+Math.random()*(COLS-6)), col:vnRand(['#4080ff','#40c060','#ffd040','#ff70d0','#c08030'])}); }
      V.vans[0].x=Math.min(COLS*0.2,V.vans[0].x+0.8); V.vans[1].x=Math.max(COLS*0.72,V.vans[1].x-0.8);
      const want=Math.max(6,Math.round(COLS/14));
      if(vnT%6===0 && V.mercs.length<want){ const fromLeft=V.mercs.length%2===0, v=V.vans[fromLeft?0:1]; V.mercs.push({x:Math.round(v.x+3), tx:Math.round(COLS*(0.1+Math.random()*0.8)), out:false}); }
      for(const m of V.mercs) m.x+=Math.sign(m.tx-m.x)*Math.min(Math.abs(m.tx-m.x),0.6);
      if(vnT===Math.round(dur*0.6)) vnText("NOBODY MOVE. THIS CITY IS OURS.",COLS/2,3,'#ff3030',Math.round(dur*0.4),false);
    }
    if(key==='naughty'){ V.list=f>0.15; if(vnT===Math.round(dur*0.6)){ vnText("*scribble*",COLS/2,6,'#f0f0e8',16); } }
    if(key==='hammer'){
      V.list=false;
      if(vnT===Math.round(dur*0.3)){ S.armed=true; vnText("*clunk*",S.x+6,S.y-6,'#c8ccd4',16); }
      if(f>0.55){ S.y=Math.min(streetRow-1,S.y+0.8); if(S.y>=streetRow-1 && !S.landed){ S.landed=true; vnShake=4; vnText("*THUD*",S.x+2,streetRow-8,'#ffffff',18); } }
    }
    if(key==='fight'){
      S.y=streetRow-1; vnHunt(1.0);
      // the mercenaries fire back, and mostly hit the scenery
      if(vnT%22===11){ const m=V.mercs.filter(q=>!q.out); if(m.length) vnRocket(vnRand(m).x,S.x); }
    }
    if(key==='chimney'){
      // down one chimney, up another: a puff of soot, and he's somewhere else entirely
      const left=V.mercs.filter(m=>!m.out);
      if(vnT%22===0 && left.length){ vnPart({x:S.x+2,y:S.y-3,vx:0,vy:-0.3,ch:"*",col:'#8a8f99',life:10}); const m=vnRand(left); S.x=Math.max(1,Math.min(COLS-12,m.x-7)); vnText("*poof*",S.x+2,S.y-7,'#8a8f99',10); vnText("HO HO HO",S.x+2,S.y-8,'#e02020',12); }
      vnHunt(1.2);
      if(!left.length && vnT%10===0) for(const h of V.hostages) h.free=true;
    }
    if(key==='boss'){
      // the boss rolls in with everything he's got; a few buildings don't survive; Santa stands his ground
      if(vnT===0){ V.tank={x:COLS+2}; vnText("YOU'RE ON MY LIST NOW, SANTA",COLS/2,3,'#ff3030',40,false); }
      V.tank.x=Math.max(COLS*0.62,V.tank.x-0.6);
      if(vnT%10===5) vnRocket(V.tank.x,S.x);
      S.x=Math.min(S.x+0.1, V.tank.x-14);
      if(vnT%24===12) vnText(vnRand(["HO.","HO. HO.","HO. HO. HO."]),S.x+2,S.y-7,'#e02020',14);
    }
    if(key==='swing'){
      const tx=V.tank.x-7;
      if(Math.abs(S.x-tx)>1 && !V.tank.gone) S.x+=Math.sign(tx-S.x)*1.2;
      else if(!V.tank.gone){ S.swing=8; vnShake=8; V.tank.gone=true; vnText("*KA-WHAAANG*",V.tank.x+4,streetRow-8,'#ffd040',24);
        vnPart({x:V.tank.x+4,y:streetRow-3,vx:1.6,vy:-2.2,g:0.02,ch:"*",col:'#ffd040',life:80}); vnBoom(V.tank.x+4,streetRow-2,20); }
      if(V.tank.gone) V.tank.x+=2;
      if(f>0.8) vnText("*twinkle*",COLS-10,2,'#ffd040',4,false);
    }
    if(key==='saved'){
      // hostages go free and cheer; Santa says his piece, then he's back in the sleigh
      V.tank=null; V.vans.forEach(v=>v.x+= (v.x<COLS/2?-1:1)*1.0);
      for(const h of V.hostages) h.free=true;
      if(vnT%10===0 && V.hostages.length) vnText(vnRand(["HOORAY!","THANK YOU SANTA!","*cheer*"]),vnRand(V.hostages).x+1,streetRow-6,vnRand(['#ffd040','#40c060','#ff70d0']),12);
      if(f>0.75 && !V.sleigh){ V.sleigh={x:S.x,y:streetRow-3}; V.santa.hidden=true; }
      if(V.sleigh){ V.sleigh.x+=1.2; V.sleigh.y=Math.max(1,V.sleigh.y-0.4); }
    }

    if(vnShake>0.3){ stage.style.transform="translate("+((Math.random()-0.5)*2*vnShake).toFixed(1)+"px,"+((Math.random()-0.5)*2*vnShake).toFixed(1)+"px)"; vnShake*=0.86; }
    else { stage.style.transform=""; vnShake=0; }
    vnStep();
    vnRender(beat,f);
    sub.textContent=beat.cap; sub.style.color="#ff4040"; sub.style.textShadow="0 0 8px #ffffff";
    vnT++;
    if(vnT>=dur){ vnT=0; vnIdx++; if(vnIdx>=VN_BEATS.length){ phase='vn_hold'; } }
    timer=setTimeout(loop,80);
  }else if(phase==='vn_hold'){
    stage.style.transform="";
    if(VN.sleigh){ VN.sleigh.x+=1.2; VN.sleigh.y=Math.max(1,VN.sleigh.y-0.4); if(VN.sleigh.x>COLS+2) VN.sleigh=null; }
    vnStep(); vnT++;
    vnRender(null,0);
    cmd.textContent="$ _"; cmd.style.color="#0f0"; cmd.style.textShadow="0 0 14px #0f0";
    sub.textContent=VN_HOLD; sub.style.color="#ff4040"; sub.style.textShadow="0 0 8px #ffffff";
    sub.className="";
    timer=setTimeout(loop,140);
  }
}

function __m110_start(){
  attackMode='vn_run';
  cmd.style.color="#ff3030"; cmd.style.textShadow="0 0 20px #ffffff";
  vnStarted=false; phase='vn_run';
}

function __m110_reset(){
  vnStarted=false; vnT=0; vnIdx=0; VN=null; vnShake=0;
  stage.style.transform="";
}

registerMethod(110, { start: __m110_start, resetFn: __m110_reset, loopFn: __m110_loop, phaseNames: ['vn_run','vn_hold'] });
