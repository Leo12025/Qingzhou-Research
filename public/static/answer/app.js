(function () {
  'use strict';

  var app = document.getElementById('answerApp');
  var toastRoot = document.getElementById('toastRoot');
  var modalRoot = document.getElementById('modalRoot');

  var pathMatch = window.location.pathname.match(/\/s\/([^/]+)\/?$/);
  var shareHash = '';
  if (pathMatch) {
    try { shareHash = decodeURIComponent(pathMatch[1]); } catch (error) { shareHash = pathMatch[1]; }
  }
  var query = new URLSearchParams(window.location.search);
  var channelCode = query.get('ch') || '';
  var invitationToken = query.get('invitation_token') || '';

  var NON_ANSWER = { statement: 1, page_break: 1 };
  var SINGLE_TYPES = { single_choice: 1, dropdown: 1, image_choice: 1 };
  var MULTI_TYPES = { multiple_choice: 1, list: 1, ranking: 1, percentage: 1 };
  var TEXT_TYPES = { text: 1, textarea: 1, phone: 1, email: 1, url: 1, blank_fill: 1, essay: 1, rich_text: 1 };
  var NUMBER_TYPES = { number: 1, rating: 1, slider: 1, calculation: 1 };
  var ANSWER_TYPE_LABELS = { survey: '问卷', form: '表单', vote: '投票', query: '查询', exam: '考试' };

  var state = {
    link: null,
    sessionToken: '',
    questions: [],
    settings: {},
    answerTheme: {},
    questionMap: {},
    answers: {},
    visibleMap: {},
    hiddenMap: {},
    hiddenOptionMap: {},
    hasVisibilityMap: false,
    hasLogic: false,
    submitting: false,
    saveTimer: null,
    visibilityVersion: 0,
    saveStatus: null,
    progressFill: null,
    progressText: null,
    submitButton: null,
    startedAt: Date.now(),
    exam: null,
    examTimer: null,
    examDeadline: 0,
    examExpired: false,
    cheatCount: 0,
    cheatNode: null,
    countdownNode: null,
    submitLabel: '提交答卷',
    redirectTimer: null
  };

  function toText(value) {
    if (value === null || value === undefined) return '';
    if (typeof value === 'string') return value;
    if (typeof value === 'number' || typeof value === 'boolean') return String(value);
    return '';
  }

  function number(value, fallback) {
    var parsed = Number(value);
    return isFinite(parsed) ? parsed : (fallback || 0);
  }

  function normalizeCode(code) {
    return toText(code).toUpperCase().replace(/\s+/g, '');
  }

  function el(tag, props) {
    var node = document.createElement(tag);
    var config = props || {};
    Object.keys(config).forEach(function (key) {
      var value = config[key];
      if (value === null || value === undefined || value === false) return;
      if (key === 'class') node.className = toText(value);
      else if (key === 'text') node.textContent = toText(value);
      else if (key === 'value') node.value = toText(value);
      else if (key === 'checked') node.checked = !!value;
      else if (key === 'selected') node.selected = !!value;
      else if (key === 'disabled') node.disabled = !!value;
      else if (key === 'style' && typeof value === 'object') Object.assign(node.style, value);
      else if (key.indexOf('on') === 0 && typeof value === 'function') node.addEventListener(key.slice(2).toLowerCase(), value);
      else node.setAttribute(key, toText(value));
    });
    for (var i = 2; i < arguments.length; i += 1) appendChild(node, arguments[i]);
    return node;
  }

  function appendChild(parent, child) {
    if (child === null || child === undefined || child === false) return;
    if (Array.isArray(child)) {
      child.forEach(function (item) { appendChild(parent, item); });
      return;
    }
    if (child.nodeType) parent.appendChild(child);
    else parent.appendChild(document.createTextNode(toText(child)));
  }

  function clear(node) {
    while (node && node.firstChild) node.removeChild(node.firstChild);
  }

  var RICH_TAGS = {
    p: 1, strong: 1, b: 1, em: 1, u: 1, span: 1, a: 1, ul: 1, ol: 1,
    li: 1, br: 1, h3: 1, h4: 1, h5: 1, blockquote: 1, img: 1
  };
  var RICH_ALIASES = { b: 'strong', i: 'em', div: 'p', font: 'span' };

  function safeToken(value) {
    var text = toText(value);
    return /^[A-Za-z0-9_-]+$/.test(text) ? text : '';
  }

  function safeLink(value) {
    var text = toText(value).trim();
    if (!text) return '';
    try {
      var url = new URL(text, window.location.href);
      if (url.protocol === 'http:' || url.protocol === 'https:') return url.href;
    } catch (error) { /* 忽略非法链接 */ }
    return '';
  }

  function safeImageSrc(value) {
    var text = toText(value).trim();
    if (!text) return '';
    try {
      var url = new URL(text, window.location.href);
      if ((url.protocol === 'http:' || url.protocol === 'https:') && url.origin === window.location.origin) return url.href;
    } catch (error) { /* 忽略外链图片 */ }
    return '';
  }

  function appendSafeRichNode(source, target) {
    if (!source || !target) return;
    if (source.nodeType === 3) {
      target.appendChild(document.createTextNode(source.nodeValue || ''));
      return;
    }
    if (source.nodeType !== 1) return;
    var rawTag = toText(source.tagName).toLowerCase();
    if (rawTag === 'script' || rawTag === 'iframe' || rawTag === 'object' || rawTag === 'embed' || rawTag === 'style') return;
    var tag = RICH_ALIASES[rawTag] || rawTag;
    if (!RICH_TAGS[tag]) {
      Array.prototype.forEach.call(source.childNodes, function (child) { appendSafeRichNode(child, target); });
      return;
    }
    var node = document.createElement(tag);
    if (tag === 'a') {
      var href = safeLink(source.getAttribute('href'));
      if (href) node.setAttribute('href', href);
      node.setAttribute('target', '_blank');
      node.setAttribute('rel', 'noopener noreferrer');
    }
    if (tag === 'img') {
      var attachmentId = safeToken(source.getAttribute('data-attachment-id'));
      var src = safeImageSrc(source.getAttribute('src'));
      node.setAttribute('alt', toText(source.getAttribute('alt')));
      node.className = 'rich-image';
      if (attachmentId) {
        node.setAttribute('data-attachment-id', attachmentId);
        if (!src && state.sessionToken) {
          node.classList.add('rich-image--pending');
          api('/api/s/session/attachments/'
            + encodeURIComponent(attachmentId) + '/signed-url').then(function (data) {
            if (!node.parentNode || !data || !safeImageSrc(data.url)) return;
            node.setAttribute('src', data.url);
            node.classList.remove('rich-image--pending');
          }).catch(function () { /* 签名地址不可用时保留占位 */ });
        }
      }
      if (src) node.setAttribute('src', src);
    }
    target.appendChild(node);
    if (tag === 'br' || tag === 'img') return;
    Array.prototype.forEach.call(source.childNodes, function (child) { appendSafeRichNode(child, node); });
  }

  function renderSafeRich(container, html, fallback) {
    if (!container) return container;
    clear(container);
    var fragment = document.createDocumentFragment();
    if (typeof DOMParser !== 'undefined') {
      var doc = new DOMParser().parseFromString(toText(html), 'text/html');
      var body = doc && doc.body ? doc.body : null;
      if (body) Array.prototype.forEach.call(body.childNodes, function (child) { appendSafeRichNode(child, fragment); });
    } else {
      fragment.appendChild(document.createTextNode(toText(html)));
    }
    if (!fragment.firstChild && fallback) fragment.appendChild(document.createTextNode(toText(fallback)));
    container.appendChild(fragment);
    return container;
  }

  function escapeHtml(value) {
    return toText(value)
      .replace(/&/g, '&amp;')
      .replace(/</g, '&lt;')
      .replace(/>/g, '&gt;')
      .replace(/"/g, '&quot;');
  }

  function safeImageSourceForSave(value) {
    var text = toText(value).trim();
    if (!text) return '';
    if (text.charAt(0) === '/' && text.indexOf('//') !== 0 && text.indexOf('..') === -1) return text;
    var safe = safeImageSrc(text);
    if (!safe) return '';
    try {
      var url = new URL(safe);
      if (url.origin !== window.location.origin) return '';
      return url.pathname + url.search;
    } catch (error) { return ''; }
  }

  function serializeRichNode(node) {
    if (!node) return '';
    if (node.nodeType === 3) return escapeHtml(node.nodeValue || '');
    if (node.nodeType !== 1) return '';
    var rawTag = toText(node.tagName).toLowerCase();
    if (rawTag === 'script' || rawTag === 'iframe' || rawTag === 'object' || rawTag === 'embed' || rawTag === 'style') return '';
    var tag = RICH_ALIASES[rawTag] || rawTag;
    var style = toText(node.getAttribute('style')).toLowerCase();
    if (tag === 'span') {
      if (/text-decoration[^;]*underline/.test(style)) tag = 'u';
      else if (/font-weight\s*:\s*(bold|[6-9]00)/.test(style)) tag = 'strong';
      else if (/font-style\s*:\s*italic/.test(style)) tag = 'em';
    }
    var children = Array.prototype.map.call(node.childNodes, serializeRichNode).join('');
    if (!RICH_TAGS[tag]) return children;
    var attrs = '';
    if (tag === 'a') {
      var href = safeLink(node.getAttribute('href'));
      if (href) attrs += ' href="' + escapeHtml(href) + '"';
    }
    if (tag === 'img') {
      var attachmentId = safeToken(node.getAttribute('data-attachment-id'));
      var src = safeImageSourceForSave(node.getAttribute('src'));
      if (attachmentId) attrs += ' data-attachment-id="' + escapeHtml(attachmentId) + '"';
      if (src) attrs += ' src="' + escapeHtml(src) + '"';
      attrs += ' alt="' + escapeHtml(node.getAttribute('alt') || '') + '"';
      return '<img' + attrs + '>';
    }
    if (tag === 'br') return '<br>';
    return '<' + tag + attrs + '>' + children + '</' + tag + '>';
  }

  function getRichHtml(editable) {
    if (!editable) return '';
    return Array.prototype.map.call(editable.childNodes, serializeRichNode).join('');
  }

  function setRichContent(editable, html) {
    if (!editable) return;
    clear(editable);
    var fragment = document.createDocumentFragment();
    if (typeof DOMParser !== 'undefined') {
      var doc = new DOMParser().parseFromString(toText(html), 'text/html');
      var body = doc && doc.body ? doc.body : null;
      if (body) Array.prototype.forEach.call(body.childNodes, function (child) { appendSafeRichNode(child, fragment); });
    } else {
      fragment.appendChild(document.createTextNode(toText(html)));
    }
    editable.appendChild(fragment);
  }

  function uuid() {
    if (window.crypto && typeof window.crypto.randomUUID === 'function') return window.crypto.randomUUID();
    return 'idem-' + Date.now().toString(36) + '-' + Math.random().toString(36).slice(2);
  }

  function storageKey(suffix) {
    return 'wj.answer.' + shareHash + '.' + suffix;
  }

  function getStored(suffix, fallback) {
    try {
      var raw = localStorage.getItem(storageKey(suffix));
      if (raw === null || raw === '') return fallback;
      return JSON.parse(raw);
    } catch (error) {
      return fallback;
    }
  }

  function setStored(suffix, value) {
    try { localStorage.setItem(storageKey(suffix), JSON.stringify(value)); } catch (error) { /* 忽略存储异常 */ }
  }

  function removeStored(suffix) {
    try { localStorage.removeItem(storageKey(suffix)); } catch (error) { /* 忽略存储异常 */ }
  }

  function ApiError(status, payload, fallback) {
    var body = payload && typeof payload === 'object' ? payload : {};
    this.name = 'ApiError';
    this.status = status;
    this.code = toText(body.code) || 'REQUEST_FAILED';
    this.message = toText(body.message) || fallback || '请求失败';
    this.errors = body.errors || {};
    this.traceId = toText(body.trace_id);
  }
  ApiError.prototype = Object.create(Error.prototype);
  ApiError.prototype.constructor = ApiError;

  function api(path, options) {
    var opts = options || {};
    var method = (opts.method || 'GET').toUpperCase();
    var headers = { Accept: 'application/json' };
    var body = opts.body;
    var isForm = typeof FormData !== 'undefined' && body instanceof FormData;
    if (body !== undefined && body !== null && !isForm) {
      headers['Content-Type'] = 'application/json';
      body = JSON.stringify(body);
    }
    if (opts.idempotencyKey) headers['Idempotency-Key'] = opts.idempotencyKey;
    if (shareHash) headers['X-Share-Hash'] = shareHash;
    if (state.sessionToken && state.sessionToken !== 'cookie') headers['X-Answer-Session'] = state.sessionToken;
    if (method === 'GET') {
      path += (path.indexOf('?') === -1 ? '?' : '&') + '_t=' + Date.now().toString(36);
    }

    return fetch(path, { method: method, headers: headers, body: body, credentials: 'same-origin' })
      .then(function (response) {
        return response.text().then(function (raw) {
          var payload = null;
          try { payload = raw ? JSON.parse(raw) : null; } catch (error) {
            throw new ApiError(response.status, null, '服务返回了无法解析的内容');
          }
          if (!response.ok || !payload || payload.code !== 'OK') {
            throw new ApiError(response.status, payload, '请求失败（HTTP ' + response.status + '）');
          }
          return payload.data;
        });
      })
      .catch(function (error) {
        if (error instanceof ApiError) throw error;
        throw new ApiError(0, null, '网络连接失败，请检查网络后重试');
      });
  }

  function apiUpload(path, form, onProgress) {
    return new Promise(function (resolve, reject) {
      var xhr = new XMLHttpRequest();
      xhr.open('POST', path, true);
      xhr.withCredentials = true;
      xhr.setRequestHeader('Accept', 'application/json');
      if (shareHash) xhr.setRequestHeader('X-Share-Hash', shareHash);
      if (state.sessionToken && state.sessionToken !== 'cookie') {
        xhr.setRequestHeader('X-Answer-Session', state.sessionToken);
      }
      if (xhr.upload && typeof xhr.upload.addEventListener === 'function') {
        xhr.upload.addEventListener('progress', function (event) {
          if (typeof onProgress !== 'function' || !event.lengthComputable || !event.total) return;
          onProgress(Math.max(0, Math.min(100, Math.round(event.loaded * 100 / event.total))));
        });
      }
      xhr.onload = function () {
        var payload = null;
        try { payload = xhr.responseText ? JSON.parse(xhr.responseText) : null; } catch (error) {
          reject(new ApiError(xhr.status, null, '服务返回了无法解析的内容'));
          return;
        }
        if (xhr.status < 200 || xhr.status >= 300 || !payload || payload.code !== 'OK') {
          reject(new ApiError(xhr.status, payload, '上传失败（HTTP ' + xhr.status + '）'));
          return;
        }
        resolve(payload.data);
      };
      xhr.onerror = function () { reject(new ApiError(0, null, '网络连接失败，请检查网络后重试')); };
      xhr.send(form);
    });
  }

  function collectMessages(value, output) {
    output = output || [];
    if (value === null || value === undefined) return output;
    if (Array.isArray(value)) {
      value.forEach(function (item) { collectMessages(item, output); });
      return output;
    }
    if (typeof value === 'object') {
      Object.keys(value).forEach(function (key) { collectMessages(value[key], output); });
      return output;
    }
    var text = toText(value);
    if (text && output.indexOf(text) === -1) output.push(text);
    return output;
  }

  function errorMessage(error) {
    var err = error || {};
    var message = toText(err.message) || '请求失败';
    if (err.status === 422) {
      var details = collectMessages(err.errors, []);
      if (details.length) message += '：' + details.slice(0, 4).join('；');
    }
    if (err.traceId) message += '（trace: ' + err.traceId.slice(0, 8) + '）';
    return message;
  }

  function toast(message, type) {
    if (!toastRoot) return;
    var kind = type || 'info';
    var marks = { success: '✓', error: '!', warning: '!', info: 'i' };
    var node = el('div', { class: 'toast toast--' + kind },
      el('strong', { text: marks[kind] || marks.info }),
      document.createTextNode(' ' + toText(message))
    );
    toastRoot.appendChild(node);
    window.setTimeout(function () {
      if (node.parentNode) node.parentNode.removeChild(node);
    }, 4200);
  }

  function openModal(options) {
    var opts = options || {};
    if (!modalRoot) return function () {};
    var overlay = el('div', { class: 'modal-overlay' });
    var body = opts.body || el('div');
    var card = el('div', { class: 'modal-card' + (opts.wide ? ' modal-card--wide' : '') });
    var closed = false;

    function close() {
      if (closed) return;
      closed = true;
      if (overlay.parentNode) overlay.parentNode.removeChild(overlay);
      document.removeEventListener('keydown', onKey);
    }

    function onKey(event) { if (event.key === 'Escape') close(); }

    var closeButton = el('button', { class: 'modal-close', type: 'button', text: '×', 'aria-label': '关闭', onclick: close });
    card.appendChild(el('div', { class: 'modal-head' }, el('h3', { text: opts.title || '提示' }), closeButton));
    card.appendChild(el('div', { class: 'modal-body' }, body));

    var actions = opts.actions || [{ label: '关闭', onClick: close }];
    var foot = el('div', { class: 'modal-foot' });
    actions.forEach(function (action) {
      var button = el('button', {
        type: 'button',
        class: 'button' + (action.primary ? ' button--primary' : '') + (action.danger ? ' button--danger' : ''),
        text: action.label
      });
      button.addEventListener('click', function () {
        if (action.onClick) {
          Promise.resolve()
            .then(function () { return action.onClick(close, button); })
            .catch(function (error) { toast(errorMessage(error), 'error'); });
        } else {
          close();
        }
      });
      foot.appendChild(button);
    });
    card.appendChild(foot);
    overlay.appendChild(card);
    overlay.addEventListener('click', function (event) { if (event.target === overlay) close(); });
    modalRoot.appendChild(overlay);
    document.addEventListener('keydown', onKey);
    var firstInput = body.querySelector('input, textarea, select');
    if (firstInput) firstInput.focus();
    return close;
  }

  function renderLoading(message) {
    clear(app);
    app.appendChild(el('div', { class: 'loading-state' },
      el('div', { class: 'boot-spinner', 'aria-hidden': 'true' }),
      el('p', { text: message || '正在加载…' })
    ));
  }

  function hardReload() {
    var current = new URL(window.location.href);
    current.searchParams.set('_r', String(Date.now()));
    window.location.replace(current.pathname + current.search + current.hash);
  }

  function renderBlock(title, message, retryLabel, onRetry) {
    clear(app);
    var host = el('div', { class: 'block-state' },
      el('h2', { text: title }),
      el('p', { text: message })
    );
    if (onRetry) {
      var button = el('button', { class: 'button button--primary', type: 'button', text: retryLabel || '重试' });
      button.addEventListener('click', onRetry);
      host.appendChild(button);
    }
    app.appendChild(host);
  }

  function renderUpdatedLink(link) {
    var target = toText(link && link.new_share_url);
    var message = toText(link && link.message) || '问卷已更新，请使用新链接继续填写';
    if (!target) {
      renderBlock('问卷已更新', message, '重新加载', hardReload);
      return;
    }
    var redirected = false;
    function go() {
      if (redirected) return;
      redirected = true;
      var next = new URL(target, window.location.href);
      var current = new URL(window.location.href);
      current.searchParams.forEach(function (value, key) {
        if (key !== 'v') next.searchParams.set(key, value);
      });
      window.location.replace(next.pathname + next.search);
    }
    renderBlock('问卷已更新', message + '，3 秒后自动前往新链接。', '立即前往', go);
    window.setTimeout(go, 3000);
  }

  function renderQueryHome(link) {
    clear(app);
    var card = el('div', { class: 'query-card' });
    card.appendChild(el('h1', { class: 'query-title', text: toText(link.title) || '信息查询' }));
    card.appendChild(el('p', { class: 'query-desc', text: toText(link.description) || '请输入关键字查询结果。' }));

    var input = el('input', {
      class: 'input query-input',
      type: 'search',
      placeholder: '请输入准考证号、姓名或关键字',
      autocomplete: 'off'
    });
    var button = el('button', { class: 'button button--primary query-button', type: 'button', text: '查询' });
    var results = el('div', { class: 'query-results' });
    var searchBar = el('div', { class: 'query-search' });
    searchBar.appendChild(input);
    searchBar.appendChild(button);

    button.addEventListener('click', function () {
      var keyword = toText(input.value).trim();
      if (!keyword) {
        toast('请输入查询关键字', 'warning');
        input.focus();
        return;
      }
      clear(results);
      results.appendChild(el('div', { class: 'query-loading', text: '正在查询…' }));
      api('/api/s/links/' + encodeURIComponent(shareHash) + '/query', {
        method: 'POST',
        body: { keyword: keyword, ch: channelCode }
      }).then(function (data) {
        renderQueryResults(data, results);
      }).catch(function (error) {
        clear(results);
        results.appendChild(el('div', { class: 'query-empty', text: errorMessage(error) }));
      });
    });
    input.addEventListener('keydown', function (event) {
      if (event.key === 'Enter') button.click();
    });

    card.appendChild(searchBar);
    card.appendChild(results);
    app.appendChild(card);
    input.focus();
  }

  function renderQueryResults(data, results) {
    clear(results);
    var payload = data || {};
    var items = payload.items || [];
    if (!items.length) {
      results.appendChild(el('div', { class: 'query-empty', text: '未找到匹配结果，请检查关键字后重试。' }));
      return;
    }
    results.appendChild(el('div', {
      class: 'query-summary',
      text: '共找到 ' + number(payload.total, items.length) + ' 条结果' + (payload.has_more ? '（仅显示前 50 条）' : '')
    }));
    items.forEach(function (item) {
      var card = el('article', { class: 'query-result-card' });
      if (item.title) card.appendChild(el('h2', { class: 'query-result-title', text: toText(item.title) }));
      var grid = el('div', { class: 'query-grid' });
      (item.cells || []).forEach(function (cell) {
        var field = el('div', { class: 'query-field' });
        field.appendChild(el('span', { class: 'query-label', text: toText(cell.label) }));
        var value = cell.value;
        if (cell.type === 'image' && value && value.url) {
          var src = safeImageSrc(value.url);
          if (src) {
            var image = el('img', { class: 'query-image', alt: toText(cell.label) });
            image.src = src;
            image.addEventListener('click', function () { openLightbox(image); });
            field.appendChild(image);
          } else {
            field.appendChild(el('span', { class: 'query-value', text: '图片不可用' }));
          }
        } else {
          field.appendChild(el('span', { class: 'query-value', text: toText(value) }));
        }
        grid.appendChild(field);
      });
      card.appendChild(grid);
      results.appendChild(card);
    });
  }

  function applyAnswerTheme(theme) {
    var source = theme && typeof theme === 'object' ? theme : {};
    var root = document.documentElement;
    var isHex = function (value) { return /^#[0-9A-Fa-f]{6}$/.test(String(value || '')); };
    var accent = isHex(source.color) ? source.color : '#2563eb';
    var textColor = isHex(source.text_color) ? source.text_color : (isHex(source.color) ? source.color : '#15233b');
    var values = {
      '--answer-bg': isHex(source.background_color) ? source.background_color : '#f5f7fb',
      '--answer-font': /^[\p{L}\p{N} ,'"\-\.]+$/u.test(String(source.font_family || '')) ? source.font_family : 'system-ui, sans-serif',
      '--answer-size': /^\d{1,3}(px|rem|em)$/.test(String(source.font_size || '')) ? source.font_size : '16px',
      '--answer-color': textColor,
      '--answer-spacing': /^-?\d{1,3}(px|rem|em)?$/.test(String(source.letter_spacing || '')) ? source.letter_spacing : '0',
      '--answer-align': ['left', 'center', 'right', 'justify'].indexOf(String(source.text_align || '')) !== -1 ? source.text_align : 'left',
      '--brand': accent,
      '--brand-dark': accent,
      '--answer-header-bg': isHex(source.header_background)
        ? 'linear-gradient(135deg, ' + source.header_background + ', ' + source.header_background + ')'
        : 'linear-gradient(135deg, #1d4ed8, #2563eb 58%, #4f7cff)'
    };
    Object.keys(values).forEach(function (key) { root.style.setProperty(key, values[key]); });
  }

  function init() {
    if (app) app.addEventListener('click', onRichImageClick);
    registerAntiCheat();
    if (!shareHash) {
      renderBlock('链接无效', '请在正确的问卷链接中打开本页。');
      return;
    }
    removeStored('session');
    renderLoading('正在加载问卷信息…');
    loadLink().then(function (link) {
      state.link = link;
      if (link.updated === true) {
        renderUpdatedLink(link);
        return;
      }
      state.settings = link.settings && typeof link.settings === 'object' ? link.settings : {};
      state.answerTheme = link.answer_theme && typeof link.answer_theme === 'object' ? link.answer_theme : {};
      applyAnswerTheme(state.answerTheme);
      if (toText(link.type) === 'query') {
        renderQueryHome(link);
        return;
      }
      return resumeSession().catch(function () {
        state.sessionToken = '';
        return startSession();
      });
    }).catch(function (error) {
      renderBlock('无法打开问卷', errorMessage(error), '重新加载', hardReload);
      toast(errorMessage(error), 'error');
    });
  }

  function registerAntiCheat() {
    document.addEventListener('visibilitychange', function () {
      if (document.hidden) reportCheatEvent('blur', '已记录切屏行为');
    });
    window.addEventListener('blur', function () { reportCheatEvent('blur', '已记录切屏行为'); });
    [
      { type: 'copy', message: '已记录复制行为' },
      { type: 'paste', message: '已记录粘贴行为' },
      { type: 'cut', message: '已记录剪切行为' },
      { type: 'contextmenu', message: '已记录右键菜单行为' }
    ].forEach(function (item) {
      document.addEventListener(item.type, function () { reportCheatEvent(item.type, item.message); });
    });
  }

  function makeEventId() {
    if (window.crypto && typeof window.crypto.randomUUID === 'function') {
      return window.crypto.randomUUID();
    }
    return Date.now().toString(36) + '-' + Math.random().toString(36).slice(2);
  }

  function reportCheatEvent(type, message) {
    if (!isExamSession() || !state.sessionToken || state.submitting || state.examExpired) return;
    var eventId = makeEventId();
    state.cheatCount += 1;
    updateCheatCount();
    toast(message, 'warning');
    api('/api/s/session/events', {
      method: 'POST',
      body: { type: type, event_id: eventId }
    }).then(function (data) {
      if (data && typeof data.count === 'number') {
        state.cheatCount = data.count;
        updateCheatCount();
      }
    }).catch(function () { /* 上报失败时静默 */ });
  }

  function updateCheatCount() {
    if (state.cheatNode) state.cheatNode.textContent = String(state.cheatCount);
  }

  function isExamSession() {
    return !!(state.exam && typeof state.exam === 'object');
  }

  function parseTime(value) {
    var text = toText(value);
    if (!text) return 0;
    var time = new Date(text).getTime();
    if (isFinite(time)) return time;
    time = new Date(text.replace(/-/g, '/').replace('T', ' ')).getTime();
    return isFinite(time) ? time : 0;
  }

  function formatExamTime(value) {
    var time = parseTime(value);
    if (!time) return toText(value) || '—';
    return new Date(time).toLocaleString('zh-CN', { month: '2-digit', day: '2-digit', hour: '2-digit', minute: '2-digit' });
  }

  function formatClock(milliseconds) {
    var total = Math.max(0, Math.floor(milliseconds / 1000));
    var hours = Math.floor(total / 3600);
    var minutes = Math.floor((total % 3600) / 60);
    var seconds = total % 60;
    function pad(value) { return value < 10 ? '0' + value : String(value); }
    return pad(hours) + ':' + pad(minutes) + ':' + pad(seconds);
  }

  function loadLink() {
    return api('/api/s/links/' + encodeURIComponent(shareHash));
  }

  function needsPassword(link) {
    if (!link) return false;
    if (link.requires_password === true || link.requires_password === 'true' || link.requires_password === 1) return true;
    var settings = link.settings || {};
    return !!(
      settings.requires_password ||
      settings.require_password ||
      settings.access_password_required ||
      settings.password_required
    );
  }

  function startSession() {
    if (needsPassword(state.link)) {
      return showPasswordModal().then(function (password) {
        if (password === null) {
          renderBlock('需要访问密码', '本问卷受密码保护，请输入密码后继续。', '重新输入', startSession);
          return null;
        }
        return createSession(password);
      });
    }
    return createSession('');
  }

  function showPasswordModal() {
    return new Promise(function (resolve) {
      var errorNode = el('div', { class: 'form-error' });
      var password = el('input', { class: 'input', type: 'password', autocomplete: 'current-password', placeholder: '请输入访问密码' });
      var body = el('div', { class: 'modal-form' },
        el('p', { text: '本问卷设置了访问密码，请输入后开始作答。' }),
        el('div', { class: 'field' }, el('label', { text: '访问密码' }), password),
        errorNode
      );
      var finished = false;
      function done(value) {
        if (finished) return;
        finished = true;
        resolve(value);
      }
      openModal({
        title: '访问验证',
        body: body,
        actions: [
          { label: '取消', onClick: function (close) { done(null); close(); } },
          {
            label: '开始作答',
            primary: true,
            onClick: function (close) {
              if (!password.value) {
                clear(errorNode);
                errorNode.appendChild(el('div', { class: 'form-error', text: '请输入访问密码' }));
                return false;
              }
              return createSession(password.value).then(function (result) {
                done(result);
                close();
                return result;
              }).catch(function (error) {
                clear(errorNode);
                errorNode.appendChild(el('div', { class: 'form-error', text: errorMessage(error) }));
                toast(errorMessage(error), 'error');
                return false;
              });
            }
          }
        ]
      });
      password.addEventListener('keydown', function (event) {
        if (event.key === 'Enter') {
          event.preventDefault();
          var confirmButton = modalRoot.querySelector('.modal-foot .button--primary');
          if (confirmButton) confirmButton.click();
        }
      });
    });
  }

  function createSession(password) {
    var body = {};
    if (channelCode) body.ch = channelCode;
    if (invitationToken) body.invitation_token = invitationToken;
    if (password) body.access_password = password;
    return api('/api/s/links/' + encodeURIComponent(shareHash) + '/sessions', {
      method: 'POST',
      body: body
    }).then(function (data) {
      state.sessionToken = safeToken(data && data.session_token) || 'cookie';
      return loadQuestions();
    }).then(function () {
      return true;
    });
  }

  function resumeSession() {
    return checkResult().then(function (submitted) {
      if (submitted) {
        state.sessionToken = 'cookie';
        return true;
      }
      state.sessionToken = 'cookie';
      return loadQuestions();
    });
  }

  function checkResult() {
    return api('/api/s/session/result').then(function (result) {
      renderSuccess(result || {});
      return true;
    }).catch(function () {
      return false;
    });
  }

  function loadQuestions() {
    renderLoading('正在加载题目…');
    state.visibleMap = {};
    state.hiddenMap = {};
    state.hiddenOptionMap = {};
    state.hasVisibilityMap = false;
    state.hasLogic = false;
    return api('/api/s/session/questions').then(function (data) {
      var payload = data || {};
      state.hasLogic = Array.isArray(payload.logic) && payload.logic.length > 0;
      state.exam = payload.exam && typeof payload.exam === 'object' ? payload.exam : null;
      state.examExpired = false;
      state.cheatCount = isExamSession() ? number(state.exam.cheat_count, 0) : 0;
      state.questions = Array.isArray(payload.groups) ? payload.groups.map(normalizeGroup) : [];
      state.settings = payload.settings && typeof payload.settings === 'object' ? payload.settings : (state.settings || {});
      state.questionMap = {};
      state.questions.forEach(function (group) {
        group.questions.forEach(function (question) { state.questionMap[normalizeCode(question.code)] = question; });
      });
      applyVisibilityPayload(payload);
      renderForm();
      return loadDraftAnswers();
    });
  }

  function normalizeGroup(raw) {
    var group = raw && typeof raw === 'object' ? raw : {};
    return {
      title: toText(group.title) || '问卷题目',
      description: toText(group.description),
      questions: Array.isArray(group.questions) ? group.questions.map(normalizeQuestion) : []
    };
  }

  function normalizeQuestion(raw) {
    var question = raw && typeof raw === 'object' ? raw : {};
    var settings = question.settings && typeof question.settings === 'object' ? question.settings : {};
    return {
      code: normalizeCode(question.code),
      type: toText(question.type) || 'text',
      title: toText(question.title) || '未命名题目',
      description: toText(question.description),
      required: question.required !== false,
      settings: settings,
      options: Array.isArray(question.options) ? question.options.map(function (option) {
        var item = option && typeof option === 'object' ? option : {};
        return {
          code: toText(item.code),
          label: toText(item.label),
          score: item.score,
          is_other: !!item.is_other,
          quota: item.quota === undefined || item.quota === null ? null : number(item.quota, 0),
          quota_used: item.quota_used === undefined || item.quota_used === null ? undefined : number(item.quota_used, 0),
          quota_remaining: item.quota_remaining === undefined || item.quota_remaining === null
            ? null : number(item.quota_remaining, 0)
        };
      }) : []
    };
  }

  function applyVisibilityPayload(payload) {
    var visible = payload.visible_question_codes;
    var hidden = payload.hidden_question_codes;
    var hiddenOptions = payload.hidden_option_codes;
    if (!Array.isArray(visible) && !Array.isArray(hidden) && !Array.isArray(hiddenOptions)) return;
    var nextVisible = {};
    var nextHidden = {};
    var nextHiddenOptions = {};
    if (Array.isArray(visible)) visible.forEach(function (code) { nextVisible[normalizeCode(code)] = true; });
    if (Array.isArray(hidden)) hidden.forEach(function (code) { nextHidden[normalizeCode(code)] = true; });
    if (Array.isArray(hiddenOptions)) hiddenOptions.forEach(function (key) {
      var parts = toText(key).split(':');
      if (parts.length === 2) nextHiddenOptions[normalizeCode(parts[0]) + ':' + normalizeCode(parts[1])] = true;
    });
    state.visibleMap = nextVisible;
    state.hiddenMap = nextHidden;
    state.hiddenOptionMap = nextHiddenOptions;
    state.hasVisibilityMap = Array.isArray(visible) || Array.isArray(hidden);
  }

  function visibleOptions(question) {
    var code = normalizeCode(question.code);
    return (question.options || []).filter(function (option) {
      return !state.hiddenOptionMap[code + ':' + normalizeCode(option.code)];
    });
  }

  function isVisible(question) {
    var code = normalizeCode(question.code);
    if (state.hiddenMap[code]) return false;
    if (state.hasVisibilityMap && !state.visibleMap[code] && !NON_ANSWER[question.type]) return false;
    return true;
  }

  function visibleQuestions() {
    var list = [];
    state.questions.forEach(function (group) {
      group.questions.forEach(function (question) {
        if (isVisible(question) && !NON_ANSWER[question.type]) list.push(question);
      });
    });
    return list;
  }

  function renderForm() {
    clear(app);
    var shell = el('div', { class: 'survey-shell' });
    shell.appendChild(renderHeader());
    if (isExamSession()) shell.appendChild(renderExamBar());

    if (state.settings.show_progress !== false) {
      state.progressFill = el('div', { class: 'progress-fill' });
      state.progressText = el('span', { text: '0 / 0' });
      shell.appendChild(el('div', { class: 'progress-wrap' },
        el('div', { class: 'progress-head' }, el('span', { text: '填写进度' }), state.progressText),
        el('div', { class: 'progress-track' }, state.progressFill)
      ));
    } else {
      state.progressFill = null;
      state.progressText = null;
    }

    state.questions.forEach(function (group) {
      var questions = group.questions.filter(isVisible);
      if (!questions.length) return;
      shell.appendChild(el('div', { class: 'group-heading' },
        el('h2', { text: group.title }),
        group.description ? el('p', { text: group.description }) : null
      ));
      questions.forEach(function (question) { shell.appendChild(renderQuestion(question)); });
    });

    state.saveStatus = el('div', { class: 'save-status', text: '' });
    state.submitLabel = isExamSession() ? '交卷' : '提交答卷';
    state.submitButton = el('button', { class: 'submit-button', type: 'button', text: state.submitLabel });
    state.submitButton.addEventListener('click', function () {
      if (isExamSession()) confirmExamSubmit();
      else submit();
    });
    shell.appendChild(el('div', { class: 'submit-bar' },
      state.saveStatus,
      state.submitButton,
      el('div', { class: 'submit-note', text: isExamSession() ? '交卷前请确认答案已填写完整' : '提交前请确保必答题已填写' })
    ));
    app.appendChild(shell);
    applyAnswersToDom();
    updateProgress();
    startExamTimer();
  }

  function renderExamBar() {
    var exam = state.exam || {};
    clearExamTimer();
    state.examDeadline = parseTime(exam.deadline_at);
    var countdown = el('strong', {
      class: 'exam-countdown',
      text: state.examDeadline ? formatClock(state.examDeadline - Date.now()) : '不限时'
    });
    state.countdownNode = countdown;
    var cheatNode = el('strong', { text: String(state.cheatCount) });
    state.cheatNode = cheatNode;
    var attemptText = exam.attempt_no === undefined || exam.attempt_no === null ? '—' : String(exam.attempt_no);
    var passText = exam.pass_score === undefined || exam.pass_score === null ? '—' : String(exam.pass_score);
    return el('div', { class: 'exam-bar' },
      el('div', { class: 'exam-bar-item' }, el('span', { text: '剩余时间' }), countdown),
      el('span', { class: 'exam-badge', text: '第 ' + attemptText + ' 次作答' }),
      el('span', { class: 'exam-badge' }, el('span', { text: '切屏 ' }), cheatNode, el('span', { text: ' 次' })),
      el('span', { class: 'exam-badge', text: '及格分 ' + passText })
    );
  }

  function startExamTimer() {
    clearExamTimer();
    if (!isExamSession() || !state.examDeadline || state.examExpired) return;
    state.examTimer = window.setInterval(tickExamTime, 1000);
    if (state.examDeadline - Date.now() <= 0) window.setTimeout(tickExamTime, 0);
  }

  function tickExamTime() {
    var remaining = state.examDeadline - Date.now();
    if (state.countdownNode) state.countdownNode.textContent = formatClock(remaining);
    if (remaining > 0) return;
    clearExamTimer();
    if (state.examExpired) return;
    state.examExpired = true;
    if (state.countdownNode) state.countdownNode.textContent = '00:00:00';
    toast('考试时间已结束，正在自动交卷', 'warning');
    submit(true);
  }

  function clearExamTimer() {
    if (!state.examTimer) return;
    window.clearInterval(state.examTimer);
    state.examTimer = null;
  }

  function confirmExamSubmit() {
    var questions = visibleQuestions();
    var unanswered = questions.filter(function (question) { return !hasAnswer(question.code); }).length;
    var remaining = state.examDeadline ? formatClock(state.examDeadline - Date.now()) : '不限时';
    openModal({
      title: '确认交卷',
      body: el('div', { class: 'exam-confirm' },
        el('p', { text: '交卷后将无法继续修改答案，确定现在交卷吗？' }),
        el('p', { text: '未答题数：' + unanswered + ' / ' + questions.length }),
        el('p', { text: '剩余时间：' + remaining })
      ),
      actions: [
        { label: '继续答题', onClick: function (close) { close(); } },
        { label: '确认交卷', primary: true, onClick: function (close) { close(); submit(); } }
      ]
    });
  }

  function renderHeader() {
    var link = state.link || {};
    var theme = state.answerTheme || {};
    var brand = el('div', { class: 'hero-brand' });
    if (toText(theme.logo_url)) {
      brand.appendChild(el('img', { class: 'hero-logo', src: toText(theme.logo_url), alt: '问卷 Logo' }));
    } else {
      brand.appendChild(el('span', { class: 'hero-brand-mark' }, el('img', { src: '/static/brand/logo-mark.svg', alt: '' })));
    }
    brand.appendChild(el('span', { text: toText(theme.header_text) || '轻舟调研' }));
    var header = el('div', { class: 'hero-card' },
      brand,
      el('h1', { text: toText(link.title) || '在线问卷' }),
      renderSafeRich(el('p', { class: 'hero-desc' }), toText(link.description), '感谢您的参与，请按真实情况填写。'),
      el('div', { class: 'hero-meta' },
        el('span', { text: ANSWER_TYPE_LABELS[toText(link.type)] || '问卷' }),
        el('span', { text: (state.hasLogic ? '当前 ' : '共 ') + visibleQuestions().length + ' 道题' })
      )
    );
    return header;
  }

  function closestByClass(node, className) {
    var current = node;
    while (current && current !== document) {
      if (current.classList && current.classList.contains(className)) return current;
      current = current.parentNode;
    }
    return null;
  }

  function openLightbox(image) {
    if (!image) return;
    var caption = toText(image.getAttribute('alt'));
    function show(src) {
      if (!src || !safeImageSrc(src)) {
        toast('图片暂时无法预览', 'warning');
        return;
      }
      openModal({
        title: caption || '图片预览',
        wide: true,
        body: el('div', { class: 'lightbox-body' },
          el('img', { class: 'lightbox-image', src: src, alt: caption })
        )
      });
    }
    var src = safeImageSrc(image.getAttribute('src'));
    if (src) {
      show(src);
      return;
    }
    var id = safeToken(image.getAttribute('data-attachment-id'));
    if (!id || !state.sessionToken) {
      toast('图片暂时无法预览', 'warning');
      return;
    }
    api('/api/s/session/attachments/'
      + encodeURIComponent(id) + '/signed-url').then(function (data) {
      show(data && data.url ? data.url : '');
    }).catch(function (error) { toast(errorMessage(error), 'error'); });
  }

  function onRichImageClick(event) {
    var image = closestByClass(event.target, 'rich-image');
    if (!image) return;
    event.preventDefault();
    openLightbox(image);
  }

  function openAnswerImageUpload(options) {
    var opts = options || {};
    var fileInput = el('input', { class: 'input', type: 'file', accept: 'image/png,image/jpeg,image/gif,image/webp' });
    var errorNode = el('div', { class: 'form-error' });
    var statusNode = el('div', { class: 'upload-status', text: '请选择图片文件' });
    var progressFill = el('div', { class: 'upload-progress-fill' });
    var progress = el('div', { class: 'upload-progress' }, progressFill);
    var retryButton = el('button', { class: 'button', type: 'button', text: '重试上传' });
    retryButton.style.display = 'none';
    var retryTask = null;

    function setProgress(value) { progressFill.style.width = Math.max(0, Math.min(100, value)) + '%'; }

    function upload(file) {
      errorNode.textContent = '';
      retryButton.style.display = 'none';
      statusNode.textContent = '正在申请上传凭证…';
      setProgress(0);
      return api('/api/s/session/uploads/sign', {
        method: 'POST',
        body: {
          question_code: opts.code,
          original_name: file.name,
          mime_type: file.type,
          size: file.size
        }
      }).then(function (credential) {
        if (!credential || !credential.key || !credential.token) throw new Error('上传凭证无效');
        statusNode.textContent = '正在上传…';
        var form = new FormData();
        form.append('key', toText(credential.key));
        form.append('token', toText(credential.token));
        form.append('question_code', toText(opts.code));
        form.append('file', file, file.name);
        var uploadUrl = credential.upload_url || ('/api/s/session/uploads/callback');
        return apiUpload(uploadUrl, form, setProgress);
      }).then(function (result) {
        if (!result || !result.id || !result.url) throw new Error('上传结果无效');
        statusNode.textContent = '上传完成';
        setProgress(100);
        if (typeof opts.onInsert === 'function') {
          opts.onInsert(el('img', {
            src: result.url,
            'data-attachment-id': result.id,
            alt: toText(file.name)
          }));
        }
        toast('图片已插入', 'success');
        return true;
      }).catch(function (error) {
        statusNode.textContent = '上传失败';
        errorNode.textContent = errorMessage(error);
        retryTask = function () { return upload(file); };
        retryButton.style.display = '';
        throw error;
      });
    }

    retryButton.addEventListener('click', function () {
      if (!retryTask) return;
      retryButton.disabled = true;
      var task = retryTask;
      task().catch(function () { retryButton.disabled = false; }).then(function () { retryButton.disabled = false; });
    });

    var body = el('div', { class: 'modal-form' },
      el('p', { class: 'field-hint', text: '仅支持 PNG、JPG、GIF、WebP 图片，单张不超过 10MB，每题最多 5 张。' }),
      el('div', { class: 'field' }, el('label', { text: '选择图片' }), fileInput),
      progress,
      statusNode,
      errorNode,
      retryButton
    );
    openModal({
      title: '插入图片',
      body: body,
      actions: [
        { label: '取消', onClick: function (close) { close(); } },
        {
          label: '上传并插入',
          primary: true,
          onClick: function (close, button) {
            var file = fileInput.files && fileInput.files[0] ? fileInput.files[0] : null;
            if (!file) {
              errorNode.textContent = '请选择图片文件';
              return false;
            }
            if (file.type.indexOf('image/') !== 0 || number(file.size, 0) > 10 * 1024 * 1024) {
              errorNode.textContent = '图片格式不支持或超过 10MB';
              return false;
            }
            if (opts.editable && opts.editable.querySelectorAll('img[data-attachment-id]').length >= 5) {
              errorNode.textContent = '每道题最多插入 5 张图片';
              return false;
            }
            button.disabled = true;
            return upload(file).then(function () {
              close();
              return true;
            }).catch(function () {
              button.disabled = false;
              return false;
            });
          }
        }
      ]
    });
  }

  function createAnswerRichField(question, code, initialHtml, onChange) {
    var editable = el('div', {
      class: 'rich-editor',
      contenteditable: 'true',
      role: 'textbox',
      'aria-label': '富文本答案'
    });
    setRichContent(editable, initialHtml);
    var toolbar = el('div', { class: 'rich-toolbar' });
    var savedRange = null;

    function commit() {
      if (typeof onChange === 'function') onChange(getRichHtml(editable));
    }
    function saveSelection() {
      var selection = window.getSelection ? window.getSelection() : null;
      if (selection && selection.rangeCount && editable.contains(selection.anchorNode)) {
        savedRange = selection.getRangeAt(0).cloneRange();
      }
    }
    function restoreSelection() {
      editable.focus();
      if (!savedRange) return;
      try {
        var selection = window.getSelection ? window.getSelection() : null;
        if (selection) {
          selection.removeAllRanges();
          selection.addRange(savedRange);
        }
      } catch (error) { savedRange = null; }
    }
    function runCommand(name, value) {
      if (typeof document.execCommand !== 'function') {
        toast('当前浏览器不支持该格式按钮', 'warning');
        return;
      }
      restoreSelection();
      document.execCommand(name, false, value || null);
      saveSelection();
      commit();
    }

    [
      { label: 'B', title: '加粗', command: 'bold', className: 'rich-button--bold' },
      { label: 'I', title: '斜体', command: 'italic', className: 'rich-button--italic' },
      { label: '• 列表', title: '项目列表', command: 'insertUnorderedList' }
    ].forEach(function (item) {
      var button = el('button', {
        class: 'rich-button ' + item.className,
        type: 'button',
        text: item.label,
        title: item.title
      });
      button.addEventListener('mousedown', function (event) { event.preventDefault(); });
      button.addEventListener('click', function () { runCommand(item.command); });
      toolbar.appendChild(button);
    });

    var linkButton = el('button', { class: 'rich-button', type: 'button', text: '链接', title: '插入链接' });
    linkButton.addEventListener('mousedown', function (event) { event.preventDefault(); });
    linkButton.addEventListener('click', function () {
      saveSelection();
      var input = el('input', { class: 'input', type: 'url', placeholder: 'https://example.com' });
      openModal({
        title: '插入链接',
        body: el('div', { class: 'field' }, el('label', { text: '链接地址' }), input),
        actions: [
          { label: '取消', onClick: function (close) { close(); } },
          {
            label: '插入',
            primary: true,
            onClick: function (close) {
              var href = safeLink(input.value);
              if (!href) {
                toast('请输入有效的 http/https 链接', 'warning');
                return false;
              }
              runCommand('createLink', href);
              close();
              return true;
            }
          }
        ]
      });
    });
    toolbar.appendChild(linkButton);

    var imageButton = el('button', { class: 'rich-button', type: 'button', text: '图片', title: '插入图片' });
    imageButton.addEventListener('mousedown', function (event) { event.preventDefault(); });
    imageButton.addEventListener('click', function () {
      saveSelection();
      openAnswerImageUpload({
        code: code,
        editable: editable,
        onInsert: function (imageNode) {
          restoreSelection();
          var range = savedRange;
          try {
            var selection = window.getSelection ? window.getSelection() : null;
            if (selection && selection.rangeCount) range = selection.getRangeAt(0);
          } catch (error) { /* 使用已保存选区 */ }
          if (range && range.commonAncestorContainer && editable.contains(range.commonAncestorContainer)) {
            range.deleteContents();
            range.insertNode(imageNode);
            range.setStartAfter(imageNode);
            range.collapse(true);
          } else {
            editable.appendChild(imageNode);
          }
          savedRange = null;
          commit();
        }
      });
    });
    toolbar.appendChild(imageButton);

    editable.addEventListener('input', commit);
    editable.addEventListener('keyup', saveSelection);
    editable.addEventListener('mouseup', saveSelection);
    return el('div', { class: 'rich-field' }, toolbar, editable);
  }

  function renderQuestion(question) {
    var code = normalizeCode(question.code);
    var card = el('div', { class: 'question-card' + (NON_ANSWER[question.type] ? (question.type === 'statement' ? ' statement-card' : ' page-break-card') : '') });
    card.setAttribute('data-question-code', code);
    card.setAttribute('data-question-type', question.type);

    if (question.type === 'page_break') {
      card.appendChild(el('span', { text: '下一部分' }));
      return card;
    }

    var title = el('h3', { class: 'question-title' });
    renderSafeRich(title, question.title, '未命名题目');
    if (question.required && !NON_ANSWER[question.type]) {
      title.appendChild(el('span', { class: 'required-mark', text: '*' }));
    }
    card.appendChild(title);
    if (question.description) card.appendChild(renderSafeRich(el('p', { class: 'question-desc' }), question.description));

    var inputHost = el('div');
    appendQuestionInput(inputHost, question, code);
    card.appendChild(inputHost);
    return card;
  }

  function plainRichText(html) {
    return toText(html)
      .replace(/<br\s*\/?>/gi, '\n')
      .replace(/<\/(?:p|div|li|h3|h4|h5|blockquote)>/gi, '\n')
      .replace(/<[^>]*>/g, '')
      .replace(/&nbsp;/g, ' ')
      .replace(/&amp;/g, '&')
      .replace(/&lt;/g, '<')
      .replace(/&gt;/g, '>')
      .replace(/\n{3,}/g, '\n\n')
      .trim();
  }

  function appendQuestionInput(host, question, code) {
    var type = question.type;
    var settings = question.settings || {};

    if (NON_ANSWER[type]) return;

    if (type === 'dropdown') {
      var select = el('select', { class: 'select' });
      select.appendChild(el('option', { value: '', text: '请选择' }));
      visibleOptions(question).forEach(function (option) {
        var optionNode = el('option', {
          value: option.code,
          text: (option.label || option.code) + optionQuotaLabel(option),
          disabled: isOptionFull(option)
        });
        select.appendChild(optionNode);
      });
      select.addEventListener('change', function () {
        var option = question.options.filter(function (item) { return item.code === select.value; })[0];
        handleChange(question, select.value, option ? option.label : '');
      });
      host.appendChild(select);
      return;
    }

    if (SINGLE_TYPES[type]) {
      var list = el('div', { class: 'choice-list' });
      var otherRow = null;
      var selectedCode = '';
      var syncOtherRow = function () {
        if (!otherRow) return;
        otherRow.style.display = selectedCode && isOtherOption(question, selectedCode) ? '' : 'none';
      };
      visibleOptions(question).forEach(function (option) {
        var full = isOptionFull(option);
        var input = el('input', { type: 'radio', name: 'q_' + code, value: option.code, disabled: full });
        input.addEventListener('change', function () {
          selectedCode = option.code;
          syncOtherRow();
          var field = otherRow ? otherRow.querySelector('[data-role="other-text"]') : null;
          handleChange(question, option.code, option.label, field ? field.value : '');
        });
        list.appendChild(el('label', { class: 'choice-item' + (full ? ' choice-item--full' : '') }, input,
          el('span', {},
            el('span', { class: 'choice-code', text: option.code + '.' }),
            el('span', { text: option.label || '选项' }),
            optionQuotaLabel(option) ? el('span', { class: 'option-quota-hint', text: optionQuotaLabel(option) }) : null
          )
        ));
        if (option.is_other) {
          otherRow = el('div', { class: 'other-input-row', style: { display: 'none' } },
            el('input', {
              class: 'input',
              type: 'text',
              maxlength: '200',
              placeholder: '请填写其他内容',
              'data-role': 'other-text'
            })
          );
          var otherField = otherRow.querySelector('[data-role="other-text"]');
          otherField.addEventListener('focus', function () { clearQuestionError(normalizeCode(question.code)); });
          otherField.addEventListener('input', function () {
            if (selectedCode && isOtherOption(question, selectedCode)) {
              handleChange(question, selectedCode, optionLabel(question, selectedCode), otherField.value);
            }
          });
          list.appendChild(otherRow);
        }
      });
      if (!visibleOptions(question).length) list.appendChild(el('div', { class: 'inline-error', text: '该题暂无可选项' }));
      host.appendChild(list);
      return;
    }

    if (type === 'ranking') {
      var rankingList = el('div', { class: 'ranking-list', 'data-role': 'ranking-list' });
      var rankingRows = function () {
        return Array.prototype.slice.call(rankingList.querySelectorAll('.ranking-row'));
      };
      var submitRanking = function () {
        var rows = rankingRows();
        rows.forEach(function (row, index) {
          var indexNode = row.querySelector('.ranking-index');
          if (indexNode) indexNode.textContent = String(index + 1);
          var upButton = row.querySelector('[data-role="ranking-up"]');
          var downButton = row.querySelector('[data-role="ranking-down"]');
          if (upButton) upButton.disabled = index === 0;
          if (downButton) downButton.disabled = index === rows.length - 1;
        });
        var ordered = rows.map(function (row) { return row.getAttribute('data-option-code'); });
        var labels = ordered.map(function (code) { return optionLabel(question, code); });
        var otherField = rankingList.querySelector('[data-role="other-text"]');
        handleChange(question, ordered, labels.join(' → '), otherField ? otherField.value : '');
      };
      var moveRankingRow = function (row, target) {
        if (!row || !target || row === target) return false;
        var rows = rankingRows();
        if (rows.indexOf(row) < 0 || rows.indexOf(target) < 0) return false;
        if (rows.indexOf(row) < rows.indexOf(target)) rankingList.insertBefore(row, target.nextSibling);
        else rankingList.insertBefore(row, target);
        return true;
      };
      var rankingOtherField = null;
      var rankingOptions = visibleOptions(question);
      rankingOptions.forEach(function (option, index) {
        var row = el('div', { class: 'ranking-row', draggable: 'true', 'data-option-code': option.code });
        var upButton = el('button', {
          class: 'ranking-move', type: 'button', title: '上移', 'aria-label': '上移', text: '↑',
          'data-role': 'ranking-up', disabled: index === 0
        });
        var downButton = el('button', {
          class: 'ranking-move', type: 'button', title: '下移', 'aria-label': '下移', text: '↓',
          'data-role': 'ranking-down', disabled: index === rankingOptions.length - 1
        });
        upButton.addEventListener('click', function () {
          if (moveRankingRow(row, row.previousElementSibling)) submitRanking();
        });
        downButton.addEventListener('click', function () {
          if (moveRankingRow(row, row.nextElementSibling)) submitRanking();
        });
        row.addEventListener('dragstart', function (event) {
          row.classList.add('is-dragging');
          if (event.dataTransfer) {
            event.dataTransfer.effectAllowed = 'move';
            event.dataTransfer.setData('text/plain', option.code);
          }
        });
        row.addEventListener('dragend', function () {
          row.classList.remove('is-dragging');
          rankingRows().forEach(function (item) { item.classList.remove('is-dragover'); });
        });
        row.addEventListener('dragover', function (event) {
          event.preventDefault();
          if (event.dataTransfer) event.dataTransfer.dropEffect = 'move';
          row.classList.add('is-dragover');
        });
        row.addEventListener('dragleave', function () { row.classList.remove('is-dragover'); });
        row.addEventListener('drop', function (event) {
          event.preventDefault();
          row.classList.remove('is-dragover');
          var dragged = rankingList.querySelector('.ranking-row.is-dragging');
          if (dragged && moveRankingRow(dragged, row)) submitRanking();
        });
        row.appendChild(el('span', { class: 'ranking-index', text: String(index + 1) }));
        row.appendChild(el('span', { class: 'ranking-label', text: option.label || option.code }));
        row.appendChild(el('span', { class: 'ranking-actions' }, upButton, downButton));
        rankingList.appendChild(row);
        if (option.is_other) {
          rankingOtherField = el('input', {
            class: 'input', type: 'text', maxlength: '200',
            placeholder: '请填写其他内容', 'data-role': 'other-text'
          });
          rankingOtherField.addEventListener('focus', function () { clearQuestionError(code); });
          rankingOtherField.addEventListener('input', submitRanking);
        }
      });
      if (rankingOtherField) rankingList.appendChild(el('div', { class: 'ranking-other' }, rankingOtherField));
      if (!rankingOptions.length) rankingList.appendChild(el('div', { class: 'inline-error', text: '该题暂无可选项' }));
      host.appendChild(rankingList);
      return;
    }

    if (MULTI_TYPES[type]) {
      var multiList = el('div', { class: 'choice-list' });
      var multiOtherRow = null;
      var syncMultiOtherRow = function () {
        if (!multiOtherRow) return;
        var selected = collectChecked(multiList);
        var hasOther = selected.some(function (code) { return isOtherOption(question, code); });
        multiOtherRow.style.display = hasOther ? '' : 'none';
      };
      var submitMulti = function () {
        var selected = collectChecked(multiList);
        var labels = visibleOptions(question).filter(function (item) { return selected.indexOf(item.code) !== -1; })
          .map(function (item) { return item.label || item.code; });
        var otherField = multiOtherRow ? multiOtherRow.querySelector('[data-role="other-text"]') : null;
        handleChange(question, selected, labels.join('、'), otherField ? otherField.value : '');
        syncMultiOtherRow();
      };
      visibleOptions(question).forEach(function (option) {
        var full = isOptionFull(option);
        var input = el('input', { type: 'checkbox', value: option.code, disabled: full });
        input.addEventListener('change', submitMulti);
        multiList.appendChild(el('label', { class: 'choice-item' + (full ? ' choice-item--full' : '') }, input,
          el('span', {},
            el('span', { class: 'choice-code', text: option.code + '.' }),
            el('span', { text: option.label || '选项' }),
            optionQuotaLabel(option) ? el('span', { class: 'option-quota-hint', text: optionQuotaLabel(option) }) : null
          )
        ));
        if (option.is_other) {
          multiOtherRow = el('div', { class: 'other-input-row', style: { display: 'none' } },
            el('input', {
              class: 'input',
              type: 'text',
              maxlength: '200',
              placeholder: '请填写其他内容',
              'data-role': 'other-text'
            })
          );
          var multiOtherField = multiOtherRow.querySelector('[data-role="other-text"]');
          multiOtherField.addEventListener('focus', function () { clearQuestionError(normalizeCode(question.code)); });
          multiOtherField.addEventListener('input', submitMulti);
          multiList.appendChild(multiOtherRow);
        }
      });
      if (!visibleOptions(question).length) multiList.appendChild(el('div', { class: 'inline-error', text: '该题暂无可选项' }));
      host.appendChild(multiList);
      return;
    }

    if (type === 'true_false') {
      var trueList = el('div', { class: 'choice-list' });
      [['true', '正确'], ['false', '错误']].forEach(function (pair) {
        var input = el('input', { type: 'radio', name: 'q_' + code, value: pair[0] });
        input.addEventListener('change', function () { handleChange(question, pair[0] === 'true', pair[1]); });
        trueList.appendChild(el('label', { class: 'choice-item' }, input, el('span', { text: pair[1] })));
      });
      host.appendChild(trueList);
      return;
    }

    if (type === 'rating') {
      var ruleMax = ruleValue(question, 'max');
      var ruleMin = ruleValue(question, 'min');
      var max = Math.max(1, Math.min(20, number(ruleMax !== null ? ruleMax : settings.max, 5)));
      var min = Math.min(max, number(ruleMin !== null ? ruleMin : settings.min, 1));
      var ratingRow = el('div', { class: 'rating-row' });
      for (var value = min; value <= max; value += 1) {
        (function (current) {
          var button = el('button', { class: 'rating-option', type: 'button', text: String(current) });
          button.addEventListener('click', function () {
            Array.prototype.forEach.call(ratingRow.children, function (child) { child.classList.remove('is-active'); });
            button.classList.add('is-active');
            handleChange(question, current, String(current));
          });
          ratingRow.appendChild(button);
        }(value));
      }
      host.appendChild(ratingRow);
      return;
    }

    if (type === 'essay' || type === 'blank_fill') {
      var essay = el('textarea', {
        class: 'textarea exam-textarea',
        rows: type === 'essay' ? '6' : '2',
        placeholder: type === 'essay' ? '请输入作答内容' : '请输入填空答案'
      });
      var examSaved = state.answers[code] || {};
      var examJson = examSaved.answer_json && typeof examSaved.answer_json === 'object' ? examSaved.answer_json : {};
      essay.value = toText(examJson.text || examJson.html || '');
      var essayMax = ruleValue(question, 'max_length');
      if (essayMax !== null) essay.setAttribute('maxlength', String(number(essayMax, 1000)));
      essay.addEventListener('input', function () { handleChange(question, essay.value, essay.value); });
      host.appendChild(essay);
      return;
    }

    if (type === 'rich_text') {
      var savedAnswer = state.answers[code] || {};
      var savedJson = savedAnswer.answer_json && typeof savedAnswer.answer_json === 'object' ? savedAnswer.answer_json : {};
      var richField = createAnswerRichField(question, code, toText(savedJson.text || savedJson.html || ''), function (html) {
        handleChange(question, html, plainRichText(html));
      });
      host.appendChild(richField);
      return;
    }

    if (type === 'textarea') {
      var textarea = el('textarea', { class: 'textarea', placeholder: '请输入' });
      var textareaMax = ruleValue(question, 'max_length');
      var textareaMin = ruleValue(question, 'min_length');
      var textareaPattern = ruleValue(question, 'pattern');
      if (textareaMax !== null || settings.maxlength) textarea.setAttribute('maxlength', String(number(textareaMax !== null ? textareaMax : settings.maxlength, 1000)));
      if (textareaMin !== null) textarea.setAttribute('minlength', String(number(textareaMin, 0)));
      if (textareaPattern !== null) textarea.setAttribute('pattern', toText(textareaPattern));
      if (settings.rows) textarea.setAttribute('rows', String(number(settings.rows, 4)));
      textarea.addEventListener('input', function () { handleChange(question, textarea.value, textarea.value); });
      host.appendChild(textarea);
      return;
    }

    if (type === 'date' || type === 'datetime') {
      var date = el('input', { class: 'input', type: type === 'datetime' ? 'datetime-local' : 'date' });
      var after = ruleValue(question, 'date_after');
      var before = ruleValue(question, 'date_before');
      if (after !== null) date.setAttribute('min', dateInputValue(after, type));
      if (before !== null) date.setAttribute('max', dateInputValue(before, type));
      date.addEventListener('change', function () { handleChange(question, date.value, date.value); });
      host.appendChild(date);
      return;
    }

    var fallbackInput = el('input', { class: 'input', type: inputType(type), placeholder: '请输入' });
    var maxLength = ruleValue(question, 'max_length');
    var minLength = ruleValue(question, 'min_length');
    var pattern = ruleValue(question, 'pattern');
    var minValue = ruleValue(question, 'min');
    var maxValue = ruleValue(question, 'max');
    if (maxLength !== null || settings.maxlength) fallbackInput.setAttribute('maxlength', String(number(maxLength !== null ? maxLength : settings.maxlength, 200)));
    if (minLength !== null) fallbackInput.setAttribute('minlength', String(number(minLength, 0)));
    if (pattern !== null) fallbackInput.setAttribute('pattern', toText(pattern));
    if (minValue !== null) fallbackInput.setAttribute('min', String(minValue));
    else if (settings.min !== undefined) fallbackInput.setAttribute('min', String(settings.min));
    if (maxValue !== null) fallbackInput.setAttribute('max', String(maxValue));
    else if (settings.max !== undefined) fallbackInput.setAttribute('max', String(settings.max));
    if (type === 'phone') fallbackInput.setAttribute('inputmode', 'numeric');
    fallbackInput.addEventListener('input', function () { handleChange(question, fallbackInput.value, fallbackInput.value); });
    host.appendChild(fallbackInput);
  }

  function ruleValue(question, type) {
    var rules = question.settings && question.settings.validation_rules;
    if (!Array.isArray(rules)) return null;
    for (var i = 0; i < rules.length; i += 1) {
      if (rules[i] && rules[i].type === type && rules[i].value !== null && rules[i].value !== undefined) {
        return rules[i].value;
      }
    }
    return null;
  }

  function requiredMessage(question) {
    var rules = question.settings && question.settings.validation_rules;
    if (Array.isArray(rules)) {
      for (var i = 0; i < rules.length; i += 1) {
        if (rules[i] && rules[i].type === 'required' && toText(rules[i].message)) return toText(rules[i].message);
      }
    }
    return '本题为必答';
  }

  function dateInputValue(value, type) {
    var text = toText(value);
    if (!text) return '';
    return type === 'datetime' ? text.slice(0, 16) : text.slice(0, 10);
  }

  function inputType(type) {
    if (type === 'phone') return 'tel';
    if (type === 'email') return 'email';
    if (NUMBER_TYPES[type]) return 'number';
    if (type === 'datetime') return 'datetime-local';
    if (type === 'time') return 'time';
    return 'text';
  }

  function collectChecked(container) {
    return Array.prototype.slice.call(container.querySelectorAll('input[type="checkbox"]'))
      .filter(function (input) { return input.checked; })
      .map(function (input) { return normalizeCode(input.value); });
  }

  function handleChange(question, rawValue, textValue, otherText) {
    var code = normalizeCode(question.code);
    if (isEmptyValue(rawValue)) delete state.answers[code];
    else state.answers[code] = buildAnswer(question, rawValue, textValue, otherText);
    clearQuestionError(code);
    persistLocal();
    updateProgress();
    scheduleAutosave();
  }

  function isEmptyValue(value) {
    if (value === null || value === undefined) return true;
    if (typeof value === 'string') return value.trim() === '';
    if (Array.isArray(value)) return value.length === 0;
    return false;
  }

  function buildAnswer(question, rawValue, textValue, otherText) {
    var code = normalizeCode(question.code);
    var type = question.type;
    var json = {};
    var answerText = textValue === undefined || textValue === null ? '' : toText(textValue);
    var other = toText(otherText).trim();

    if (SINGLE_TYPES[type]) {
      json.option_code = normalizeCode(rawValue);
      answerText = optionLabel(question, json.option_code);
      if (other !== '' && isOtherOption(question, json.option_code)) {
        json.other_text = other;
        answerText += '（填写：' + other + '）';
      }
    } else if (MULTI_TYPES[type]) {
      json.option_codes = (rawValue || []).map(normalizeCode);
      answerText = (rawValue || []).map(function (item) { return optionLabel(question, item); })
        .join(type === 'ranking' ? ' → ' : '、');
      var hasOther = json.option_codes.some(function (item) { return isOtherOption(question, item); });
      if (other !== '' && hasOther) {
        json.other_text = other;
        answerText += '（填写：' + other + '）';
      }
    } else if (NUMBER_TYPES[type]) {
      json.value = number(rawValue, 0);
      answerText = String(json.value);
    } else if (type === 'true_false') {
      json.value = rawValue === true || rawValue === 'true';
      answerText = json.value ? '正确' : '错误';
    } else if (type === 'date') {
      json.date = toText(rawValue);
      answerText = json.date;
    } else if (type === 'datetime') {
      json.datetime = toText(rawValue);
      answerText = json.datetime;
    } else if (type === 'time') {
      json.time = toText(rawValue);
      answerText = json.time;
    } else if (type === 'essay' || type === 'blank_fill') {
      json.text = toText(rawValue);
      json.html = json.text;
      answerText = plainRichText(json.html) || json.text;
    } else {
      json.text = toText(rawValue);
      answerText = json.text;
    }

    return { question_code: code, answer_json: json, answer_text: answerText };
  }

  function optionLabel(question, code) {
    var found = question.options.filter(function (option) { return option.code === normalizeCode(code); })[0];
    return found ? (found.label || found.code) : toText(code);
  }

  function isOtherOption(question, code) {
    var target = normalizeCode(code);
    if (!target) return false;
    return question.options.some(function (option) {
      return !!option.is_other && normalizeCode(option.code) === target;
    });
  }

  function quotaRemaining(option) {
    if (!option || option.quota === null || option.quota === undefined || option.quota === '') return null;
    var quota = number(option.quota, 0);
    if (quota <= 0) return null;
    return option.quota_remaining !== undefined && option.quota_remaining !== null
      ? number(option.quota_remaining, 0)
      : Math.max(0, quota - number(option.quota_used, 0));
  }

  function isOptionFull(option) {
    var remaining = quotaRemaining(option);
    return remaining !== null && remaining <= 0;
  }

  function optionQuotaLabel(option) {
    var remaining = quotaRemaining(option);
    if (remaining === null) return '';
    return remaining <= 0 ? '（名额已满）' : '（剩余 ' + remaining + ' 名额）';
  }

  function clearFullOptionAnswers() {
    Object.keys(state.answers).forEach(function (code) {
      var question = state.questionMap[code];
      if (!question || !Array.isArray(question.options)) return;
      var answer = state.answers[code];
      var json = answer && answer.answer_json && typeof answer.answer_json === 'object' ? answer.answer_json : {};
      var full = function (value) {
        var target = normalizeCode(value);
        return isOptionFull(question.options.filter(function (item) {
          return normalizeCode(item.code) === target;
        })[0]);
      };
      if (SINGLE_TYPES[question.type]) {
        if (json.option_code !== undefined && full(json.option_code)) delete json.option_code;
        if (json.option_id !== undefined && full(json.option_id)) delete json.option_id;
        if (json.option_code === undefined && json.option_id === undefined) {
          delete json.other_text;
          delete state.answers[code];
        }
      } else if (MULTI_TYPES[question.type]) {
        ['option_codes', 'option_ids'].forEach(function (key) {
          if (Array.isArray(json[key])) json[key] = json[key].filter(function (item) { return !full(item); });
        });
        var codes = json.option_codes || json.option_ids || [];
        if (!codes.length) delete state.answers[code];
      }
      if (state.answers[code]) state.answers[code].answer_json = json;
    });
    persistLocal();
  }

  function answerArray() {
    return Object.keys(state.answers).map(function (code) {
      var answer = state.answers[code] || {};
      return {
        question_code: code,
        answer_json: answer.answer_json && typeof answer.answer_json === 'object' ? answer.answer_json : {},
        answer_text: toText(answer.answer_text)
      };
    });
  }

  function otherTextMissing(question) {
    if (!question) return false;
    var answer = state.answers[normalizeCode(question.code)];
    if (!answer) return false;
    var json = answer.answer_json || {};
    if (isOtherOption(question, json.option_code)
      || (Array.isArray(json.option_codes) && json.option_codes.some(function (item) { return isOtherOption(question, item); }))) {
      return toText(json.other_text).trim() === '';
    }
    return false;
  }

  function hasAnswer(code) {
    var answer = state.answers[normalizeCode(code)];
    if (!answer) return false;
    var json = answer.answer_json || {};
    var question = state.questionMap[code];
    if (question && question.type === 'rich_text') {
      var html = toText(json.text || json.html || '');
      return plainRichText(html) !== '' || /data-attachment-id/.test(html);
    }
    if (otherTextMissing(question)) return false;
    var value = json.text !== undefined ? json.text
      : json.value !== undefined ? json.value
      : json.option_code !== undefined ? json.option_code
      : json.option_codes !== undefined ? json.option_codes
      : json.date !== undefined ? json.date
      : json.datetime !== undefined ? json.datetime
      : json.time !== undefined ? json.time
      : null;
    if (typeof value === 'boolean') return true;
    if (typeof value === 'number') return true;
    if (Array.isArray(value)) return value.length > 0;
    return toText(value).trim() !== '';
  }

  function persistLocal() {
    if (!state.sessionToken) return;
    setStored('answers.' + shareHash, answerArray());
  }

  function scheduleAutosave() {
    if (!state.sessionToken) return;
    if (state.saveStatus) state.saveStatus.textContent = '正在等待自动保存…';
    window.clearTimeout(state.saveTimer);
    state.saveTimer = window.setTimeout(saveDraft, state.hasLogic ? 120 : 700);
  }

  function saveDraft() {
    if (!state.sessionToken || state.submitting) return;
    var answers = answerArray();
    var version = ++state.visibilityVersion;
    api('/api/s/session/answers', {
      method: 'PUT',
      body: { answers: answers }
    }).then(function (data) {
      if (version !== state.visibilityVersion) return;
      if (state.saveStatus) state.saveStatus.textContent = '草稿已自动保存';
      if (data && (data.visible_question_codes || data.hidden_question_codes || data.hidden_option_codes)) {
        var before = JSON.stringify([state.visibleMap, state.hiddenMap, state.hiddenOptionMap]);
        applyVisibilityPayload(data);
        var after = JSON.stringify([state.visibleMap, state.hiddenMap, state.hiddenOptionMap]);
        if (before !== after) {
          var scrollY = window.scrollY;
          renderForm();
          window.scrollTo(0, scrollY);
        }
      }
    }).catch(function (error) {
      if (state.saveStatus) state.saveStatus.textContent = '自动保存失败，将继续重试';
      if (error.status === 422) applyValidationErrors(error.errors);
      toast(errorMessage(error), 'error');
    });
  }

  function loadDraftAnswers() {
    var merged = {};
    var local = getStored('answers.' + shareHash, []);
    if (Array.isArray(local)) local.forEach(function (item) { addToAnswerMap(merged, item); });
    return api('/api/s/session/answers').then(function (data) {
      var server = Array.isArray(data) ? data : (data && (data.answers || data.items)) || [];
      if (Array.isArray(server)) server.forEach(function (item) { addToAnswerMap(merged, item); });
      state.answers = merged;
      persistLocal();
      applyAnswersToDom();
      updateProgress();
      if (state.hasLogic && Object.keys(state.answers).length) saveDraft();
    }).catch(function () {
      state.answers = merged;
      applyAnswersToDom();
      updateProgress();
    });
  }

  function addToAnswerMap(target, raw) {
    if (!raw || typeof raw !== 'object') return;
    var code = normalizeCode(raw.question_code);
    if (!code) return;
    var json = raw.answer_json;
    if (typeof json === 'string') {
      try { json = JSON.parse(json); } catch (error) { json = {}; }
    }
    if (!json || typeof json !== 'object') json = {};
    target[code] = { question_code: code, answer_json: json, answer_text: toText(raw.answer_text) };
  }

  function applyAnswersToDom() {
    Object.keys(state.answers).forEach(function (code) {
      var answer = state.answers[code];
      var question = state.questionMap[code];
      if (!question) return;
      var card = findCard(code);
      if (!card) return;
      var json = answer.answer_json || {};
      var type = question.type;
      var otherField = card.querySelector('[data-role="other-text"]');

      if (SINGLE_TYPES[type]) {
        var value = normalizeCode(json.option_code || json.option_id);
        Array.prototype.forEach.call(card.querySelectorAll('input[type="radio"]'), function (input) {
          input.checked = !input.disabled && input.value === value;
        });
        if (otherField) {
          otherField.value = toText(json.other_text);
          otherField.parentNode.style.display = value && isOtherOption(question, value) ? '' : 'none';
        }
        var select = card.querySelector('select');
        if (select) {
          var matched = select.querySelector('option[value="' + value.replace(/"/g, '\\"') + '"]');
          select.value = matched && !matched.disabled ? value : '';
        }
        return;
      }
      if (type === 'ranking') {
        var rankingList = card.querySelector('[data-role="ranking-list"]');
        if (rankingList) {
          var orderedCodes = (json.option_codes || json.option_ids || []).map(normalizeCode);
          var rowsById = {};
          var rows = Array.prototype.slice.call(rankingList.querySelectorAll('.ranking-row'));
          var otherRow = rankingList.querySelector('.ranking-other');
          var placeRow = function (row) { rankingList.insertBefore(row, otherRow); };
          rows.forEach(function (row) { rowsById[normalizeCode(row.getAttribute('data-option-code'))] = row; });
          var used = {};
          orderedCodes.forEach(function (code) {
            if (rowsById[code] && !used[code]) {
              placeRow(rowsById[code]);
              used[code] = 1;
            }
          });
          rows.forEach(function (row) {
            if (!used[normalizeCode(row.getAttribute('data-option-code'))]) placeRow(row);
          });
          Array.prototype.forEach.call(rankingList.querySelectorAll('.ranking-row'), function (row, index) {
            var indexNode = row.querySelector('.ranking-index');
            if (indexNode) indexNode.textContent = String(index + 1);
            var upButton = row.querySelector('[data-role="ranking-up"]');
            var downButton = row.querySelector('[data-role="ranking-down"]');
            if (upButton) upButton.disabled = index === 0;
            if (downButton) downButton.disabled = index === rankingList.querySelectorAll('.ranking-row').length - 1;
          });
        }
        if (otherField) otherField.value = toText(json.other_text);
        return;
      }
      if (MULTI_TYPES[type]) {
        var selected = (json.option_codes || json.option_ids || []).map(normalizeCode);
        Array.prototype.forEach.call(card.querySelectorAll('input[type="checkbox"]'), function (input) {
          input.checked = !input.disabled && selected.indexOf(normalizeCode(input.value)) !== -1;
        });
        if (otherField) {
          otherField.value = toText(json.other_text);
          var hasOther = selected.some(function (item) { return isOtherOption(question, item); });
          otherField.parentNode.style.display = hasOther ? '' : 'none';
        }
        return;
      }
      if (type === 'true_false') {
        var boolValue = json.value === true || json.value === 'true';
        Array.prototype.forEach.call(card.querySelectorAll('input[type="radio"]'), function (input) {
          input.checked = (input.value === 'true') === boolValue;
        });
        return;
      }
      if (type === 'rating') {
        var ratingValue = json.value;
        Array.prototype.forEach.call(card.querySelectorAll('.rating-option'), function (button) {
          button.classList.toggle('is-active', button.textContent === String(ratingValue));
        });
        return;
      }
      if (type === 'rich_text') {
        var editable = card.querySelector('.rich-editor');
        if (editable) setRichContent(editable, toText(json.text || json.html || ''));
        return;
      }
      var raw = json.text !== undefined ? json.text
        : json.value !== undefined ? json.value
        : json.date !== undefined ? json.date
        : json.datetime !== undefined ? json.datetime
        : json.time !== undefined ? json.time
        : answer.answer_text;
      var field = card.querySelector('input:not([type="radio"]):not([type="checkbox"]), textarea, select');
      if (field) field.value = toText(raw);
    });
  }

  function findCard(code) {
    var cards = Array.prototype.slice.call(app.querySelectorAll('[data-question-code]'));
    return cards.filter(function (card) { return card.getAttribute('data-question-code') === normalizeCode(code); })[0] || null;
  }

  function updateProgress() {
    if (!state.progressFill || !state.progressText) return;
    var questions = visibleQuestions();
    var answered = questions.filter(function (question) { return hasAnswer(question.code); }).length;
    var percent = questions.length ? Math.round(answered / questions.length * 100) : 0;
    state.progressFill.style.width = percent + '%';
    state.progressText.textContent = answered + ' / ' + questions.length;
  }

  function getIdempotencyKey() {
    if (!state.sessionToken) return uuid();
    var key = getStored('idem.' + shareHash, '');
    if (!key) {
      key = uuid();
      setStored('idem.' + shareHash, key);
    }
    return toText(key);
  }

  function clearAllErrors() {
    Array.prototype.forEach.call(app.querySelectorAll('.question-card'), function (card) {
      card.classList.remove('is-error');
      Array.prototype.forEach.call(card.querySelectorAll('.question-error'), function (node) {
        if (node.parentNode) node.parentNode.removeChild(node);
      });
      Array.prototype.forEach.call(card.querySelectorAll('.input, .select, .textarea'), function (node) {
        node.classList.remove('is-error');
      });
    });
  }

  function clearQuestionError(code) {
    var card = findCard(code);
    if (!card) return;
    card.classList.remove('is-error');
    Array.prototype.forEach.call(card.querySelectorAll('.question-error'), function (node) {
      if (node.parentNode) node.parentNode.removeChild(node);
    });
    Array.prototype.forEach.call(card.querySelectorAll('.input, .select, .textarea'), function (node) {
      node.classList.remove('is-error');
    });
  }

  function markQuestionError(code, message) {
    var card = findCard(code);
    if (!card) return false;
    card.classList.add('is-error');
    var existing = card.querySelector('.question-error');
    if (!existing) {
      existing = el('div', { class: 'question-error' });
      card.appendChild(existing);
    }
    existing.textContent = message;
    Array.prototype.forEach.call(card.querySelectorAll('.input, .select, .textarea'), function (node) {
      node.classList.add('is-error');
    });
    return true;
  }

  function scrollToQuestion(code) {
    var card = findCard(code);
    if (!card) return;
    if (card.scrollIntoView) card.scrollIntoView({ behavior: 'smooth', block: 'center' });
    var input = card.querySelector('input, select, textarea, button');
    if (input) input.focus();
  }

  function applyValidationErrors(errors) {
    var firstCode = '';
    var otherMessages = [];
    Object.keys(errors || {}).forEach(function (key) {
      var messages = collectMessages(errors[key], []);
      if (!messages.length) return;
      var code = normalizeCode(key);
      var message = messages.join('；');
      if (code && state.questionMap[code] && markQuestionError(code, message)) {
        if (!firstCode) firstCode = code;
      } else {
        otherMessages.push(code ? code + '：' + message : message);
      }
    });
    if (firstCode) {
      scrollToQuestion(firstCode);
      toast('部分答案需要修改，请查看高亮题目', 'error');
    } else if (otherMessages.length) {
      toast(otherMessages.slice(0, 3).join('；'), 'error');
    }
  }

  function submit(force) {
    if (state.submitting || !state.sessionToken) return;
    clearAllErrors();
    if (!force) {
      var missing = visibleQuestions().filter(function (question) {
        return question.required && !hasAnswer(question.code);
      });
      if (missing.length) {
        markQuestionError(missing[0].code, otherTextMissing(missing[0]) ? '请填写其他内容' : requiredMessage(missing[0]));
        scrollToQuestion(missing[0].code);
        toast('还有 ' + missing.length + ' 道必答题未完成', 'warning');
        return;
      }
    }

    state.submitting = true;
    if (state.submitButton) state.submitButton.disabled = true;
    if (state.submitButton) state.submitButton.textContent = isExamSession() ? '正在交卷…' : '提交中…';
    var answers = answerArray();
    window.clearTimeout(state.saveTimer);
    if (state.saveStatus) state.saveStatus.textContent = '正在保存答案…';
    api('/api/s/session/answers', {
      method: 'PUT',
      body: { answers: answers }
    }).then(function () {
      if (state.saveStatus) state.saveStatus.textContent = '正在提交答卷…';
      return api('/api/s/session/submit', {
        method: 'POST',
        body: { answers: answers },
        idempotencyKey: getIdempotencyKey()
      });
    }).then(function (result) {
      return showSuccess(result || {});
    }).catch(function (error) {
      if (error.code === 'OPTION_QUOTA_EXCEEDED') {
        clearFullOptionAnswers();
        return loadQuestions().then(function () {
          clearFullOptionAnswers();
          updateProgress();
          applyValidationErrors(error.errors || {});
          toast(error.message, 'error');
        });
      }
      if (error.status === 422) {
        applyValidationErrors(error.errors);
      } else if (error.status === 409) {
        api('/api/s/session/result')
          .then(function (result) { renderSuccess(result || {}); })
          .catch(function () { toast(errorMessage(error), 'warning'); });
      } else {
        toast(errorMessage(error), 'error');
      }
    }).then(function () {
      state.submitting = false;
      if (state.submitButton) {
        state.submitButton.disabled = false;
        state.submitButton.textContent = isExamSession() ? '重新交卷' : '重新提交';
      }
    });
  }

  function showSuccess(result) {
    var exam = result.exam && typeof result.exam === 'object' ? result.exam : null;
    var hasScore = result.score !== undefined && result.score !== null;
    if (!hasScore || exam) {
      return api('/api/s/session/result')
        .then(function (fullResult) { renderSuccess(fullResult || result); })
        .catch(function () { renderSuccess(result); });
    }
    renderSuccess(result);
  }

  function clearAutoRedirect() {
    if (state.redirectTimer !== null) {
      window.clearTimeout(state.redirectTimer);
      state.redirectTimer = null;
    }
  }

  function safeRedirectUrl(value) {
    var text = toText(value).trim();
    if (!text) return '';
    try {
      var url = new URL(text, window.location.href);
      return url.protocol === 'http:' || url.protocol === 'https:' ? url.href : '';
    } catch (error) {
      return '';
    }
  }

  function buildRedirectNotice(settings) {
    var target = safeRedirectUrl(settings && settings.redirect_url);
    if (!target) return null;
    var now = el('button', { class: 'success-redirect-now', type: 'button', text: '立即前往' });
    now.addEventListener('click', function () {
      clearAutoRedirect();
      window.location.assign(target);
    });
    state.redirectTimer = window.setTimeout(function () {
      state.redirectTimer = null;
      window.location.assign(target);
    }, 3000);
    return el('div', { class: 'success-redirect' },
      el('span', { text: '3 秒后自动前往后续页面。' }),
      now
    );
  }

  function renderSuccess(result) {
    clearExamTimer();
    clearAutoRedirect();
    var exam = result.exam && typeof result.exam === 'object' ? result.exam : null;
    if (exam) {
      renderExamSuccess(result, exam);
      return;
    }
    var children = [
      el('div', { class: 'success-icon', text: '✓' }),
      el('h1', { text: '提交成功' }),
      el('p', { text: '您的答案已安全保存，感谢您的参与。' })
    ];
    if (result.score !== undefined && result.score !== null) {
      children.push(el('div', { class: 'score-box' },
        el('strong', { text: String(result.score) }),
        el('span', { text: '本次得分' })
      ));
    }
    if (result.submitted_at) children.push(el('p', { text: '提交时间：' + toText(result.submitted_at) }));
    var settings = state.settings || {};
    if (settings.success_text) children.push(renderSafeRich(el('div', { class: 'success-rich' }), settings.success_text));
    var redirectNotice = buildRedirectNotice(settings);
    if (redirectNotice) children.push(redirectNotice);
    var home = el('a', { class: 'success-home-link', href: '/', text: '返回首页' });
    children.push(el('div', { class: 'success-actions' }, home));
    clear(app);
    app.appendChild(el('div', { class: 'success-card' }, children));
  }

  function renderExamSuccess(result, exam) {
    var status = toText(exam.release_status);
    if (status !== 'released' && status !== 'pending_review' && status !== 'scheduled') {
      status = exam.score !== undefined && exam.score !== null ? 'released' : 'pending_review';
    }
    var children = [
      el('div', { class: 'success-icon', text: '✓' }),
      el('h1', { text: '交卷成功' }),
      el('p', { text: '您的答卷已提交，感谢您的参与。' })
    ];
    if (result.submitted_at) children.push(el('p', { class: 'exam-meta', text: '提交时间：' + formatExamTime(result.submitted_at) }));

    if (status === 'released') {
      var score = exam.score !== undefined && exam.score !== null ? exam.score : result.score;
      var passScore = exam.pass_score;
      var totalScore = exam.total_score;
      var passed;
      if (exam.passed !== undefined && exam.passed !== null) {
        passed = exam.passed === true || exam.passed === 1 || exam.passed === 'true';
      } else if (score !== undefined && score !== null && passScore !== undefined && passScore !== null) {
        passed = number(score, 0) >= number(passScore, 0);
      } else {
        passed = true;
      }
      children.push(el('div', { class: 'score-box exam-score-box' },
        el('strong', { text: score === undefined || score === null ? '—' : String(score) }),
        el('span', { text: '本次得分' + (totalScore !== undefined && totalScore !== null ? ' / 满分 ' + totalScore : '') }),
        el('b', { class: passed ? 'exam-passed' : 'exam-failed', text: passed ? '及格' : '不及格' })
      ));
      if (passScore !== undefined && passScore !== null) {
        children.push(el('p', { class: 'exam-meta', text: '及格分：' + String(passScore) }));
      }

      var accuracy = Array.isArray(exam.knowledge_accuracy) ? exam.knowledge_accuracy : [];
      if (accuracy.length) {
        var knowledgeSection = el('div', { class: 'exam-section' }, el('h2', { text: '知识点正确率' }));
        accuracy.forEach(function (row) {
          var item = row && typeof row === 'object' ? row : {};
          var rateText = toText(item.rate);
          var rawRate = rateText.indexOf('%') !== -1
            ? number(rateText.replace('%', ''), 0)
            : number(item.rate, -1);
          var percent = rawRate >= 0
            ? (rawRate <= 1 ? Math.round(rawRate * 100) : Math.round(rawRate))
            : (number(item.total, 0) ? Math.round(number(item.correct, 0) / number(item.total, 0) * 100) : 0);
          var fill = el('span', { class: 'knowledge-fill' });
          fill.style.width = Math.max(0, Math.min(100, percent)) + '%';
          knowledgeSection.appendChild(el('div', { class: 'knowledge-row' },
            el('span', { class: 'knowledge-name', text: toText(item.point) || '知识点' }),
            el('span', { class: 'knowledge-track' }, fill),
            el('span', { class: 'knowledge-value', text: number(item.correct, 0) + '/' + number(item.total, 0) + ' · ' + percent + '%' })
          ));
        });
        children.push(knowledgeSection);
      }

      var details = Array.isArray(exam.details) ? exam.details : [];
      if (details.length) {
        var detailSection = el('div', { class: 'exam-section' }, el('h2', { text: '逐题明细' }));
        details.forEach(function (row) { detailSection.appendChild(renderExamDetail(row)); });
        children.push(detailSection);
      }

      var attempts = Array.isArray(exam.attempts) ? exam.attempts : [];
      if (attempts.length) {
        var attemptSection = el('div', { class: 'exam-section' }, el('h2', { text: '补考记录' }));
        attempts.forEach(function (row) {
          var item = row && typeof row === 'object' ? row : {};
          var attemptScore = item.score === undefined || item.score === null ? '—' : String(item.score);
          attemptSection.appendChild(el('div', { class: 'attempt-row' },
            el('span', { text: '第 ' + (item.attempt_no === undefined || item.attempt_no === null ? '—' : String(item.attempt_no)) + ' 次' }),
            el('span', { text: '得分 ' + attemptScore }),
            el('span', { class: 'muted', text: formatExamTime(item.submitted_at || item.released_at) })
          ));
        });
        children.push(attemptSection);
      }
    } else if (status === 'pending_review') {
      children.push(el('div', { class: 'exam-result-notice' },
        el('strong', { text: '待人工阅卷，结果尚未释放' }),
        el('span', { text: '阅卷完成后成绩将自动更新，请稍后查看。' })
      ));
    } else {
      children.push(el('div', { class: 'exam-result-notice' },
        el('strong', { text: '结果将在指定时间释放' }),
        el('span', { text: exam.released_at ? ('释放时间：' + formatExamTime(exam.released_at)) : '请按约定时间查看成绩。' })
      ));
    }

    var settings = state.settings || {};
    if (settings.success_text) children.push(renderSafeRich(el('div', { class: 'success-rich' }), settings.success_text));
    var redirectNotice = buildRedirectNotice(settings);
    if (redirectNotice) children.push(redirectNotice);
    children.push(el('div', { class: 'success-actions' }, el('a', { class: 'success-home-link', href: '/', text: '返回首页' })));
    clear(app);
    app.appendChild(el('div', { class: 'success-card exam-success-card' }, children));
  }

  function renderExamDetail(row) {
    var item = row && typeof row === 'object' ? row : {};
    var score = item.score !== undefined && item.score !== null
      ? item.score
      : (item.review_score !== undefined && item.review_score !== null ? item.review_score : '—');
    var notes = [];
    if (item.correct === true) notes.push('正确');
    else if (item.correct === false) notes.push('错误');
    if (item.comment) notes.push(toText(item.comment));
    return el('div', { class: 'detail-row' },
      el('span', { class: 'detail-code', text: toText(item.question_code || item.code) || '题目' }),
      el('span', { class: 'detail-title', text: toText(item.title || item.question) || '—' }),
      el('span', { class: 'detail-score', text: '得分 ' + String(score) }),
      notes.length ? el('span', { class: 'detail-comment', text: notes.join(' · ') }) : null
    );
  }

  init();
}());
