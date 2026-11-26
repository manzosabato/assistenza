console.log('%c🔒 LOCK JS CARICATO v9 - '+window.location.pathname, 'background:#0e7490;color:white;padding:4px 8px;border-radius:4px;font-weight:bold');

(function(){
    const LOCK_TTL = 300;
    const HEARTBEAT_INTERVAL = 30000;
    const API_URL = 'lock_intervento.php';

    function generaToken(){
        try{ if(window.crypto && crypto.randomUUID) return 'inst_'+crypto.randomUUID(); }catch(e){}
        return 'inst_'+Date.now()+'_'+Math.random().toString(36).substr(2,9);
    }
    let tabToken = generaToken();
    window.LOCK_TOKEN = tabToken;
    console.log('LOCK_TOKEN v9=', window.LOCK_TOKEN, 'pagina=', window.location.pathname);

    let currentLockedId=null;
    let heartbeatTimer=null;
    let lastToastMap = {}; // id -> timestamp per evitare toast ripetuti

    function getCsrf(){ let el=document.querySelector('input[name="csrf_token"]'); return el?el.value:''; }
    function getDbParam(){ try{ let usp=new URLSearchParams(window.location.search); return usp.get('db')||''; }catch(e){ return ''; } }
    function detectPagina(){ let path=window.location.pathname||''; if(path.includes('calendario')) return 'calendario'; if(path.includes('dashboard')) return 'dashboard'; return 'unknown'; }

    async function api(action, id, extra){
        extra=extra||{};
        let params=new URLSearchParams();
        params.append('lock_action', action);
        params.append('id_intervento', String(id));
        params.append('lock_token', window.LOCK_TOKEN);
        params.append('pagina', extra.pagina||detectPagina());
        params.append('ttl', String(LOCK_TTL));
        let db=getDbParam(); if(db) params.append('db', db);
        let csrf=getCsrf(); if(csrf) params.append('csrf_token', csrf);
        try{
            let url=API_URL+'?'+params.toString();
            let res=await fetch(url,{method:'GET',cache:'no-store',credentials:'same-origin'});
            let txt=await res.text();
            try{ return JSON.parse(txt); }catch(e){ console.error('Lock API parse', txt.substring(0,300)); return {ok:false,msg:'Risposta non valida'}; }
        }catch(e){ console.error('Lock API', e); return {ok:false,msg:e.message}; }
    }

    // --- TOAST UNA SOLA VOLTA ---
    function showLockedMessage(info, remaining){
        let idKey = String(currentLockedId||'')+'_'+(info?info.pagina:'');
        let now = Date.now();
        let last = lastToastMap[idKey]||0;
        // Se toast già mostrato negli ultimi 6 secondi per stesso ID, non ripetere
        if(now - last < 6000){
            console.log('Toast già mostrato di recente per', idKey, 'skip');
            return;
        }
        lastToastMap[idKey]=now;

        let pagina=(info&&info.pagina)?info.pagina:'altro utente';
        let msg='⛔ Intervento #'+(currentLockedId||'')+' BLOCCATO da '+pagina.toUpperCase();
        if(info && info.locked_at) msg+=' dal '+info.locked_at;
        if(remaining) msg+=' (scade tra '+remaining+'s)';
        if(typeof window.showToast==='function'){ window.showToast(msg,'error',6000); }else{ alert(msg); }
        console.warn('LOCK BLOCCATO:', msg, info);
    }

    async function acquireLock(id, paginaOverride){
        if(!id) return {ok:false,msg:'ID mancante'};
        // Se già ho lock su stesso ID con stesso token, refresh silenzioso
        if(currentLockedId===id){
            console.log('Lock già posseduto per #'+id+', refresh');
            return {ok:true, refresh:true};
        }
        console.log('Tentativo acquire lock #'+id+' token '+window.LOCK_TOKEN.substring(0,8)+' da '+detectPagina());
        let res=await api('acquire', id, {pagina: paginaOverride||detectPagina()});
        console.log('Risposta acquire #'+id, res);
        if(res.ok){
            currentLockedId=id;
            startHeartbeat();
            try{ document.querySelectorAll('input[name="lock_token"]').forEach(function(el){ el.value=window.LOCK_TOKEN; }); }catch(e){}
            return res;
        }else{
            if(res.locked){ showLockedMessage(res.info, res.remaining); }
            else{ 
                let key='fail_'+id;
                let now=Date.now();
                if(!lastToastMap[key] || now - lastToastMap[key] > 6000){
                    lastToastMap[key]=now;
                    if(typeof window.showToast==='function') window.showToast('Lock fallito: '+(res.msg||'errore'),'error',4000);
                }
            }
            return res;
        }
    }

    async function releaseLock(id){
        let targetId=id||currentLockedId;
        if(!targetId) return;
        console.log('Rilascio lock #'+targetId);
        try{
            let res=await api('release', targetId);
            console.log('Lock rilasciato #'+targetId, res);
            if(targetId===currentLockedId){ currentLockedId=null; stopHeartbeat(); }
            // Pulisci toast map per questo ID così se riapri puoi rivedere toast
            Object.keys(lastToastMap).forEach(k=>{ if(k.startsWith(String(targetId)+'_')) delete lastToastMap[k]; });
        }catch(e){}
    }

    // Release sincrono via beacon per chiusura rapida (menu, reload)
    function releaseLockBeacon(id){
        let targetId=id||currentLockedId;
        if(!targetId) return;
        try{
            let params=new URLSearchParams();
            params.append('lock_action','release');
            params.append('id_intervento', String(targetId));
            params.append('lock_token', window.LOCK_TOKEN);
            params.append('pagina', detectPagina());
            let db=getDbParam(); if(db) params.append('db', db);
            navigator.sendBeacon(API_URL+'?'+params.toString());
            console.log('Beacon release inviato per #'+targetId);
            if(targetId===currentLockedId){ currentLockedId=null; stopHeartbeat(); }
        }catch(e){}
    }

    async function heartbeat(){ if(!currentLockedId) return; await api('heartbeat', currentLockedId); }
    function startHeartbeat(){ stopHeartbeat(); heartbeatTimer=setInterval(heartbeat, HEARTBEAT_INTERVAL); }
    function stopHeartbeat(){ if(heartbeatTimer){ clearInterval(heartbeatTimer); heartbeatTimer=null; } }

    // --- HOOK CHIUSURA MODALE (ANNULLA + X + OVERLAY) ---
    function hookModaleClose(){
        // Wrappa funzioni esistenti senza modificarne logica
        try{
            if(typeof window.chiudiNuovoIntervento==='function' && !window.chiudiNuovoIntervento._lockHooked){
                let orig=window.chiudiNuovoIntervento;
                let wrapped=function(){
                    if(currentLockedId){
                        console.log('chiudiNuovoIntervento -> release lock');
                        releaseLockBeacon(currentLockedId);
                    }
                    return orig.apply(this, arguments);
                };
                wrapped._lockHooked=true;
                wrapped._original=orig;
                window.chiudiNuovoIntervento=wrapped;
                console.log('Hook chiudiNuovoIntervento attivo');
            }
        }catch(e){}

        try{
            if(typeof window.chiudiModale==='function' && !window.chiudiModale._lockHooked){
                let orig=window.chiudiModale;
                let wrapped=function(){
                    let arg = arguments[0];
                    // Se chiudo modale modifica o nuovo, rilascia
                    if(arg && (String(arg).toLowerCase().includes('modifica') || String(arg).toLowerCase().includes('nuovo') || String(arg).toLowerCase().includes('finestra'))){
                        if(currentLockedId){
                            console.log('chiudiModale('+arg+') -> release lock');
                            releaseLockBeacon(currentLockedId);
                        }
                    } else if(!arg && currentLockedId){
                        // Chiamata senza arg, probabile chiusura modifica
                        console.log('chiudiModale() generico -> release lock');
                        releaseLockBeacon(currentLockedId);
                    }
                    return orig.apply(this, arguments);
                };
                wrapped._lockHooked=true;
                wrapped._original=orig;
                window.chiudiModale=wrapped;
                console.log('Hook chiudiModale attivo');
            }
        }catch(e){}

        // Hook per overlay click (clic fuori modale) - già gestito da chiudiNuovoIntervento/chiudiModale ma aggiungiamo listener diretto
        document.addEventListener('click', function(e){
            // Se clic su overlay modale (classe modal-nuovo-overlay)
            let overlay = e.target.closest('.modal-nuovo-overlay');
            if(overlay && e.target===overlay){
                // Click sull'overlay stesso (fuori contenuto) -> chiusura
                if(currentLockedId){
                    console.log('Overlay click -> release lock');
                    releaseLockBeacon(currentLockedId);
                }
            }
            // Se clic su bottone con testo Annulla o X
            let btn = e.target.closest('button, .close-nuovo, .close-modal');
            if(btn){
                let txt = (btn.textContent||'').toLowerCase();
                let isAnnulla = txt.includes('annulla') || btn.classList.contains('close-nuovo') || btn.classList.contains('close-modal');
                let onclick = btn.getAttribute('onclick')||'';
                let isChiudi = onclick.includes('chiudiNuovoIntervento') || onclick.includes('chiudiModale') || onclick.includes('chiudiModal');
                if((isAnnulla || isChiudi) && currentLockedId){
                    console.log('Bottone Annulla/X -> release lock', txt, onclick);
                    releaseLockBeacon(currentLockedId);
                }
            }
        }, true);

        // Hook ESC per chiusura modale
        document.addEventListener('keydown', function(e){
            if(e.key==='Escape' && currentLockedId){
                // Verifica se modale è aperta
                let mod1=document.getElementById('modalNuovoIntervento');
                let mod2=document.getElementById('finestraModifica');
                let isOpen = (mod1 && (mod1.style.display==='block' || mod1.style.display==='flex' || mod1.classList.contains('show'))) ||
                             (mod2 && (mod2.style.display==='block' || mod2.style.display==='flex' || mod2.classList.contains('show')));
                if(isOpen){
                    console.log('ESC con modale aperta -> release lock');
                    releaseLockBeacon(currentLockedId);
                }
            }
        });
    }

    // --- HOOK CAMBIO MENU ---
    function hookCambioMenu(){
        // Intercetta click su link di navigazione/menu/sidebar
        document.addEventListener('click', function(e){
            let link = e.target.closest('a[href], button[data-href], .menu-item, .sidebar a, nav a, [onclick*="location"], [onclick*="href"]');
            if(!link) return;
            // Escludi link che aprono modale o stessa pagina
            let href = link.getAttribute('href')||'';
            let onclick = link.getAttribute('onclick')||'';
            let isModal = onclick.includes('Modale') || onclick.includes('apri') || href.startsWith('#') || href.startsWith('javascript:');
            if(isModal) return;
            // Se è un vero cambio pagina/menu e c'è lock attivo
            if(currentLockedId && (href.includes('.php') || href.includes('/') || onclick.includes('location'))){
                console.log('Cambio menu rilevato -> release lock', href);
                releaseLockBeacon(currentLockedId);
            }
        }, true);

        // Intercetta cambio hash o pushState (SPA)
        window.addEventListener('hashchange', function(){
            if(currentLockedId){
                console.log('hashchange -> release lock');
                releaseLockBeacon(currentLockedId);
            }
        });
        window.addEventListener('popstate', function(){
            if(currentLockedId){
                console.log('popstate -> release lock');
                releaseLockBeacon(currentLockedId);
            }
        });

        // Se index.php usa iframe, intercetta messaggi di cambio menu dal parent
        window.addEventListener('message', function(e){
            if(e.data && e.data.type==='menu_change' && currentLockedId){
                console.log('message menu_change -> release lock');
                releaseLockBeacon(currentLockedId);
            }
        });

        // Hook per parent che cambia iframe src (se siamo in iframe)
        try{
            if(window.parent && window.parent!==window){
                // Osserva cambi di src dell'iframe se possibile
                let observer = new MutationObserver(function(mutations){
                    // Se parent cambia, beforeunload del parent dovrebbe già gestire, ma aggiungiamo sicurezza
                });
            }
        }catch(e){}
    }

    // WRAPPER CALENDARIO
    function wrapCalendario(){
        let tries=0;
        let iv=setInterval(function(){
            tries++;
            if(typeof window.apriModaleModificaIntervento==='function' && !window._lockWrappedCalendario){
                window._origApriModaleModificaIntervento=window.apriModaleModificaIntervento;
                window._lockWrappedCalendario=true;
                window.apriModaleModificaIntervento=async function(props, startStr){
                    if(!props||!props.id){ return window._origApriModaleModificaIntervento.apply(this, arguments); }
                    let id=parseInt(props.id);
                    if(isNaN(id)) return window._origApriModaleModificaIntervento.apply(this, arguments);
                    let res=await acquireLock(id,'calendario');
                    if(!res.ok) return false;
                    return window._origApriModaleModificaIntervento.apply(this, arguments);
                };
                clearInterval(iv);
                console.log('Wrapper calendario attivo v9');
            }
            if(tries>100) clearInterval(iv);
        },200);
    }

    function wrapDashboard(){
        let tries=0;
        let iv=setInterval(function(){
            tries++;
            if(typeof window._origApriModificaDashboard==='function' && !window._origApriModificaDashboard._isLockWrapped){
                let orig = window._origApriModificaDashboard;
                let wrapped = async function(riga){
                    let id=null;
                    try{ if(riga && riga.getAttribute){ id=parseInt(riga.getAttribute('data-id')); } }catch(e){}
                    if(!id || isNaN(id)) return orig.apply(this, arguments);
                    console.log('[Dashboard v9] _origApriModificaDashboard lock per #'+id);
                    let res=await acquireLock(id,'dashboard');
                    if(!res.ok) return false;
                    return orig.apply(this, arguments);
                };
                wrapped._isLockWrapped=true;
                wrapped._original=orig;
                window._origApriModificaDashboard=wrapped;
                if(typeof window._origApriModificaDashboard2==='function' && !window._origApriModificaDashboard2._isLockWrapped){
                    window._origApriModificaDashboard2=wrapped;
                }
                console.log('Wrapper _origApriModificaDashboard attivo v9');
            }
            if(tries>50) clearInterval(iv);
        },200);

        document.addEventListener('dblclick', async function(e){
            // FIX CHAT: non intercettare dblclick su pulsante chat
            if(e.target.closest && e.target.closest('.btn-chat-open, .chat-id-link, .modal-chat-overlay, #modalChatIntervento')) return;
            let row = e.target.closest('tr.riga-cliccabile, tr.riga-revisione-asset');
            if(!row) return;
            if(!window.location.pathname.includes('dashboard') && !document.getElementById('finestraModifica')) return;
            let id=null;
            try{ id=parseInt(row.getAttribute('data-id')); }catch(e){}
            if(!id || isNaN(id)) return;
            console.log('[Dashboard v9] dblclick intercettato per #'+id);
            e.preventDefault(); e.stopPropagation(); e.stopImmediatePropagation();
            let res=await acquireLock(id,'dashboard');
            if(!res.ok) return false;
            try{
                let orig = (window._origApriModificaDashboard && window._origApriModificaDashboard._original) ? window._origApriModificaDashboard._original : window._origApriModificaDashboard;
                if(typeof orig==='function') orig(row);
                else if(typeof window._origApriModificaDashboard==='function') window._origApriModificaDashboard(row);
            }catch(err){ console.error('Errore apertura dopo lock', err); }
        }, true);
    }

    function hookSubmit(){
        document.addEventListener('submit', function(e){
            let form=e.target;
            if(!form) return;
            let azione=form.querySelector('input[name="azione"]');
            if(azione && azione.value==='modifica'){
                let existing=form.querySelector('input[name="lock_token"]');
                if(!existing){
                    let inp=document.createElement('input');
                    inp.type='hidden'; inp.name='lock_token'; inp.value=window.LOCK_TOKEN;
                    form.appendChild(inp);
                }else{ existing.value=window.LOCK_TOKEN; }
                // Dopo submit, il lock verrà rilasciato da PHP, ma puliamo anche client
                setTimeout(function(){
                    if(currentLockedId){
                        console.log('Submit modifica -> pulizia client lock');
                        currentLockedId=null; stopHeartbeat();
                    }
                }, 1000);
            }
        }, true);
    }

    // Release su chiusura pagina/menu
    window.addEventListener('beforeunload', function(){ if(currentLockedId) releaseLockBeacon(currentLockedId); });
    window.addEventListener('pagehide', function(){ if(currentLockedId) releaseLockBeacon(currentLockedId); });

    function init(){
        wrapCalendario();
        wrapDashboard();
        hookModaleClose();
        hookCambioMenu();
        hookSubmit();
        console.log('LockManager v9 inizializzato - Token:', window.LOCK_TOKEN, 'Pagina:', detectPagina());
        window.LockManager={ acquire: acquireLock, release: releaseLock, releaseBeacon: releaseLockBeacon, getCurrent:function(){ return currentLockedId; } };
    }

    if(document.readyState==='loading'){ document.addEventListener('DOMContentLoaded', init); }else{ init(); }
    setTimeout(init, 500);
})();
