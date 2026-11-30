let jkStarted=false, jkT=0, jkIdx=0, JK=null, jkShake=0;

// ---- JACK ----
// Christmas, invaded by Halloween: a pumpkin-shaped door opens in the city's Christmas tree and out
// march a tall pinstriped skeleton and everyone he lives with. They decorate the city their way, he
// takes off in a coffin sleigh behind skeleton reindeer and a glowing-nosed ghost dog, and his
// "presents" (snakes, toothy ducks) start eating buildings. The army shoots the sleigh down, he says
// sorry, the real Santa puts it mostly right, and Halloween Town sees snow for the first time.
// (Original captions; no song lyrics.) Colours are literal hex modes.
const JK_BEATS=[
  {key:'door',     cap:"CHRISTMAS EVE. A DOOR SHAPED LIKE A PUMPKIN APPEARS IN THE TRUNK OF THE CITY'S CHRISTMAS TREE. IT CREAKS OPEN."},
  {key:'arrive',   cap:"OUT MARCHES A VERY TALL SKELETON IN A PINSTRIPE SUIT, AND EVERYONE HE LIVES WITH.", long:true},
  {key:'decorate', cap:"THEY'VE DECIDED TO DO CHRISTMAS THIS YEAR. THEY'VE BEEN READING ABOUT IT. THEY HAVE GOT SOME OF IT WRONG."},
  {key:'sleigh',   cap:"HE TAKES OFF IN A COFFIN SLEIGH PULLED BY SKELETON REINDEER, WITH A GHOST DOG AND ITS GLOWING NOSE OUT IN FRONT.", long:true},
  {key:'presents', cap:"HE DELIVERS THE PRESENTS. A SNAKE THAT SWALLOWS THE CHRISTMAS TREE. A DUCK WITH TEETH. A WREATH THAT BITES."},
  {key:'eaten',    cap:"THE CITY PANICS. THE PRESENTS GET HUNGRY. SEVERAL BUILDINGS ARE EATEN.", long:true},
  {key:'army',     cap:"THE ARMY IS CALLED. SEARCHLIGHTS SWEEP THE SKY."},
  {key:'shot',     cap:"THE SLEIGH IS SHOT DOWN, AND COMES DOWN ON TOP OF ONE OF THE FEW BUILDINGS STILL STANDING."},
  {key:'sorry',    cap:"HE CLIMBS OUT OF THE WRECKAGE, DUSTS HIMSELF OFF, AND DECIDES CHRISTMAS IS PROBABLY BEST LEFT TO THE PROFESSIONALS.", say:"SORRY ABOUT THE SNAKE"},
  {key:'snow',     cap:"THE REAL SANTA PUTS THINGS MOSTLY RIGHT, AND MAKES IT SNOW. HALLOWEEN TOWN THINKS IT'S THE MOST WONDERFUL THING IT HAS EVER SEEN.", long:true}
];
const JK_HOLD="HAPPY HALLOWEEN. MERRY CHRISTMAS. \u2014 press RESET";

const JK_JACK=[" .-. ","(o o)"," |=| ","/|||\\"," ||| "," / \\ "];
const JK_TREE=["    *    ","   /^\\   ","  /^^^\\  "," /^^^^^\\ ","/^^(O)^^\\","   |||   "];
// everyone he lives with: [art, colour of the body]
const JK_FOLK=[
  [[" ^ ","(v)","/W\\"],'#a050e0'],   // a vampire
  [[" A ","(o)","/#\\"],'#50a050'],   // a witch
  [["/\\/\\","(oo)","/||\\"],'#a0703a'],// a werewolf
  [["_|_","(:)","/#\\"],'#c0c0c8'],   // a two-faced mayor
  [[" o ","/|\\","/ \\"],'#ff8020'],  // three trick-or-treaters
  [[" o ","/|\\","/ \\"],'#ff8020'],
  [[" o ","/|\\","/ \\"],'#ff8020'],
  [[" ^ ","(v)","/W\\"],'#a050e0']    // another vampire
];
const JK_SPOOKY=['#ff8020','#a050e0','#50ff50'];

