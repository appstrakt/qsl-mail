  <script>
  (() => {
    const form = document.getElementById('confirm-form');
    const zone = document.getElementById('confirm-drop');
    const input = document.getElementById('confirm-file');
    if (!form || !zone || !input) {
      return;
    }
    const error = document.getElementById('confirm-drop-error');
    const actions = document.getElementById('confirm-actions');
    const ask = document.getElementById('confirm-ask');
    const allowed = input.accept.split(',');
    const maxBytes = Number(zone.dataset.maxBytes);
    const hasFile = () => Boolean(input.files && input.files.length > 0);
    const showError = (message) => {
      error.textContent = message;
      error.hidden = message === '';
    };
    const setAsking = (asking) => {
      if (!ask) {
        return;
      }
      ask.hidden = !asking;
      actions.hidden = asking;
    };

    input.addEventListener('change', () => {
      showError('');
      if (hasFile()) {
        setAsking(false);
      }
    });

    if (ask) {
      let skipQuestion = false;
      form.addEventListener('submit', (event) => {
        if (skipQuestion || hasFile() || (event.submitter && event.submitter.id === 'confirm-ask-send')) {
          return;
        }
        event.preventDefault();
        setAsking(true);
        ask.focus();
      });
      document.getElementById('confirm-ask-send').addEventListener('click', () => {
        skipQuestion = true;
      });
      document.getElementById('confirm-ask-back').addEventListener('click', () => {
        setAsking(false);
        input.focus();
      });
      window.addEventListener('pageshow', () => {
        skipQuestion = false;
        setAsking(false);
      });
    }

    let canDrop = false;
    try {
      canDrop = typeof DataTransfer === 'function' && Boolean(new DataTransfer().items);
    } catch (_err) {
    }
    if (!canDrop) {
      return;
    }
    zone.classList.add('confirm-drop');
    document.getElementById('confirm-drop-hint').hidden = false;

    // Same order of checks as Application::validateUpload().
    const sniff = (b) => {
      const at = (offset, text) => Array.from(text).every((c, i) => b[offset + i] === c.charCodeAt(0));
      if (at(0, '\x89PNG\r\n\x1a\n')) return 'image/png';
      if (at(0, '\xff\xd8\xff')) return 'image/jpeg';
      if (at(0, 'RIFF') && at(8, 'WEBP')) return 'image/webp';
      return '';
    };
    const decodes = (file) => new Promise((resolve) => {
      const url = URL.createObjectURL(file);
      const img = new Image();
      img.onload = () => { URL.revokeObjectURL(url); resolve(true); };
      img.onerror = () => { URL.revokeObjectURL(url); resolve(false); };
      img.src = url;
    });
    const problem = async (file) => {
      if (file.size > maxBytes) {
        return zone.dataset.errSize;
      }
      const head = new Uint8Array(await file.slice(0, 12).arrayBuffer());
      if (!allowed.includes(sniff(head)) && !allowed.includes(file.type)) {
        return zone.dataset.errFormat;
      }
      return (await decodes(file)) ? '' : zone.dataset.errImage;
    };

    const carriesFiles = (event) => Boolean(event.dataTransfer) && Array.from(event.dataTransfer.types || []).includes('Files');
    let drops = 0;
    zone.addEventListener('dragover', (event) => {
      if (carriesFiles(event)) {
        event.preventDefault();
        event.dataTransfer.dropEffect = 'copy';
        zone.classList.add('is-over');
      }
    });
    zone.addEventListener('dragleave', (event) => {
      if (!zone.contains(event.relatedTarget)) {
        zone.classList.remove('is-over');
      }
    });
    zone.addEventListener('drop', async (event) => {
      if (!carriesFiles(event)) {
        return;
      }
      event.preventDefault();
      zone.classList.remove('is-over');
      const file = event.dataTransfer.files[0];
      if (!file) {
        return;
      }
      const current = ++drops;
      let message;
      try {
        message = await problem(file);
      } catch (_err) {
        message = zone.dataset.errImage;
      }
      if (current !== drops) {
        return;
      }
      if (message !== '') {
        showError(message);
        return;
      }
      const transfer = new DataTransfer();
      transfer.items.add(file);
      input.files = transfer.files;
      input.dispatchEvent(new Event('change', { bubbles: true }));
    });
    // A file dropped beside the zone must not replace the page.
    ['dragover', 'drop'].forEach((type) => window.addEventListener(type, (event) => {
      if (carriesFiles(event) && !zone.contains(event.target)) {
        event.preventDefault();
        event.dataTransfer.dropEffect = 'none';
      }
    }));
  })();
  </script>
