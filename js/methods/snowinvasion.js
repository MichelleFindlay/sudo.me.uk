let ivStarted=false, ivT=0, ivIdx=0, IV=null, ivShake=0;

// ---- SNOW INVASION ----
// Snow falls in suspiciously straight lines, piles up into snowmen all over the city, and they all
// open their (red, glowing) eyes at once. They march on the centre and take the city a building at a
// time: snowball volleys freeze each one solid until it collapses. The humans fight back with
// hairdryers and a patio heater; a giant snowman-head mothership arrives with an ice beam; the city is
// declared permanent winter. Then on Boxing Day it rains. Colours are literal hex modes.
const IV_BEATS=[
  {key:'snow',     cap:"CHRISTMAS EVE. IT STARTS TO SNOW. HEAVILY. THE FLAKES ARE FALLING IN PERFECTLY STRAIGHT LINES, WHICH ISN'T HOW SNOW WORKS."},
  {key:'rise',     cap:"ALL OVER THE CITY, THE SNOW PILES UP INTO SHAPES. ROUND SHAPES. STACKED ROUND SHAPES."},
  {key:'eyes',     cap:"THEN, ALL AT ONCE, THEY OPEN THEIR EYES."},
  {key:'march',    cap:"THEY MARCH ON THE CITY CENTRE. THEY DON'T HAVE LEGS. THEY MARCH ANYWAY."},
  {key:'attack',   cap:"THEY TAKE THE CITY ONE BUILDING AT A TIME, FREEZING EACH ONE SOLID WITH VOLLEYS OF SNOWBALLS UNTIL IT COLLAPSES.", long:true},
  {key:'humans',   cap:"THE HUMANS FIGHT BACK WITH HAIRDRYERS, KETTLES, AND ONE VERY ENTHUSIASTIC MAN WITH A PATIO HEATER."},
  {key:'mother',   cap:"THEN THE MOTHERSHIP ARRIVES.", long:true},
  {key:'winter',   cap:"THE CITY IS DECLARED A PERMANENT WINTER. ALL SUMMERS ARE CANCELLED UNTIL FURTHER NOTICE."},
  {key:'rain',     cap:"AND THEN, ON BOXING DAY, IT RAINS.", long:true}
];
const IV_HOLD="THE SNOWMEN HAVE MELTED. THE CITY HAS NOT RECOVERED. — press RESET";
const IV_ICE=['#e8f6ff','#bfe6ff','#ffffff','#9fd0f0'];

function ivDur(beat){ const read=Math.max(40, Math.ceil(beat.cap.length*0.8)); return beat.long ? Math.max(read, 110) : read; }
function ivRand(a){ return a[(Math.random()*a.length)|0]; }
function ivPlace(grid,mg,art,left,top,col){
  for(let i=0;i<art.length;i++){
    const r=Math.round(top)+i; if(r<0||r>=ROWS) continue;
    for(let j=0;j<art[i].length;j++){
      const ch=art[i][j], c=Math.round(left)+j; if(ch===" "||c<0||c>=COLS) continue;
      setCh(grid,r,c,ch); setMode(mg,r,c,typeof col==='function'?col(ch,i,j):col);
    }
  }
}
function ivText(s,x,y,col,life,rise){ IV.texts.push({s,x,y,col:col||'#ffffff',life:life||20,rise:rise!==false}); }
function ivPart(o){ IV.parts.push(Object.assign({vx:0,vy:0,g:0,life:20,col:'#ffffff',ch:'*'},o)); }
// the buildings still standing, as objects with a frozen level and a hit count
function ivStanding(){ return IV.buildings.filter(b=>!b.down); }
// how much of the city has fallen so far (0..1)
function ivDownShare(){ return IV.buildings.length ? IV.buildings.filter(b=>b.down).length/IV.buildings.length : 1; }
// knock a building down for good
function ivCollapse(b){
  b.down=true; let top=streetRow;
  for(let c=b.l;c<=b.r;c++){ for(let r=0;r<streetRow;r++){ if(cityGridArr[r][c]!==" "){ top=Math.min(top,r); setCh(cityGridArr,r,c," "); } } if(Math.random()<0.7) setCh(cityGridArr,streetRow-1,c,ivRand(["*",".","o","_"])); }
  ivShake=Math.max(ivShake,4);
  ivText(ivRand(["*CRACK*","*SHATTER*","*KRSSSH*"]),(b.l+b.r)/2,Math.max(1,top-1),'#bfe6ff',16);
  for(let q=0;q<18;q++) ivPart({x:(b.l+b.r)/2,y:top+Math.random()*(streetRow-top),vx:(Math.random()-0.5)*2,vy:-Math.random(),g:0.1,ch:ivRand(['*','.','#',':']),col:ivRand(IV_ICE),life:16});
}