function jkDur(beat){ const read=Math.max(40, Math.ceil(beat.cap.length*0.8)); return beat.long ? Math.max(read, 100) : read; }
function jkRand(a){ return a[(Math.random()*a.length)|0]; }
function jkPlace(grid,mg,art,left,top,col){
  for(let i=0;i<art.length;i++){
    const r=Math.round(top)+i; if(r<0||r>=ROWS) continue;
    for(let j=0;j<art[i].length;j++){
      const ch=art[i][j], c=Math.round(left)+j; if(ch===" "||c<0||c>=COLS) continue;
      setCh(grid,r,c,ch); setMode(mg,r,c,typeof col==='function'?col(ch,i,j):col);
    }
  }
}
function jkText(s,x,y,col,life,rise){ JK.texts.push({s,x,y,col:col||'#ffffff',life:life||20,rise:rise!==false}); }
function jkBubble(grid,mg,x,top,text){ const len=text.length+4; mtDrawBubble(grid,mg,Math.max(Math.ceil(len/2),Math.min(COLS-1-Math.ceil(len/2),Math.round(x))),Math.round(top),text); }
function jkPart(o){ JK.parts.push(Object.assign({vx:0,vy:0,g:0,life:20,col:'#ffffff',ch:'*'},o)); }
function jkDownShare(){ return JK.buildings.length ? JK.buildings.filter(b=>b.down).length/JK.buildings.length : 1; }
function jkCollapse(b,txt){
  b.down=true; let top=streetRow;
  for(let c=b.l;c<=b.r;c++){ for(let r=0;r<streetRow;r++) if(cityGridArr[r][c]!==" "){ top=Math.min(top,r); setCh(cityGridArr,r,c," "); } if(Math.random()<0.6) setCh(cityGridArr,streetRow-1,c,jkRand([".",",","_","#"])); }
  jkShake=Math.max(jkShake,4);
  jkText(txt||jkRand(["*CHOMP*","*GULP*","*CRUNCH*"]),(b.l+b.r)/2,Math.max(1,top-1),'#50ff50',16);
  for(let q=0;q<16;q++) jkPart({x:(b.l+b.r)/2,y:top+Math.random()*(streetRow-top),vx:(Math.random()-0.5)*2,vy:-Math.random(),g:0.1,ch:jkRand(['#','.','*',':']),col:jkRand(['#9fb3d6','#8a8f99','#ff8020']),life:14});
}

function jkInit(){
  jkStarted=true; jkT=0; jkIdx=0; jkShake=0;
  if(cityGridArr.length!==ROWS){ cityGridArr=buildCity(); }
  const tx=Math.round(COLS*0.18);
  // (the tree stands in front of the buildings rather than clearing a gap: clearing would cut away
  // ground-floor walls, which cityBuildingSpans() relies on to find whole buildings)
  JK={ tree:tx, treeGone:false, doorOpen:false, jack:null, folk:[], spook:-1, bats:[], sleigh:null, presents:[], monsters:[],
       buildings:cityBuildingSpans().map(([l,r])=>({l,r,down:false})), lights:[], snow:[], santa:null, parts:[], texts:[] };
  document.body.style.background="#0a0614";
}

