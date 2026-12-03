(() => {
  const pinInput = document.querySelector('[data-pin-lookup]');
  const dialog = document.getElementById('pinAreaPicker');
  if (!pinInput || !dialog) return;

  const status = document.getElementById(pinInput.getAttribute('aria-describedby'));
  const chooseButton = document.querySelector('[data-choose-pin-area]');
  const pinNumber = document.getElementById('pinAreaNumber');
  const region = document.getElementById('pinAreaRegion');
  const options = document.getElementById('pinAreaOptions');
  const closeButton = document.getElementById('pinAreaClose');
  const manualButton = document.getElementById('pinAreaManual');
  const fields = ['area_from', 'city_district', 'client_state'].map(name => pinInput.form.elements.namedItem(name));
  const [areaInput] = fields;
  const initialHint = status.textContent;
  let lookupPin = '';
  let requestId = 0;
  let candidates = [];
  let filledValues = /^\d{6}$/.test(pinInput.value) ? fields.map(field => field.value) : [];

  const fillAddress = ({ area, district, state }, onlyEmpty = false) => {
    filledValues = [area, district, state].map((value, index) => {
      const field = fields[index];
      if (!onlyEmpty || !field.value.trim()) field.value = value;
      return field.value;
    });
    status.textContent = 'Area details filled from PIN code.';
    chooseButton.textContent = 'Change area';
  };

  const showAreas = () => {
    if (candidates.length < 2 || dialog.open) return;
    pinNumber.textContent = lookupPin;
    const regions = candidates.map(({ district, state }) => [...new Set([district, state].filter(Boolean))].join(', '));
    const sharedRegion = regions.every(label => label === regions[0]) ? regions[0] : '';
    region.textContent = sharedRegion;
    region.hidden = !sharedRegion;
    options.replaceChildren(...candidates.map((location, index) => {
      const item = document.createElement('li');
      const button = document.createElement('button');
      button.type = 'button';
      const label = document.createElement('span');
      label.className = 'pin-area-option-label';
      const name = document.createElement('span');
      name.textContent = location.area;
      label.append(name);
      if (location.area === areaInput.value) button.setAttribute('aria-current', 'true');
      const locationRegion = regions[index];
      if (!sharedRegion && locationRegion) {
        const detail = document.createElement('small');
        detail.textContent = locationRegion;
        label.append(detail);
      }
      button.append(label);
      button.addEventListener('click', () => {
        fillAddress(location);
        dialog.close();
        areaInput.focus();
      });
      item.append(button);
      return item;
    }));
    dialog.showModal();
    (options.querySelector('[aria-current]') || options.querySelector('button')).focus();
  };

  chooseButton.addEventListener('click', showAreas);
  closeButton.addEventListener('click', () => dialog.close());
  manualButton.addEventListener('click', () => {
    dialog.close();
    areaInput.focus();
  });

  const lookup = async (fromInput = false) => {
    const pin = pinInput.value.replace(/\D/g, '').slice(0, 6);
    pinInput.value = pin;
    if (pin === lookupPin) return;
    lookupPin = pin;
    const currentRequest = ++requestId;
    candidates = [];
    chooseButton.hidden = true;
    if (dialog.open) dialog.close();
    if (fromInput) {
      fields.forEach((field, index) => {
        if (field.value === filledValues[index]) field.value = '';
      });
      filledValues = [];
    }
    if (pin.length !== 6) {
      status.textContent = initialHint;
      return;
    }

    status.textContent = 'Looking up areas…';
    try {
      const response = await fetch(pinInput.dataset.pinLookup + '?pin=' + encodeURIComponent(pin), {
        headers: { Accept: 'application/json' },
        cache: 'no-store'
      });
      const data = await response.json();
      if (currentRequest !== requestId || pinInput.value !== pin) return;
      if (!response.ok || !data.ok || !data.areas?.length) {
        status.textContent = data.error || 'No area found. Enter the address manually.';
        return;
      }

      candidates = data.areas.map(area => ({
        area,
        district: data.locations?.[area]?.district || data.district || '',
        state: data.locations?.[area]?.state || data.state || ''
      }));
      if (candidates.length === 1) {
        if (!areaInput.value.trim() || areaInput.value.trim() === candidates[0].area) {
          fillAddress(candidates[0], true);
        } else {
          status.textContent = 'Using the area entered below.';
        }
        return;
      }

      const hasArea = Boolean(areaInput.value.trim());
      chooseButton.textContent = hasArea ? 'Change area' : 'Choose an area';
      chooseButton.hidden = false;
      status.textContent = `${candidates.length} areas found for this PIN code.`;
      if (fromInput) showAreas();
    } catch {
      if (currentRequest !== requestId || pinInput.value !== pin) return;
      status.textContent = 'PIN lookup is unavailable. Enter the address manually.';
    }
  };

  pinInput.addEventListener('input', () => lookup(true));
  lookup();
})();
