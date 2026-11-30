let avStarted=false, avT=0, avIdx=0, AV=null, avShake=0;

// ---- THE ADVENT CALENDAR ----
// The cursed advent calendar of Netherbridge: the city grows a row of skyscrapers covered in giant
// numbered doors (scattered, like a real advent calendar), and one door opens each day, 1 to 24,
// each with a little picture of what's behind it. Then the city boundary moves.
// Colours are literal hex modes.
const AV_DAYS=[
  ["THE COUNCIL PUTS UP THE CHRISTMAS LIGHTS. THEY SPELL SOMETHING DIFFERENT FROM EVERY STREET. NONE OF IT IS FESTIVE.", ["HELP ","RUN  "]],
  ["YOUR BUS ARRIVES ON TIME. NOBODY ON BOARD IS BLINKING.", ["[o o]","====="]],
  ["A NEW COFFEE SHOP OPENS. IT ONLY SELLS YESTERDAY'S COFFEE, AND IT'S ALWAYS THE ONE YOU DIDN'T DRINK.", [" c[_]","YDAY "]],
  ["THE PIGEONS IN THE MAIN SQUARE HAVE STARTED STANDING IN A PERFECT GRID. THE COUNCIL SAYS THIS IS FINE.", ["v v v","v v v"]],
  ["BIN DAY MOVES TO A WEDNESDAY. IT DOESN'T SAY WHICH WEEK.", ["[BIN]","WED? "]],
  ["THE ROAD WORKS ON THE HIGH STREET FIND ANOTHER, SMALLER HIGH STREET UNDERNEATH. ITS SHOPS ARE OPEN.", ["|_|_|","|.|.|"]],
  ["EVERY PELICAN CROSSING BEEPS IN TIME WITH YOUR HEARTBEAT. IT SPEEDS UP WHEN YOU LOOK AT IT.", ["[o]  ","beep "]],
  ["THE CHRISTMAS MARKET GETS A MULLED WINE STALL. THE CUPS ARE WARM BEFORE ANYONE POURS.", [" ~~  "," c[_]"]],
  ["THE TOWN HALL CLOCK STRIKES 13. THE MAYOR PUTS OUT A STATEMENT WELCOMING \"THE NEW HOUR\".", [" (13)","XIII "]],
  ["YOUR NEIGHBOUR'S INFLATABLE SANTA HAS TURNED TO FACE YOUR WINDOW. IT WASN'T PLUGGED IN.", [" (oo)"," /#\\ "]],
  ["THE UNDERGROUND GETS A NEW STOP BETWEEN TWO OTHERS. THE MAP SAYS IT HAS ALWAYS BEEN THERE.", ["-o-o-","  ?  "]],
  ["THE OFFICE PARTY IS CANCELLED. EVERYONE TURNS UP ANYWAY. NOBODY REMEMBERS SENDING THE INVITE.", [" o o ","\\|/|/"]],
  ["SNOW FALLS, BUT ONLY ON ONE PERSON PER STREET. TODAY IT'S YOU.", [" * * ","  o  "]],
  ["THE BIG WHEEL GOES ROUND ONE MORE TIME THAN IT SHOULD. THE VIEW FROM THE TOP SHOWS A DIFFERENT CITY.", ["(-o-)"," /\\  "]],
  ["THE CAROL SINGERS KNOW YOUR NAME AND YOUR WIFI PASSWORD. THEY'RE SINGING BOTH.", ["o o o","WIFI?"]],
  ["A PARKING TICKET APPEARS ON YOUR CAR, DATED 1974. THE FINE HAS BEEN GAINING INTEREST.", ["[PCN]","1974 "]],
  ["THE CITY'S STATUES HAVE ALL MOVED ONE PLINTH TO THE LEFT. NOBODY CAN FIND THE LAST ONE.", ["o o _","[][][]"]],
  ["EVERY SELF-CHECKOUT IN THE CITY SAYS \"UNEXPECTED ITEM IN BAGGING AREA\". THE BAGGING AREAS ARE EMPTY.", ["UNEXP","ITEM!"]],
  ["THE CANAL FREEZES SOLID. SOMETHING UNDERNEATH IS ICE-SKATING UPSIDE DOWN, KEEPING PACE WITH YOU.", ["=====","~^~~~"]],
  ["THE LIBRARY RETURNS A BOOK YOU NEVER BORROWED. IT'S A BIOGRAPHY OF YOU. THE LAST CHAPTER IS STILL BEING WRITTEN.", ["[BIO]","YOU.."]],
  ["THE SHORTEST DAY. SUNRISE IS CANCELLED. THE SUN COMES UP IN THE SUBURBS ANYWAY, OUT OF SPITE.", ["\\ | /","--O--"]],
  ["EVERY LAMPPOST NOW HAS A MISSING POSTER FOR THE SAME CAT. THE CAT IS SITTING UNDER EACH ONE.", ["LOST ","=^.^="]],
  ["THE CHRISTMAS TREE IN THE SQUARE HAS GROWN A NEW RING. IT'S IN YOUR HANDWRITING.", ["((@))","yours"]],
  ["THE FINAL DOOR IS ALREADY OPEN. SOMETHING HAS BEEN EATING THE CHOCOLATES FROM THE INSIDE SINCE DAY 1. IT SAYS THANK YOU.", [" o o ","  v  "]]
];
const AV_BEATS=[{key:'intro', cap:"THE CURSED ADVENT CALENDAR OF NETHERBRIDGE (POP. FLUCTUATING). 24 DOORS. SOME OF THEM OPEN INWARDS. SOME OPEN YOU."}]
  .concat(AV_DAYS.map((d,i)=>({key:'door', day:i+1, cap:"["+String(i+1).padStart(2,"0")+"] "+d[0]})))
  .concat([{key:'outro', cap:"MERRY CHRISTMAS FROM NETHERBRIDGE. PLEASE DO NOT LEAVE THE CITY BOUNDARY. IT HAS MOVED.", long:true}]);
