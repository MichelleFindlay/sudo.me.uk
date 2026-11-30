let grStarted=false, grT=0, grIdx=0, GR=null, grShake=0;

// ---- THE GRINCH ----
// A green, grumpy figure glares down from a snowy mountain behind the city, comes down it on a rickety
// sleigh, and ruins Christmas: the lights go out street by street, the presents go into a sack, and
// then, for good measure, so do some of the buildings. He drags it all back up the mountain, but the
// city sings anyway, his heart grows, and he brings it all back down. Except the buildings.
// (Original captions; nothing quoted from the book.) Colours are literal hex modes.
const GR_BEATS=[
  {key:'mountain', cap:"CHRISTMAS EVE. HIGH ON THE MOUNTAIN ABOVE THE CITY, SOMEBODY GREEN AND GRUMPY HAS HAD QUITE ENOUGH OF CHRISTMAS."},
  {key:'descend',  cap:"HE COMES DOWN THE MOUNTAIN ON A RICKETY SLEIGH, PULLED BY A VERY RELUCTANT DOG WITH A HORN STRAPPED TO ITS HEAD."},
  {key:'lights',   cap:"FIRST, HE STEALS THE LIGHTS. THE CITY GOES DARK, STREET BY STREET.", long:true},
  {key:'presents', cap:"THEN THE PRESENTS. EVERY LAST ONE, INTO THE SACK."},
  {key:'city',     cap:"THEN, FOR GOOD MEASURE, HE STARTS STUFFING THE BUILDINGS IN AS WELL."},
  {key:'up',       cap:"HE DRAGS THE WHOLE LOT BACK UP THE MOUNTAIN, READY TO TIP IT OVER THE EDGE."},
  {key:'singing',  cap:"BUT DOWN IN THE DARK, WHAT'S LEFT OF THE CITY IS SINGING ANYWAY."},
  {key:'heart',    cap:"SOMETHING HAPPENS TO HIS HEART. IT GROWS. IT KEEPS GROWING. IT BREAKS THE MEASURING DEVICE."},
  {key:'back',     cap:"HE BRINGS IT ALL BACK DOWN: THE LIGHTS, THE PRESENTS, THE LOT. THE BUILDINGS DO NOT GO BACK QUITE THE WAY THEY CAME.", say:"SORRY ABOUT THE BUILDINGS"}
];
const GR_HOLD="CHRISTMAS SAVED. MOST OF THE CITY, NOT. \u2014 press RESET";

const GR_MAN=["  _/*","(>v<)","/[#]\\"," / \\ "];          // Santa hat, green face, red suit
const GR_DOG=["Y_  ","o_)~"];                              // a dog with one horn tied on
const GR_SLEIGH=["\\____/"];
const GR_HEARTS=[["<3"],[" _ _ ","( V )"," \\ / ","  V  "],[" .-. .-. ","(   V   )"," \\     / ","  \\   /  ","   \\ /   ","    V    "]];
const GR_FESTIVE=['#ff4040','#30c050','#ffd040','#ffffff','#40a0ff','#ff70d0'];

function grDur(beat){ const read=Math.max(40, Math.ceil(beat.cap.length*0.8)); return beat.long ? Math.max(read, Math.round(COLS*0.8)) : read; }
function grRand(a){ return a[(Math.random()*a.length)|0]; }
function grPlace(grid,mg,art,left,top,col){
  for(let i=0;i<art.length;i++){
    const r=Math.round(top)+i; if(r<0||r>=ROWS) continue;
    for(let j=0;j<art[i].length;j++){
      const ch=art[i][j], c=Math.round(left)+j; if(ch===" "||c<0||c>=COLS) continue;
      setCh(grid,r,c,ch); setMode(mg,r,c,typeof col==='function'?col(ch,i,j):col);
    }
  }
}
function grText(s,x,y,col,life){ GR.texts.push({s,x,y,col:col||'#ffffff',life:life||20}); }
function grBubble(grid,mg,x,top,text){ const len=text.length+4; mtDrawBubble(grid,mg,Math.max(Math.ceil(len/2),Math.min(COLS-1-Math.ceil(len/2),Math.round(x))),Math.round(top),text); }
function grPart(o){ GR.parts.push(Object.assign({vx:0,vy:0,g:0,life:20,col:'#ffffff',ch:'*'},o)); }
function grManCol(ch,i){ if(i===0) return ch==='*'?'#ffffff':'#e02020'; if(i===1) return (ch==='>'||ch==='<')?'#ffe040':'#5cbf2a'; if(i===2) return ch==='#'?'#e02020':'#5cbf2a'; return '#5cbf2a'; }
// the sack, which grows as it fills
function grSack(n){ const w=5+2*n, rows=["_".padStart(Math.ceil(w/2)).padEnd(w), "/"+"#".repeat(w-2)+"\\"]; for(let k=0;k<Math.max(1,n);k++) rows.push("("+"#".repeat(w-2)+")"); return rows; }
// the mountain's right-hand slope: the row it's at in column c (the path down)
function grSlopeY(c){ const G=GR; return Math.round(G.peakY+(c-G.peakX)*(G.footY-G.peakY)/Math.max(1,G.footX-G.peakX)); }

