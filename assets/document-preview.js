(() => {
  const dialog = document.getElementById('documentPreviewDialog');
  const title = document.getElementById('documentPreviewTitle');
  const image = dialog.querySelector('img');
  const frame = dialog.querySelector('iframe');
  const footer = dialog.querySelector('footer');
  const pdfLink = footer.querySelector('a');
  const unavailable = dialog.querySelector('[role="status"]');
  let opener;

  document.addEventListener('click', (event) => {
    const link = event.target.closest('[data-preview-title]');
    if (!link || typeof dialog.showModal !== 'function' || event.ctrlKey || event.metaKey || event.shiftKey || event.altKey) return;
    event.preventDefault();
    opener = link;
    const isPdf = link.dataset.previewType === 'pdf';
    title.textContent = link.dataset.previewTitle;
    image.hidden = isPdf;
    frame.hidden = !isPdf;
    footer.hidden = !isPdf;
    unavailable.hidden = true;
    if (isPdf) {
      const url = new URL(link.href);
      if (url.origin === location.origin && url.protocol !== 'blob:') url.searchParams.set('preview', '1');
      pdfLink.href = url.href;
      frame.src = url.href;
    } else {
      image.alt = title.textContent;
      image.src = link.href;
    }
    dialog.showModal();
  });

  image.addEventListener('error', () => {
    image.hidden = true;
    unavailable.hidden = false;
  });
  dialog.querySelector('button').addEventListener('click', () => dialog.close());
  dialog.addEventListener('close', () => {
    image.removeAttribute('src');
    frame.removeAttribute('src');
    pdfLink.removeAttribute('href');
    opener?.focus();
  });

  async function documentMime(file) {
    const bytes = new Uint8Array(await file.slice(0, 12).arrayBuffer());
    if ([137, 80, 78, 71, 13, 10, 26, 10].every((n, i) => bytes[i] === n)) return 'image/png';
    if (bytes[0] === 255 && bytes[1] === 216 && bytes[2] === 255) return 'image/jpeg';
    const header = String.fromCharCode(...bytes);
    if (header.startsWith('%PDF-')) return 'application/pdf';
    if (header.startsWith('RIFF') && header.slice(8) === 'WEBP') return 'image/webp';
    return '';
  }

  async function filePreview(file, mime, label, showName) {
    const isPdf = mime === 'application/pdf';
    const source = URL.createObjectURL(file.slice(0, file.size, mime));
    const link = document.createElement('a');
    link.className = 'document-preview-link';
    link.href = source;
    link.target = '_blank';
    link.rel = 'noopener noreferrer';
    link.dataset.previewTitle = label;
    link.dataset.previewType = isPdf ? 'pdf' : 'image';
    link.setAttribute('aria-haspopup', 'dialog');
    link.setAttribute('aria-controls', dialog.id);
    link.setAttribute('aria-label', 'Preview ' + label);
    link.title = label;
    if (isPdf) {
      link.textContent = 'PDF';
    } else {
      const thumbnail = new Image();
      thumbnail.alt = '';
      thumbnail.src = source;
      try {
        await thumbnail.decode();
      } catch {
        URL.revokeObjectURL(source);
        return null;
      }
      link.append(thumbnail);
    }
    if (!showName) return {element: link, source};
    const item = document.createElement('div');
    item.className = 'document-preview-item';
    const filename = document.createElement('small');
    filename.textContent = file.name;
    item.append(link, filename);
    return {element: item, source};
  }

  for (const field of document.querySelectorAll('[data-document-upload]')) {
    const input = field.querySelector('input[type="file"]');
    const items = field.querySelector('[data-document-items]');
    const error = field.querySelector('[data-document-error]');
    const saved = [...items.children];
    const allowed = input.accept.split(',');
    const maxBytes = Number(field.dataset.maxBytes);
    let sources = [];
    let selection = 0;

    function reset() {
      selection++;
      sources.forEach((source) => URL.revokeObjectURL(source));
      sources = [];
      items.replaceChildren(...saved);
      items.hidden = !saved.length;
      error.hidden = true;
    }

    input.addEventListener('change', async () => {
      reset();
      const current = selection;
      const files = [...input.files];
      if (!files.length) return;
      const previews = await Promise.all(files.map(async (file) => {
        if (file.size > maxBytes) return null;
        try {
          const mime = await documentMime(file);
          if (!allowed.includes(mime)) return null;
          return await filePreview(file, mime, input.multiple ? file.name : field.dataset.documentLabel, input.multiple);
        } catch {
          return null;
        }
      }));
      const valid = previews.filter(Boolean);
      if (current !== selection) {
        valid.forEach(({source}) => URL.revokeObjectURL(source));
        return;
      }
      if (valid.length) {
        sources = valid.map(({source}) => source);
        items.replaceChildren(...valid.map(({element}) => element));
        items.hidden = false;
      }
      if (valid.length !== files.length) {
        error.textContent = 'Some files could not be previewed. Check the allowed formats and file size.';
        error.hidden = false;
      }
    });
    input.form.addEventListener('reset', reset);
  }
})();
