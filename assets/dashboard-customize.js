(() => {
  'use strict';
  const root = document.querySelector('[data-dashboard-root]');
  const trigger = document.querySelector('[data-customize-toggle]');
  const panel = document.querySelector('[data-customize-panel]');
  if (!root || !trigger || !panel) return;
  const endpoint = root.dataset.preferencesUrl;
  const csrf = root.dataset.csrf;
  const widgets = () => Array.from(root.querySelectorAll(':scope > [data-dashboard-widget]'));
  const status = panel.querySelector('[data-customize-status]');
  const list = panel.querySelector('[data-customize-list]');
  let saveTimer;
  let dragging = null;
  const handleStyle = document.createElement('style');
  handleStyle.textContent = '.dashboard-widgets>[data-dashboard-widget],.client-dashboard-widgets>[data-dashboard-widget]{position:relative}.dashboard-drag-handle{position:absolute;right:10px;top:8px;z-index:5;border:1px solid #d8dfd5;border-radius:7px;background:#fff;color:#53695d;padding:3px 7px;cursor:grab;font-size:12px;line-height:1.25}.dashboard-drag-handle:active{cursor:grabbing}.dashboard-widget-dragging{opacity:.55;outline:2px dashed #c49a4b}';
  document.head.appendChild(handleStyle);

  const drawVisibility = () => {
    list.replaceChildren();
    widgets().forEach(widget => {
      const label = document.createElement('label');
      const checkbox = document.createElement('input');
      checkbox.type = 'checkbox';
      checkbox.checked = !widget.hidden;
      checkbox.dataset.widget = widget.dataset.dashboardWidget;
      label.append(checkbox, document.createTextNode(' ' + (widget.dataset.widgetLabel || widget.dataset.dashboardWidget)));
      list.appendChild(label);
    });
  };
  const apply = prefs => {
    const byName = new Map(widgets().map(widget => [widget.dataset.dashboardWidget, widget]));
    (prefs.order || []).forEach(name => { const widget = byName.get(name); if (widget) root.appendChild(widget); });
    (prefs.hidden || []).forEach(name => { const widget = byName.get(name); if (widget) widget.hidden = true; });
    byName.forEach((widget, name) => { if (!(prefs.hidden || []).includes(name)) widget.hidden = false; });
    drawVisibility();
  };
  const save = async () => {
    const current = widgets();
    const preferences = {order: current.map(widget => widget.dataset.dashboardWidget), hidden: current.filter(widget => widget.hidden).map(widget => widget.dataset.dashboardWidget), csrf_token: csrf};
    try {
      const response = await fetch(endpoint, {method:'POST',credentials:'same-origin',headers:{'Content-Type':'application/json','Accept':'application/json'},body:JSON.stringify(preferences)});
      const result = await response.json();
      if (!response.ok || !result.ok) throw new Error(result.error || 'Save failed');
      status.textContent = 'Dashboard layout saved.';
    } catch (error) {
      status.textContent = 'Could not save your layout. Check the connection and try again.';
    }
  };
  const scheduleSave = () => { clearTimeout(saveTimer); saveTimer = setTimeout(save, 250); };
  trigger.addEventListener('click', () => {
    panel.hidden = !panel.hidden;
    trigger.setAttribute('aria-expanded', String(!panel.hidden));
  });
  list.addEventListener('change', event => {
    const checkbox = event.target.closest('input[data-widget]');
    if (!checkbox) return;
    const widget = widgets().find(item => item.dataset.dashboardWidget === checkbox.dataset.widget);
    if (widget) widget.hidden = !checkbox.checked;
    scheduleSave();
  });
  root.addEventListener('dragstart', event => {
    const handle = event.target.closest('.dashboard-drag-handle');
    const widget = handle && handle.closest('[data-dashboard-widget]');
    if (!widget) { event.preventDefault(); return; }
    dragging = widget;
    widget.classList.add('dashboard-widget-dragging');
    event.dataTransfer.effectAllowed = 'move';
    event.dataTransfer.setData('text/plain', widget.dataset.dashboardWidget);
  });
  root.addEventListener('dragend', () => {
    if (dragging) dragging.classList.remove('dashboard-widget-dragging');
    dragging = null;
    scheduleSave();
  });
  root.addEventListener('dragover', event => {
    const target = event.target.closest('[data-dashboard-widget]');
    if (!dragging || !target || target === dragging) return;
    event.preventDefault();
    const rect = target.getBoundingClientRect();
    root.insertBefore(dragging, event.clientY < rect.top + rect.height / 2 ? target : target.nextSibling);
  });
  root.querySelectorAll('[data-dashboard-widget]').forEach(widget => {
    const handle = document.createElement('button');
    handle.type = 'button';
    handle.className = 'dashboard-drag-handle';
    handle.draggable = true;
    handle.title = 'Drag to reorder this widget';
    handle.setAttribute('aria-label', 'Drag to reorder ' + (widget.dataset.widgetLabel || widget.dataset.dashboardWidget));
    handle.textContent = '↕';
    widget.prepend(handle);
    handle.addEventListener('keydown', event => {
      if (!event.altKey || !['ArrowUp','ArrowDown'].includes(event.key)) return;
      event.preventDefault();
      const siblings = widgets().filter(item => !item.hidden);
      const index = siblings.indexOf(widget);
      const next = siblings[index + (event.key === 'ArrowUp' ? -1 : 1)];
      if (!next) return;
      root.insertBefore(widget, event.key === 'ArrowUp' ? next : next.nextSibling);
      scheduleSave();
    });
  });
  drawVisibility();
  fetch(endpoint, {credentials:'same-origin',headers:{'Accept':'application/json'}})
    .then(response => response.ok ? response.json() : Promise.reject())
    .then(result => {if(result.ok)apply(result);})
    .catch(() => {status.textContent = 'Layout settings could not be loaded.';});
})();