function grInit(){
  grStarted=true; grT=0; grIdx=0; grShake=0;
  if(cityGridArr.length!==ROWS){ cityGridArr=buildCity(); }
  GR={ peakX:Math.round(COLS*0.12), peakY:1, footX:Math.round(COLS*0.32), footY:streetRow-1,
       x:Math.round(COLS*0.12)-2, y:0, mode:'peak', dark:-1, sack:0, sackOn:false, heart:-1, singers:[],
       stolen:[], presents:[], fallen:0, buildings:cityBuildingSpans(), parts:[], texts:[], snow:[] };
  // presents waiting along the street
  for(let i=0;i<Math.max(6,Math.round(COLS/9));i++) GR.presents.push({x:Math.round(COLS*0.36+Math.random()*COLS*0.6), col:grRand(GR_FESTIVE), on:true});
  for(let i=0;i<Math.round(COLS*0.25);i++) GR.snow.push({x:Math.random()*COLS, y:Math.random()*streetRow, v:0.12+Math.random()*0.2});
  document.body.style.background="#070b1c";
}

function grRender(beat,f){
  if(cityGridArr.length!==ROWS){ cityGridArr=buildCity(); }
  const key=beat?beat.key:'hold', G=GR, grid=cityGridArr.slice(), mg=modeGridFill(ROWS,COLS,'city');
  // the mountain, behind the city: a snowcapped peak with a cave near the top
  for(let r=G.peakY;r<streetRow;r++){
    const half=Math.round((r-G.peakY)*(G.footX-G.peakX)/Math.max(1,G.footY-G.peakY));
    for(let c=Math.max(0,G.peakX-half);c<=Math.min(COLS-1,G.peakX+half);c++){
      if(grid[r][c]!==" ") continue;                       // buildings stand in front of it
      const edge=c===G.peakX-half||c===G.peakX+half, snowy=r<G.peakY+3;
      setCh(grid,r,c,edge?(c<G.peakX?"/":"\\"):(snowy?"^":((r*3+c)%7===0?".":" ")));
      setMode(mg,r,c,snowy?'#ffffff':'#5a6070');
    }
  }
  grPlace(grid,mg,["( )"],G.peakX-1,G.peakY+3,'#20222a');
  // presents still on the street
  for(const p of G.presents) if(p.on){ setCh(grid,streetRow-1,p.x,"#"); setMode(mg,streetRow-1,p.x,p.col); }
  // the singers, out in the dark
  for(const s of G.singers) grPlace(grid,mg,[" o ","/|\\"],s.x,streetRow-2,(ch,i)=>i===0?'#f0c8a0':s.col);
  // his sack (behind him, and kept on screen even when it's enormous)
  if(G.sackOn){ const s=grSack(G.sack); grPlace(grid,mg,s,Math.max(0,G.x-s[0].length-1),G.y-s.length+1,'#c8a070'); }
  // him: on the peak, on the sleigh, or on foot
  if(G.mode==='sleigh'){ grPlace(grid,mg,GR_SLEIGH,G.x-1,G.y,'#8a5a30'); grPlace(grid,mg,GR_DOG,G.x+6,G.y-1,(ch)=>ch==='Y'?'#e8e0c0':'#a0703a'); grPlace(grid,mg,GR_MAN,G.x,G.y-4,grManCol); }
  else grPlace(grid,mg,GR_MAN,G.x,G.y-3,grManCol);
  if(G.heart>=0){ const h=GR_HEARTS[Math.min(2,G.heart)]; grPlace(grid,mg,h,G.x+7,Math.max(0,G.y-h.length-1),'#ff3050'); }   // (kept below the top edge)
  // snow, then the effects on top
  for(const s of G.snow){ const r=Math.round(s.y), c=Math.round(s.x); if(r>=0&&r<streetRow&&c>=0&&c<COLS&&grid[r][c]===" "){ setCh(grid,r,c,(c+r)%5?".":"*"); setMode(mg,r,c,'#dfe8ff'); } }
  for(const p of G.parts){ const r=Math.round(p.y), c=Math.round(p.x); if(r>=0&&r<ROWS&&c>=0&&c<COLS){ setCh(grid,r,c,p.ch); setMode(mg,r,c,p.col); } }
  for(const t of G.texts){ const r=Math.round(t.y); if(r<0||r>=ROWS) continue; const l=Math.max(0,Math.min(COLS-t.s.length,Math.round(t.x-t.s.length/2))); for(let j=0;j<t.s.length;j++){ setCh(grid,r,l+j,t.s[j]); setMode(mg,r,l+j,t.col); } }
  if(beat && beat.say && f>0.55 && f<0.97) grBubble(grid,mg,G.x+2,G.y-3,beat.say);
  scene.innerHTML=paint(grid,mg,'city');
}

