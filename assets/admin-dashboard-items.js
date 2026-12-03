(() => {
  'use strict';

  const root = document.querySelector('[data-admin-dashboard-items]');
  const dialog = document.querySelector('[data-dashboard-dialog]');
  if (!root || !dialog) return;

  const addButton = document.querySelector('[data-dashboard-add]');
  const customizeButton = document.querySelector('[data-dashboard-customize]');
  const feedback = document.querySelector('[data-dashboard-feedback]');
  const status = document.querySelector('[data-dashboard-status]');
  const undoButton = document.querySelector('[data-dashboard-undo]');
  const retryButton = document.querySelector('[data-dashboard-retry]');
  const emptyMessage = document.querySelector('[data-dashboard-empty-message]');
  const form = dialog.querySelector('form');
  const fields = form.elements;
  const title = dialog.querySelector('h2');
  const applyButton = dialog.querySelector('[data-dashboard-apply]');
  const removeButton = dialog.querySelector('[data-dashboard-remove]');
  const resetButton = dialog.querySelector('[data-dashboard-reset]');
  const desktop = window.matchMedia('(min-width: 1024px)');
  const wide = window.matchMedia('(min-width: 1280px)');
  const narrow = window.matchMedia('(max-width: 640px)');
  const groupSelector = '[data-dashboard-group]';
  const itemSelector = '[data-dashboard-item]';
  const itemKey = item => item.dataset.dashboardItem;
  const itemLabel = item => item.dataset.dashboardLabel;
  const groupKey = group => group.dataset.dashboardGroup;
  const items = new Map(Array.from(root.querySelectorAll(itemSelector), item => [itemKey(item), item]));
  const groups = new Map([root, ...root.querySelectorAll(groupSelector)].map(group => [groupKey(group), group]));
  const groupLabels = {
    top: 'Today and availability', hero: 'Welcome and payments', pulse: 'Booking counts',
    calendar: 'Availability calendar', brief: 'Attention and next event',
    filters: 'Financial year filters', stats: 'Key figures', analysis: 'Booking and monthly analysis',
    month: 'Month summary', fy_status: 'Financial year status', actions: 'Quick actions',
    bookings: 'Bookings and payments',
  };
  for (const [key, group] of groups) {
    if (groupLabels[key]) group.dataset.dashboardGroupLabel = groupLabels[key];
  }

  const section = item => itemKey(item).startsWith('section.');
  const children = group => Array.from(group.children).filter(child => child.matches(itemSelector));
  const visible = item => !item.closest('[hidden],[data-dashboard-empty]');
  const layouts = {};
  const spans = {quarter: 3, third: 4, half: 6, wide: 8, full: 12};
  const heights = {short: '56px', normal: '96px', tall: '170px'};
  const alignments = {left: 'start', center: 'center', right: 'end', stretch: 'stretch'};
  const settings = ['width', 'height', 'align'];
  let mode = 'add';
  let ready = false;
  let lastUndo;
  let retry;
  let saving = false;
  let version = 0;
  let savedVersion = 0;
  let floatingItem;
  let floatingTimer;
  let dragItem;
  let marker;
  let resetPending = false;

  function snapshot() {
    return {
      item_order: Object.fromEntries(Array.from(groups, ([key, group]) => [key, children(group).map(itemKey)])),
      item_location: Object.fromEntries(Array.from(items, ([key, item]) => [key, groupKey(item.parentElement)])),
      item_hidden: Array.from(items.values()).filter(item => item.hidden).map(itemKey),
      item_layout: Object.fromEntries(Object.entries(layouts).map(([key, layout]) => [key, {...layout}])),
    };
  }

  const defaults = snapshot();

  const canPlace = (item, group) => group && !item.contains(group) && (!section(item) || group === root);
  const canOffer = (item, group) => canPlace(item, group) && !group.closest('[hidden]');

  function applyPreferences(preferences) {
    const locations = preferences.item_location || {};
    for (const [key, item] of items) {
      if (groupKey(item.parentElement) !== (locations[key] || defaults.item_location[key])) {
        root.append(item);
      }
    }
    for (const [key, item] of items) {
      const group = groups.get(locations[key] || defaults.item_location[key]);
      if (canPlace(item, group) && item.parentElement !== group) group.append(item);
    }
    for (const [name, order] of Object.entries(preferences.item_order || {})) {
      const group = groups.get(name);
      for (const key of order) {
        const item = items.get(key);
        if (item?.parentElement === group) group.append(item);
      }
    }
    const hidden = new Set(preferences.item_hidden || defaults.item_hidden);
    for (const [key, item] of items) item.hidden = hidden.has(key);
    for (const key of Object.keys(layouts)) delete layouts[key];
    Object.assign(layouts, preferences.item_layout);
    refresh();
  }

  function defaultSpan(item, group) {
    switch (group) {
      case 'top': return desktop.matches && children(item.parentElement).filter(visible).length > 1 ? itemKey(item) === 'overview.hero' ? 7 : 5 : 12;
      case 'pulse': return 4;
      case 'brief': return narrow.matches ? 12 : 4;
      case 'filters': return narrow.matches ? 12 : itemKey(item) === 'filters.title' ? 4 : 8;
      case 'stats': return wide.matches ? 2 : narrow.matches ? 6 : 4;
      case 'actions': return narrow.matches ? 12 : desktop.matches ? 3 : 6;
      case 'analysis': {
        const key = itemKey(item);
        if (!desktop.matches || !['analysis.chart', 'analysis.month'].includes(key)) return 12;
        const pairedKey = key === 'analysis.chart' ? 'analysis.month' : 'analysis.chart';
        return children(item.parentElement).some(peer => visible(peer) && itemKey(peer) === pairedKey)
          ? (key === 'analysis.chart' ? 7 : 5)
          : 12;
      }
      case 'month': return 6;
      case 'fy_status': return 12;
      case 'workspace': return !section(item) && !narrow.matches && item.matches('.dash-stat, a') ? 4 : 12;
      default: return 12;
    }
  }

  function layoutItems() {
    for (const [key, item] of items) {
      const group = groupKey(item.parentElement);
      const changedGroup = group !== defaults.item_location[key];
      const {width, height, align} = layouts[key] || {};
      item.toggleAttribute('data-dashboard-relocated', changedGroup);
      item.style.gridRow = '';
      item.style.gridColumn = group === 'hero' ? '' : 'span ' + (spans[width] || defaultSpan(item, group));
      item.style.width = group === 'hero' && width ? spans[width] / 12 * 100 + '%' : '';
      item.style.minHeight = heights[height] || '';
      item.style.justifySelf = alignments[align] || '';
    }

    const heroItems = children(groups.get('hero')).filter(item => !item.hidden && !item.hasAttribute('data-dashboard-empty'));
    const slots = narrow.matches
      ? [['1', '1 / -1'], ['2', '1 / -1'], ['3', '1 / -1'], ['4', '1 / -1']]
      : [['1', '1 / -1'], ['2', '1'], ['2', '2'], ['3', '1 / -1']];
    heroItems.forEach((item, index) => {
      const [row, column] = slots[index] || [String(index + (narrow.matches ? 1 : 0)), '1 / -1'];
      item.style.gridRow = row;
      item.style.gridColumn = column;
    });
  }

  function refresh() {
    const containers = Array.from(root.querySelectorAll(groupSelector)).reverse();
    for (const group of containers) {
      const empty = !children(group).some(item => !item.hidden && !item.hasAttribute('data-dashboard-empty'));
      group.toggleAttribute('data-dashboard-empty', empty);
    }
    emptyMessage.hidden = children(root).some(visible);
    layoutItems();
    if (!floatingItem || !visible(floatingItem)) hideFloating();
    else positionFloating();
  }

  function showStatus(message, retryAction) {
    retry = retryAction;
    status.textContent = message;
    undoButton.hidden = !lastUndo;
    retryButton.hidden = !retryAction;
    feedback.hidden = !message;
  }

  async function save() {
    if (saving || !ready) return;
    saving = true;
    showStatus('Saving layout…');
    try {
      while (savedVersion < version) {
        const pending = version;
        const response = await fetch(root.dataset.preferencesUrl, {
          method: 'POST',
          headers: {'Content-Type': 'application/json', 'Accept': 'application/json'},
          body: JSON.stringify({...snapshot(), csrf_token: root.dataset.csrf}),
          keepalive: true,
        });
        if (!response.ok || !(await response.json()).ok) throw new Error('Save failed.');
        savedVersion = pending;
      }
      showStatus('Layout saved.');
    } catch {
      showStatus('Layout could not be saved.', save);
    } finally {
      saving = false;
    }
  }

  function commit(previous) {
    lastUndo = previous;
    version++;
    refresh();
    save();
  }

  function options(select, entries) {
    select.replaceChildren(...entries.map(([value, label]) => new Option(label, value)));
  }

  function setPosition(item, destination, keepPosition = false) {
    const others = children(destination).filter(other => other !== item && !other.hidden && !other.hasAttribute('data-dashboard-empty'));
    options(fields.position, [
      ['end', 'At the end'],
      ...others.map(other => [itemKey(other), 'Before ' + itemLabel(other)]),
    ]);
    if (keepPosition) {
      const next = others.find(other => item.compareDocumentPosition(other) & Node.DOCUMENT_POSITION_FOLLOWING);
      fields.position.value = next ? itemKey(next) : 'end';
    }
  }

  function selected() {
    return items.get(fields.block.value);
  }

  function setDestinations(item, preferCurrent) {
    const available = Array.from(groups.values()).filter(group => canOffer(item, group));
    options(fields.destination, available.map(group => [groupKey(group), group.dataset.dashboardGroupLabel]));
    const current = item.parentElement;
    const initial = available.includes(current) ? current : root;
    fields.destination.value = groupKey(initial);
    setPosition(item, initial, preferCurrent && initial === current);
  }

  function setBlockFields() {
    const item = selected();
    const editing = mode === 'edit';
    const enabled = Boolean(item);
    fields.destination.disabled = !enabled;
    fields.position.disabled = !enabled;
    applyButton.disabled = !enabled;
    removeButton.hidden = !editing || !enabled;
    if (!item) {
      options(fields.destination, [['', 'No blocks available']]);
      options(fields.position, []);
      return;
    }
    setDestinations(item, editing);
    const layout = layouts[itemKey(item)] || {};
    for (const name of settings) fields[name].value = layout[name] || '';
  }

  function openDialog(item) {
    if (!ready) return;
    hideFloating();
    resetPending = false;
    resetButton.textContent = 'Reset layout';
    mode = item ? 'edit' : 'add';
    title.textContent = item ? 'Block options' : 'Add block';
    applyButton.textContent = item ? 'Apply changes' : 'Add block';
    dialog.querySelector('[data-dashboard-dimensions]').hidden = !item;

    const catalog = Array.from(items.values()).filter(node => item ? visible(node) : node.hidden);
    const entries = catalog.map(node => [itemKey(node), itemLabel(node)]);
    options(fields.block, entries.length ? entries : [['', 'All blocks are on the dashboard']]);
    if (item) fields.block.value = itemKey(item);
    setBlockFields();
    dialog.showModal();
    fields.block.focus();
  }

  fields.block.addEventListener('change', setBlockFields);
  fields.destination.addEventListener('change', () => setPosition(selected(), groups.get(fields.destination.value)));
  dialog.querySelector('[data-dashboard-close]').addEventListener('click', () => dialog.close());
  addButton.addEventListener('click', () => openDialog());

  form.addEventListener('submit', event => {
    event.preventDefault();
    const item = selected();
    const destination = groups.get(fields.destination.value);
    if (!item || !canOffer(item, destination)) return;
    const previous = snapshot();
    const before = items.get(fields.position.value);
    destination.insertBefore(item, before?.parentElement === destination ? before : null);
    if (mode === 'edit') {
      const layout = Object.fromEntries(settings.map(name => [name, fields[name].value]).filter(([, value]) => value));
      layouts[itemKey(item)] = layout;
    }
    item.hidden = false;
    dialog.close();
    commit(previous);
    item.scrollIntoView({block: 'nearest'});
  });

  removeButton.addEventListener('click', () => {
    const item = selected();
    if (!item) return;
    const previous = snapshot();
    item.hidden = true;
    dialog.close();
    commit(previous);
    addButton.focus();
  });

  resetButton.addEventListener('click', () => {
    if (!resetPending) {
      resetPending = true;
      resetButton.textContent = 'Confirm reset';
      return;
    }
    const previous = snapshot();
    applyPreferences(defaults);
    dialog.close();
    commit(previous);
  });

  undoButton.addEventListener('click', () => {
    if (!lastUndo) return;
    applyPreferences(lastUndo);
    lastUndo = undefined;
    version++;
    save();
  });
  retryButton.addEventListener('click', () => retry?.());

  function controls(className) {
    const toolbar = document.createElement('div');
    toolbar.className = 'dashboard-block-controls ' + className;
    const grip = document.createElement('button');
    grip.type = 'button';
    grip.textContent = '⠿';
    grip.draggable = true;
    grip.dataset.dashboardGrip = '';
    const edit = document.createElement('button');
    edit.type = 'button';
    edit.textContent = '⋯';
    edit.dataset.dashboardEdit = '';
    toolbar.append(grip, edit);
    return toolbar;
  }

  function labelControls(toolbar, item) {
    toolbar.dataset.dashboardControls = itemKey(item);
    const name = itemLabel(item);
    toolbar.firstElementChild.title = 'Drag to move ' + name;
    toolbar.firstElementChild.setAttribute('aria-label', 'Move ' + name);
    toolbar.lastElementChild.title = 'Options for ' + name;
    toolbar.lastElementChild.setAttribute('aria-label', 'Options for ' + name);
  }

  const floating = controls('dashboard-floating-controls');
  floating.hidden = true;
  root.append(floating);

  function hideFloating() {
    clearTimeout(floatingTimer);
    floating.hidden = true;
    floatingItem = undefined;
  }

  function positionFloating() {
    const rect = floatingItem.getBoundingClientRect();
    if (rect.bottom <= 0 || rect.top >= innerHeight) {
      hideFloating();
      return;
    }
    const left = Math.max(4, Math.min(innerWidth - floating.offsetWidth - 4, rect.right - floating.offsetWidth - 4));
    floating.style.transform = `translate(${left}px, ${Math.max(4, rect.top + 4)}px)`;
  }

  function showFloating(item) {
    clearTimeout(floatingTimer);
    if (!ready || (customizeButton && !root.hasAttribute('data-dashboard-editing')) || dragItem || !item || section(item)) return;
    floatingItem = item;
    labelControls(floating, item);
    floating.hidden = false;
    positionFloating();
  }

  root.addEventListener('pointerover', event => {
    if (event.target.closest('[data-dashboard-controls]')) {
      clearTimeout(floatingTimer);
      return;
    }
    if (event.pointerType === 'touch') return;
    const item = event.target.closest(itemSelector);
    if (item && !section(item)) showFloating(item);
    else hideFloating();
  });

  root.addEventListener('pointerout', event => {
    if (event.relatedTarget && floating.contains(event.relatedTarget)) return;
    if (!floating.contains(document.activeElement)) {
      clearTimeout(floatingTimer);
      floatingTimer = setTimeout(hideFloating, 200);
    }
  });

  root.addEventListener('focusin', event => {
    if (!event.target.closest('[data-dashboard-controls]')) {
      showFloating(event.target.closest(itemSelector));
    }
  });

  root.addEventListener('keydown', event => {
    if (event.key === 'F10' && event.shiftKey) {
      const item = event.target.closest(itemSelector);
      if (!item) return;
      event.preventDefault();
      openDialog(item);
    }
  });

  root.addEventListener('click', event => {
    const control = event.target.closest('[data-dashboard-controls] button');
    if (!control) return;
    const item = items.get(control.parentElement.dataset.dashboardControls);
    if (item) openDialog(item);
  });

  function targetAt(element, x, y) {
    const group = section(dragItem) ? root : element.closest(groupSelector);
    if (!canOffer(dragItem, group) || dragItem.contains(element)) return;
    const siblings = children(group);
    const target = siblings.find(item => item.contains(element));
    if (!target) return {group};

    const rect = target.getBoundingClientRect();
    const horizontal = siblings.some(item => item !== target && visible(item) && Math.abs(item.getBoundingClientRect().top - rect.top) < 3);
    const before = horizontal ? x < rect.left + rect.width / 2 : y < rect.top + rect.height / 2;
    return {
      group,
      before: before ? target : target.nextElementSibling,
      mark: target,
      side: horizontal ? before ? 'left' : 'right' : before ? 'before' : 'after',
    };
  }

  function clearMarker() {
    if (marker) marker.element.classList.remove(marker.className);
    marker = undefined;
  }

  function finishDrag() {
    clearMarker();
    dragItem?.classList.remove('dashboard-dragging');
    root.classList.remove('is-dragging');
    dragItem = undefined;
    hideFloating();
  }

  root.addEventListener('dragstart', event => {
    const grip = event.target.closest('[data-dashboard-grip]');
    const item = grip && items.get(grip.parentElement.dataset.dashboardControls);
    if (!item) return;
    dragItem = item;
    event.dataTransfer.effectAllowed = 'move';
    event.dataTransfer.setData('text/plain', itemKey(item));
    event.dataTransfer.setDragImage(item, 14, 14);
    item.classList.add('dashboard-dragging');
    root.classList.add('is-dragging');
  });

  root.addEventListener('dragover', event => {
    if (!dragItem) return;
    clearMarker();
    const destination = targetAt(event.target, event.clientX, event.clientY);
    if (!destination) return;
    event.preventDefault();
    event.dataTransfer.dropEffect = 'move';
    marker = destination.mark
      ? {element: destination.mark, className: 'dashboard-drop-' + destination.side}
      : {element: destination.group, className: 'dashboard-drop-zone'};
    marker.element.classList.add(marker.className);
  });

  root.addEventListener('drop', event => {
    if (!dragItem) return;
    const destination = targetAt(event.target, event.clientX, event.clientY);
    if (!destination) return;
    event.preventDefault();
    const previous = snapshot();
    destination.group.insertBefore(dragItem, destination.before || null);
    finishDrag();
    commit(previous);
  });

  root.addEventListener('dragleave', event => {
    if (dragItem && !root.contains(event.relatedTarget)) clearMarker();
  });
  document.addEventListener('dragend', finishDrag);
  window.addEventListener('resize', () => { if (ready) refresh(); });
  window.addEventListener('scroll', () => { if (floatingItem) positionFloating(); }, true);

  customizeButton?.addEventListener('click', () => {
    const editing = root.toggleAttribute('data-dashboard-editing');
    customizeButton.setAttribute('aria-pressed', String(editing));
    customizeButton.textContent = editing ? 'Done' : 'Customize';
    if (!editing) hideFloating();
  });

  async function load() {
    showStatus('Loading layout…');
    try {
      const response = await fetch(root.dataset.preferencesUrl, {
        headers: {'Accept': 'application/json'},
        cache: 'no-store',
      });
      if (!response.ok) throw new Error('Layout unavailable.');
      const preferences = await response.json();
      if (!preferences.ok) throw new Error('Layout unavailable.');
      root.classList.add('is-editable');
      applyPreferences(preferences);
      for (const item of items.values()) {
        if (section(item)) {
          const toolbar = controls('dashboard-section-controls');
          labelControls(toolbar, item);
          item.append(toolbar);
        }
      }
      ready = true;
      if (customizeButton) customizeButton.hidden = false;
      addButton.hidden = false;
      showStatus('');
    } catch {
      showStatus('Saved layout could not be loaded.', load);
    }
  }

  load();
})();
