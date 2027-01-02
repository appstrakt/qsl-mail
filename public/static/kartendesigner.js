(() => {
  const configNode = document.getElementById('designer-config');
  const stage = document.getElementById('designer-stage');
  const layer = document.getElementById('designer-elements');
  if (!configNode || !stage || !layer) {
    return;
  }
  const config = JSON.parse(configNode.textContent || '{}');
  const fields = config.fields || {};
  const values = config.values || {};
  const fonts = { sans: 'QslSans, sans-serif', serif: 'QslSerif, serif', mono: 'QslMono, monospace' };
  const defaultFont = fonts[config.defaultFont] ? config.defaultFont : 'mono';
  const defaultSize = Number(config.defaultSize) >= 6 ? Number(config.defaultSize) : 9;
  let elements = Array.isArray(config.layout && config.layout.elements) ? config.layout.elements.map(copy) : [];
  let selectedId = null;
  let drag = null;

  const form = document.getElementById('layout-form');
  const layoutInput = document.getElementById('layout-json');
  const propEmpty = document.getElementById('prop-empty');
  const propPanel = document.getElementById('prop-panel');

  function copy(item) {
    return Object.assign({}, item);
  }
  function uid() {
    return 'e' + Math.random().toString(36).slice(2, 10);
  }
  function clamp(value, min, max) {
    return Math.max(min, Math.min(max, value));
  }
  function selected() {
    return elements.find((item) => item.id === selectedId) || null;
  }
  function isMark(item) {
    return item && item.type === 'field' && (item.field === 'pse_qsl' || item.field === 'tnx_qsl');
  }
  // Mirrors Cards::drawLayout in card pixels, so the editor text keeps the size and
  // position of the rendered card at any display width.
  const cardWidth = config.cardWidth || 874;
  const baselines = {};
  const measureCtx = document.createElement('canvas').getContext('2d');
  function roundPhp(value) {
    return value < 0 ? -Math.round(-value) : Math.round(value);
  }
  function fontOf(item) {
    return fonts[item.font] || fonts[defaultFont];
  }
  // Value handed to imagettftext. GD reads it as points at 96 dpi.
  function gdSize(item) {
    return Math.max(6, roundPhp((item.size || defaultSize) * (config.dpi || 150) / 72));
  }
  function emPx(size) {
    return size * 96 / 72;
  }
  // Approximates imagettfbbox: from the left edge of the ink to the end of the advance.
  function gdBox(item, text) {
    const em = emPx(gdSize(item));
    if (!measureCtx) {
      return { left: 0, width: Math.round(text.length * em * 0.6) };
    }
    measureCtx.font = (item.bold ? '700 ' : '400 ') + em + 'px ' + fontOf(item);
    const metrics = measureCtx.measureText(text);
    const left = Math.floor(-(metrics.actualBoundingBoxLeft || 0));
    const right = Math.ceil(metrics.width);
    return { left: left, width: Math.abs(right - left) };
  }
  function wrapLines(item, text, maxWidth) {
    const words = String(text).trim().split(/\s+/);
    const lines = [];
    let current = '';
    words.forEach((word) => {
      const trial = current === '' ? word : current + ' ' + word;
      if (current !== '' && gdBox(item, trial).width > maxWidth) {
        lines.push(current);
        current = word;
      } else {
        current = trial;
      }
    });
    if (current !== '') {
      lines.push(current);
    }
    return lines.length ? lines : [String(text)];
  }
  function setFace(node, item, em) {
    node.style.fontFamily = fontOf(item);
    node.style.fontWeight = item.bold ? '700' : '400';
    node.style.fontSize = em + 'px';
  }
  // Distance from the top of a line box to its baseline, measured in this browser.
  function baselineOf(item, em) {
    const key = fontOf(item) + (item.bold ? 'b' : 'n') + em;
    if (baselines[key] === undefined) {
      const probe = document.createElement('div');
      probe.className = 'designer-line';
      probe.style.visibility = 'hidden';
      setFace(probe, item, em);
      const marker = document.createElement('i');
      marker.style.cssText = 'display:inline-block;width:0;height:0;vertical-align:baseline';
      probe.append('H', marker);
      layer.appendChild(probe);
      baselines[key] = marker.getBoundingClientRect().top - probe.getBoundingClientRect().top;
      probe.remove();
    }
    return baselines[key];
  }
  function drawText(node, item, scale) {
    const size = gdSize(item);
    const em = emPx(size);
    const boxW = Math.max(isMark(item) ? 1 : 8, roundPhp((item.w || 0.28) * cardWidth));
    const lines = wrapLines(item, labelOf(item), boxW);
    const lineHeight = roundPhp(size * 1.25);
    const baseline = baselineOf(item, em);
    const inner = document.createElement('div');
    inner.className = 'designer-text';
    inner.style.width = boxW + 'px';
    inner.style.transform = 'scale(' + scale + ')';
    lines.forEach((line, index) => {
      const box = gdBox(item, line);
      let x = 0;
      if (item.align === 'center') {
        x = roundPhp((boxW - box.width) / 2);
      } else if (item.align === 'right') {
        x = boxW - box.width;
      }
      const row = document.createElement('div');
      row.className = 'designer-line';
      setFace(row, item, em);
      row.style.left = (x - box.left) + 'px';
      row.style.top = (size + index * lineHeight - baseline) + 'px';
      row.textContent = line;
      inner.appendChild(row);
    });
    node.style.height = ((size + (lines.length - 1) * lineHeight + em * 0.24) * scale) + 'px';
    node.appendChild(inner);
  }
  // Cards::drawLogo shrinks a logo that would reach below the card.
  function fitLogo(node, item) {
    const image = node.querySelector('img');
    if (!image) {
      return;
    }
    if (!image.naturalWidth) {
      image.onload = () => fitLogo(node, item);
      return;
    }
    const cardHeight = config.cardHeight || 620;
    let width = Math.max(1, roundPhp((item.w || 0.18) * cardWidth));
    const height = Math.max(1, roundPhp(width * image.naturalHeight / image.naturalWidth));
    const top = roundPhp(item.y * cardHeight);
    if (top + height > cardHeight) {
      width = Math.max(1, roundPhp(Math.max(1, cardHeight - top) * image.naturalWidth / image.naturalHeight));
    }
    node.style.width = (width / cardWidth * 100) + '%';
  }
  function markWidth(item) {
    const glyph = Math.max(1, gdBox(item, '×').width);
    return Math.min(1, Math.max(0.01, Math.round((glyph / cardWidth) * 10000) / 10000));
  }
  function fitMarks() {
    elements.forEach((item) => {
      if (isMark(item)) {
        item.w = markWidth(item);
      }
    });
  }
  function isLogo(item) {
    return item && item.type === 'logo';
  }
  function labelOf(item) {
    if (isLogo(item)) {
      return config.logoLabel || 'Logo';
    }
    if (item.type === 'text') {
      return item.text || config.fallbackText || 'Text';
    }
    if (isMark(item)) {
      return '×';
    }
    const value = values[item.field];
    return value ? value : (fields[item.field] || item.field);
  }
  function syncForm() {
    if (layoutInput) {
      layoutInput.value = JSON.stringify({ elements: elements });
    }
  }
  function stagePoint(event) {
    const box = stage.getBoundingClientRect();
    return {
      x: clamp((event.clientX - box.left) / box.width, 0, 0.98),
      y: clamp((event.clientY - box.top) / box.height, 0, 0.96),
    };
  }
  function render() {
    fitMarks();
    layer.replaceChildren();
    const scale = (layer.getBoundingClientRect().width || cardWidth) / cardWidth;
    elements.forEach((item) => {
      const node = document.createElement('div');
      node.className = 'designer-placed' + (isMark(item) ? ' is-mark' : '') + (isLogo(item) ? ' is-logo' : '') + (item.id === selectedId ? ' is-selected' : '');
      node.dataset.id = item.id;
      if (config.sample && isMark(item) && !values[item.field]) {
        node.classList.add('is-unset');
      }
      if (isLogo(item) && config.logoUrl) {
        const image = document.createElement('img');
        image.src = config.logoUrl;
        image.alt = config.logoLabel || 'Logo';
        node.appendChild(image);
      } else {
        drawText(node, item, scale);
      }
      node.style.left = (item.x * 100) + '%';
      node.style.top = (item.y * 100) + '%';
      node.style.width = ((item.w || 0.28) * 100) + '%';
      fitLogo(node, item);
      node.style.color = item.color || '#0c1c5c';
      node.addEventListener('pointerdown', (event) => startDrag(event, item.id));
      layer.appendChild(node);
    });
    syncForm();
    refreshProps();
  }
  function refreshProps() {
    const item = selected();
    if (!item) {
      propEmpty.hidden = false;
      propPanel.hidden = true;
      return;
    }
    propEmpty.hidden = true;
    propPanel.hidden = false;
    document.getElementById('prop-label').textContent = isLogo(item) ? (config.logoLabel || 'Logo') : (item.type === 'text' ? (config.freeText || 'Freier Text') : (fields[item.field] || item.field));
    const textRow = document.getElementById('prop-text-row');
    textRow.hidden = item.type !== 'text';
    ['prop-font', 'prop-size', 'prop-bold', 'prop-color'].forEach((id) => {
      const row = document.getElementById(id);
      if (row && row.closest('label')) {
        row.closest('label').hidden = isLogo(item);
      }
    });
    const align = document.querySelector('.designer-align');
    if (align) {
      align.hidden = isLogo(item);
    }
    document.getElementById('prop-text').value = item.text || '';
    document.getElementById('prop-font').value = item.font || defaultFont;
    document.getElementById('prop-size').value = String(item.size || defaultSize);
    document.getElementById('prop-bold').checked = !!item.bold;
    document.getElementById('prop-color').value = item.color || '#0c1c5c';
    const widthInput = document.getElementById('prop-width');
    widthInput.value = String(Math.max(1, Math.round((item.w || 0.28) * 100)));
    widthInput.disabled = isMark(item);
    widthInput.min = isMark(item) ? '1' : '5';
    document.querySelectorAll('input[name="prop-align"]').forEach((input) => {
      input.checked = input.value === (item.align || 'left');
    });
  }
  function addElement(partial, point) {
    const item = Object.assign({
      id: uid(),
      type: 'field',
      field: '',
      text: '',
      x: point ? point.x : 0.08,
      y: point ? point.y : 0.08 + (elements.length % 6) * 0.12,
      w: 0.32,
      font: defaultFont,
      size: defaultSize,
      bold: false,
      color: '#0c1c5c',
      align: 'left',
    }, partial);
    if (isMark(item)) {
      item.w = markWidth(item);
      item.align = 'center';
    }
    elements.push(item);
    selectedId = item.id;
    render();
  }
  function startDrag(event, id) {
    event.preventDefault();
    selectedId = id;
    const item = selected();
    const point = stagePoint(event);
    drag = { id: id, dx: point.x - item.x, dy: point.y - item.y };
    stage.setPointerCapture(event.pointerId);
    render();
  }
  stage.addEventListener('pointermove', (event) => {
    if (!drag) {
      return;
    }
    const item = elements.find((entry) => entry.id === drag.id);
    if (!item) {
      return;
    }
    const point = stagePoint(event);
    item.x = clamp(point.x - drag.dx, 0, 0.98);
    item.y = clamp(point.y - drag.dy, 0, 0.96);
    const node = layer.querySelector('[data-id="' + item.id + '"]');
    if (node) {
      node.style.left = (item.x * 100) + '%';
      node.style.top = (item.y * 100) + '%';
      fitLogo(node, item);
    }
  });
  function endDrag() {
    if (!drag) {
      return;
    }
    drag = null;
    syncForm();
  }
  stage.addEventListener('pointerup', endDrag);
  stage.addEventListener('pointercancel', endDrag);
  stage.addEventListener('pointerdown', (event) => {
    if (event.target === stage || event.target === layer) {
      selectedId = null;
      render();
    }
  });

  document.querySelectorAll('.designer-field').forEach((button) => {
    button.addEventListener('click', () => addElement({ type: 'field', field: button.dataset.field }));
    button.addEventListener('dragstart', (event) => {
      event.dataTransfer.setData('text/plain', button.dataset.field);
      event.dataTransfer.effectAllowed = 'copy';
    });
  });
  stage.addEventListener('dragover', (event) => {
    event.preventDefault();
  });
  stage.addEventListener('drop', (event) => {
    event.preventDefault();
    const field = event.dataTransfer.getData('text/plain');
    if (fields[field]) {
      addElement({ type: 'field', field: field }, stagePoint(event));
    }
  });
  document.getElementById('add-text').addEventListener('click', () => {
    const input = document.getElementById('custom-text');
    const text = (input.value || '').trim();
    if (!text) {
      input.focus();
      return;
    }
    addElement({ type: 'text', text: text, field: '' });
    input.value = '';
  });

  function bind(id, apply) {
    const node = document.getElementById(id);
    node.addEventListener('input', () => {
      const item = selected();
      if (!item) {
        return;
      }
      apply(item, node);
      render();
    });
  }
  bind('prop-text', (item, node) => { item.text = node.value; });
  bind('prop-font', (item, node) => { item.font = node.value; });
  bind('prop-size', (item, node) => { item.size = clamp(parseInt(node.value || String(defaultSize), 10) || defaultSize, 6, 48); });
  bind('prop-bold', (item, node) => { item.bold = node.checked; });
  bind('prop-color', (item, node) => { item.color = node.value; });
  bind('prop-width', (item, node) => {
    if (isMark(item)) {
      item.w = markWidth(item);
      return;
    }
    item.w = clamp((parseInt(node.value || '28', 10) || 28) / 100, 0.05, 1);
  });
  document.querySelectorAll('input[name="prop-align"]').forEach((input) => {
    input.addEventListener('change', () => {
      const item = selected();
      if (item && input.checked) {
        item.align = input.value;
        render();
      }
    });
  });
  document.querySelectorAll('[data-nudge]').forEach((button) => {
    button.addEventListener('click', () => {
      const item = selected();
      if (!item) {
        return;
      }
      const parts = button.dataset.nudge.split(',').map(Number);
      item.x = clamp(item.x + parts[0] * 0.01, 0, 0.98);
      item.y = clamp(item.y + parts[1] * 0.01, 0, 0.96);
      render();
    });
  });
  document.getElementById('prop-delete').addEventListener('click', () => {
    elements = elements.filter((item) => item.id !== selectedId);
    selectedId = null;
    render();
  });
  // The width of a mark follows the loaded font, so it does not count as a change.
  function snapshot() {
    return JSON.stringify(elements.map((item) => (isMark(item) ? Object.assign({}, item, { w: 0 }) : item)));
  }
  let saved = snapshot();
  let busy = false;
  const errorBox = document.getElementById('designer-error');
  const dirty = () => snapshot() !== saved;
  function showError(message) {
    if (!errorBox) {
      return;
    }
    errorBox.textContent = message ? (config.saveFailed || '') + ' ' + message : (config.saveFailed || '');
    errorBox.hidden = false;
    errorBox.scrollIntoView({ block: 'center' });
  }
  async function post(target, extra) {
    const data = new FormData(target);
    data.set('hintergrund', '1');
    Object.keys(extra || {}).forEach((name) => data.set(name, extra[name]));
    let answer = null;
    try {
      const response = await fetch(target.action, { method: 'POST', body: data, credentials: 'same-origin' });
      answer = await response.json();
    } catch (error) {
      answer = null;
    }
    if (!answer || !answer.ok) {
      throw new Error((answer && answer.error) || '');
    }
    return answer;
  }
  async function saveLayout() {
    syncForm();
    const state = snapshot();
    const answer = await post(form);
    saved = state;
    return answer;
  }
  async function guarded(action, onError) {
    if (busy) {
      return;
    }
    busy = true;
    if (errorBox) {
      errorBox.hidden = true;
    }
    try {
      await action();
    } catch (error) {
      busy = false;
      if (onError) {
        onError();
      }
      showError(error.message);
    }
  }
  function leaveAfterSave(leave, onError) {
    if (!dirty()) {
      leave();
      return;
    }
    guarded(async () => {
      await saveLayout();
      leave();
    }, onError);
  }
  window.addEventListener('pageshow', (event) => {
    if (event.persisted) {
      busy = false;
    }
  });
  if (form) {
    form.addEventListener('submit', (event) => {
      event.preventDefault();
      guarded(async () => {
        window.location.assign((await saveLayout()).location);
      });
    });
  }
  const logoForm = document.getElementById('designer-logo-form');
  if (logoForm && form) {
    logoForm.addEventListener('submit', (event) => {
      event.preventDefault();
      guarded(async () => {
        const emptied = dirty() && elements.length === 0;
        if (dirty() && !emptied) {
          await saveLayout();
        }
        const answer = await post(logoForm, emptied ? { leer: '1' } : {});
        window.location.assign(answer.location);
      });
    });
  }
  const qsoForm = document.getElementById('designer-qso-form');
  const qsoSelect = qsoForm && qsoForm.querySelector('select[name="qso_id"]');
  if (qsoSelect) {
    const initial = qsoSelect.value;
    qsoSelect.addEventListener('change', () => {
      if (busy) {
        qsoSelect.value = initial;
        return;
      }
      leaveAfterSave(() => qsoForm.submit(), () => { qsoSelect.value = initial; });
    });
  }
  document.querySelectorAll('a[hreflang], #designer-rendered').forEach((link) => {
    link.addEventListener('click', (event) => {
      if (!dirty() || event.ctrlKey || event.metaKey || event.shiftKey) {
        return;
      }
      event.preventDefault();
      leaveAfterSave(() => window.location.assign(link.href));
    });
  });
  const logoInput = document.getElementById('designer-logo-file');
  const logoName = document.querySelector('.designer-logo .file-pick-name');
  if (logoInput && logoName) {
    logoInput.addEventListener('change', () => {
      const file = logoInput.files && logoInput.files[0];
      logoName.textContent = file ? file.name : (logoName.getAttribute('data-empty') || '');
    });
  }
  window.addEventListener('resize', () => render());
  render();
  if (document.fonts && document.fonts.load) {
    // Line breaks and alignment need the metrics of the real card fonts.
    const loads = [];
    Object.keys(fonts).forEach((key) => {
      ['400', '700'].forEach((weight) => loads.push(document.fonts.load(weight + ' 20px ' + fonts[key])));
    });
    Promise.all(loads).then(() => {
      Object.keys(baselines).forEach((key) => delete baselines[key]);
      render();
    }, () => {});
  }
})();
