let spStarted=false, spT=0, spIdx=0, SP=null, spShake=0;

// ---- SPIRITED ----
// Follows the plot of the "Good Afternoon" number (none of its lyrics, just the phrase): in a
// painfully polite Victorian street, a ghost explains to his guest that "good afternoon" is the
// rudest thing you can say. The guest tries it on a lady (she faints), then gleefully on a vicar, a
// policeman and a horse. Somebody says it back, and it spreads: the whole street, then the buildings,
// then a furious dance number, until the most offensive one of all knocks the city over.
// Colours are literal hex modes.
const SP_BEATS=[
  {key:'polite',   cap:"CHRISTMAS EVE, LONDON, 1840s. A BUSY VICTORIAN STREET, WHERE EVERYONE IS TERRIBLY, TERRIBLY POLITE."},
  {key:'explain',  cap:"A GHOST LEANS OVER TO HIS GUEST AND EXPLAINS: ROUND HERE, \"GOOD AFTERNOON\" IS THE RUDEST THING YOU CAN POSSIBLY SAY."},
  {key:'lady',     cap:"THE GUEST TRIES IT ON A PASSING LADY.", say:"GOOD AFTERNOON."},
  {key:'gasp',     cap:"SHE FAINTS. THE WHOLE STREET GASPS. A MONOCLE FALLS INTO A CUP OF TEA."},
  {key:'enjoy',    cap:"HE IS HAVING THE TIME OF HIS LIFE. HE SAYS IT TO A VICAR, A POLICEMAN AND A HORSE.", say:"GOOD AFTERNOON!"},
  {key:'back',     cap:"THEN SOMEBODY SAYS IT BACK."},
  {key:'spread',   cap:"IT SPREADS DOWN THE STREET LIKE WILDFIRE. NEIGHBOURS. SHOPKEEPERS. A CHURCH CHOIR."},
  {key:'buildings',cap:"THE BUILDINGS START SHOUTING IT AT EACH OTHER, WINDOWS FLASHING WITH RAGE."},
  {key:'dance',    cap:"SOMEHOW IT HAS TURNED INTO A DANCE NUMBER. CANES. TOP HATS. FURIOUS HIGH KICKS."},
  {key:'tempo',    cap:"THE INSULTS GET FASTER."},
  {key:'everyone', cap:"THE WHOLE CITY IS SHOUTING IT AT ONCE. A DUKE FAINTS. EVEN THE PIGEONS ARE APPALLED."},
  {key:'note',     cap:"THEN THE FINAL, MOST OFFENSIVE \"GOOD AFTERNOON\" OF ALL. IT GOES ON. AND ON. AND ON."},
  {key:'bow',      cap:"THE BUILDINGS ARE SO OFFENDED THEY KEEL OVER."},
  {key:'pose',     cap:"BIG FINISH. JAZZ HANDS. WHAT'S LEFT OF LONDON HOLDS THE POSE, DEEPLY OFFENDED."},
  {key:'evening',  cap:"IT'S NOW TEN PAST SIX. SOMEBODY SAYS \"GOOD EVENING\". THAT'S FINE, APPARENTLY.", say:"GOOD EVENING."}
];
const SP_HOLD="GOOD AFTERNOON. (HOW DARE YOU.) \u2014 press RESET";

// Victorians, 4 rows tall, standing on the street
const SP_STAND=["_|_","(o)","/|\\","/ \\"];
const SP_HATUP=["   _|_","(o)/","/| ","/ \\"];               // hat raised in one hand
const SP_KICK=["_|_","(o)","/|\\","/ \\__"];
const SP_JAZZ=["_|_","\\o/"," | ","/ \\"];
const SP_LADY=[" n ","(o)","/|\\","/_\\"], SP_LADY_DOWN=["(o)=/_\\"];
const SP_VICAR=["_|_","(o)","|+|","/ \\"], SP_VICAR_DOWN=["(o)=|+|"];
const SP_POLICE=[" ^ ","(o)","[#]","/ \\"], SP_POLICE_BARE=["   ","(o)","[#]","/ \\"];
const SP_HORSE=["  __ ","~/  o>","/\\ /\\"], SP_HORSE_REAR=["   o>","~/ /  ","  /\\ "];
const SP_COATS=['#4060c0','#a050c0','#c08030','#30a0a0','#808898','#6a8a5a'];
const SP_RAGE=['#ff3030','#ff6020','#ff9500','#ffd040'];
const SP_FIRE=['#ff5020','#ff9500','#ffd040','#ffffff','#ff70d0','#40a0ff'];