function jkRender(beat,f){
  if(cityGridArr.length!==ROWS){ cityGridArr=buildCity(); }
  const J=JK, grid=cityGridArr.slice(), mg=modeGridFill(ROWS,COLS,'city');
  // Halloween decorations: windows going orange, purple and green, spreading out from the tree
  if(J.spook>0) for(let r=0;r<streetRow;r++) for(let c=0;c<COLS;c++){ const ch=grid[r][c]; if((ch==="."||ch===":") && Math.abs(c-J.tree-4)<=J.spook) setMode(mg,r,c,JK_SPOOKY[(r+c)%3]); }
  // the tree, with its pumpkin door
  if(!J.treeGone) jkPlace(grid,mg,JK_TREE,J.tree,streetRow-JK_TREE.length,(ch,i)=>ch==='*'?'#ffd040':(ch==='O'||(i===4&&(ch==='('||ch===')')))?(J.doorOpen?'#ff8020':'#c06010'):i===5?'#8a5a30':'#30a050');
  // snow
  for(const s of J.snow){ const r=Math.round(s.y), c=Math.round(s.x); if(r>=0&&r<streetRow&&c>=0&&c<COLS&&grid[r][c]===" "){ setCh(grid,r,c,(c+r)%4?".":"*"); setMode(mg,r,c,'#e8f0ff'); } }
  for(const b of J.bats){ const r=Math.round(b.y), c=Math.round(b.x); if(r>=0&&r<ROWS&&c>=0&&c<COLS){ setCh(grid,r,c,(jkT>>1)%2?"w":"v"); setMode(mg,r,c,'#a050e0'); } }
  // everyone he lives with, and him
  for(const p of J.folk) jkPlace(grid,mg,JK_FOLK[p.k][0],p.x,streetRow-JK_FOLK[p.k][0].length,(ch,i)=>i===0&&p.k===3?'#c0c0c8':(ch==='o'||ch==='v')&&i===1?'#f0e0c0':JK_FOLK[p.k][1]);
  if(J.jack) jkPlace(grid,mg,JK_JACK,J.jack.x,streetRow-JK_JACK.length,(ch,i)=>i<=2?'#f4f4f4':ch==='|'&&i===3?'#8a8a9a':'#6a6a7a');
  // the monsters out of the presents: snakes and toothy ducks, heading for the buildings
  for(const m of J.monsters) jkPlace(grid,mg,[m.kind==='snake'?(m.dir>0?"~~~~S":"S~~~~"):(m.dir>0?"<(VV":"VV)>")],m.x,streetRow-1,m.kind==='snake'?'#50c050':'#ffd040');
  // the coffin sleigh: a ghost dog with a glowing nose out front, then skeleton reindeer, then the coffin
  if(J.sleigh){ const S=J.sleigh, d=S.dir;
    jkPlace(grid,mg,[d>0?"[====]=Y=Y=Y=~@>":"<@~=Y=Y=Y=[====]"],S.x,Math.round(S.y),(ch)=>ch==='@'?'#ff3030':ch==='~'||ch==='>'||ch==='<'?'#e8f0ff':ch==='Y'?'#f4f4f4':'#8a5a30');
    if(S.jack) jkPlace(grid,mg,["o"],S.x+(d>0?2:12),Math.round(S.y)-1,'#f4f4f4'); }
  for(const p of J.presents){ const r=Math.round(p.y), c=Math.round(p.x); if(r>=0&&r<ROWS&&c>=0&&c<COLS){ setCh(grid,r,c,"#"); setMode(mg,r,c,jkRand(['#ff8020','#202020','#a050e0'])); } }
  // the army's searchlights
  for(const L of J.lights){ for(let k=0;k<streetRow;k++){ const r=streetRow-1-k, c=Math.round(L.x+Math.tan(L.a)*k*1.7); if(c<0||c>=COLS) break; if(grid[r][c]===" "){ setCh(grid,r,c,":"); setMode(mg,r,c,'#fff4c0'); } } }
  if(J.santa) jkPlace(grid,mg,["  o   ","\\[##]/"],J.santa.x,Math.round(J.santa.y),(ch,i)=>i===0?'#f0c8a0':ch==='#'?'#e02020':'#ffd040');
  for(const p of J.parts){ const r=Math.round(p.y), c=Math.round(p.x); if(r>=0&&r<ROWS&&c>=0&&c<COLS){ setCh(grid,r,c,p.ch); setMode(mg,r,c,p.col); } }
  for(const t of J.texts){ const r=Math.round(t.y); if(r<0||r>=ROWS) continue; const l=Math.max(0,Math.min(COLS-t.s.length,Math.round(t.x-t.s.length/2))); for(let j=0;j<t.s.length;j++){ setCh(grid,r,l+j,t.s[j]); setMode(mg,r,l+j,t.col); } }
  if(beat && beat.say && f>0.45 && f<0.97 && J.jack) jkBubble(grid,mg,J.jack.x+2,streetRow-JK_JACK.length,beat.say);
  scene.innerHTML=paint(grid,mg,'city');
}