function ivInit(){
  ivStarted=true; ivT=0; ivIdx=0; ivShake=0;
  if(cityGridArr.length!==ROWS){ cityGridArr=buildCity(); }
  IV={ buildings:cityBuildingSpans().map(([l,r])=>({l,r,ice:0,hits:0,down:false})), men:[], humans:[], parts:[], texts:[], flakes:[],
       awake:false, ship:null, beam:null, white:0, raining:false };
  // the snowmen form along the street, spread across the city
  const n=Math.max(5,Math.round(COLS/14));
  for(let i=0;i<n;i++) IV.men.push({x:Math.round((i+0.5)*COLS/n+(Math.random()-0.5)*3), grow:0, melt:0, cool:(Math.random()*20)|0});
  for(let i=0;i<Math.round(COLS*0.5);i++) IV.flakes.push({x:Math.random()*COLS, y:Math.random()*streetRow, v:0.3+Math.random()*0.15});
  document.body.style.background="#0a1024";
}

function ivRender(beat,f){
  if(cityGridArr.length!==ROWS){ cityGridArr=buildCity(); }
  const I=IV, grid=cityGridArr.slice(), mg=modeGridFill(ROWS,COLS,'city');
  // frozen buildings (and, in permanent winter, everything) glazed in ice
  for(const b of I.buildings){ if(b.down) continue; const lvl=Math.max(b.ice,I.white);
    if(lvl>0) for(let c=b.l;c<=b.r;c++) for(let r=0;r<streetRow;r++) if(grid[r][c]!==" " && ((r*7+c*13)%10)/10<lvl) setMode(mg,r,c,ivRand(IV_ICE)); }
  // snow in straight lines (or rain at the end)
  for(const s of I.flakes){ const r=Math.round(s.y), c=Math.round(s.x); if(r>=0&&r<streetRow&&c>=0&&c<COLS&&grid[r][c]===" "){ setCh(grid,r,c,I.raining?"|":"*"); setMode(mg,r,c,I.raining?'#4da6ff':'#e8f0ff'); } }
  // the snowmen: built bottom-up, eyes glowing once they wake, shrinking as they melt
  for(const m of I.men){
    const full=[" __ ","(oo)","(  )","(  )"], h=Math.max(0,Math.round(full.length*m.grow*(1-m.melt)));
    if(m.melt>=1||h===0){ if(m.melt>0){ ivPlace(grid,mg,["~~~~"],m.x-1,streetRow-1,'#9fd0f0'); } continue; }
    const art=full.slice(full.length-h);
    ivPlace(grid,mg,art,m.x-1,streetRow-art.length,(ch)=>ch==='_'?'#8a8a98':ch==='o'?(I.awake?((ivT>>1)%2?'#ff2020':'#ff6060'):'#3a3a44'):'#f4f8ff');
  }
  // the humans, fighting back with heat
  for(const h of I.humans) ivPlace(grid,mg,[" o ","/|~"],h.x-1,streetRow-2,(ch,i)=>i===0?'#f0c8a0':ch==='~'?'#ff9500':'#80a0ff');
  // the mothership: an enormous snowman head with a top hat, coal eyes and a carrot nose
  if(I.ship){
    const S=I.ship, R=S.R, rx=Math.round(R*1.7), cy=Math.round(S.y);
    for(let r=cy-R;r<=cy+R;r++) for(let c=Math.round(S.x-rx);c<=Math.round(S.x+rx);c++){
      if(r<0||r>=ROWS||c<0||c>=COLS) continue; const dx=(c-S.x)/rx, dy=(r-cy)/R; if(dx*dx+dy*dy>1) continue;
      setCh(grid,r,c,dx*dx+dy*dy>0.8?"o":" "); setMode(mg,r,c,'#f4f8ff'); }
    ivPlace(grid,mg,["  ________  ","  |      |  ","__|______|__"],S.x-6,cy-R-3,'#3a3a44');
    ivPlace(grid,mg,["@"],S.x-Math.round(rx*0.45),cy-1,I.raining?'#9aa0b0':'#ff2020');
    ivPlace(grid,mg,["@"],S.x+Math.round(rx*0.45)-1,cy-1,I.raining?'#9aa0b0':'#ff2020');
    ivPlace(grid,mg,[">>>"],S.x,cy,'#ff9500');
    ivPlace(grid,mg,[". . . ."],S.x-3,cy+2,'#3a3a44');
  }
  // the ice beam
  if(I.beam){ const B=I.beam; for(let r=Math.round(B.y0);r<streetRow;r++) for(const dc of [-1,0,1]){ const c=Math.round(B.x)+dc; if(c>=0&&c<COLS&&r>=0){ setCh(grid,r,c,(r+ivT)%2?"|":":"); setMode(mg,r,c,ivRand(IV_ICE)); } } }
  for(const p of I.parts){ const r=Math.round(p.y), c=Math.round(p.x); if(r>=0&&r<ROWS&&c>=0&&c<COLS){ setCh(grid,r,c,p.ch); setMode(mg,r,c,p.col); } }
  for(const t of I.texts){ const r=Math.round(t.y); if(r<0||r>=ROWS) continue; const l=Math.max(0,Math.min(COLS-t.s.length,Math.round(t.x-t.s.length/2))); for(let j=0;j<t.s.length;j++){ setCh(grid,r,l+j,t.s[j]); setMode(mg,r,l+j,t.col); } }
  scene.innerHTML=paint(grid,mg,'city');
}

