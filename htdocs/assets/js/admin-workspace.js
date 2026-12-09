/* Admin UI adapters: existing endpoints and page actions retain ownership of mutations. */
document.addEventListener('DOMContentLoaded', () => {
    if (!document.body.classList.contains('admin-refresh')) return;
    const safeRead = key => { try { return sessionStorage.getItem(key); } catch { return null; } };
    const safeWrite = (key,value) => { try { sessionStorage.setItem(key,value); } catch {} };
    const feedback = document.createElement('div');
    feedback.className = 'admin-feedback admin-alert'; feedback.hidden = true; feedback.setAttribute('role','status');
    const message = document.createElement('span'), dismiss = document.createElement('button');
    dismiss.type='button'; dismiss.textContent='Dismiss'; dismiss.onclick=()=>feedback.hidden=true;
    feedback.append(message,dismiss); document.body.append(feedback);
    const notify = (text,error=false) => { message.textContent=text; feedback.classList.toggle('admin-alert-error',error); feedback.hidden=false; feedback.setAttribute('role',error?'alert':'status'); };
    const contextKey='reserva_admin_view:'+location.pathname;
    const viewControls=()=>[...document.querySelectorAll('.admin-content input[id],.admin-content select[id]')].filter(el=>/filter|search/i.test(el.id)&&!el.closest('[role=dialog],.modal,.modal-overlay'));
    const remember = () => safeWrite(contextKey,JSON.stringify({scroll:scrollY,fields:viewControls().map(el=>[el.id,el.value]),tab:document.querySelector('.gsc-tab.active')?.dataset.filter}));
    const refresh = () => { remember(); location.reload(); };
    const pendingRequests=new Set(),roomLoads=new WeakMap();
    window.ReservaAdmin = {
        notify, refresh,
        cancelRoomDetails(drawer) { roomLoads.get(drawer)?.abort(); roomLoads.delete(drawer); },
        async loadRoomDetails(drawer,roomId) {
            roomLoads.get(drawer)?.abort();
            const controller=new AbortController();roomLoads.set(drawer,controller);
            drawer.setAttribute('aria-busy','true');
            drawer.innerHTML='<div class="admin-drawer-state"><p role="status">Loading room details and calendar…</p><button type="button" data-close-room>Close</button></div>';
            drawer.querySelector('[data-close-room]').onclick=()=>window.closeDrawer();
            try {
                const response=await fetch('ajax_room_drawer.php?room_id='+encodeURIComponent(roomId),{signal:controller.signal});
                if(!response.ok)throw new Error('Room details unavailable');
                const html=await response.text();
                if(roomLoads.get(drawer)!==controller)return;
                drawer.innerHTML=html;
            } catch(error) {
                if(error.name==='AbortError'||roomLoads.get(drawer)!==controller)return;
                drawer.innerHTML='<div class="admin-drawer-state"><h2>Room details unavailable</h2><p role="alert">Could not load this room. Try again.</p><div><button type="button" data-retry-room>Retry</button><button type="button" data-close-room>Close</button></div></div>';
                drawer.querySelector('[data-retry-room]').onclick=()=>window.ReservaAdmin.loadRoomDetails(drawer,roomId);
                drawer.querySelector('[data-close-room]').onclick=()=>window.closeDrawer();
            } finally {
                if(roomLoads.get(drawer)===controller){
                    drawer.setAttribute('aria-busy','false');
                    if(!drawer.contains(document.activeElement))(drawer.querySelector('.rd-btn-close,button,a[href]')||drawer).focus({preventScroll:true});
                }
            }
        },
        async request(url,options={}) {
            const key=options.method==='POST'?url+'|'+String(options.body):null;
            if(key&&pendingRequests.has(key))throw new Error('This request is already processing.');
            if(key)pendingRequests.add(key);
            try {
            const response=await fetch(url,options);
            let result; try { result=await response.json(); } catch { throw new Error('The server could not complete the request. Your draft is still available.'); }
            if(!response.ok||result.success===false) throw new Error(result.error||result.message||'Unable to save. Review the current record before trying again.');
            return result;
            } finally { if(key)pendingRequests.delete(key); }
        }
    };
    const previous=safeRead(contextKey);
    if(previous) {
        safeWrite(contextKey,'');
        try {
            const view=JSON.parse(previous);
            for(const [id,value] of view.fields||[]){const el=document.getElementById(id);if(el){el.value=value;el.dispatchEvent(new Event('input',{bubbles:true}));el.dispatchEvent(new Event('change',{bubbles:true}));}}
            if(view.tab)document.querySelector(`.gsc-tab[data-filter="${CSS.escape(view.tab)}"]`)?.click();
            requestAnimationFrame(()=>scrollTo(0,view.scroll||0));
        } catch {}
    }
    // Shared labels and keyboard semantics for existing clickable KPI cards.
    document.querySelectorAll('.metric-card[onclick],.kpi-card[onclick],.gsc-kpi-card[onclick],.room-card-item[onclick]').forEach(card=>{
        card.tabIndex=0; card.setAttribute('role','button');
        card.addEventListener('keydown',event=>{if(event.target===card&&(event.key==='Enter'||event.key===' ')){event.preventDefault();card.click();}});
    });
    const names={roomTypeFilter:'Room type',floorFilter:'Floor',departmentFilter:'Department',staffFilter:'Staff',statusFilter:'Status',paymentFilter:'Payment status',sourceFilter:'Booking source'};
    document.querySelectorAll('.admin-content select').forEach((select,index)=>{
        if(select.labels?.length||select.hasAttribute('aria-label')||select.hasAttribute('aria-labelledby'))return;
        const label=select.closest('label')?.textContent.trim()||names[select.id]||select.options[0]?.textContent.trim()||'Filter '+(index+1);
        select.setAttribute('aria-label',label);
    });
    // Appearance is personal to the admin account and has its own storage key.
    let preference;
    try{preference=localStorage.getItem('reserva_admin_theme');}catch{}
    preference=['light','dark','system'].includes(preference)?preference:(document.body.dataset.adminTheme||'light');
    const media=matchMedia('(prefers-color-scheme: dark)');
    const applyTheme=()=>{
        if(window.ReservaTheme)window.ReservaTheme.set(preference);
        else document.documentElement.dataset.theme=preference==='system'?(media.matches?'dark':'light'):preference;
        document.querySelectorAll('[name=theme_pref]').forEach(input=>input.checked=input.value===preference);
        try{localStorage.setItem('reserva_admin_theme',preference);}catch{}
        dispatchEvent(new CustomEvent('reserva:themechange',{detail:{preference,effective:document.documentElement.dataset.theme}}));
    };
    applyTheme(); media.addEventListener('change',()=>{if(preference==='system')applyTheme();});
    addEventListener('storage',event=>{if(event.key==='reserva_admin_theme'){preference=['light','dark','system'].includes(event.newValue)?event.newValue:'light';applyTheme();}});
    let themeQueue=Promise.resolve();
    document.querySelectorAll('[name=theme_pref]').forEach(input=>input.addEventListener('change',()=>{
        if(!input.checked)return;preference=input.value;applyTheme();
        const selected=preference, status=document.getElementById('adminThemeStatus');if(status)status.textContent='Saving preference…';
        // Serialize rapid selections so a slow earlier response cannot overwrite a later preference.
        themeQueue=themeQueue.catch(()=>{}).then(async()=>{
            try{
                await window.ReservaAdmin.request('settings.php',{method:'POST',headers:{'Content-Type':'application/x-www-form-urlencoded'},body:new URLSearchParams({action:'set_theme',theme:selected,csrf:document.body.dataset.adminCsrf||''})});
                document.body.dataset.adminTheme=selected;if(preference===selected&&status)status.textContent='Appearance saved.';
            }catch(error){if(preference===selected){if(status)status.textContent='Applied on this device. Account preference could not be saved.';notify(error.message,true);}}
        });
    }));
    // Respect dialogs using show, active, open or the existing inline-display convention.
    const roots=[...document.querySelectorAll('.modal-overlay,.rf-modal-overlay,.wi-modal-backdrop,#amenityModal,#promoModal,#catalogModal,#catalogDrawer,#detailDrawer,#roomDrawer')];
    const stack=[],records=new Map(),backgroundInert=new Map();
    let lastTrigger=null;
    const rememberTrigger=event=>{lastTrigger=event.target.closest('button,a,[role=button],[onclick]')||document.activeElement;};
    document.addEventListener('pointerdown',rememberTrigger,true);
    document.addEventListener('keydown',event=>{if(event.key==='Enter'||event.key===' ')rememberTrigger(event);},true);
    let previousOverflow=null;
    const syncBackground=()=>{
        for(const [el,value]of backgroundInert)el.inert=value;backgroundInert.clear();
        let current=stack.at(-1);
        // The room drawer's dismissal backdrop must still receive outside clicks.
        const dismissalBackdrop=current?.id==='roomDrawer'?document.getElementById('drawerOverlay'):null;
        if(current&&previousOverflow===null){previousOverflow=document.body.style.overflow;document.body.style.overflow='hidden';}
        if(!current&&previousOverflow!==null){document.body.style.overflow=previousOverflow;previousOverflow=null;}
        while(current&&current!==document.body){
            for(const sibling of current.parentElement?.children||[]){
                if(sibling===current||sibling===dismissalBackdrop||['SCRIPT','STYLE','LINK'].includes(sibling.tagName))continue;
                backgroundInert.set(sibling,sibling.inert);sibling.inert=true;
            }
            current=current.parentElement;
        }
    };
    const formState=root=>JSON.stringify([...root.querySelectorAll('input,select,textarea')].filter(el=>!el.disabled&&el.type!=='hidden'&&el.name!=='appearance_choice').map(el=>[el.name||el.id,el.type==='checkbox'||el.type==='radio'?el.checked:el.type==='file'?[...el.files].map(file=>file.name+file.size):el.value]));
    const isOpen=root=>{
        if(!root.getClientRects().length)return false;
        if(root.id==='catalogDrawer')return root.style.right==='0px';
        return ['show','open','active'].some(name=>root.classList.contains(name))||['flex','block'].includes(root.style.display);
    };
    const close=root=>{
        const button=root.querySelector('button[onclick*="close"],button[onclick*="Close"],.modal-close,.modal-close-standard,.rd-btn-close');
        if(button)button.click();else{root.classList.remove('show','active','open');if(root.style.display)root.style.display='none';}
    };
    let confirming=false;
    const discard=async()=>{
        if(confirming)return false;confirming=true;
        const dialog=document.createElement('dialog');dialog.className='admin-discard-dialog';
        dialog.setAttribute('aria-labelledby','adminDiscardTitle');
        dialog.innerHTML='<h2 id="adminDiscardTitle">Discard unsaved changes?</h2><p>Your changes have not been saved.</p><div><button type="button" data-keep>Keep editing</button><button type="button" data-discard>Discard changes</button></div>';
        document.body.append(dialog);dialog.showModal();
        return new Promise(resolve=>{
            const done=value=>{dialog.close();dialog.remove();confirming=false;resolve(value);};
            dialog.querySelector('[data-keep]').onclick=()=>done(false);dialog.querySelector('[data-discard]').onclick=()=>done(true);
            dialog.addEventListener('cancel',event=>{event.preventDefault();done(false);});
        });
    };
    const dirty=root=>records.has(root)&&records.get(root).baseline!==formState(root);
    const sync=root=>{
        const open=isOpen(root),record=records.get(root);
        if(open&&!record){
            const title=root.querySelector('h1,h2,h3,.modal-title,.drawer-title');
            if(title){title.id||='admin-dialog-'+roots.indexOf(root);root.setAttribute('aria-labelledby',title.id);}else root.setAttribute('aria-label','Room details');
            root.setAttribute('role','dialog');root.setAttribute('aria-modal','true');root.tabIndex=-1;
            const opener=lastTrigger&&!root.contains(lastTrigger)?lastTrigger:document.activeElement;
            records.set(root,{baseline:formState(root),focus:opener});stack.push(root);syncBackground();
            requestAnimationFrame(()=>{
                if(root.contains(document.activeElement))return;
                const first=[...root.querySelectorAll('button,input,select,textarea,a[href]')].find(el=>!el.disabled&&el.getClientRects().length&&el.tabIndex>=0);
                (first||root).focus({preventScroll:true});
            });
        }else if(!open&&record){
            records.delete(root);stack.splice(stack.indexOf(root),1);root.setAttribute('aria-modal','false');syncBackground();
            if(record.focus?.isConnected)record.focus.focus({preventScroll:true});
        }
    };
    roots.forEach(root=>{new MutationObserver(()=>sync(root)).observe(root,{attributes:true,attributeFilter:['class','style']});sync(root);});
    let allowClose=false;
    document.addEventListener('click',event=>{
        if(allowClose||confirming)return;
        const root=[...stack].reverse().find(root=>root.contains(event.target));if(!root)return;
        const closing=event.target===root||event.target.closest('button[onclick*="close"],button[onclick*="Close"],.modal-close,.modal-close-standard,.rd-btn-close');
        if(!closing||!dirty(root))return;
        event.preventDefault();event.stopImmediatePropagation();
        discard().then(yes=>{if(yes){allowClose=true;close(root);allowClose=false;}});
    },true);
    document.addEventListener('keydown',event=>{
        if(confirming){if(event.key==='Escape'||event.key==='Tab')event.stopImmediatePropagation();return;}
        if(document.getElementById('notifDropdown')?.classList.contains('show'))return;
        const root=stack.at(-1);if(!root)return;
        if(event.key==='Escape'){
            event.preventDefault();event.stopImmediatePropagation();
            if(dirty(root))discard().then(yes=>{if(yes){allowClose=true;close(root);allowClose=false;}});
            else close(root);
        }
        if(event.key==='Tab'){
            const controls=[...root.querySelectorAll('a[href],button,input,select,textarea,[tabindex="0"]')].filter(el=>!el.disabled&&el.tabIndex>=0&&el.getClientRects().length);
            const first=controls[0],last=controls.at(-1);
            if(event.shiftKey&&document.activeElement===first){event.preventDefault();last?.focus();}
            if(!event.shiftKey&&document.activeElement===last){event.preventDefault();first?.focus();}
        }
    },true);
    document.addEventListener('submit',event=>{
        const form=event.target;
        if(form.dataset.adminSubmitting==='true'){event.preventDefault();return;}
        queueMicrotask(()=>{if(!event.defaultPrevented){form.dataset.adminSubmitting='true';form.querySelectorAll('[type=submit]').forEach(button=>{button.disabled=true;button.setAttribute('aria-busy','true');});}});
    });
    addEventListener('beforeunload',event=>{if(stack.some(root=>dirty(root)&&!root.querySelector('form[data-admin-submitting=true]'))){event.preventDefault();event.returnValue='';}});
    // Admin notification sheet: background separation, focus management and dismissal.
    const panel=document.getElementById('notifDropdown'),bell=document.getElementById('notifBtn');
    if(panel&&bell){
        const backdrop=document.createElement('div');backdrop.className='admin-notification-backdrop';backdrop.hidden=true;
        document.body.append(backdrop,panel);panel.classList.add('admin-notification-panel');panel.setAttribute('role','dialog');panel.setAttribute('aria-label','Notifications');panel.tabIndex=-1;
        let opened=false,notificationOverflow='';const previousInert=new Map();
        const place=()=>{
            if(innerWidth<=680){for(const [key,value]of Object.entries({top:'auto',left:'8px',right:'8px',bottom:'8px'}))panel.style.setProperty(key,value,'important');return;}
            const rect=bell.getBoundingClientRect();panel.style.setProperty('top',Math.min(rect.bottom+8,innerHeight-180)+'px','important');panel.style.setProperty('left',Math.max(12,Math.min(innerWidth-412,rect.right-400))+'px','important');panel.style.setProperty('right','auto','important');panel.style.setProperty('bottom','auto','important');
        };
        const dismissPanel=()=>panel.classList.remove('show');
        new MutationObserver(()=>{
            const show=panel.classList.contains('show');if(show===opened)return;opened=show;
            backdrop.hidden=!show;bell.setAttribute('aria-expanded',String(show));panel.setAttribute('aria-modal',String(show));
            if(show){place();notificationOverflow=document.body.style.overflow;document.body.style.overflow='hidden';for(const el of document.querySelectorAll('.admin-layout,.admin-mobile-bar,.sidebar-backdrop')){previousInert.set(el,el.inert);el.inert=true;}panel.focus({preventScroll:true});}
            else{document.body.style.overflow=notificationOverflow;for(const [el,inert] of previousInert)el.inert=inert;previousInert.clear();bell.focus({preventScroll:true});}
        }).observe(panel,{attributes:true,attributeFilter:['class']});
        backdrop.onclick=dismissPanel;addEventListener('resize',()=>{if(opened)place();});
        panel.addEventListener('keydown',event=>{
            if(event.key==='Escape'){event.preventDefault();event.stopPropagation();dismissPanel();}
            if(event.key==='Tab'){
                const items=[...panel.querySelectorAll('a[href],button,[tabindex="0"]')].filter(el=>!el.disabled&&el.getClientRects().length);
                if(event.shiftKey&&(document.activeElement===items[0]||document.activeElement===panel)){event.preventDefault();items.at(-1)?.focus();}
                else if(!event.shiftKey&&document.activeElement===items.at(-1)){event.preventDefault();items[0]?.focus();}
            }
        });
    }
});
