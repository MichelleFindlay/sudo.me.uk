let ccStarted=false, ccT=0, ccIdx=0, CC=null, ccShake=0;

// ---- COCA-COLA LORRY ----
// The Christmas lorry rolls into town lit up with fairy lights, hits black ice, skids, jackknifes, tips
// over into a row of buildings, and thousands of cans burst: a sticky brown tide spreads across the
// whole city, everything gets stuck in it, and then somebody drops a mint in. Colours are literal hex modes.
const CC_BEATS=[
  {key:'arrive', cap:"CHRISTMAS EVE. THE COCA-COLA LORRY ROLLS INTO TOWN, LIT UP WITH FAIRY LIGHTS, HORN PARPING.", long:true},
  {key:'ice',    cap:"THE ROAD AHEAD IS PURE BLACK ICE."},
  {key:'slip',   cap:"IT SLIPS. IT SLIDES. THE DRIVER STEERS INTO THE SKID. THE SKID DOES NOT CARE."},
  {key:'crash',  cap:"IT JACKKNIFES, TIPS OVER, AND SMASHES STRAIGHT INTO A ROW OF BUILDINGS."},
  {key:'leak',   cap:"THOUSANDS OF CANS BURST AT ONCE. A BROWN, FIZZY TIDE POURS OUT ACROSS THE CITY.", long:true},
  {key:'sticky', cap:"EVERYTHING IS STICKY. CARS ARE STUCK. PIGEONS ARE STUCK. A MAN'S SHOE IS STUCK, AND THEN THE MAN."},
  {key:'sugar',  cap:"THE SUGAR RUSH REACHES THE LOCAL SQUIRRELS. THEY HAVE NOT SLEPT SINCE."},
  {key:'mint',   cap:"THEN SOMEBODY DROPS A MINT IN IT."},
  {key:'after',  cap:"BY MORNING THE CITY IS A STICKY, FIZZY SWAMP, AND EVERY DENTIST IN THE COUNTRY IS ON THEIR WAY."}
];
const CC_HOLD="THE HOLIDAYS HAVE ARRIVED. SO HAS THE DENTIST. — press RESET";

const CC_CAB=[" ___    ","|_|\\__  ","|_____|>","(o)  (o)"];
const CC_FIZZ=['#f0e0c0','#e8d0a0','#ffffff'];
const CC_COLA=['#5a2a12','#6a3418','#7a4020'];

function ccDur(beat){ const read=Math.max(40, Math.ceil(beat.cap.length*0.8)); return beat.long ? Math.max(read, Math.round(COLS*0.7)) : read; }
function ccRand(a){ return a[(Math.random()*a.length)|0]; }
function ccPlace(grid,mg,art,left,top,col){
  for(let i=0;i<art.length;i++){
    const r=Math.round(top)+i; if(r<0||r>=ROWS) continue;
    for(let j=0;j<art[i].length;j++){
      const ch=art[i][j], c=Math.round(left)+j; if(ch===" "||c<0||c>=COLS) continue;
      setCh(grid,r,c,ch); setMode(mg,r,c,typeof col==='function'?col(ch,i,j):col);
    }
  }
}
function ccText(s,x,y,col,life){ CC.texts.push({s,x,y,col:col||'#ffffff',life:life||20}); }
function ccPart(o){ CC.parts.push(Object.assign({vx:0,vy:0,g:0,life:20,col:'#ffffff',ch:'*'},o)); }

// the lorry, upright: a long red trailer with the name on the side and fairy lights, then the cab
function ccLorry(narrow){
  const inner=narrow ? 14 : 22, label=narrow ? "* COCA-COLA *" : "*  COCA-COLA  *  *  *";
  const trailer=[" "+"_".repeat(inner)+" ", "|"+label.padEnd(inner)+"|", "|"+"_".repeat(inner)+"|", " (o)(o)".padEnd(inner+2-6)+"(o)(o)"];
  return trailer.map((row,i)=>row+CC_CAB[i]);
}
// tipped on its side: the roof facing us, wheels sticking out of the top
function ccTipped(W){ return [" ".repeat(W)," ".repeat(W)," (o) (o)".padEnd(W-6)+"(o)(o)", "["+"=".repeat(W-2)+"]"]; }

