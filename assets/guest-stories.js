(() => {
  const viewport = document.getElementById('guestStories');
  if (!viewport) return;
  const cards = [...viewport.querySelectorAll('.guest-story')];
  const controls = document.querySelector('.guest-stories-controls');
  if (!controls) return;
  const previous = controls.querySelector('[data-story-direction="-1"]');
  const next = controls.querySelector('[data-story-direction="1"]');
  const count = controls.querySelector('.guest-stories-count');
  const reducedMotion = matchMedia('(prefers-reduced-motion: reduce)');

  function update() {
    const end = viewport.scrollWidth - viewport.clientWidth;
    controls.hidden = end < 3;
    if (controls.hidden) return;
    previous.disabled = viewport.scrollLeft < 3;
    next.disabled = viewport.scrollLeft >= end - 3;

    const bounds = viewport.getBoundingClientRect();
    const visible = cards.map((card, index) => ({index, rect: card.getBoundingClientRect()}))
      .filter(({rect}) => rect.left < bounds.right - 10 && rect.right > bounds.left + 10);
    if (!visible.length) return;
    const first = visible[0].index + 1;
    const last = visible[visible.length - 1].index + 1;
    const text = (first === last ? first : first + '\u2013' + last) + ' of ' + cards.length;
    if (count.textContent !== text) count.textContent = text;
  }

  function move(direction) {
    const gap = Number.parseFloat(getComputedStyle(viewport).columnGap) || 0;
    viewport.scrollBy({
      left: (cards[0].getBoundingClientRect().width + gap) * direction,
      behavior: reducedMotion.matches ? 'instant' : 'smooth',
    });
  }

  previous.addEventListener('click', () => move(-1));
  next.addEventListener('click', () => move(1));
  viewport.addEventListener('keydown', (event) => {
    if (event.target === viewport && (event.key === 'ArrowLeft' || event.key === 'ArrowRight')) {
      event.preventDefault();
      move(event.key === 'ArrowLeft' ? -1 : 1);
    }
  });
  viewport.addEventListener('scroll', update, {passive: true});
  new ResizeObserver(update).observe(viewport);
  update();
})();