function spDur(text){ return Math.max(40, Math.ceil(text.length*0.8)); }
function spRand(a){ return a[(Math.random()*a.length)|0]; }
function spPlace(grid,mg,art,left,top,col){
  for(let i=0;i<art.length;i++){
    const r=Math.round(top)+i; if(r<0||r>=ROWS) continue;
    for(let j=0;j<art[i].length;j++){
      const ch=art[i][j], c=Math.round(left)+j; if(ch===" "||c<0||c>=COLS) continue;
      setCh(grid,r,c,ch); setMode(mg,r,c,typeof col==='function'?col(ch,i,j):col);
    }
  }
}
function spText(s,x,y,col,life){ SP.texts.push({s,x,y,col:col||'#ffffff',life:life||20}); }
function spBubble(grid,mg,x,top,text){ const len=text.length+4; mtDrawBubble(grid,mg,Math.max(Math.ceil(len/2),Math.min(COLS-1-Math.ceil(len/2),Math.round(x))),Math.round(top),text); }
function spPart(o){ SP.parts.push(Object.assign({vx:0,vy:0,g:0,life:20,col:'#ffffff',ch:'*'},o)); }
// a Victorian's colours: hat, face, then their coat (which goes red once they're furious)
function spCol(coat){ return (ch,i)=> ch==='o' ? '#f0c8a0' : i===0 ? '#b0b0c0' : coat; }
function spBurst(x,y){ const col=spRand(SP_FIRE); for(let k=0;k<24;k++){ const a=(k/24)*Math.PI*2, sp=0.6+Math.random()*0.6; spPart({x,y,vx:Math.cos(a)*sp*1.7,vy:Math.sin(a)*sp,g:0.03,ch:spRand(['*','+','.']),col:Math.random()<0.75?col:'#ffffff',life:14}); } }

function spInit(){
  spStarted=true; spT=0; spIdx=0; spShake=0;
  if(cityGridArr.length!==ROWS){ cityGridArr=buildCity(); }
  const mid=Math.round(COLS/2), clampX=x=>Math.max(1,Math.min(COLS-7,x));
  SP={ ghost:clampX(mid-12), guest:clampX(mid-7), lady:clampX(mid+1), vicar:clampX(mid+8), police:clampX(mid+15), horse:clampX(mid+22),
       ladyDown:false, vicarDown:false, helmetOff:false, rear:false,
       crowd:[], line:[], parts:[], texts:[], bob:false, flash:false, period:6, beat:0, rage:-1,
       buildings:[], fallen:0, pose:false, glow:0, kick:false };
  // the buildings (found by their walls), so each can bob, and bow, on its own
  for(const [l,r] of cityBuildingSpans()){
    let top=streetRow; for(let k=l;k<=r;k++) for(let rr=0;rr<streetRow;rr++) if(cityGridArr[rr][k]!==" "){ top=Math.min(top,rr); break; }
    SP.buildings.push({l, r, top, parity:SP.buildings.length%2, down:false}); }
  // polite passers-by along the rest of the street (they become the chorus line later)
  const taken=x=>[SP.ghost,SP.guest,SP.lady,SP.vicar,SP.police,SP.horse].some(p=>Math.abs(p-x)<5);
  for(let x=3; x<COLS-4; x+=6) if(!taken(x)) SP.crowd.push({x, coat:spRand(SP_COATS), mad:false});
  document.body.style.background="#0c0e1a";
}

// lay the bob on top of the city: on the off-beat, every other building rises by one row
function spCity(){
  const rows=cityGridArr.map(s=>s.split(""));
  if(SP.bob && (SP.beat%2)===1) for(const B of SP.buildings){ if(B.down || B.parity!==1) continue;
    for(let c=B.l;c<=B.r;c++){ for(let r=0;r<streetRow-1;r++) rows[r][c]=cityGridArr[r+1][c]; } }
  return rows.map(r=>r.join(""));
}

