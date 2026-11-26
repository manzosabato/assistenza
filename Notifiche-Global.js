// notifiche_global.js - da includere in TUTTE le voci di menu (clienti.php, articoli.php, ecc) per avere toast anche fuori da dashboard.php
// Include toast container + polling + BroadcastChannel + Notification API
// Dipende da: chat_intervento.php?action=stats

(function(){
    if(window.__chatGlobaleAttivo) return;
    window.__chatGlobaleAttivo = true;

    // Crea container toast se non esiste
    if(!document.getElementById('chatToastContainer')){
        const div = document.createElement('div');
        div.id = 'chatToastContainer';
        div.setAttribute('aria-live','polite');
        div.style.cssText = 'position:fixed;bottom:20px;right:20px;z-index:99999;display:flex;flex-direction:column;gap:10px;max-width:380px;pointer-events:none;';
        document.body.appendChild(div);
    }

    const STORAGE_VISTO = 'chat_visto_';
    function getVisto(id){ try { return parseInt(localStorage.getItem(STORAGE_VISTO+id)||'0',10); } catch(e){return 0;} }
    function setVisto(id, ultimoId){ try{ localStorage.setItem(STORAGE_VISTO+id, String(ultimoId)); }catch(e){} }
    function getMioTec(id){
        try{
            const spec = localStorage.getItem('chat_mio_tecnico_id_'+id);
            if(spec) return spec;
            return localStorage.getItem('chat_mio_tecnico_id')||'';
        }catch(e){return '';}
    }

    function mostraToast(info){
        const container = document.getElementById('chatToastContainer');
        if(!container) return;
        const toast = document.createElement('div');
        toast.style.cssText = 'background:white;border:1px solid #e2e8f0;border-left:5px solid #0ea5e9;border-radius:12px;padding:14px 16px;box-shadow:0 12px 32px rgba(0,0,0,.15);font-size:13px;line-height:1.5;pointer-events:auto;cursor:pointer;';
        toast.innerHTML = `<div style="font-weight:900">💬 Nuovo in #${info.intervento_id} - ${info.ultimo_tecnico}</div><div style="color:#475569;font-style:italic;white-space:nowrap;overflow:hidden;text-overflow:ellipsis">${(info.preview||'').substring(0,80)}</div><div style="font-size:11px;color:#64748b">${info.cliente||''}</div>`;
        toast.onclick = ()=>{ window.location.href = 'dashboard.php?chat_id='+info.intervento_id; };
        container.appendChild(toast);
        setTimeout(()=>{ toast.remove(); }, 9000);
    }

    function mostraNotificaSistema(info){
        if(!('Notification' in window) || Notification.permission!=='granted') return;
        try{
            new Notification(`💬 Nuovo messaggio #${info.intervento_id}`, {
                body: `${info.ultimo_tecnico}: ${info.preview||''}`,
                tag: 'chat-'+info.intervento_id
            });
        }catch(e){}
    }

    let lastStats = {};
    function poll(){
        fetch('chat_intervento.php?action=stats', {headers:{'X-Requested-With':'XMLHttpRequest'}, cache:'no-store'})
            .then(r=>r.json()).then(j=>{
                if(!j.success) return;
                Object.keys(j.stats||{}).forEach(k=>{
                    const info = j.stats[k];
                    const id = parseInt(k,10);
                    const visto = getVisto(id);
                    const mio = getMioTec(id);
                    if(String(info.ultimo_tecnico_id)===String(mio) && mio) { setVisto(id, info.ultimo_id); return; }
                    if(info.ultimo_id > visto){
                        if(document.hidden) mostraNotificaSistema({intervento_id:id, ...info});
                        else mostraToast({intervento_id:id, ...info});
                    }
                });
            }).catch(()=>{});
    }

    // BroadcastChannel per ricevere da dashboard
    try{
        const bc = new BroadcastChannel('chat_notifiche_global');
        bc.onmessage = e=>{
            if(e.data && e.data.type==='CHAT_NUOVO'){
                const info = e.data.info;
                const id = info.intervento_id;
                const visto = getVisto(id);
                if(info.ultimo_id > visto){
                    const mio = getMioTec(id);
                    if(String(info.ultimo_tecnico_id)===String(mio) && mio) return;
                    if(document.hidden) mostraNotificaSistema({intervento_id:id, ...info});
                    else mostraToast({intervento_id:id, ...info});
                }
            }
        };
    }catch(e){}

    setInterval(poll, 30000);
    setTimeout(poll, 3000);
    console.log('🔔 notifiche_global.js attivo anche su voci menu diverse');
})();
