(() => {
  const root = document.getElementById('callsign-popup');
  if (!root) {
    return;
  }
  const base = root.dataset.base || '';
  const csrf = root.dataset.csrf || '';
  const title = root.querySelector('#callsign-popup-title .callsign');
  const ownerList = root.querySelector('.callsign-popup-owner');
  const qsoList = root.querySelector('.callsign-popup-qso');
  const qslList = root.querySelector('.callsign-popup-qsl');
  const qslSection = root.querySelector('.callsign-popup-qsl-section');
  const saveBtn = root.querySelector('.callsign-popup-save');
  const confirmEl = root.querySelector('.callsign-popup-confirm');
  const uploadEl = root.querySelector('.callsign-popup-upload');
  const sendEl = root.querySelector('.callsign-popup-send');
  const actions = root.querySelector('.callsign-popup-status-actions');
  const errorEl = root.querySelector('.callsign-popup-error');
  const noticeEl = root.querySelector('.callsign-popup-notice');
  const emailForm = root.querySelector('.callsign-popup-email-form');
  const emailInput = emailForm ? emailForm.querySelector('input[name="email"]') : null;
  const lockBtn = root.querySelector('.callsign-popup-lock');
  const confirmBox = root.querySelector('.callsign-popup-confirm-box');
  const confirmText = root.querySelector('.callsign-popup-confirm-text');
  const allBox = root.querySelector('.callsign-popup-all-box');
  const allText = root.querySelector('.callsign-popup-all-text');
  const lockBox = root.querySelector('.callsign-popup-lock-box');
  const labels = {
    confirmed: root.dataset.confirmStatus,
    none: '',
  };
  let current = null;
  let pendingStatus = '';
  let pendingEmail = '';
  let savedEmail = '';

  function syncSaveButton() {
    if (!saveBtn || !emailInput) {
      return;
    }
    saveBtn.disabled = emailInput.value.trim() === savedEmail.trim();
  }

  const closedLock = '<svg viewBox="0 0 16 16" aria-hidden="true"><path d="M4.5 7V5.2a3.5 3.5 0 0 1 7 0V7H13v7H3V7h1.5zm1.6 0h3.8V5.2a1.9 1.9 0 0 0-3.8 0V7z"/></svg>';
  const openLock = '<svg viewBox="0 0 16 16" aria-hidden="true"><path d="M11.5 7V5.2a3.5 3.5 0 0 0-6.7-1.4l1.5.6A1.9 1.9 0 0 1 9.9 5.2V7H13v7H3V7h8.5z"/></svg>';

  function show(el, text) {
    if (!el) {
      return;
    }
    el.hidden = !text;
    el.textContent = text || '';
  }

  function fillList(list, rows) {
    if (!list) {
      return;
    }
    list.replaceChildren();
    (rows || []).forEach((row) => {
      const dt = document.createElement('dt');
      const dd = document.createElement('dd');
      dt.textContent = row.label || '';
      dd.textContent = row.value || '';
      list.append(dt, dd);
    });
  }

  function statusLine(label, state, date) {
    const parts = [label + ': ' + state];
    if (date) {
      parts.push(date);
    }
    return parts.join(' · ');
  }

  function setLockButton(button, locked) {
    if (!button) {
      return;
    }
    button.classList.toggle('is-locked', locked);
    button.dataset.locked = locked ? '1' : '0';
    button.setAttribute('aria-pressed', locked ? 'true' : 'false');
    button.innerHTML = locked ? closedLock : openLock;
  }

  function queryFrom(el) {
    const params = new URLSearchParams();
    if (el.dataset.qsoId) {
      params.set('qso_id', el.dataset.qsoId);
    }
    params.set('station_id', el.dataset.stationId || root.dataset.stationId || '');
    if (el.dataset.token) {
      params.set('token', el.dataset.token);
    }
    if (el.dataset.requestId) {
      params.set('request_id', el.dataset.requestId);
    }
    return params;
  }

  function bodyFrom(extra) {
    const body = new URLSearchParams();
    if (csrf) {
      body.set('csrf_token', csrf);
    }
    if (current) {
      body.set('qso_id', String(current.qso_id || ''));
      body.set('station_id', String(current.station_id || ''));
      if (current.token) {
        body.set('token', current.token);
      }
      if (current.request_id) {
        body.set('request_id', String(current.request_id));
      }
    }
    Object.entries(extra || {}).forEach(([key, value]) => body.set(key, String(value)));
    return body;
  }

  async function readJson(res) {
    const text = await res.text();
    try {
      const data = JSON.parse(text);
      if (!data || typeof data !== 'object') {
        throw new Error(root.dataset.failed);
      }
      return data;
    } catch (err) {
      if (err instanceof SyntaxError) {
        throw new Error(root.dataset.failed);
      }
      throw err;
    }
  }

  async function load(params) {
    const res = await fetch(base + '/qso-info?' + params.toString(), { headers: { Accept: 'application/json' } });
    const data = await readJson(res);
    if (!res.ok || !data.ok) {
      throw new Error(data.error || root.dataset.failed);
    }
    return data;
  }

  async function post(path, extra) {
    const res = await fetch(base + path, {
      method: 'POST',
      headers: { 'Content-Type': 'application/x-www-form-urlencoded; charset=UTF-8', Accept: 'application/json' },
      body: bodyFrom(extra).toString(),
    });
    const data = await readJson(res);
    return { res, data };
  }

  function render(data) {
    current = data;
    if (title) {
      title.textContent = data.callsign || '';
    }
    fillList(ownerList, data.owner);
    fillList(qsoList, data.fields);
    fillList(qslList, data.fields_after_rst);
    if (qslSection) {
      qslSection.hidden = !data.fields_after_rst || data.fields_after_rst.length === 0;
    }
    const confirm = data.confirm || {};
    const upload = data.upload || {};
    const send = data.send || {};
    const labels = data.labels || {};
    const confirmState = {
      confirmed: labels.confirmed || 'bestätigt',
      open: labels.open || 'offen',
      failed: labels.failed || 'Fehler',
      none: '—',
    };
    const uploadState = {
      present: labels.upload_present || 'Karte ansehen',
      missing: labels.upload_missing || '—',
      none: '—',
    };
    if (confirmEl) {
      confirmEl.textContent = statusLine(labels.confirm || 'Bestätigung', confirmState[confirm.state] || confirm.state, confirm.date || '');
    }
    if (uploadEl) {
      uploadEl.textContent = statusLine(labels.upload || 'Upload', uploadState[upload.state] || upload.state, upload.date || '');
    }
    if (sendEl) {
      sendEl.textContent = statusLine(labels.send || 'Versand', send.state === 'sent' ? (labels.sent || 'versendet') : (send.state === 'failed' ? confirmState.failed : '—'), send.date || '');
    }
    if (actions) {
      actions.replaceChildren();
      const add = (action, label) => {
        const button = document.createElement('button');
        button.type = 'button';
        button.className = 'secondary';
        button.dataset.statusAction = action;
        button.textContent = label;
        actions.append(button);
      };
      if (confirm.can_open) {
        add('confirm_open', labels.confirm_open || 'Bestätigung öffnen');
      }
      if (confirm.can_set) {
        add('confirm_set', labels.confirm_set || 'Bestätigung setzen');
      }
      if (upload.can_clear) {
        add('upload_clear', labels.upload_clear || 'Upload zurücksetzen');
      }
      if (send.can_reset) {
        add('send_reset', labels.send_reset || 'Versand zurücksetzen');
      }
    }
    if (emailInput) {
      savedEmail = data.email || '';
      emailInput.value = savedEmail;
      syncSaveButton();
    }
    setLockButton(lockBtn, !!data.locked);
    document.querySelectorAll('.email-lock[data-qso-id="' + data.qso_id + '"]').forEach((button) => {
      if (button !== lockBtn) {
        setLockButton(button, !!data.locked);
      }
    });
    if (confirmBox) {
      confirmBox.hidden = true;
    }
    if (allBox) {
      allBox.hidden = true;
    }
    if (lockBox) {
      lockBox.hidden = !data.offer_lock || !!data.locked;
    }
  }

  function openPopup(el) {
    show(errorEl, '');
    show(noticeEl, '');
    root.hidden = false;
    load(queryFrom(el)).then(render).catch((err) => show(errorEl, err.message || root.dataset.failed));
  }

  function closePopup() {
    root.hidden = true;
    current = null;
    pendingStatus = '';
    pendingEmail = '';
  }

  document.addEventListener('click', (event) => {
    const open = event.target.closest('.callsign-open');
    if (open) {
      event.preventDefault();
      openPopup(open);
      return;
    }
    const lock = event.target.closest('.email-lock');
    if (lock && !root.contains(lock)) {
      event.preventDefault();
      const nextLocked = lock.dataset.locked !== '1';
      const params = queryFrom(lock);
      load(params).then((data) => {
        current = data;
        return post('/qso-info/sperre', { locked: nextLocked ? '1' : '0', email: data.email || '' });
      }).then(({ res, data }) => {
        if (!res.ok || !data.ok) {
          throw new Error(data.error || root.dataset.failed);
        }
        setLockButton(lock, !!data.locked);
        window.location.reload();
      }).catch((err) => {
        window.alert(err.message || root.dataset.failed);
      });
    }
  });

  root.addEventListener('click', (event) => {
    if (event.target.closest('[data-close]')) {
      closePopup();
    }
    const statusBtn = event.target.closest('[data-status-action]');
    if (statusBtn) {
      pendingStatus = statusBtn.dataset.statusAction || '';
      if (confirmBox && confirmText) {
        confirmText.textContent = root.dataset.confirmStatus || '';
        confirmBox.hidden = false;
      }
    }
  });

  root.querySelector('.callsign-popup-confirm-no')?.addEventListener('click', () => {
    pendingStatus = '';
    if (confirmBox) {
      confirmBox.hidden = true;
    }
  });
  root.querySelector('.callsign-popup-confirm-yes')?.addEventListener('click', () => {
    if (!pendingStatus) {
      return;
    }
    post('/qso-info/status', { aktion: pendingStatus, bestaetigt: '1' }).then(({ res, data }) => {
      if (!res.ok || !data.ok) {
        throw new Error(data.error || root.dataset.failed);
      }
      pendingStatus = '';
      render(data);
      show(noticeEl, root.dataset.saved || '');
    }).catch((err) => show(errorEl, err.message || root.dataset.failed));
  });

  emailInput?.addEventListener('input', syncSaveButton);
  emailForm?.addEventListener('submit', (event) => {
    event.preventDefault();
    pendingEmail = emailInput ? emailInput.value : '';
    if (!emailInput || emailInput.value.trim() === savedEmail.trim()) {
      syncSaveButton();
      return;
    }
    post('/qso-info/email', { email: pendingEmail }).then(({ res, data }) => {
      if (data.ask_all) {
        if (allBox && allText) {
          allText.textContent = (root.dataset.askAll || '').replace('%d', String(data.matches || 0)).replace('%s', data.callsign || '');
          allBox.hidden = false;
        }
        return;
      }
      if (!res.ok || !data.ok) {
        throw new Error(data.error || root.dataset.failed);
      }
      render(data);
      show(noticeEl, root.dataset.saved || '');
    }).catch((err) => show(errorEl, err.message || root.dataset.failed));
  });

  function applyAll(flag) {
    post('/qso-info/email', { email: pendingEmail || (emailInput ? emailInput.value : ''), apply_all: flag }).then(({ res, data }) => {
      if (!res.ok || !data.ok) {
        throw new Error(data.error || root.dataset.failed);
      }
      if (allBox) {
        allBox.hidden = true;
      }
      render(data);
      show(noticeEl, root.dataset.saved || '');
    }).catch((err) => show(errorEl, err.message || root.dataset.failed));
  }
  root.querySelector('.callsign-popup-all-yes')?.addEventListener('click', () => applyAll('1'));
  root.querySelector('.callsign-popup-all-no')?.addEventListener('click', () => applyAll('0'));

  root.querySelector('.callsign-popup-lock-yes')?.addEventListener('click', () => {
    post('/qso-info/sperre', { locked: '1', email: emailInput ? emailInput.value : '' }).then(({ res, data }) => {
      if (!res.ok || !data.ok) {
        throw new Error(data.error || root.dataset.failed);
      }
      render(data);
    }).catch((err) => show(errorEl, err.message || root.dataset.failed));
  });
  root.querySelector('.callsign-popup-lock-no')?.addEventListener('click', () => {
    if (lockBox) {
      lockBox.hidden = true;
    }
  });
  lockBtn?.addEventListener('click', () => {
    const nextLocked = lockBtn.dataset.locked !== '1';
    post('/qso-info/sperre', { locked: nextLocked ? '1' : '0', email: emailInput ? emailInput.value : '' }).then(({ res, data }) => {
      if (!res.ok || !data.ok) {
        throw new Error(data.error || root.dataset.failed);
      }
      render(data);
    }).catch((err) => show(errorEl, err.message || root.dataset.failed));
  });

  document.addEventListener('keydown', (event) => {
    if (event.key === 'Escape' && !root.hidden) {
      closePopup();
    }
  });
})();