function spRender(beat,f){
  if(cityGridArr.length!==ROWS){ cityGridArr=buildCity(); }
  const key=beat?beat.key:'hold', S=SP, grid=spCity(), mg=modeGridFill(ROWS,COLS,'city'), top=streetRow-4;
  // windows flashing with rage on the beat
  if(S.flash){ const col=S.pose ? SP_FIRE[S.beat%SP_FIRE.length] : SP_RAGE[S.beat%SP_RAGE.length];
    for(let r=0;r<streetRow;r++) for(let c=0;c<COLS;c++){ const ch=grid[r][c]; if((ch==="."||ch===":") && ((c>>2)+S.beat)%2===0) setMode(mg,r,c,col); } }
  // the passers-by: polite, then furious (red), then kicking, then jazz hands
  for(const p of S.crowd){
    const art = S.pose ? SP_JAZZ : (S.kick && (S.beat%2)) ? SP_KICK : (!p.mad && key==='polite' && ((spT>>3)+p.x)%5===0) ? SP_HATUP : SP_STAND;
    spPlace(grid,mg,art,p.x,top,spCol(p.mad ? SP_RAGE[(S.beat+p.x)%2] : p.coat));
  }
  // the lady, the vicar, the policeman and the horse
  if(S.ladyDown) spPlace(grid,mg,SP_LADY_DOWN,S.lady-1,streetRow-1,(ch)=>ch==='o'?'#f0c8a0':'#ff9de2'); else spPlace(grid,mg,SP_LADY,S.lady,top,(ch,i)=>ch==='o'?'#f0c8a0':i===0?'#c8a070':'#ff9de2');
  if(S.vicarDown) spPlace(grid,mg,SP_VICAR_DOWN,S.vicar-1,streetRow-1,(ch)=>ch==='o'?'#f0c8a0':ch==='+'?'#ffffff':'#8a8aa8'); else spPlace(grid,mg,SP_VICAR,S.vicar,top,(ch,i)=>ch==='o'?'#f0c8a0':ch==='+'?'#ffffff':'#8a8aa8');
  spPlace(grid,mg,S.helmetOff?SP_POLICE_BARE:SP_POLICE,S.police,top,(ch)=>ch==='o'?'#f0c8a0':'#4060c0');
  spPlace(grid,mg,S.rear?SP_HORSE_REAR:SP_HORSE,S.horse,streetRow-3,(ch)=>ch==='o'?'#202020':ch==='>'?'#c8a070':'#a0703a');
  // the ghost (pale and see-through-ish) and his guest (red coat, beaming)
  spPlace(grid,mg,S.pose?SP_JAZZ:SP_STAND,S.ghost,top,(ch,i)=>ch==='o'?'#e8f6ff':i===0?'#9ab0c8':'#bfe6ff');
  const guestArt = S.pose ? SP_JAZZ : (beat && beat.say && key!=='evening' && f>0.1 && f<0.9) ? SP_HATUP : (S.kick && (S.beat%2)) ? SP_KICK : SP_STAND;
  spPlace(grid,mg,guestArt,S.guest,top,spCol('#c03030'));
  // spotlight on the guest during the big note
  if(S.glow>0) for(let r=Math.max(0,top-Math.round(S.glow*8));r<top;r++){ const c=S.guest+1; setCh(grid,r,c,"|"); setMode(mg,r,c,'#fff4c0'); }
  for(const p of S.parts){ const r=Math.round(p.y), c=Math.round(p.x); if(r>=0&&r<ROWS&&c>=0&&c<COLS){ setCh(grid,r,c,p.ch); setMode(mg,r,c,p.col); } }
  for(const t of S.texts){ const r=Math.round(t.y); if(r<0||r>=ROWS) continue; const l=Math.max(0,Math.min(COLS-t.s.length,Math.round(t.x-t.s.length/2))); for(let j=0;j<t.s.length;j++){ setCh(grid,r,l+j,t.s[j]); setMode(mg,r,l+j,t.col); } }
  if(beat && beat.say && f>0.1 && f<0.95) spBubble(grid,mg,S.guest+1,top,beat.say);
  scene.innerHTML=paint(grid,mg,'city');
}

function spStep(){
  const S=SP;
  for(const p of S.parts){ p.x+=p.vx; p.y+=p.vy; p.vy+=p.g; p.life--; }
  S.parts=S.parts.filter(p=>p.life>0 && p.x>=-2 && p.x<COLS+2 && p.y>=-3 && p.y<ROWS);
  for(const t of S.texts){ t.life--; if(t.life%3===0) t.y--; }
  S.texts=S.texts.filter(t=>t.life>0);
}
// walk the guest toward x
function spWalk(x,speed){ SP.guest+=Math.sign(x-SP.guest)*Math.min(Math.abs(x-SP.guest),speed); }

