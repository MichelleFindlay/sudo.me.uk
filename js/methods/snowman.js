let swStarted=false, swT=0, swIdx=0, SWS=null, swShake=0;

// ---- THE SNOWMAN ----
// A snowman and a boy in pyjamas fly hand in hand over the city at night. The snowman looks down,
// they tumble out of the sky, and crash straight into the city in a burst of snow, flattening the
// buildings where they land and a few around them. Colours are literal hex modes.
const SW_BEATS=[
  {key:'fly',    cap:"CHRISTMAS EVE. HIGH ABOVE THE CITY, A SNOWMAN AND A BOY IN PYJAMAS ARE FLYING THROUGH THE AIR, HOLDING HANDS.", long:true},
  {key:'look',   cap:"THE SNOWMAN LOOKS DOWN.", say:"OH NO"},
  {key:'fall',   cap:"THEY FALL OUT OF THE SKY."},
  {key:'crash',  cap:"AND CRASH STRAIGHT DOWN INTO THE CITY."},
  {key:'settle', cap:"WHEN THE SNOW SETTLES, THERE'S A HAT, A TANGERINE, A LOT OF LOOSE SNOW, AND A BOY WHO WANTS TO GO AGAIN.", say:"AGAIN!"}
];
const SW_HOLD="THE SNOWMAN HAS LANDED. MOSTLY IN PIECES. \u2014 press RESET";

// the snowman in flight (with the boy holding his hand), and upside down as they tumble
const SW_FLY=[" _|_|_ "," (o>o) ","\\(~~~)/"," (   ) "];
const SW_TUMBLE=[" (   ) ","/(~~~)\\"," (o<o) "," -|-|- "];
const SW_BOY=[" o ","/|\\"];
const SW_BOY_DOWN=["\\|/"," o "];
const SW_SNOW=['#ffffff','#e8f6ff','#dfe8ff'];

function swDur(beat){ const read=Math.max(40, Math.ceil(beat.cap.length*0.8)); return beat.long ? Math.max(read, Math.round(COLS*0.6)) : read; }
function swRand(a){ return a[(Math.random()*a.length)|0]; }
function swPlace(grid,mg,art,left,top,col){
  for(let i=0;i<art.length;i++){
    const r=Math.round(top)+i; if(r<0||r>=ROWS) continue;
    for(let j=0;j<art[i].length;j++){
      const ch=art[i][j], c=Math.round(left)+j; if(ch===" "||c<0||c>=COLS) continue;
      setCh(grid,r,c,ch); setMode(mg,r,c,typeof col==='function'?col(ch,i,j):col);
    }
  }
}
function swText(s,x,y,col,life){ SWS.texts.push({s,x,y,col:col||'#ffffff',life:life||20}); }
function swBubble(grid,mg,x,top,text){ const len=text.length+4; mtDrawBubble(grid,mg,Math.max(Math.ceil(len/2),Math.min(COLS-1-Math.ceil(len/2),Math.round(x))),Math.round(top),text); }
function swPart(o){ SWS.parts.push(Object.assign({vx:0,vy:0,g:0,life:20,col:'#ffffff',ch:'*'},o)); }
function swManCol(ch,i){
  if(ch==='_'||ch==='|'||ch==='-') return '#8a8a98';      // hat
  if(ch==='o') return '#3a3a44';                           // coal eyes
  if(ch==='>'||ch==='<') return '#ff9500';                 // tangerine nose
  if(ch==='~') return '#e03030';                           // scarf
  if(ch==='\\'||ch==='/') return '#8a5a30';                // stick arms
  return '#f4f8ff';
}
function swBoyCol(ch){ return ch==='o' ? '#f0c8a0' : '#80a0ff'; }   // pyjamas

function swInit(){
  swStarted=true; swT=0; swIdx=0; swShake=0;
  if(cityGridArr.length!==ROWS){ cityGridArr=buildCity(); }
  SWS={ x:-10, y:4, ix:Math.round(COLS*0.55), R:Math.max(5,Math.round(COLS*0.05)), vy:0, down:false, landed:false,
        parts:[], texts:[], snow:[], decided:{}, whiten:0 };
  for(let i=0;i<Math.round(COLS*0.3);i++) SWS.snow.push({x:Math.random()*COLS, y:Math.random()*streetRow, v:0.12+Math.random()*0.22});
  document.body.style.background="#0a1024";
}

