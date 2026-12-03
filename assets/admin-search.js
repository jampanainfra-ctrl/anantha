(() => {
  'use strict';

  const download = document.querySelector('[data-admin-download]');
  const searchUrl = (form, input) => {
    const url = new URL(form.action);
    url.search = new URLSearchParams(new FormData(form)).toString();
    const term = input.value.trim();
    if (term) url.searchParams.set(input.name, term);
    else url.searchParams.delete(input.name);
    return url;
  };

  function syncLinks(form, input, url) {
    const cleared = new URL(url);
    cleared.searchParams.delete(input.name);
    form.querySelector('.admin-search-clear').href = cleared;
    if (download) {
      const exportUrl = new URL(download.href);
      const screen = exportUrl.searchParams.get('screen');
      exportUrl.search = url.search;
      exportUrl.searchParams.set('screen', screen);
      download.href = exportUrl;
    }
  }

  for (const form of document.querySelectorAll('.admin-search')) {
    const input = form.querySelector('.admin-search-input');
    const clear = form.querySelector('.admin-search-clear');
    form.addEventListener('admin:search-updated', () => syncLinks(form, input, searchUrl(form, input)));
    const body = document.getElementById(form.dataset.searchResults || '');
    if (!body) continue;
    const bulkForm = document.getElementById(form.dataset.searchBulk || '');
    const bulkButton = document.querySelector('[data-search-bulk-action="' + form.dataset.searchBulk + '"]');
    const filterLinks = document.querySelectorAll('[data-search-for="' + form.id + '"] a[data-status]');
    let request;

    async function load() {
      if (bulkForm?.elements.list_reordered?.value === '1' &&
          !window.confirm('Discard the unsaved order? Select Update All first to save it.')) {
        input.value = new URL(location.href).searchParams.get(input.name) || '';
        return;
      }
      request?.abort();
      const current = new AbortController();
      request = current;
      const url = searchUrl(form, input);
      const ajaxUrl = new URL(url);
      ajaxUrl.searchParams.set('ajax', '1');
      body.setAttribute('aria-busy', 'true');
      try {
        const response = await fetch(ajaxUrl, {signal: current.signal, headers: {'X-Requested-With': 'fetch'}});
        if (!response.ok) throw new Error('Search failed');
        const {html, count} = await response.json();
        if (current.signal.aborted) return;
        if (typeof html !== 'string' || !Number.isInteger(count)) throw new Error('Invalid search results');
        body.innerHTML = html;
        body.closest('table').dispatchEvent(new Event('admin:rows-replaced'));
        if (bulkButton) bulkButton.hidden = count === 0;
        if (bulkForm) bulkForm.elements.back.value = url.pathname + url.search;
        for (const link of filterLinks) {
          const filterUrl = new URL(url);
          filterUrl.searchParams.set('status', link.dataset.status);
          link.href = filterUrl;
        }
        syncLinks(form, input, url);
        history.replaceState(null, '', url);
      } catch {
        if (!current.signal.aborted) location.assign(url);
      } finally {
        if (request === current) {
          request = null;
          body.removeAttribute('aria-busy');
        }
      }
    }

    form.addEventListener('submit', (event) => {
      event.preventDefault();
      load();
    });
    clear.addEventListener('click', (event) => {
      if (event.ctrlKey || event.metaKey || event.shiftKey || event.altKey) return;
      event.preventDefault();
      input.value = '';
      input.focus();
      load();
    });
    for (const link of filterLinks) {
      link.addEventListener('click', (event) => {
        if (event.ctrlKey || event.metaKey || event.shiftKey || event.altKey) return;
        event.preventDefault();
        form.elements.status.value = link.dataset.status;
        for (const item of filterLinks) {
          item.classList.toggle('on', item === link);
        }
        load();
      });
    }
  }
})();