function __m102_loop(){
  if(phase==='sp_run'){
    if(!spStarted) spInit();
    const beat=SP_BEATS[spIdx], dur=spDur(beat.cap), f=spT/Math.max(1,dur-1), key=beat.key, S=SP, top=streetRow-4;
    const onBeat = spT%S.period===0;
    if(onBeat) S.beat++;

    if(key==='polite'){ if(spT%12===0){ const p=spRand(S.crowd); if(p) spText(spRand(["*tips hat*","*bows*","*curtsies*","after you","no, after YOU"]),p.x+1,top-2,'#c8d0e0',12); } }
    if(key==='explain'){ if(spT%14===0) spText("*whisper whisper*",S.ghost+3,top-2,'#bfe6ff',12); if(spT===Math.round(dur*0.7)) spText("!!",S.guest+1,top-2,'#ffd040',16); }
    if(key==='lady'){ spWalk(S.lady-5,0.5); }
    if(key==='gasp'){
      if(spT===2){ S.ladyDown=true; spText("*FAINTS*",S.lady+1,top-2,'#ff9de2',18); }
      if(spT%5===0) spText("*GASP*",Math.random()*COLS,top-2-Math.random()*6,'#ffffff',10);
      if(spT===Math.round(dur*0.5)){ const p=spRand(S.crowd); if(p){ spPart({x:p.x+1,y:top+1,vx:0,vy:0.1,g:0.08,ch:"o",col:'#ffd040',life:12}); spText("*plop*",p.x+1,top-3,'#c8d0e0',14); } }
    }
    if(key==='enjoy'){
      // one after another: the vicar faints, the policeman's helmet flies off, the horse rears up
      const stops=[S.vicar-5,S.police-5,S.horse-6], k=Math.min(2,Math.floor(f*3));
      spWalk(stops[k],0.8);
      if(Math.abs(S.guest-stops[k])<1){
        if(k===0 && !S.vicarDown){ S.vicarDown=true; spText("*THUD*",S.vicar+1,top-2,'#ffffff',14); }
        if(k===1 && !S.helmetOff){ S.helmetOff=true; spPart({x:S.police+1,y:top,vx:0.4,vy:-0.8,g:0.08,ch:"^",col:'#4060c0',life:24}); spText("WELL I NEVER",S.police+1,top-2,'#ffffff',14); }
        if(k===2 && !S.rear){ S.rear=true; spText("NEIGH!",S.horse+2,streetRow-6,'#ffffff',16); }
      }
    }
    if(key==='back'){
      if(spT===Math.round(dur*0.2)){ const p=S.crowd.reduce((b,q)=>Math.abs(q.x-S.guest)<Math.abs(b.x-S.guest)?q:b,S.crowd[0]);
        if(p){ p.mad=true; S.rage=0; S.rageX=p.x; spText("GOOD AFTERNOON!",p.x+1,top-2,'#ff3030',30); } }
      if(spT===Math.round(dur*0.6)) spText("*GASP*",S.guest+1,top-3,'#ffffff',16);
    }
    if(key==='spread'){
      // the fury spreads outwards from whoever said it back, turning everyone red and shouty
      S.rage=f*COLS;
      for(const p of S.crowd) if(!p.mad && Math.abs(p.x-(S.rageX||S.guest))<=S.rage){ p.mad=true; spText("GOOD AFTERNOON!",p.x+1,top-2,spRand(SP_RAGE),14); }
    }
    if(key==='buildings'){ S.bob=true; S.flash=true; if(onBeat && S.beat%2===0) spText("GOOD AFTERNOON!",Math.random()*COLS,2+Math.random()*(streetRow-8),spRand(SP_RAGE),12); }
    if(key==='dance'){ S.kick=f>0.25; for(const p of S.crowd) p.mad=true; if(onBeat && S.kick && S.crowd.length) spText(spRand(["*KICK*","*STOMP*","HMPH!"]),spRand(S.crowd).x+1,top-2,'#ffd040',8); }
    if(key==='tempo'){ S.period=3; S.kick=true; if(onBeat && S.beat%2===0) spText("GOOD AFTERNOON!",Math.random()*COLS,2+Math.random()*(streetRow-8),spRand(SP_RAGE),10); }
    if(key==='everyone'){
      for(let k=0;k<2;k++) spText(Math.random()<0.12?"COO-D AFTERNOON":Math.random()<0.1?"*A DUKE FAINTS*":"GOOD AFTERNOON!",Math.random()*COLS,1+Math.random()*(streetRow-6),spRand(SP_RAGE.concat(['#ffffff'])),10);
      if(onBeat) spShake=Math.max(spShake,1.2);
    }
    if(key==='note'){
      // the most offensive one of all, held, under a spotlight, until things start to crack
      S.kick=false; S.glow=Math.min(1,f*1.5);
      if(spT===0) spText("GOOOOOOD AFTERNOOOOOOOOOOON!",COLS/2,3,'#ff6060',dur);
      spShake=Math.max(spShake,0.5+f*4);
      if(Math.random()<0.4+f*0.4){
        const r=(Math.random()*streetRow)|0, c=(Math.random()*COLS)|0, ch=cityGridArr[r][c];
        if(ch==="."||ch===":"){ setCh(cityGridArr,r,c,spRand(["/","\\"," "])); spPart({x:c,y:r,vx:(Math.random()-0.5)*0.6,vy:0,g:0.08,ch:"'",col:'#bfe6ff',life:10}); }
      }
    }
    if(key==='bow'){
      S.glow=0; S.bob=false;
      // the tallest buildings, one after another, keel over in disgust
      const tall=S.buildings.filter(B=>!B.down).sort((p,q)=>p.top-q.top), target=Math.ceil(S.buildings.length*0.45);
      if(spT%Math.max(2,Math.floor(dur/Math.max(1,target)))===0 && S.fallen<target && tall.length){
        const B=tall[0]; B.down=true; S.fallen++;
        for(let c=B.l;c<=B.r;c++){ for(let r=0;r<streetRow;r++) setCh(cityGridArr,r,c," "); if(Math.random()<0.6) setCh(cityGridArr,streetRow-1,c,spRand([".",",","_","#"])); }
        spShake=Math.max(spShake,4);
        spText(spRand(["*HOW DARE YOU*","*CREAK... CRASH*","*KEELS OVER*"]),(B.l+B.r)/2,Math.max(1,B.top-1),'#ffffff',16);
        for(let q=0;q<16;q++) spPart({x:(B.l+B.r)/2,y:B.top+Math.random()*(streetRow-B.top),vx:(Math.random()-0.5)*2,vy:-Math.random(),g:0.1,ch:spRand(['#','.','*',':']),col:spRand(['#9fb3d6','#8a8f99','#ffd040']),life:14});
      }
    }
    if(key==='pose'){
      S.pose=true; S.flash=true; S.period=6;
      if(spT%7===0) spBurst(Math.random()*COLS,2+Math.random()*(streetRow*0.4));
      if(spT===2) spText("*JAZZ HANDS*",COLS/2,top-3,'#ffd040',30);
    }
    if(key==='evening'){
      S.flash=false; S.pose=false; S.kick=false; for(const p of S.crowd) p.mad=false;
      if(spT===Math.round(dur*0.6)) for(const p of S.crowd) spText("*nod*",p.x+1,top-2,'#c8d0e0',16);   // (short enough not to run together)
    }

    if(spShake>0.3){ stage.style.transform="translate("+((Math.random()-0.5)*2*spShake).toFixed(1)+"px,"+((Math.random()-0.5)*2*spShake).toFixed(1)+"px)"; spShake*=0.86; }
    else { stage.style.transform=""; spShake=0; }
    spStep();
    spRender(beat,f);
    sub.textContent=beat.cap; sub.style.color="#ffd040"; sub.style.textShadow="0 0 8px #c03030";
    spT++;
    if(spT>=dur){ spT=0; spIdx++; if(spIdx>=SP_BEATS.length){ phase='sp_hold'; } }
    timer=setTimeout(loop,80);
  }else if(phase==='sp_hold'){
    stage.style.transform="";
    spStep(); spT++;
    if(spT%40===0){ const p=spRand(SP.crowd); if(p) spText("*tips hat, warily*",p.x+1,streetRow-6,'#c8d0e0',16); }
    spRender(null,0);
    cmd.textContent="$ _"; cmd.style.color="#0f0"; cmd.style.textShadow="0 0 14px #0f0";
    sub.textContent=SP_HOLD; sub.style.color="#ffd040"; sub.style.textShadow="0 0 8px #c03030";
    sub.className="";
    timer=setTimeout(loop,140);
  }
}

function __m102_start(){
  attackMode='sp_run';
  cmd.style.color="#ffd040"; cmd.style.textShadow="0 0 20px #c03030";
  spStarted=false; phase='sp_run';
}

function __m102_reset(){
  spStarted=false; spT=0; spIdx=0; SP=null; spShake=0;
  stage.style.transform="";
}

registerMethod(102, { start: __m102_start, resetFn: __m102_reset, loopFn: __m102_loop, phaseNames: ['sp_run','sp_hold'] });
