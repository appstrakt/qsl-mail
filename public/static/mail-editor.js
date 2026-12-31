(() => {
  const cfg = window.QSL_MAIL_EDITOR || {};
  const sampleVars = cfg.sampleVars || {};
  const attachmentName = cfg.attachmentName || '';
  const cardUrl = cfg.cardUrl || '';
  const logoUrl = cfg.logoUrl || '';
  const cardNote = cfg.cardNote || '';
  const cardAlt = cfg.cardAlt || '';
  const replyHint = cfg.replyHint || '';
  const editors = [];
  let activeTarget = null;

  function escapeHtml(str) {
    return String(str)
      .replace(/&/g, '&amp;')
      .replace(/</g, '&lt;')
      .replace(/>/g, '&gt;')
      .replace(/"/g, '&quot;');
  }

  function looksLikeHtml(text) {
    return /<(?:p|div|br|strong|b|em|i|u|ul|ol|li|h[1-3]|a|img|span|blockquote)\b/i.test(text);
  }

  function syncSource(editor) {
    editor.source.value = editor.el.innerHTML;
  }

  function insertHtml(editor, html) {
    editor.el.focus();
    const sel = window.getSelection();
    if (sel && sel.rangeCount > 0 && editor.el.contains(sel.anchorNode)) {
      const range = sel.getRangeAt(0);
      range.deleteContents();
      const temp = document.createElement('div');
      temp.innerHTML = html;
      const frag = document.createDocumentFragment();
      let last = null;
      while (temp.firstChild) {
        last = temp.firstChild;
        frag.appendChild(last);
      }
      range.insertNode(frag);
      if (last) {
        range.setStartAfter(last);
        range.collapse(true);
        sel.removeAllRanges();
        sel.addRange(range);
      }
    } else {
      editor.el.insertAdjacentHTML('beforeend', html);
    }
    syncSource(editor);
    editor.onChange();
  }

  function insertText(field, token) {
    if (field.isContentEditable) {
      insertHtml(field._mailEditor, escapeHtml(token));
      return;
    }
    const start = typeof field.selectionStart === 'number' ? field.selectionStart : field.value.length;
    const end = typeof field.selectionEnd === 'number' ? field.selectionEnd : field.value.length;
    field.value = field.value.slice(0, start) + token + field.value.slice(end);
    const caret = start + token.length;
    field.focus();
    if (typeof field.setSelectionRange === 'function') {
      field.setSelectionRange(caret, caret);
    }
    field.dispatchEvent(new Event('input'));
  }

  function replaceAllVars(text, includeCardPlaceholder) {
    let out = text;
    Object.keys(sampleVars).forEach((token) => {
      out = out.split(token).join(sampleVars[token]);
    });
    if (includeCardPlaceholder) {
      out = out.split('{{qsl_card}}').join(cardNote.replace('%s', attachmentName));
      out = out.split('{{qsl_karte}}').join(cardNote.replace('%s', attachmentName));
    }
    out = out.split('{{logo}}').join('');
    return out;
  }

  function renderPreviewInto(subjectEl, bodyHtml, previewSubject, previewBody, inlineBadge, logoBadge, withReplyHint) {
    const renderedSubject = replaceAllVars(subjectEl.value, true).replace(/[\r\n]+/g, ' ').trim();
    previewSubject.textContent = renderedSubject || 'QSL';

    let rawBody = bodyHtml.replace(/\r\n?/g, '\n');
    if (withReplyHint && replyHint) {
      rawBody = looksLikeHtml(rawBody)
        ? rawBody.replace(/\s+$/, '') + '<p>' + escapeHtml(replyHint).replace(/\n/g, '<br>') + '</p>'
        : rawBody.trimEnd() + '\n\n' + replyHint + '\n';
    }
    const usesInline = rawBody.indexOf('{{qsl_card}}') !== -1 || rawBody.indexOf('{{qsl_karte}}') !== -1;
    const usesLogo = rawBody.indexOf('{{logo}}') !== -1;
    if (inlineBadge) {
      inlineBadge.style.display = usesInline ? 'inline-block' : 'none';
    }
    if (logoBadge) {
      logoBadge.style.display = usesLogo ? 'inline-block' : 'none';
    }

    if (!looksLikeHtml(rawBody) && !usesInline && !usesLogo) {
      previewBody.textContent = '';
      const pre = document.createElement('pre');
      pre.className = 'mail-preview-text';
      pre.textContent = replaceAllVars(rawBody, true);
      previewBody.appendChild(pre);
      return;
    }

    const cardSentinel = '__QSL_CARD_PREVIEW_TOKEN__';
    const logoSentinel = '__QSL_LOGO_PREVIEW_TOKEN__';
    const linkSentinel = '__QSL_LINK_PREVIEW_TOKEN__';
    const confirmUrl = sampleVars['{{confirm_link}}'] || sampleVars['{{bestaetigungslink}}'] || '';
    let staged = rawBody;
    staged = staged.split('src="{{qsl_card}}"').join('src="' + cardSentinel + '"');
    staged = staged.split('src="{{qsl_karte}}"').join('src="' + cardSentinel + '"');
    staged = staged.split('src="{{logo}}"').join('src="' + logoSentinel + '"');
    Object.keys(sampleVars).forEach((token) => {
      if ((token === '{{confirm_link}}' || token === '{{bestaetigungslink}}') && confirmUrl) {
        staged = staged.split(token).join(linkSentinel);
      } else if (token !== '{{qsl_card}}' && token !== '{{logo}}') {
        staged = staged.split(token).join(escapeHtml(sampleVars[token]));
      }
    });
    staged = staged.split('{{qsl_card}}').join(cardSentinel);
    staged = staged.split('{{qsl_karte}}').join(cardSentinel);
    staged = staged.split('{{logo}}').join(logoSentinel);

    let html = looksLikeHtml(rawBody) ? staged : escapeHtml(staged).replace(/\n/g, '<br>');
    const imgHtml = '<div style="margin:12px 0;"><img src="' + escapeHtml(cardUrl)
      + '" alt="' + escapeHtml(cardAlt) + '" style="display:block;max-width:100%;width:440px;height:auto;border:1px solid #d7d1c4;border-radius:6px;"></div>';
    const logoHtml = '<div style="margin:0 0 12px;"><img src="' + escapeHtml(logoUrl)
      + '" alt="QSL-Mail" style="display:block;max-width:180px;height:auto;"></div>';
    html = html.split('src="' + cardSentinel + '"').join('src="' + escapeHtml(cardUrl) + '"');
    html = html.split('src="' + logoSentinel + '"').join('src="' + escapeHtml(logoUrl) + '"');
    html = html.split(cardSentinel).join(imgHtml);
    html = html.split(logoSentinel).join(logoHtml);
    if (confirmUrl) {
      const safeUrl = escapeHtml(confirmUrl);
      html = html.split('href="' + linkSentinel + '"').join('href="' + safeUrl + '"');
      html = html.split(linkSentinel).join('<a href="' + safeUrl + '">' + safeUrl + '</a>');
    }
    previewBody.innerHTML = '<div class="mail-preview-html">' + html + '</div>';
  }

  function bindEditor(editorId, sourceId, onChange) {
    const el = document.getElementById(editorId);
    const source = document.getElementById(sourceId);
    if (!el || !source) {
      return null;
    }
    const editor = { el, source, onChange };
    el._mailEditor = editor;
    editors.push(editor);
    const refresh = () => {
      syncSource(editor);
      onChange();
    };
    el.addEventListener('focus', () => {
      activeTarget = el;
    });
    el.addEventListener('input', refresh);
    el.addEventListener('blur', refresh);
    el.addEventListener('paste', (event) => {
      event.preventDefault();
      const text = (event.clipboardData || window.clipboardData).getData('text/plain');
      insertHtml(editor, escapeHtml(text).replace(/\n/g, '<br>'));
    });
    const toolbar = document.querySelector('[data-editor-toolbar="' + editorId + '"]');
    if (toolbar) {
      toolbar.addEventListener('mousedown', (event) => {
        event.preventDefault();
      });
      toolbar.querySelectorAll('[data-cmd]').forEach((btn) => {
        btn.addEventListener('click', () => {
          el.focus();
          const cmd = btn.getAttribute('data-cmd');
          if (cmd === 'createLink') {
            const href = window.prompt(cfg.linkPrompt || 'https://', 'https://');
            if (href) {
              document.execCommand('createLink', false, href);
            }
          } else {
            document.execCommand(cmd, false, null);
          }
          refresh();
        });
      });
      toolbar.querySelectorAll('[data-insert]').forEach((btn) => {
        btn.addEventListener('click', () => {
          const kind = btn.getAttribute('data-insert');
          if (kind === 'logo') {
            insertHtml(editor, '{{logo}}');
          } else if (kind === 'card') {
            insertHtml(editor, '{{qsl_card}}');
          }
        });
      });
    }
    const form = el.closest('form');
    if (form) {
      form.addEventListener('submit', () => {
        syncSource(editor);
      });
    }
    syncSource(editor);
    return editor;
  }

  const subjectEl = document.getElementById('tpl-subject');
  const previewSubject = document.getElementById('preview-subject');
  const previewBody = document.getElementById('preview-body');
  const inlineBadge = document.getElementById('preview-inline-badge');
  const logoBadge = document.getElementById('preview-logo-badge');
  const thanksSubject = document.getElementById('thanks-subject');
  const thanksPreviewSubject = document.getElementById('thanks-preview-subject');
  const thanksPreviewBody = document.getElementById('thanks-preview-body');

  function renderMainPreview() {
    const bodyEl = document.getElementById('tpl-body');
    if (!subjectEl || !bodyEl || !previewSubject || !previewBody) {
      return;
    }
    renderPreviewInto(subjectEl, bodyEl.value, previewSubject, previewBody, inlineBadge, logoBadge, true);
  }

  function renderThanksPreview() {
    const bodyEl = document.getElementById('thanks-body');
    if (!thanksSubject || !bodyEl || !thanksPreviewSubject || !thanksPreviewBody) {
      return;
    }
    renderPreviewInto(thanksSubject, bodyEl.value, thanksPreviewSubject, thanksPreviewBody, null, null, false);
  }

  bindEditor('tpl-body-editor', 'tpl-body', renderMainPreview);
  bindEditor('thanks-body-editor', 'thanks-body', renderThanksPreview);

  if (subjectEl) {
    subjectEl.addEventListener('focus', () => {
      activeTarget = subjectEl;
    });
    subjectEl.addEventListener('input', renderMainPreview);
  }
  if (thanksSubject) {
    thanksSubject.addEventListener('focus', () => {
      activeTarget = thanksSubject;
    });
    thanksSubject.addEventListener('input', renderThanksPreview);
  }

  document.querySelectorAll('.var-chip').forEach((btn) => {
    btn.addEventListener('click', () => {
      const token = btn.dataset.token || '';
      const fallback = document.getElementById('tpl-body-editor');
      insertText(activeTarget || fallback, token);
      renderMainPreview();
      renderThanksPreview();
    });
  });

  renderMainPreview();
  renderThanksPreview();
})();
