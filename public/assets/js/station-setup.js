(() => {
  'use strict';

  const locationForm = document.querySelector('[data-station-location]');
  if (locationForm) {
    const latitude = locationForm.elements.namedItem('latitude');
    const longitude = locationForm.elements.namedItem('longitude');
    const status = locationForm.querySelector('[data-location-status]');
    const deviceButton = locationForm.querySelector('[data-device-location]');
    const bounds = { south: 10.584854, north: 10.746484, west: 121.961241, east: 122.073730 };
    const inBounds = (lat, lng) => Number.isFinite(lat) && Number.isFinite(lng)
      && lat >= bounds.south && lat <= bounds.north && lng >= bounds.west && lng <= bounds.east;
    let map;
    let marker;
    let ring;
    const H = window.HydroLocate;
    const quality = locationForm.querySelector('[data-location-quality]');
    const barangayStatus = locationForm.querySelector('[data-barangay-status]');
    // The barangay lives on the profile form beside this one; detection fills it and the owner saves the profile.
    const profile = document.querySelector('form[action="/station-admin/settings/profile"]');
    const barangaySelect = profile?.elements.namedItem('barangay_id');
    const addressBox = profile?.elements.namedItem('address');
    let boundaries = null;
    let lookup = 0;

    // Feature [Location detection]: Station map: moves the pin and draws the accuracy circle.
    const showPin = (lat, lng, accuracy = null) => {
      if (!map) return;
      if (marker) marker.setLatLng([lat, lng]);
      else marker = window.L.circleMarker([lat, lng], { radius: 9, color: '#075985', fillColor: '#0ea5e9', fillOpacity: 1, weight: 3 }).addTo(map);
      if (ring) { ring.remove(); ring = null; }
      if (accuracy) ring = window.L.circle([lat, lng], { radius: Math.max(15, accuracy), color: '#0ea5e9', weight: 1.5, fillOpacity: 0.12, interactive: false }).addTo(map);
      if (accuracy && H) map.setView([lat, lng], H.zoomFor(accuracy), { animate: true });
      else map.panTo([lat, lng]);
    };
    const tones = { precise: ['Precise', 'bg-emerald-50 text-emerald-800 ring-emerald-100'], approximate: ['Approximate', 'bg-amber-50 text-amber-800 ring-amber-100'],
      low: ['Low accuracy', 'bg-rose-50 text-rose-800 ring-rose-100'], searching: ['Locating…', 'bg-sky-50 text-sky-800 ring-sky-100'] };
    const badge = kind => {
      if (!quality) return;
      quality.hidden = !kind;
      if (!kind) return;
      quality.className = 'inline-flex items-center gap-1.5 whitespace-nowrap rounded-md px-2.5 py-1 text-xs font-semibold ring-1 ring-inset ' + tones[kind][1];
      quality.textContent = tones[kind][0];
    };
    // Feature [Location detection]: Station pin: fills the profile barangay and an empty address from the outline and OpenStreetMap.
    // ALAB-style barangay: the bundled outline answers at once, an exact OpenStreetMap name for the pin wins.
    const detectBarangay = async (lat, lng) => {
      if (!H || !barangaySelect) return;
      const mine = ++lookup;
      const official = [...barangaySelect.options].filter(o => o.value).map(o => ({ name: o.textContent.trim(), value: o.value }));
      const tell = (text, done) => { barangayStatus.hidden = false; barangayStatus.textContent = text; barangayStatus.classList.toggle('text-water', done); barangayStatus.classList.toggle('text-muted', !done); };
      const apply = (hit, how) => {
        const changed = barangaySelect.value !== hit.value;
        barangaySelect.value = hit.value;
        tell('Barangay ' + hit.name + how + (changed ? ' Save profile to apply it.' : ' The profile already matches.'), true);
      };
      tell('Detecting the barangay…', false);
      boundaries ??= fetch(locationForm.dataset.boundaries, { credentials: 'same-origin' }).then(r => r.json()).catch(() => ({ features: [] }));
      const found = H.outline(lat, lng, (await boundaries).features || []);
      if (mine !== lookup) return;
      const fromOutline = found ? H.match([found.feature.name], official) : null;
      if (fromOutline) apply(fromOutline, found.exact ? ' detected from the map.' : ' (nearest, about ' + found.metres + ' m from its mapped edge).');
      else tell('No Hamtic barangay found at this pin. Choose it on the profile form.', false);
      try {
        const response = await fetch(locationForm.dataset.reverse + '?' + new URLSearchParams({ lat: lat.toFixed(7), lng: lng.toFixed(7) }), { credentials: 'same-origin', headers: { Accept: 'application/json' } });
        const body = await response.json();
        if (mine !== lookup || !body.ok) return;
        const hit = H.match(body.data.areas || [], official);
        if (hit && (hit.exact || !fromOutline)) apply(hit, ' detected from OpenStreetMap.');
        // An empty station address gets "Street, Barangay, Hamtic, Antique" from the same lookup.
        const name = hit?.name || fromOutline?.name;
        if (addressBox && addressBox.value.trim() === '' && name) addressBox.value = [body.data.street, name, 'Hamtic, Antique'].filter(Boolean).join(', ');
      } catch { /* the outline answer stays */ }
    };
    // Feature [Location detection]: Station pin chosen by click, drag, typing or GPS: updates the fields and detects the barangay.
    const choosePin = (lat, lng, accuracy = null) => {
      if (!inBounds(lat, lng)) {
        status.textContent = 'Choose a location within the Hamtic coordinate bounds.';
        return false;
      }
      latitude.value = lat.toFixed(6);
      longitude.value = lng.toFixed(6);
      latitude.setCustomValidity('');
      longitude.setCustomValidity('');
      showPin(lat, lng, accuracy);
      if (accuracy === null) badge(null);
      status.textContent = 'Pin selected. Save location to apply this change.';
      detectBarangay(lat, lng);
      return true;
    };

    if (window.L) {
      const savedLat = latitude.value.trim() === '' ? NaN : Number(latitude.value);
      const savedLng = longitude.value.trim() === '' ? NaN : Number(longitude.value);
      const hasPin = inBounds(savedLat, savedLng);
      map = window.L.map(locationForm.querySelector('[data-station-map]')).setView(
        hasPin ? [savedLat, savedLng] : [(bounds.south + bounds.north) / 2, (bounds.west + bounds.east) / 2],
        hasPin ? 16 : 12
      );
      window.L.tileLayer('https://tile.openstreetmap.org/{z}/{x}/{y}.png', {
        maxZoom: 19,
        referrerPolicy: 'strict-origin-when-cross-origin',
        attribution: '&copy; <a href="https://www.openstreetmap.org/copyright">OpenStreetMap</a> contributors',
      }).addTo(map);
      map.on('click', event => choosePin(event.latlng.lat, event.latlng.lng));
      if (hasPin) showPin(savedLat, savedLng);
      status.textContent = hasPin ? 'Current saved pin shown. Choose a point to change it.' : 'Choose a map point or enter coordinates below.';
      // A saved pin with no barangay on the profile (older stations) gets one suggested straight away.
      if (hasPin && barangaySelect && barangaySelect.value === '') detectBarangay(savedLat, savedLng);
    } else {
      status.textContent = 'The map is unavailable. Enter latitude and longitude below.';
    }

    for (const input of [latitude, longitude]) {
      input.addEventListener('input', () => {
        latitude.setCustomValidity('');
        longitude.setCustomValidity('');
        if (latitude.value.trim() === '' || longitude.value.trim() === '') return;
        const lat = Number(latitude.value);
        const lng = Number(longitude.value);
        if (!inBounds(lat, lng)) {
          status.textContent = 'Enter coordinates within the Hamtic coordinate bounds.';
          input.setCustomValidity('Enter coordinates within the Hamtic coordinate bounds.');
          return;
        }
        showPin(lat, lng);
        status.textContent = 'Coordinates entered. Save location to apply this change.';
        detectBarangay(lat, lng);
      });
    }
    if (!navigator.geolocation || !H) {
      deviceButton.disabled = true;
      deviceButton.title = 'Device location is unavailable. Enter coordinates manually.';
    } else {
      // ALAB-style: fresh high-accuracy fixes for 15 s, best one wins (inside Hamtic first), stop early at 20 m.
      deviceButton.addEventListener('click', () => {
        deviceButton.disabled = true;
        badge('searching');
        status.textContent = 'Finding the station location… stay still, outdoors or near a window if you can.';
        H.watchBest({
          inside: inBounds,
          onFix: position => {
            showPin(position.coords.latitude, position.coords.longitude, position.coords.accuracy);
            status.textContent = 'Improving accuracy… ±' + Math.round(position.coords.accuracy) + ' m';
          },
          onDone: (best, error) => {
            deviceButton.disabled = false;
            if (!best) {
              badge(null);
              status.textContent = error && error.code === 1 ? 'Location permission is off. Allow location for this site, or choose a map point.'
                : 'Device location is unavailable. Choose a map point or enter coordinates manually.';
              return;
            }
            const { latitude: lat, longitude: lng, accuracy } = best.coords;
            if (!choosePin(lat, lng, accuracy)) {
              badge(null);
              status.textContent = 'This device reports a point outside Hamtic (±' + Math.round(accuracy) + ' m). Computers often guess from Wi-Fi; use a phone or choose a map point.';
              return;
            }
            badge(H.grade(accuracy));
            if (accuracy > 50) status.textContent += ' Location is approximate (±' + Math.round(accuracy) + ' m): move the pin to the exact spot if needed.';
          },
        });
      });
    }
  }

  const feeForm = document.querySelector('[data-fee-form]');
  if (feeForm) {
    const bands = feeForm.querySelector('[data-fee-bands]');
    const renumber = () => {
      bands.querySelectorAll('[data-fee-band]').forEach((band, index) => {
        band.querySelectorAll('[name]').forEach(control => {
          control.name = control.name.replace(/^bands\[\d+\]/, `bands[${index}]`);
          control.id = control.name;
          const label = control.closest('div')?.querySelector('label');
          if (label) label.htmlFor = control.id;
        });
      });
    };
    feeForm.querySelector('[data-add-fee-band]').addEventListener('click', () => {
      const band = document.createElement('fieldset');
      band.dataset.feeBand = '';
      band.className = 'grid gap-3 rounded-lg border border-line p-4 sm:grid-cols-2 lg:grid-cols-5';
      const legend = document.createElement('legend');
      legend.className = 'px-1 text-sm font-bold';
      legend.textContent = 'Distance band';
      band.append(legend);
      for (const [key, text] of [['min_km', 'Minimum km'], ['min_inclusive', 'Include minimum'], ['max_km', 'Maximum km'], ['max_inclusive', 'Include maximum'], ['fee', 'Fee (PHP)']]) {
        const container = document.createElement('div');
        const label = document.createElement('label');
        label.className = 'label';
        label.textContent = text;
        let control;
        if (key.endsWith('inclusive')) {
          control = document.createElement('select');
          for (const [value, caption] of [['1', 'Included'], ['0', 'Excluded']]) {
            const option = document.createElement('option');
            option.value = value;
            option.textContent = caption;
            control.append(option);
          }
        } else {
          control = document.createElement('input');
          control.type = 'number';
          control.min = '0';
          control.step = key === 'fee' ? '0.01' : 'any';
          control.required = key !== 'max_km';
        }
        control.className = 'field';
        control.name = `bands[0][${key}]`;
        container.append(label, control);
        band.append(container);
      }
      const remove = document.createElement('button');
      remove.type = 'button';
      remove.className = 'btn btn-ghost';
      remove.dataset.removeFeeBand = '';
      remove.textContent = 'Remove band';
      band.append(remove);
      bands.append(band);
      renumber();
    });
    bands.addEventListener('click', event => {
      const remove = event.target.closest('[data-remove-fee-band]');
      if (!remove) return;
      remove.closest('[data-fee-band]').remove();
      renumber();
    });
  }

  document.querySelectorAll('[data-hours-window]').forEach(windowRow => {
    const enabled = windowRow.querySelector('[type="checkbox"]');
    const update = () => {
      windowRow.querySelector('[name$="[opens_at]"]').required = enabled.checked;
      windowRow.querySelector('[name$="[closes_at]"]').required = enabled.checked;
    };
    enabled.addEventListener('change', update);
    update();
  });

  // Feature [E-wallet payment]: Choose an image, then one pop-up does the rest: crop -> upload (with progress) -> done.
  // Each wallet card (GCash, Maya, GoTyme) has its own file input and form; they share one crop pop-up.
  // Browsers that read QR codes (BarcodeDetector, for example Chrome on Android) put the crop box on the code.
  const qrInputs = [...document.querySelectorAll('input[type="file"][data-crop-qr]')];
  [...new Set(qrInputs.map(each => each.dataset.cropQr))].forEach(selector => {
    const inputs = qrInputs.filter(each => each.dataset.cropQr === selector);
    const dialog = document.querySelector(selector), q = selector => dialog?.querySelector(selector);
    let input = inputs[0]; // the card being cropped
    const stage = q('[data-qr-stage]'), img = q('[data-qr-source]'), frame = q('[data-qr-box]'), status = q('[data-qr-status]'), size = q('[data-qr-size]');
    const result = q('[data-qr-result]'), bar = q('[data-qr-progress]'), percent = q('[data-qr-percent]'), errorText = q('[data-qr-error]'), title = q('[data-qr-title]');
    if (!dialog?.showModal || !stage || !img || !frame || !status || !result || !window.FormData || !window.URL?.createObjectURL) return;
    const wallet = () => input.dataset.walletName || 'QR';
    let box = null, drag = null, url = '', shown = '', busy = false, saved = false;
    const W = () => img.naturalWidth, H = () => img.naturalHeight, max = () => Math.min(W(), H());
    const clamp = (v, lo, hi) => Math.min(Math.max(v, lo), hi);
    const fit = b => { const s = clamp(b.s, Math.min(40, max()), max()); return { s, x: clamp(b.x, 0, W() - s), y: clamp(b.y, 0, H() - s) }; };
    const around = (s, cx, cy) => fit({ s, x: cx - s / 2, y: cy - s / 2 });
    const draw = () => {
      Object.assign(frame.style, { left: box.x / W() * 100 + '%', top: box.y / H() * 100 + '%', width: box.s / W() * 100 + '%', height: box.s / H() * 100 + '%' });
      if (size) size.value = String(Math.round(box.s / max() * 100));
    };
    const order = ['crop', 'upload', 'done'];
    const view = (name, heading, current = name === 'error' ? 'upload' : name) => {
      dialog.querySelectorAll('[data-qr-view]').forEach(part => { part.hidden = part.dataset.qrView !== name; });
      dialog.querySelectorAll('[data-qr-step]').forEach(item => {
        item.toggleAttribute('data-done', order.indexOf(item.dataset.qrStep) < order.indexOf(current) || name === 'done');
        if (item.dataset.qrStep === current && name !== 'done') item.setAttribute('aria-current', 'step'); else item.removeAttribute('aria-current');
      });
      if (title) title.textContent = heading;
    };
    const progress = value => {
      const v = Math.round(clamp(value, 0, 100));
      if (bar) { bar.style.width = Math.max(4, v) + '%'; bar.parentElement.setAttribute('aria-valuenow', String(v)); }
      if (percent) percent.textContent = v + '%';
    };
    const close = () => {
      if (busy) return;
      if (saved) { location.reload(); return; } // show the saved QR on the page
      dialog.close();
      input.value = ''; // choosing the same file again opens the pop-up again
    };
    const errorTitle = q('[data-qr-error-title]'), retryLabel = q('[data-qr-retry] span');
    const fail = (message, heading = 'Not saved', retry = 'Try again', step = 'upload') => {
      busy = false;
      if (errorText) errorText.textContent = message;
      if (errorTitle) errorTitle.textContent = heading;
      if (retryLabel) retryLabel.textContent = retry;
      view('error', heading === 'Not saved' ? 'Upload failed' : heading, step);
    };
    // Any image the browser can open is accepted: the crop is always sent as a PNG, so the original format and size do not matter.
    const show = src => new Promise((resolve, reject) => {
      img.onload = () => resolve(src);
      img.onerror = () => { URL.revokeObjectURL(src); reject(new Error('unreadable')); };
      img.src = src;
    });
    const open = async file => {
      try { return await show(URL.createObjectURL(file)); } catch { /* try the second decoder below */ }
      const bitmap = await createImageBitmap(file); // some files only this path reads
      const canvas = Object.assign(document.createElement('canvas'), { width: bitmap.width, height: bitmap.height });
      canvas.getContext('2d').drawImage(bitmap, 0, 0);
      const blob = await new Promise(done => canvas.toBlob(done, 'image/png'));
      if (!blob) throw new Error('unreadable');
      return show(URL.createObjectURL(blob));
    };
    inputs.forEach(each => each.addEventListener('change', async () => {
      input = each;
      dialog.querySelectorAll('[data-qr-wallet]').forEach(e => { e.textContent = wallet(); });
      const file = input.files[0];
      if (!file) return;
      const old = url;
      try {
        url = await open(file);
        if (old) URL.revokeObjectURL(old);
      } catch {
        box = null;
        input.value = '';
        fail('This file could not be opened as a picture. Take a screenshot of your ' + wallet() + ' QR and choose that screenshot.', "Can't open this file", 'Choose another', 'crop');
        if (!dialog.open) dialog.showModal();
        return;
      }
      saved = false;
      box = around(max() * 0.8, W() / 2, H() / 2);
      const canDetect = 'BarcodeDetector' in window, manual = 'Drag the box over the QR code. Use the corner dot or the slider to resize.';
      status.textContent = canDetect ? 'Looking for the QR code…' : manual;
      view('crop', 'Crop your ' + wallet() + ' QR');
      draw();
      if (!dialog.open) dialog.showModal();
      if (!canDetect) return;
      try {
        const [code] = await new window.BarcodeDetector({ formats: ['qr_code'] }).detect(img);
        if (code) { const r = code.boundingBox; box = around(Math.max(r.width, r.height) * 1.12, r.x + r.width / 2, r.y + r.height / 2); draw(); } // a little white margin helps phones scan it
        status.textContent = code ? 'QR code found. Adjust if needed, then tap "Save QR".' : manual;
      } catch { status.textContent = manual; }
    }));
    q('[data-qr-apply]')?.addEventListener('click', () => {
      if (!box || busy) return;
      const out = Math.min(Math.round(box.s), 1024), canvas = document.createElement('canvas');
      canvas.width = canvas.height = out;
      const context = canvas.getContext('2d');
      if (!context) { fail('This browser cannot crop images. Try Chrome.'); return; }
      context.fillStyle = '#fff'; // transparent PNGs become white, which every scanner reads
      context.fillRect(0, 0, out, out);
      context.drawImage(img, box.x, box.y, box.s, box.s, 0, 0, out, out);
      canvas.toBlob(blob => {
        if (!blob) { fail('The crop could not be made. Try another image.'); return; }
        if (shown) URL.revokeObjectURL(shown);
        result.src = shown = URL.createObjectURL(blob);
        busy = true;
        progress(0);
        view('upload', 'Uploading');
        const data = new FormData(input.form), started = Date.now();
        data.set('qr_image', new File([blob], 'wallet-qr.png', { type: 'image/png' }));
        if (window.crypto?.randomUUID) data.set('request_key', crypto.randomUUID()); // a retry with a new crop is a new request
        const xhr = new XMLHttpRequest();
        xhr.open('POST', input.form.action);
        xhr.setRequestHeader('Accept', 'application/json');
        xhr.upload.addEventListener('progress', event => { if (event.lengthComputable) progress(event.loaded / event.total * 90); });
        xhr.addEventListener('load', () => {
          let body = {};
          try { body = JSON.parse(xhr.responseText); } catch { /* not JSON: treated as a failure below */ }
          setTimeout(() => { // keep the upload view long enough to read
            if (xhr.status >= 200 && xhr.status < 300 && body.ok) { busy = false; saved = true; progress(100); setTimeout(() => view('done', wallet() + ' QR saved'), 250); }
            else fail(body.message || (xhr.status === 401 ? 'Your session ended. Log in again.' : 'The QR could not be saved. Please try again.'));
          }, Math.max(0, 900 - (Date.now() - started)));
        });
        xhr.addEventListener('error', () => fail('No connection. Check your internet and try again.'));
        xhr.send(data);
      }, 'image/png');
    });
    dialog.querySelectorAll('[data-qr-close]').forEach(button => button.addEventListener('click', close));
    q('[data-qr-done]')?.addEventListener('click', () => location.reload());
    q('[data-qr-retry]')?.addEventListener('click', () => { if (box) view('crop', 'Crop your ' + wallet() + ' QR'); else { dialog.close(); input.click(); } }); // no picture yet: pick another file
    dialog.addEventListener('cancel', event => { event.preventDefault(); close(); }); // Esc key
    size?.addEventListener('input', () => { if (box) { box = around(max() * Number(size.value) / 100, box.x + box.s / 2, box.y + box.s / 2); draw(); } });
    stage.addEventListener('pointerdown', event => {
      if (!box || !frame.contains(event.target)) return;
      event.preventDefault();
      stage.setPointerCapture?.(event.pointerId);
      drag = { resize: event.target.matches('[data-qr-handle]'), x: event.clientX, y: event.clientY, box: { ...box }, scale: img.clientWidth / W() || 1 };
    });
    stage.addEventListener('pointermove', event => {
      if (!drag) return;
      const dx = (event.clientX - drag.x) / drag.scale, dy = (event.clientY - drag.y) / drag.scale, b = drag.box;
      box = drag.resize ? fit({ ...b, s: Math.min(b.s + Math.max(dx, dy), W() - b.x, H() - b.y) }) : fit({ ...b, x: b.x + dx, y: b.y + dy });
      draw();
    });
    const end = () => { drag = null; };
    stage.addEventListener('pointerup', end);
    stage.addEventListener('pointercancel', end);
  });
})();
