let pxStarted=false, pxT=0, pxIdx=0, PX=null, pxShake=0;

// ---- THE POLAR EXPRESS ----
// A steam train pulls up at the first house on the street, wobbles, falls over, and rolls end over
// end through the city, flattening some of the buildings in its way, until it comes to rest upside
// down at the far end of town. Colours are literal hex modes.
const PX_BEATS=[
  {key:'arrive', cap:"CHRISTMAS EVE, 23:55. A STEAM TRAIN SCREECHES TO A HALT OUTSIDE THE FIRST HOUSE ON THE STREET."},
  {key:'wobble', cap:"IT WOBBLES."},
  {key:'fall',   cap:"IT FALLS OVER."},
  {key:'roll',   cap:"AND ROLLS, END OVER END, STRAIGHT THROUGH THE CITY.", long:true},
  {key:'rest',   cap:"IT FINALLY COMES TO REST AT THE FAR END OF TOWN, UPSIDE DOWN. THE CONDUCTOR SAYS THEY'RE RUNNING A LITTLE BEHIND SCHEDULE."}
];
const PX_HOLD="THE POLAR EXPRESS HAS ARRIVED. SORT OF. \u2014 press RESET";

// the train: carriages, the coal tender, and the engine at the front (right). All four rows line up.
const PX_CAR=[" ________ ","|[] [] []|","|________|"," (o)  (o) "];
const PX_TENDER=["        ","\\######/","|______|"," (o)(o) "];
const PX_ENGINE=["   |~|___   "," __|_|[]_\\  ","|_________|>"," (o)(o)(o)  "];
const PX_HOUSE=["  /\\   "," /  \\  ","/____\\ ","|[]|[]|","|__|__|"];

// a beat lasts its caption's reading time; the roll also gets long enough to cross the whole city
function pxDur(beat){ const read=Math.max(40, Math.ceil(beat.cap.length*0.8)); return beat.long ? Math.max(read, Math.round(COLS*0.9)) : read; }
function pxRand(a){ return a[(Math.random()*a.length)|0]; }
function pxPlace(grid,mg,art,left,top,col){
  for(let i=0;i<art.length;i++){
    const r=Math.round(top)+i; if(r<0||r>=ROWS) continue;
    for(let j=0;j<art[i].length;j++){
      const ch=art[i][j], c=Math.round(left)+j; if(ch===" "||c<0||c>=COLS) continue;
      setCh(grid,r,c,ch); setMode(mg,r,c,typeof col==='function'?col(ch,i,j):col);
    }
  }
}
function pxText(s,x,y,col,life){ PX.texts.push({s,x,y,col:col||'#ffffff',life:life||20}); }
function pxBubble(grid,mg,x,top,text){ const len=text.length+4; mtDrawBubble(grid,mg,Math.max(Math.ceil(len/2),Math.min(COLS-1-Math.ceil(len/2),Math.round(x))),Math.round(top),text); }
function pxPart(o){ PX.parts.push(Object.assign({vx:0,vy:0,g:0,life:20,col:'#ffffff',ch:'*'},o)); }

// the train's four poses as it rolls: upright, on its side, upside down, on its side again
function pxPoses(cars){
  const up=[]; for(let i=0;i<4;i++){ let row=""; for(let k=0;k<cars;k++) row+=PX_CAR[i]+(i===2?"=":" "); up.push(row+PX_TENDER[i]+(i===2?"=":" ")+PX_ENGINE[i]); }
  const W=up[0].length, sw={"/":"\\","\\":"/","_":"-"};
  const down=up.slice().reverse().map(r=>r.split("").map(ch=>sw[ch]||ch).join(""));
  const side=[" ".repeat(W)," ".repeat(W),"/"+"=".repeat(W-2)+"\\","\\"+"_".repeat(W-2)+"/"];
  return [up, side, down, side];
}
// the train's colours: carriages maroon with lit windows, the tender and engine grey, wheels silver
function pxTrainCol(ch,i,j){
  if(ch==='o') return '#c8ccd4';
  if(ch==='[' || ch===']') return '#ffd040';
  if(ch==='=') return '#8a8f99';
  if(j<PX.cars*11) return '#b03a3a';
  if(ch==='#') return '#4a4a54';
  if(ch==='>') return '#e03030';
  if(ch==='~') return '#e8e8f0';
  return '#7a8090';
}

