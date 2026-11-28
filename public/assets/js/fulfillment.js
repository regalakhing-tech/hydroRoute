(() => {
    'use strict';
    // Feature [Time slots]: Builds the 5-minute time list for the chosen date and mode; taken times stay visible but disabled.
    // 5-minute slots for the form's chosen date and mode; other customers' slots stay visible but disabled.
    const slots = (form, mode) => {
        const slotSelect = form.querySelector('[data-slot-select]');
        if (!slotSelect) return;
        const day = form.querySelector('[name="date"]')?.value || '';
        let days = {}, booked = [], left = {};
        try { days = JSON.parse(slotSelect.dataset.slotDays || '{}'); booked = JSON.parse(slotSelect.dataset.booked || '[]'); left = JSON.parse(slotSelect.dataset.refills || '{}'); } catch {}
        const taken = new Set(booked), keep = slotSelect.value;
        const now = new Date(Date.now() + 8 * 3600e3).toISOString().slice(0, 16).replace('T', ' ');
        const mins = s => Number(s.slice(0, 2)) * 60 + Number(s.slice(3, 5));
        const hhmm = m => String(Math.floor(m / 60)).padStart(2, '0') + ':' + String(m % 60).padStart(2, '0');
        const label = m => ((Math.floor(m / 60) + 11) % 12 + 1) + ':' + String(m % 60).padStart(2, '0') + (m < 720 ? ' AM' : ' PM');
        const times = new Set();
        for (const [open, close, orderCut, deliveryCut] of days[day] || []) {
            const cut = mins(mode === 'pickup' ? orderCut : deliveryCut);
            for (let m = Math.ceil(mins(open) / 5) * 5; m < mins(close) && m <= cut; m += 5) if (day + ' ' + hhmm(m) > now) times.add(m);
        }
        slotSelect.replaceChildren(new Option('Choose a time', ''));
        let group = null;
        for (const m of [...times].sort((a, b) => a - b)) {
            if (!group || group.dataset.hour !== String(Math.floor(m / 60))) {
                group = document.createElement('optgroup');
                group.dataset.hour = String(Math.floor(m / 60));
                group.label = ((Math.floor(m / 60) + 11) % 12 + 1) + (m < 720 ? ' AM' : ' PM');
                slotSelect.append(group);
            }
            const isTaken = taken.has(day + 'T' + hhmm(m));
            const option = new Option(label(m) + (isTaken ? ' — taken' : ''), hhmm(m), false, hhmm(m) === keep && !isTaken);
            option.disabled = isTaken;
            group.append(option);
        }
        const refills = form.querySelector('[data-refills-left]');
        if (refills) refills.textContent = day in left ? ` ${left[day]} refill${left[day] === 1 ? '' : 's'} left on this date.` : '';
    };
    // Feature [Change the time]: Fills the "Change the time" list on the tracking page and rebuilds it when the date changes.
    // Reschedule form on tracking: same slot list for the order's own mode, rebuilt when the date changes.
    const slotForms = () => document.querySelectorAll('form[data-slot-form]:not([data-slot-ready])').forEach(form => {
        const mode = form.dataset.slotForm === 'pickup' ? 'pickup' : 'delivery';
        form.dataset.slotReady = '';
        slots(form, mode);
        form.addEventListener('change', event => { if (event.target.name === 'date') slots(form, mode); });
    });
    slotForms();
    document.addEventListener('hydro:refreshed', slotForms); // forms that arrive with a background refresh
    document.querySelectorAll('[data-fulfillment-root]').forEach(form => {
        const base = form.dataset.persist.replace(/-pickup$/, '');
        let mode = form.dataset.initialMode === 'pickup' ? 'pickup' : 'delivery';
        const controls = [...form.elements].filter(e => e.name && e.type !== 'hidden' && e.type !== 'file' && e.name !== 'fulfillment');
        const defaults = controls.map(e => ({value:e.tagName==='SELECT' ? ([...e.options].find(o=>o.defaultSelected)||e.options[0]).value : e.defaultValue,checked:e.defaultChecked}));
        const key = value => base + (value === 'pickup' ? '-pickup' : '');
        const restore = value => {
            let saved = null;
            try { saved = JSON.parse(localStorage.getItem('hamtic-ui:form:' + key(value))); } catch {}
            controls.forEach((e,i) => {
                e.value = defaults[i].value; e.checked = defaults[i].checked;
                if (!saved || typeof saved !== 'object' || !(e.name in saved)) return;
                if (e.type === 'radio' || e.type === 'checkbox') e.checked = Array.isArray(saved[e.name]) ? saved[e.name].includes(e.value) : saved[e.name] === e.value;
                else if (typeof saved[e.name] === 'string') e.value = saved[e.name];
            });
        };
        const copy = (selector,text) => { const e=form.querySelector(selector); if(e)e.textContent=text; };
        const buildSlots = () => slots(form, mode);
        const update = () => {
            const pickup = mode === 'pickup';
            form.dataset.persist=key(mode);
            form.querySelectorAll('[name="fulfillment"]').forEach(e => {e.checked=e.value===mode;});
            const address=form.querySelector('[data-delivery-address]'); address.hidden=pickup;
            address.querySelectorAll('input,select,textarea').forEach(e=>{e.disabled=pickup;e.required=!pickup;});
            form.querySelector('[data-pickup-location]').hidden=!pickup;
            copy('[data-option-title]',pickup?'2. Pickup option':'2. Delivery option');
            copy('[data-timing-question]',pickup?'When would you like to collect your order?':'When do you want your order delivered?');
            // Feature [Wait for your turn]: Replaces "ASAP" with "Wait for your turn" and plain words for delivery or pickup.
            copy('[data-asap-title]','Wait for your turn');
            copy('[data-schedule-title]',pickup?'Schedule pickup for later':'Schedule delivery for later');
            copy('[data-asap-copy]',pickup?'No need to pick a time. Collect when the station says your order is ready.':'No need to pick a time. The station delivers when your turn in line comes.');
            copy('[data-notes-title]',pickup?'4. Pickup notes (optional)':'4. Delivery notes (optional)');
            const notes=form.querySelector('[name="notes"]');
            form.querySelector('label[for="notes"]').textContent=pickup?'Instructions for station collection':'Instructions for your delivery team';
            notes.placeholder=pickup?'Let the station know about your collection.':'Look for the blue gate. Please call upon arrival.';
            copy('[data-payment-title]',pickup?'Cash on pickup':'Cash on delivery');
            copy('[data-payment-copy]',pickup?'Pay at the station when you collect your water.':'Pay when your order is delivered.');
            copy('[data-review-copy]',pickup?'Review the station location and opening hours before saving.':'Check your address before saving.');
            const scheduled=form.querySelector('[name="delivery"]:checked')?.value==='scheduled';
            form.querySelectorAll('[name="date"],[name="time"]').forEach(e=>{e.disabled=!scheduled;e.required=scheduled;});
            const select=form.querySelector('[name="address"]'),total=form.querySelector('[data-checkout-total]');
            const fee=pickup?0:(JSON.parse(select.dataset.fees||'{}')[select.value]||0);
            const php=v=>'PHP '+v.toLocaleString('en-PH',{minimumFractionDigits:2,maximumFractionDigits:2});
            copy('[data-delivery-fee]',pickup?'Free (pickup)':php(fee));
            if(total)total.textContent=php(Number(total.dataset.subtotal)+fee);
            buildSlots();
        };
        // app.js restores delivery drafts before this module; a mode is always explicit.
        if(mode==='pickup')restore(mode);
        update();
        form.addEventListener('change',event=>{
            if(event.target.name==='fulfillment') {mode=event.target.value==='pickup'?'pickup':'delivery';restore(mode);update();}
            if(event.target.name==='delivery'||event.target.name==='address')update();
            if(event.target.name==='date')buildSlots();
        });
    });
    // Feature [E-wallet payment]: With an e-wallet chosen, "Place order" first opens a pop-up with that wallet's QR, the amount,
    // the reference field and the screenshot; the pop-up's own "Place order" sends the order with them.
    document.querySelectorAll('[data-wallet-dialog]').forEach(dialog => {
        const form = dialog.closest('form'), inputs = dialog.querySelectorAll('[data-wallet-input]');
        const chosen = () => form.querySelector('[name="payment"]:checked');
        const arm = on => inputs.forEach(e => { e.required = on; e.disabled = !on; }); // not sent, and not checked, for cash orders
        const open = () => {
            const radio = chosen();
            dialog.querySelectorAll('[data-wallet-qr]').forEach(img => { img.hidden = img.dataset.walletQr !== radio.value; });
            dialog.querySelectorAll('[data-wallet-name]').forEach(e => { e.textContent = radio.dataset.walletLabel; });
            arm(true);
            if (!dialog.open) dialog.showModal();
        };
        arm(false);
        form.querySelectorAll('button[type="submit"]:not([data-wallet-submit])').forEach(button => button.addEventListener('click', event => {
            if ((chosen()?.value || 'cash') === 'cash') return;
            event.preventDefault();
            if (form.reportValidity()) open();
        }));
        dialog.addEventListener('close', () => { if (form.dataset.sent !== 'yes') arm(false); });
        dialog.querySelectorAll('[data-wallet-back]').forEach(button => button.addEventListener('click', () => dialog.close()));
        // "Save QR to phone": downloads the shown QR so a customer paying on the same phone can scan it from the gallery.
        dialog.querySelector('[data-wallet-save]')?.addEventListener('click', () => {
            const img = [...dialog.querySelectorAll('[data-wallet-qr]')].find(e => !e.hidden);
            if (!img) return;
            const type = (img.src.match(/^data:image\/(\w+)/) || [])[1] || 'png';
            const name = `${dialog.dataset.stationName || 'Station'} ${chosen()?.dataset.walletLabel || 'wallet'} QR`.replace(/[^\w -]+/g, '').trim().replace(/\s+/g, '-');
            Object.assign(document.createElement('a'), {href: img.src, download: `${name}.${type === 'jpeg' ? 'jpg' : type}`}).click();
        });
        // The "Pay PHP …" pill follows the order total as the customer changes delivery or address.
        const total = form.querySelector('[data-checkout-total]'), amount = dialog.querySelector('[data-wallet-amount]');
        if (total && amount) { const copy = () => { amount.textContent = total.textContent.replace(/^PHP\s*/, 'PHP '); }; new MutationObserver(copy).observe(total, {childList: true, characterData: true, subtree: true}); copy(); }
        if (dialog.hasAttribute('data-open') && (chosen()?.value || 'cash') !== 'cash') open(); // the server sent back a reference or screenshot error
    });
    // A chosen screenshot shows as a thumbnail with its file name.
    document.querySelectorAll('label input[type="file"]').forEach(input => {
        const card = input.closest('label'), thumb = card.querySelector('[data-file-preview]');
        if (!thumb || !window.URL?.createObjectURL) return;
        input.addEventListener('change', () => {
            const file = input.files[0];
            if (thumb.src.startsWith('blob:')) URL.revokeObjectURL(thumb.src);
            thumb.hidden = !file;
            if (file) thumb.src = URL.createObjectURL(file);
            card.querySelector('[data-file-empty]')?.toggleAttribute('hidden', !!file);
            const name = card.querySelector('[data-file-name]');
            if (name) name.textContent = file ? file.name : 'Attach payment screenshot';
        });
    });
    // Upload feedback: spinner on the submit button and the [data-uploading] animations while the form is sent.
    document.querySelectorAll('form[data-upload-form]').forEach(form => form.addEventListener('submit', event => setTimeout(() => {
        if (event.defaultPrevented) return;
        form.querySelectorAll('[data-uploading]').forEach(e => { e.hidden = false; });
        form.querySelectorAll('button[type="submit"][data-busy-label]').forEach(button => {
            const spin = document.createElement('span');
            spin.className = 'size-4 shrink-0 animate-spin rounded-full border-2 border-current border-t-transparent';
            button.replaceChildren(spin, button.dataset.busyLabel);
            button.setAttribute('aria-busy', 'true');
        });
    })));
    // Back button after an upload shows the saved page, not a frozen spinner.
    window.addEventListener('pageshow', event => { if (event.persisted && document.querySelector('form[data-upload-form]')) location.reload(); });
    // Phone screenshots are often 1-3 MB: send a JPEG of at most 1600 px instead (the server caps uploads at 2 MB).
    document.querySelectorAll('input[type="file"][data-shrink-image]').forEach(input => input.addEventListener('change', async () => {
        const file = input.files[0];
        const accepted = /^image\/(jpeg|png|webp)$/.test(file?.type || '');
        if (!file || (accepted && file.size < 400000) || !window.DataTransfer || !window.createImageBitmap) return; // other formats are converted to JPEG
        try {
            const bitmap = await createImageBitmap(file), scale = Math.min(1, 1600 / Math.max(bitmap.width, bitmap.height));
            const canvas = document.createElement('canvas');
            canvas.width = Math.round(bitmap.width * scale); canvas.height = Math.round(bitmap.height * scale);
            canvas.getContext('2d').drawImage(bitmap, 0, 0, canvas.width, canvas.height);
            const blob = await new Promise(done => canvas.toBlob(done, 'image/jpeg', 0.8));
            if (!blob || (accepted && blob.size >= file.size)) return;
            const list = new DataTransfer();
            list.items.add(new File([blob], file.name.replace(/\.\w+$/, '') + '.jpg', {type: 'image/jpeg'}));
            input.files = list.files;
        } catch { /* keep the original; the server still checks its size */ }
    }));
    document.querySelectorAll('#pickup-orders [data-search-row]').forEach(row => {
        const status=row.querySelector('[id^="pickup-status-"]');
        const update=()=>{
            const value=status.textContent.trim(); row.dataset.filterValue=value;
            row.querySelector('[data-status="Ready for pickup"]').disabled=value==='Ready for pickup'||value==='Picked up';
            row.querySelector('[data-status="Picked up"]').disabled=value!=='Ready for pickup';
            document.querySelector('[data-filter-target="pickup-orders"]')?.dispatchEvent(new Event('change',{bubbles:true}));
        };
        new MutationObserver(update).observe(status,{childList:true,subtree:true,characterData:true}); update();
    });
})();
