let ckStarted=false, ckT=0, ckIdx=0, CK=null, ckShake=0;

// ---- THE CRACKER ----
// A giant Christmas cracker lies across the middle of the city with a tug-of-war team on each end.
// It has been given far too much gunpowder. They heave, it stretches, and BANG: a good portion of the
// city goes. When the smoke clears someone reads out the joke (nobody laughs), and then the paper hat,
// which is enormous, is lowered over the entire city. Colours are literal hex modes.
const CK_BEATS=[
  {key:'setup',   cap:"CHRISTMAS DAY. A GIANT CHRISTMAS CRACKER IS LAID ACROSS THE MIDDLE OF THE CITY. A TUG-OF-WAR TEAM TAKES EACH END."},
  {key:'powder',  cap:"SOMEBODY HAS PUT A LITTLE TOO MUCH GUNPOWDER IN THE SNAP. QUITE A LOT TOO MUCH."},
  {key:'heave',   cap:"HEAVE."},
  {key:'heave2',  cap:"HEAVE!"},
  {key:'bang',    cap:"BANG."},
  {key:'smoke',   cap:"WHEN THE SMOKE CLEARS, A GOOD PORTION OF THE CITY HAS GONE."},
  {key:'joke',    cap:"SOMEBODY WANDERS OVER, PICKS UP THE LITTLE SLIP OF PAPER, AND READS OUT THE JOKE.", say:"WHAT DO YOU GET IF YOU PULL A CRACKER THIS BIG?"},
  {key:'punch',   cap:"...", say:"A MUCH SMALLER CITY."},
  {key:'silence', cap:"NOBODY LAUGHS."},
  {key:'hat',     cap:"THEN THE PAPER HAT. IT IS ENORMOUS. IT GOES OVER THE ENTIRE CITY.", long:true},
  {key:'after',   cap:"MERRY CHRISTMAS. THE CITY IS WEARING THE HAT. IT DOESN'T SUIT IT."}
];
const CK_HOLD="THE CITY IS WEARING THE HAT. \u2014 press RESET";
const CK_HATS=[['#ff4040','#ff9090'],['#ffd040','#ffe9a0'],['#40c060','#90e0a0'],['#4080ff','#90b8ff'],['#c060ff','#dca0ff']];
const CK_FIRE=['#ff5020','#ff9500','#ffd040','#ffffff'];

function ckDur(beat){ const read=Math.max(40, Math.ceil(beat.cap.length*0.8)); return beat.long ? Math.max(read, 70) : read; }
function ckRand(a){ return a[(Math.random()*a.length)|0]; }
function ckPlace(grid,mg,art,left,top,col){
  for(let i=0;i<art.length;i++){
    const r=Math.round(top)+i; if(r<0||r>=ROWS) continue;
    for(let j=0;j<art[i].length;j++){
      const ch=art[i][j], c=Math.round(left)+j; if(ch===" "||c<0||c>=COLS) continue;
      setCh(grid,r,c,ch); setMode(mg,r,c,typeof col==='function'?col(ch,i,j):col);
    }
  }
}
function ckText(s,x,y,col,life,rise){ CK.texts.push({s,x,y,col:col||'#ffffff',life:life||20,rise:rise!==false}); }
function ckBubble(grid,mg,x,top,text){ const len=text.length+4; mtDrawBubble(grid,mg,Math.max(Math.ceil(len/2),Math.min(COLS-1-Math.ceil(len/2),Math.round(x))),Math.round(top),text); }
function ckPart(o){ CK.parts.push(Object.assign({vx:0,vy:0,g:0,life:20,col:'#ffffff',ch:'*'},o)); }

// one half of the cracker (3 rows): a pinched end, then the striped tube up to the middle
function ckHalf(len,left){
  const body=Array.from({length:len},(_,k)=>k%4===0?"*":"#").join("");
  return left ? ["\\  "+"_".repeat(len), " >="+body, "/  "+"-".repeat(len)] : ["_".repeat(len)+"  /", body+"=< ", "-".repeat(len)+"  \\"];
}

