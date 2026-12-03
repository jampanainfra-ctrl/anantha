(() => {
  const tablist = document.querySelector('.referral-tabs');
  if (!tablist) return;

  const tabs = Array.from(tablist.querySelectorAll('[role="tab"]'));
  const panelId = tab => tab.getAttribute('aria-controls');
  const activate = tab => {
    tabs.forEach(item => {
      const selected = item === tab;
      item.setAttribute('aria-selected', String(selected));
      item.tabIndex = selected ? 0 : -1;
      document.getElementById(panelId(item)).hidden = !selected;
    });
  };
  const syncLocation = () => {
    const id = location.hash.slice(1);
    const query = new URLSearchParams(location.search);
    const fallback = query.has('page') ? tabs[2] : query.has('q') || query.has('member') || query.has('codes_page') ? tabs[1] : tabs[0];
    activate(tabs.find(tab => panelId(tab) === id) || fallback);
  };
  const selectTab = tab => {
    const hash = '#' + panelId(tab);
    if (location.hash !== hash) history.pushState(null, '', hash);
    activate(tab);
  };

  tabs.forEach(tab => tab.addEventListener('click', () => selectTab(tab)));
  tablist.addEventListener('keydown', event => {
    const index = tabs.indexOf(event.target);
    if (index < 0) return;
    const positions = {
      ArrowLeft: (index + tabs.length - 1) % tabs.length,
      ArrowRight: (index + 1) % tabs.length,
      Home: 0,
      End: tabs.length - 1
    };
    if (!Object.hasOwn(positions, event.key)) return;
    event.preventDefault();
    const tab = tabs[positions[event.key]];
    selectTab(tab);
    tab.focus();
  });
  window.addEventListener('hashchange', syncLocation);
  window.addEventListener('popstate', syncLocation);
  syncLocation();

  const feedback = document.querySelector('.copy-feedback');
  let timer;
  document.querySelectorAll('[data-copy-code]').forEach(button => {
    button.addEventListener('click', async () => {
      try {
        await navigator.clipboard.writeText(button.dataset.copyCode);
        button.textContent = 'Copied';
        feedback.textContent = 'Referral code copied.';
        setTimeout(() => { button.textContent = 'Copy'; }, 1800);
      } catch {
        feedback.textContent = 'Copy unavailable. Select the code and copy it manually.';
      }
      clearTimeout(timer);
      timer = setTimeout(() => { feedback.textContent = ''; }, 3500);
    });
  });
})();
