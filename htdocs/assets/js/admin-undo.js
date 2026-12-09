/* Adds recovery to supported writes while preserving their existing controllers. */
(() => {
    'use strict';
    if(window.ReservaAdminUndo)return;
    const nativeFetch=window.fetch.bind(window);
    const pages=new Set(['rooms.php','addons.php','promotions.php','requests.php','housekeeping.php','ajax_request_action.php','settings.php']);
    const endpoint=new URL('ajax_undo.php',location.href);
    const token=()=>document.body.dataset.adminUndoCsrf||'';
    const notices=new Map();let host;
    const ensureHost=()=>{
        if(host)return host;
        host=document.createElement('div');host.className='admin-undo-stack';host.setAttribute('aria-label','Recent changes');
        document.body.append(host);return host;
    };
    const status=message=>{
        const element=document.createElement('div');element.className='admin-undo-toast';element.setAttribute('role','status');element.textContent=message;
        ensureHost().append(element);setTimeout(()=>element.remove(),6000);
    };
    const refresh=()=>window.ReservaAdmin?.refresh?window.ReservaAdmin.refresh():location.reload();
    const hasInlineDraft=()=>[...document.querySelectorAll('form')].some(form=>{
        if((form.getAttribute('method')||'get').toLowerCase()!=='post')return false;
        return [...form.querySelectorAll('input,textarea,select')].some(field=>{
            if(field.disabled||field.type==='hidden'||/filter|search/i.test(field.id))return false;
            if(field.type==='file')return field.files.length>0;
            if(!field.getClientRects().length)return false;
            if(field.type==='checkbox'||field.type==='radio')return field.checked!==field.defaultChecked;
            if(field instanceof HTMLSelectElement)return field.value!==([...field.options].find(option=>option.defaultSelected)||field.options[0])?.value;
            return field.value!==field.defaultValue;
        });
    });
    function show(notice){
        if(!notice?.token||notices.has(notice.token)||notice.remaining_ms<=0)return;
        const item=document.createElement('div');item.className='admin-undo-toast';item.setAttribute('role','status');
        const message=document.createElement('span');message.textContent=notice.message+'.';
        const undo=document.createElement('button');undo.type='button';undo.className='admin-undo-action';undo.textContent='Undo';undo.setAttribute('aria-label','Undo: '+notice.message);
        const dismiss=document.createElement('button');dismiss.type='button';dismiss.className='admin-undo-dismiss';dismiss.textContent='×';dismiss.setAttribute('aria-label','Dismiss notification');
        item.append(message,undo,dismiss);ensureHost().append(item);notices.set(notice.token,item);
        while(host.children.length>3)host.firstElementChild.remove();
        const feedback=document.querySelector('.admin-feedback');if(feedback)feedback.hidden=true;
        const expire=setTimeout(()=>{
            if(undo===document.activeElement){undo.disabled=true;message.textContent='Undo has expired.';dismiss.focus();setTimeout(()=>item.remove(),3000);}
            else item.remove();
        },notice.remaining_ms);
        dismiss.onclick=()=>{clearTimeout(expire);item.remove();};
        undo.onclick=async()=>{
            undo.disabled=true;undo.textContent='Undoing…';clearTimeout(expire);
            try{
                const response=await nativeFetch(endpoint,{method:'POST',headers:{'X-Admin-Undo-CSRF':token()},body:new URLSearchParams({token:notice.token})});
                const data=await response.json();if(!response.ok||!data.success)throw new Error(data.error||'Unable to undo this change.');
                if(data.theme){try{localStorage.setItem('reserva_admin_theme',data.theme);}catch(_){}window.ReservaTheme?.set(data.theme);}
                const editing=[...document.querySelectorAll('[role=dialog][aria-modal=true],dialog[open]')]
                    .some(element=>element.getClientRects().length&&getComputedStyle(element).visibility!=='hidden');
                if(editing||hasInlineDraft()){
                    message.textContent='Change undone. Refresh to update this page.';undo.textContent='Refresh';undo.removeAttribute('aria-label');undo.disabled=false;undo.onclick=refresh;
                }else refresh();
            }catch(error){message.textContent=error.message||'Unable to undo this change.';undo.remove();item.setAttribute('role','alert');dismiss.focus();}
        };
    }
    // Headers work for FormData uploads as well as existing URL-encoded AJAX calls.
    window.fetch=async(input,options={})=>{
        let supported=false;
        try{
            const url=new URL(input instanceof Request?input.url:input,location.href);
            const method=(options.method||(input instanceof Request?input.method:'GET')).toUpperCase();
            supported=method==='POST'&&url.origin===location.origin&&url.pathname.slice(0,url.pathname.lastIndexOf('/')+1)===endpoint.pathname.slice(0,endpoint.pathname.lastIndexOf('/')+1)&&pages.has(url.pathname.split('/').pop());
            if(supported){const headers=new Headers(options.headers||(input instanceof Request?input.headers:undefined));headers.set('X-Admin-Undo-CSRF',token());options={...options,headers};}
        }catch(_){/* Pass through unsupported requests. */}
        const response=await nativeFetch(input,options);
        if(supported&&response.headers.get('content-type')?.includes('application/json')){
            response.clone().json().then(data=>{if(data.success&&data.undo)show(data.undo);}).catch(()=>{});
        }
        return response;
    };
    function prepareForm(form){
        if((form.getAttribute('method')||'get').toLowerCase()!=='post')return;
        // Many existing forms have a hidden input named "action", which shadows form.action.
        const url=new URL(form.getAttribute('action')||location.href,location.href);
        if(url.origin!==location.origin||!pages.has(url.pathname.split('/').pop()))return;
        let input=form.querySelector('[name=admin_undo_csrf]');
        if(!input){input=document.createElement('input');input.type='hidden';input.name='admin_undo_csrf';form.append(input);}
        input.value=token();
    }
    document.querySelectorAll('form').forEach(prepareForm);
    document.addEventListener('submit',event=>prepareForm(event.target),true);
    const nativeSubmit=HTMLFormElement.prototype.submit;
    HTMLFormElement.prototype.submit=function(){prepareForm(this);return nativeSubmit.call(this);};
    async function load(){
        try{const response=await nativeFetch(endpoint,{cache:'no-store'});if(!response.ok)return;const data=await response.json();if(data.error)status(data.error);(data.notices||[]).forEach(show);}catch(_){/* Existing admin actions remain usable offline. */}
    }
    window.ReservaAdminUndo={show,load};
    if(document.readyState==='loading')document.addEventListener('DOMContentLoaded',load,{once:true});else load();
    window.addEventListener('pageshow',event=>{if(event.persisted)load();});
})();