function grStep(){
  const G=GR;
  for(const s of G.snow){ s.y+=s.v; s.x+=Math.sin((s.y+s.x)*0.3)*0.12; if(s.y>=streetRow){ s.y=0; s.x=Math.random()*COLS; } }
  for(const p of G.parts){
    if(p.home){ const tx=G.x-4, ty=G.y-2; p.vx=(tx-p.x)*0.15; p.vy=(ty-p.y)*0.15; if(Math.abs(tx-p.x)<1.5&&Math.abs(ty-p.y)<1.5) p.life=0; }   // flying into the sack
    p.x+=p.vx; p.y+=p.vy; p.vy+=p.g; p.life--;
  }
  G.parts=G.parts.filter(p=>p.life>0 && p.x>=-2 && p.x<COLS+2 && p.y>=-3 && p.y<ROWS);
  for(const t of G.texts){ t.life--; if(t.life%3===0) t.y--; }
  G.texts=G.texts.filter(t=>t.life>0);
}

function __m104_loop(){
  if(phase==='gr_run'){
    if(!grStarted) grInit();
    const beat=GR_BEATS[grIdx], dur=grDur(beat), f=grT/Math.max(1,dur-1), key=beat.key, G=GR;

    if(key==='mountain'){
      G.x=G.peakX-2; G.y=G.peakY+3;
      if(grT%16===0) grText(grRand(["*grumble*","HMPH","*glare*"]),G.x+2,G.y-5,'#5cbf2a',12);
    }
    if(key==='descend'){
      // down the right-hand slope, faster and faster, throwing up snow
      if(grT===0) G.mode='sleigh';
      const e=Math.pow(f,1.6); G.x=Math.round(G.peakX+(G.footX-G.peakX)*e); G.y=grSlopeY(G.x);
      if(grT%2===0) grPart({x:G.x,y:G.y,vx:-0.6-Math.random()*0.6,vy:-0.4,g:0.05,ch:grRand(['*','.']),col:'#ffffff',life:10});
      if(grT%14===0) grText(grRand(["WHEEE","*yip*","FASTER, DOG"]),G.x+4,G.y-6,'#ffffff',10);
    }
    if(key==='lights'){
      // on foot across the city; every lit window he passes goes dark (and is remembered, for later)
      if(grT===0){ G.mode='walk'; G.y=streetRow-1; G.sackOn=true; }
      G.x=Math.min(COLS-6, G.footX+(COLS-6-G.footX)*f);
      for(let c=Math.max(0,Math.round(G.dark));c<=Math.round(G.x);c++) for(let r=0;r<streetRow;r++){ const ch=cityGridArr[r][c]; if(ch==="."||ch===":"){ G.stolen.push([r,c,ch]); setCh(cityGridArr,r,c," "); } }
      G.dark=G.x;
      if(grT%10===0) grText(grRand(["*unscrew*","*click*","mine"]),G.x+2,streetRow-6,'#5cbf2a',10);
    }
    if(key==='presents'){
      // back the other way, and every present flies into the sack as he passes
      G.x=Math.max(G.footX+2, COLS-6-(COLS-6-G.footX-2)*f);
      for(const p of G.presents) if(p.on && Math.abs(p.x-G.x)<6){ p.on=false; G.sack=Math.min(6,G.sack+0.35); grPart({x:p.x,y:streetRow-1,home:true,ch:"#",col:p.col,life:40}); }
      if(grT%12===0) grText("*stuff*",G.x-4,streetRow-7,'#c8a070',10);
    }
    if(key==='city'){
      // the tallest buildings, one after another, get yanked into the sack
      const up=G.buildings.filter(B=>!B.down), target=Math.ceil(G.buildings.length*0.4);
      if(grT%Math.max(3,Math.floor(dur/Math.max(1,target)))===0 && G.fallen<target && up.length){
        const B=up.sort((p,q)=>Math.abs((p[0]+p[1])/2-G.x)-Math.abs((q[0]+q[1])/2-G.x))[0]; B.down=true; G.fallen++;
        for(let c=B[0];c<=B[1];c++){ for(let r=0;r<streetRow;r++){ if(cityGridArr[r][c]!==" " && Math.random()<0.15) grPart({x:c,y:r,home:true,ch:cityGridArr[r][c],col:'#9fb3d6',life:40}); setCh(cityGridArr,r,c," "); }
          if(Math.random()<0.6) setCh(cityGridArr,streetRow-1,c,grRand([".",",","_"])); }
        G.sack=Math.min(10,G.sack+0.6); grShake=Math.max(grShake,3);
        grText(grRand(["*YOINK*","*SHLOOP*","*CRAM*"]),(B[0]+B[1])/2,streetRow-8,'#ffffff',14);
      }
    }
    if(key==='up'){
      // dragging the enormous sack back up the slope to the peak
      if(grT===0) G.mode='walk';
      G.x=Math.round(G.footX+(G.peakX+2-G.footX)*f); G.y=Math.max(G.peakY+3,grSlopeY(G.x));
      if(grT%12===0) grText(grRand(["*heave*","*HEAVE*","*grunt*"]),G.x+2,G.y-5,'#5cbf2a',10);
    }
    if(key==='singing'){
      G.x=G.peakX+2; G.y=G.peakY+3;
      if(grT===0) for(let x=Math.round(COLS*0.36);x<COLS-3;x+=Math.max(5,Math.round(COLS/14))) G.singers.push({x, col:grRand(GR_FESTIVE)});
      if(grT%7===0){ const s=grRand(G.singers); if(s) grText(grRand(["~ la la la ~","~ fa la la ~","~ hmm hmm ~"]),s.x+1,streetRow-4,'#ffd040',14); }
      if(grT===Math.round(dur*0.6)) grText("...?",G.x+2,G.y-5,'#5cbf2a',20);
    }
    if(key==='heart'){
      G.heart=f<0.3?0:f<0.6?1:2;
      if(grT===Math.round(dur*0.75)){ grShake=4; grText("*CRACK*  [====|> BROKEN",G.x+12,G.y-9,'#ffffff',24); }
    }
    if(key==='back'){
      // down he comes, and everything goes back: the lights, the presents (the buildings stay where they fell)
      if(grT===0){ G.mode='sleigh'; G.heart=-1; }
      const e=Math.min(1,f*1.6); G.x=Math.round(G.peakX+(G.footX-G.peakX)*e); G.y=grSlopeY(G.x);
      if(f>0.5 && G.stolen.length){ for(let k=0;k<Math.max(1,Math.ceil(G.stolen.length/12));k++){ const w=G.stolen.pop(); if(w && cityGridArr[w[0]][w[1]]===" ") setCh(cityGridArr,w[0],w[1],w[2]); } }
      if(f>0.6){ G.sack=Math.max(0,G.sack-0.3); for(const p of G.presents) if(!p.on && Math.random()<0.1) p.on=true; if(G.sack<=0) G.sackOn=false; }
    }

    if(grShake>0.3){ stage.style.transform="translate("+((Math.random()-0.5)*2*grShake).toFixed(1)+"px,"+((Math.random()-0.5)*2*grShake).toFixed(1)+"px)"; grShake*=0.86; }
    else { stage.style.transform=""; grShake=0; }
    grStep();
    grRender(beat,f);
    sub.textContent=beat.cap; sub.style.color="#7ddf4a"; sub.style.textShadow="0 0 8px #e02020";
    grT++;
    if(grT>=dur){ grT=0; grIdx++; if(grIdx>=GR_BEATS.length){ phase='gr_hold'; } }
    timer=setTimeout(loop,80);
  }else if(phase==='gr_hold'){
    stage.style.transform="";
    grStep(); grT++;
    if(grT%30===0){ const s=grRand(GR.singers); if(s) grText("~ fa la la ~",s.x+1,streetRow-4,'#ffd040',14); }
    grRender(null,0);
    cmd.textContent="$ _"; cmd.style.color="#0f0"; cmd.style.textShadow="0 0 14px #0f0";
    sub.textContent=GR_HOLD; sub.style.color="#7ddf4a"; sub.style.textShadow="0 0 8px #e02020";
    sub.className="";
    timer=setTimeout(loop,140);
  }
}

function __m104_start(){
  attackMode='gr_run';
  cmd.style.color="#5cbf2a"; cmd.style.textShadow="0 0 20px #e02020";
  grStarted=false; phase='gr_run';
}

function __m104_reset(){
  grStarted=false; grT=0; grIdx=0; GR=null; grShake=0;
  stage.style.transform="";
}

registerMethod(104, { start: __m104_start, resetFn: __m104_reset, loopFn: __m104_loop, phaseNames: ['gr_run','gr_hold'] });