function pxInit(){
  pxStarted=true; pxT=0; pxIdx=0; pxShake=0;
  if(cityGridArr.length!==ROWS){ cityGridArr=buildCity(); }
  const cars=COLS<100?1:2, poses=pxPoses(cars);
  PX={ poses, W:poses[0][0].length, cars, pose:0, lift:0, tilt:0, x:-poses[0][0].length-2, house:2,
       parts:[], texts:[], snow:[], decided:{}, screech:false, hiss:false };
  // room for the first house on the street; the train pulls up right outside it
  for(let r=0;r<streetRow;r++) for(let c=0;c<Math.min(COLS,PX.house+8);c++) setCh(cityGridArr,r,c," ");
  PX.stopX=PX.house+8;
  for(let i=0;i<Math.round(COLS*0.2);i++) PX.snow.push({x:Math.random()*COLS, y:Math.random()*streetRow, v:0.12+Math.random()*0.2});
  document.body.style.background="#070b1c";
}

// as the train rolls into each building it either flattens it or bounces past it: some of the city goes
function pxSmash(x0,x1){
  for(const [l,r] of cityBuildingSpans()){                // whole buildings, found by their walls
    if(r<x0 || l>x1 || PX.decided[l]) continue;
    for(let k=l;k<=r;k++) PX.decided[k]=true;
    if(Math.random()>=0.6) continue;                      // this one survives
    let top=streetRow;
    for(let k=l;k<=r;k++) for(let rr=0;rr<streetRow;rr++){ if(cityGridArr[rr][k]!==" "){ top=Math.min(top,rr); setCh(cityGridArr,rr,k," "); } }
    for(let k=l;k<=r;k++){ PX.decided[k]=true; if(Math.random()<0.6) setCh(cityGridArr,streetRow-1,k,pxRand([".",",","_","#"])); }   // rubble
    pxShake=Math.max(pxShake,3);
    pxText(pxRand(["*CRASH*","*KER-RUNCH*","*SMASH*","*BOOM*"]),(l+r)/2,Math.max(1,top-1),'#ffffff',16);
    for(let q=0;q<18;q++) pxPart({x:(l+r)/2,y:top+Math.random()*(streetRow-top),vx:(Math.random()-0.5)*2.2,vy:-Math.random()*1.2,g:0.1,
      ch:pxRand(['#','.','*','%',':']),col:pxRand(['#9fb3d6','#8a8f99','#ffd040','#ff9500']),life:16});
  }
}

function pxRender(beat,f){
  if(cityGridArr.length!==ROWS){ cityGridArr=buildCity(); }
  const P=PX, grid=cityGridArr.slice(), mg=modeGridFill(ROWS,COLS,'city');
  pxPlace(grid,mg,PX_HOUSE,P.house,streetRow-PX_HOUSE.length,(ch,i)=>i<=2?'#a05040':(ch==='['||ch===']')?'#ffd040':'#c8a070');
  const top=streetRow-4-Math.round(P.lift);
  pxPlace(grid,mg,P.poses[P.pose],P.x+P.tilt,top,pxTrainCol);
  for(const s of P.snow){ const r=Math.round(s.y), c=Math.round(s.x); if(r>=0&&r<ROWS&&c>=0&&c<COLS&&grid[r][c]===" "){ setCh(grid,r,c,(c+r)%4?".":"*"); setMode(mg,r,c,'#dfe8ff'); } }
  for(const p of P.parts){ const r=Math.round(p.y), c=Math.round(p.x); if(r>=0&&r<ROWS&&c>=0&&c<COLS){ setCh(grid,r,c,p.ch); setMode(mg,r,c,p.col); } }
  for(const t of P.texts){ const r=Math.round(t.y); if(r<0||r>=ROWS) continue; const l=Math.max(0,Math.min(COLS-t.s.length,Math.round(t.x-t.s.length/2))); for(let j=0;j<t.s.length;j++){ setCh(grid,r,l+j,t.s[j]); setMode(mg,r,l+j,t.col); } }
  if(beat && beat.key==='rest' && f>0.45 && f<0.95) pxBubble(grid,mg,P.x+P.W/2,top+2,"RUNNING A LITTLE BEHIND SCHEDULE");
  scene.innerHTML=paint(grid,mg,'city');
}

function pxStep(){
  const P=PX;
  for(const s of P.snow){ s.y+=s.v; s.x+=Math.sin((s.y+s.x)*0.3)*0.12; if(s.y>=streetRow){ s.y=0; s.x=Math.random()*COLS; } }
  for(const p of P.parts){ p.x+=p.vx; p.y+=p.vy; p.vy+=p.g; p.life--; }
  P.parts=P.parts.filter(p=>p.life>0 && p.x>=-2 && p.x<COLS+2 && p.y>=-3 && p.y<ROWS);
  for(const t of P.texts){ t.life--; if(t.life%3===0) t.y--; }
  P.texts=P.texts.filter(t=>t.life>0);
  // smoke from the chimney while it's still upright
  if(P.pose===0 && pxT%2===0) pxPart({x:P.x+P.cars*11+9+4,y:streetRow-5,vx:-0.3-Math.random()*0.3,vy:-0.25,ch:pxRand(['o','O','~','.']),col:pxRand(['#c8ccd4','#9aa0b0','#e8e8f0']),life:14});
}