function ccInit(){
  ccStarted=true; ccT=0; ccIdx=0; ccShake=0;
  if(cityGridArr.length!==ROWS){ cityGridArr=buildCity(); }
  const up=ccLorry(COLS<100);
  CC={ up, tipped:ccTipped(up[0].length), W:up[0].length, x:-up[0].length-2, wob:0, tip:false, skids:[],
       flood:0, spread:-1, cx:0, parts:[], texts:[], snow:[], cars:[], stuck:[], squirrels:[], geysers:[] };
  for(let i=0;i<Math.round(COLS*0.2);i++) CC.snow.push({x:Math.random()*COLS, y:Math.random()*streetRow, v:0.12+Math.random()*0.2});
  // a few parked cars and pedestrians, to get stuck later
  for(const f of [0.15,0.42,0.82]) CC.cars.push({x:Math.round(COLS*f)});
  for(const f of [0.08,0.3,0.55,0.7,0.92]) CC.stuck.push({x:Math.round(COLS*f), shoe:false});
  document.body.style.background="#070b1c";
}

function ccRender(beat,f){
  if(cityGridArr.length!==ROWS){ cityGridArr=buildCity(); }
  const key=beat?beat.key:'hold', C=CC, grid=cityGridArr.slice(), mg=modeGridFill(ROWS,COLS,'city');
  // snow, behind everything
  for(const s of C.snow){ const r=Math.round(s.y), c=Math.round(s.x); if(r>=0&&r<streetRow&&c>=0&&c<COLS&&grid[r][c]===" "){ setCh(grid,r,c,(c+r)%5?".":"*"); setMode(mg,r,c,'#dfe8ff'); } }
  // black ice on the road ahead, and the skid marks
  if(key==='ice'||key==='slip') for(let c=0;c<COLS;c++) if((c+(ccT>>1))%7===0){ setCh(grid,streetRow,c,"-"); setMode(mg,streetRow,c,'#9ad8ff'); }
  for(const c of C.skids){ setCh(grid,streetRow,c,"="); setMode(mg,streetRow,c,'#3a3a44'); }
  // parked cars and pedestrians (sinking into the cola once it arrives)
  const sink=Math.min(2,Math.round(C.flood/2));
  for(const car of C.cars) ccPlace(grid,mg,[" _/=\\_","(o___o)"],car.x,streetRow-2+sink,(ch)=>ch==='o'?'#c8ccd4':'#6fa8dc');
  for(const p of C.stuck) ccPlace(grid,mg,[" o ","/|\\","/ \\"],p.x,streetRow-3+Math.min(1,sink),(ch,i)=>i===0?'#f0c8a0':'#a0a8c0');
  // the lorry
  const art=C.tip?C.tipped:C.up;
  ccPlace(grid,mg,art,C.x+C.wob,streetRow-4,(ch,i,j)=>{
    if(ch==='o') return '#c8ccd4';
    if(ch==='*') return ['#ff4040','#ffd040','#40ff60','#40a0ff'][((ccT>>2)+j)%4];
    if(/[A-Z-]/.test(ch) && i===1) return '#ffffff';
    if(ch==='>') return '#ffd040';
    return j>=C.W-8 && !C.tip ? '#e02020' : '#d02020';
  });
  // the cola: a brown tide spreading out from the wreck and rising up the street, fizzing
  if(C.flood>0 && C.spread>=0){
    const top=streetRow-Math.round(C.flood);
    for(let r=Math.max(0,top);r<=streetRow;r++) for(let c=Math.max(0,Math.round(C.cx-C.spread));c<=Math.min(COLS-1,Math.round(C.cx+C.spread));c++){
      if(grid[r][c]===" "||r===streetRow){ setCh(grid,r,c,r===top?((c+ccT)%3?"~":"o"):"~"); setMode(mg,r,c,r===top?'#8a5030':ccRand(CC_COLA)); }
      else setMode(mg,r,c,'#8a5a38');                      // anything standing in it is stained brown
    }
  }
  for(const q of C.squirrels) ccPlace(grid,mg,[q.vx>0?"~@>":"<@~"],q.x,q.y,'#c08040');
  for(const p of C.parts){ const r=Math.round(p.y), c=Math.round(p.x); if(r>=0&&r<ROWS&&c>=0&&c<COLS){ setCh(grid,r,c,p.ch); setMode(mg,r,c,p.col); } }
  for(const t of C.texts){ const r=Math.round(t.y); if(r<0||r>=ROWS) continue; const l=Math.max(0,Math.min(COLS-t.s.length,Math.round(t.x-t.s.length/2))); for(let j=0;j<t.s.length;j++){ setCh(grid,r,l+j,t.s[j]); setMode(mg,r,l+j,t.col); } }
  scene.innerHTML=paint(grid,mg,'city');
}