const AV_HOLD="PLEASE DO NOT LEAVE THE CITY BOUNDARY. \u2014 press RESET";
const AV_W=8;                                             // a door: 8 wide (6 inside), 3 or 4 tall

function avDur(beat){ const read=Math.max(45, Math.ceil(beat.cap.length*0.8)); return beat.long ? Math.max(read,90) : read; }
function avRand(a){ return a[(Math.random()*a.length)|0]; }
function avPlace(grid,mg,art,left,top,col){
  for(let i=0;i<art.length;i++){
    const r=Math.round(top)+i; if(r<0||r>=ROWS) continue;
    for(let j=0;j<art[i].length;j++){
      const ch=art[i][j], c=Math.round(left)+j; if(c<0||c>=COLS) continue;
      if(ch==="\u0000") continue;                          // transparent
      setCh(grid,r,c,ch); setMode(mg,r,c,typeof col==='function'?col(ch,i,j):col);
    }
  }
}
function avText(s,x,y,col,life,rise){ AV.texts.push({s,x,y,col:col||'#ffffff',life:life||20,rise:rise!==false}); }
function avPart(o){ AV.parts.push(Object.assign({vx:0,vy:0,g:0,life:20,col:'#ffffff',ch:'*'},o)); }

function avInit(){
  avStarted=true; avT=0; avIdx=0; avShake=0;
  if(cityGridArr.length!==ROWS){ cityGridArr=buildCity(); }
  // as many rows of doors as fit above the street, and enough towers to hold all 24
  // the layout: 6 towers of 4 doors if they fit, then 8 of 3, 4 of 6, 12 of 2, 3 of 8; each tried with a
  // gap between the rows of doors first, then packed tight on short screens
  const h=streetRow>=22?4:3, tw=AV_W+2;
  let nCols=4, nRows=6, top=2, gap=1, found=false;
  for(const [c,r] of [[6,4],[8,3],[4,6],[12,2],[3,8]]){ for(const g of [1,0]){ const t=g?2:1;
    if(r*(h+g)<=streetRow-t-1 && c*(tw+2)<=COLS){ nCols=c; nRows=r; top=t; gap=g; found=true; break; } } if(found) break; }
  const spacing=Math.floor(COLS/nCols);
  const towers=[], doors=[];
  for(let i=0;i<nCols;i++){ const x=Math.round(i*spacing+(spacing-tw)/2); towers.push({x}); }
  let k=0;
  for(let j=0;j<nRows && k<24;j++) for(let i=0;i<nCols && k<24;i++,k++) doors.push({x:towers[i].x+1, y:top+j*(h+gap), tower:i});
  // the numbers are scattered across the doors, like a real advent calendar
  const nums=Array.from({length:24},(_,i)=>i+1); for(let i=nums.length-1;i>0;i--){ const j=(Math.random()*(i+1))|0; [nums[i],nums[j]]=[nums[j],nums[i]]; }
  doors.forEach((d,i)=>{ d.n=nums[i]; d.open=0; });
  // each tower: from just above its highest door down to the street, built into the city
  for(const T of towers){
    T.top=top-1;
    for(let r=T.top;r<streetRow;r++) for(let c=T.x;c<T.x+tw && c<COLS;c++){
      if(c<0) continue;
      const edge=c===T.x||c===T.x+tw-1;
      const ch = r===T.top ? "_" : edge ? "|" : ((r+c)%2===0 ? avRand(["."," ",":"," "]) : " ");
      setCh(cityGridArr,r,c,ch);
    }
  }
  AV={ h, towers, doors, current:null, parts:[], texts:[], snow:[], boundary:0, sun:null, person:null, rise:0 };
  for(let i=0;i<Math.round(COLS*0.15);i++) AV.snow.push({x:Math.random()*COLS, y:Math.random()*streetRow, v:0.1+Math.random()*0.15});
  document.body.style.background="#080a18";
}

