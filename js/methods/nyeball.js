let nyStarted=false, nyT=0, nyIdx=0, NY=null, nyShake=0;

// ---- NYE BALL DROP ----
// New Year's Eve: a glittering ball on a pole on top of the tallest building, the streets packed
// with a partying crowd. The countdown starts, the ball comes loose of its pole, falls, and rolls
// down the street flattening buildings and (cartoonishly) squashing anyone too slow to get out of
// the way, then stops just as the clock strikes midnight. Colours are literal hex modes.
const NY_BEATS=[
  {key:'party',     cap:"NEW YEAR'S EVE, 23:59. A GLITTERING BALL SITS ON A POLE ON TOP OF THE TALLEST BUILDING. THE STREETS BELOW ARE PACKED."},
  {key:'countdown', cap:"THE COUNTDOWN BEGINS. THE BALL STARTS ITS SLOW SLIDE DOWN THE POLE."},
  {key:'loose',     cap:"THREE. TWO. *CLUNK*. THE BALL COMES OFF ITS POLE."},
  {key:'fall',      cap:"IT FALLS."},
  {key:'roll',      cap:"AND ROLLS DOWN THE STREET, FLATTENING EVERYTHING IN ITS WAY. THE CROWD RUNS. NOT ALL OF IT FAST ENOUGH.", long:true},
  {key:'midnight',  cap:"IT COMES TO REST JUST AS THE CLOCK STRIKES MIDNIGHT."},
  {key:'after',     cap:"HAPPY NEW YEAR. THE RESOLUTIONS START TOMORROW."}
];
const NY_HOLD="HAPPY NEW YEAR. MIND THE BALL. — press RESET";
const NY_GLITTER=['#ffffff','#e8e8f0','#c0c8d8','#ffd040','#ffe9a0','#9ff0ff','#ff9de2'];
const NY_PARTY=['#ff4040','#ffd040','#40c0ff','#ff70d0','#7dff6a','#ffffff','#c9a0ff'];

function nyDur(beat){ const read=Math.max(40, Math.ceil(beat.cap.length*0.8)); return beat.long ? Math.max(read, Math.round(COLS*0.8)) : read; }
function nyRand(a){ return a[(Math.random()*a.length)|0]; }
function nyText(s,x,y,col,life,rise){ NY.texts.push({s,x,y,col:col||'#ffffff',life:life||20,rise:rise!==false}); }
function nyPart(o){ NY.parts.push(Object.assign({vx:0,vy:0,g:0,life:20,col:'#ffffff',ch:'*'},o)); }
function nyBurst(x,y){ const col=nyRand(NY_PARTY); for(let k=0;k<26;k++){ const a=(k/26)*Math.PI*2, sp=0.6+Math.random()*0.7; nyPart({x,y,vx:Math.cos(a)*sp*1.7,vy:Math.sin(a)*sp,g:0.03,ch:nyRand(['*','+','.']),col:Math.random()<0.75?col:'#ffffff',life:16}); } }

function nyInit(){
  nyStarted=true; nyT=0; nyIdx=0; nyShake=0;
  if(cityGridArr.length!==ROWS){ cityGridArr=buildCity(); }
  // the pole goes on the tallest building in the left half of town that still leaves room above its
  // roof for the pole and the ball (on a short screen the very tallest can reach the top edge)
  const spans=cityBuildingSpans(), R=COLS<100?2:3, need=R*2+6;
  const cands=[];
  for(const [l,r] of spans){ const mid=(l+r)/2; if(mid>COLS*0.55) continue; let top=streetRow; for(let c=l;c<=r;c++) for(let rr=0;rr<streetRow;rr++) if(cityGridArr[rr][c]!==" "){ top=Math.min(top,rr); break; } cands.push({l,r,top}); }
  const roomy=cands.filter(b=>b.top>=need);
  const pick = roomy.length ? roomy.reduce((a,b)=>b.top<a.top?b:a) : cands.length ? cands.reduce((a,b)=>b.top>a.top?b:a) : {l:Math.round(COLS*0.25),r:Math.round(COLS*0.25)+4,top:streetRow};
  const best=[pick.l,pick.r], bestTop=pick.top;
  const poleX=Math.round((best[0]+best[1])/2), poleTop=Math.max(R*2+1,bestTop-Math.min(8,Math.max(3,bestTop-R*2-1)));
  NY={ R, rx:Math.round(R*1.7), poleX, roof:bestTop, poleTop, bx:poleX, by:poleTop-R, vx:0, vy:0, onPole:true, rolling:false, done:false,
       spans, crushed:{}, crowd:[], parts:[], texts:[], count:-1 };
  // the crowd: packed along the street
  for(let x=1;x<COLS-1;x+=2) if(Math.random()<0.8) NY.crowd.push({x, col:nyRand(NY_PARTY), flat:false, seed:(Math.random()*8)|0});
  document.body.style.background="#06081a";
}

