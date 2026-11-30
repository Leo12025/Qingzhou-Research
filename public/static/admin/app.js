(function () {
  'use strict';

  var STORAGE = {
    token: 'wj.admin.token',
    user: 'wj.admin.user',
    team: 'wj.admin.team',
    teams: 'wj.admin.teams'
  };

  var SURVEY_TYPES = [
    { value: 'survey', name: '问卷' },
    { value: 'form', name: '表单' },
    { value: 'exam', name: '考试' },
    { value: 'vote', name: '投票' }
  ];

  var FALLBACK_QUESTION_TYPES = [
    { type: 'single_choice', name: '单选题', priority: 'P0', answer: true },
    { type: 'multiple_choice', name: '多选题', priority: 'P0', answer: true },
    { type: 'dropdown', name: '下拉题', priority: 'P0', answer: true },
    { type: 'list', name: '列表题', priority: 'P0', answer: true },
    { type: 'text', name: '单行填空', priority: 'P0', answer: true },
    { type: 'textarea', name: '多行填空', priority: 'P0', answer: true },
    { type: 'phone', name: '手机号', priority: 'P0', answer: true },
    { type: 'email', name: '邮箱', priority: 'P0', answer: true },
    { type: 'number', name: '数字题', priority: 'P0', answer: true },
    { type: 'date', name: '日期题', priority: 'P0', answer: true },
    { type: 'rating', name: '单一打分/量表', priority: 'P0', answer: true },
    { type: 'true_false', name: '判断题', priority: 'P0', answer: true },
    { type: 'statement', name: '说明文本', priority: 'P0', answer: false },
    { type: 'page_break', name: '分页符', priority: 'P0', answer: false }
  ];

  var OPTION_TYPES = { single_choice: 1, multiple_choice: 1, dropdown: 1, list: 1, image_choice: 1, ranking: 1 };
  var SINGLE_TYPES = { single_choice: 1, dropdown: 1, image_choice: 1 };
  var MULTI_TYPES = { multiple_choice: 1, list: 1, ranking: 1, percentage: 1 };
  var NUMBER_TYPES = { number: 1, rating: 1, slider: 1, calculation: 1 };
  var TEXT_TYPES = { text: 1, textarea: 1, phone: 1, email: 1, url: 1, blank_fill: 1, essay: 1, rich_text: 1 };
  var NON_ANSWER_TYPES = { statement: 1, page_break: 1 };
  var EXAM_OBJECTIVE_TYPES = { single_choice: 1, multiple_choice: 1, dropdown: 1, list: 1, true_false: 1, image_choice: 1 };

  var app = document.getElementById('app');
  var toastRoot = document.getElementById('toastRoot');
  var modalRoot = document.getElementById('modalRoot');

  var state = {
    token: localStorage.getItem(STORAGE.token) || '',
    user: readJSON(STORAGE.user, null),
    team: readJSON(STORAGE.team, null),
    teams: readJSON(STORAGE.teams, []),
    permissions: [],
    questionTypes: [],
    booted: false,
    routeSerial: 0,
    editor: null,
    surveyFilters: { status: '', type: '', keyword: '', page: 1, per_page: 20 },
    approvalStatus: 'pending',
    responsePages: {}
  };

  function readJSON(key, fallback) {
    try {
      var raw = localStorage.getItem(key);
      if (raw === null || raw === '') return fallback;
      var parsed = JSON.parse(raw);
      return parsed === null || parsed === undefined ? fallback : parsed;
    } catch (error) {
      return fallback;
    }
  }

  function writeJSON(key, value) {
    try { localStorage.setItem(key, JSON.stringify(value)); } catch (error) { /* 存储不可用时忽略 */ }
  }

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

  function clone(value) {
    return value === undefined ? undefined : JSON.parse(JSON.stringify(value));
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
      else if (key === 'dataset') Object.keys(value).forEach(function (dataKey) { node.dataset[dataKey] = toText(value[dataKey]); });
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

  var VALIDATION_RULE_TYPES = [
    { value: 'required', name: '必答', needsValue: false },
    { value: 'min', name: '最小值', needsValue: true },
    { value: 'max', name: '最大值', needsValue: true },
    { value: 'min_length', name: '最少字数', needsValue: true },
    { value: 'max_length', name: '最多字数', needsValue: true },
    { value: 'pattern', name: '正则表达式', needsValue: true },
    { value: 'date_after', name: '不早于日期', needsValue: true },
    { value: 'date_before', name: '不晚于日期', needsValue: true }
  ];

  function escapeHtml(value) {
    return toText(value)
      .replace(/&/g, '&amp;')
      .replace(/</g, '&lt;')
      .replace(/>/g, '&gt;')
      .replace(/"/g, '&quot;');
  }

  function safeToken(value) {
    return /^[A-Za-z0-9_-]+$/.test(toText(value)) ? toText(value) : '';
  }

  function safeLink(value) {
    var text = toText(value).trim();
    if (!text) return '';
    try {
      var url = new URL(text, window.location.href);
      if (url.protocol === 'http:' || url.protocol === 'https:') return url.href;
    } catch (error) { /* 非法链接忽略 */ }
    return '';
  }

  function safeImageSrc(value) {
    var text = toText(value).trim();
    if (!text) return '';
    try {
      var url = new URL(text, window.location.href);
      if ((url.protocol === 'http:' || url.protocol === 'https:') && url.origin === window.location.origin) return url.href;
    } catch (error) { /* 非法图片地址忽略 */ }
    return '';
  }

  function appendSanitizedRichNode(source, target) {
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
      Array.prototype.forEach.call(source.childNodes, function (child) { appendSanitizedRichNode(child, target); });
      return;
    }
    var node = document.createElement(tag);
    if (tag === 'a') {
      var href = safeLink(source.getAttribute('href'));
      if (href) node.setAttribute('href', href);
    }
    if (tag === 'img') {
      var attachmentId = safeToken(source.getAttribute('data-attachment-id'));
      var src = safeImageSrc(source.getAttribute('src'));
      if (attachmentId) {
        node.setAttribute('data-attachment-id', attachmentId);
        node.className = 'rich-image';
      }
      if (src) node.setAttribute('src', src);
      else if (attachmentId && state.token) {
        api('/api/v1/attachments/' + encodeURIComponent(attachmentId) + '/signed-url').then(function (data) {
          if (!node.parentNode || !data || !safeImageSrc(data.url)) return;
          node.setAttribute('src', data.url);
        }).catch(function () { /* 签名地址不可用时保留占位 */ });
      }
      node.setAttribute('alt', toText(source.getAttribute('alt')));
    }
    target.appendChild(node);
    if (tag === 'br' || tag === 'img') return;
    Array.prototype.forEach.call(source.childNodes, function (child) { appendSanitizedRichNode(child, node); });
  }

  function parseRichHtml(html) {
    var fragment = document.createDocumentFragment();
    if (typeof DOMParser === 'undefined') {
      fragment.appendChild(document.createTextNode(toText(html)));
      return fragment;
    }
    var doc = new DOMParser().parseFromString(toText(html), 'text/html');
    var body = doc && doc.body ? doc.body : null;
    if (body) Array.prototype.forEach.call(body.childNodes, function (child) { appendSanitizedRichNode(child, fragment); });
    return fragment;
  }

  function renderRichInto(container, html, fallback) {
    if (!container) return container;
    clear(container);
    var fragment = parseRichHtml(html);
    if (!fragment.firstChild && fallback) fragment.appendChild(document.createTextNode(toText(fallback)));
    container.appendChild(fragment);
    return container;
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
      var src = safeImageSrc(node.getAttribute('src'));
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
    editable.appendChild(parseRichHtml(html));
  }

  function toDatetimeLocal(value) {
    var text = toText(value);
    if (!text) return '';
    return text.replace(' ', 'T').slice(0, 16);
  }

  function fromDatetimeLocal(value) {
    var text = toText(value);
    if (!text) return '';
    return text.replace('T', ' ') + (text.length === 16 ? ':00' : '');
  }

  function openImageUpload(options) {
    var opts = options || {};
    var errorNode = el('div', { class: 'form-error' });
    var fileInput = el('input', { class: 'input', type: 'file', accept: 'image/*' });
    var body = el('div', { class: 'modal-form' },
      el('p', { class: 'field-hint', text: '仅支持平台内图片，单张不超过 10MB。' }),
      el('div', { class: 'field' }, el('label', { text: '选择图片' }), fileInput),
      errorNode
    );
    openModal({
      title: '插入图片',
      body: body,
      confirmText: '上传并插入',
      onConfirm: function () {
        clear(errorNode);
        var file = fileInput.files && fileInput.files[0] ? fileInput.files[0] : null;
        if (!file) {
          errorNode.appendChild(el('div', { class: 'form-error', text: '请选择图片文件' }));
          return false;
        }
        if (file.type.indexOf('image/') !== 0 || number(file.size, 0) > 10 * 1024 * 1024) {
          errorNode.appendChild(el('div', { class: 'form-error', text: '图片格式不支持或超过 10MB' }));
          return false;
        }
        var signBody = {
          owner_type: opts.ownerType || 'survey',
          original_name: file.name,
          mime_type: file.type,
          size: file.size
        };
        if (opts.ownerId !== undefined && opts.ownerId !== null) signBody.owner_id = opts.ownerId;
        return api('/api/v1/uploads/sign', { method: 'POST', body: signBody }).then(function (sign) {
          if (opts.serial !== undefined && opts.serial !== state.routeSerial) return null;
          var credential = sign || {};
          if (!credential.key || !credential.token) throw new Error('上传凭证无效');
          var form = new FormData();
          form.append('key', toText(credential.key));
          form.append('token', toText(credential.token));
          form.append('file', file, file.name);
          return api('/api/v1/uploads/callback', { method: 'POST', body: form });
        }).then(function (result) {
          if (opts.serial !== undefined && opts.serial !== state.routeSerial) return false;
          if (!result || !result.id || !result.url) throw new Error('上传结果无效');
          if (typeof opts.onInsert === 'function') {
            opts.onInsert(el('img', {
              src: result.url,
              'data-attachment-id': result.id,
              alt: toText(file.name)
            }));
          }
          toast('图片已插入', 'success');
        }).catch(function (error) {
          if (opts.serial !== undefined && opts.serial !== state.routeSerial) return false;
          clear(errorNode);
          errorNode.appendChild(el('div', { class: 'form-error', text: errorMessage(error) }));
          throw error;
        });
      }
    });
  }

  function createRichField(options) {
    var opts = options || {};
    var editable = el('div', {
      class: 'rich-editor',
      contenteditable: 'true',
      role: 'textbox',
      'aria-label': opts.label || '富文本'
    });
    setRichContent(editable, opts.value);
    var toolbar = el('div', { class: 'rich-toolbar' });
    var savedRange = null;

    function commit() {
      if (typeof opts.onChange === 'function') opts.onChange(getRichHtml(editable));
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
      restoreSelection();
      document.execCommand(name, false, value || null);
      saveSelection();
      commit();
    }

    [
      { label: 'B', title: '加粗', command: 'bold', className: 'rich-button--bold' },
      { label: 'I', title: '斜体', command: 'italic', className: 'rich-button--italic' },
      { label: 'U', title: '下划线', command: 'underline', className: 'rich-button--underline' },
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
        confirmText: '插入',
        onConfirm: function () {
          var href = safeLink(input.value);
          if (!href) { toast('请输入有效的 http/https 链接', 'warning'); return false; }
          runCommand('createLink', href);
        }
      });
    });
    toolbar.appendChild(linkButton);

    var imageButton = el('button', { class: 'rich-button', type: 'button', text: '图片', title: '插入图片' });
    imageButton.addEventListener('mousedown', function (event) { event.preventDefault(); });
    imageButton.addEventListener('click', function () {
      saveSelection();
      openImageUpload({
        ownerType: opts.ownerType || 'survey',
        ownerId: opts.ownerId,
        serial: opts.serial,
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

  function closestByClass(node, className) {
    var current = node;
    while (current && current !== document) {
      if (current.classList && current.classList.contains(className)) return current;
      current = current.parentNode;
    }
    return null;
  }

  function parseDragPayload(event) {
    try {
      var raw = event.dataTransfer && event.dataTransfer.getData('text/plain');
      var payload = raw ? JSON.parse(raw) : null;
      return payload && typeof payload === 'object' ? payload : null;
    } catch (error) {
      return null;
    }
  }

  function uuid() {
    if (window.crypto && typeof window.crypto.randomUUID === 'function') return window.crypto.randomUUID();
    return 'idem-' + Date.now().toString(36) + '-' + Math.random().toString(36).slice(2);
  }

  function saveAuth(data) {
    var payload = data && typeof data === 'object' ? data : {};
    if (payload.token) {
      state.token = payload.token;
      localStorage.setItem(STORAGE.token, payload.token);
    }
    if (payload.user) {
      state.user = payload.user;
      writeJSON(STORAGE.user, payload.user);
    } else if (payload.user_id) {
      state.user = { id: payload.user_id, username: '用户' + payload.user_id };
      writeJSON(STORAGE.user, state.user);
    }
    var teams = Array.isArray(payload.teams) ? payload.teams : [];
    if (!teams.length && payload.team) teams = [payload.team];
    if (teams.length) {
      state.teams = teams;
      writeJSON(STORAGE.teams, teams);
    }
    if (payload.team) {
      state.team = payload.team;
      writeJSON(STORAGE.team, payload.team);
    } else if (!state.team && teams.length) {
      state.team = teams[0];
      writeJSON(STORAGE.team, state.team);
    }
  }

  function clearAuth() {
    state.token = '';
    state.user = null;
    state.team = null;
    state.teams = [];
    state.permissions = [];
    state.booted = false;
    Object.keys(STORAGE).forEach(function (key) { localStorage.removeItem(STORAGE[key]); });
  }

  function handleUnauthorized(error) {
    clearAuth();
    if (app) renderAuth();
    toast((error && error.message) || '登录已过期，请重新登录', 'warning');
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

    if (body !== undefined && body !== null) {
      if (typeof FormData !== 'undefined' && body instanceof FormData) {
        // 浏览器自动设置 multipart boundary，这里不能覆盖 Content-Type。
      } else {
        headers['Content-Type'] = 'application/json';
        body = JSON.stringify(body);
      }
    }

    if (path.indexOf('/api/v1/') === 0 && state.token) {
      headers.Authorization = 'Bearer ' + state.token;
      if (state.team && state.team.id !== undefined && state.team.id !== null) {
        headers['X-Team-Id'] = String(state.team.id);
      }
    }

    if (path.indexOf('/api/v1/') === 0 && !opts.authRequest && method !== 'GET' && method !== 'HEAD') {
      headers['Idempotency-Key'] = opts.idempotencyKey || uuid();
    }

    return fetch(path, {
      method: method,
      headers: headers,
      body: body,
      credentials: 'same-origin'
    }).then(function (response) {
      return response.text().then(function (raw) {
        var payload = null;
        try {
          payload = raw ? JSON.parse(raw) : null;
        } catch (error) {
          throw new ApiError(response.status, null, '服务返回了无法解析的内容');
        }
        if (!response.ok || !payload || payload.code !== 'OK') {
          var error = new ApiError(response.status, payload, '请求失败（HTTP ' + response.status + '）');
          if (response.status === 401 && !opts.authRequest && !opts.silentAuth) handleUnauthorized(error);
          throw error;
        }
        return payload.data;
      });
    }).catch(function (error) {
      if (error instanceof ApiError) throw error;
      throw new ApiError(0, null, '网络连接失败，请稍后重试');
    });
  }

  function collectErrors(value, prefix, output) {
    if (!output) output = [];
    if (value === null || value === undefined) return output;
    if (Array.isArray(value)) {
      value.forEach(function (item) { collectErrors(item, prefix, output); });
      return output;
    }
    if (typeof value === 'object') {
      Object.keys(value).forEach(function (key) {
        collectErrors(value[key], prefix ? prefix + '.' + key : key, output);
      });
      return output;
    }
    var text = toText(value);
    if (text && output.indexOf(prefix ? prefix + '：' + text : text) === -1) {
      output.push(prefix ? prefix + '：' + text : text);
    }
    return output;
  }

  function errorMessage(error) {
    var err = error || {};
    var message = toText(err.message) || '请求失败';
    if (err.status === 422) {
      var details = collectErrors(err.errors, '', []);
      if (details.length) message += '：' + details.slice(0, 4).join('；');
    }
    if (err.traceId) message += '（trace: ' + err.traceId.slice(0, 8) + '）';
    return message;
  }

  function showError(error, container) {
    var message = errorMessage(error);
    if (container) {
      clear(container);
      container.appendChild(el('div', { class: 'form-error', text: message }));
    }
    toast(message, 'error');
  }

  function toast(message, type) {
    if (!toastRoot) return;
    var kind = type || 'info';
    var marks = { success: '✓', error: '!', warning: '!', info: 'i' };
    var node = el('div', { class: 'toast toast--' + kind },
      el('span', { class: 'toast-mark', text: marks[kind] || marks.info }),
      el('span', { text: message })
    );
    toastRoot.appendChild(node);
    window.setTimeout(function () {
      if (node.parentNode) node.parentNode.removeChild(node);
    }, 4600);
  }

  function openModal(options) {
    var opts = options || {};
    if (!modalRoot) return function () {};
    var overlay = el('div', { class: 'modal-overlay' });
    var body = opts.body || el('div');
    var card = el('div', { class: 'modal-card' + (opts.wide ? ' modal-card--wide' : '') });
    var closeButton = el('button', { class: 'modal-close', type: 'button', text: '×', 'aria-label': '关闭' });
    var actions = opts.actions;
    if (!actions || !actions.length) {
      actions = [
        { label: opts.cancelText || '取消', onClick: function (close) { close(); } }
      ];
      if (opts.confirmText) {
        actions.push({
          label: opts.confirmText,
          className: opts.danger ? 'button button--danger' : 'button button--primary',
          primary: true,
          onClick: opts.onConfirm
        });
      }
    }
    var foot = el('div', { class: 'modal-foot' });
    var closed = false;

    function close() {
      if (closed) return;
      closed = true;
      if (overlay.parentNode) overlay.parentNode.removeChild(overlay);
      document.removeEventListener('keydown', onKey);
    }

    function onKey(event) {
      if (event.key === 'Escape') close();
    }

    closeButton.addEventListener('click', close);
    overlay.addEventListener('click', function (event) {
      if (event.target === overlay) close();
    });

    card.appendChild(el('div', { class: 'modal-head' }, el('h3', { text: opts.title || '提示' }), closeButton));
    card.appendChild(el('div', { class: 'modal-body' }, body));
    actions.forEach(function (action) {
      var button = el('button', {
        type: 'button',
        class: action.className || (action.primary ? 'button button--primary' : 'button'),
        text: action.label
      });
      button.addEventListener('click', function () {
        button.disabled = true;
        Promise.resolve()
          .then(function () { return action.onClick ? action.onClick(close, button) : undefined; })
          .then(function (result) {
            button.disabled = false;
            if (result !== false && action.closeOnClick !== false) close();
          })
          .catch(function (error) {
            button.disabled = false;
            showError(error);
          });
      });
      foot.appendChild(button);
    });
    card.appendChild(foot);
    overlay.appendChild(card);
    modalRoot.appendChild(overlay);
    document.addEventListener('keydown', onKey);
    var firstInput = body.querySelector('input, textarea, select');
    if (firstInput) firstInput.focus();
    return close;
  }

  function confirmModal(title, message, onConfirm, danger) {
    openModal({
      title: title,
      body: el('div', { text: message }),
      actions: [
        { label: '取消', onClick: function (close) { close(); } },
        {
          label: danger ? '确认删除' : '确认',
          className: danger ? 'button button--danger' : 'button button--primary',
          onClick: onConfirm
        }
      ]
    });
  }

  function formatDate(value) {
    if (!value) return '—';
    var date = new Date(String(value).replace(/-/g, '/'));
    if (isNaN(date.getTime())) return toText(value);
    return date.toLocaleString('zh-CN', { month: '2-digit', day: '2-digit', hour: '2-digit', minute: '2-digit' });
  }

  function statusText(status) {
    var map = { draft: '草稿', pending: '待审批', collecting: '收集中', paused: '已暂停', closed: '已结束' };
    return map[status] || toText(status) || '未知';
  }

  function statusBadge(status) {
    return el('span', { class: 'badge badge--' + (status || 'draft'), text: statusText(status) });
  }

  function surveyTypeText(type) {
    var found = SURVEY_TYPES.filter(function (item) { return item.value === type; })[0];
    return found ? found.name : (toText(type) || '问卷');
  }

  function absoluteUrl(path) {
    try { return new URL(path, window.location.origin).href; } catch (error) { return path; }
  }

  function copyText(text) {
    if (navigator.clipboard && navigator.clipboard.writeText) {
      return navigator.clipboard.writeText(text).then(function () {
        toast('已复制到剪贴板', 'success');
      }).catch(function () {
        fallbackCopy(text);
      });
    }
    fallbackCopy(text);
    return Promise.resolve();
  }

  function fallbackCopy(text) {
    var input = el('textarea', { value: text, readonly: 'readonly' });
    input.style.position = 'fixed';
    input.style.opacity = '0';
    document.body.appendChild(input);
    input.select();
    try {
      document.execCommand('copy');
      toast('已复制到剪贴板', 'success');
    } catch (error) {
      toast('复制失败，请手动复制链接', 'warning');
    }
    document.body.removeChild(input);
  }

  function sharePath(item) {
    if (!item) return '';
    if (item.share_url) return toText(item.share_url);
    if (item.share_hash) return '/s/' + item.share_hash;
    return '';
  }

  function loadingNode(text) {
    return el('div', { class: 'loading-row', text: text || '加载中…' });
  }

  function pageError(error, retry) {
    var retryButton = el('button', { class: 'button button--primary', type: 'button', text: '重试' });
    retryButton.addEventListener('click', retry);
    return el('div', { class: 'empty' },
      el('strong', { text: '加载失败' }),
      el('p', { text: errorMessage(error) }),
      retryButton
    );
  }

  function brandMark() {
    return el('span', { class: 'brand-mark', text: '舟' });
  }

  function navigate(hash) {
    if (window.location.hash === hash) renderRoute();
    else window.location.hash = hash;
  }

  function parseRoute() {
    var raw = window.location.hash.replace(/^#\/?/, '');
    var parts = raw.split('/').filter(function (part) { return part !== ''; });
    if (!parts.length || parts[0] === 'overview') return { key: 'overview', title: '概览' };
    if (parts[0] === 'surveys') return { key: 'surveys', title: '问卷管理' };
    if (parts[0] === 'approvals') return { key: 'approvals', title: '审批中心' };
    if (parts[0] === 'grading') return { key: 'grading', id: parts[1] || '', title: '阅卷中心' };
    if (parts[0] === 'templates') return { key: 'templates', title: '模板中心' };
    if (parts[0] === 'survey' && parts[2] === 'edit') return { key: 'edit', id: parts[1], title: '编辑问卷' };
    if (parts[0] === 'survey' && parts[2] === 'stats') return { key: 'stats', id: parts[1], title: '问卷统计' };
    if (parts[0] === 'survey' && parts[2] === 'channels') return { key: 'channels', id: parts[1], title: '渠道与分享' };
    return { key: 'overview', title: '概览' };
  }

  function ensureBootstrap() {
    if (state.booted) return Promise.resolve();
    var mePromise = api('/api/v1/auth/me').catch(function (error) {
      if (error.status !== 401) toast(errorMessage(error), 'warning');
      return null;
    });
    var typePromise = api('/api/v1/question-types').catch(function (error) {
      toast('题型列表加载失败，已使用内置题型', 'warning');
      return null;
    });
    return Promise.all([mePromise, typePromise]).then(function (results) {
      var me = results[0];
      if (me && typeof me === 'object') {
        var authData = {};
        if (me.user) authData.user = me.user;
        if (me.team) authData.team = me.team;
        if (me.teams) authData.teams = me.teams;
        if (Object.keys(authData).length) saveAuth(authData);
        if (Array.isArray(me.permissions)) state.permissions = me.permissions;
      }
      var types = results[1];
      state.questionTypes = normalizeQuestionTypes(types);
      state.booted = true;
    });
  }

  function normalizeQuestionTypes(data) {
    var list = Array.isArray(data) ? data : (data && Array.isArray(data.items) ? data.items : []);
    var normalized = list.map(function (item) {
      if (typeof item === 'string') return { type: item, name: item, priority: '', answer: true };
      return {
        type: toText(item.type || item.code),
        name: toText(item.name || item.title || item.type),
        priority: toText(item.priority),
        answer: item.answer !== false
      };
    }).filter(function (item) { return item.type !== ''; });
    return normalized.length ? normalized : FALLBACK_QUESTION_TYPES.slice();
  }

  function renderShell(route) {
    clear(app);
    var layout = el('div', { class: 'layout' });
    var sidebar = el('aside', { class: 'sidebar' });
    var main = el('div', { class: 'main' });
    var topbar = el('header', { class: 'topbar' });
    var content = el('div', { class: 'content' + (route.key === 'edit' ? ' content--wide' : '') });

    sidebar.appendChild(el('div', { class: 'sidebar-brand' }, brandMark(), el('span', { text: '轻舟调研' })));
    sidebar.appendChild(el('div', { class: 'sidebar-group-label', text: '工作台' }));
    var nav = el('nav', { class: 'side-nav' });
    [
      { key: 'overview', hash: '#/overview', label: '数据概览' },
      { key: 'surveys', hash: '#/surveys', label: '问卷管理' },
      { key: 'approvals', hash: '#/approvals', label: '审批中心' },
      { key: 'grading', hash: '#/grading', label: '阅卷中心' },
      { key: 'templates', hash: '#/templates', label: '模板中心' }
    ].forEach(function (item) {
      var link = el('button', {
        type: 'button',
        class: 'side-link' + (route.key === item.key ? ' is-active' : ''),
        onclick: function () { navigate(item.hash); }
      }, el('span', { class: 'dot' }), el('span', { text: item.label }));
      nav.appendChild(link);
    });
    sidebar.appendChild(nav);

    var user = state.user || {};
    var userName = toText(user.real_name || user.username || user.name) || '管理员';
    var teamName = toText(state.team && (state.team.name || state.team.team_name)) || '默认团队';
    var logout = el('button', { class: 'button button--small button--ghost button--block', type: 'button', text: '退出登录' });
    logout.addEventListener('click', function () {
      confirmModal('退出登录', '确定要退出当前账号吗？', function () {
        clearAuth();
        navigate('#/overview');
      });
    });
    sidebar.appendChild(el('div', { class: 'sidebar-foot' },
      el('div', { class: 'sidebar-user' },
        el('div', { class: 'avatar', text: userName.slice(0, 1) }),
        el('div', {}, el('strong', { text: userName }), el('small', { text: teamName }))
      ),
      logout
    ));

    topbar.appendChild(el('div', { class: 'topbar-left' },
      el('div', {}, el('div', { class: 'crumb', text: '轻舟调研 / 管理端' }), el('h1', { class: 'topbar-title', text: route.title }))
    ));

    var teamSelect = el('select', { class: 'select' });
    var teams = state.teams && state.teams.length ? state.teams : (state.team ? [state.team] : []);
    teams.forEach(function (team) {
      var option = el('option', { value: team.id, text: team.name || ('团队 ' + team.id) });
      if (state.team && String(team.id) === String(state.team.id)) option.selected = true;
      teamSelect.appendChild(option);
    });
    if (!teams.length) teamSelect.appendChild(el('option', { text: '默认团队' }));
    teamSelect.addEventListener('change', function () {
      var selected = teams.filter(function (team) { return String(team.id) === teamSelect.value; })[0];
      if (!selected) return;
      state.team = selected;
      writeJSON(STORAGE.team, selected);
      state.booted = false;
      toast('已切换到「' + (selected.name || '团队') + '」', 'success');
      renderRoute();
    });
    topbar.appendChild(el('div', { class: 'topbar-right' },
      el('div', { class: 'team-switcher' }, el('label', { text: '当前团队' }), teamSelect)
    ));

    main.appendChild(topbar);
    main.appendChild(content);
    layout.appendChild(sidebar);
    layout.appendChild(main);
    app.appendChild(layout);
    return content;
  }

  function renderRoute() {
    var serial = ++state.routeSerial;
    if (!state.token) {
      renderAuth();
      return;
    }
    var route = parseRoute();
    var content = renderShell(route);
    content.appendChild(loadingNode());
    ensureBootstrap().then(function () {
      if (serial !== state.routeSerial) return;
      clear(content);
      if (route.key === 'overview') renderOverview(content, serial);
      else if (route.key === 'surveys') renderSurveys(content, serial);
      else if (route.key === 'edit') renderEditor(content, route.id, serial);
      else if (route.key === 'stats') renderStats(content, route.id, serial);
      else if (route.key === 'channels') renderChannels(content, route.id, serial);
      else if (route.key === 'approvals') renderApprovals(content, serial);
      else if (route.key === 'grading') renderGrading(content, route.id, serial);
      else if (route.key === 'templates') renderTemplates(content, serial);
    }).catch(function (error) {
      if (serial !== state.routeSerial) return;
      clear(content);
      content.appendChild(pageError(error, renderRoute));
    });
  }

  function renderAuth() {
    clear(app);
    var mode = 'login';
    var wrap = el('div', { class: 'auth-wrap' });
    var aside = el('div', { class: 'auth-aside' },
      el('div', { class: 'auth-brand' }, brandMark(), el('span', { text: '轻舟调研' })),
      el('div', {},
        el('h1', { text: '让每一次收集，都成为可靠的数据' }),
        el('p', { text: '问卷、表单、考试、投票共用一个工作台，从创建到分析一气呵成。' })
      ),
      el('ul', { class: 'auth-points' },
        el('li', {}, el('span', { text: '1' }), el('span', { text: '可视化编辑与丰富题型' })),
        el('li', {}, el('span', { text: '2' }), el('span', { text: '审批发布与渠道短链' })),
        el('li', {}, el('span', { text: '3' }), el('span', { text: '实时统计与答卷明细' }))
      )
    );
    var card = el('div', { class: 'auth-card' });
    var tabs = el('div', { class: 'auth-tabs' });
    var formHost = el('div');
    var loginTab = el('button', { type: 'button', class: 'auth-tab', text: '登录' });
    var registerTab = el('button', { type: 'button', class: 'auth-tab', text: '注册' });
    loginTab.addEventListener('click', function () { mode = 'login'; draw(); });
    registerTab.addEventListener('click', function () { mode = 'register'; draw(); });
    tabs.appendChild(loginTab);
    tabs.appendChild(registerTab);

    function draw() {
      loginTab.className = 'auth-tab' + (mode === 'login' ? ' is-active' : '');
      registerTab.className = 'auth-tab' + (mode === 'register' ? ' is-active' : '');
      clear(formHost);
      var errorNode = el('div', { class: 'form-error' });
      var form = el('form', { class: 'auth-form' });
      var username = el('input', { class: 'input', type: 'text', autocomplete: 'username', placeholder: '请输入用户名' });
      var password = el('input', { class: 'input', type: 'password', autocomplete: mode === 'login' ? 'current-password' : 'new-password', placeholder: '请输入密码' });
      form.appendChild(el('div', { class: 'field' }, el('label', { text: '用户名' }), username));
      if (mode === 'register') {
        var realName = el('input', { class: 'input', type: 'text', placeholder: '选填，例如：张三' });
        var teamName = el('input', { class: 'input', type: 'text', placeholder: '选填，例如：市场研究组' });
        form.appendChild(el('div', { class: 'field' }, el('label', { text: '姓名' }), realName));
        form.appendChild(el('div', { class: 'field' }, el('label', { text: '团队名称' }), teamName));
      }
      form.appendChild(el('div', { class: 'field' }, el('label', { text: '密码' }), password));
      form.appendChild(errorNode);

      var submit = el('button', { class: 'button button--primary button--block', type: 'submit', text: mode === 'login' ? '登录' : '注册并进入' });
      form.appendChild(submit);
      form.addEventListener('submit', function (event) {
        event.preventDefault();
        clear(errorNode);
        var payload = { username: username.value.trim(), password: password.value };
        if (mode === 'register') {
          payload.real_name = realName.value.trim();
          payload.team_name = teamName.value.trim();
        }
        if (!payload.username || !payload.password) {
          errorNode.appendChild(el('div', { class: 'form-error', text: '用户名和密码不能为空' }));
          return;
        }
        submit.disabled = true;
        submit.textContent = '请稍候…';
        api('/api/v1/auth/' + (mode === 'login' ? 'login' : 'register'), {
          method: 'POST',
          body: payload,
          authRequest: true
        }).then(function (data) {
          clearAuth();
          saveAuth(data);
          state.booted = false;
          return ensureBootstrap();
        }).then(function () {
          toast(mode === 'login' ? '登录成功' : '注册成功', 'success');
          navigate('#/overview');
        }).catch(function (error) {
          showError(error, errorNode);
          submit.disabled = false;
          submit.textContent = mode === 'login' ? '登录' : '注册并进入';
        });
      });
      formHost.appendChild(form);
    }

    card.appendChild(el('h2', { text: '欢迎使用管理端' }));
    card.appendChild(el('p', { class: 'auth-desc', text: '登录或注册团队后即可创建、发布和分析问卷。' }));
    card.appendChild(tabs);
    card.appendChild(formHost);
    card.appendChild(el('div', { class: 'auth-foot', text: '本平台仅用于内部调研与数据收集' }));
    wrap.appendChild(aside);
    wrap.appendChild(el('div', { class: 'auth-main' }, card));
    draw();
    app.appendChild(wrap);
  }

  function renderOverview(content, serial) {
    content.appendChild(loadingNode());
    api('/api/v1/dashboard/overview').then(function (data) {
      if (serial !== state.routeSerial) return;
      clear(content);
      var counts = (data && data.counts) || {};
      var responses = data && data.responses;
      var responseTotal = typeof responses === 'number' ? responses : (responses && (responses.total !== undefined ? responses.total : responses.count)) || 0;
      var cards = [
        { label: '全部问卷', value: counts.all, meta: '团队内全部问卷' },
        { label: '收集中', value: counts.collecting, meta: '正在回收答卷', accent: true },
        { label: '草稿', value: counts.draft, meta: '尚未发布' },
        { label: '待审批', value: counts.pending, meta: '等待管理员处理' },
        { label: '已暂停', value: counts.paused, meta: '可随时恢复' },
        { label: '已结束', value: counts.closed, meta: '已完成收集' }
      ];
      var grid = el('div', { class: 'stat-grid' });
      cards.forEach(function (item) {
        grid.appendChild(el('div', { class: 'stat-card' + (item.accent ? ' stat-card--accent' : '') },
          el('div', { class: 'label', text: item.label }),
          el('div', { class: 'value', text: String(number(item.value, 0)) }),
          el('div', { class: 'meta', text: item.meta })
        ));
      });
      grid.appendChild(el('div', { class: 'stat-card' },
        el('div', { class: 'label', text: '累计答卷' }),
        el('div', { class: 'value', text: String(number(responseTotal, 0)) }),
        el('div', { class: 'meta', text: '全部有效回收' })
      ));
      content.appendChild(grid);

      var overviewGrid = el('div', { class: 'overview-grid' });
      var trendCard = el('section', { class: 'card' },
        el('div', { class: 'card-head' }, el('h2', { class: 'card-title', text: '回收趋势' }), el('span', { class: 'muted', text: '最近数据' }))
      );
      var series = normalizeSeries(responses && typeof responses === 'object' ? (responses.trend || responses.daily || responses.items) : responses);
      trendCard.appendChild(el('div', { class: 'card-body' }, renderBarChart(series)));

      var recentCard = el('section', { class: 'card' },
        el('div', { class: 'card-head' }, el('h2', { class: 'card-title', text: '最近问卷' }),
          el('button', { class: 'button button--small', type: 'button', text: '查看全部', onclick: function () { navigate('#/surveys'); } }))
      );
      var recent = (data && (data.recent_surveys || data.recent)) || [];
      recentCard.appendChild(renderRecentSurveys(Array.isArray(recent) ? recent : (recent.items || [])));
      overviewGrid.appendChild(trendCard);
      overviewGrid.appendChild(recentCard);
      content.appendChild(overviewGrid);
    }).catch(function (error) {
      if (serial !== state.routeSerial) return;
      clear(content);
      content.appendChild(pageError(error, renderRoute));
    });
  }

  function normalizeSeries(source) {
    if (!Array.isArray(source)) return [];
    return source.map(function (item) {
      if (typeof item === 'number') return { label: '', value: item };
      var value = item.count !== undefined ? item.count : (item.value !== undefined ? item.value : (item.responses !== undefined ? item.responses : 0));
      var label = item.date || item.day || item.label || item.name || '';
      return { label: toText(label), value: number(value, 0) };
    });
  }

  function renderBarChart(series) {
    if (!series.length) return el('div', { class: 'empty', text: '暂无趋势数据' });
    var max = Math.max.apply(null, series.map(function (item) { return item.value; }).concat([1]));
    var chart = el('div', { class: 'bar-chart' });
    series.slice(-14).forEach(function (item) {
      var bar = el('span', { class: 'bar' });
      var fill = el('span');
      fill.style.height = Math.max(3, Math.round(item.value / max * 100)) + '%';
      fill.title = String(item.value);
      bar.appendChild(fill);
      bar.appendChild(el('small', { text: item.label }));
      chart.appendChild(bar);
    });
    return chart;
  }

  function renderRecentSurveys(items) {
    var list = el('div', { class: 'list' });
    if (!items.length) {
      list.appendChild(el('div', { class: 'empty', text: '暂无问卷，去创建一个吧' }));
      return list;
    }
    items.slice(0, 8).forEach(function (item) {
      var link = el('button', { class: 'button button--link', type: 'button', text: toText(item.title) || '未命名问卷' });
      link.addEventListener('click', function () { navigate('#/survey/' + item.id + '/edit'); });
      list.appendChild(el('div', { class: 'list-item' },
        el('div', {}, link, el('small', { text: surveyTypeText(item.type) + ' · 更新于 ' + formatDate(item.updated_at) })),
        statusBadge(item.status)
      ));
    });
    return list;
  }

  function renderSurveys(content, serial) {
    var toolbar = el('div', { class: 'toolbar' });
    var statusSelect = el('select', { class: 'select' });
    [['', '全部状态'], ['draft', '草稿'], ['pending', '待审批'], ['collecting', '收集中'], ['paused', '已暂停'], ['closed', '已结束']].forEach(function (pair) {
      var option = el('option', { value: pair[0], text: pair[1] });
      if (state.surveyFilters.status === pair[0]) option.selected = true;
      statusSelect.appendChild(option);
    });
    var typeSelect = el('select', { class: 'select' });
    [{ value: '', name: '全部类型' }].concat(SURVEY_TYPES).forEach(function (type) {
      var option = el('option', { value: type.value, text: type.name });
      if (state.surveyFilters.type === type.value) option.selected = true;
      typeSelect.appendChild(option);
    });
    var keyword = el('input', { class: 'input', type: 'search', placeholder: '搜索问卷标题', value: state.surveyFilters.keyword });
    var createButton = el('button', { class: 'button button--primary', type: 'button', text: '+ 创建问卷' });
    createButton.addEventListener('click', openCreateSurvey);
    toolbar.appendChild(el('div', { class: 'field' }, el('label', { text: '状态' }), statusSelect));
    toolbar.appendChild(el('div', { class: 'field' }, el('label', { text: '类型' }), typeSelect));
    toolbar.appendChild(el('div', { class: 'field field--grow' }, el('label', { text: '关键词' }), keyword));
    toolbar.appendChild(el('div', { class: 'toolbar-actions' }, createButton));

    var resultHost = el('div');
    content.appendChild(toolbar);
    content.appendChild(resultHost);

    function load() {
      clear(resultHost);
      resultHost.appendChild(loadingNode());
      var query = new URLSearchParams({
        status: state.surveyFilters.status,
        type: state.surveyFilters.type,
        keyword: state.surveyFilters.keyword,
        page: String(state.surveyFilters.page),
        per_page: String(state.surveyFilters.per_page)
      });
      api('/api/v1/surveys?' + query.toString()).then(function (data) {
        if (serial !== state.routeSerial) return;
        clear(resultHost);
        resultHost.appendChild(renderSurveyTable(data || {}));
      }).catch(function (error) {
        if (serial !== state.routeSerial) return;
        clear(resultHost);
        resultHost.appendChild(pageError(error, load));
      });
    }

    statusSelect.addEventListener('change', function () {
      state.surveyFilters.status = statusSelect.value;
      state.surveyFilters.page = 1;
      load();
    });
    typeSelect.addEventListener('change', function () {
      state.surveyFilters.type = typeSelect.value;
      state.surveyFilters.page = 1;
      load();
    });
    var keywordTimer = null;
    keyword.addEventListener('input', function () {
      window.clearTimeout(keywordTimer);
      keywordTimer = window.setTimeout(function () {
        state.surveyFilters.keyword = keyword.value.trim();
        state.surveyFilters.page = 1;
        load();
      }, 350);
    });

    function renderSurveyTable(data) {
      var wrapper = el('div');
      var tableWrap = el('div', { class: 'table-wrap' });
      var table = el('table');
      var thead = el('thead', {}, el('tr', {},
        el('th', { text: '问卷' }),
        el('th', { text: '类型' }),
        el('th', { text: '状态' }),
        el('th', { text: '答卷' }),
        el('th', { text: '更新时间' }),
        el('th', { text: '操作' })
      ));
      var tbody = el('tbody');
      var items = Array.isArray(data.items) ? data.items : [];
      if (!items.length) {
        tbody.appendChild(el('tr', {}, el('td', { colspan: '6' }, el('div', { class: 'empty', text: '没有符合条件的问卷' }))));
      }
      items.forEach(function (item) {
        var actions = el('div', { class: 'cell-actions' });
        var edit = el('button', { class: 'button button--small', type: 'button', text: '编辑' });
        edit.addEventListener('click', function () { navigate('#/survey/' + item.id + '/edit'); });
        actions.appendChild(edit);
        var stats = el('button', { class: 'button button--small', type: 'button', text: '统计' });
        stats.addEventListener('click', function () { navigate('#/survey/' + item.id + '/stats'); });
        actions.appendChild(stats);
        var channels = el('button', { class: 'button button--small', type: 'button', text: '渠道' });
        channels.addEventListener('click', function () { navigate('#/survey/' + item.id + '/channels'); });
        actions.appendChild(channels);
        var copyLink = el('button', { class: 'button button--small', type: 'button', text: '短链' });
        copyLink.addEventListener('click', function () {
          var path = sharePath(item);
          if (!path) { toast('该问卷暂无短链', 'warning'); return; }
          copyText(absoluteUrl(path));
        });
        actions.appendChild(copyLink);

        var status = item.status;
        if (status === 'draft' || status === 'paused') {
          actions.appendChild(stateAction(item.id, 'publish', '发布'));
          actions.appendChild(stateAction(item.id, 'approval', '提交审批'));
        }
        if (status === 'collecting') actions.appendChild(stateAction(item.id, 'pause', '暂停'));
        if (status === 'paused') actions.appendChild(stateAction(item.id, 'resume', '恢复'));
        if (status === 'collecting' || status === 'paused') actions.appendChild(stateAction(item.id, 'close', '结束'));
        if (status === 'pending') actions.appendChild(stateAction(item.id, 'withdraw-approval', '撤回审批'));

        var duplicate = el('button', { class: 'button button--small', type: 'button', text: '复制' });
        duplicate.addEventListener('click', function () {
          confirmModal('复制问卷', '确定要复制这份问卷吗？', function () {
            return api('/api/v1/surveys/' + item.id + '/duplicate', { method: 'POST' }).then(function () {
              toast('问卷已复制', 'success');
              load();
            });
          });
        });
        actions.appendChild(duplicate);

        var remove = el('button', { class: 'button button--small button--danger', type: 'button', text: '删除' });
        remove.addEventListener('click', function () {
          confirmModal('删除问卷', '删除后无法恢复，确定继续吗？', function () {
            return api('/api/v1/surveys/' + item.id, { method: 'DELETE' }).then(function () {
              toast('问卷已删除', 'success');
              load();
            });
          }, true);
        });
        actions.appendChild(remove);

        tbody.appendChild(el('tr', {},
          el('td', { class: 'cell-title' }, el('strong', { text: toText(item.title) || '未命名问卷' }), el('small', { text: toText(item.description) })),
          el('td', { text: surveyTypeText(item.type) }),
          el('td', {}, statusBadge(status)),
          el('td', { text: String(number(item.response_count, 0)) }),
          el('td', { class: 'muted', text: formatDate(item.updated_at) }),
          el('td', {}, actions)
        ));
      });
      table.appendChild(thead);
      table.appendChild(tbody);
      tableWrap.appendChild(table);
      wrapper.appendChild(tableWrap);

      var page = Math.max(1, number(data.page, 1));
      var perPage = Math.max(1, number(data.per_page, 20));
      var total = number(data.total, 0);
      var prev = el('button', { class: 'button button--small', type: 'button', text: '上一页', disabled: page <= 1 });
      prev.addEventListener('click', function () {
        state.surveyFilters.page = Math.max(1, page - 1);
        load();
      });
      var next = el('button', { class: 'button button--small', type: 'button', text: '下一页', disabled: data.has_more === false || page * perPage >= total });
      next.addEventListener('click', function () {
        state.surveyFilters.page = page + 1;
        load();
      });
      wrapper.appendChild(el('div', { class: 'pagination' },
        el('span', { text: '共 ' + total + ' 条 · 第 ' + page + ' 页' }),
        prev,
        next
      ));
      return wrapper;
    }

    function stateAction(id, action, label) {
      var button = el('button', { class: 'button button--small', type: 'button', text: label });
      button.addEventListener('click', function () {
        if (action === 'close' || action === 'pause') {
          confirmModal(label + '问卷', '确定要' + label + '这份问卷吗？', function () { return runStateAction(id, action, label); });
        } else {
          runStateAction(id, action, label);
        }
      });
      return button;
    }

    function runStateAction(id, action, label) {
      var path = '/api/v1/surveys/' + id + '/' + action;
      return api(path, { method: 'POST' }).then(function () {
        toast(label + '成功', 'success');
        load();
      });
    }

    load();
  }

  function templateDraft(item) {
    var source = item && item.draft;
    if (typeof source === 'string') {
      try { source = JSON.parse(source); } catch (error) { source = null; }
    }
    return normalizeDraft(source);
  }

  function renderTemplates(content, serial) {
    var stateFilters = { category: '', keyword: '' };
    var toolbar = el('div', { class: 'toolbar' });
    var category = el('select', { class: 'select' });
    var keyword = el('input', { class: 'input', type: 'search', placeholder: '搜索模板名称或说明', value: '' });
    var filterButton = el('button', { class: 'button button--primary', type: 'button', text: '筛选' });
    var resultHost = el('div');
    var categories = ['', 'satisfaction', 'nps', 'employee', 'market', 'custom'];
    var categoryLabels = {
      '': '全部分类', satisfaction: '满意度', nps: 'NPS', employee: '员工调研', market: '市场研究', custom: '自定义'
    };

    categories.forEach(function (value) {
      category.appendChild(el('option', { value: value, text: categoryLabels[value] || value }));
    });
    toolbar.appendChild(el('div', { class: 'field' }, el('label', { text: '分类' }), category));
    toolbar.appendChild(el('div', { class: 'field field--grow' }, el('label', { text: '关键词' }), keyword));
    toolbar.appendChild(el('div', { class: 'toolbar-actions' }, filterButton));
    content.appendChild(toolbar);
    content.appendChild(resultHost);

    function load() {
      if (serial !== state.routeSerial) return;
      clear(resultHost);
      resultHost.appendChild(loadingNode());
      var query = new URLSearchParams({ category: stateFilters.category, keyword: stateFilters.keyword });
      api('/api/v1/templates?' + query.toString()).then(function (data) {
        if (serial !== state.routeSerial) return;
        clear(resultHost);
        var items = Array.isArray(data) ? data : (data && Array.isArray(data.items) ? data.items : []);
        if (!items.length) {
          resultHost.appendChild(el('div', { class: 'empty' },
            el('strong', { text: '暂无模板' }),
            el('p', { text: '可以调整筛选条件，或在编辑器中把问卷存为模板。' })
          ));
          return;
        }
        var grid = el('div', { class: 'template-grid' });
        items.forEach(function (item) { grid.appendChild(renderTemplateCard(item)); });
        resultHost.appendChild(grid);
      }).catch(function (error) {
        if (serial !== state.routeSerial) return;
        clear(resultHost);
        resultHost.appendChild(pageError(error, load));
      });
    }

    function renderTemplateCard(item) {
      var draft = templateDraft(item);
      var preview = el('div', { class: 'template-card-preview' },
        el('h4', {}, renderRichInto(el('span'), draft.title, toText(item.name) || '未命名模板')),
        el('p', {}, renderRichInto(el('span'), draft.description, '暂无模板说明'))
      );
      draft.groups.slice(0, 1).forEach(function (group) {
        group.questions.slice(0, 3).forEach(function (question) {
          preview.appendChild(el('div', { class: 'template-question' }, renderRichInto(el('span'), question.title, '未命名题目')));
        });
      });

      var useButton = el('button', { class: 'button button--small button--primary', type: 'button', text: '使用模板' });
      useButton.addEventListener('click', function () {
        confirmModal('使用模板', '将基于「' + (toText(item.name) || '该模板') + '」创建一份新问卷，确定继续吗？', function () {
          return api('/api/v1/templates/' + encodeURIComponent(item.id) + '/create-survey', { method: 'POST' }).then(function (survey) {
            if (serial !== state.routeSerial) return false;
            toast('问卷已从模板创建', 'success');
            navigate('#/survey/' + survey.id + '/edit');
          });
        });
      });
      var previewButton = el('button', { class: 'button button--small', type: 'button', text: '预览' });
      previewButton.addEventListener('click', function () {
        var body = el('div', { class: 'template-preview' }, preview.cloneNode(true));
        openModal({ title: toText(item.name) || '模板预览', body: body, wide: true });
      });
      var actions = el('div', { class: 'template-card-actions' }, previewButton, useButton);

      var custom = item.is_builtin === false || item.is_public === false || item.category === 'custom';
      if (custom) {
        var remove = el('button', { class: 'button button--small button--danger', type: 'button', text: '删除' });
        remove.addEventListener('click', function () {
          confirmModal('删除模板', '确定删除该模板吗？', function () {
            return api('/api/v1/templates/' + encodeURIComponent(item.id), { method: 'DELETE' }).then(function () {
              if (serial !== state.routeSerial) return false;
              toast('模板已删除', 'success');
              load();
            });
          }, true);
        });
        actions.appendChild(remove);
      }

      return el('div', { class: 'template-card' },
        el('div', { class: 'template-card-head' },
          el('strong', { text: toText(item.name) || '未命名模板' }),
          el('span', { class: 'badge badge--P1', text: item.category ? toText(item.category) : '通用' })
        ),
        el('p', { class: 'template-card-meta', text: surveyTypeText(item.type) + ' · ' + (custom ? '自定义' : (item.is_public === false ? '私有' : '内置')) }),
        preview,
        actions
      );
    }

    category.addEventListener('change', function () {
      stateFilters.category = category.value;
      load();
    });
    filterButton.addEventListener('click', function () {
      stateFilters.keyword = keyword.value.trim();
      load();
    });
    keyword.addEventListener('keydown', function (event) {
      if (event.key === 'Enter') {
        event.preventDefault();
        stateFilters.keyword = keyword.value.trim();
        load();
      }
    });

    load();
  }

  function openCreateSurvey() {
    var errorNode = el('div', { class: 'form-error' });
    var title = el('input', { class: 'input', placeholder: '例如：2026 用户满意度调研' });
    var description = el('textarea', { class: 'textarea', placeholder: '向受访者说明调研目的与填写要求（选填）' });
    var type = el('select', { class: 'select' });
    SURVEY_TYPES.forEach(function (item) { type.appendChild(el('option', { value: item.value, text: item.name })); });
    var body = el('div', { class: 'modal-form' },
      el('div', { class: 'field' }, el('label', { text: '问卷标题' }), title),
      el('div', { class: 'field' }, el('label', { text: '问卷说明' }), description),
      el('div', { class: 'field' }, el('label', { text: '场景类型' }), type),
      errorNode
    );
    openModal({
      title: '创建新问卷',
      body: body,
      confirmText: '创建并编辑',
      onConfirm: function () {
        clear(errorNode);
        var name = title.value.trim();
        if (!name) {
          errorNode.appendChild(el('div', { class: 'form-error', text: '请填写问卷标题' }));
          return false;
        }
        var draft = {
          title: name,
          description: description.value.trim(),
          type: type.value,
          groups: [{ title: '默认分组', description: '', questions: [] }],
          logic: [],
          settings: { show_progress: true, captcha_enabled: false }
        };
        return api('/api/v1/surveys', { method: 'POST', body: draft }).then(function (survey) {
          toast('问卷已创建', 'success');
          navigate('#/survey/' + survey.id + '/edit');
        });
      }
    });
  }

  /* ---------- 问卷编辑器 ---------- */

  function normalizeDraft(raw) {
    var source = raw && typeof raw === 'object' ? raw : {};
    var groups = Array.isArray(source.groups) && source.groups.length ? source.groups.map(function (group) {
      var item = group && typeof group === 'object' ? group : {};
      return {
        id: item.id,
        title: toText(item.title) || '未命名分组',
        description: toText(item.description),
        questions: Array.isArray(item.questions) ? item.questions.map(normalizeQuestion) : []
      };
    }) : [];
    if (!groups.length) groups.push({ title: '默认分组', description: '', questions: [] });
    return {
      title: toText(source.title) || '未命名问卷',
      description: toText(source.description),
      type: toText(source.type) || 'survey',
      groups: groups,
      logic: Array.isArray(source.logic) ? source.logic : [],
      settings: source.settings && typeof source.settings === 'object' ? source.settings : {}
    };
  }

  function normalizeQuestion(raw) {
    var item = raw && typeof raw === 'object' ? raw : {};
    var settings = item.settings && typeof item.settings === 'object' ? item.settings : {};
    return {
      id: item.id,
      db_id: item.db_id,
      code: toText(item.code) || 'Q1',
      type: toText(item.type) || 'text',
      title: toText(item.title) || '未命名题目',
      description: toText(item.description),
      required: item.required !== false,
      settings: settings,
      options: Array.isArray(item.options) ? item.options.map(function (option) {
        var opt = option && typeof option === 'object' ? option : {};
        return { id: opt.id, db_id: opt.db_id, code: toText(opt.code) || 'A', label: toText(opt.label), score: opt.score === undefined || opt.score === null || opt.score === '' ? null : number(opt.score, 0) };
      }) : []
    };
  }

  function renderEditor(content, id, serial) {
    content.appendChild(loadingNode());
    api('/api/v1/surveys/' + id).then(function (survey) {
      if (serial !== state.routeSerial) return;
      clear(content);
      setupEditor(content, survey || {}, serial);
    }).catch(function (error) {
      if (serial !== state.routeSerial) return;
      clear(content);
      content.appendChild(pageError(error, renderRoute));
    });
  }

  function setupEditor(content, survey, serial) {
    var draft = normalizeDraft(survey.draft || survey);
    var revision = number(survey.draft_version_no !== undefined ? survey.draft_version_no : survey.revision, 0);
    var editor = {
      id: survey.id,
      serial: serial,
      survey: survey,
      draft: draft,
      revision: revision,
      dirty: false,
      saving: false,
      saveTimer: null,
      selectedCode: null,
      drag: null,
      panels: {}
    };
    state.editor = editor;

    var root = el('div', { class: 'editor' });
    var top = el('div', { class: 'editor-top' });
    var titleInput = el('input', { class: 'input title-input', type: 'text', value: draft.title, 'aria-label': '问卷标题' });
    var statusNode = el('span', { class: 'editor-status', text: '已保存' });
    titleInput.addEventListener('input', function () {
      editor.draft.title = titleInput.value;
      markDirty();
      refreshIntro();
    });
    var preview = el('button', { class: 'button', type: 'button', text: '预览' });
    preview.addEventListener('click', openPreview);
    var logicButton = el('button', { class: 'button', type: 'button', text: '显示逻辑' });
    logicButton.addEventListener('click', function () { openLogicModal(serial); });
    var saveTemplate = el('button', { class: 'button', type: 'button', text: '存为模板' });
    saveTemplate.addEventListener('click', function () { openSaveAsTemplate(serial); });
    var save = el('button', { class: 'button', type: 'button', text: '保存草稿' });
    save.addEventListener('click', function () {
      validateLogic({ display: true }).then(function (result) {
        if (editor.serial !== state.routeSerial || !result.valid) return null;
        return performSave({ skipLogicValidation: true });
      }).catch(noop);
    });
    var publish = el('button', { class: 'button button--primary', type: 'button', text: '发布' });
    publish.addEventListener('click', function () {
      validateLogic({ display: true }).then(function (result) {
        if (editor.serial !== state.routeSerial || !result.valid) return false;
        return flushSave({ skipLogicValidation: true }).then(function (ok) {
          if (editor.serial !== state.routeSerial || !ok) return false;
          return runSurveyAction('publish', '发布').then(function () { navigate('#/surveys'); });
        });
      }).catch(function (error) { showError(error); });
    });
    var approval = el('button', { class: 'button', type: 'button', text: '提交审批' });
    approval.addEventListener('click', function () {
      flushSave().then(function (ok) {
        if (editor.serial !== state.routeSerial || !ok) return false;
        return runSurveyAction('approval', '提交审批').then(function () { navigate('#/approvals'); });
      }).catch(function (error) { showError(error); });
    });
    var back = el('button', { class: 'button button--ghost', type: 'button', text: '返回列表' });
    back.addEventListener('click', function () { navigate('#/surveys'); });
    top.appendChild(titleInput);
    top.appendChild(statusNode);
    top.appendChild(back);
    top.appendChild(preview);
    top.appendChild(logicButton);
    top.appendChild(saveTemplate);
    top.appendChild(save);
    top.appendChild(approval);
    top.appendChild(publish);

    var left = el('div', { class: 'editor-panel editor-panel--left' });
    var canvas = el('div', { class: 'canvas' });
    var right = el('div', { class: 'editor-panel editor-panel--right' });
    var grid = el('div', { class: 'editor-grid' }, left, canvas, right);
    root.appendChild(top);
    root.appendChild(grid);
    content.appendChild(root);

    editor.panels = { status: statusNode, left: left, canvas: canvas, right: right, title: titleInput };
    renderTypePanel();
    renderCanvas();
    renderProperties();

    function noop() {}

    function markDirty() {
      editor.dirty = true;
      statusNode.className = 'editor-status is-dirty';
      statusNode.textContent = '未保存';
      window.clearTimeout(editor.saveTimer);
      editor.saveTimer = window.setTimeout(function () { performSave().catch(noop); }, 900);
    }

    function markSaved() {
      editor.dirty = false;
      statusNode.className = 'editor-status';
      statusNode.textContent = '已保存 ' + new Date().toLocaleTimeString('zh-CN', { hour: '2-digit', minute: '2-digit', second: '2-digit' });
    }

    function saveRevision(data) {
      if (!data || typeof data !== 'object') {
        editor.revision = editor.revision + 1;
        return;
      }
      var next = data.draft_version_no !== undefined ? data.draft_version_no : data.revision;
      editor.revision = next !== undefined ? number(next, editor.revision + 1) : editor.revision + 1;
    }

    function validateLogic(options) {
      var opts = options || {};
      if (editor.serial !== state.routeSerial) return Promise.resolve({ valid: false, errors: ['页面已切换'], warnings: [] });
      return api('/api/v1/surveys/' + editor.id + '/logic/validate', {
        method: 'POST',
        body: { draft: editor.draft }
      }).then(function (result) {
        if (editor.serial !== state.routeSerial) return { valid: false, errors: ['页面已切换'], warnings: [] };
        var payload = result || {};
        var errors = Array.isArray(payload.errors) ? payload.errors.map(toText) : [];
        var warnings = Array.isArray(payload.warnings) ? payload.warnings.map(toText) : [];
        if (opts.applyNormalized && Array.isArray(payload.normalized_rules)) editor.draft.logic = payload.normalized_rules;
        if (opts.target) renderLogicMessages(opts.target, errors, warnings);
        if (errors.length) {
          statusNode.textContent = '逻辑校验未通过';
          toast('逻辑校验未通过：' + errors.slice(0, 2).join('；'), 'error');
        } else if (warnings.length && !opts.target) {
          toast('逻辑提示：' + warnings.slice(0, 2).join('；'), 'warning');
        }
        return { valid: errors.length === 0, errors: errors, warnings: warnings };
      }).catch(function (error) {
        if (editor.serial !== state.routeSerial) return { valid: false, errors: ['页面已切换'], warnings: [] };
        showError(error);
        return { valid: false, errors: [errorMessage(error)], warnings: [] };
      });
    }

    function renderLogicMessages(target, errors, warnings) {
      if (!target) return;
      clear(target);
      errors.forEach(function (message) { target.appendChild(el('div', { class: 'form-error', text: message })); });
      warnings.forEach(function (message) { target.appendChild(el('div', { class: 'logic-warning', text: message })); });
    }

    function saveDraftNow(options) {
      if (editor.saving) return Promise.resolve(null);
      editor.saving = true;
      statusNode.textContent = '保存中…';
      return api('/api/v1/surveys/' + editor.id + '/draft', {
        method: 'PUT',
        body: { revision: editor.revision, draft: editor.draft },
        idempotencyKey: options && options.idempotencyKey
      }).then(function (data) {
        saveRevision(data);
        markSaved();
        return data;
      }).catch(function (error) {
        editor.saving = false;
        statusNode.textContent = '保存失败';
        if (error.status === 409) openConflictModal();
        else showError(error);
        throw error;
      }).then(function (data) {
        editor.saving = false;
        return data;
      });
    }

    function performSave(options) {
      var opts = options || {};
      if (opts.skipLogicValidation) return saveDraftNow(opts);
      return validateLogic().then(function (result) {
        if (!result.valid) return null;
        return saveDraftNow(opts);
      });
    }

    function flushSave(options) {
      if (!editor.dirty) return Promise.resolve(true);
      return performSave(options).then(function (data) { return data !== null; }).catch(function () { return false; });
    }

    function openConflictModal() {
      var body = el('div', {},
        el('p', { text: '草稿版本已被其他操作更新。请选择处理方式：' }),
        el('p', { class: 'field-hint', text: '使用服务端版本会丢失当前未保存修改；覆盖服务端版本会以当前编辑器内容为准。' })
      );
      openModal({
        title: '草稿版本冲突',
        body: body,
        actions: [
          { label: '取消', onClick: function (close) { close(); } },
          {
            label: '使用服务端版本',
            onClick: function () {
              return api('/api/v1/surveys/' + editor.id).then(function (survey) {
                if (editor.serial !== state.routeSerial) return false;
                editor.draft = normalizeDraft(survey.draft || survey);
                editor.revision = number(survey.draft_version_no !== undefined ? survey.draft_version_no : survey.revision, 0);
                editor.selectedCode = null;
                titleInput.value = editor.draft.title;
                renderAll();
                markSaved();
                toast('已载入服务端版本', 'success');
              });
            }
          },
          {
            label: '覆盖服务端版本',
            className: 'button button--danger',
            onClick: function () {
              if (editor.serial !== state.routeSerial) return false;
              return api('/api/v1/surveys/' + editor.id + '/draft', {
                method: 'PUT',
                body: { revision: 0, draft: editor.draft }
              }).then(function (data) {
                if (editor.serial !== state.routeSerial) return false;
                saveRevision(data);
                markSaved();
                toast('已覆盖服务端版本', 'success');
              });
            }
          }
        ]
      });
    }

    function runSurveyAction(action, label) {
      return api('/api/v1/surveys/' + editor.id + '/' + action, { method: 'POST' }).then(function () {
        toast(label + '成功', 'success');
      });
    }

    function setDragPayload(event, payload, node) {
      if (!event || !event.dataTransfer) return;
      event.dataTransfer.setData('text/plain', JSON.stringify(payload));
      event.dataTransfer.effectAllowed = 'move';
      editor.drag = payload;
      if (node) node.classList.add('is-dragging');
    }

    function clearDragMarkers() {
      editor.drag = null;
      var nodes = canvas.querySelectorAll('.is-dragging, .drag-over, .drop-before, .drop-after');
      Array.prototype.forEach.call(nodes, function (node) {
        node.classList.remove('is-dragging', 'drag-over', 'drop-before', 'drop-after');
      });
    }

    function moveDraggedQuestion(sourceGroupIndex, sourceQuestionIndex, targetGroupIndex, targetQuestionIndex, insertAfter) {
      var groups = editor.draft.groups;
      var sourceGroup = groups[sourceGroupIndex];
      var targetGroup = groups[targetGroupIndex];
      if (!sourceGroup || !targetGroup || !sourceGroup.questions[sourceQuestionIndex]) return;
      var question = sourceGroup.questions.splice(sourceQuestionIndex, 1)[0];
      var insertIndex = targetQuestionIndex === null || targetQuestionIndex === undefined
        ? targetGroup.questions.length
        : targetQuestionIndex + (insertAfter ? 1 : 0);
      if (sourceGroupIndex === targetGroupIndex && sourceQuestionIndex < insertIndex) insertIndex -= 1;
      targetGroup.questions.splice(Math.max(0, Math.min(insertIndex, targetGroup.questions.length)), 0, question);
      editor.selectedCode = question.code;
      markDirty();
      renderAll();
    }

    function moveDraggedGroup(sourceIndex, targetIndex, insertAfter) {
      var groups = editor.draft.groups;
      if (!groups[sourceIndex] || !groups[targetIndex] || sourceIndex === targetIndex) return;
      var group = groups.splice(sourceIndex, 1)[0];
      var insertIndex = targetIndex + (insertAfter ? 1 : 0);
      if (sourceIndex < insertIndex) insertIndex -= 1;
      groups.splice(Math.max(0, Math.min(insertIndex, groups.length)), 0, group);
      markDirty();
      renderAll();
    }

    function renderAll() {
      renderTypePanel();
      renderCanvas();
      renderProperties();
      refreshIntro();
    }

    function refreshIntro() {
      var intro = canvas.querySelector('.survey-intro');
      if (!intro) return;
      var heading = intro.querySelector('h2');
      var paragraph = intro.querySelector('.survey-intro-desc');
      if (heading) heading.textContent = editor.draft.title;
      if (paragraph) renderRichInto(paragraph, editor.draft.description, '请填写问卷说明');
    }

    function renderTypePanel() {
      clear(left);
      left.appendChild(el('h3', { class: 'panel-heading', text: '题型面板' }));
      left.appendChild(el('p', { class: 'panel-note', text: '点击题型添加到当前分组，或拖入指定分组' }));
      var groups = { P0: '常用题型', P1: '扩展题型', P2: '高级题型', '': '其他题型' };
      var types = state.questionTypes.slice().sort(function (a, b) {
        var priority = { P0: 0, P1: 1, P2: 2 };
        return (priority[a.priority] === undefined ? 3 : priority[a.priority]) - (priority[b.priority] === undefined ? 3 : priority[b.priority]);
      });
      var currentKey = null;
      editor.sortedTypes = types;
      var list = el('div', { class: 'type-list' });
      types.forEach(function (type, index) {
        var key = groups[type.priority] ? type.priority : '';
        if (key !== currentKey) {
          currentKey = key;
          list.appendChild(el('div', { class: 'type-section-label', text: groups[key] || '其他题型' }));
        }
        var button = el('button', { class: 'type-item', type: 'button', draggable: true, title: '点击添加，或拖入分组' },
          el('span', { text: type.name }),
          el('span', { class: 'badge badge--' + (type.priority || 'P2'), text: type.priority || '扩展' })
        );
        button.addEventListener('click', function () { addQuestion(type); });
        button.addEventListener('dragstart', function (event) {
          setDragPayload(event, { kind: 'type', typeIndex: index }, button);
        });
        button.addEventListener('dragend', clearDragMarkers);
        list.appendChild(button);
      });
      left.appendChild(list);
    }

    function renderCanvas() {
      clear(canvas);
      var introDescription = el('div', { class: 'survey-intro-desc' });
      renderRichInto(introDescription, editor.draft.description, '请填写问卷说明');
      canvas.appendChild(el('div', { class: 'survey-intro' },
        el('h2', { text: editor.draft.title }),
        introDescription
      ));
      editor.draft.groups.forEach(function (group, groupIndex) {
        var block = el('div', { class: 'group-block', draggable: true, title: '拖动分组可调整顺序' });
        block.dataset.groupIndex = String(groupIndex);
        var groupInput = el('input', { class: 'input', type: 'text', value: group.title, 'aria-label': '分组标题' });
        groupInput.addEventListener('input', function () { group.title = groupInput.value; markDirty(); });
        var descriptionInput = el('input', { class: 'input', type: 'text', value: group.description, placeholder: '分组说明（选填）', 'aria-label': '分组说明' });
        descriptionInput.addEventListener('input', function () { group.description = descriptionInput.value; markDirty(); });
        var addQuestionButton = el('button', { class: 'button button--small', type: 'button', text: '+ 添加题目' });
        addQuestionButton.addEventListener('click', function () { addQuestion(state.questionTypes[0] || FALLBACK_QUESTION_TYPES[0], group); });
        var bulkButton = el('button', { class: 'button button--small', type: 'button', text: '批量录入' });
        bulkButton.addEventListener('click', function () { openBulkImport(group); });
        var upGroup = el('button', { class: 'icon-button', type: 'button', text: '↑', title: '上移分组', disabled: groupIndex === 0 });
        upGroup.addEventListener('click', function () { moveItem(editor.draft.groups, groupIndex, -1); markDirty(); renderCanvas(); });
        var downGroup = el('button', { class: 'icon-button', type: 'button', text: '↓', title: '下移分组', disabled: groupIndex === editor.draft.groups.length - 1 });
        downGroup.addEventListener('click', function () { moveItem(editor.draft.groups, groupIndex, 1); markDirty(); renderCanvas(); });
        var removeGroup = el('button', { class: 'icon-button', type: 'button', text: '×', title: '删除分组', disabled: editor.draft.groups.length <= 1 });
        removeGroup.addEventListener('click', function () {
          confirmModal('删除分组', '该分组下的题目也会被删除，确定继续吗？', function () {
            editor.draft.groups.splice(groupIndex, 1);
            editor.selectedCode = null;
            markDirty();
            renderAll();
          }, true);
        });
        block.appendChild(el('div', { class: 'group-head' },
          groupInput,
          addQuestionButton,
          bulkButton,
          upGroup,
          downGroup,
          removeGroup
        ));
        block.appendChild(el('div', { style: { padding: '10px 14px 0' } }, descriptionInput));

        group.questions.forEach(function (question, questionIndex) {
          var card = el('div', {
            class: 'question-card' + (editor.selectedCode === question.code ? ' is-selected' : ''),
            draggable: true,
            title: '拖动题目可调整顺序或移动到其他分组'
          });
          card.dataset.questionIndex = String(questionIndex);
          card.addEventListener('dragstart', function (event) {
            event.stopPropagation();
            setDragPayload(event, { kind: 'question', groupIndex: groupIndex, questionIndex: questionIndex }, card);
          });
          card.addEventListener('dragend', clearDragMarkers);
          var head = el('div', { class: 'question-head' });
          var up = el('button', { class: 'icon-button', type: 'button', text: '↑', title: '上移题目', disabled: questionIndex === 0 });
          up.addEventListener('click', function (event) { event.stopPropagation(); moveItem(group.questions, questionIndex, -1); markDirty(); renderCanvas(); });
          var down = el('button', { class: 'icon-button', type: 'button', text: '↓', title: '下移题目', disabled: questionIndex === group.questions.length - 1 });
          down.addEventListener('click', function (event) { event.stopPropagation(); moveItem(group.questions, questionIndex, 1); markDirty(); renderCanvas(); });
          var remove = el('button', { class: 'icon-button', type: 'button', text: '×', title: '删除题目' });
          remove.addEventListener('click', function (event) {
            event.stopPropagation();
            confirmModal('删除题目', '确定删除该题吗？', function () {
              group.questions.splice(questionIndex, 1);
              if (editor.selectedCode === question.code) editor.selectedCode = null;
              markDirty();
              renderAll();
            }, true);
          });
          var canvasTitle = el('div', { class: 'question-title' });
          renderRichInto(canvasTitle, question.title, '未命名题目');
          head.appendChild(el('span', { class: 'question-index', text: String(questionIndex + 1) }));
          head.appendChild(el('div', { class: 'question-main' },
            canvasTitle,
            el('div', { class: 'question-meta' },
              el('span', { text: typeName(question.type) }),
              el('span', { text: '代码 ' + question.code }),
              question.required && !NON_ANSWER_TYPES[question.type] ? el('span', { text: '必答' }) : null
            )
          ));
          head.appendChild(el('div', { class: 'question-actions' }, up, down, remove));
          card.appendChild(head);
          if (OPTION_TYPES[question.type] && question.options.length) {
            var preview = el('div', { class: 'option-preview' });
            question.options.slice(0, 8).forEach(function (option) {
              preview.appendChild(el('span', { text: option.code + '. ' + (option.label || '未命名选项') }));
            });
            card.appendChild(preview);
          }
          card.addEventListener('click', function () {
            editor.selectedCode = question.code;
            renderCanvas();
            renderProperties();
          });
          block.appendChild(card);
        });
        if (!group.questions.length) block.appendChild(el('div', { class: 'empty', text: '该分组还没有题目' }));
        block.appendChild(el('div', { class: 'group-foot' },
          el('button', { class: 'button button--small', type: 'button', text: '+ 增加分组', onclick: addGroup })
        ));

        block.addEventListener('dragstart', function (event) {
          if (closestByClass(event.target, 'question-card')) return;
          setDragPayload(event, { kind: 'group', groupIndex: groupIndex }, block);
        });
        block.addEventListener('dragend', clearDragMarkers);
        block.addEventListener('dragover', function (event) {
          var payload = editor.drag;
          if (!payload) return;
          if (payload.kind === 'group' && payload.groupIndex === groupIndex) return;
          event.preventDefault();
          event.stopPropagation();
          if (event.dataTransfer) event.dataTransfer.dropEffect = 'move';
          Array.prototype.forEach.call(canvas.querySelectorAll('.drag-over, .drop-before, .drop-after'), function (node) {
            node.classList.remove('drag-over', 'drop-before', 'drop-after');
          });
          var target = payload.kind === 'group' ? block : closestByClass(event.target, 'question-card');
          if (!target || target.parentNode !== block) target = block;
          var rect = target.getBoundingClientRect();
          target.classList.add(event.clientY > rect.top + rect.height / 2 ? 'drop-after' : 'drop-before');
          if (target === block && payload.kind !== 'group') block.classList.add('drag-over');
        });
        block.addEventListener('dragleave', function (event) {
          if (!block.contains(event.relatedTarget)) block.classList.remove('drag-over');
        });
        block.addEventListener('drop', function (event) {
          event.preventDefault();
          event.stopPropagation();
          var payload = parseDragPayload(event) || editor.drag;
          clearDragMarkers();
          if (!payload) return;
          var card = closestByClass(event.target, 'question-card');
          var rect = block.getBoundingClientRect();
          var afterBlock = event.clientY > rect.top + rect.height / 2;
          if (payload.kind === 'type') {
            var meta = editor.sortedTypes && editor.sortedTypes[payload.typeIndex];
            addQuestion(meta || state.questionTypes[0] || FALLBACK_QUESTION_TYPES[0], group);
            return;
          }
          if (payload.kind === 'group') {
            if (number(payload.groupIndex, -1) !== groupIndex) moveDraggedGroup(number(payload.groupIndex, -1), groupIndex, afterBlock);
            return;
          }
          if (payload.kind === 'question') {
            var sourceGroupIndex = number(payload.groupIndex, -1);
            var sourceQuestionIndex = number(payload.questionIndex, -1);
            var targetQuestionIndex = card && card.parentNode === block ? number(card.dataset.questionIndex, -1) : null;
            var cardRect = card && card.parentNode === block ? card.getBoundingClientRect() : null;
            var afterCard = cardRect ? event.clientY > cardRect.top + cardRect.height / 2 : false;
            if (sourceGroupIndex === groupIndex && sourceQuestionIndex === targetQuestionIndex) return;
            moveDraggedQuestion(sourceGroupIndex, sourceQuestionIndex, groupIndex, targetQuestionIndex, afterCard);
          }
        });

        canvas.appendChild(block);
      });
    }

    function addGroup() {
      editor.draft.groups.push({ title: '新分组 ' + (editor.draft.groups.length + 1), description: '', questions: [] });
      markDirty();
      renderCanvas();
    }

    function renderProperties() {
      clear(right);
      var question = findQuestion(editor.selectedCode);
      if (!question) {
        renderSurveyProperties();
        return;
      }
      right.appendChild(el('h3', { class: 'panel-heading', text: '题目属性' }));
      var form = el('div', { class: 'property-form' });

      var code = el('input', { class: 'input', type: 'text', value: question.code });
      code.addEventListener('input', function () {
        question.code = code.value.toUpperCase().replace(/\s+/g, '');
        markDirty();
      });
      form.appendChild(el('div', { class: 'field' }, el('label', { text: '题目代码' }), code, el('span', { class: 'field-hint', text: '提交与错误定位使用该代码' })));

      var questionOwnerId = question.db_id || null;
      var titleField = createRichField({
        label: '题目标题',
        value: question.title,
        ownerType: 'question',
        ownerId: questionOwnerId,
        serial: serial,
        onChange: function (html) {
          question.title = html;
          markDirty();
          renderCanvas();
        }
      });
      form.appendChild(el('div', { class: 'field' }, el('label', { text: '题目标题' }), titleField));

      var descriptionField = createRichField({
        label: '题目描述',
        value: question.description,
        ownerType: 'question',
        ownerId: questionOwnerId,
        serial: serial,
        onChange: function (html) {
          question.description = html;
          markDirty();
        }
      });
      form.appendChild(el('div', { class: 'field' }, el('label', { text: '题目描述' }), descriptionField));

      var requiredInput = el('input', { type: 'checkbox', checked: question.required });
      requiredInput.addEventListener('change', function () { question.required = requiredInput.checked; markDirty(); renderCanvas(); });
      form.appendChild(el('label', { class: 'switch-row' },
        el('span', { text: '必答题' }),
        el('span', { class: 'switch' }, requiredInput, el('i'))
      ));

      form.appendChild(renderSettingsFields(question));
      form.appendChild(renderValidationRules(question));
      if (OPTION_TYPES[question.type]) form.appendChild(renderOptionEditor(question));
      form.appendChild(renderExamQuestionSettings(question));

      right.appendChild(form);
    }

    function renderExamQuestionSettings(question) {
      if (NON_ANSWER_TYPES[question.type]) return null;
      var exam = question.settings.exam && typeof question.settings.exam === 'object' ? question.settings.exam : {};
      question.settings.exam = exam;
      var wrapper = el('div', { class: 'property-form exam-grading' });
      wrapper.appendChild(el('h4', { class: 'panel-heading exam-section-title', text: '考试判分' }));

      var score = el('input', {
        class: 'input',
        type: 'number',
        min: '0',
        value: exam.score === undefined || exam.score === null ? '' : exam.score
      });
      score.addEventListener('input', function () {
        if (score.value === '') delete exam.score;
        else exam.score = number(score.value, 0);
        markDirty();
      });
      wrapper.appendChild(el('div', { class: 'field' }, el('label', { text: '分值' }), score));

      if (EXAM_OBJECTIVE_TYPES[question.type]) {
        var answer = el('input', {
          class: 'input',
          type: 'text',
          value: exam.answer === undefined || exam.answer === null ? '' : exam.answer,
          placeholder: '例如 A / A,B / true'
        });
        answer.addEventListener('input', function () {
          if (answer.value === '') delete exam.answer;
          else exam.answer = answer.value.trim();
          markDirty();
        });
        wrapper.appendChild(el('div', { class: 'field' }, el('label', { text: '正确答案（客观题）' }), answer));
      }

      var points = el('input', {
        class: 'input',
        type: 'text',
        value: Array.isArray(exam.knowledge_points) ? exam.knowledge_points.join(',') : toText(exam.knowledge_points),
        placeholder: '多个知识点用逗号分隔'
      });
      points.addEventListener('input', function () {
        var list = points.value.split(/[,，]/).map(function (item) { return item.trim(); }).filter(function (item) { return item !== ''; });
        if (list.length) exam.knowledge_points = list;
        else delete exam.knowledge_points;
        markDirty();
      });
      wrapper.appendChild(el('div', { class: 'field' }, el('label', { text: '知识点' }), points));

      var manual = el('input', {
        type: 'checkbox',
        checked: exam.manual_grading === undefined ? !EXAM_OBJECTIVE_TYPES[question.type] : !!exam.manual_grading
      });
      manual.addEventListener('change', function () { exam.manual_grading = manual.checked; markDirty(); });
      wrapper.appendChild(el('label', { class: 'switch-row' },
        el('span', { text: '人工阅卷' }),
        el('span', { class: 'switch' }, manual, el('i'))
      ));
      return wrapper;
    }

    function renderSurveyProperties() {
      right.appendChild(el('h3', { class: 'panel-heading', text: '问卷设置' }));
      right.appendChild(el('p', { class: 'panel-note', text: '未选中题目时显示问卷级设置' }));
      var form = el('div', { class: 'property-form' });

      function setSetting(key, value, target) {
        var settings = target || editor.draft.settings;
        if (value === '' || value === null || value === undefined) delete settings[key];
        else settings[key] = value;
        markDirty();
      }

      function appendText(label, key, type, placeholder, target, host) {
        var settings = target || editor.draft.settings;
        var parent = host || form;
        var input = el('input', {
          class: 'input',
          type: type || 'text',
          value: settings[key] === undefined ? '' : settings[key],
          placeholder: placeholder || ''
        });
        input.addEventListener('input', function () { setSetting(key, input.value.trim(), target); });
        parent.appendChild(el('div', { class: 'field' }, el('label', { text: label }), input));
        return input;
      }

      function appendNumber(label, key, target, host) {
        var settings = target || editor.draft.settings;
        var parent = host || form;
        var value = settings[key];
        var input = el('input', {
          class: 'input',
          type: 'number',
          min: '0',
          value: value === undefined || value === null ? '' : value
        });
        input.addEventListener('input', function () {
          setSetting(key, input.value === '' ? '' : number(input.value, 0), target);
        });
        parent.appendChild(el('div', { class: 'field' }, el('label', { text: label }), input));
      }

      function appendSwitch(label, key, defaultValue, target, host) {
        var settings = target || editor.draft.settings;
        var parent = host || form;
        var checked = settings[key] === undefined ? defaultValue : !!settings[key];
        var input = el('input', { type: 'checkbox', checked: checked });
        input.addEventListener('change', function () { setSetting(key, input.checked, target); });
        parent.appendChild(el('label', { class: 'switch-row' },
          el('span', { text: label }),
          el('span', { class: 'switch' }, input, el('i'))
        ));
      }

      function appendDatetime(label, key, target, host) {
        var settings = target || editor.draft.settings;
        var parent = host || form;
        var input = el('input', {
          class: 'input',
          type: 'datetime-local',
          value: toDatetimeLocal(settings[key])
        });
        input.addEventListener('change', function () { setSetting(key, fromDatetimeLocal(input.value), target); });
        parent.appendChild(el('div', { class: 'field' }, el('label', { text: label }), input));
      }

      var descriptionField = createRichField({
        label: '问卷说明',
        value: editor.draft.description,
        ownerType: 'survey',
        ownerId: editor.id,
        serial: serial,
        onChange: function (html) {
          editor.draft.description = html;
          markDirty();
          refreshIntro();
        }
      });
      form.appendChild(el('div', { class: 'field' }, el('label', { text: '问卷说明' }), descriptionField));

      var type = el('select', { class: 'select' });
      SURVEY_TYPES.forEach(function (item) {
        var option = el('option', { value: item.value, text: item.name });
        if (editor.draft.type === item.value) option.selected = true;
        type.appendChild(option);
      });
      type.addEventListener('change', function () {
        editor.draft.type = type.value;
        markDirty();
        renderProperties();
      });
      form.appendChild(el('div', { class: 'field' }, el('label', { text: '场景类型' }), type));

      appendDatetime('开始时间', 'start_at');
      appendDatetime('结束时间', 'end_at');

      var accessType = el('select', { class: 'select' });
      var accessOptions = [
        { value: 'public', name: '公开访问' },
        { value: 'password', name: '密码访问' },
        { value: 'whitelist', name: '白名单访问' },
        { value: 'login', name: '登录后访问' }
      ];
      var currentAccess = toText(editor.draft.settings.access_type) || 'public';
      accessOptions.forEach(function (item) {
        var option = el('option', { value: item.value, text: item.name });
        if (currentAccess === item.value) option.selected = true;
        accessType.appendChild(option);
      });
      accessType.addEventListener('change', function () { setSetting('access_type', accessType.value); });
      form.appendChild(el('div', { class: 'field' }, el('label', { text: '访问方式' }), accessType));
      appendText('访问密码', 'access_password', 'password', '密码访问时必填');

      appendNumber('最大答卷数', 'max_responses');
      appendNumber('每 IP 限制', 'per_ip_limit');
      appendNumber('每设备限制', 'per_device_limit');
      appendNumber('每用户限制', 'per_user_limit');

      appendSwitch('显示答题进度', 'show_progress', true);
      appendSwitch('允许保存草稿', 'allow_save_draft', false);
      appendSwitch('收集 IP', 'collect_ip', false);
      appendSwitch('启用验证码', 'captcha_enabled', false);

      var successField = createRichField({
        label: '成功页文案',
        value: editor.draft.settings.success_text,
        ownerType: 'success_page',
        ownerId: editor.id,
        serial: serial,
        onChange: function (html) { setSetting('success_text', html); }
      });
      form.appendChild(el('div', { class: 'field' }, el('label', { text: '成功页文案' }), successField));
      appendText('提交后跳转地址', 'redirect_url', 'url', 'https://example.com');

      var theme = editor.draft.settings.theme && typeof editor.draft.settings.theme === 'object' ? editor.draft.settings.theme : {};
      var color = el('input', { class: 'input', type: 'color', value: toText(theme.color) || '#2563eb' });
      color.addEventListener('input', function () {
        var nextTheme = editor.draft.settings.theme && typeof editor.draft.settings.theme === 'object' ? editor.draft.settings.theme : {};
        nextTheme.color = color.value;
        setSetting('theme', nextTheme);
      });
      form.appendChild(el('div', { class: 'field' }, el('label', { text: '主题颜色' }), color));

      if (editor.draft.type === 'exam') {
        var exam = editor.draft.settings.exam && typeof editor.draft.settings.exam === 'object' ? editor.draft.settings.exam : {};
        editor.draft.settings.exam = exam;
        form.appendChild(el('h4', { class: 'panel-heading exam-section-title', text: '考试参数' }));
        appendNumber('考试时长（分钟）', 'duration_min', exam);
        appendNumber('及格分', 'pass_score', exam);
        appendNumber('总分', 'total_score', exam);
        appendNumber('抽题数', 'sample_count', exam);
        appendSwitch('随机题序', 'shuffle_questions', false, exam);
        appendSwitch('随机选项', 'shuffle_options', false, exam);
        appendNumber('最大尝试次数', 'max_attempts', exam);

        var release = el('select', { class: 'select' });
        var currentRelease = toText(exam.result_release) || 'immediate';
        [
          { value: 'immediate', name: '交卷后立即释放' },
          { value: 'manual', name: '人工阅卷后释放' },
          { value: 'scheduled', name: '定时释放' }
        ].forEach(function (item) {
          var option = el('option', { value: item.value, text: item.name });
          if (currentRelease === item.value) option.selected = true;
          release.appendChild(option);
        });
        release.addEventListener('change', function () {
          setSetting('result_release', release.value, exam);
          renderReleaseTime();
        });
        form.appendChild(el('div', { class: 'field' }, el('label', { text: '结果释放方式' }), release));

        var releaseHost = el('div');
        form.appendChild(releaseHost);
        function renderReleaseTime() {
          clear(releaseHost);
          if (release.value !== 'scheduled') return;
          appendDatetime('释放时间', 'release_at', exam, releaseHost);
        }
        renderReleaseTime();
      }

      right.appendChild(form);
    }

    function renderSettingsFields(question) {
      var wrapper = el('div', { class: 'property-form' });
      function addNumber(label, key) {
        var input = el('input', { class: 'input', type: 'number', value: question.settings[key] !== undefined ? question.settings[key] : '' });
        input.addEventListener('input', function () {
          if (input.value === '') delete question.settings[key];
          else question.settings[key] = number(input.value, 0);
          markDirty();
        });
        wrapper.appendChild(el('div', { class: 'field' }, el('label', { text: label }), input));
      }
      if (question.type === 'number' || question.type === 'rating' || question.type === 'slider' || question.type === 'calculation') {
        addNumber('最小值', 'min');
        addNumber('最大值', 'max');
        addNumber('步长', 'step');
      }
      if (TEXT_TYPES[question.type]) {
        addNumber('最大字数', 'maxlength');
        if (question.type === 'textarea') addNumber('显示行数', 'rows');
      }
      if (question.type === 'date' || question.type === 'datetime') {
        addNumber('最早日期（留空不限）', 'min_date');
        addNumber('最晚日期（留空不限）', 'max_date');
      }
      return wrapper;
    }

    function renderValidationRules(question) {
      if (!question.settings || typeof question.settings !== 'object') question.settings = {};
      if (!Array.isArray(question.settings.validation_rules)) question.settings.validation_rules = [];
      var rules = question.settings.validation_rules;
      var wrapper = el('div', { class: 'property-form' });
      wrapper.appendChild(el('h4', { class: 'panel-heading', text: '校验规则' }));
      var list = el('div', { class: 'option-editor' });

      function renderList() {
        clear(list);
        if (!rules.length) list.appendChild(el('p', { class: 'field-hint', text: '暂无规则，题型的必答与格式校验仍由服务端执行。' }));
        rules.forEach(function (rule, index) {
          var meta = VALIDATION_RULE_TYPES.filter(function (item) { return item.value === rule.type; })[0] || VALIDATION_RULE_TYPES[0];
          var typeSelect = el('select', { class: 'select' });
          VALIDATION_RULE_TYPES.forEach(function (item) {
            var option = el('option', { value: item.value, text: item.name });
            if (item.value === rule.type) option.selected = true;
            typeSelect.appendChild(option);
          });
          typeSelect.addEventListener('change', function () {
            var next = VALIDATION_RULE_TYPES.filter(function (item) { return item.value === typeSelect.value; })[0];
            rule.type = typeSelect.value;
            rule.value = next && next.needsValue ? (rule.value === undefined || rule.value === null ? '' : rule.value) : null;
            markDirty();
            renderList();
          });

          var valueInput = el('input', {
            class: 'input',
            type: 'text',
            value: rule.value === null || rule.value === undefined ? '' : String(rule.value),
            placeholder: meta.needsValue ? '规则值' : '无需填写'
          });
          valueInput.disabled = !meta.needsValue;
          valueInput.addEventListener('input', function () {
            rule.value = valueInput.value.trim();
            markDirty();
          });

          var messageInput = el('input', {
            class: 'input',
            type: 'text',
            value: rule.message || '',
            placeholder: '错误提示（留空使用默认）'
          });
          messageInput.addEventListener('input', function () {
            rule.message = messageInput.value;
            markDirty();
          });

          var remove = el('button', { class: 'icon-button', type: 'button', text: '×', title: '删除规则' });
          remove.addEventListener('click', function () {
            rules.splice(index, 1);
            markDirty();
            renderList();
          });
          list.appendChild(el('div', { class: 'option-row' }, typeSelect, valueInput, messageInput, remove));
        });
      }

      renderList();
      wrapper.appendChild(list);
      var add = el('button', { class: 'button button--small', type: 'button', text: '+ 添加规则' });
      add.addEventListener('click', function () {
        rules.push({ type: 'max_length', value: '200', message: '' });
        markDirty();
        renderList();
      });
      wrapper.appendChild(add);
      var sample = el('button', { class: 'button button--small', type: 'button', text: '试跑样例' });
      sample.addEventListener('click', function () { openValidationSample(question); });
      wrapper.appendChild(sample);
      return wrapper;
    }

    function openValidationSample(question) {
      function flattenMessages(value, output) {
        output = output || [];
        if (value === null || value === undefined) return output;
        if (Array.isArray(value)) {
          value.forEach(function (item) { flattenMessages(item, output); });
          return output;
        }
        if (typeof value === 'object') {
          Object.keys(value).forEach(function (key) { flattenMessages(value[key], output); });
          return output;
        }
        output.push(String(value));
        return output;
      }

      function sampleAnswer(raw) {
        var code = toText(question.code).toUpperCase().replace(/\s+/g, '');
        var json = {};
        if (SINGLE_TYPES[question.type]) json.option_code = toText(raw).toUpperCase();
        else if (MULTI_TYPES[question.type]) json.option_codes = toText(raw).split(/[,，]/).map(function (item) { return item.trim().toUpperCase(); }).filter(Boolean);
        else if (NUMBER_TYPES[question.type]) json.value = number(raw, 0);
        else if (question.type === 'true_false') json.value = raw === 'true' || raw === '1';
        else if (question.type === 'date' || question.type === 'datetime') json[question.type] = raw;
        else json.text = raw;
        return [{ question_code: code, answer_json: json, answer_text: raw }];
      }

      var input = el('textarea', { class: 'textarea', rows: '4', placeholder: '输入样例值，空值可用于测试必答规则' });
      var result = el('p', { class: 'field-hint', text: '结果将在这里显示。试跑使用当前编辑器中的规则，无需先保存草稿。' });
      openModal({
        title: '校验规则试跑 · ' + question.code,
        body: el('div', {}, el('div', { class: 'field' }, el('label', { text: '样例值' }), input), result),
        actions: [
          { label: '关闭', onClick: function (close) { close(); } },
          {
            label: '试跑',
            className: 'button button--primary',
            closeOnClick: false,
            onClick: function (close, button) {
              button.disabled = true;
              result.textContent = '正在校验…';
              return api('/api/v1/surveys/' + editor.id + '/answers/validate', {
                method: 'POST',
                body: { draft: editor.draft, answers: sampleAnswer(input.value) }
              }).then(function (data) {
                var errors = data && data.errors ? data.errors : {};
                var code = toText(question.code).toUpperCase().replace(/\s+/g, '');
                var messages = flattenMessages(errors[code] || errors[question.code] || errors.answers || [], []);
                result.textContent = messages.length
                  ? '不通过：' + messages.join('；')
                  : '通过：样例满足当前规则';
                toast(messages.length ? '样例未通过校验' : '样例通过校验', messages.length ? 'error' : 'success');
              }).catch(function (error) {
                result.textContent = '试跑失败：' + errorMessage(error);
              }).then(function () { button.disabled = false; });
            }
          }
        ]
      });
    }

    function renderOptionEditor(question) {
      var wrapper = el('div', { class: 'property-form' });
      wrapper.appendChild(el('h4', { class: 'panel-heading', text: '选项' }));
      var list = el('div', { class: 'option-editor' });
      question.options.forEach(function (option, index) {
        var codeInput = el('input', { class: 'input', type: 'text', value: option.code });
        codeInput.addEventListener('input', function () { option.code = codeInput.value.toUpperCase().replace(/\s+/g, ''); markDirty(); renderCanvas(); });
        var labelInput = el('input', { class: 'input', type: 'text', value: option.label, placeholder: '选项文字' });
        labelInput.addEventListener('input', function () { option.label = labelInput.value; markDirty(); renderCanvas(); });
        var scoreInput = el('input', { class: 'input', type: 'number', value: option.score === null ? '' : option.score, placeholder: '分值' });
        scoreInput.addEventListener('input', function () { option.score = scoreInput.value === '' ? null : number(scoreInput.value, 0); markDirty(); });
        var remove = el('button', { class: 'icon-button', type: 'button', text: '×', title: '删除选项' });
        remove.addEventListener('click', function () {
          question.options.splice(index, 1);
          markDirty();
          renderProperties();
          renderCanvas();
        });
        list.appendChild(el('div', { class: 'option-row' }, codeInput, labelInput, scoreInput, remove));
      });
      wrapper.appendChild(list);
      var add = el('button', { class: 'button button--small', type: 'button', text: '+ 添加选项' });
      add.addEventListener('click', function () {
        question.options.push({ code: nextOptionCode(question), label: '新选项', score: null });
        markDirty();
        renderProperties();
        renderCanvas();
      });
      wrapper.appendChild(add);
      return wrapper;
    }

    function openPreview() {
      var body = el('div');
      var introDescription = el('div', { class: 'survey-intro-desc' });
      renderRichInto(introDescription, editor.draft.description, '问卷说明');
      body.appendChild(el('div', { class: 'survey-intro' },
        el('h2', { text: editor.draft.title }),
        introDescription
      ));
      editor.draft.groups.forEach(function (group) {
        body.appendChild(el('h4', { class: 'panel-heading', text: group.title }));
        group.questions.forEach(function (question) {
          var titleNode = el('h4');
          renderRichInto(titleNode, question.title, '未命名题目');
          if (question.required && !NON_ANSWER_TYPES[question.type]) titleNode.appendChild(el('span', { class: 'required-mark', text: ' *' }));
          var descriptionNode = el('p');
          renderRichInto(descriptionNode, question.description, typeName(question.type));
          var block = el('div', { class: 'preview-question' }, titleNode, descriptionNode);
          if (OPTION_TYPES[question.type]) {
            question.options.forEach(function (option) {
              block.appendChild(el('div', { class: 'preview-option', text: option.code + '. ' + option.label }));
            });
          }
          body.appendChild(block);
        });
      });
      openModal({ title: '问卷预览', body: body, wide: true, confirmText: '关闭', onConfirm: function () {} });
    }

    function openSaveAsTemplate(routeSerial) {
      var name = el('input', { class: 'input', type: 'text', value: (editor.draft.title || '未命名问卷') + ' 模板' });
      var category = el('select', { class: 'select' });
      [{ value: '', name: '默认分类' }, { value: 'satisfaction', name: '满意度' }, { value: 'nps', name: 'NPS' }, { value: 'employee', name: '员工调研' }, { value: 'market', name: '市场研究' }, { value: 'custom', name: '自定义' }].forEach(function (item) {
        category.appendChild(el('option', { value: item.value, text: item.name }));
      });
      openModal({
        title: '存为模板',
        body: el('div', { class: 'modal-form' },
          el('div', { class: 'field' }, el('label', { text: '模板名称' }), name),
          el('div', { class: 'field' }, el('label', { text: '模板分类' }), category)
        ),
        confirmText: '保存模板',
        onConfirm: function () {
          var templateName = name.value.trim();
          if (!templateName) { toast('请填写模板名称', 'warning'); return false; }
          return api('/api/v1/surveys/' + editor.id + '/save-as-template', {
            method: 'POST',
            body: { name: templateName, category: category.value }
          }).then(function () {
            if (routeSerial !== state.routeSerial) return false;
            toast('已存为模板', 'success');
          });
        }
      });
    }

    function logicQuestionList() {
      var list = [];
      editor.draft.groups.forEach(function (group) {
        group.questions.forEach(function (question) { list.push(question); });
      });
      return list;
    }

    function logicGroupItems(node) {
      if (!node || typeof node !== 'object') return [];
      if (Array.isArray(node.conditions)) return node.conditions;
      if (Array.isArray(node.items)) return node.items;
      return [];
    }

    function isLogicGroup(node) {
      return !!node && typeof node === 'object' && !node.question_code
        && (Array.isArray(node.conditions) || Array.isArray(node.items));
    }

    function normalizeLogicCondition(condition) {
      var item = condition && typeof condition === 'object' ? condition : {};
      var value = item.value;
      if (Array.isArray(value)) value = value.join(',');
      return {
        question_code: toText(item.question_code || item.code).toUpperCase(),
        operator: toText(item.operator || 'eq'),
        value: value === undefined || value === null ? '' : toText(value)
      };
    }

    function normalizeLogicGroup(group) {
      var source = isLogicGroup(group) ? group : { operator: 'AND', conditions: [] };
      var operator = toText(source.operator).toUpperCase();
      return {
        operator: operator === 'OR' || operator === 'ANY' ? 'OR' : 'AND',
        conditions: logicGroupItems(source).map(function (item) {
          return isLogicGroup(item) ? normalizeLogicGroup(item) : normalizeLogicCondition(item);
        })
      };
    }

    function normalizeLogicRule(rule) {
      var source = rule && typeof rule === 'object' ? rule : {};
      var rawConditions = source.conditions;
      var groups = [];
      if (Array.isArray(rawConditions)) {
        groups = [normalizeLogicGroup({ operator: 'AND', conditions: rawConditions })];
      } else if (rawConditions && Array.isArray(rawConditions.items)) {
        var items = rawConditions.items;
        var hasGroupItems = items.some(isLogicGroup);
        if (hasGroupItems) {
          groups = items.map(function (item) {
            return isLogicGroup(item)
              ? normalizeLogicGroup(item)
              : normalizeLogicGroup({ operator: rawConditions.operator || 'AND', conditions: [item] });
          });
        } else {
          groups = [normalizeLogicGroup(rawConditions)];
        }
      } else if (Array.isArray(source.groups)) {
        groups = source.groups.map(normalizeLogicGroup);
      }
      if (!groups.length) groups = [{ operator: 'AND', conditions: [] }];

      var topOperator = toText(rawConditions && rawConditions.operator).toUpperCase();
      var actions = Array.isArray(source.actions) ? source.actions.map(function (action) {
        var item = action && typeof action === 'object' ? action : {};
        return {
          type: toText(item.type || 'hide_question'),
          target_question_code: toText(item.target_question_code || item.target).toUpperCase(),
          target_option_code: toText(item.target_option_code || item.option_code).toUpperCase()
        };
      }) : [];
      return {
        db_id: source.db_id,
        name: toText(source.name),
        source_question_code: toText(source.source_question_code).toUpperCase(),
        enabled: source.enabled !== false,
        match: source.match === 'any' || topOperator === 'OR' ? 'any' : 'all',
        priority: number(source.priority, 100),
        groups: groups,
        actions: actions
      };
    }

    function logicGroupToBackend(group) {
      var source = isLogicGroup(group) ? group : { operator: 'AND', conditions: [] };
      return {
        operator: source.operator === 'OR' ? 'OR' : 'AND',
        items: logicGroupItems(source).map(function (item) {
          return isLogicGroup(item) ? logicGroupToBackend(item) : normalizeLogicCondition(item);
        })
      };
    }

    function logicRuleToBackend(rule) {
      var groups = (rule.groups || []).map(logicGroupToBackend);
      var conditions = groups.length === 1
        ? groups[0]
        : { operator: rule.match === 'any' ? 'OR' : 'AND', items: groups };
      return {
        db_id: rule.db_id,
        name: rule.name,
        source_question_code: rule.source_question_code,
        enabled: rule.enabled !== false,
        match: rule.match === 'any' ? 'any' : 'all',
        priority: number(rule.priority, 100),
        conditions: conditions,
        actions: (rule.actions || []).map(function (action) {
          return {
            type: action.type,
            source_question_code: rule.source_question_code,
            target_question_code: action.target_question_code,
            target_option_code: action.target_option_code
          };
        })
      };
    }

    function collectLogicCodes(group, output) {
      logicGroupItems(group).forEach(function (item) {
        if (isLogicGroup(item)) collectLogicCodes(item, output);
        else if (item.question_code && output.indexOf(item.question_code) === -1) output.push(item.question_code);
      });
      return output;
    }

    function logicGroupText(group) {
      var operator = group.operator === 'OR' ? ' 或 ' : ' 且 ';
      var text = logicGroupItems(group).map(function (item) {
        if (isLogicGroup(item)) return '(' + logicGroupText(item) + ')';
        return item.question_code + ' ' + item.operator + ' ' + item.value;
      }).filter(Boolean).join(operator);
      return text || '无条件';
    }

    function openLogicModal(routeSerial) {
      var rules = clone(editor.draft.logic || []).map(normalizeLogicRule);
      var body = el('div', { class: 'logic-modal' });
      var messages = el('div', { class: 'logic-messages' });
      var list = el('div', { class: 'logic-rules' });
      var addRule = el('button', { class: 'button button--small', type: 'button', text: '+ 新增规则' });
      var flow = el('div', { class: 'logic-flow' });
      var operators = ['eq', 'neq', 'in', 'not_in', 'contains', 'not_contains', 'empty', 'not_empty', 'gt', 'gte', 'lt', 'lte', 'selected', 'not_selected'];
      var actionTypes = [
        { value: 'jump', name: '跳转至题目' },
        { value: 'hide_question', name: '隐藏题目' },
        { value: 'show_question', name: '显示题目' },
        { value: 'hide_option', name: '隐藏选项' },
        { value: 'show_option', name: '显示选项' }
      ];

      function questionSelect(value, onChange) {
        var select = el('select', { class: 'select' });
        select.appendChild(el('option', { value: '', text: '选择题码' }));
        logicQuestionList().forEach(function (question) {
          var option = el('option', { value: question.code, text: question.code + ' · ' + typeName(question.type) });
          if (question.code === value) option.selected = true;
          select.appendChild(option);
        });
        select.addEventListener('change', function () { onChange(select.value.toUpperCase()); });
        return select;
      }

      function optionSelect(questionCode, value, onChange) {
        var select = el('select', { class: 'select' });
        select.appendChild(el('option', { value: '', text: '选择选项' }));
        var question = logicQuestionList().filter(function (item) { return item.code === questionCode; })[0];
        var options = question && Array.isArray(question.options) ? question.options : [];
        options.forEach(function (option) {
          var item = el('option', { value: option.code, text: option.code + ' · ' + (option.label || '未命名选项') });
          if (option.code === value) item.selected = true;
          select.appendChild(item);
        });
        select.addEventListener('change', function () { onChange(select.value.toUpperCase()); });
        return select;
      }

      function renderConditionGroupEditor(group, onChange) {
        var box = el('div', { class: 'logic-group' });
        var operator = el('select', { class: 'select' });
        [{ value: 'AND', name: '且（AND）' }, { value: 'OR', name: '或（OR）' }].forEach(function (item) {
          var option = el('option', { value: item.value, text: item.name });
          if (group.operator === item.value) option.selected = true;
          operator.appendChild(option);
        });
        operator.addEventListener('change', function () { group.operator = operator.value; onChange(); });
        box.appendChild(el('div', { class: 'logic-group-head' }, el('span', { text: '条件组' }), operator));

        group.conditions.forEach(function (item, itemIndex) {
          if (isLogicGroup(item)) {
            box.appendChild(renderConditionGroupEditor(item, onChange));
            var removeNested = el('button', { class: 'icon-button', type: 'button', text: '× 删除子组', title: '删除子条件组' });
            removeNested.addEventListener('click', function () { group.conditions.splice(itemIndex, 1); onChange(); });
            box.appendChild(removeNested);
            return;
          }
          var op = el('select', { class: 'select' });
          operators.forEach(function (value) {
            var option = el('option', { value: value, text: value });
            if (item.operator === value) option.selected = true;
            op.appendChild(option);
          });
          op.addEventListener('change', function () { item.operator = op.value; renderFlow(); });
          var valueInput = el('input', { class: 'input', type: 'text', value: item.value, placeholder: '比较值' });
          valueInput.addEventListener('input', function () { item.value = valueInput.value; renderFlow(); });
          var remove = el('button', { class: 'icon-button', type: 'button', text: '×', title: '删除条件' });
          remove.addEventListener('click', function () { group.conditions.splice(itemIndex, 1); onChange(); });
          box.appendChild(el('div', { class: 'logic-row' },
            questionSelect(item.question_code, function (value) { item.question_code = value; onChange(); }),
            op,
            valueInput,
            remove
          ));
        });

        var addCondition = el('button', { class: 'button button--small', type: 'button', text: '+ 条件' });
        addCondition.addEventListener('click', function () {
          group.conditions.push({ question_code: '', operator: 'eq', value: '' });
          onChange();
        });
        var addGroup = el('button', { class: 'button button--small', type: 'button', text: '+ 子条件组' });
        addGroup.addEventListener('click', function () {
          group.conditions.push({ operator: 'AND', conditions: [{ question_code: '', operator: 'eq', value: '' }] });
          onChange();
        });
        box.appendChild(el('div', { class: 'logic-toolbar' }, addCondition, addGroup));
        return box;
      }

      function renderFlow() {
        clear(flow);
        flow.appendChild(el('h4', { class: 'panel-heading', text: '流程预览（静态）' }));
        if (!rules.length) {
          flow.appendChild(el('p', { class: 'field-hint', text: '暂未配置显示逻辑。' }));
          return;
        }
        rules.slice().sort(function (left, right) { return number(left.priority, 100) - number(right.priority, 100); }).forEach(function (rule, index) {
          var conditions = rule.groups.map(logicGroupText).join(rule.match === 'any' ? ' 或 ' : ' 且 ');
          var actions = rule.actions.length
            ? rule.actions.map(function (action) {
              var target = action.target_question_code + (action.target_option_code ? ':' + action.target_option_code : '');
              return action.type + ' → ' + target;
            }).join('；')
            : '无动作';
          flow.appendChild(el('div', { class: 'logic-flow-row', text: (index + 1) + '. [' + (rule.enabled ? '启用' : '停用') + ' / 优先级 ' + rule.priority + '] 如果 ' + conditions + '，则 ' + actions }));
        });
      }

      function renderRules() {
        clear(list);
        rules.forEach(function (rule, ruleIndex) {
          var card = el('div', { class: 'logic-rule' });
          var enabled = el('input', { type: 'checkbox', checked: rule.enabled });
          enabled.addEventListener('change', function () { rule.enabled = enabled.checked; renderFlow(); });
          var match = el('select', { class: 'select' });
          [{ value: 'all', name: '满足全部条件' }, { value: 'any', name: '满足任一条件' }].forEach(function (item) {
            var option = el('option', { value: item.value, text: item.name });
            if (rule.match === item.value) option.selected = true;
            match.appendChild(option);
          });
          match.addEventListener('change', function () { rule.match = match.value; renderFlow(); });
          var priority = el('input', { class: 'input', type: 'number', value: rule.priority });
          priority.addEventListener('input', function () { rule.priority = number(priority.value, 100); renderFlow(); });
          var removeRule = el('button', { class: 'icon-button', type: 'button', text: '×', title: '删除规则' });
          removeRule.addEventListener('click', function () { rules.splice(ruleIndex, 1); renderRules(); });
          card.appendChild(el('div', { class: 'logic-rule-head' },
            el('label', { class: 'logic-inline' }, '启用', enabled),
            el('label', { class: 'logic-inline' }, '匹配', match),
            el('label', { class: 'logic-inline' }, '优先级', priority),
            removeRule
          ));

          var conditionBox = el('div', { class: 'logic-section' }, el('h5', { text: '条件' }));
          rule.groups.forEach(function (group) { conditionBox.appendChild(renderConditionGroupEditor(group, renderRules)); });
          var addGroup = el('button', { class: 'button button--small', type: 'button', text: '+ 添加条件组' });
          addGroup.addEventListener('click', function () {
            rule.groups.push({ operator: 'AND', conditions: [{ question_code: '', operator: 'eq', value: '' }] });
            renderRules();
          });
          conditionBox.appendChild(addGroup);
          card.appendChild(conditionBox);

          var actionBox = el('div', { class: 'logic-section' }, el('h5', { text: '动作' }));
          var addAction = el('button', { class: 'button button--small', type: 'button', text: '+ 添加动作' });
          addAction.addEventListener('click', function () {
            rule.actions.push({ type: 'hide_question', target_question_code: '', target_option_code: '' });
            renderRules();
          });
          actionBox.appendChild(addAction);
          rule.actions.forEach(function (action, actionIndex) {
            var type = el('select', { class: 'select' });
            actionTypes.forEach(function (item) {
              var option = el('option', { value: item.value, text: item.name });
              if (action.type === item.value) option.selected = true;
              type.appendChild(option);
            });
            type.addEventListener('change', function () { action.type = type.value; renderFlow(); });
            var targetQuestion = questionSelect(action.target_question_code, function (value) {
              action.target_question_code = value;
              action.target_option_code = '';
              renderRules();
            });
            var targetOption = optionSelect(action.target_question_code, action.target_option_code, function (value) { action.target_option_code = value; renderFlow(); });
            var removeAction = el('button', { class: 'icon-button', type: 'button', text: '×', title: '删除动作' });
            removeAction.addEventListener('click', function () { rule.actions.splice(actionIndex, 1); renderRules(); });
            actionBox.appendChild(el('div', { class: 'logic-row' }, type, targetQuestion, targetOption, removeAction));
          });
          card.appendChild(actionBox);
          list.appendChild(card);
        });
        if (!rules.length) list.appendChild(el('div', { class: 'empty', text: '暂无逻辑规则，点击“新增规则”开始配置。' }));
        renderFlow();
        renderSampleFields();
      }

      addRule.addEventListener('click', function () {
        rules.push(normalizeLogicRule({ priority: rules.length * 10 + 10, conditions: [{}], actions: [{}] }));
        renderRules();
      });

      var sampleBox = el('div', { class: 'logic-sample' });
      var previewOutput = el('div', { class: 'logic-preview' });
      var normalizeButton = el('button', { class: 'button button--small', type: 'button', text: '校验并规范化' });
      normalizeButton.addEventListener('click', function () {
        editor.draft.logic = rules.map(logicRuleToBackend);
        clear(previewOutput);
        return validateLogic({ target: messages, applyNormalized: true }).then(function (result) {
          if (!result.valid) return;
          rules = (editor.draft.logic || []).map(normalizeLogicRule);
          renderRules();
          markDirty();
          toast('已按服务端规则规范化', 'success');
        });
      });
      var previewButton = el('button', { class: 'button button--small button--primary', type: 'button', text: '运行样例预览' });
      previewButton.addEventListener('click', function () {
        var answers = [];
        Array.prototype.forEach.call(sampleBox.querySelectorAll('[data-logic-code]'), function (field) {
          var value = toText(field.value).trim();
          if (!value) return;
          var question = logicQuestionList().filter(function (item) { return item.code === field.getAttribute('data-logic-code'); })[0];
          if (question && Array.isArray(question.options) && question.options.length) {
            answers.push({ question_code: question.code, answer_json: { option_code: value.toUpperCase() } });
          } else {
            answers.push({ question_code: field.getAttribute('data-logic-code'), answer_json: { text: value, value: value } });
          }
        });
        var draft = clone(editor.draft);
        draft.logic = rules.map(logicRuleToBackend);
        clear(previewOutput);
        previewOutput.appendChild(el('p', { class: 'field-hint', text: '正在计算样例路径…' }));
        return api('/api/v1/surveys/' + editor.id + '/logic/preview', {
          method: 'POST',
          body: { draft: draft, answers: answers }
        }).then(function (payload) {
          var result = payload || {};
          var logic = result.logic || {};
          var evaluation = result.evaluation || {};
          renderLogicMessages(messages, logic.errors || [], logic.warnings || []);
          clear(previewOutput);
          previewOutput.appendChild(el('h4', { class: 'panel-heading', text: '样例命中预览' }));
          var matchedRules = evaluation.matched_rules || [];
          var matched = matchedRules.map(function (rule) { return rule.label; });
          previewOutput.appendChild(el('div', { class: 'logic-preview-row', text: '命中规则：' + (matched.length ? matched.join('、') : '无') }));
          var traces = matchedRules.map(function (rule) {
            var actions = (rule.actions || []).map(function (action) {
              var targets = (action.target_question_codes || []).slice();
              (action.target_option_codes || []).forEach(function (item) { targets.push(item); });
              return action.type + (targets.length ? '→' + targets.join(',') : '');
            });
            return rule.label + (actions.length ? '（' + actions.join('；') + '）' : '');
          });
          previewOutput.appendChild(el('div', { class: 'logic-preview-row', text: '命中路径：' + (traces.length ? traces.join('；') : '无') }));
          previewOutput.appendChild(el('div', { class: 'logic-preview-row', text: '可见题：' + (evaluation.visible_question_codes || []).join('、') }));
          previewOutput.appendChild(el('div', { class: 'logic-preview-row', text: '隐藏题：' + (evaluation.hidden_question_codes || []).join('、') }));
          previewOutput.appendChild(el('div', { class: 'logic-preview-row', text: '隐藏选项：' + (evaluation.hidden_option_codes || []).join('、') }));
          previewOutput.appendChild(el('div', { class: 'logic-preview-row', text: '潜在不可达：' + (((logic.path_analysis || {}).unreachable_question_codes || []).join('、') || '无') }));
          previewOutput.appendChild(el('div', { class: 'logic-preview-row', text: '结果：' + (evaluation.disqualified ? '不合格结束' : '继续作答') }));
        }).catch(function (error) {
          clear(previewOutput);
          previewOutput.appendChild(el('div', { class: 'form-error', text: errorMessage(error) }));
        });
      });

      function renderSampleFields() {
        clear(sampleBox);
        var codes = [];
        rules.forEach(function (rule) {
          rule.groups.forEach(function (group) { collectLogicCodes(group, codes); });
        });
        sampleBox.appendChild(el('h4', { class: 'panel-heading', text: '样例答案（用于预览命中路径）' }));
        if (!codes.length) {
          sampleBox.appendChild(el('p', { class: 'field-hint', text: '配置条件后可在此时填入样例答案。' }));
          return;
        }
        codes.forEach(function (code) {
          var question = logicQuestionList().filter(function (item) { return item.code === code; })[0];
          var field;
          var options = question && Array.isArray(question.options) ? question.options : [];
          if (options.length) {
            field = el('select', { class: 'select', 'data-logic-code': code });
            field.appendChild(el('option', { value: '', text: '未作答' }));
            options.forEach(function (option) { field.appendChild(el('option', { value: option.code, text: option.code + ' · ' + (option.label || '') })); });
          } else {
            field = el('input', { class: 'input', type: 'text', 'data-logic-code': code, placeholder: '样例值' });
          }
          sampleBox.appendChild(el('label', { class: 'logic-inline' }, code + '：', field));
        });
      }

      body.appendChild(el('div', { class: 'logic-toolbar' }, addRule, normalizeButton, previewButton));
      body.appendChild(list);
      body.appendChild(messages);
      body.appendChild(flow);
      body.appendChild(sampleBox);
      body.appendChild(previewOutput);
      renderSampleFields();
      renderRules();

      openModal({
        title: '显示逻辑',
        wide: true,
        body: body,
        actions: [
          { label: '取消', onClick: function (close) { close(); } },
          {
            label: '保存逻辑',
            className: 'button button--primary',
            onClick: function () {
              if (routeSerial !== state.routeSerial) return false;
              editor.draft.logic = rules.map(logicRuleToBackend);
              return validateLogic({ target: messages, applyNormalized: true }).then(function (result) {
                if (!result.valid || routeSerial !== state.routeSerial) return false;
                markDirty();
                renderAll();
                toast('逻辑已保存', 'success');
              });
            }
          }
        ]
      });
    }

    function buildQuestion(type, title, options) {
      var question = {
        code: nextQuestionCode(),
        type: type,
        title: toText(title) || (NON_ANSWER_TYPES[type] ? typeName(type) : '请填写题目内容'),
        description: '',
        required: !NON_ANSWER_TYPES[type],
        settings: {},
        options: []
      };
      var labels = Array.isArray(options) ? options : [];
      if (OPTION_TYPES[type] && !labels.length) labels = ['选项一', '选项二', '选项三'];
      labels.forEach(function (label) {
        question.options.push({ code: nextOptionCode(question), label: toText(label), score: null });
      });
      if (type === 'rating') question.settings = { min: 1, max: 5, step: 1 };
      if (type === 'number') question.settings = { min: 0, max: 100 };
      if (type === 'text') question.settings = { maxlength: 200 };
      if (type === 'textarea') question.settings = { maxlength: 1000, rows: 4 };
      return question;
    }

    function addQuestion(typeMeta, targetGroup) {
      var type = toText((typeMeta && (typeMeta.type || typeMeta.code)) || 'text');
      var name = toText((typeMeta && (typeMeta.name || typeMeta.title)) || type) || '题目';
      var group = targetGroup || editor.draft.groups[0];
      if (!group) return;
      var question = buildQuestion(type, NON_ANSWER_TYPES[type] ? name : '请填写题目内容');
      group.questions.push(question);
      editor.selectedCode = question.code;
      markDirty();
      renderCanvas();
      renderProperties();
    }

    function openBulkImport(targetGroup) {
      var parsed = null;
      var textarea = el('textarea', {
        class: 'textarea bulk-textarea',
        placeholder: '每行一题：题干|选项A|选项B\n也可以使用 Q:题干|选项A|选项B'
      });
      var previewNode = el('div', { class: 'bulk-preview' }, el('p', { class: 'field-hint', text: '尚未解析，请先点击“解析预览”。' }));
      var errorNode = el('div', { class: 'form-error' });
      textarea.addEventListener('input', function () {
        parsed = null;
        clear(previewNode);
        previewNode.appendChild(el('p', { class: 'field-hint', text: '内容已修改，请重新解析预览。' }));
      });

      function parseRows() {
        var rows = [];
        toText(textarea.value).split(/\r?\n/).forEach(function (line, index) {
          var text = toText(line).trim();
          if (!text) return;
          text = text.replace(/^Q\s*[:：]\s*/i, '');
          var parts = text.split('|').map(function (part) { return toText(part).trim(); });
          var title = parts.shift();
          if (!title) {
            rows.push({ invalid: true, line: index + 1 });
            return;
          }
          var options = parts.filter(function (option) { return option !== ''; });
          rows.push({ title: title, options: options, type: options.length ? 'single_choice' : 'text', line: index + 1 });
        });
        return rows;
      }

      openModal({
        title: '批量录入题目',
        wide: true,
        body: el('div', { class: 'modal-form' },
          el('p', { class: 'field-hint', text: '每行一道题，使用竖线分隔题干与选项；无选项时按填空题创建。' }),
          el('div', { class: 'field' }, el('label', { text: '批量内容' }), textarea),
          previewNode,
          errorNode
        ),
        actions: [
          { label: '取消', onClick: function (close) { close(); } },
          {
            label: '解析预览',
            className: 'button',
            closeOnClick: false,
            onClick: function () {
              clear(errorNode);
              clear(previewNode);
              parsed = parseRows();
              var invalid = parsed.filter(function (row) { return row.invalid; });
              if (invalid.length) {
                errorNode.appendChild(el('div', { class: 'form-error', text: '第 ' + invalid[0].line + ' 行缺少题干' }));
                parsed = null;
              }
              if (!parsed) {
                previewNode.appendChild(el('p', { class: 'field-hint', text: '解析失败，请检查输入。' }));
                return false;
              }
              if (!parsed.length) {
                previewNode.appendChild(el('p', { class: 'field-hint', text: '没有可导入的题目。' }));
                return false;
              }
              parsed.forEach(function (row) {
                previewNode.appendChild(el('div', { class: 'bulk-preview-row' },
                  el('strong', { text: row.line + '. ' + row.title }),
                  el('span', { class: 'muted', text: row.options.length ? row.options.join(' / ') : '填空题' })
                ));
              });
              return false;
            }
          },
          {
            label: '确认写入',
            className: 'button button--primary',
            onClick: function () {
              if (!parsed || !parsed.length) {
                toast('请先解析预览批量内容', 'warning');
                return false;
              }
              var group = targetGroup || editor.draft.groups[0];
              if (!group) return false;
              parsed.forEach(function (row) {
                group.questions.push(buildQuestion(row.type, row.title, row.options));
              });
              editor.selectedCode = group.questions[group.questions.length - 1].code;
              markDirty();
              renderAll();
              toast('已新增 ' + parsed.length + ' 道题', 'success');
            }
          }
        ]
      });
    }

    function nextQuestionCode() {
      var used = {};
      editor.draft.groups.forEach(function (group) {
        group.questions.forEach(function (question) { used[question.code.toUpperCase()] = true; });
      });
      var index = 1;
      while (used['Q' + index]) index += 1;
      return 'Q' + index;
    }

    function nextOptionCode(question) {
      var used = {};
      question.options.forEach(function (option) { used[option.code.toUpperCase()] = true; });
      var letters = 'ABCDEFGHIJKLMNOPQRSTUVWXYZ';
      for (var i = 0; i < letters.length; i += 1) {
        if (!used[letters[i]]) return letters[i];
      }
      var index = 1;
      while (used['A' + index]) index += 1;
      return 'A' + index;
    }

    function findQuestion(code) {
      if (!code) return null;
      var found = null;
      editor.draft.groups.forEach(function (group) {
        group.questions.forEach(function (question) {
          if (question.code === code) found = question;
        });
      });
      return found;
    }

    function moveItem(array, index, delta) {
      var target = index + delta;
      if (target < 0 || target >= array.length) return;
      var item = array.splice(index, 1)[0];
      array.splice(target, 0, item);
    }
  }

  function typeName(type) {
    var found = state.questionTypes.filter(function (item) { return item.type === type; })[0];
    return found ? found.name : type;
  }

  /* ---------- 统计 ---------- */

  function renderStats(content, id, serial) {
    content.appendChild(loadingNode());
    Promise.all([
      api('/api/v1/surveys/' + id + '/stats'),
      api('/api/v1/surveys/' + id),
      api('/api/v1/surveys/' + id + '/responses?page=1&per_page=20').catch(function () { return { items: [], total: 0, page: 1, per_page: 20 }; })
    ]).then(function (results) {
      if (serial !== state.routeSerial) return;
      clear(content);
      var stats = results[0] || {};
      var survey = results[1] || {};
      var responses = results[2] || {};
      state.responsePages[id] = number(responses.page, 1);
      content.appendChild(el('div', { class: 'card' },
        el('div', { class: 'card-head' },
          el('div', {}, el('h2', { class: 'card-title', text: toText(survey.title) || '问卷统计' }), el('p', { class: 'card-subtitle', text: '统计口径以服务端聚合结果为准' })),
          el('button', { class: 'button button--small', type: 'button', text: '返回列表', onclick: function () { navigate('#/surveys'); } })
        )
      ));
      var overview = stats.overview || stats.counts || {};
      var cards = el('div', { class: 'stat-grid' });
      [
        { label: '总答卷', value: overview.total !== undefined ? overview.total : (stats.total || responses.total) },
        { label: '有效答卷', value: overview.valid !== undefined ? overview.valid : stats.valid },
        { label: '完成率', value: overview.completion_rate !== undefined ? overview.completion_rate : stats.completion_rate, suffix: '%' },
        { label: '平均用时', value: overview.avg_duration !== undefined ? overview.avg_duration : stats.avg_duration, suffix: '秒' }
      ].forEach(function (item) {
        cards.appendChild(el('div', { class: 'stat-card' },
          el('div', { class: 'label', text: item.label }),
          el('div', { class: 'value', text: String(number(item.value, 0)) + (item.suffix || '') })
        ));
      });
      content.appendChild(cards);

      var charts = el('div', { class: 'stat-charts' });
      var trendCard = el('section', { class: 'card' },
        el('div', { class: 'card-head' }, el('h2', { class: 'card-title', text: '回收趋势' })),
        el('div', { class: 'card-body' }, renderTrendChart(normalizeSeries(stats.trend || stats.daily || stats.trends)))
      );
      var questionCard = el('section', { class: 'card' },
        el('div', { class: 'card-head' }, el('h2', { class: 'card-title', text: '题目选项分布' })),
        el('div', { class: 'card-body' }, renderQuestionStats(stats))
      );
      charts.appendChild(trendCard);
      charts.appendChild(questionCard);
      content.appendChild(charts);

      var responseHost = el('section', { class: 'card' },
        el('div', { class: 'card-head' }, el('h2', { class: 'card-title', text: '答卷明细' }))
      );
      responseHost.appendChild(renderResponses(id, responses, serial));
      content.appendChild(responseHost);
    }).catch(function (error) {
      if (serial !== state.routeSerial) return;
      clear(content);
      content.appendChild(pageError(error, renderRoute));
    });
  }

  function renderTrendChart(series) {
    if (!series.length) return el('div', { class: 'empty', text: '暂无趋势数据' });
    var points = series.slice(-14);
    var max = Math.max.apply(null, points.map(function (item) { return item.value; }).concat([1]));
    var width = 560;
    var height = 160;
    var stepX = points.length > 1 ? (width - 30) / (points.length - 1) : 0;
    var coords = points.map(function (item, index) {
      var x = 15 + index * stepX;
      var y = height - 15 - (item.value / max) * (height - 35);
      return { x: x, y: y, label: item.label, value: item.value };
    });
    var svg = document.createElementNS('http://www.w3.org/2000/svg', 'svg');
    svg.setAttribute('viewBox', '0 0 ' + width + ' ' + height);
    svg.setAttribute('class', 'trend-chart');
    svg.setAttribute('role', 'img');
    svg.setAttribute('aria-label', '回收趋势折线图');
    [0.25, 0.5, 0.75].forEach(function (ratio) {
      var line = document.createElementNS('http://www.w3.org/2000/svg', 'line');
      line.setAttribute('class', 'grid-line');
      line.setAttribute('x1', '10');
      line.setAttribute('x2', String(width - 10));
      line.setAttribute('y1', String(height * ratio));
      line.setAttribute('y2', String(height * ratio));
      svg.appendChild(line);
    });
    var polyline = document.createElementNS('http://www.w3.org/2000/svg', 'polyline');
    polyline.setAttribute('class', 'trend-line');
    polyline.setAttribute('points', coords.map(function (point) { return point.x.toFixed(1) + ',' + point.y.toFixed(1); }).join(' '));
    svg.appendChild(polyline);
    coords.forEach(function (point) {
      var circle = document.createElementNS('http://www.w3.org/2000/svg', 'circle');
      circle.setAttribute('class', 'trend-dot');
      circle.setAttribute('cx', point.x.toFixed(1));
      circle.setAttribute('cy', point.y.toFixed(1));
      circle.setAttribute('r', '3.5');
      var title = document.createElementNS('http://www.w3.org/2000/svg', 'title');
      title.textContent = (point.label || '数据点') + '：' + point.value;
      circle.appendChild(title);
      svg.appendChild(circle);
    });
    var labels = el('div', { class: 'trend-labels' });
    points.forEach(function (item) { labels.appendChild(el('span', { text: item.label })); });
    return el('div', {}, svg, labels);
  }

  function renderQuestionStats(stats) {
    var list = extractQuestionStats(stats);
    if (!list.length) return el('div', { class: 'empty', text: '暂无题目统计' });
    var host = el('div');
    list.forEach(function (question) {
      var block = el('div', { class: 'question-stat' });
      block.appendChild(el('h4', { text: question.title || question.code || '题目' }));
      var max = Math.max.apply(null, question.options.map(function (option) { return option.count; }).concat([1]));
      question.options.forEach(function (option) {
        var fill = el('div', { class: 'stat-bar-fill' });
        fill.style.width = Math.max(2, Math.round(option.count / max * 100)) + '%';
        block.appendChild(el('div', { class: 'stat-bar-row' },
          el('span', { class: 'label', text: option.label }),
          el('div', { class: 'stat-bar-track' }, fill),
          el('span', { class: 'value', text: option.count + ' / ' + Math.round((option.count / max) * 100) + '%' })
        ));
      });
      host.appendChild(block);
    });
    return host;
  }

  function extractQuestionStats(stats) {
    var raw = stats.questions || stats.question_stats || stats.options || [];
    if (!Array.isArray(raw)) return [];
    return raw.map(function (question) {
      var options = question.options || question.stats || question.items || [];
      if (!Array.isArray(options)) options = [];
      return {
        title: question.title || question.name || question.code || '题目',
        code: question.code || '',
        options: options.map(function (option) {
          return {
            label: toText(option.label || option.name || option.option_label || option.code || '选项'),
            count: number(option.count !== undefined ? option.count : (option.value !== undefined ? option.value : option.cnt), 0)
          };
        })
      };
    });
  }

  function renderResponses(id, data, serial) {
    var host = el('div');
    var tableWrap = el('div', { class: 'table-wrap', style: { margin: '16px', border: '0' } });
    var table = el('table');
    var tbody = el('tbody');
    var items = Array.isArray(data.items) ? data.items : (Array.isArray(data.responses) ? data.responses : []);
    var hasExamInfo = items.some(responseHasExamInfo);
    var headerCells = [
      el('th', { text: '答卷' }),
      el('th', { text: '答案摘要' })
    ];
    if (hasExamInfo) {
      headerCells.push(el('th', { text: '成绩' }));
      headerCells.push(el('th', { text: '阅卷状态' }));
    }
    headerCells.push(el('th', { text: '状态' }));
    headerCells.push(el('th', { text: '提交时间' }));
    table.appendChild(el('thead', {}, el('tr', {}, headerCells)));
    if (!items.length) {
      tbody.appendChild(el('tr', {}, el('td', { colspan: hasExamInfo ? '6' : '4' }, el('div', { class: 'empty', text: '暂无答卷明细' }))));
    }
    items.forEach(function (item) {
      var cells = [
        el('td', { text: '#' + (item.id || item.record_id || '—') }),
        el('td', { text: summarizeAnswers(item.answers) })
      ];
      if (hasExamInfo) {
        cells.push(el('td', { text: responseScoreText(item) }));
        cells.push(el('td', {}, responseGradingBadge(item)));
      }
      cells.push(el('td', { text: item.status || 'valid' }));
      cells.push(el('td', { class: 'muted', text: formatDate(item.submitted_at || item.created_at) }));
      tbody.appendChild(el('tr', {}, cells));
    });
    table.appendChild(tbody);
    tableWrap.appendChild(table);
    host.appendChild(tableWrap);

    var page = Math.max(1, number(data.page, 1));
    var perPage = Math.max(1, number(data.per_page, 20));
    var total = number(data.total, 0);
    var prev = el('button', { class: 'button button--small', type: 'button', text: '上一页', disabled: page <= 1 });
    prev.addEventListener('click', function () { loadResponses(id, page - 1, serial, host); });
    var next = el('button', { class: 'button button--small', type: 'button', text: '下一页', disabled: page * perPage >= total });
    next.addEventListener('click', function () { loadResponses(id, page + 1, serial, host); });
    host.appendChild(el('div', { class: 'pagination', style: { margin: '0 16px 16px' } },
      el('span', { text: '共 ' + total + ' 条 · 第 ' + page + ' 页' }), prev, next
    ));
    return host;
  }

  function loadResponses(id, page, serial, host) {
    if (page < 1) return;
    clear(host);
    host.appendChild(loadingNode());
    api('/api/v1/surveys/' + id + '/responses?page=' + page + '&per_page=20').then(function (data) {
      if (serial !== state.routeSerial) return;
      clear(host);
      host.appendChild(renderResponses(id, data || {}, serial));
    }).catch(function (error) { showError(error); });
  }

  function responseExam(item) {
    return item && item.exam && typeof item.exam === 'object' ? item.exam : {};
  }

  function responseHasExamInfo(item) {
    var exam = responseExam(item);
    return (item.score !== undefined && item.score !== null)
      || !!item.review_status || !!item.grading_status
      || exam.score !== undefined || exam.release_status !== undefined
      || exam.review_status !== undefined || exam.grading_status !== undefined;
  }

  function responseScoreText(item) {
    var exam = responseExam(item);
    var score = item.score !== undefined && item.score !== null ? item.score : exam.score;
    if (score === undefined || score === null || score === '') return '—';
    var total = item.total_score !== undefined && item.total_score !== null ? item.total_score : exam.total_score;
    return String(score) + (total !== undefined && total !== null ? ' / ' + String(total) : '');
  }

  function responseGradingText(item) {
    var exam = responseExam(item);
    var status = item.review_status || item.grading_status || item.exam_status
      || exam.release_status || exam.review_status || exam.grading_status;
    var map = {
      released: '已释放', pending_review: '待人工阅卷', scheduled: '定时释放',
      graded: '已阅卷', reviewed: '已阅卷', scored: '已阅卷',
      pending: '待阅卷', submitted: '已提交'
    };
    var text = toText(status).toLowerCase();
    return map[text] || toText(status) || '未阅卷';
  }

  function responseGradingBadge(item) {
    var text = responseGradingText(item);
    var kind = (text === '已释放' || text === '已阅卷' || text === '已提交') ? 'collecting'
      : (text === '定时释放' ? 'closed' : 'pending');
    return el('span', { class: 'badge badge--' + kind, text: text });
  }

  function summarizeAnswers(answers) {
    if (!Array.isArray(answers) || !answers.length) return '无答案';
    return answers.slice(0, 4).map(function (answer) {
      var value = answer.answer_text;
      if (value === undefined || value === null || value === '') {
        var json = answer.answer_json;
        if (json && typeof json === 'string') {
          try { json = JSON.parse(json); } catch (error) { json = {}; }
        }
        value = json && (json.text || json.option_code || (Array.isArray(json.option_codes) ? json.option_codes.join(',') : ''));
      }
      return (answer.question_code || 'Q') + ':' + toText(value);
    }).join(' · ');
  }

  /* ---------- 阅卷中心 ---------- */

  function renderGrading(content, examId, serial) {
    var toolbar = el('div', { class: 'toolbar' });
    var examSelect = el('select', { class: 'select' });
    examSelect.addEventListener('change', function () {
      if (examSelect.value) navigate('#/grading/' + encodeURIComponent(examSelect.value));
    });
    var refresh = el('button', { class: 'button', type: 'button', text: '刷新' });
    refresh.addEventListener('click', renderRoute);
    toolbar.appendChild(el('div', { class: 'field field--grow' }, el('label', { text: '考试' }), examSelect));
    toolbar.appendChild(el('div', { class: 'toolbar-actions' }, refresh));
    content.appendChild(toolbar);
    var host = el('div');
    content.appendChild(host);

    function fillExams(surveys) {
      clear(examSelect);
      examSelect.appendChild(el('option', { value: '', text: '请选择考试' }));
      surveys.forEach(function (survey) {
        var option = el('option', { value: survey.id, text: toText(survey.title) || ('考试 ' + survey.id) });
        if (String(survey.id) === String(examId)) option.selected = true;
        examSelect.appendChild(option);
      });
      var known = surveys.some(function (survey) { return String(survey.id) === String(examId); });
      if (examId && !known) examSelect.appendChild(el('option', { value: examId, text: '考试 ' + examId, selected: true }));
    }

    function isPendingReview(item) {
      if (item.review_score !== undefined && item.review_score !== null) return false;
      var status = toText(item.status).toLowerCase();
      return status !== 'graded' && status !== 'reviewed' && status !== 'scored' && status !== 'released';
    }

    function reviewStatusText(item) {
      var status = toText(item.status).toLowerCase();
      var map = { pending: '待阅卷', reviewing: '阅卷中', graded: '已阅卷', reviewed: '已阅卷', scored: '已阅卷', released: '已释放', submitted: '已提交' };
      return map[status] || (isPendingReview(item) ? '待阅卷' : '已阅卷');
    }

    function renderReviewSummary(items, attemptTotal) {
      var pending = items.filter(isPendingReview).length;
      var card = el('section', { class: 'card grading-summary' },
        el('div', { class: 'card-head' },
          el('h2', { class: 'card-title', text: '阅卷概览' }),
          el('span', { class: 'muted', text: '共 ' + items.length + ' 条作答' })
        )
      );
      card.appendChild(el('div', { class: 'card-body grading-summary-body' },
        el('div', {}, el('strong', { text: String(pending) }), el('span', { text: '待阅卷' })),
        el('div', {}, el('strong', { text: String(items.length - pending) }), el('span', { text: '已阅卷' })),
        el('div', {}, el('strong', { text: String(attemptTotal) }), el('span', { text: '考试场次' }))
      ));
      return card;
    }

    function renderReviewList(title, items, reload) {
      var card = el('section', { class: 'card grading-list' },
        el('div', { class: 'card-head' },
          el('h2', { class: 'card-title', text: title }),
          el('span', { class: 'muted', text: items.length + ' 条' })
        )
      );
      var tableWrap = el('div', { class: 'table-wrap', style: { border: '0' } });
      var table = el('table');
      table.appendChild(el('thead', {}, el('tr', {},
        el('th', { text: '题目' }),
        el('th', { text: '场次' }),
        el('th', { text: '作答' }),
        el('th', { text: '分值' }),
        el('th', { text: '得分 / 状态' }),
        el('th', { text: '提交时间' }),
        el('th', { text: '操作' })
      )));
      var tbody = el('tbody');
      if (!items.length) {
        tbody.appendChild(el('tr', {}, el('td', { colspan: '7' }, el('div', { class: 'empty', text: '暂无' + title + '记录' }))));
      }
      items.forEach(function (item) {
        var gradeButton = el('button', {
          class: 'button button--small button--primary',
          type: 'button',
          text: isPendingReview(item) ? '评分' : '重评'
        });
        gradeButton.addEventListener('click', function () { openGradingModal(item, reload); });
        var reviewScore = item.review_score === undefined || item.review_score === null ? '—' : String(item.review_score);
        tbody.appendChild(el('tr', {},
          el('td', { class: 'cell-title' },
            el('strong', { text: toText(item.question_code) || '题目' }),
            el('small', { text: toText(item.title) })
          ),
          el('td', { text: (item.attempt_no === undefined || item.attempt_no === null ? '—' : '第 ' + item.attempt_no + ' 次') + ' · #' + toText(item.attempt_id) }),
          el('td', { class: 'grading-answer', text: toText(item.answer) || '—' }),
          el('td', { text: item.max_score === undefined || item.max_score === null ? '—' : String(item.max_score) }),
          el('td', {}, el('div', { class: 'grading-score' },
            el('strong', { text: reviewScore }),
            el('span', { class: 'badge badge--' + (isPendingReview(item) ? 'pending' : 'collecting'), text: reviewStatusText(item) })
          )),
          el('td', { class: 'muted', text: formatDate(item.submitted_at) }),
          el('td', {}, el('div', { class: 'cell-actions' }, gradeButton))
        ));
      });
      table.appendChild(tbody);
      tableWrap.appendChild(table);
      card.appendChild(tableWrap);
      return card;
    }

    function openGradingModal(item, reload) {
      var errorNode = el('div', { class: 'form-error' });
      var max = item.max_score === undefined || item.max_score === null ? null : number(item.max_score, 0);
      var score = el('input', {
        class: 'input',
        type: 'number',
        min: '0',
        step: '0.5',
        value: item.review_score === undefined || item.review_score === null ? '' : item.review_score,
        placeholder: max === null ? '请输入分数' : ('0 - ' + max)
      });
      if (max !== null) score.setAttribute('max', String(max));
      var comment = el('textarea', { class: 'textarea', value: toText(item.comment), placeholder: '评语（选填）' });
      var body = el('div', { class: 'modal-form grading-form' },
        el('p', { class: 'field-hint', text: toText(item.question_code) + ' · ' + toText(item.title) }),
        el('div', { class: 'field' }, el('label', { text: '得分' }), score),
        el('div', { class: 'field' }, el('label', { text: '评语' }), comment),
        errorNode
      );
      openModal({
        title: '评分 · ' + (toText(item.question_code) || '题目'),
        body: body,
        confirmText: '提交评分',
        onConfirm: function () {
          clear(errorNode);
          if (score.value === '') {
            errorNode.appendChild(el('div', { class: 'form-error', text: '请填写得分' }));
            return false;
          }
          var value = number(score.value, -1);
          if (value < 0 || (max !== null && value > max)) {
            errorNode.appendChild(el('div', { class: 'form-error', text: max === null ? '得分不能为负数' : ('得分需在 0 - ' + max + ' 之间') }));
            return false;
          }
          return api('/api/v1/exam-attempts/' + encodeURIComponent(item.attempt_id) + '/grade', {
            method: 'POST',
            body: { items: [{ id: item.id, score: value, comment: comment.value.trim() }] }
          }).then(function () {
            toast('评分已提交', 'success');
            reload();
          });
        }
      });
    }

    function load() {
      if (!examId) {
        clear(host);
        host.appendChild(el('div', { class: 'empty', text: '请选择一场考试查看阅卷任务' }));
        return;
      }
      clear(host);
      host.appendChild(loadingNode());
      Promise.all([
        api('/api/v1/exams/' + encodeURIComponent(examId) + '/review-items'),
        api('/api/v1/exams/' + encodeURIComponent(examId) + '/attempts').catch(function () { return null; })
      ]).then(function (results) {
        if (serial !== state.routeSerial) return;
        var payload = results[0] || {};
        var items = Array.isArray(payload.items) ? payload.items : [];
        var attemptsData = results[1] || {};
        var attempts = Array.isArray(attemptsData) ? attemptsData : (Array.isArray(attemptsData.items) ? attemptsData.items : []);
        var attemptTotal = attemptsData.total !== undefined ? number(attemptsData.total, 0) : attempts.length;
        clear(host);
        host.appendChild(renderReviewSummary(items, attemptTotal));
        host.appendChild(renderReviewList('待阅卷', items.filter(isPendingReview), load));
        host.appendChild(renderReviewList('已阅', items.filter(function (item) { return !isPendingReview(item); }), load));
      }).catch(function (error) {
        if (serial !== state.routeSerial) return;
        clear(host);
        host.appendChild(pageError(error, load));
      });
    }

    api('/api/v1/surveys?type=exam&per_page=100&page=1').then(function (data) {
      if (serial !== state.routeSerial) return;
      var surveys = Array.isArray(data) ? data : (data && Array.isArray(data.items) ? data.items : []);
      fillExams(surveys);
      load();
    }).catch(function (error) {
      if (serial !== state.routeSerial) return;
      fillExams([]);
      load();
      toast(errorMessage(error), 'warning');
    });
  }

  /* ---------- 审批 ---------- */

  function renderApprovals(content, serial) {
    var toolbar = el('div', { class: 'toolbar' });
    var status = el('select', { class: 'select' });
    [['pending', '待审批'], ['approved', '已通过'], ['rejected', '已驳回'], ['all', '全部']].forEach(function (pair) {
      var option = el('option', { value: pair[0], text: pair[1] });
      if (state.approvalStatus === pair[0]) option.selected = true;
      status.appendChild(option);
    });
    status.addEventListener('change', function () {
      state.approvalStatus = status.value;
      load();
    });
    toolbar.appendChild(el('div', { class: 'field' }, el('label', { text: '审批状态' }), status));
    var host = el('div');
    content.appendChild(toolbar);
    content.appendChild(host);

    function load() {
      clear(host);
      host.appendChild(loadingNode());
      api('/api/v1/approvals?status=' + encodeURIComponent(state.approvalStatus)).then(function (data) {
        if (serial !== state.routeSerial) return;
        clear(host);
        host.appendChild(renderApprovalList(Array.isArray(data) ? data : (data && (data.items || data.approvals)) || []));
      }).catch(function (error) {
        if (serial !== state.routeSerial) return;
        clear(host);
        host.appendChild(pageError(error, load));
      });
    }

    function renderApprovalList(items) {
      var wrapper = el('div', { class: 'card' });
      if (!items.length) {
        wrapper.appendChild(el('div', { class: 'empty', text: '当前没有审批记录' }));
        return wrapper;
      }
      var tableWrap = el('div', { class: 'table-wrap', style: { border: '0' } });
      var table = el('table');
      var tbody = el('tbody');
      items.forEach(function (item) {
        var actions = el('div', { class: 'cell-actions' });
        var approvalId = item.id || item.approval_id;
        var surveyId = item.survey_id;
        if (item.status === 'pending' || !item.status) {
          actions.appendChild(el('button', {
            class: 'button button--small button--primary',
            type: 'button',
            text: '通过',
            onclick: function () { openReview(approvalId, 'approve', '审批通过'); }
          }));
          actions.appendChild(el('button', {
            class: 'button button--small button--danger',
            type: 'button',
            text: '驳回',
            onclick: function () { openReview(approvalId, 'reject', '驳回审批'); }
          }));
          if (surveyId) {
            actions.appendChild(el('button', {
              class: 'button button--small',
              type: 'button',
              text: '撤回',
              onclick: function () {
                confirmModal('撤回审批', '确定撤回该审批申请吗？', function () {
                  return api('/api/v1/surveys/' + surveyId + '/withdraw-approval', { method: 'POST' }).then(function () {
                    toast('已撤回审批', 'success');
                    load();
                  });
                });
              }
            }));
          }
        }
        tbody.appendChild(el('tr', {},
          el('td', { class: 'cell-title' }, el('strong', { text: toText(item.survey_title || item.title) || '问卷审批' }), el('small', { text: '问卷 ID ' + (surveyId || '—') })),
          el('td', {}, statusBadge(item.status || 'pending')),
          el('td', { text: toText(item.requester_name || item.creator_name || item.applicant || '—') }),
          el('td', { class: 'muted', text: formatDate(item.created_at || item.submitted_at) }),
          el('td', { text: toText(item.comment) }),
          el('td', {}, actions)
        ));
      });
      table.appendChild(tbody);
      tableWrap.appendChild(table);
      wrapper.appendChild(tableWrap);
      return wrapper;
    }

    function openReview(approvalId, action, title) {
      var errorNode = el('div', { class: 'form-error' });
      var comment = el('textarea', { class: 'textarea', placeholder: action === 'reject' ? '请填写驳回原因' : '审批意见（选填）' });
      var body = el('div', { class: 'modal-form' },
        el('div', { class: 'field' }, el('label', { text: '评论' }), comment),
        errorNode
      );
      openModal({
        title: title,
        body: body,
        confirmText: action === 'reject' ? '确认驳回' : '确认通过',
        danger: action === 'reject',
        onConfirm: function () {
          clear(errorNode);
          if (action === 'reject' && !comment.value.trim()) {
            errorNode.appendChild(el('div', { class: 'form-error', text: '驳回原因不能为空' }));
            return false;
          }
          return api('/api/v1/approvals/' + approvalId + '/' + action, {
            method: 'POST',
            body: { comment: comment.value.trim() }
          }).then(function () {
            toast(action === 'reject' ? '已驳回' : '已通过并发布', 'success');
            load();
          });
        }
      });
    }
    load();
  }

  /* ---------- 渠道与分享 ---------- */

  function renderChannels(content, id, serial) {
    content.appendChild(loadingNode());
    Promise.all([
      api('/api/v1/surveys/' + id),
      api('/api/v1/surveys/' + id + '/channels').catch(function () { return []; })
    ]).then(function (results) {
      if (serial !== state.routeSerial) return;
      clear(content);
      var survey = results[0] || {};
      var channels = Array.isArray(results[1]) ? results[1] : (results[1] && results[1].items) || [];
      content.appendChild(el('div', { class: 'card' },
        el('div', { class: 'card-head' },
          el('div', {}, el('h2', { class: 'card-title', text: toText(survey.title) || '渠道与分享' }), el('p', { class: 'card-subtitle', text: '默认短链：' + (sharePath(survey) || '暂无') })),
          el('button', { class: 'button button--small', type: 'button', text: '复制默认短链', onclick: function () {
            var path = sharePath(survey);
            if (path) copyText(absoluteUrl(path));
            else toast('暂无默认短链', 'warning');
          } })
        )
      ));

      var createCard = el('section', { class: 'card', style: { marginTop: '16px' } },
        el('div', { class: 'card-head' }, el('h2', { class: 'card-title', text: '新建渠道' }))
      );
      var errorNode = el('div', { class: 'form-error' });
      var name = el('input', { class: 'input', placeholder: '例如：微信推送' });
      var code = el('input', { class: 'input', placeholder: '例如：wechat' });
      var type = el('select', { class: 'select' },
        el('option', { value: 'link', text: '链接' }),
        el('option', { value: 'wechat', text: '微信' }),
        el('option', { value: 'email', text: '邮件' }),
        el('option', { value: 'offline', text: '线下' })
      );
      var create = el('button', { class: 'button button--primary', type: 'button', text: '创建渠道' });
      create.addEventListener('click', function () {
        clear(errorNode);
        if (!name.value.trim() || !code.value.trim()) {
          errorNode.appendChild(el('div', { class: 'form-error', text: '渠道名称和 code 不能为空' }));
          return;
        }
        create.disabled = true;
        api('/api/v1/surveys/' + id + '/channels', {
          method: 'POST',
          body: { name: name.value.trim(), code: code.value.trim(), type: type.value, extra: {} }
        }).then(function () {
          toast('渠道创建成功', 'success');
          name.value = '';
          code.value = '';
          renderRoute();
        }).catch(function (error) {
          showError(error, errorNode);
        }).then(function () { create.disabled = false; });
      });
      var form = el('div', { class: 'card-body toolbar', style: { margin: '0', border: '0', borderRadius: '0' } },
        el('div', { class: 'field field--grow' }, el('label', { text: '渠道名称' }), name),
        el('div', { class: 'field field--grow' }, el('label', { text: '渠道 code' }), code),
        el('div', { class: 'field' }, el('label', { text: '类型' }), type),
        el('div', { class: 'toolbar-actions' }, create)
      );
      form.appendChild(errorNode);
      createCard.appendChild(form);
      content.appendChild(createCard);

      var listCard = el('section', { class: 'card', style: { marginTop: '16px' } },
        el('div', { class: 'card-head' }, el('h2', { class: 'card-title', text: '渠道列表' }))
      );
      var tableWrap = el('div', { class: 'table-wrap', style: { border: '0' } });
      var table = el('table');
      var tbody = el('tbody');
      if (!channels.length) tbody.appendChild(el('tr', {}, el('td', {}, el('div', { class: 'empty', text: '暂无渠道' }))));
      channels.forEach(function (channel) {
        var link = channelUrl(survey, channel.code);
        var copy = el('button', { class: 'button button--small', type: 'button', text: '复制短链' });
        copy.addEventListener('click', function () { copyText(link); });
        var open = el('a', { class: 'button button--small', href: link, target: '_blank', rel: 'noopener noreferrer', text: '打开' });
        tbody.appendChild(el('tr', {},
          el('td', {}, el('strong', { text: toText(channel.name) || '未命名渠道' })),
          el('td', { class: 'mono', text: toText(channel.code) }),
          el('td', { text: toText(channel.type) || 'link' }),
          el('td', { class: 'mono', text: link }),
          el('td', { class: 'muted', text: formatDate(channel.created_at) }),
          el('td', {}, el('div', { class: 'cell-actions' }, copy, open))
        ));
      });
      table.appendChild(tbody);
      tableWrap.appendChild(table);
      listCard.appendChild(tableWrap);
      content.appendChild(listCard);
    }).catch(function (error) {
      if (serial !== state.routeSerial) return;
      clear(content);
      content.appendChild(pageError(error, renderRoute));
    });
  }

  function channelUrl(survey, code) {
    var path = sharePath(survey) || '/s/' + (survey.share_hash || '');
    var url = absoluteUrl(path);
    if (!code) return url;
    try {
      var parsed = new URL(url, window.location.href);
      parsed.searchParams.set('ch', String(code));
      return parsed.href;
    } catch (error) {
      return url + (url.indexOf('?') >= 0 ? '&' : '?') + 'ch=' + encodeURIComponent(code);
    }
  }

  window.addEventListener('hashchange', renderRoute);
  renderRoute();
}());