// a door: closed (numbered, with a knob), opening (swinging aside), or open (the day's picture inside)
function avDoor(grid,mg,d,active){
  const h=AV.h, W=AV_W, num="["+String(d.n).padStart(2,"0")+"]";
  const frame=(d.n%2)?'#c03030':'#30a050', gold='#ffd040';
  if(d.open<=0){
    const rows=h===4 ? ["+"+"-".repeat(W-2)+"+", "| "+num+" |", "|  ()  |", "+"+"-".repeat(W-2)+"+"] : ["+"+"-".repeat(W-2)+"+", "| "+num+" |", "+"+"-".repeat(W-2)+"+"];
    avPlace(grid,mg,rows,d.x,d.y,(ch,i)=>/[0-9]/.test(ch)?gold:ch==='('||ch===')'?gold:(active?gold:frame));
    return;
  }
  // open: the frame, the inside (dark, then the picture), and the door itself swung off to the side
  const pic=AV_DAYS[d.n-1][1], inner=h-2;
  const rows=["+"+"-".repeat(W-2)+"+"];
  for(let i=0;i<inner;i++) rows.push("|"+(pic[i]||"").padEnd(W-2).slice(0,W-2)+"|");
  rows.push("+"+"-".repeat(W-2)+"+");
  const show=Math.min(1,d.open);                          // the picture fades in as the door finishes opening
  avPlace(grid,mg,rows,d.x,d.y,(ch,i,j)=>{
    if(i===0||i===rows.length-1||j===0||j===W-1) return active?gold:frame;
    if(show<1 && ((i*7+j*3)%10)/10>show) return '#20222a';
    return d.n===24 ? '#ff3030' : d.n===21 ? '#ffd040' : active ? '#f4f0e0' : '#a8a8b8';
  });
  if(d.open<1.2){ for(let i=0;i<h;i++){ const c=d.x+W, r=d.y+i; if(c<COLS&&r>=0&&r<ROWS){ setCh(grid,r,c,"\\"); setMode(mg,r,c,frame); } } }
}