// flatten whatever the ball is rolling over: buildings (each decided once) and people
function nyCrush(){
  const N=NY, l=N.bx-N.rx, r=N.bx+N.rx;
  for(const [a,b] of N.spans){
    if(b<l || a>r || N.crushed[a]!==undefined) continue;
    N.crushed[a]=Math.random()<0.75;
    if(!N.crushed[a]) continue;
    let top=streetRow; for(let c=a;c<=b;c++) for(let rr=0;rr<streetRow;rr++) if(cityGridArr[rr][c]!==" "){ top=Math.min(top,rr); setCh(cityGridArr,rr,c," "); }
    for(let c=a;c<=b;c++) if(Math.random()<0.6) setCh(cityGridArr,streetRow-1,c,nyRand([".",",","_","#"]));
    nyShake=Math.max(nyShake,4);
    nyText(nyRand(["*CRUNCH*","*KRAKOOM*","*SMASH*"]),(a+b)/2,Math.max(1,top-1),'#ffffff',14);
    for(let q=0;q<14;q++) nyPart({x:(a+b)/2,y:top+Math.random()*(streetRow-top),vx:(Math.random()-0.5)*2,vy:-Math.random(),g:0.1,ch:nyRand(['#','.','*',':']),col:nyRand(['#9fb3d6','#8a8f99','#ffd040']),life:14});
  }
  for(const p of N.crowd) if(!p.flat && p.x>=l && p.x<=r){ p.flat=true; if(Math.random()<0.3) nyText("*SQUISH*",p.x,streetRow-4,'#ff9de2',10); }
}

function nyRender(beat,f){
  if(cityGridArr.length!==ROWS){ cityGridArr=buildCity(); }
  const N=NY, grid=cityGridArr.slice(), mg=modeGridFill(ROWS,COLS,'city');
  // the pole on the roof
  for(let r=N.poleTop;r<N.roof;r++){ setCh(grid,r,N.poleX,"|"); setMode(mg,r,N.poleX,'#c8ccd4'); }
  // the crowd: arms up on the beat, then running, then squashed flat
  for(const p of N.crowd){
    if(p.flat){ setCh(grid,streetRow-1,Math.round(p.x),"_"); setMode(mg,streetRow-1,Math.round(p.x),p.col); continue; }
    const c=Math.round(p.x); if(c<0||c>=COLS) continue;
    setCh(grid,streetRow-2,c,"o"); setMode(mg,streetRow-2,c,'#f0c8a0');
    setCh(grid,streetRow-1,c,((nyT>>2)+p.seed)%2?"Y":"A"); setMode(mg,streetRow-1,c,p.col);
  }
  // the ball: a glittering sphere, its facets turning as it rolls
  const ph=Math.round(N.bx*2);
  for(let r=Math.round(N.by-N.R);r<=Math.round(N.by+N.R);r++) for(let c=Math.round(N.bx-N.rx);c<=Math.round(N.bx+N.rx);c++){
    if(r<0||r>=ROWS||c<0||c>=COLS) continue;
    const dx=(c-N.bx)/N.rx, dy=(r-N.by)/N.R; if(dx*dx+dy*dy>1.05) continue;
    setCh(grid,r,c,((c+r+ph)%3===0)?"*":((c+ph)%2?"#":"+")); setMode(mg,r,c,nyRand(NY_GLITTER));
  }
  for(const p of N.parts){ const r=Math.round(p.y), c=Math.round(p.x); if(r>=0&&r<ROWS&&c>=0&&c<COLS){ setCh(grid,r,c,p.ch); setMode(mg,r,c,p.col); } }
  for(const t of N.texts){ const r=Math.round(t.y); if(r<0||r>=ROWS) continue; const l=Math.max(0,Math.min(COLS-t.s.length,Math.round(t.x-t.s.length/2))); for(let j=0;j<t.s.length;j++){ setCh(grid,r,l+j,t.s[j]); setMode(mg,r,l+j,t.col); } }
  scene.innerHTML=paint(grid,mg,'city');
}

function nyStep(){
  const N=NY;
  for(const p of N.parts){ p.x+=p.vx; p.y+=p.vy; p.vy+=p.g; p.life--; }
  N.parts=N.parts.filter(p=>p.life>0 && p.x>=-2 && p.x<COLS+2 && p.y>=-3 && p.y<ROWS);
  for(const t of N.texts){ t.life--; if(t.rise && t.life%3===0) t.y--; }
  N.texts=N.texts.filter(t=>t.life>0);
  // confetti, all night
  if(nyT%2===0) nyPart({x:Math.random()*COLS,y:0,vx:(Math.random()-0.5)*0.3,vy:0.25,g:0,ch:nyRand([',',"'",'`','.']),col:nyRand(NY_PARTY),life:Math.round(streetRow/0.25)});
}

