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
  function markWidth(item) {
    const sizePx = Math.max(6, Math.round((item.size || defaultSize) * (config.dpi || 150) / 72));
    const canvas = markWidth.canvas || (markWidth.canvas = document.createElement('canvas'));
    const ctx = canvas.getContext('2d');
    const face = item.font || defaultFont;
    const family = face === 'serif' ? 'QslSerif' : (face === 'mono' ? 'QslMono' : 'QslSans');
    let glyph = sizePx;
    if (ctx) {
      ctx.font = (item.bold ? '700 ' : '400 ') + sizePx + 'px ' + family + ', sans-serif';
      glyph = Math.max(1, Math.ceil(ctx.measureText('×').width));
    }
    const cardWidth = config.cardWidth || 874;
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
  function fontPx(size) {
    const width = stage.getBoundingClientRect().width || config.cardWidth || 874;
    const cardWidth = config.cardWidth || 874;
    // GD draws the point size as rounded pixels on the 874 px card. Scale that same size
    // to the stage so the editor sample matches the rendered preview.
    const renderedPx = Math.max(6, Math.round(size * (config.dpi || 150) / 72));
    return renderedPx * (width / cardWidth);
  }
  function syncPreviewSize() {
    const preview = document.getElementById('rendered-preview');
    if (!preview) {
      return;
    }
    const width = stage.getBoundingClientRect().width;
    if (width > 0) {
      preview.style.width = width + 'px';
      preview.style.maxWidth = '100%';
    }
  }
  function render() {
    fitMarks();
    layer.replaceChildren();
    elements.forEach((item) => {
      const node = document.createElement('div');
      node.className = 'designer-placed' + (isMark(item) ? ' is-mark' : '') + (isLogo(item) ? ' is-logo' : '') + (item.id === selectedId ? ' is-selected' : '');
      node.dataset.id = item.id;
      if (isLogo(item) && config.logoUrl) {
        const image = document.createElement('img');
        image.src = config.logoUrl;
        image.alt = config.logoLabel || 'Logo';
        node.appendChild(image);
      } else {
        node.textContent = labelOf(item);
      }
      node.style.left = (item.x * 100) + '%';
      node.style.top = (item.y * 100) + '%';
      node.style.width = ((item.w || 0.28) * 100) + '%';
      node.style.fontFamily = fonts[item.font] || fonts[defaultFont];
      node.style.fontSize = fontPx(item.size || defaultSize) + 'px';
      node.style.fontWeight = item.bold ? '700' : '400';
      node.style.color = item.color || '#0c1c5c';
      node.style.textAlign = isMark(item) ? 'center' : (item.align || 'left');
      if (isMark(item)) {
        node.style.height = fontPx(item.size || defaultSize) + 'px';
        node.style.lineHeight = fontPx(item.size || defaultSize) + 'px';
      }
      node.addEventListener('pointerdown', (event) => startDrag(event, item.id));
      layer.appendChild(node);
    });
    syncForm();
    refreshProps();
    syncPreviewSize();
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
  if (form) {
    form.addEventListener('submit', () => syncForm());
  }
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
})();