function avRender(beat,f){
  if(cityGridArr.length!==ROWS){ cityGridArr=buildCity(); }
  const A=AV, grid=cityGridArr.slice(), mg=modeGridFill(ROWS,COLS,'city');
  // the towers rising up at the start: anything above the rising line is hidden
  if(A.rise<1) for(const T of A.towers){ const visTop=Math.round(streetRow-(streetRow-T.top)*A.rise);
    for(let r=0;r<visTop;r++) for(let c=T.x;c<T.x+AV_W+2&&c<COLS;c++){ if(c<0) continue; setCh(grid,r,c," "); } }
  // snow
  for(const s of A.snow){ const r=Math.round(s.y), c=Math.round(s.x); if(r>=0&&r<streetRow&&c>=0&&c<COLS&&grid[r][c]===" "){ setCh(grid,r,c,(c+r)%4?".":"*"); setMode(mg,r,c,'#c8d0e0'); } }
  if(A.rise>=0.95) for(const d of A.doors) avDoor(grid,mg,d,d===A.current);
  // day 13: the one person it's snowing on; day 21: the sun, coming up in the suburbs out of spite
  if(A.person){ avPlace(grid,mg,[" o ","/|\\"],A.person.x-1,streetRow-2,(ch,i)=>i===0?'#f0c8a0':'#80a0ff'); }
  if(A.sun){ avPlace(grid,mg,["\\ | /","--O--"],1,Math.round(A.sun.y),'#ffd040'); }
  // the city boundary, creeping in from both edges
  if(A.boundary>0) for(const side of [0,1]){ const c=side?COLS-1-Math.round(A.boundary):Math.round(A.boundary);
    for(let r=0;r<=streetRow;r++){ if(c<0||c>=COLS) continue; if((r+(avT>>1))%3!==0){ setCh(grid,r,c,"|"); setMode(mg,r,c,'#ff3030'); } }
    for(let x=0;x<Math.round(A.boundary)&&x<COLS;x++) for(let r=0;r<=streetRow;r++){ const cc=side?COLS-1-x:x; setMode(mg,r,cc,'#2a1418'); } }
  for(const p of A.parts){ const r=Math.round(p.y), c=Math.round(p.x); if(r>=0&&r<ROWS&&c>=0&&c<COLS){ setCh(grid,r,c,p.ch); setMode(mg,r,c,p.col); } }
  for(const t of A.texts){ const r=Math.round(t.y); if(r<0||r>=ROWS) continue; const l=Math.max(0,Math.min(COLS-t.s.length,Math.round(t.x-t.s.length/2))); for(let j=0;j<t.s.length;j++){ setCh(grid,r,l+j,t.s[j]); setMode(mg,r,l+j,t.col); } }
  scene.innerHTML=paint(grid,mg,'city');
}

function avStep(){
  const A=AV;
  for(const s of A.snow){ s.y+=s.v; s.x+=Math.sin((s.y+s.x)*0.3)*0.1; if(s.y>=streetRow){ s.y=0; s.x=Math.random()*COLS; } }
  for(const p of A.parts){ p.x+=p.vx; p.y+=p.vy; p.vy+=p.g; p.life--; }
  A.parts=A.parts.filter(p=>p.life>0 && p.x>=-2 && p.x<COLS+2 && p.y>=-3 && p.y<ROWS);
  for(const t of A.texts){ t.life--; if(t.rise && t.life%3===0) t.y--; }
  A.texts=A.texts.filter(t=>t.life>0);
  for(const d of A.doors) if(d.open>0 && d.open<1.2) d.open+=0.08;
}