function __m105_loop(){
  if(phase==='ny_run'){
    if(!nyStarted) nyInit();
    const beat=NY_BEATS[nyIdx], dur=nyDur(beat), f=nyT/Math.max(1,dur-1), key=beat.key, N=NY;

    if(key==='party'){ if(nyT%10===0) nyText(nyRand(["WOOO!","*cheer*","PARTY!","*toot*"]),Math.random()*COLS,streetRow-4,nyRand(NY_PARTY),10); }
    if(key==='countdown'){
      // ten down to four, the ball easing down the pole
      const n=10-Math.min(6,Math.floor(f*7));
      if(n!==N.count){ N.count=n; nyText(String(n),COLS/2,3,'#ffd040',Math.round(dur/7),false); nyText(String(n)+"!",Math.random()*COLS,streetRow-4,'#ffffff',8); }
      N.by=N.poleTop-N.R+f*Math.max(0,(N.roof-1-N.R)-(N.poleTop-N.R))*0.6;
    }
    if(key==='loose'){
      if(nyT===0) nyText("3",COLS/2,3,'#ffd040',Math.round(dur*0.25),false);
      if(nyT===Math.round(dur*0.25)) nyText("2",COLS/2,3,'#ffd040',Math.round(dur*0.25),false);
      if(nyT===Math.round(dur*0.5)){ N.onPole=false; N.vx=0.5; N.vy=-0.3; nyShake=3; nyText("*CLUNK*",N.bx,N.by-N.R-2,'#ffffff',20); }
      if(f>0.75) nyText("...",COLS/2,3,'#ffd040',2,false);
      if(!N.onPole){ N.bx+=N.vx; N.by=Math.min(N.roof-1-N.R,N.by+N.vy); N.vy=Math.min(0.2,N.vy+0.05); }
    }
    if(key==='fall'){
      // off the roof and down to the street, gathering speed
      N.vx=Math.max(N.vx,0.6); N.vy+=0.12; N.bx+=N.vx; N.by+=N.vy;
      const floor=streetRow-1-N.R;
      if(N.by>=floor){ N.by=floor; if(!N.rolling){ N.rolling=true; nyShake=8; nyText("*BOOOM*",N.bx,floor-N.R-2,'#ffffff',22); } }
      if(nyT%3===0) nyText("AAAA!",Math.random()*COLS,streetRow-4,'#ffffff',8);
    }
    if(key==='roll'){
      // rolling along the street: the crowd ahead runs for it; buildings and stragglers get flattened
      N.rolling=true; N.by=streetRow-1-N.R;
      const endX=COLS-N.rx-2, speed=Math.max(0.5,(endX-N.bx)/Math.max(1,dur*0.9));
      N.bx=Math.min(endX,N.bx+speed);
      for(const p of N.crowd) if(!p.flat && p.x>N.bx+N.rx && p.x-N.bx<N.rx+12) p.x=Math.min(COLS-1,p.x+speed*(0.4+((p.seed%4)*0.25)));
      nyCrush();
      if(nyT%8===0) nyText(nyRand(["RUN!","AAAAA","*rumble*","NOT THE BALL"]),N.bx+N.rx+4,streetRow-5,'#ffffff',10);
    }
    if(key==='midnight'){
      if(nyT===2){ nyText("HAPPY NEW YEAR!",COLS/2,3,'#ffd040',dur,false); nyShake=2; }
      if(nyT%5===0) nyBurst(Math.random()*COLS,2+Math.random()*(streetRow*0.4));
      if(nyT%9===0) nyText(nyRand(["*BONG*","*pop*","WOOO!"]),Math.random()*COLS,streetRow-6,'#ffffff',10);
    }
    if(key==='after'){ if(nyT%9===0) nyBurst(Math.random()*COLS,2+Math.random()*(streetRow*0.4)); }

    if(nyShake>0.3){ stage.style.transform="translate("+((Math.random()-0.5)*2*nyShake).toFixed(1)+"px,"+((Math.random()-0.5)*2*nyShake).toFixed(1)+"px)"; nyShake*=0.86; }
    else { stage.style.transform=""; nyShake=0; }
    nyStep();
    nyRender(beat,f);
    sub.textContent=beat.cap; sub.style.color="#ffd040"; sub.style.textShadow="0 0 8px #c9a0ff";
    nyT++;
    if(nyT>=dur){ nyT=0; nyIdx++; if(nyIdx>=NY_BEATS.length){ phase='ny_hold'; } }
    timer=setTimeout(loop,80);
  }else if(phase==='ny_hold'){
    stage.style.transform="";
    nyStep(); nyT++;
    if(nyT%14===0) nyBurst(Math.random()*COLS,2+Math.random()*(streetRow*0.4));
    nyRender(null,0);
    cmd.textContent="$ _"; cmd.style.color="#0f0"; cmd.style.textShadow="0 0 14px #0f0";
    sub.textContent=NY_HOLD; sub.style.color="#ffd040"; sub.style.textShadow="0 0 8px #c9a0ff";
    sub.className="";
    timer=setTimeout(loop,140);
  }
}

function __m105_start(){
  attackMode='ny_run';
  cmd.style.color="#ffd040"; cmd.style.textShadow="0 0 20px #c9a0ff";
  nyStarted=false; phase='ny_run';
}

function __m105_reset(){
  nyStarted=false; nyT=0; nyIdx=0; NY=null; nyShake=0;
  stage.style.transform="";
}

registerMethod(105, { start: __m105_start, resetFn: __m105_reset, loopFn: __m105_loop, phaseNames: ['ny_run','ny_hold'] });