function jkStep(){
  const J=JK;
  for(const p of J.parts){ p.x+=p.vx; p.y+=p.vy; p.vy+=p.g; p.life--; }
  J.parts=J.parts.filter(p=>p.life>0 && p.x>=-2 && p.x<COLS+2 && p.y>=-3 && p.y<ROWS);
  for(const t of J.texts){ t.life--; if(t.rise && t.life%3===0) t.y--; }
  J.texts=J.texts.filter(t=>t.life>0);
  for(const b of J.bats){ b.x+=b.vx; b.y+=Math.sin(jkT*0.3+b.x)*0.3; if(b.x<0||b.x>COLS-1) b.vx=-b.vx; }
  for(const s of J.snow){ s.y+=s.v; s.x+=Math.sin((s.y+s.x)*0.3)*0.12; if(s.y>=streetRow){ s.y=0; s.x=Math.random()*COLS; } }
  // presents fall; when one lands, out comes something with teeth
  for(const p of J.presents){ p.vy+=0.06; p.y+=p.vy; if(p.y>=streetRow-1){ p.done=true; J.monsters.push({x:p.x, kind:Math.random()<0.55?'snake':'duck', dir:Math.random()<0.5?-1:1, chew:0});
    jkText(jkRand(["*hiss*","*QUACK* (with teeth)","*rip*"]),p.x,streetRow-4,'#50ff50',12); } }
  J.presents=J.presents.filter(p=>!p.done);
}
// the monsters wander along the street; one that reaches a standing building chews on it, and (up to
// about 45% of the city in all) eats it
function jkMonsters(eat){
  const J=JK;
  for(const m of J.monsters){
    if(m.hunt) continue;                                  // (busy with the tree)
    const b=J.buildings.find(q=>!q.down && m.x>=q.l-1 && m.x<=q.r+1);
    if(eat && b && jkDownShare()<0.45){ if(++m.chew>18){ jkCollapse(b); m.chew=0; } else if(m.chew%6===0) jkText("*nom*",m.x+2,streetRow-3,'#50ff50',6); }
    else { m.x+=m.dir*0.5; if(m.x<1||m.x>COLS-6) m.dir=-m.dir; }
  }
}

