/*
 * 웹플레이어(renew/player) 사연&신청곡 목록
 * - 와플 플레이어와 같은 /wowcast/player_requests.php(JSON)를 읽어 같은 모양으로 그린다:
 *   윗줄 이름·날짜, 아랫줄 글 / 맨 위 공지 / 와우씨씨엠 답글 / 공감(홈페이지 react.js) / 이전 글 더 보기
 * - 5초마다 확인하고 바뀐 때만 다시 그린다. 보던 위치·입력 중인 글·더 불러온 이전 글은 그대로.
 * - 글과 답글은 글자로만 넣는다(textContent). 태그가 실행되지 않는다.
 * - player_requests.php 를 못 읽으면 예전 목록(play01_wowmini.php?mini_request_feed=1)을 쓴다.
 * - 등록은 예전과 같다(play01_wowmini.php). 다시 불러오기 단추는 절대 자동으로 글을 보내지 않는다.
 */
(()=>{
 'use strict';
 const form=document.getElementById('requestForm'),name=document.getElementById('wr_name'),content=document.getElementById('wr_content');
 const button=document.getElementById('submit'),message=document.getElementById('msg'),list=document.getElementById('request_list');
 const note=document.getElementById('requestFeedStatus'),retry=document.getElementById('requestFeedRetry');
 const box=document.getElementById('panel-request')||list.parentNode; // 목록이 굴러가는 칸
 let sending=false,busy=false,freshAfterCurrent=false,loaded=false;
 const endpoint='/wow_winme/play01_wowmini.php';
 const API='/wowcast/player_requests.php?limit=7';

 // 모양: 와플 플레이어 v2.4.0과 같은 색. 공감 모양은 홈페이지 react.css
 const css=document.createElement('style');
 css.textContent=`
#request_list .wq-item{padding:11px 2px;border-bottom:1px solid var(--line,#ece9e7);font-size:13px;line-height:1.5}
#request_list .wq-head{display:flex;align-items:center;justify-content:space-between;gap:8px;margin-bottom:3px}
#request_list .wq-name{min-width:0;font-weight:700;color:#242326;overflow:hidden;text-overflow:ellipsis;white-space:nowrap}
#request_list .wq-date{flex-shrink:0;font-size:11px;color:#77727A;font-variant-numeric:tabular-nums}
#request_list .wq-content{color:#333;white-space:pre-line;word-break:break-word}
#request_list .wq-notice{margin:8px 0;padding:11px 12px;border-bottom:0;border-radius:10px;background:#F8F2EE}
#request_list .wq-badge{display:inline-flex;align-items:center;height:20px;padding:0 7px;border-radius:5px;background:#EF5A24;color:#fff;font-size:11px;font-weight:700}
#request_list .wq-reply{margin:8px 0 0 12px;padding:9px 11px;border-radius:10px;background:#FFF5F0}
#request_list .wq-reply-name{font-weight:700;color:#C9410F}
#request_list .wq-more{display:block;width:100%;height:36px;margin:12px 0 4px;border:1px solid #e4e1de;border-radius:18px;background:#fff;color:#5e5a60;font:inherit;font-size:12px;font-weight:600;cursor:pointer}
#request_list .wq-more:hover{border-color:#EF5A24;color:#EF5A24}
#request_list .wq-more:disabled{color:#aaa6ab;cursor:default}
#request_list .wq-end{padding:14px 0 6px;text-align:center;font-size:11px;color:#aaa6ab}`;
 document.head.appendChild(css);
 const rcss=document.createElement('link');rcss.rel='stylesheet';rcss.href='/renew/css/react.css';document.head.appendChild(rcss);
 const rjs=document.createElement('script');rjs.src='/renew/js/react.js';rjs.onload=()=>window.waplReactScan&&window.waplReactScan();document.body.appendChild(rjs);

 function say(text){message.textContent=text;message.classList.toggle('show',!!text);}
 function finishPost(){sending=false;button.disabled=false;button.textContent='등록';}

 // ── 새 목록 그리기 ──
 let latest=null,older=[],more=true,loadingOlder=false,sig='',mode='';
 const el=(tag,cls,text)=>{const x=document.createElement(tag);if(cls)x.className=cls;if(text)x.textContent=text;return x;};
 const when=p=>[p.day,p.clock].filter(Boolean).join(' ');
 function parse(text){const d=JSON.parse(text);if(!d||!d.ok||!Array.isArray(d.items))throw new Error('bad');return d;}
 // 공지는 맨 위, 나머지는 글 번호로 중복 없이 새 글부터 (최신 목록이 앞서 새 답글이 반영된다)
 function merged(){
  if(!latest)return{notices:[],posts:[]};
  const notices=(latest.notices||[]).slice(0,2),seen=new Set(notices.map(p=>p.id)),posts=[];
  for(const p of latest.items.concat(older)){if(!p.id||seen.has(p.id))continue;seen.add(p.id);posts.push(p);}
  posts.sort((a,b)=>b.id-a.id);
  return{notices,posts};
 }
 function react(parent,id){const r=el('div','wr-react');r.setAttribute('data-wr-react',String(id));parent.appendChild(r);}
 function item(p,notice){
  const it=el('div','wq-item'+(notice?' wq-notice':''));it.setAttribute('data-key',String(p.id));
  const head=el('div','wq-head');
  head.appendChild(notice?el('span','wq-badge','공지'):el('span','wq-name',p.name||''));
  head.appendChild(el('span','wq-date',when(p)));
  it.appendChild(head);it.appendChild(el('div','wq-content',p.content||''));react(it,p.id);
  for(const r of p.replies||[]){
   const rb=el('div','wq-reply'),rh=el('div','wq-head');
   rh.appendChild(el('span','wq-reply-name','와우씨씨엠'));rh.appendChild(el('span','wq-date',when(r)));
   rb.appendChild(rh);rb.appendChild(el('div','wq-content',r.content||''));if(r.id)react(rb,r.id);
   it.appendChild(rb);
  }
  return it;
 }
 function draw(){
  if(!latest)return;
  const m=merged();
  // 내려 읽던 중이면 보던 글이 그 자리에 있도록
  let anchor=null;
  if(box.scrollTop>0){
   const top=box.getBoundingClientRect().top;
   for(const o of list.querySelectorAll('.wq-item[data-key]')){const r=o.getBoundingClientRect();if(r.bottom>top){anchor={key:o.getAttribute('data-key'),off:r.top-top};break;}}
  }
  const frag=document.createDocumentFragment();
  for(const p of m.notices)frag.appendChild(item(p,true));
  for(const p of m.posts)frag.appendChild(item(p,false));
  if(!m.notices.length&&!m.posts.length)frag.appendChild(el('div','wq-end','등록된 사연이 없습니다.'));
  if(m.posts.length){
   if(more){const b=el('button','wq-more',loadingOlder?'불러오는 중…':'이전 글 더 보기');b.type='button';b.disabled=loadingOlder;b.onclick=loadOlder;frag.appendChild(b);}
   else frag.appendChild(el('div','wq-end','마지막 글입니다.'));
  }
  list.replaceChildren(frag);list.setAttribute('data-signature','json');
  if(anchor){const now=list.querySelector(`.wq-item[data-key="${anchor.key}"]`);if(now)box.scrollTop+=now.getBoundingClientRect().top-box.getBoundingClientRect().top-anchor.off;}
  if(window.waplReactScan)window.waplReactScan(); // 새로 그린 글에도 공감 단추
 }
 function loadOlder(){
  if(loadingOlder)return;
  const m=merged();let before=0;for(const p of m.posts)if(!before||p.id<before)before=p.id;
  if(!before)return;
  loadingOlder=true;draw();
  const x=new XMLHttpRequest();x.open('GET',API+'&before='+before+'&_='+Date.now(),true);x.timeout=10000;
  const done=()=>{
   loadingOlder=false;
   try{
    const d=parse(x.responseText),got=d.items.filter(p=>p.id&&p.id<before);
    older=m.posts.concat(got); // 지금 보이는 글도 쌓아, 새 글에 밀려난 글이 빠지지 않게
    more=!!d.more&&got.length>0;
   }catch(_){say('이전 글을 불러오지 못했습니다. 잠시 후 다시 눌러 주세요.');}
   draw();
  };
  x.onload=done;x.onerror=done;x.ontimeout=done;
  try{x.send(null);}catch(_){done();}
 }

 // ── 예전 목록 (새 목록을 못 읽을 때) ──
 function refreshOld(after){
  const request=new XMLHttpRequest();let finished=false;
  const finish=()=>{
   if(finished)return;finished=true;
   let data=null;if(request.status>=200&&request.status<300)try{data=JSON.parse(request.responseText);}catch(_) {}
   if(data?.ok&&typeof data.html==='string'&&typeof data.signature==='string'){
    if(mode!=='old'||data.signature!==list.getAttribute('data-signature')){list.innerHTML=data.html;list.setAttribute('data-signature',data.signature);}
    mode='old';loaded=true;note.textContent='';retry.hidden=true;
   }else{
    if(!loaded)list.textContent='사연 목록을 불러오지 못했습니다.';
    note.textContent=loaded?'사연 목록 갱신이 늦어지고 있습니다.':'';retry.hidden=false;
   }
   after();
  };
  request.open('GET',endpoint+'?mini_request_feed=1&_='+Date.now(),true);request.timeout=10000;
  request.onload=finish;request.onerror=finish;request.ontimeout=finish;request.onabort=finish;
  try{request.send(null);}catch(_){finish();}
 }

 function refresh(force=false){
  if(busy){if(force)freshAfterCurrent=true;return;}
  busy=true;const request=new XMLHttpRequest();let finished=false;
  const after=()=>{list.setAttribute('aria-busy','false');busy=false;if(freshAfterCurrent){freshAfterCurrent=false;refresh();}};
  const finish=()=>{
   if(finished)return;finished=true;
   let d=null;if(request.status>=200&&request.status<300)try{d=parse(request.responseText);}catch(_){d=null;}
   if(!d){refreshOld(after);return;}
   if(mode!=='json'||request.responseText!==sig){sig=request.responseText;latest=d;mode='json';draw();} // 바뀐 때만
   loaded=true;note.textContent='';retry.hidden=true;
   after();
  };
  request.open('GET',API+'&_='+Date.now(),true);request.timeout=10000;
  request.onload=finish;request.onerror=finish;request.ontimeout=finish;request.onabort=finish;
  if(!loaded)list.setAttribute('aria-busy','true');
  try{request.send(null);}catch(_){finish();}
 }
 retry.onclick=()=>refresh(true);
 form.onsubmit=event=>{
  event.preventDefault();if(sending)return;
  const who=String(name.value||'').trim(),text=String(content.value||'').trim();
  if(!who||!text){say('이름과 사연 또는 신청곡을 입력해 주세요.');return;}
  sending=true;button.disabled=true;button.textContent='등록 중';say('');
  const request=new XMLHttpRequest();let finished=false;
  const finish=()=>{
   if(finished)return;finished=true;finishPost();let data=null;
   if(request.status>=200&&request.status<300)try{data=JSON.parse(request.responseText);}catch(_) {}
   if(!data?.ok){say(data?.message||'등록 결과를 확인하지 못했습니다. 목록을 확인한 뒤 다시 시도해주세요.');return;}
   // Preserve any text typed while this request was in flight.
   if(content.value.trim()===text)content.value='';say('등록했습니다.');refresh(true);
  };
  request.open('POST',endpoint,true);request.timeout=12000;request.setRequestHeader('Content-Type','application/x-www-form-urlencoded; charset=UTF-8');
  request.onload=finish;request.onerror=finish;request.ontimeout=finish;request.onabort=finish;
  try{request.send('mini_request_action=write&wr_name='+encodeURIComponent(who)+'&wr_content='+encodeURIComponent(text));}catch(_){finish();}
 };
 refresh();
 setInterval(()=>{if(!document.hidden)refresh();},5000);
 document.addEventListener('visibilitychange',()=>{if(!document.hidden)refresh();});
})();
