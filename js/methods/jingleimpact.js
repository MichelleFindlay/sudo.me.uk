let jiStarted=false, jiT=0, jiIdx=0, J=null, jiShake=0;

// ---- JINGLE IMPACT ----
// Santa comes down out of the sky like an asteroid: a red streak, then a fireball with a sleigh in it
// (he's still waving), then impact. A crater, a shockwave, the buildings nearest the impact flattened
// and some of the ones further out, presents everywhere, and Santa climbs out of the crater.
// Colours are literal hex modes.
const JI_BEATS=[
  {key:'sky',    cap:"CHRISTMAS EVE, 23:57. SOMETHING RED AND VERY FAST IS COMING DOWN OUT OF THE SKY."},
  {key:'close',  cap:"IT'S SANTA. HE'S ON FIRE. HE'S STILL WAVING."},
  {key:'impact', cap:"IMPACT."},
  {key:'settle', cap:"THE DUST SETTLES. SANTA CLIMBS OUT OF THE CRATER, DUSTS OFF HIS BEARD AND SAYS...", say:"WELL, THAT'S THE NAUGHTY LIST SORTED"}
];
const JI_HOLD="CITY PARTLY DESTROYED. CHRISTMAS SAVED. \u2014 press RESET";

const JI_FAR=["(@)"];                                       // the fireball, still high up
const JI_NEAR=[" ~*~*~ ","*(o.o)*","*\\[##]/"];               // close enough to see who it is
const JI_SANTA=["  *  "," /#\\ ","(o.o)","{~~~}","/###\\"," | | "];
const JI_FIRE=['#ff5020','#ff9500','#ffd040','#ff3010'];
const JI_FESTIVE=['#ff4040','#30c050','#ffd040','#ffffff','#40a0ff','#ff70d0'];

function jiDur(text){ return Math.max(40, Math.ceil(text.length*0.8)); }
function jiRand(a){ return a[(Math.random()*a.length)|0]; }
function jiPlace(grid,mg,art,left,top,col){
  for(let i=0;i<art.length;i++){
    const r=Math.round(top)+i; if(r<0||r>=ROWS) continue;
    for(let j=0;j<art[i].length;j++){
      const ch=art[i][j], c=Math.round(left)+j; if(ch===" "||c<0||c>=COLS) continue;
      setCh(grid,r,c,ch); setMode(mg,r,c,typeof col==='function'?col(ch,i,j):col);
    }
  }
}
function jiText(s,x,y,col,life){ J.texts.push({s,x,y,col:col||'#ffffff',life:life||20}); }
// (the row must be a whole number, or the drawing crashes)
function jiBubble(grid,mg,x,top,text){ const len=text.length+4; mtDrawBubble(grid,mg,Math.max(Math.ceil(len/2),Math.min(COLS-1-Math.ceil(len/2),Math.round(x))),Math.round(top),text); }
function jiPart(o){ J.parts.push(Object.assign({vx:0,vy:0,g:0,life:20,col:'#ffffff',ch:'*'},o)); }

function jiInit(){
  jiStarted=true; jiT=0; jiIdx=0; jiShake=0;
  if(cityGridArr.length!==ROWS){ cityGridArr=buildCity(); }
  J={ ix:Math.round(COLS*0.55), R:Math.max(6,Math.round(COLS*0.07)), x0:COLS+6, y0:-3, x:COLS+6, y:-3,
      parts:[], texts:[], snow:[], gifts:[], decided:{}, hit:false, ring:-1, santaY:null };
  for(let i=0;i<Math.round(COLS*0.3);i++) J.snow.push({x:Math.random()*COLS, y:Math.random()*streetRow, v:0.15+Math.random()*0.25});
  document.body.style.background="#05081a";
}

// knock down buildings: everything within R of the impact, and about half of those within 3R
function jiFlatten(ix,R){
  for(const [l,r] of cityBuildingSpans()){                // whole buildings, found by their walls
    const mid=(l+r)/2; if(Math.abs(mid-ix)>R*3) continue;
    const near=Math.abs(mid-ix)<=R+2;
    if(!near && Math.random()>=0.5) continue;               // this one's still standing
    for(let k=l;k<=r;k++){ for(let rr=0;rr<streetRow;rr++) setCh(cityGridArr,rr,k," "); if(Math.random()<0.6) setCh(cityGridArr,streetRow-1,k,jiRand([".",",","_","#"])); }
  }
  // the crater itself, down through the street
  for(let c=Math.max(0,ix-R); c<=Math.min(COLS-1,ix+R); c++) for(let rr=0;rr<=Math.min(ROWS-2,streetRow+1);rr++) setCh(cityGridArr,rr,c," ");
}