function ccStep(){
  const C=CC;
  for(const s of C.snow){ s.y+=s.v; s.x+=Math.sin((s.y+s.x)*0.3)*0.12; if(s.y>=streetRow){ s.y=0; s.x=Math.random()*COLS; } }
  for(const p of C.parts){ p.x+=p.vx; p.y+=p.vy; p.vy+=p.g; p.life--; }
  C.parts=C.parts.filter(p=>p.life>0 && p.x>=-2 && p.x<COLS+2 && p.y>=-3 && p.y<ROWS);
  for(const t of C.texts){ t.life--; if(t.life%3===0) t.y--; }
  C.texts=C.texts.filter(t=>t.life>0);
  for(const q of C.squirrels){ q.x+=q.vx; if(q.x<1||q.x>COLS-4) q.vx=-q.vx; }
  // fizz rising off the surface
  if(C.flood>0 && C.spread>0 && ccT%2===0) ccPart({x:C.cx+(Math.random()*2-1)*C.spread,y:streetRow-C.flood-1,vx:0,vy:-0.3,ch:ccRand(['o','.','\'']),col:ccRand(CC_FIZZ),life:6+((Math.random()*6)|0)});
}

function __m103_loop(){
  if(phase==='cc_run'){
    if(!ccStarted) ccInit();
    const beat=CC_BEATS[ccIdx], dur=ccDur(beat), f=ccT/Math.max(1,dur-1), key=beat.key, C=CC;
    const crashX=Math.round(COLS*0.62)-C.W;              // where the front of the lorry meets the buildings

    if(key==='arrive'){
      C.x=Math.min(Math.round(COLS*0.12), C.x+Math.max(0.5,(Math.round(COLS*0.12)-C.x)/Math.max(1,dur-ccT)));
      if(ccT%16===0) ccText("PARP PARP",C.x+C.W-4,streetRow-6,'#ffd040',12);
    }
    if(key==='ice'){ C.x+=0.5; if(ccT===Math.round(dur*0.4)) ccText("uh oh",C.x+C.W-4,streetRow-6,'#9ad8ff',16); }
    if(key==='slip'){
      // fishtailing along the ice, leaving skid marks
      C.x+=Math.max(0.6,(crashX-6-C.x)/Math.max(1,dur-ccT)); C.wob=Math.round(Math.sin(ccT*0.5)*2);
      if(ccT%2===0){ const c=Math.round(C.x+4); if(c>=0&&c<COLS&&!C.skids.includes(c)) C.skids.push(c); }
      if(ccT%10===0) ccText(ccRand(["*SKREEEE*","WHOA","*honk*"]),C.x+C.W/2,streetRow-6,'#ffffff',10);
    }
    if(key==='crash'){
      C.wob=0;
      if(!C.tip){ C.x+=1.6;
        if(C.x>=crashX){ C.tip=true; ccShake=8; C.cx=Math.round(C.x+C.W/2);
          // the buildings it hits are flattened
          for(const [l,r] of cityBuildingSpans()) if(r>=C.x+C.W-4 && l<=C.x+C.W+8){
            for(let c=l;c<=r;c++){ for(let rr=0;rr<streetRow;rr++) setCh(cityGridArr,rr,c," "); if(Math.random()<0.6) setCh(cityGridArr,streetRow-1,c,ccRand([".",",","_","#"])); } }
          ccText("*KER-RUNCH*",C.x+C.W,streetRow-9,'#ffffff',26);
          for(let k=0;k<50;k++) ccPart({x:C.x+C.W,y:streetRow-3,vx:(Math.random()-0.3)*2.4,vy:-Math.random()*1.6,g:0.1,ch:ccRand(['[]','#','.','*']).charAt(0),col:ccRand(['#e02020','#ffffff','#9fb3d6','#8a8f99']),life:18});
        } }
    }
    if(key==='leak'){
      if(ccT===0){ C.spread=0; ccText("*FSSSSSHHHHHH*",C.cx,streetRow-8,'#e8d0a0',24); }
      C.spread=Math.min(COLS, f*COLS*1.1);
      C.flood=Math.min(COLS<100?3:4, 0.5+f*4);
      for(let k=0;k<3;k++) ccPart({x:C.cx+(Math.random()-0.5)*C.W*0.6,y:streetRow-2,vx:(Math.random()-0.5)*1.8,vy:-0.6-Math.random()*1.2,g:0.08,ch:ccRand(['~','o','[']),col:ccRand(CC_COLA.concat(['#e02020'])),life:16});
    }
    if(key==='sticky'){
      if(ccT%12===0){ const p=ccRand(C.stuck); ccText(ccRand(["*squelch*","I'M STUCK","*stuck*","MY SHOE"]),p.x+1,streetRow-6,'#e8d0a0',14); }
      if(ccT%17===0){ const car=ccRand(C.cars); ccText("*vroom... nope*",car.x+3,streetRow-5,'#e8d0a0',14); }
      if(ccT%9===0) ccPart({x:Math.random()*COLS,y:streetRow-C.flood-1,vx:0,vy:0,ch:"v",col:'#9aa0b0',life:14});   // pigeons, glued down
    }
    if(key==='sugar'){
      if(ccT===0) for(let k=0;k<Math.max(3,Math.round(COLS/30));k++) C.squirrels.push({x:Math.random()*(COLS-4), y:streetRow-C.flood-1, vx:(Math.random()<0.5?-1:1)*(1.8+Math.random()*1.5)});
      if(ccT%8===0){ const q=ccRand(C.squirrels); ccText(ccRand(["WHEEEEE","I CAN SEE SOUNDS","*zoom*","AGAIN AGAIN"]),q.x,q.y-2,'#c08040',10); }
    }
    if(key==='mint'){
      if(ccT===0){ ccText("*plop*",C.cx,streetRow-C.flood-2,'#ffffff',16); }
      if(ccT===Math.round(dur*0.25)){ ccShake=6; for(let k=0;k<6;k++) C.geysers.push({x:Math.round(COLS*(0.08+k*0.17))}); ccText("*FWOOOOOOSH*",COLS/2,4,'#e8d0a0',26); }
      if(C.geysers.length) for(const g of C.geysers) for(let k=0;k<3;k++) ccPart({x:g.x+(Math.random()-0.5)*2,y:streetRow-C.flood,vx:(Math.random()-0.5)*0.5,vy:-1.6-Math.random()*1.4,g:0.08,ch:ccRand(['~','o','.']),col:ccRand(CC_COLA.concat(CC_FIZZ)),life:22});
      if(f>0.85) C.geysers=[];
    }
    if(key==='after'){ C.squirrels=[]; if(ccT%20===0) ccText(ccRand(["*drip*","*fizz*","*squelch*"]),Math.random()*COLS,streetRow-C.flood-2,'#e8d0a0',12); }

    if(ccShake>0.3){ stage.style.transform="translate("+((Math.random()-0.5)*2*ccShake).toFixed(1)+"px,"+((Math.random()-0.5)*2*ccShake).toFixed(1)+"px)"; ccShake*=0.86; }
    else { stage.style.transform=""; ccShake=0; }
    ccStep();
    ccRender(beat,f);
    sub.textContent=beat.cap; sub.style.color="#ff4040"; sub.style.textShadow="0 0 8px #ffffff";
    ccT++;
    if(ccT>=dur){ ccT=0; ccIdx++; if(ccIdx>=CC_BEATS.length){ phase='cc_hold'; } }
    timer=setTimeout(loop,80);
  }else if(phase==='cc_hold'){
    stage.style.transform="";
    ccStep(); ccT++;
    ccRender(null,0);
    cmd.textContent="$ _"; cmd.style.color="#0f0"; cmd.style.textShadow="0 0 14px #0f0";
    sub.textContent=CC_HOLD; sub.style.color="#ff4040"; sub.style.textShadow="0 0 8px #ffffff";
    sub.className="";
    timer=setTimeout(loop,140);
  }
}

function __m103_start(){
  attackMode='cc_run';
  cmd.style.color="#ff3030"; cmd.style.textShadow="0 0 20px #ffffff";
  ccStarted=false; phase='cc_run';
}

function __m103_reset(){
  ccStarted=false; ccT=0; ccIdx=0; CC=null; ccShake=0;
  stage.style.transform="";
}

registerMethod(103, { start: __m103_start, resetFn: __m103_reset, loopFn: __m103_loop, phaseNames: ['cc_run','cc_hold'] });