function __m101_loop(){
  if(phase==='px_run'){
    if(!pxStarted) pxInit();
    const beat=PX_BEATS[pxIdx], dur=pxDur(beat), f=pxT/Math.max(1,dur-1), key=beat.key, P=PX;

    if(key==='arrive'){
      P.x+=Math.max(0.35,(P.stopX-P.x)*0.07); if(P.x>P.stopX) P.x=P.stopX;
      if(P.stopX-P.x<8 && pxT%2===0) pxPart({x:P.x+P.W-3,y:streetRow-1,vx:Math.random()*0.8,vy:-0.4,g:0.08,col:'#ffd040',life:6});
      if(P.stopX-P.x<2 && !P.screech){ P.screech=true; pxText("*SCREEEECH*",P.x+P.W/2,streetRow-7,'#ffffff',20); }
    }
    if(key==='wobble'){
      P.x=P.stopX; P.tilt=((pxT>>2)%2) ? 1 : 0;            // rocking on its wheels
      if(pxT%14===0) pxText(pxRand(["*creak*","*wobble*","uh oh"]),P.x+P.W/2,streetRow-7,'#ffd040',12);
    }
    if(key==='fall'){
      P.tilt=0;
      if(f>0.25 && P.pose===0){ P.pose=1; pxShake=4; pxText("*THUD*",P.x+P.W/2,streetRow-5,'#ffffff',20);
        for(let q=0;q<16;q++) pxPart({x:P.x+Math.random()*P.W,y:streetRow-1,vx:(Math.random()-0.5)*1.2,vy:-Math.random()*0.6,g:0.05,ch:pxRand(['.',"'",'`']),col:'#a8a090',life:12}); }
    }
    if(key==='roll'){
      // end over end: the pose steps round every few frames, with a little hop between turns
      const endX=COLS-P.W-2, speed=Math.max(0.6,(endX-P.stopX)/Math.max(1,dur*0.92));
      P.x=Math.min(endX,P.x+speed);
      if(pxT%4===0) P.pose=(P.pose+1)%4;
      P.lift=(P.pose%2===1)?0:1;
      pxSmash(P.x+P.W-2, P.x+P.W+1);
      if(pxT%10===0) pxText(pxRand(["*CLANG*","*BONK*","*KA-THUNK*"]),P.x+P.W/2,streetRow-7,'#ffd040',10);
    }
    if(key==='rest'){
      P.lift=0; P.pose=2; P.x=Math.min(P.x, COLS-P.W-2);
      if(!P.hiss){ P.hiss=true; pxShake=3; pxText("*HISSSSSS*",P.x+P.W/2,streetRow-7,'#ffffff',24); }
      if(pxT%3===0) pxPart({x:P.x+P.W-6,y:streetRow-2,vx:(Math.random()-0.5)*0.6,vy:-0.3,ch:'~',col:'#e8eef8',life:16});
    }

    if(pxShake>0.3){ stage.style.transform="translate("+((Math.random()-0.5)*2*pxShake).toFixed(1)+"px,"+((Math.random()-0.5)*2*pxShake).toFixed(1)+"px)"; pxShake*=0.86; }
    else { stage.style.transform=""; pxShake=0; }
    pxStep();
    pxRender(beat,f);
    sub.textContent=beat.cap; sub.style.color="#ffd040"; sub.style.textShadow="0 0 8px #b03a3a";
    pxT++;
    if(pxT>=dur){ pxT=0; pxIdx++; if(pxIdx>=PX_BEATS.length){ phase='px_hold'; } }
    timer=setTimeout(loop,80);
  }else if(phase==='px_hold'){
    stage.style.transform="";
    pxStep(); pxT++;
    if(pxT%6===0) pxPart({x:PX.x+PX.W-6,y:streetRow-2,vx:(Math.random()-0.5)*0.4,vy:-0.25,ch:'~',col:'#e8eef8',life:14});
    pxRender(null,0);
    cmd.textContent="$ _"; cmd.style.color="#0f0"; cmd.style.textShadow="0 0 14px #0f0";
    sub.textContent=PX_HOLD; sub.style.color="#ffd040"; sub.style.textShadow="0 0 8px #b03a3a";
    sub.className="";
    timer=setTimeout(loop,140);
  }
}

function __m101_start(){
  attackMode='px_run';
  cmd.style.color="#ffd040"; cmd.style.textShadow="0 0 20px #b03a3a";
  pxStarted=false; phase='px_run';
}

function __m101_reset(){
  pxStarted=false; pxT=0; pxIdx=0; PX=null; pxShake=0;
  stage.style.transform="";
}

registerMethod(101, { start: __m101_start, resetFn: __m101_reset, loopFn: __m101_loop, phaseNames: ['px_run','px_hold'] });