function ivStep(){
  const I=IV;
  // snow falls dead straight (no drift at all); rain falls faster
  for(const s of I.flakes){ s.y+=I.raining?0.9:s.v; if(s.y>=streetRow){ s.y=0; s.x=Math.random()*COLS; } }
  for(const p of I.parts){
    p.x+=p.vx; p.y+=p.vy; p.vy+=p.g; p.life--;
    if(p.ball && p.target && !p.target.down && p.x>=p.target.l-1 && p.x<=p.target.r+1 && p.y>=p.hitY){   // a snowball hits its building
      p.life=0; p.target.hits++; p.target.ice=Math.min(1,p.target.ice+0.2);
      ivPart({x:p.x,y:p.y,vx:(Math.random()-0.5)*0.8,vy:-0.3,g:0.08,ch:"*",col:'#ffffff',life:6});
      // snowballs alone bring down up to ~45% of the city; past that they only freeze (the mothership finishes the job)
      if(p.target.hits>=5 && ivDownShare()<0.45) ivCollapse(p.target);
    }
  }
  I.parts=I.parts.filter(p=>p.life>0 && p.x>=-2 && p.x<COLS+2 && p.y>=-3 && p.y<ROWS);
  for(const t of I.texts){ t.life--; if(t.rise && t.life%3===0) t.y--; }
  I.texts=I.texts.filter(t=>t.life>0);
}
// a snowman lobs a snowball at the nearest standing building
function ivThrow(m){
  const up=ivStanding(); if(!up.length) return;
  const b=up.reduce((a,q)=>Math.abs((q.l+q.r)/2-m.x)<Math.abs((a.l+a.r)/2-m.x)?q:a);
  const tx=(b.l+b.r)/2, ty=streetRow-3-Math.random()*Math.max(2,(streetRow-3)*0.5), t=14;
  ivPart({x:m.x+1,y:streetRow-4,vx:(tx-m.x)/t,vy:(ty-(streetRow-4))/t-0.5*0.12*t,g:0.12,ch:"o",col:'#ffffff',life:t+10,ball:true,target:b,hitY:ty-1});
}