function ckInit(){
  ckStarted=true; ckT=0; ckIdx=0; ckShake=0;
  if(cityGridArr.length!==ROWS){ cityGridArr=buildCity(); }
  const half=Math.max(8,Math.round(COLS*0.14));
  CK={ cx:Math.round(COLS/2), half, gap:0, pull:0, R:Math.max(10,Math.round(COLS*0.22)), banged:false, ring:-1, smoke:0,
       team:[], reader:null, slip:false, hatY:-12, hat:ckRand(CK_HATS), hatOn:false, parts:[], texts:[] };
  // each team: a line of people holding the rope, out from each end of the cracker
  const n=Math.max(3,Math.min(6,Math.round(COLS/30)));
  for(let k=0;k<n;k++){ CK.team.push({side:-1, k, flung:false}); CK.team.push({side:1, k, flung:false}); }
  // (the cracker lies in front of the buildings rather than clearing a gap for itself: clearing would
  // cut away ground-floor walls, which cityBuildingSpans() relies on to find whole buildings)
  document.body.style.background="#0a0c1a";
}
// where the end of the cracker (and the rope) is on each side
function ckEnd(side){ return side<0 ? CK.cx-CK.gap/2-CK.half-3 : CK.cx+CK.gap/2+CK.half+3; }
function ckPersonX(p){ return ckEnd(p.side)+p.side*(3+p.k*4+CK.pull); }

function ckRender(beat,f){
  if(cityGridArr.length!==ROWS){ cityGridArr=buildCity(); }
  const key=beat?beat.key:'hold', C=CK, grid=cityGridArr.slice(), mg=modeGridFill(ROWS,COLS,'city');
  // the cracker, in two halves pulling apart, gunpowder glinting through the gap
  if(!C.banged){
    const L=ckHalf(C.half,true), R=ckHalf(C.half,false), top=streetRow-3;
    ckPlace(grid,mg,L,C.cx-C.gap/2-L[0].length,top,(ch)=>ch==='#'?'#e02020':ch==='*'?'#ffd040':'#c8ccd4');
    ckPlace(grid,mg,R,C.cx+C.gap/2,top,(ch)=>ch==='#'?'#e02020':ch==='*'?'#ffd040':'#c8ccd4');
    if(C.gap>0) for(let c=Math.round(C.cx-C.gap/2);c<=Math.round(C.cx+C.gap/2);c++){ if(c<0||c>=COLS) continue; setCh(grid,top+1,c,ckRand(["!","*","."])); setMode(mg,top+1,c,ckRand(CK_FIRE)); }
    // the ropes and the teams, leaning back
    for(const side of [-1,1]){
      const e=ckEnd(side), far=e+side*(3+C.team.filter(p=>p.side===side).length*4+C.pull);
      for(let c=Math.round(Math.min(e,far));c<=Math.round(Math.max(e,far));c++) if(c>=0&&c<COLS){ setCh(grid,streetRow-2,c,"-"); setMode(mg,streetRow-2,c,'#c8a070'); }
    }
    for(const p of C.team){ if(p.flung) continue; const x=ckPersonX(p);
      ckPlace(grid,mg,p.side<0?["o  ","\\|-","/ \\"]:["  o","-|/","/ \\"],x-1,streetRow-3,(ch,i)=>i===0?'#f0c8a0':(p.side<0?'#4080ff':'#40c060')); }
  }
  // the reader and the slip of paper
  if(C.slip) ckPlace(grid,mg,["[=]"],C.cx-1,streetRow-1,'#ffffff');
  if(C.reader) ckPlace(grid,mg,[" o ","/|[","/ \\"],C.reader.x-1,streetRow-3,(ch,i)=>ch==='['?'#ffffff':i===0?'#f0c8a0':'#c08030');
  // the shockwave
  if(C.ring>=0) for(let a=0;a<=Math.PI;a+=0.035){
    const c=Math.round(C.cx+Math.cos(a)*C.ring), r=Math.round(streetRow-1-Math.sin(a)*C.ring*0.45);
    if(r>=0&&r<streetRow&&c>=0&&c<COLS){ setCh(grid,r,c,(a*25|0)%2?"~":"*"); setMode(mg,r,c,ckRand(CK_FIRE)); }
  }
  for(const p of C.parts){ const r=Math.round(p.y), c=Math.round(p.x); if(r>=0&&r<ROWS&&c>=0&&c<COLS){ setCh(grid,r,c,p.ch); setMode(mg,r,c,p.col); } }
  // the paper hat: a zigzag crown as wide as the city, lowered over everything
  if(C.hatOn){
    const P=10, band=Math.round(C.hatY);
    for(let c=0;c<COLS;c++){
      const k=c%P, zig=Math.round(P/2-Math.abs(k-P/2)), topR=band-zig;
      for(let r=topR;r<=band+2;r++){ if(r<0||r>=ROWS) continue;
        let ch, col=C.hat[1];
        if(r>band){ ch="="; col=C.hat[0]; }
        else if(r===topR){ ch = zig===P/2 ? "^" : zig===0 ? "v" : (k<P/2 ? "/" : "\\"); col=C.hat[0]; }
        else ch=((r+c)%3===0)?"~":" ";
        if(ch===" ") ch="."; setCh(grid,r,c,ch); setMode(mg,r,c,col);
      }
    }
  }
  for(const t of C.texts){ const r=Math.round(t.y); if(r<0||r>=ROWS) continue; const l=Math.max(0,Math.min(COLS-t.s.length,Math.round(t.x-t.s.length/2))); for(let j=0;j<t.s.length;j++){ setCh(grid,r,l+j,t.s[j]); setMode(mg,r,l+j,t.col); } }
  if(beat && beat.say && f>0.1 && f<0.97 && C.reader) ckBubble(grid,mg,C.reader.x,streetRow-3,beat.say);
  scene.innerHTML=paint(grid,mg,'city');
}

