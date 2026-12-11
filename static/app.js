(function(){
const cockpitState={authEnabled:false,loggedIn:true,canRestartServices:true,csrfToken:''}
function t(i,v){const e=document.getElementById(i);if(e)e.textContent=v}
function w(i,p){const e=document.getElementById(i);if(e)e.style.width=p+'%'}
function s(x){return String(x??'').replace(/&/g,'&amp;').replace(/</g,'&lt;').replace(/>/g,'&gt;')}
function a(x){return s(x).replace(/"/g,'&quot;').replace(/'/g,'&#39;')}
function modeClass(mode){
  const m=String(mode||'').toUpperCase()
  if(m.includes('TGIF')) return 'mode-tgif'
  if(m.includes('IPSC3')) return 'mode-ipsc3'
  if(m.includes('M17')) return 'mode-m17'
  if(m.includes('YSF')) return 'mode-ysf'
  if(m.includes('D-STAR') || m.includes('DSTAR')) return 'mode-dstar'
  if(m.includes('P25')) return 'mode-p25'
  if(m.includes('NXDN')) return 'mode-nxdn'
  if(m.includes('BM') || m.includes('BRAND')) return 'mode-bm'
  return 'mode-other'
}
function modeCell(r){
  const mode=String(r.mode||'--')
  const voice=mode==='YSF'&&['DN','VD1','VW'].includes(r.ysf_voice_mode)?' '+r.ysf_voice_mode:''
  return `<span class="mode-badge ${modeClass(mode)}">${s(mode+voice)}</span>`
}
function callsignCell(r){
  const raw=String(r.callsign??'--')
  const display=String(r.callsign_display||raw||'--')
  const isNxdn=String(r.mode||'').toUpperCase()==='NXDN' && Boolean(r.nxdn_id)
  const id=String(isNxdn?r.nxdn_id:(r.dmr_id||(/^\d+$/.test(raw)?raw:'')))
  const title=id?`${isNxdn?'NXDN':'DMR'} ID ${id}`:display
  const sub=(id && display!==id)?`<span class="dmr-id">${s(id)}</span>`:''
  if(r.qrz_url){return `<a class="qrz-link" href="${a(r.qrz_url)}" target="_blank" rel="noopener noreferrer" title="${a(title)}">${s(display)}<span class="qrz-open">↗</span></a>${sub}`}
  return `<span class="station-plain">${s(display)}</span>`
}
function targetCell(r){
  const dg=r.mode==='YSF'&&Number.isInteger(r.ysf_dgid)&&r.ysf_dgid>=0&&r.ysf_dgid<=127?' · DG-ID '+r.ysf_dgid:''
  return `<span class="target-text ${modeClass(r.mode)}">${s(r.target||'--')}${s(dg)}</span>`
}
function qualityCell(r){
  const loss=String(r.loss??'').trim()
  const ber=String(r.ber??'').trim()
  const hasLoss=loss && loss!=='--' && loss!=='-'
  const hasBer=ber && ber!=='--' && ber!=='-'
  if(hasLoss || hasBer){
    const bits=[]
    if(hasLoss) bits.push(`Loss ${s(loss)}`)
    if(hasBer) bits.push(`BER ${s(ber)}`)
    return `<span class="quality-good">${bits.join(' / ')}</span>`
  }
  return '<span class="quality-muted">Available when logged</span>'
}
function durationCell(r){
  const dur=String(r.dur??'--').trim()
  const hasDur=dur && dur!=='--' && dur!=='-'
  if(hasDur) return `<span class="duration-value">${s(dur)}</span>`
  const mode=String(r.mode||'').toUpperCase()
  const src=String(r.src||'').toUpperCase()
  if(mode.includes('TGIF') && src==='NET'){
    return '<span class="duration-event" title="TGIF receive event logged; backend did not expose RX duration">RX</span>'
  }
  return '<span class="duration-muted">--</span>'
}
function table(id,rows){const b=document.querySelector('#'+id+' tbody');if(!b)return;b.innerHTML=!Array.isArray(rows)||!rows.length?'<tr><td colspan="7">No activity available</td></tr>':rows.map(r=>`<tr class="activity-row ${modeClass(r.mode)}"><td>${s(r.time||'--')}</td><td>${modeCell(r)}</td><td>${callsignCell(r)}</td><td>${targetCell(r)}</td><td>${s(r.src||'--')}</td><td class="duration-cell">${durationCell(r)}</td><td>${qualityCell(r)}</td></tr>`).join('')}
function recent(lines){const box=document.getElementById('recent-log');if(!box)return;box.innerHTML=!Array.isArray(lines)||!lines.length?'<div>No recent events</div>':lines.map(line=>{const c=/warning|timeout|failed|not found/i.test(line)?'warn':(/login success|Begin TX|mode ->/i.test(line)?'active':'');return `<div class="${c}">${s(line)}</div>`}).join('')}

function updateAuthHeader(auth){
  const box=document.getElementById('cockpit-auth-status')
  if(!box)return
  const enabled=!!(auth&&auth.enabled)
  const loggedIn=!!(auth&&auth.logged_in)
  if(!enabled){
    box.dataset.authState='normal'
    box.innerHTML='<span class="cockpit-auth-pill cockpit-auth-pill-normal">No Login</span><span class="cockpit-auth-link cockpit-auth-link-muted">Normal</span>'
    return
  }
  if(loggedIn){
    box.dataset.authState='signed-in'
    box.innerHTML='<span class="cockpit-auth-pill cockpit-auth-pill-signed-in">Signed In</span><a class="cockpit-auth-link" href="logout.php">Logout</a>'
    return
  }
  box.dataset.authState='view-only'
  box.innerHTML='<span class="cockpit-auth-pill cockpit-auth-pill-view-only">View Only</span><a class="cockpit-auth-link" href="login.php">Login</a>'
}
function updateServiceButtonState(d){
  const auth=d&&d.auth?d.auth:{}
  cockpitState.authEnabled=!!auth.enabled
  cockpitState.loggedIn=!cockpitState.authEnabled||!!auth.logged_in
  cockpitState.canRestartServices=d&&Object.prototype.hasOwnProperty.call(d,'can_restart_services')?!!d.can_restart_services:true
  cockpitState.csrfToken=String(auth.csrf_token||'')
  updateAuthHeader(auth)
  document.querySelectorAll('[data-service-action]').forEach(btn=>{
    const disabled=!cockpitState.canRestartServices
    btn.disabled=disabled
    btn.classList.toggle('view-only-disabled',disabled)
    btn.title=disabled?'Login required to restart DVSwitch services':''
  })
  const status=document.getElementById('action-status')
  if(status&&!status.dataset.locked&&cockpitState.authEnabled&&!cockpitState.canRestartServices){
    status.className='action-status'
    status.textContent='View Only - Login required for service restarts.'
  }
}
function stateLabel(provider, wanted, connectionState){return provider===wanted && connectionState==='Connected' ? 'Active' : 'Idle'}
function apply(d){
 t('hero-title',`${d.call||'--'} / RPT ${d.rpt||'--'} / GW ${d.gw||'--'}`)
 t('hero-network',d.network||'--')
 t('hero-target',d.target_display||'--')
 t('hero-last-heard',d.last_heard||'--')
 t('hero-path',d.path_label||'--')
 t('node-rpt',d.rpt||'--')
 t('node-call',d.call||'--')
 t('node-status-text',d.connection_state||'--')
 t('node-provider',d.provider||'--')
 t('node-tscc',`TS ${d.ts||'--'} / CC ${d.cc||'--'}`)
 t('left-gw',d.gw||'--')
 t('left-target',d.target_display||'--')
 t('left-last-tune',d.last_tune||'--')
 t('left-mute',d.mute||'--')
 t('left-source',d.source_file||'--')
 t('left-status-label',d.left_status_label||'Last Tune')
 t('summary-line-1',`${d.network||'Unknown'} ${d.connection_state||'Unknown'}`)
 t('summary-line-2',d.target_note||'(runtime detection active)')
 t('mode-bm',stateLabel(d.provider,'BrandMeister',d.connection_state))
 t('mode-tgif',((d.provider==='TGIFD')&&d.connection_state==='Connected')?'Active':'Idle')
 t('mode-m17',stateLabel(d.provider,'M17',d.connection_state))
 t('mode-ipsc3',stateLabel(d.provider,'IPSC3',d.connection_state))
 t('mode-ysf',stateLabel(d.provider,'YSF',d.connection_state))
 t('mode-dstar',stateLabel(d.provider,'D-Star',d.connection_state))
 t('mode-p25',stateLabel(d.provider,'P25',d.connection_state))
 t('mode-nxdn',stateLabel(d.provider,'NXDN',d.connection_state))
 const direct=d.audio_path_kind!=='legacy'
 const legacyControls=d.legacy_available===true && !direct
 for(const id of ['legacy-controls','action-status']){const e=document.getElementById(id);if(e){e.hidden=!legacyControls;e.style.display=legacyControls?'':'none'}}
 const audioSetting=direct?(d.agc_enabled===true?'On':d.agc_enabled===false?'Off':'--'):(d.mute||'--')
 t('left-audio-setting-label',direct?'AGC':'Mute')
 t('footer-audio-setting-label',direct?'AGC':'Mute')
 t('left-mute',audioSetting)
 t('footer-audio-label',direct?'Audio':'AB Version')
 t('footer-ab-version',direct?(d.audio_backend||'--'):(d.ab_version||'--'))
 t('footer-mute',audioSetting)
 t('footer-last-tune',d.last_heard||d.last_tune||'--')
 t('footer-usrp-rx',d.usrp_rx_port||'--')
 t('footer-usrp-tx',d.usrp_tx_port||'--')
 t('logs-path',d.log_source||'--')
 const gain=v=>v===null||v===undefined||v===''||!Number.isFinite(Number(v))?null:Number(v)
 const rx=gain(d.usrp_rx_gain), tx=gain(d.usrp_tx_gain)
 const width=(v,max)=>v===null?0:Math.max(direct?0:10,Math.min(100,Math.round(v/max*100)))
 w('meter-rx-gain',width(rx,direct?8:4))
 w('meter-tx-gain',width(tx,direct?2:1))
 w('meter-usrp',d.usrp_rx_port&&d.usrp_tx_port?100:0)
 w('meter-dv3000',d.vocoder_status&&d.vocoder_status!=='--'?100:0)
 w('node-mini-meter',d.connection_state==='Connected'?100:0)
 t('meter-rx-text',`RX Gain ${rx??'--'}`)
 t('meter-tx-text',`TX Gain ${tx??'--'}`)
 t('meter-usrp-text',`USRP ${d.usrp_rx_port||'--'} / ${d.usrp_tx_port||'--'}`)
 t('meter-dv3000-text',`${d.vocoder_label||'Vocoder'} ${d.vocoder_status||'--'}`)
 table('gateway-table',d.gateway_activity||[])
 table('local-table',d.local_activity||[])
 recent(d.recent_events||[])
 updateServiceButtonState(d)
 const status=document.getElementById('action-status')
 if(status && d.service_control_verified && !status.dataset.locked){
   status.className='action-status ok'
   status.textContent='Service control verified'
 }
}
let runtimeRefreshInFlight = false;
async function refresh(){
  if(runtimeRefreshInFlight) return;
  runtimeRefreshInFlight = true;
  try{const r=await fetch('api/runtime_status.php?_='+Date.now(),{cache:'no-store'});if(!r.ok)throw new Error('runtime status unavailable');apply(await r.json())}
  catch(e){t('hero-title','Runtime status load failed');t('summary-line-1','Could not read live runtime sources');t('summary-line-2','(check api/runtime_status.php)')}
  finally{runtimeRefreshInFlight=false;}
}
async function serviceAction(btn){
  const action=btn.getAttribute('data-service-action')
  const service=btn.getAttribute('data-service-name')
  const status=document.getElementById('action-status')
  if(!cockpitState.canRestartServices){
    if(status){
      status.className='action-status err'
      status.textContent='LOGIN REQUIRED - SIGN IN TO CONTROL ALLTUNE2 COCKPIT'
    }
    return
  }
  try{
    btn.disabled=true
    if(status){
      status.dataset.locked='1'
      status.className='action-status'
      status.textContent=`Working: ${action} ${service}...`
    }
    const body=new URLSearchParams()
    body.set('action',action)
    body.set('service',service)
    const headers={'Content-Type':'application/x-www-form-urlencoded','X-DVSwitch-Cockpit':'service-action'}
    if(cockpitState.csrfToken)headers['X-DVSwitch-Cockpit-CSRF']=cockpitState.csrfToken
    const r=await fetch('api/service_action.php',{method:'POST',headers:headers,body:body.toString()})
    const d=await r.json()
    if(!r.ok||!d.ok)throw new Error(d.error||'Service action failed')
    if(status){
      status.className='action-status ok'
      status.textContent=d.message||'Action completed.'
    }
    setTimeout(async ()=>{
      await refresh()
      if(status) status.dataset.locked=''
    },1200)
  }catch(e){
    if(status){
      status.className='action-status err'
      status.textContent=e.message||'Action failed.'
      status.dataset.locked=''
    }
  }finally{
    btn.disabled=false
  }
}

function versionParts(v){
  return String(v||'0.0.0').trim().split('.').map(x=>parseInt(x.replace(/[^0-9].*$/,''),10)||0)
}
function isRemoteVersionNewer(local,remote){
  const l=versionParts(local), r=versionParts(remote)
  const n=Math.max(l.length,r.length,3)
  for(let i=0;i<n;i++){
    const a=l[i]||0, b=r[i]||0
    if(b>a)return true
    if(b<a)return false
  }
  return false
}
async function checkForUpdate(){
  const bolt=document.getElementById('update-bolt')
  if(!bolt)return
  const local=(bolt.getAttribute('data-current-version')||'').trim()
  if(!local)return
  const controller=window.AbortController?new AbortController():null
  const timer=controller?setTimeout(()=>controller.abort(),3500):null
  try{
    const url='https://raw.githubusercontent.com/TerryClaiborne/dvswitch-cockpit/main/VERSION?_='+Date.now()
    const r=await fetch(url,{cache:'no-store',signal:controller?controller.signal:undefined})
    if(!r.ok)throw new Error('version check unavailable')
    const remote=(await r.text()).trim()
    if(isRemoteVersionNewer(local,remote)){
      bolt.classList.add('update-available')
      bolt.title=`Update available: ${local} → ${remote}`
      bolt.setAttribute('aria-label',`AllTune2 Cockpit update available: ${local} to ${remote}`)
    }else{
      bolt.classList.remove('update-available')
      bolt.title='AllTune2 Cockpit is up to date'
    }
  }catch(e){
    bolt.classList.remove('update-available')
    bolt.title=''
  }finally{
    if(timer)clearTimeout(timer)
  }
}

document.addEventListener('DOMContentLoaded',function(){
  refresh()
  checkForUpdate()
  setInterval(refresh,5000)
  document.querySelectorAll('[data-service-action]').forEach(b=>b.addEventListener('click',()=>serviceAction(b)))
})
})();


(function(){
  const ribbonInFlight = new WeakSet();
  function refreshRibbon(root){
    if (ribbonInFlight.has(root)) return;
    const endpoint = root.getAttribute('data-endpoint');
    if (!endpoint) return;
    ribbonInFlight.add(root);

    fetch(endpoint, {cache: 'no-store'})
      .then(function(res){
        if (!res.ok) throw new Error('Ribbon status unavailable');
        return res.json();
      })
      .then(function(data){
        Object.keys(data || {}).forEach(function(key){
          const node = root.querySelector('[data-k="' + key + '"]');
          if (node) node.textContent = data[key];
        });
      })
      .catch(function(){})
      .finally(function(){ ribbonInFlight.delete(root); });
  }

  function initSystemRibbon(){
    document.querySelectorAll('.dvc-ribbon[data-endpoint]').forEach(function(root){
      if (root.dataset.ribbonInit === '1') return;
      root.dataset.ribbonInit = '1';
      refreshRibbon(root);
      setInterval(function(){ refreshRibbon(root); }, 5000);
    });
  }

  if (document.readyState === 'loading') {
    document.addEventListener('DOMContentLoaded', initSystemRibbon);
  } else {
    initSystemRibbon();
  }
})();