// knock down buildings: everything within R of the impact, and about half of those a little further out
function swFlatten(ix,R){
  for(const [l,r] of cityBuildingSpans()){                // whole buildings, found by their walls
    const mid=(l+r)/2; if(Math.abs(mid-ix)>R*3) continue;
    const near=Math.abs(mid-ix)<=R+2;
    if(!near && Math.random()>=0.5) continue;              // this one's still standing
    for(let k=l;k<=r;k++){ for(let rr=0;rr<streetRow;rr++) setCh(cityGridArr,rr,k," "); if(Math.random()<0.6) setCh(cityGridArr,streetRow-1,k,swRand([".",",","_","#"])); }
  }
  for(let c=Math.max(0,ix-R); c<=Math.min(COLS-1,ix+R); c++) for(let rr=0;rr<=Math.min(ROWS-2,streetRow+1);rr++) setCh(cityGridArr,rr,c," ");   // the hole itself
}

function swRender(beat,f){
  if(cityGridArr.length!==ROWS){ cityGridArr=buildCity(); }
  const S=SWS, grid=cityGridArr.slice(), mg=modeGridFill(ROWS,COLS,'city');
  // after the crash: snow piled over everything near the impact
  if(S.whiten>0) for(let r=0;r<=streetRow;r++) for(let c=Math.max(0,S.ix-S.whiten);c<=Math.min(COLS-1,S.ix+S.whiten);c++)
    if(grid[r][c]!==" " && ((r*7+c*13)%5)<3) setMode(mg,r,c,swRand(SW_SNOW));
  if(S.landed){
    // a drift of loose snow along the street, the hat and the tangerine, and the boy, fine
    for(let c=Math.max(0,S.ix-S.R-3);c<=Math.min(COLS-1,S.ix+S.R+3);c++){ setCh(grid,streetRow-1,c,(c%3)?"~":"o"); setMode(mg,streetRow-1,c,swRand(SW_SNOW)); }
    swPlace(grid,mg,["_|_|_"],S.ix-S.R+1,streetRow-2,'#8a8a98');
    swPlace(grid,mg,[">"],S.ix+S.R-2,streetRow-2,'#ff9500');
    swPlace(grid,mg,["O","O"],S.ix+S.R-5,streetRow-3,'#f4f8ff');
    swPlace(grid,mg,[" o ","/|\\","/ \\"],S.ix-1,streetRow-4,(ch,i)=>i===0?'#f0c8a0':'#80a0ff');
  } else {
    swPlace(grid,mg,S.down?SW_TUMBLE:SW_FLY,S.x,S.y,swManCol);
    swPlace(grid,mg,S.down?SW_BOY_DOWN:SW_BOY,S.x+7,S.y+1,swBoyCol);
  }
  for(const s of S.snow){ const r=Math.round(s.y), c=Math.round(s.x); if(r>=0&&r<ROWS&&c>=0&&c<COLS&&grid[r][c]===" "){ setCh(grid,r,c,(c+r)%4?".":"*"); setMode(mg,r,c,'#e8f0ff'); } }
  for(const p of S.parts){ const r=Math.round(p.y), c=Math.round(p.x); if(r>=0&&r<ROWS&&c>=0&&c<COLS){ setCh(grid,r,c,p.ch); setMode(mg,r,c,p.col); } }
  for(const t of S.texts){ const r=Math.round(t.y); if(r<0||r>=ROWS) continue; const l=Math.max(0,Math.min(COLS-t.s.length,Math.round(t.x-t.s.length/2))); for(let j=0;j<t.s.length;j++){ setCh(grid,r,l+j,t.s[j]); setMode(mg,r,l+j,t.col); } }
  if(beat && beat.say && f>0.15 && f<0.95){
    if(S.landed) swBubble(grid,mg,S.ix,streetRow-4,beat.say);
    else swBubble(grid,mg,S.x+3,S.y,beat.say);
  }
  scene.innerHTML=paint(grid,mg,'city');
}

function swStep(){
  const S=SWS;
  for(const s of S.snow){ s.y+=s.v; s.x+=Math.sin((s.y+s.x)*0.3)*0.15; if(s.y>=streetRow){ s.y=0; s.x=Math.random()*COLS; } }
  for(const p of S.parts){ p.x+=p.vx; p.y+=p.vy; p.vy+=p.g; p.life--; }
  S.parts=S.parts.filter(p=>p.life>0 && p.x>=-2 && p.x<COLS+2 && p.y>=-3 && p.y<ROWS);
  for(const t of S.texts){ t.life--; if(t.life%3===0) t.y--; }
  S.texts=S.texts.filter(t=>t.life>0);
}