function ckStep(){
  const C=CK;
  for(const p of C.parts){ p.x+=p.vx; p.y+=p.vy; p.vy+=p.g; p.vx*=(p.drag||1); p.life--; }
  C.parts=C.parts.filter(p=>p.life>0 && p.x>=-2 && p.x<COLS+2 && p.y>=-3 && p.y<ROWS);
  for(const t of C.texts){ t.life--; if(t.rise && t.life%3===0) t.y--; }
  C.texts=C.texts.filter(t=>t.life>0);
}

function __m106_loop(){
  if(phase==='ck_run'){
    if(!ckStarted) ckInit();
    const beat=CK_BEATS[ckIdx], dur=ckDur(beat), f=ckT/Math.max(1,dur-1), key=beat.key, C=CK;

    if(key==='setup'){ if(ckT%14===0){ const side=ckT%28===0?-1:1; ckText(side<0?"BLUE TEAM!":"GREEN TEAM!",ckEnd(side)+side*10,streetRow-6,side<0?'#4080ff':'#40c060',12); } }
    if(key==='powder'){
      if(ckT%6===0) ckPart({x:C.cx+(Math.random()-0.5)*C.half,y:streetRow-2,vx:(Math.random()-0.5)*0.4,vy:-0.4,ch:"*",col:ckRand(CK_FIRE),life:6});
      if(ckT===Math.round(dur*0.5)) ckText("GUNPOWDER x1000",C.cx,streetRow-7,'#ff5020',30);
    }
    if(key==='heave'||key==='heave2'){
      // both teams heave on the beat; the cracker stretches open, and shakes harder each time
      const big=key==='heave2', beatOn=(ckT%14)<7;
      C.pull=beatOn?1:0; C.gap=Math.min(big?6:3, C.gap+(beatOn?0.06:0));
      if(ckT%14===0){ ckText("HEAVE!",ckEnd(-1)-8,streetRow-6,'#4080ff',10); ckText("HEAVE!",ckEnd(1)+8,streetRow-6,'#40c060',10); ckShake=Math.max(ckShake,big?2:1); }
      if(big && f>0.8 && ckT%3===0) ckText("*creeeak*",C.cx,streetRow-6,'#ffd040',6);
    }
    if(key==='bang'){
      if(!C.banged){
        C.banged=true; ckShake=12;
        flash.style.transition="opacity 0.05s"; flash.style.opacity=1;
        setTimeout(()=>{ flash.style.transition="opacity 1.1s"; flash.style.opacity=0; }, 90);
        // a good portion of the city: every building within R of the cracker, and half of those a bit further out
        for(const [l,r] of cityBuildingSpans()){
          const d=Math.abs((l+r)/2-C.cx); if(d>C.R*1.4) continue;
          if(d>C.R && Math.random()>=0.5) continue;
          for(let c=l;c<=r;c++){ for(let rr=0;rr<streetRow;rr++) setCh(cityGridArr,rr,c," "); if(Math.random()<0.6) setCh(cityGridArr,streetRow-1,c,ckRand([".",",","_","#"])); }
        }
        ckText("*** B A N G ***",C.cx,streetRow-12,'#ffd040',30);
        for(let k=0;k<140;k++){ const a=-Math.random()*Math.PI, sp=0.4+Math.random()*2.4;
          ckPart({x:C.cx,y:streetRow-2,vx:Math.cos(a)*sp*1.7,vy:Math.sin(a)*sp,g:0.07,ch:ckRand(['#','*','%','.','@']),col:ckRand(CK_FIRE.concat(['#8a8f99','#e02020','#ffd040'])),life:22+((Math.random()*14)|0)}); }
        // the tug-of-war teams, flung in opposite directions
        for(const p of C.team){ p.flung=true; ckPart({x:ckPersonX(p),y:streetRow-2,vx:p.side*(1.2+Math.random()*1.2),vy:-1-Math.random(),g:0.06,ch:"o",col:p.side<0?'#4080ff':'#40c060',life:40}); }
      }
      C.ring=f<0.8 ? f/0.8*COLS*0.7 : -1;
    }
    if(key==='smoke'){
      C.ring=-1;
      for(let k=0;k<3;k++) ckPart({x:C.cx+(Math.random()-0.5)*C.R*2,y:streetRow-1-Math.random()*4,vx:(Math.random()-0.5)*0.3,vy:-0.2-Math.random()*0.2,ch:ckRand(['~','o','.']),col:ckRand(['#8a8f99','#6a6f78','#a8acb4']),life:24});
    }
    if(key==='joke'){
      if(ckT===0){ C.slip=true; C.reader={x:-2}; }
      C.reader.x=Math.min(C.cx-3, C.reader.x+0.8);
      if(Math.abs(C.reader.x-(C.cx-3))<0.5) C.slip=false;    // picked up
    }
    if(key==='silence'){ if(ckT===Math.round(dur*0.3)) ckText("...",C.reader?C.reader.x:C.cx,streetRow-6,'#c8ccd4',24); if(ckT===Math.round(dur*0.7)) ckText("*cough*",C.cx+12,streetRow-5,'#c8ccd4',16); }
    if(key==='hat'){
      // the enormous paper crown comes down from the sky until its band sits over the city
      C.hatOn=true; const rest=Math.max(6,Math.round(streetRow*0.4));
      C.hatY=-8+(rest+8)*Math.min(1,f*1.25);
      if(ckT===Math.round(dur*0.85)){ ckShake=3; ckText("*rustle*",C.cx,Math.round(C.hatY)+5,'#ffffff',20); }
    }
    if(key==='after'){ C.hatOn=true; }

    if(ckShake>0.3){ stage.style.transform="translate("+((Math.random()-0.5)*2*ckShake).toFixed(1)+"px,"+((Math.random()-0.5)*2*ckShake).toFixed(1)+"px)"; ckShake*=0.86; }
    else { stage.style.transform=""; ckShake=0; }
    ckStep();
    ckRender(beat,f);
    sub.textContent=beat.cap; sub.style.color="#ffd040"; sub.style.textShadow="0 0 8px #e02020";
    ckT++;
    if(ckT>=dur){ ckT=0; ckIdx++; if(ckIdx>=CK_BEATS.length){ phase='ck_hold'; } }
    timer=setTimeout(loop,80);
  }else if(phase==='ck_hold'){
    stage.style.transform="";
    ckStep(); ckT++;
    ckRender(null,0);
    cmd.textContent="$ _"; cmd.style.color="#0f0"; cmd.style.textShadow="0 0 14px #0f0";
    sub.textContent=CK_HOLD; sub.style.color="#ffd040"; sub.style.textShadow="0 0 8px #e02020";
    sub.className="";
    timer=setTimeout(loop,140);
  }
}

function __m106_start(){
  attackMode='ck_run';
  cmd.style.color="#ffd040"; cmd.style.textShadow="0 0 20px #e02020";
  ckStarted=false; phase='ck_run';
}

function __m106_reset(){
  ckStarted=false; ckT=0; ckIdx=0; CK=null; ckShake=0;
  stage.style.transform="";
}

registerMethod(106, { start: __m106_start, resetFn: __m106_reset, loopFn: __m106_loop, phaseNames: ['ck_run','ck_hold'] });
