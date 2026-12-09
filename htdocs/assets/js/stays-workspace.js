(() => {
    'use strict';
    const root=document.querySelector('[data-stay-config]');if(!root)return;
    const config=JSON.parse(root.dataset.stayConfig),byId=id=>document.getElementById(id);
    const type=byId('stay_type'),hours=byId('stay_hours');
    const form=byId(config.walkin?'walkinForm':'bookingForm'),ci=byId(config.walkin?'checkIn':'check_in'),co=byId(config.walkin?'checkOut':'check_out');
    const output=byId('stay_quote'),details=byId('stay_quote_details'),retry=byId('stayRetry');
    const money=v=>'₱'+Number(v).toLocaleString('en-PH',{minimumFractionDigits:2,maximumFractionDigits:2});
    const today=(offset=0)=>new Intl.DateTimeFormat('en-CA',{timeZone:'Asia/Manila',year:'numeric',month:'2-digit',day:'2-digit'}).format(new Date(Date.now()+offset*86400000));
    const roomInput=()=>form.querySelector('[name=room_id]:checked');
    const selectedRoom=()=>config.walkin?Number(roomInput()?.value||0):config.roomId;
    const summary=()=>{if(typeof updateSummary==='function')updateSummary();};
    const drawer=byId('drawerHeader');
    if(drawer)new ResizeObserver(()=>{
        const height=Math.ceil(drawer.getBoundingClientRect().height)||84;
        byId('summaryWrapper').style.setProperty('--stay-summary-header',height+'px');
        document.querySelector('.bk-container')?.style.setProperty('--stay-summary-header',height+'px');
    }).observe(drawer);
    let request,timer,generation=0,previousType=type.value;
    let overnight=type.value==='short'?['','']:[ci.value,co.value];
    window.reservaStayValid=false;window.reservaStayQuote=null;
    function hourlyInfo(){
        if(!config.walkin)return;
        const room=roomInput(),rate=Object.entries(config.hourlyRates).find(([name])=>name.toLowerCase()===room?.dataset.type?.toLowerCase())?.[1];
        byId('stayHourlyRateInfo').textContent=room?(rate?money(rate)+' / hour for this room.':'No hourly rate configured for this room type.'):'Choose a room below to see its hourly rate.';
    }
    function render(){
        const short=config.walkin&&type.value==='short';
        if(!config.walkin)type.value='overnight';
        if(previousType!==type.value){if(short)overnight=[ci.value,co.value];else{ci.value=overnight[0];co.value=overnight[1];}previousType=type.value;}
        root.querySelectorAll('[data-short-field]').forEach(el=>el.hidden=!short);
        document.querySelectorAll('[data-overnight-dates]').forEach(el=>el.hidden=short);
        if(hours){hours.required=short;hours.disabled=!short;}
        ci.required=co.required=!short;co.disabled=short;if(short)ci.value=today();
        root.querySelectorAll('[data-stay-hours]').forEach(button=>button.setAttribute('aria-pressed',String(Number(hours?.value)===Number(button.dataset.stayHours))));
        hourlyInfo();
    }
    function status(text,state='idle'){output.textContent=text;root.dataset.quoteState=state;output.setAttribute('aria-busy',String(state==='loading'));}
    function invalidate(){
        window.reservaStayValid=false;window.reservaStayQuote=null;details.hidden=true;retry.hidden=true;
        retry.textContent='Retry';delete root.dataset.quoteError;
        if(byId('btnNext'))byId('btnNext').disabled=true;
        if(byId('mob-stay-summary'))byId('mob-stay-summary').textContent='Choose your stay details';
        summary();
        ['mob-total','sum-subtotal','sum-tax-amt','sum-total','sumRoomCost','sumDisc','sumAddons','sumTotal','inv-checkin','inv-checkout','inv-nights'].forEach(id=>{if(byId(id))byId(id).textContent='—';});
    }
    function showQuote(q){
        const format=value=>new Date(value.replace(' ','T')+'+08:00').toLocaleString('en-PH',{timeZone:'Asia/Manila',month:'short',day:'numeric',year:'numeric',hour:'numeric',minute:'2-digit'});
        const set=(id,value)=>byId(id).textContent=value;
        set('stayQuotePackage',q.billing_basis==='hourly'?q.duration_hours+'-hour short stay':q.label);set('stayQuoteStart',format(q.starts_at));set('stayQuoteEnd',format(q.ends_at));
        byId('stayNextDay').hidden=q.stay_type!=='short'||q.check_out<=q.check_in;
        const base=Number(q.room_subtotal_snapshot),discount=Number(q.discount_amount||0),extras=Number(q.addon_total||0),total=Number(q.total_amount),tax=Math.round((total-base+discount-extras)*100)/100;
        set('stayQuoteBaseLabel',q.billing_basis==='hourly'?q.label+' × '+money(q.room_rate_snapshot)+'/hour':'Room price');set('stayQuoteBase',money(base));
        set('stayQuoteDiscount','−'+money(discount));byId('stayQuoteDiscountRow').hidden=!discount;
        set('stayQuoteExtras',money(extras));set('stayQuoteTax',money(tax));byId('stayQuoteTaxRow').hidden=tax<=0;set('stayQuoteTotal',money(total));details.hidden=false;
        if(byId('mob-stay-summary'))set('mob-stay-summary',q.label+' · Checkout '+format(q.ends_at));
        if(byId('stayDurationText'))set('stayDurationText',q.label+' · Checkout '+format(q.ends_at));
    }
    const failure=(message,code,retryable=false)=>Object.assign(new Error(message),{code,retryable});
    const aborted=()=>Object.assign(new Error('Availability check cancelled.'),{name:'AbortError'});
    function retryDelay(signal){
        return new Promise((resolve,reject)=>{
            if(signal.aborted){reject(aborted());return;}
            const cancel=()=>{clearTimeout(wait);reject(aborted());};
            const wait=setTimeout(()=>{signal.removeEventListener('abort',cancel);resolve();},400);
            signal.addEventListener('abort',cancel,{once:true});
        });
    }
    async function availability(params,signal){
        // Only this read-only request is retried. Booking/payment submissions are never retried here.
        for(let attempt=0;attempt<2;attempt++){
            if(signal.aborted)throw aborted();
            const controller=new AbortController(),cancel=()=>controller.abort();let timedOut=false;
            signal.addEventListener('abort',cancel,{once:true});
            const timeout=setTimeout(()=>{timedOut=true;controller.abort();},12000);
            let problem;
            try{
                const response=await fetch('../includes/api_stays.php?'+params,{signal:controller.signal,credentials:'same-origin',headers:{Accept:'application/json'},cache:'no-store'});
                if(response.status===401 || (response.redirected && /\/login(?:\.php)?\/?(?:\?|$)/.test(response.url)))
                    throw failure('Your session has expired. Sign in again to check availability.','authentication_required');
                const temporary=response.status===408||response.status===429||response.status>=500;
                let data;
                const body=await response.text();
                try{data=JSON.parse(body);}
                catch(error){
                    if(controller.signal.aborted)throw error;
                    // InfinityFree can answer with its browser-check HTML before PHP runs.
                    // Recognize it as data; never execute returned scripts or alter verification cookies.
                    if(/<script\b[^>]*\bsrc\s*=\s*["']\/aes\.js(?:\?[^"']*)?["']/i.test(body)&&body.includes('__test'))
                        throw failure('Browser verification is required before availability can be checked. Reload this page in a normal browser tab. Your dates are still selected.','hosting_verification');
                    throw failure('The booking service returned an unexpected response. Your dates are still selected. Please try again.','invalid_response',temporary||response.ok);
                }
                if(!response.ok)throw failure(typeof data?.error==='string'?data.error:'The booking service could not check this stay. Please try again.','http_'+response.status,temporary);
                if(!Array.isArray(data?.rooms))throw failure('The booking service returned an unexpected response. Your dates are still selected. Please try again.','invalid_response',true);
                return data;
            }catch(error){
                if(signal.aborted)throw aborted();
                problem=timedOut?failure('The availability check took too long. Your dates are still selected. Please try again.','timeout',true)
                    :error instanceof TypeError?failure('Could not connect to the booking service. Check your connection and try again.','network',true):error;
            }finally{clearTimeout(timeout);signal.removeEventListener('abort',cancel);}
            if(attempt===0&&problem.retryable){status('Connection interrupted. Checking availability again…','loading');await retryDelay(signal);}
            else throw problem;
        }
    }
    async function check(){
        render();request?.abort();request=new AbortController();const version=++generation;invalidate();
        const short=type.value==='short';
        if(short&&(!hours.value||!hours.validity.valid)){status('Choose a whole-hour duration from 1 to 24 hours.','error');return;}
        if(!ci.value||(!short&&!co.value)){status('Choose check-in and check-out dates to check availability.');return;}
        const params=new URLSearchParams({stay_type:type.value,room_id:String(config.walkin?0:config.roomId),check_in:ci.value,check_out:co.value,duration_hours:hours?.value||''});
        params.set('discount_type',form.querySelector('[name=discount_type]:checked')?.value||'none');params.set('promo_code',form.querySelector('[name=promo_code]')?.value||'');
        form.querySelectorAll('[name="addons[]"]:checked').forEach(el=>{params.append('addons[]',el.value);params.set('addon_qty['+el.value+']',byId('qty_'+el.value)?.value||'1');});
        status('Checking room availability…','loading');
        try{
            const data=await availability(params,request.signal);
            if(version!==generation)return;
            if(config.walkin){
                for(const r of data.rooms){
                    const radio=byId('room_radio_'+r.id),label=byId('room_label_'+r.id),card=byId('room_card_'+r.id);if(!radio||!label)continue;
                    radio.disabled=!r.available;label.dataset.isReady=r.available?'1':'0';card?.classList.toggle('is-disabled',!r.available);if(!r.available&&radio.checked)radio.checked=false;
                    const badge=byId('badge_'+r.id),reason=byId('reason_'+r.id);if(badge){badge.textContent=r.available?'AVAILABLE':'UNAVAILABLE';badge.className='room-status-badge '+(r.available?'badge-vacant':'badge-occupied');}if(reason)reason.textContent=r.message;
                    const price=label.querySelector('.room-card-price');if(price)price.textContent=r.quote?money(r.quote.room_subtotal_snapshot)+' / '+(short?r.quote.label:'stay'):'Hourly rate not configured';
                }
                if(typeof filterRooms==='function')filterRooms();hourlyInfo();
            }
            const result=data.rooms.find(r=>r.id===selectedRoom());
            if(!result){status(config.walkin?'Choose an available room below to see its exact checkout and total.':'This room could not be found. Please choose another room.');summary();return;}
            if(!result.available||!result.quote)throw failure(result.message||'This time is unavailable. Choose another time or room.','stay_unavailable');
            showQuote(result.quote);if(short)co.value=result.quote.check_out;
            window.reservaStayQuote=result.quote;window.reservaStayValid=true;
            if(short)byId('stayHourlyRateInfo').textContent=money(result.quote.room_rate_snapshot)+' / hour · rate set by admin';summary();
            status('Available for your selected stay.','ready');if(byId('btnNext'))byId('btnNext').disabled=false;
        }catch(error){
            if(error.name==='AbortError'||version!==generation)return;
            invalidate();root.dataset.quoteError=error.code||'unexpected_error';
            status(error.code?error.message:'The booking service could not check this stay. Please try again.','error');
            retry.textContent=error.code==='authentication_required'?'Sign in again':error.code==='hosting_verification'&&!config.walkin?'Reload page':'Retry';retry.hidden=error.code==='stay_unavailable';
        }
    }
    function schedule(){request?.abort();generation++;clearTimeout(timer);render();invalidate();status('Updating your stay…','loading');timer=setTimeout(check,250);}
    root.addEventListener('change',event=>{if(event.target===hours)return;if(event.target.name==='stay_choice')type.value=event.target.value;schedule();});
    root.addEventListener('input',event=>{if(event.target===hours)schedule();});
    root.querySelectorAll('[data-stay-hours]').forEach(button=>button.addEventListener('click',()=>{hours.value=button.dataset.stayHours;hours.dispatchEvent(new Event('input',{bubbles:true}));}));
    ci.addEventListener('change',schedule);co.addEventListener('change',schedule);form.querySelectorAll('[name=room_id]').forEach(el=>el.addEventListener('change',schedule));
    form.addEventListener('change',event=>{if(event.target.matches('[name=discount_type],[name="addons[]"],[name^=addon_qty]'))schedule();});
    form.addEventListener('input',event=>{if(event.target.matches('[name^=addon_qty]'))schedule();});
    form.addEventListener('submit',event=>{if(!window.reservaStayValid){event.preventDefault();event.stopImmediatePropagation();status('Check availability before confirming this booking.','error');output.scrollIntoView({block:'center'});clearTimeout(timer);check();}},true);
    retry.addEventListener('click',()=>{
        if(root.dataset.quoteError==='authentication_required'){window.location.reload();return;}
        if(root.dataset.quoteError==='hosting_verification'&&!config.walkin){
            // Normal, user-initiated navigation lets the host verify the browser.
            // Retain only the selected dates; never resubmit booking or payment data.
            const page=new URL(window.location.href);page.searchParams.set('check_in',ci.value);page.searchParams.set('check_out',co.value);
            window.location.assign(page.href);return;
        }
        clearTimeout(timer);check();
    });window.reservaCheckStay=schedule;render();schedule();
})();