function jiRender(beat,f){
  if(cityGridArr.length!==ROWS){ cityGridArr=buildCity(); }
  const key=beat?beat.key:'hold', grid=cityGridArr.slice(), mg=modeGridFill(ROWS,COLS,'city');
  for(const s of J.snow){ const r=Math.round(s.y), c=Math.round(s.x); if(r>=0&&r<streetRow&&c>=0&&c<COLS&&grid[r][c]===" "){ setCh(grid,r,c,(c+r)%5?".":"*"); setMode(mg,r,c,'#dfe8ff'); } }
  if(J.hit){
    // the crater: a glowing rim and embers in the bottom
    const R=J.R;
    for(let c=J.ix-R;c<=J.ix+R;c++){ if(c<0||c>=COLS) continue;
      const edge=Math.abs(c-J.ix)>=R-1;
      setCh(grid,streetRow+1,c,edge?(c<J.ix?"\\":"/"):"_"); setMode(mg,streetRow+1,c,'#a05030');
      if(!edge && (c+jiT)%4===0){ setCh(grid,streetRow,c,"*"); setMode(mg,streetRow,c,jiRand(JI_FIRE)); } }
  }
  for(const g of J.gifts){ setCh(grid,streetRow-1,g.c,"#"); setMode(mg,streetRow-1,g.c,g.col); }
  if(!J.hit){
    const art=key==='sky'?JI_FAR:JI_NEAR;
    jiPlace(grid,mg,art,J.x-Math.floor(art[0].length/2),J.y-1,(ch)=>ch==='o'||ch==='.'?'#f0c8a0':ch==='#'?'#e02020':(ch==='['||ch===']')?'#ffd040':ch==='@'?'#ffffff':jiRand(JI_FIRE));
  }
  if(J.santaY!==null) jiPlace(grid,mg,JI_SANTA,J.ix-2,Math.round(J.santaY)-JI_SANTA.length+1,(ch,i)=>i===0||i===3?'#ffffff':i===2?'#f0c8a0':'#e02020');
  // the shockwave
  if(J.ring>=0) for(let a=0;a<=Math.PI;a+=0.04){
    const c=Math.round(J.ix+Math.cos(a)*J.ring), r=Math.round(streetRow-1-Math.sin(a)*J.ring*0.45);
    if(r>=0&&r<streetRow&&c>=0&&c<COLS){ setCh(grid,r,c,(a*25|0)%2?"~":"*"); setMode(mg,r,c,jiRand(JI_FIRE.concat(['#ffffff']))); }
  }
  for(const p of J.parts){ const r=Math.round(p.y), c=Math.round(p.x); if(r>=0&&r<ROWS&&c>=0&&c<COLS){ setCh(grid,r,c,p.ch); setMode(mg,r,c,p.col); } }
  for(const t of J.texts){ const r=Math.round(t.y); if(r<0||r>=ROWS) continue; const l=Math.max(0,Math.min(COLS-t.s.length,Math.round(t.x-t.s.length/2))); for(let j=0;j<t.s.length;j++){ setCh(grid,r,l+j,t.s[j]); setMode(mg,r,l+j,t.col); } }
  if(beat && beat.say && f>0.45 && f<0.97 && J.santaY!==null) jiBubble(grid,mg,J.ix,Math.round(J.santaY)-JI_SANTA.length+1,beat.say);
  scene.innerHTML=paint(grid,mg,'city');
}

function jiStep(){
  for(const s of J.snow){ s.y+=s.v; s.x+=Math.sin((s.y+s.x)*0.3)*0.15; if(s.y>=streetRow){ s.y=0; s.x=Math.random()*COLS; } }
  for(const p of J.parts){
    p.x+=p.vx; p.y+=p.vy; p.vy+=p.g; p.life--;
    if(p.gift && p.y>=streetRow-1){ p.life=0; const c=Math.round(p.x); if(c>=0&&c<COLS && Math.abs(c-J.ix)>J.R){ J.gifts.push({c,col:p.col}); if(J.gifts.length>300) J.gifts.shift(); } }
  }
  J.parts=J.parts.filter(p=>p.life>0 && p.x>=-2 && p.x<COLS+2 && p.y>=-4 && p.y<ROWS);
  for(const t of J.texts){ t.life--; if(t.life%3===0) t.y--; }
  J.texts=J.texts.filter(t=>t.life>0);
}