function __m108_loop(){
  if(phase==='iv_run'){
    if(!ivStarted) ivInit();
    const beat=IV_BEATS[ivIdx], dur=ivDur(beat), f=ivT/Math.max(1,dur-1), key=beat.key, I=IV;

    if(key==='snow'){ if(ivT===Math.round(dur*0.6)) ivText("...that's not right",COLS/2,3,'#9ad',24); }
    if(key==='rise'){ for(const m of I.men) m.grow=Math.min(1,Math.max(0,f*1.4-(m.x/COLS)*0.3)); }
    if(key==='eyes'){
      for(const m of I.men) m.grow=1;
      if(ivT===Math.round(dur*0.35)){ I.awake=true; ivShake=2; ivText("*BLINK*",COLS/2,streetRow-8,'#ff3030',22); }
    }
    if(key==='march'){
      // sliding in towards the middle, crunching
      for(const m of I.men){ const tx=COLS/2+(m.x-COLS/2)*0.75; m.x+=Math.sign(tx-m.x)*Math.min(Math.abs(tx-m.x),0.15); }
      if(ivT%8===0) ivText("*crunch*",ivRand(I.men).x+1,streetRow-6,'#e8f0ff',8);
    }
    if(key==='attack'||key==='humans'){
      for(const m of I.men){ if(m.melt>0) continue; if(--m.cool<=0){ ivThrow(m); m.cool=10+((Math.random()*10)|0); } }
      if(key==='humans'){
        if(ivT===0) for(let i=0;i<Math.max(3,Math.round(COLS/40));i++) I.humans.push({x:Math.round(COLS*(0.15+Math.random()*0.7))});
        // heat streams at the nearest snowman, which slowly melts
        for(const h of I.humans){
          const m=I.men.filter(q=>q.melt<1).reduce((a,q)=>!a||Math.abs(q.x-h.x)<Math.abs(a.x-h.x)?q:a,null); if(!m) continue;
          if(ivT%2===0) ivPart({x:h.x+1,y:streetRow-2,vx:Math.sign(m.x-h.x)*0.9,vy:-0.05,ch:"~",col:ivRand(['#ff9500','#ff5020']),life:Math.max(3,Math.round(Math.abs(m.x-h.x)/0.9))});
          if(Math.abs(m.x-h.x)<14) m.melt=Math.min(1,m.melt+0.012);
        }
        if(ivT%14===0) ivText(ivRand(["*hissss*","TAKE THAT","*vrrrrrr*"]),ivRand(I.humans).x,streetRow-5,'#ff9500',10);
      }
    }
    if(key==='mother'){
      // the mothership comes down out of the sky and turns its ice beam on the city, one building after another
      const R=Math.max(3,Math.min(6,Math.round(streetRow*0.2)));
      if(ivT===0){ I.ship={x:COLS/2, y:-R-4, R}; I.humans=[]; ivShake=3; }
      I.ship.y=Math.min(R+4, I.ship.y+0.25);
      if(I.ship.y>=R+3){
        if(!I.beam || I.beam.t<=0){ const up=ivStanding(); if(up.length){ const b=ivRand(up); I.beam={x:(b.l+b.r)/2, y0:I.ship.y+R, t:12, b}; ivText("*ZZZZAP*",(b.l+b.r)/2,Math.round(I.ship.y+R)+2,'#bfe6ff',10); } }
        if(I.beam){ I.beam.t--; I.beam.b.ice=Math.min(1,I.beam.b.ice+0.1); if(I.beam.t<=0){ if(!I.beam.b.down && ivDownShare()<0.7) ivCollapse(I.beam.b); I.beam=null; } }
        I.ship.x=COLS/2+Math.sin(ivT*0.03)*COLS*0.2;
      }
      for(const m of I.men) if(--m.cool<=0 && m.melt<1){ ivThrow(m); m.cool=14+((Math.random()*10)|0); }
    }
    if(key==='winter'){
      I.beam=null; I.white=Math.min(1,f*1.5);
      for(const s of I.flakes) s.v=0.5;
      if(ivT===Math.round(dur*0.3)) ivText("SUMMER: CANCELLED",COLS/2,2,'#bfe6ff',Math.round(dur*0.7),false);
    }
    if(key==='rain'){
      // rain: the snowmen melt into puddles, the ice goes, and the mothership drips and retreats
      I.raining=true; I.white=Math.max(0,1-f*2);
      for(const b of I.buildings) b.ice=Math.max(0,b.ice-0.02);
      for(const m of I.men) m.melt=Math.min(1,m.melt+0.02);
      if(I.ship){ I.ship.y-=f>0.4?0.3:0; if(ivT%3===0) ivPart({x:I.ship.x+(Math.random()-0.5)*I.ship.R*3,y:I.ship.y+I.ship.R,vx:0,vy:0.4,g:0.05,ch:"'",col:'#9fd0f0',life:20}); if(I.ship.y<-I.ship.R-6) I.ship=null; }
      if(ivT%16===0) ivText(ivRand(["*drip*","*splosh*","noooo"]),Math.random()*COLS,streetRow-4,'#9fd0f0',10);
    }

    if(ivShake>0.3){ stage.style.transform="translate("+((Math.random()-0.5)*2*ivShake).toFixed(1)+"px,"+((Math.random()-0.5)*2*ivShake).toFixed(1)+"px)"; ivShake*=0.86; }
    else { stage.style.transform=""; ivShake=0; }
    ivStep();
    ivRender(beat,f);
    sub.textContent=beat.cap; sub.style.color="#bfe6ff"; sub.style.textShadow="0 0 8px #ff2020";
    ivT++;
    if(ivT>=dur){ ivT=0; ivIdx++; if(ivIdx>=IV_BEATS.length){ phase='iv_hold'; } }
    timer=setTimeout(loop,80);
  }else if(phase==='iv_hold'){
    stage.style.transform="";
    ivStep(); ivT++;
    ivRender(null,0);
    cmd.textContent="$ _"; cmd.style.color="#0f0"; cmd.style.textShadow="0 0 14px #0f0";
    sub.textContent=IV_HOLD; sub.style.color="#bfe6ff"; sub.style.textShadow="0 0 8px #ff2020";
    sub.className="";
    timer=setTimeout(loop,140);
  }
}

function __m108_start(){
  attackMode='iv_run';
  cmd.style.color="#e8f6ff"; cmd.style.textShadow="0 0 20px #ff2020";
  ivStarted=false; phase='iv_run';
}

function __m108_reset(){
  ivStarted=false; ivT=0; ivIdx=0; IV=null; ivShake=0;
  stage.style.transform="";
}

registerMethod(108, { start: __m108_start, resetFn: __m108_reset, loopFn: __m108_loop, phaseNames: ['iv_run','iv_hold'] });