function __m100_loop(){
  if(phase==='sw_run'){
    if(!swStarted) swInit();
    const beat=SW_BEATS[swIdx], dur=swDur(beat), f=swT/Math.max(1,dur-1), key=beat.key, S=SWS;
    const hoverX=S.ix-3;                                  // where they stall, right above where they'll land

    if(key==='fly'){
      S.x+=Math.max(0.4,(hoverX-S.x)/Math.max(1,dur-swT)); if(S.x>hoverX) S.x=hoverX;
      S.y=4+Math.sin(swT*0.12)*1.5;
      if(swT%3===0) swPart({x:S.x-1,y:S.y+2,vx:-0.4,vy:0.05,ch:swRand(['*','.']),col:swRand(SW_SNOW),life:10});   // a trail of snow
      if(swT%16===8) swText(swRand(["~ wheee ~","*whoosh*","~ ~ ~"]),S.x+4,S.y-2,'#bfe6ff',12);
    }
    if(key==='look'){ S.x=hoverX; S.y=4+Math.sin(swT*0.5)*0.4; if(swT%8===0) swText("*wobble*",S.x+4,S.y-2,'#ffd040',8); }
    if(key==='fall'){
      S.down=((swT>>2)%2)===1;                              // tumbling over and over
      S.vy=Math.min(2.5,S.vy+0.08); S.y=Math.min(streetRow-6,S.y+S.vy);
      for(let k=0;k<2;k++) swPart({x:S.x+Math.random()*9,y:S.y-1,vx:0,vy:-0.6,ch:"|",col:'#9ad',life:4});   // speed lines
      if(swT%6===0) swText("AAAAAA",S.x+4,S.y-2,'#ffffff',8);
    }
    if(key==='crash'){
      if(swT===0){
        S.landed=true; swShake=10; swFlatten(S.ix,S.R);
        flash.style.transition="opacity 0.05s"; flash.style.opacity=0.85;
        setTimeout(()=>{ flash.style.transition="opacity 0.9s"; flash.style.opacity=0; }, 70);
        swText("*WHUMPF*",S.ix,streetRow-12,'#ffffff',28);
        for(let k=0;k<120;k++){ const a=-Math.random()*Math.PI, sp=0.4+Math.random()*1.8;
          swPart({x:S.ix,y:streetRow-2,vx:Math.cos(a)*sp*1.7,vy:Math.sin(a)*sp,g:0.06,ch:swRand(['*','o','.','#']),col:swRand(SW_SNOW.concat(['#8a8f99'])),life:22+((Math.random()*12)|0)}); }
      }
      S.whiten=Math.round(S.R*3*Math.min(1,f*2));
      if(swT%3===0) S.snow.push({x:S.ix+(Math.random()-0.5)*S.R*6,y:0,v:0.3+Math.random()*0.3});
    }
    if(key==='settle'){ S.landed=true; S.whiten=S.R*3; }

    if(swShake>0.3){ stage.style.transform="translate("+((Math.random()-0.5)*2*swShake).toFixed(1)+"px,"+((Math.random()-0.5)*2*swShake).toFixed(1)+"px)"; swShake*=0.86; }
    else { stage.style.transform=""; swShake=0; }
    swStep();
    swRender(beat,f);
    sub.textContent=beat.cap; sub.style.color="#bfe6ff"; sub.style.textShadow="0 0 8px #40a0ff";
    swT++;
    if(swT>=dur){ swT=0; swIdx++; if(swIdx>=SW_BEATS.length){ phase='sw_hold'; } }
    timer=setTimeout(loop,80);
  }else if(phase==='sw_hold'){
    stage.style.transform="";
    swStep(); swT++;
    swRender(null,0);
    cmd.textContent="$ _"; cmd.style.color="#0f0"; cmd.style.textShadow="0 0 14px #0f0";
    sub.textContent=SW_HOLD; sub.style.color="#bfe6ff"; sub.style.textShadow="0 0 8px #40a0ff";
    sub.className="";
    timer=setTimeout(loop,140);
  }
}

function __m100_start(){
  attackMode='sw_run';
  cmd.style.color="#e8f6ff"; cmd.style.textShadow="0 0 20px #40a0ff";
  swStarted=false; phase='sw_run';
}

function __m100_reset(){
  swStarted=false; swT=0; swIdx=0; SWS=null; swShake=0;
  stage.style.transform="";
}

registerMethod(100, { start: __m100_start, resetFn: __m100_reset, loopFn: __m100_loop, phaseNames: ['sw_run','sw_hold'] });