function __m99_loop(){
  if(phase==='ji_run'){
    if(!jiStarted) jiInit();
    const beat=JI_BEATS[jiIdx], dur=jiDur(beat.cap), f=jiT/Math.max(1,dur-1), key=beat.key;

    if(key==='sky'||key==='close'){
      // one long diagonal dive from the top right to the impact point, speeding up all the way
      const u=key==='sky' ? f*0.4 : 0.4+f*0.6, e=u*u;
      J.x=J.x0+(J.ix-J.x0)*e; J.y=J.y0+(streetRow-1-J.y0)*e;
      const big=key==='close';
      for(let k=0;k<(big?4:2);k++) jiPart({x:J.x+1+Math.random()*(big?4:2),y:J.y-1-Math.random()*(big?2:1),vx:0.5+Math.random()*0.6,vy:-0.3-Math.random()*0.4,ch:jiRand(['*','~','.']),col:jiRand(JI_FIRE),life:8+((Math.random()*6)|0)});
      if(big && jiT%3===0) jiPart({x:J.x,y:J.y,vx:(Math.random()-0.2)*1.2,vy:-Math.random()*0.4,g:0.06,ch:"#",col:jiRand(JI_FESTIVE),life:200,gift:true});   // presents shaking loose
      if(big && jiT%12===4) jiText(jiRand(["HO HO HOOOO","*wave*","HO HO HO!"]),J.x+3,J.y-3,'#ff8080',10);
      if(big && f>0.7) jiShake=Math.max(jiShake,1);
    }
    if(key==='impact'){
      if(!J.hit){
        J.hit=true; jiShake=10; jiFlatten(J.ix,J.R);
        flash.style.transition="opacity 0.05s"; flash.style.opacity=1;
        setTimeout(()=>{ flash.style.transition="opacity 1.0s"; flash.style.opacity=0; }, 80);
        jiText("*KA-BOOOOM*",J.ix,streetRow-12,'#ffd040',30);
        for(let k=0;k<100;k++){ const a=-Math.random()*Math.PI, sp=0.4+Math.random()*2;
          jiPart({x:J.ix,y:streetRow-1,vx:Math.cos(a)*sp*1.7,vy:Math.sin(a)*sp,g:0.08,ch:jiRand(['#','*','%','.','@']),col:jiRand(JI_FIRE.concat(['#8a8f99','#c8ccd4'])),life:20+((Math.random()*12)|0)}); }
        for(let k=0;k<40;k++) jiPart({x:J.ix,y:streetRow-2,vx:(Math.random()-0.5)*3.4,vy:-0.6-Math.random()*1.4,g:0.07,ch:"#",col:jiRand(JI_FESTIVE),life:200,gift:true});
      }
      J.ring=f<0.7 ? f/0.7*COLS*0.6 : -1;
      if(jiT%3===0) jiPart({x:J.ix+(Math.random()-0.5)*J.R,y:streetRow-1,vx:(Math.random()-0.5)*0.3,vy:-0.3,ch:"~",col:'#8a8f99',life:18});   // smoke
    }
    if(key==='settle'){
      J.ring=-1;
      if(J.santaY===null) J.santaY=streetRow+4;
      J.santaY=Math.max(streetRow-1,J.santaY-0.2);
      if(jiT===Math.round(dur*0.3)) jiText("*dusts off beard*",J.ix,streetRow-9,'#ffffff',18);
    }

    if(jiShake>0.3){ stage.style.transform="translate("+((Math.random()-0.5)*2*jiShake).toFixed(1)+"px,"+((Math.random()-0.5)*2*jiShake).toFixed(1)+"px)"; jiShake*=0.88; }
    else { stage.style.transform=""; jiShake=0; }
    jiStep();
    jiRender(beat,f);
    sub.textContent=beat.cap; sub.style.color="#ff8080"; sub.style.textShadow="0 0 8px #30a050";
    jiT++;
    if(jiT>=dur){ jiT=0; jiIdx++; if(jiIdx>=JI_BEATS.length){ phase='ji_hold'; } }
    timer=setTimeout(loop,80);
  }else if(phase==='ji_hold'){
    stage.style.transform="";
    jiStep(); jiT++;
    if(jiT%5===0) jiPart({x:J.ix+(Math.random()-0.5)*J.R,y:streetRow,vx:0,vy:-0.25,ch:"~",col:'#8a8f99',life:14});
    jiRender(null,0);
    cmd.textContent="$ _"; cmd.style.color="#0f0"; cmd.style.textShadow="0 0 14px #0f0";
    sub.textContent=JI_HOLD; sub.style.color="#ff8080"; sub.style.textShadow="0 0 8px #30a050";
    sub.className="";
    timer=setTimeout(loop,140);
  }
}

function __m99_start(){
  attackMode='ji_run';
  cmd.style.color="#ff3030"; cmd.style.textShadow="0 0 20px #30c050";
  jiStarted=false; phase='ji_run';
}

function __m99_reset(){
  jiStarted=false; jiT=0; jiIdx=0; J=null; jiShake=0;
  stage.style.transform="";
}

registerMethod(99, { start: __m99_start, resetFn: __m99_reset, loopFn: __m99_loop, phaseNames: ['ji_run','ji_hold'] });