function __m107_loop(){
  if(phase==='av_run'){
    if(!avStarted) avInit();
    const beat=AV_BEATS[avIdx], dur=avDur(beat), f=avT/Math.max(1,dur-1), A=AV;

    if(beat.key==='intro'){ A.rise=Math.min(1,f*1.4); if(avT%8===0 && A.rise<1) avShake=Math.max(avShake,1); }
    if(beat.key==='door'){
      A.rise=1;
      const d=A.doors.find(x=>x.n===beat.day);
      if(avT===0){ A.current=d; if(d) d.open=beat.day===24?1.2:0.01; A.person=null; A.sun=null; if(beat.day===24 && d) avText("(already open)",d.x+AV_W/2,d.y-1,'#ff3030',30,false); }
      const day=beat.day, cx=d?d.x+AV_W/2:COLS/2;
      if(day===9 && avT%5===0 && avT<65) avText("*BONG* "+(Math.floor(avT/5)+1),COLS/2,2,'#ffd040',8,false);
      if(day===7 && avT%Math.max(2,10-Math.floor(f*8))===0) avText("beep",Math.random()*COLS,streetRow-3,'#ff3030',6);
      if(day===13){ if(avT===0) A.person={x:Math.round(COLS*0.6)}; if(avT%2===0) avPart({x:A.person.x+(Math.random()-0.5)*3,y:streetRow-6,vx:0,vy:0.25,ch:"*",col:'#ffffff',life:14}); }
      if(day===15 && avT%12===0) avText(avRand(["~ "+"YOUR NAME"+" ~","~ password123 ~","~ fa la la ~"]),Math.random()*COLS,streetRow-4,'#ffd040',14);
      if(day===18 && avT%10===0) avText("UNEXPECTED ITEM",Math.random()*COLS,streetRow-3,'#ff9500',10);
      if(day===21){ if(avT===0) A.sun={y:streetRow-1}; A.sun.y=Math.max(streetRow-6,A.sun.y-0.08); document.body.style.background="#030408"; }
      else document.body.style.background="#080a18";
      if(day===22 && avT%9===0) avText("=^.^=",Math.random()*COLS,streetRow-2,'#c8a070',10,false);
      if(day===24 && avT===Math.round(dur*0.5)) avText("THANK YOU.",cx,d?d.y+A.h+1:streetRow-4,'#ff3030',Math.round(dur*0.5),false);
    }
    if(beat.key==='outro'){
      A.current=null; A.person=null; A.sun=null;
      A.boundary=Math.min(COLS*0.18, f*COLS*0.22);
      if(avT%14===0) avShake=Math.max(avShake,1);
    }

    if(avShake>0.3){ stage.style.transform="translate("+((Math.random()-0.5)*2*avShake).toFixed(1)+"px,"+((Math.random()-0.5)*2*avShake).toFixed(1)+"px)"; avShake*=0.86; }
    else { stage.style.transform=""; avShake=0; }
    avStep();
    avRender(beat,f);
    sub.textContent=beat.cap; sub.style.color="#e8e0c8"; sub.style.textShadow="0 0 8px #c03030";
    avT++;
    if(avT>=dur){ avT=0; avIdx++; if(avIdx>=AV_BEATS.length){ phase='av_hold'; } }
    timer=setTimeout(loop,80);
  }else if(phase==='av_hold'){
    stage.style.transform="";
    avStep(); avT++;
    avRender(null,0);
    cmd.textContent="$ _"; cmd.style.color="#0f0"; cmd.style.textShadow="0 0 14px #0f0";
    sub.textContent=AV_HOLD; sub.style.color="#e8e0c8"; sub.style.textShadow="0 0 8px #c03030";
    sub.className="";
    timer=setTimeout(loop,140);
  }
}

function __m107_start(){
  attackMode='av_run';
  cmd.style.color="#e8e0c8"; cmd.style.textShadow="0 0 20px #c03030";
  avStarted=false; phase='av_run';
}

function __m107_reset(){
  avStarted=false; avT=0; avIdx=0; AV=null; avShake=0;
  stage.style.transform="";
}

registerMethod(107, { start: __m107_start, resetFn: __m107_reset, loopFn: __m107_loop, phaseNames: ['av_run','av_hold'] });
