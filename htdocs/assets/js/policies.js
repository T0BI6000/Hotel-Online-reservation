document.addEventListener('DOMContentLoaded',()=>{
    const syncTheme=()=>document.querySelectorAll('[data-policy-theme]').forEach(button=>button.setAttribute('aria-pressed',String(document.documentElement.dataset.theme==='dark')));
    document.querySelectorAll('[data-policy-theme]').forEach(button=>button.addEventListener('click',()=>window.ReservaTheme?.set(document.documentElement.dataset.theme==='dark'?'light':'dark')));
    syncTheme();window.addEventListener('reserva:themechange',syncTheme);
    document.querySelectorAll('[data-load-policy-map]').forEach(button=>button.addEventListener('click',()=>{
        const host=button.closest('[data-policy-map]');if(!host)return;
        const url=new URL(host.dataset.mapSrc,location.href);
        if(url.protocol!=='https:'||url.hostname!=='maps.google.com')return;
        const frame=document.createElement('iframe');frame.title='Project location in Cauayan City';frame.src=url.href;
        frame.width='100%';frame.height='100%';frame.style.border='0';frame.referrerPolicy='no-referrer';frame.allowFullscreen=true;
        host.replaceChildren(frame);
    }));
});
