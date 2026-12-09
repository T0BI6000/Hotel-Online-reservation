(() => {
    const controls=document.querySelector('[data-stay-config]');if(!controls)return;
    const config=JSON.parse(controls.dataset.stayConfig), type=document.getElementById('stay_type');
    const form=document.getElementById(config.walkin?'walkinForm':'bookingForm');
    const ci=document.getElementById(config.walkin?'checkIn':'check_in'),co=document.getElementById(config.walkin?'checkOut':'check_out');
    const day=document.getElementById('stay_date'),time=document.getElementById('stay_time'),pkg=document.getElementById('stay_package'),output=document.getElementById('stay_quote');
    let request, timer, generation=0, previousType='overnight', overnightDates=[ci.value,co.value];
    window.reservaStayValid=false;window.reservaStayQuote=null;
    const selectedRoom=()=>config.walkin?Number(document.querySelector('[name=room_id]:checked')?.value||0):config.roomId;
    const refreshSummary=()=>{if(typeof updateSummary==='function')updateSummary();};
    const render=()=>{
        const short=type.value==='short';
        if(previousType!==type.value){
            if(short)overnightDates=[ci.value,co.value];else{ci.value=overnightDates[0];co.value=overnightDates[1];}
            previousType=type.value;
        }
        controls.querySelectorAll('[data-short-field]').forEach(e=>e.hidden=!short);
        document.querySelectorAll('[data-overnight-dates]').forEach(e=>e.hidden=short);
        pkg.required=short;time.required=short;co.required=!short;co.disabled=short;
        if(short)ci.value=day.value;
    };
    async function check(){
        render();request?.abort();request=new AbortController();const version=++generation;
        window.reservaStayValid=false;window.reservaStayQuote=null;
        const params=new URLSearchParams({stay_type:type.value,room_id:String(config.walkin?0:config.roomId),check_in:ci.value,check_out:co.value,arrival_time:time.value,package_id:pkg.value});
        params.set('discount_type',form.querySelector('[name=discount_type]:checked')?.value || 'none');
        params.set('promo_code',form.querySelector('[name=promo_code]')?.value || '');
        form.querySelectorAll('[name="addons[]"]:checked').forEach(el=>{params.append('addons[]',el.value);params.set('addon_qty['+el.value+']',document.getElementById('qty_'+el.value)?.value || '1');});
        if(!ci.value || (type.value==='short'?!pkg.value:!co.value)){output.textContent='Select '+(type.value==='short'?'an arrival date and package.':'check-in and check-out dates.');refreshSummary();return;}
        output.textContent='Checking available times…';
        try{
            const response=await fetch('../includes/api_stays.php?'+params,{signal:request.signal,cache:'no-store'});const data=await response.json();
            if(version!==generation)return;if(!response.ok)throw new Error(data.error||'Unable to check availability.');
            if(config.walkin){
                for(const r of data.rooms){
                    const radio=document.getElementById('room_radio_'+r.id),label=document.getElementById('room_label_'+r.id),card=document.getElementById('room_card_'+r.id);
                    if(!radio)continue;radio.disabled=!r.available;label.dataset.isReady=r.available?'1':'0';card?.classList.toggle('is-disabled',!r.available);
                    if(!r.available && radio.checked)radio.checked=false;
                    const badge=document.getElementById('badge_'+r.id),reason=document.getElementById('reason_'+r.id);
                    if(badge){badge.textContent=r.available?'AVAILABLE':'UNAVAILABLE';badge.className='room-status-badge '+(r.available?'badge-vacant':'badge-occupied');}
                    if(reason)reason.textContent=r.message;
                    const price=label.querySelector('.room-card-price');if(price)price.textContent=r.quote?(type.value==='short'?'₱'+Number(r.quote.room_subtotal_snapshot).toLocaleString('en-PH')+' / '+r.quote.label:'₱'+Number(radio.dataset.price).toLocaleString('en-PH')+' / night'):'No package price';
                }
                if(typeof filterRooms==='function')filterRooms();
            }
            const result=data.rooms.find(r=>r.id===selectedRoom());
            if(!result){output.textContent='Select an available room to see its quote.';refreshSummary();return;}
            if(!result.available || !result.quote)throw new Error(result.message||'This time is unavailable.');
            window.reservaStayQuote=result.quote;window.reservaStayValid=true;
            if(type.value==='short')co.value=result.quote.check_out;
            const end=new Date(result.quote.ends_at.replace(' ','T')+'+08:00');
            output.textContent=result.quote.label+' · Checkout '+end.toLocaleString('en-PH',{timeZone:'Asia/Manila',month:'short',day:'numeric',year:'numeric',hour:'numeric',minute:'2-digit'})+' · Room ₱'+Number(result.quote.room_subtotal_snapshot).toLocaleString('en-PH',{minimumFractionDigits:2})+' · Total ₱'+Number(result.quote.total_amount).toLocaleString('en-PH',{minimumFractionDigits:2});
            refreshSummary();
        }catch(e){if(e.name==='AbortError'||version!==generation)return;output.textContent=e.message;refreshSummary();}
    }
    const schedule=()=>{request?.abort();generation++;window.reservaStayValid=false;window.reservaStayQuote=null;clearTimeout(timer);render();timer=setTimeout(check,250);};
    controls.addEventListener('change',schedule);ci.addEventListener('change',schedule);co.addEventListener('change',schedule);
    document.querySelectorAll('[name=room_id]').forEach(el=>el.addEventListener('change',schedule));
    form.addEventListener('change',event=>{if(event.target.matches('[name=discount_type],[name="addons[]"],[name^=addon_qty]'))schedule();});
    form.addEventListener('input',event=>{if(event.target.matches('[name^=addon_qty]'))schedule();});
    form?.addEventListener('submit',event=>{if(!window.reservaStayValid){event.preventDefault();event.stopImmediatePropagation();output.textContent='Wait for an available quote before confirming.';output.scrollIntoView({block:'center'});check();}},true);
    window.reservaCheckStay=schedule;render();schedule();
})();