function __m109_loop(){
  if(phase==='jk_run'){
    if(!jkStarted) jkInit();
    const beat=JK_BEATS[jkIdx], dur=jkDur(beat), f=jkT/Math.max(1,dur-1), key=beat.key, J=JK;

    if(key==='door'){ if(jkT===Math.round(dur*0.5)){ J.doorOpen=true; jkText("*CREEEAK*",J.tree+4,streetRow-JK_TREE.length-2,'#ff8020',20); } }
    if(key==='arrive'){
      // he steps out first, then everyone else, all marching off to the right
      if(jkT===0) J.jack={x:J.tree+2};
      J.jack.x=Math.min(J.tree+14, J.jack.x+0.25);
      if(jkT%Math.max(4,Math.floor(dur/JK_FOLK.length/1.4))===0 && J.folk.length<JK_FOLK.length) J.folk.push({k:J.folk.length, x:J.tree+3});
      J.folk.forEach((p,i)=>{ const tx=J.tree+20+i*5; p.x=Math.min(tx,p.x+0.4); });
      if(jkT%16===8) jkText(jkRand(["*shuffle*","*cackle*","*howl*","*clank*"]),J.tree+12,streetRow-6,'#ff8020',10);
    }
    if(key==='decorate'){
      J.spook=f*COLS;
      if(jkT===0) for(let i=0;i<Math.max(6,Math.round(COLS/12));i++) J.bats.push({x:Math.random()*COLS, y:2+Math.random()*(streetRow*0.4), vx:(Math.random()<0.5?-1:1)*(0.4+Math.random()*0.6)});
      if(jkT%10===0) jkText(jkRand(["*cobwebs*","IS THIS RIGHT?","*hang the bats*","FESTIVE!"]),Math.random()*COLS,streetRow-6,'#ff8020',12);
    }
    if(key==='sleigh'){
      // up off the street, round the sky
      if(jkT===0){ J.jack=null; J.sleigh={x:J.tree, y:streetRow-2, dir:1, jack:true}; jkText("*whoosh*",J.tree+8,streetRow-6,'#e8f0ff',16); }
      const S=J.sleigh; S.y=Math.max(2,S.y-0.25); S.x+=S.dir*1.1; if(S.x>COLS-17){ S.dir=-1; } if(S.x<1){ S.dir=1; }
      if(jkT%3===0) jkPart({x:S.x+(S.dir>0?15:0),y:S.y,vx:0,vy:0.1,ch:"*",col:'#ff3030',life:6});
    }
    if(key==='presents'||key==='eaten'){
      const S=J.sleigh; S.x+=S.dir*1.0; if(S.x>COLS-17) S.dir=-1; if(S.x<1) S.dir=1; S.y=2+Math.sin(jkT*0.08)*1.5;
      if(key==='presents' && jkT%9===0) J.presents.push({x:S.x+8, y:S.y+1, vy:0});
      // the first snake out goes straight for the Christmas tree (ignoring everything else on the way)
      if(!J.treeGone && J.monsters.length){ const m=J.monsters[0]; m.kind='snake'; m.hunt=true; m.dir=Math.sign(J.tree+4-m.x)||1; m.x+=m.dir*0.9;
        if(Math.abs(m.x-(J.tree+4))<2){ J.treeGone=true; m.hunt=false; jkText("*GULP* (the tree)",J.tree+4,streetRow-8,'#50ff50',22); jkShake=3; } }
      jkMonsters(key==='eaten');
      if(key==='eaten' && jkT%12===0) jkText(jkRand(["AAAA!","RUN!","IT ATE THE BANK"]),Math.random()*COLS,streetRow-5,'#ffffff',10);
    }
    if(key==='army'){
      jkMonsters(false);
      if(jkT===0) J.lights=[0,1,2].map(k=>({x:Math.round(COLS*(0.25+k*0.25)), a:0, s:0.03+k*0.01}));
      for(const L of J.lights){ L.a=Math.sin(jkT*L.s*1.5+L.x)*0.6; }
      const S=J.sleigh; S.x+=S.dir*0.9; if(S.x>COLS-17) S.dir=-1; if(S.x<1) S.dir=1;
    }
    if(key==='shot'){
      // flak, a hit, and the sleigh spirals down onto one of the buildings still standing
      const S=J.sleigh;
      if(S && !S.down){ if(jkT%3===0) jkPart({x:S.x+Math.random()*16,y:S.y+(Math.random()-0.5)*3,vx:0,vy:0,ch:"*",col:'#ffd040',life:4});
        if(f>0.3){ S.down=true; S.target=J.buildings.filter(b=>!b.down).sort((a,b)=>Math.abs((a.l+a.r)/2-S.x)-Math.abs((b.l+b.r)/2-S.x))[0]||null; jkText("*BLAM*",S.x+8,S.y-1,'#ffffff',16); } }
      else if(S){ const tx=S.target?(S.target.l+S.target.r)/2-8:S.x; S.x+=(tx-S.x)*0.08; S.y+=0.5;
        if(jkT%2===0) jkPart({x:S.x+8,y:S.y,vx:(Math.random()-0.5)*0.4,vy:-0.3,ch:"~",col:'#8a8f99',life:12});
        if(S.y>=streetRow-3){ if(S.target) jkCollapse(S.target,"*KA-BOOM*"); jkShake=8; J.jack={x:Math.max(1,Math.min(COLS-6,Math.round(S.x+6)))}; J.sleigh=null;
          for(let k=0;k<30;k++) jkPart({x:S.x+8,y:streetRow-2,vx:(Math.random()-0.5)*2.6,vy:-Math.random()*1.4,g:0.09,ch:jkRand(['#','*','Y','=']),col:jkRand(['#ff8020','#ffd040','#f4f4f4','#8a5a30']),life:18}); } }
      J.lights.forEach(L=>{ L.a=Math.sin(jkT*L.s*1.5+L.x)*0.6; });
    }
    if(key==='sorry'){ J.lights=[]; if(!J.jack) J.jack={x:Math.round(COLS/2)}; if(jkT===Math.round(dur*0.25)) jkText("*dusts off*",J.jack.x+2,streetRow-8,'#f4f4f4',16); }
    if(key==='snow'){
      // the real Santa flies over, the monsters go quiet, and it snows; the decorations fade
      if(jkT===0){ J.santa={x:-8,y:3}; J.monsters=[]; }
      if(J.santa){ J.santa.x+=1.2; if(J.santa.x>COLS+2) J.santa=null; }
      if(jkT%2===0) J.snow.push({x:Math.random()*COLS,y:0,v:0.15+Math.random()*0.2});
      if(J.snow.length>COLS) J.snow.splice(0,J.snow.length-COLS);
      J.spook=Math.max(0,COLS*(1-f*1.5)); J.bats=f>0.5?[]:J.bats;
      if(jkT%12===0 && J.folk.length) jkText(jkRand(["*ooooh*","WHAT IS IT?","IT'S COLD!","AGAIN!"]),J.folk[(Math.random()*J.folk.length)|0].x+1,streetRow-5,'#ff8020',12);
    }

    if(jkShake>0.3){ stage.style.transform="translate("+((Math.random()-0.5)*2*jkShake).toFixed(1)+"px,"+((Math.random()-0.5)*2*jkShake).toFixed(1)+"px)"; jkShake*=0.86; }
    else { stage.style.transform=""; jkShake=0; }
    jkStep();
    jkRender(beat,f);
    sub.textContent=beat.cap; sub.style.color="#ff8020"; sub.style.textShadow="0 0 8px #a050e0";
    jkT++;
    if(jkT>=dur){ jkT=0; jkIdx++; if(jkIdx>=JK_BEATS.length){ phase='jk_hold'; } }
    timer=setTimeout(loop,80);
  }else if(phase==='jk_hold'){
    stage.style.transform="";
    if(jkT%3===0) JK.snow.push({x:Math.random()*COLS,y:0,v:0.15+Math.random()*0.2});
    if(JK.snow.length>COLS) JK.snow.splice(0,JK.snow.length-COLS);
    jkStep(); jkT++;
    jkRender(null,0);
    cmd.textContent="$ _"; cmd.style.color="#0f0"; cmd.style.textShadow="0 0 14px #0f0";
    sub.textContent=JK_HOLD; sub.style.color="#ff8020"; sub.style.textShadow="0 0 8px #a050e0";
    sub.className="";
    timer=setTimeout(loop,140);
  }
}

function __m109_start(){
  attackMode='jk_run';
  cmd.style.color="#ff8020"; cmd.style.textShadow="0 0 20px #a050e0";
  jkStarted=false; phase='jk_run';
}

function __m109_reset(){
  jkStarted=false; jkT=0; jkIdx=0; JK=null; jkShake=0;
  stage.style.transform="";
}

registerMethod(109, { start: __m109_start, resetFn: __m109_reset, loopFn: __m109_loop, phaseNames: ['jk_run','jk_hold'] });
