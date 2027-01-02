(function () {
  'use strict';

  var STORAGE = {
    token: 'wj.admin.token',
    user: 'wj.admin.user',
    team: 'wj.admin.team',
    teams: 'wj.admin.teams'
  };

  try { localStorage.removeItem(STORAGE.token); } catch (error) { /* 清理历史明文令牌 */ }

  var SURVEY_TYPES = [
    { value: 'survey', name: '问卷' },
    { value: 'form', name: '表单' },
    { value: 'exam', name: '考试' },
    { value: 'vote', name: '投票' },
    { value: 'query', name: '查询' }
  ];

  var EXAM_QUESTION_TYPES = {
    true_false: 1,
    blank_fill: 1,
    essay: 1,
    exam_file: 1,
    calculation: 1
  };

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

  var OPTION_TYPES = { single_choice: 1, multiple_choice: 1, dropdown: 1, list: 1, image_choice: 1, ranking: 1, percentage: 1 };
  var QUOTA_TYPES = { single_choice: 1, multiple_choice: 1, dropdown: 1, list: 1, image_choice: 1 };
  var CHOICE_TYPES = OPTION_TYPES;
  var OTHER_TYPES = { single_choice: 1, multiple_choice: 1 };
  var SINGLE_TYPES = { single_choice: 1, dropdown: 1, image_choice: 1 };
  var MULTI_TYPES = { multiple_choice: 1, list: 1, ranking: 1, percentage: 1 };
  var NUMBER_TYPES = { number: 1, rating: 1, slider: 1, calculation: 1 };
  var TEXT_TYPES = { text: 1, textarea: 1, phone: 1, email: 1, url: 1, blank_fill: 1, essay: 1, rich_text: 1 };
  var NON_ANSWER_TYPES = { statement: 1, page_break: 1 };
  var EXAM_OBJECTIVE_TYPES = { single_choice: 1, multiple_choice: 1, true_false: 1, blank_fill: 1, calculation: 1 };
  var QUESTION_SHAPES = [
    { name: 'choice', types: CHOICE_TYPES },
    { name: 'text', types: { text: 1, textarea: 1, phone: 1, email: 1, url: 1, id_card: 1, blank_fill: 1, essay: 1, rich_text: 1 } },
    { name: 'number', types: { number: 1, rating: 1, slider: 1, calculation: 1 } },
    { name: 'date', types: { date: 1, datetime: 1, time: 1 } },
    { name: 'matrix', types: { matrix_single: 1, matrix_multiple: 1, matrix_rating: 1 } },
    { name: 'multi_text', types: { multi_text: 1 } },
    { name: 'file', types: { file_upload: 1, signature: 1, exam_file: 1 } },
    { name: 'address', types: { address: 1 } },
    { name: 'true_false', types: { true_false: 1 } },
    { name: 'static', types: { statement: 1, page_break: 1 } },
    { name: 'other', types: { maxdiff: 1 } }
  ];
  var SHAPE_SETTINGS = {
    choice: [],
    text: ['maxlength', 'rows'],
    number: ['min', 'max', 'step'],
    date: ['min_date', 'max_date']
  };

  var app = document.getElementById('app');
  var toastRoot = document.getElementById('toastRoot');
  var modalRoot = document.getElementById('modalRoot');

  var state = {
    token: '',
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
    boardDays: 14,
    openPlatformTab: 'tokens',
    wecomTab: 'config',
    wecomNavButton: null,
    gradingNavButton: null,
    insightsNavButton: null,
    insightsTab: 'chain',
    responsePages: {},
    responseFilters: {}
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

  function optionQuotaText(option) {
    if (!option || option.quota === null || option.quota === undefined || option.quota === '') return '';
    var quota = number(option.quota, 0);
    if (quota <= 0) return '';
    var remaining = option.quota_remaining !== undefined && option.quota_remaining !== null
      ? number(option.quota_remaining, 0)
      : Math.max(0, quota - number(option.quota_used, 0));
    return remaining <= 0 ? '（名额已满 ' + quota + '/' + quota + '）' : '（剩余 ' + remaining + '/' + quota + ' 名额）';
  }

  function firstDefined() {
    for (var i = 0; i < arguments.length; i += 1) {
      if (arguments[i] !== undefined && arguments[i] !== null) return arguments[i];
    }
    return undefined;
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

  function spreadsheetMime(name, fallback) {
    var lower = toText(name).toLowerCase();
    if (/\.csv$/.test(lower)) return 'text/csv';
    if (/\.xlsx$/.test(lower)) return 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet';
    return toText(fallback) || 'application/octet-stream';
  }

  function openQueryImport(surveyId) {
    var errorNode = el('div', { class: 'form-error' });
    var fileInput = el('input', {
      class: 'input',
      type: 'file',
      accept: '.csv,.xlsx,text/csv,application/vnd.openxmlformats-officedocument.spreadsheetml.sheet'
    });
    var body = el('div', { class: 'modal-form' },
      el('p', { class: 'field-hint', text: '支持 CSV 与 XLSX，首行为列名；XLSX 单元格图片会自动展示。单文件不超过 10MB。' }),
      el('div', { class: 'field' }, el('label', { text: '选择表格' }), fileInput),
      errorNode
    );
    openModal({
      title: '导入查询数据',
      body: body,
      confirmText: '导入',
      onConfirm: function () {
        clear(errorNode);
        var file = fileInput.files && fileInput.files[0] ? fileInput.files[0] : null;
        if (!file) {
          errorNode.appendChild(el('div', { class: 'form-error', text: '请选择表格文件' }));
          return false;
        }
        var lower = toText(file.name).toLowerCase();
        if (!/\.csv$/.test(lower) && !/\.xlsx$/.test(lower)) {
          errorNode.appendChild(el('div', { class: 'form-error', text: '仅支持 CSV 或 XLSX' }));
          return false;
        }
        if (number(file.size, 0) > 10 * 1024 * 1024) {
          errorNode.appendChild(el('div', { class: 'form-error', text: '文件超过 10MB' }));
          return false;
        }
        var mime = spreadsheetMime(file.name, file.type);
        return api('/api/v1/uploads/sign', {
          method: 'POST',
          body: {
            owner_type: 'survey',
            owner_id: surveyId,
            original_name: file.name,
            mime_type: mime,
            size: file.size
          }
        }).then(function (sign) {
          var form = new FormData();
          form.append('key', toText(sign.key));
          form.append('token', toText(sign.token));
          form.append('file', file, file.name);
          return api('/api/v1/uploads/callback', { method: 'POST', body: form });
        }).then(function (result) {
          return api('/api/v1/surveys/' + surveyId + '/query/import', {
            method: 'POST',
            body: { attachment_id: result.id }
          });
        }).then(function (data) {
          toast('已导入 ' + number(data.count, 0) + ' 行数据', 'success');
          renderRoute();
          return true;
        });
      }
    });
  }

  function openQueryConfig(surveyId) {
    return api('/api/v1/surveys/' + surveyId + '/query/config').then(function (config) {
      var errorNode = el('div', { class: 'form-error' });
      var textarea = el('textarea', { class: 'input', rows: '16' });
      textarea.value = JSON.stringify(config || {}, null, 2);
      var body = el('div', { class: 'modal-form' },
        el('p', { class: 'field-hint', text: '配置关键字列、隐藏条件、默认条件、渠道规则与展示列。' }),
        textarea,
        errorNode
      );
      openModal({
        title: '查询规则配置',
        wide: true,
        body: body,
        confirmText: '保存',
        onConfirm: function () {
          clear(errorNode);
          var parsed = null;
          try {
            parsed = JSON.parse(textarea.value);
            if (!parsed || typeof parsed !== 'object' || Array.isArray(parsed)) throw new Error('配置必须是对象');
          } catch (error) {
            errorNode.appendChild(el('div', { class: 'form-error', text: 'JSON 格式错误：' + errorMessage(error) }));
            return false;
          }
          return api('/api/v1/surveys/' + surveyId + '/query/config', {
            method: 'PUT',
            body: parsed
          }).then(function () {
            toast('查询规则已保存', 'success');
            return true;
          });
        }
      });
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
    state.token = 'cookie';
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

    if (path.indexOf('/api/v1/') === 0 && state.team
      && state.team.id !== undefined && state.team.id !== null) {
      headers['X-Team-Id'] = String(state.team.id);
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
      var contentType = String(response.headers.get('Content-Type') || '').toLowerCase();
      return response.text().then(function (raw) {
        var payload = null;
        try {
          payload = raw ? JSON.parse(raw) : null;
        } catch (error) {
          var parseMessage = contentType.indexOf('text/html') >= 0
            ? '服务暂时不可用，请稍后重试（HTTP ' + response.status + '）'
            : '服务返回了无法解析的内容';
          throw new ApiError(response.status, null, parseMessage);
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

  function confirmPublishIfLinkChanges(id, onConfirm) {
    return api('/api/v1/surveys/' + id + '/publish-preview').then(function (result) {
      if (result && result.share_link_will_change) {
        confirmModal('发布将更换短链', '本次发布会生成新的问卷短链，已发出的旧链接、二维码与渠道链接将失效并提示跳转。确定继续发布吗？', onConfirm);
        return false;
      }
      return onConfirm();
    }, function (error) {
      showError(error);
      return onConfirm();
    });
  }

  function formatDate(value) {
    if (!value) return '—';
    var date = new Date(String(value).replace(/-/g, '/'));
    if (isNaN(date.getTime())) return toText(value);
    return date.toLocaleString('zh-CN', { month: '2-digit', day: '2-digit', hour: '2-digit', minute: '2-digit' });
  }

  function statusText(status) {
    var map = { draft: '草稿', pending: '待审批', approved: '已通过', rejected: '已驳回', withdrawn: '已撤回', collecting: '收集中', paused: '已暂停', closed: '已结束' };
    return map[status] || toText(status) || '未知';
  }

  function statusBadge(status) {
    return el('span', { class: 'badge badge--' + (status || 'draft'), text: statusText(status) });
  }

  function isAdvancedTeam(team) {
    if (!team) return false;
    return team.advanced_enabled === true || team.advanced_enabled === 1;
  }

  function availableSurveyTypes() {
    if (isAdvancedTeam(state.team)) return SURVEY_TYPES.slice();
    return SURVEY_TYPES.filter(function (item) { return item.value !== 'exam'; });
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
    return el('span', { class: 'brand-mark' }, el('img', { src: '/static/brand/logo-mark.svg', alt: '' }));
  }

  function navigate(hash) {
    if (window.location.hash === hash) renderRoute();
    else window.location.hash = hash;
  }

  function parseRoute() {
    var raw = window.location.hash.replace(/^#\/?/, '');
    var parts = raw.split('/').filter(function (part) { return part !== ''; });
    if (!parts.length || parts[0] === 'overview') return { key: 'overview', title: '概览' };
    if (parts[0] === 'board') return { key: 'board', title: '数据大屏' };
    if (parts[0] === 'surveys') return { key: 'surveys', title: '问卷管理' };
    if (parts[0] === 'approvals') return { key: 'approvals', title: '审批中心' };
    if (parts[0] === 'open-platform') return { key: 'open-platform', title: '开放平台' };
    if (parts[0] === 'wecom') return { key: 'wecom', title: '企微投放' };
    if (parts[0] === 'insights') return { key: 'insights', title: '可信与AI' };
    if (parts[0] === 'grading') return { key: 'grading', id: parts[1] || '', title: '阅卷中心' };
    if (parts[0] === 'templates') return { key: 'templates', title: '模板中心' };
    if (parts[0] === 'tenant') return { key: 'tenant', title: '租户中心' };
    if (parts[0] === 'team-center') return { key: 'team-center', title: '团队中心' };
    if (parts[0] === 'survey' && parts[2] === 'edit') return { key: 'edit', id: parts[1], title: '编辑问卷' };
    if (parts[0] === 'survey' && parts[2] === 'stats') return { key: 'stats', id: parts[1], title: '问卷统计' };
    if (parts[0] === 'survey' && parts[2] === 'channels') return { key: 'channels', id: parts[1], title: '渠道与分享' };
    return { key: 'overview', title: '概览' };
  }

  function syncTenantNav() {
    if (!state.tenantNavButton) return;
    state.tenantNavButton.style.display = state.user && state.user.is_platform_admin === true ? '' : 'none';
  }

  function syncAdvancedNav() {
    var visible = isAdvancedTeam(state.team);
    if (state.wecomNavButton) state.wecomNavButton.style.display = visible ? '' : 'none';
    if (state.gradingNavButton) state.gradingNavButton.style.display = visible ? '' : 'none';
    if (state.insightsNavButton) state.insightsNavButton.style.display = visible ? '' : 'none';
  }

  function probeAuth() {
    return api('/api/v1/auth/me', { silentAuth: true }).then(function (me) {
      if (!me || typeof me !== 'object' || !me.user) return false;
      saveAuth(me);
      if (Array.isArray(me.permissions)) state.permissions = me.permissions;
      return true;
    }).catch(function () {
      return false;
    });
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
        syncTenantNav();
        syncAdvancedNav();
        if (Array.isArray(me.permissions)) state.permissions = me.permissions;
      }
      var types = results[1];
      state.questionTypes = normalizeQuestionTypes(types);
      if (!isAdvancedTeam(state.team)) {
        state.questionTypes = state.questionTypes.filter(function (item) { return !EXAM_QUESTION_TYPES[item.type]; });
      }
      state.booted = true;
    });
  }

  function normalizeQuestionTypes(data) {
    var list = Array.isArray(data) ? data : (data && Array.isArray(data.items) ? data.items : []);
    var normalized = list.map(function (item) {
      if (typeof item === 'string') return { type: item, name: item, priority: '', answer: true, requires_advanced: false };
      return {
        type: toText(item.type || item.code),
        name: toText(item.name || item.title || item.type),
        priority: toText(item.priority),
        answer: item.answer !== false,
        requires_advanced: item.requires_advanced === true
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
    var showTenantNav = !!(state.user && state.user.is_platform_admin === true);
    var showAdvancedNav = isAdvancedTeam(state.team);
    var navGroups = [
      { label: '工作台', items: [
        { key: 'overview', hash: '#/overview', label: '数据概览' },
        { key: 'board', hash: '#/board', label: '数据大屏' }
      ] },
      { label: '内容管理', items: [
        { key: 'surveys', hash: '#/surveys', label: '问卷管理' },
        { key: 'templates', hash: '#/templates', label: '模板中心' }
      ] },
      { label: '协作发布', items: [
        { key: 'approvals', hash: '#/approvals', label: '审批中心' },
        { key: 'grading', hash: '#/grading', label: '阅卷中心' },
        { key: 'wecom', hash: '#/wecom', label: '企微投放' }
      ] },
      { label: '平台管理', items: [
        { key: 'open-platform', hash: '#/open-platform', label: '开放平台' },
        { key: 'insights', hash: '#/insights', label: '可信与AI' },
        { key: 'team-center', hash: '#/team-center', label: '团队中心' },
        { key: 'tenant', hash: '#/tenant', label: '租户中心' }
      ] }
    ];
    navGroups.forEach(function (group) {
      sidebar.appendChild(el('div', { class: 'sidebar-group-label', text: group.label }));
      var nav = el('nav', { class: 'side-nav' });
      group.items.forEach(function (item) {
        var advancedBadge = (item.key === 'wecom' || item.key === 'grading' || item.key === 'insights')
          ? el('span', { class: 'badge badge--advanced', text: '高级' }) : null;
        var link = el('button', {
          type: 'button',
          class: 'side-link' + (route.key === item.key ? ' is-active' : ''),
          style: { display: (item.key === 'tenant' && !showTenantNav) || ((item.key === 'wecom' || item.key === 'grading' || item.key === 'insights') && !showAdvancedNav) ? 'none' : '' },
          onclick: function () { navigate(item.hash); }
        }, el('span', { class: 'dot' }), el('span', { class: 'side-link-label', text: item.label }), advancedBadge);
        if (item.key === 'tenant') state.tenantNavButton = link;
        if (item.key === 'wecom') state.wecomNavButton = link;
        if (item.key === 'grading') state.gradingNavButton = link;
        if (item.key === 'insights') state.insightsNavButton = link;
        nav.appendChild(link);
      });
      sidebar.appendChild(nav);
    });

    var user = state.user || {};
    var userName = toText(user.real_name || user.username || user.name) || '管理员';
    var teamName = toText(state.team && (state.team.name || state.team.team_name)) || '默认团队';
    var logout = el('button', { class: 'button button--small button--ghost button--block', type: 'button', text: '退出登录' });
    logout.addEventListener('click', function () {
      confirmModal('退出登录', '确定要退出当前账号吗？', function () {
        api('/api/v1/auth/logout', { method: 'POST' }).catch(function () {
          return null;
        }).then(function () {
          clearAuth();
          navigate('#/overview');
        });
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
      var advancedRouteHints = {
        insights: '可信链与 AI 分析属于高级团队功能，请联系平台管理员开通高级团队。',
        grading: '阅卷中心属于高级团队功能，请联系平台管理员开通高级团队。',
        wecom: '企微投放属于高级团队功能，请联系平台管理员开通高级团队。'
      };
      if (advancedRouteHints[route.key] && !isAdvancedTeam(state.team)) {
        content.appendChild(el('div', { class: 'empty' },
          el('strong', { text: '无权访问' }),
          el('p', { text: advancedRouteHints[route.key] })
        ));
        return;
      }
      if (route.key === 'overview') renderOverview(content, serial);
      else if (route.key === 'board') renderBoard(content, serial);
      else if (route.key === 'surveys') renderSurveys(content, serial);
      else if (route.key === 'edit') renderEditor(content, route.id, serial);
      else if (route.key === 'stats') renderStats(content, route.id, serial);
      else if (route.key === 'channels') renderChannels(content, route.id, serial);
      else if (route.key === 'approvals') renderApprovals(content, serial);
      else if (route.key === 'open-platform') renderOpenPlatform(content, serial);
      else if (route.key === 'wecom') renderWecom(content, serial);
      else if (route.key === 'insights') renderInsights(content, serial);
      else if (route.key === 'grading') renderGrading(content, route.id, serial);
      else if (route.key === 'templates') renderTemplates(content, serial);
      else if (route.key === 'tenant') renderTenant(content, serial);
      else if (route.key === 'team-center') renderTeamCenter(content, serial);
    }).catch(function (error) {
      if (serial !== state.routeSerial) return;
      clear(content);
      content.appendChild(pageError(error, renderRoute));
    });
  }

  function renderAuth() {
    clear(app);
    var mode = 'login';
    var registrationMode = 'open';
    var invitedTeam = null;
    var tokenValue = '';
    try { tokenValue = new URLSearchParams(window.location.search).get('register_token') || ''; } catch (error) { tokenValue = ''; }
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
      var password = el('input', {
        class: 'input',
        type: 'password',
        autocomplete: mode === 'login' || (mode === 'register' && tokenValue !== '') ? 'current-password' : 'new-password',
        placeholder: mode === 'register' && tokenValue !== '' ? '已注册用户请输入当前密码' : '请输入密码'
      });
      var registrationToken = null;
      form.appendChild(el('div', { class: 'field' }, el('label', { text: '用户名' }), username));
      if (mode === 'register') {
        var realName = el('input', { class: 'input', type: 'text', placeholder: '选填，例如：张三' });
        var teamName = null;
        form.appendChild(el('div', { class: 'field' }, el('label', { text: '姓名' }), realName));
        if (invitedTeam) {
          form.appendChild(el('div', { class: 'field' },
            el('label', { text: '将加入团队' }),
            el('input', { class: 'input', type: 'text', value: toText(invitedTeam.name), disabled: true })
          ));
        } else {
          teamName = el('input', { class: 'input', type: 'text', placeholder: '选填，例如：市场研究组' });
          form.appendChild(el('div', { class: 'field' }, el('label', { text: '团队名称' }), teamName));
        }
        registrationToken = el('input', {
          class: 'input',
          type: 'text',
          value: tokenValue,
          placeholder: registrationMode === 'closed' ? '请输入注册令牌（不开放注册时必填）' : '选填，输入注册令牌可加入指定团队'
        });
        registrationToken.addEventListener('change', function () { tokenValue = registrationToken.value.trim(); loadRegistrationConfig(); });
        form.appendChild(el('div', { class: 'field' },
          el('label', { text: '注册令牌（邀请码/注册链接）' }),
          registrationToken
        ));
      }
      form.appendChild(el('div', { class: 'field' }, el('label', { text: '密码' }), password));
      form.appendChild(errorNode);

      var submitText = mode === 'login' ? '登录' : (tokenValue !== '' ? '加入团队' : '注册并进入');
      var submit = el('button', { class: 'button button--primary button--block', type: 'submit', text: submitText });
      form.appendChild(submit);
      form.addEventListener('submit', function (event) {
        event.preventDefault();
        clear(errorNode);
        var payload = { username: username.value.trim(), password: password.value };
        if (mode === 'register') {
          payload.real_name = realName.value.trim();
          if (teamName) payload.team_name = teamName.value.trim();
          if (registrationToken) payload.registration_token = registrationToken.value.trim();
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
          submit.textContent = submitText;
        });
      });
      formHost.appendChild(form);
    }

    card.appendChild(el('h2', { text: '欢迎使用管理端' }));
    card.appendChild(el('p', { class: 'auth-desc', text: '登录或注册团队后即可创建、发布和分析问卷；已注册用户可凭注册码/链接和当前密码加入已有团队。' }));
    card.appendChild(tabs);
    card.appendChild(formHost);
    card.appendChild(el('div', { class: 'auth-foot', text: '本平台仅用于内部调研与数据收集' }));
    wrap.appendChild(aside);
    wrap.appendChild(el('div', { class: 'auth-main' }, card));
    app.appendChild(wrap);
    function loadRegistrationConfig() {
      var query = tokenValue ? '?registration_token=' + encodeURIComponent(tokenValue) : '';
      return api('/api/v1/auth/registration-config' + query, { authRequest: true }).then(function (data) {
        registrationMode = toText(data && data.mode) || 'open';
        invitedTeam = data && data.team && typeof data.team === 'object' ? data.team : null;
        draw();
      }).catch(function () {
        invitedTeam = null;
        draw();
      });
    }

    formHost.appendChild(loadingNode('正在读取注册配置…'));
    loadRegistrationConfig();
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

  function renderBoard(content, serial) {
    var toolbar = el('div', { class: 'toolbar' });
    var days = el('select', { class: 'select' });
    [[7, '最近 7 天'], [14, '最近 14 天'], [30, '最近 30 天']].forEach(function (pair) {
      var option = el('option', { value: String(pair[0]), text: pair[1] });
      if (Number(state.boardDays) === pair[0]) option.selected = true;
      days.appendChild(option);
    });
    days.addEventListener('change', function () {
      state.boardDays = Number(days.value) || 14;
      load();
    });
    toolbar.appendChild(el('div', { class: 'field' }, el('label', { text: '统计周期' }), days));
    content.appendChild(toolbar);
    var host = el('div');
    content.appendChild(host);

    function load() {
      clear(host);
      host.appendChild(loadingNode());
      api('/api/v1/dashboard/board?days=' + encodeURIComponent(state.boardDays)).then(function (data) {
        if (serial !== state.routeSerial) return;
        clear(host);
        host.appendChild(boardContent(data || {}));
      }).catch(function (error) {
        if (serial !== state.routeSerial) return;
        clear(host);
        host.appendChild(pageError(error, load));
      });
    }

    function boardContent(data) {
      var wrapper = el('div');
      var summary = data.summary || {};
      var metrics = el('div', { class: 'stat-grid' });
      [
        { label: '问卷总数', value: summary.surveys, meta: '团队内全部问卷' },
        { label: '收集中', value: summary.active_surveys, meta: '正在回收答卷', accent: true },
        { label: '累计答卷', value: summary.responses, meta: '全部有效回收' },
        { label: '周期答卷', value: summary.period_responses, meta: (data.period && data.period.from ? data.period.from + ' 至 ' + data.period.to : '当前统计周期') },
        { label: '今日答卷', value: summary.today_responses, meta: '当日有效回收' },
        { label: '日均答卷', value: summary.avg_daily_responses, meta: '周期内日均有效回收' },
        { label: '平均作答时长', value: number(summary.avg_duration_sec, 0) + ' 秒', meta: '有效答卷平均耗时' },
        { label: '待处理审批', value: summary.pending_approvals, meta: '等待管理员处理' }
      ].forEach(function (item) {
        metrics.appendChild(el('div', { class: 'stat-card' + (item.accent ? ' stat-card--accent' : '') },
          el('div', { class: 'label', text: item.label }),
          el('div', { class: 'value', text: String(item.value !== undefined && item.value !== null ? item.value : 0) }),
          el('div', { class: 'meta', text: item.meta })
        ));
      });
      wrapper.appendChild(metrics);

      var grid = el('div', { class: 'board-grid' });
      grid.appendChild(boardCard('回收趋势', '按提交日期统计', el('div', { class: 'card-body' }, renderTrendChart(normalizeSeries(data.trend)))));
      grid.appendChild(boardCard('问卷状态分布', '当前团队问卷状态', renderDistribution(data.survey_status)));
      grid.appendChild(boardCard('问卷类型分布', '按问卷类型统计', renderDistribution(data.survey_types)));
      grid.appendChild(boardCard('渠道来源', '有效答卷来源 Top 8', renderDistribution(data.channels)));
      grid.appendChild(boardCard('审批处理情况', '团队审批累计状态', renderApprovalSummary(data.approvals || {})));
      grid.appendChild(boardCard('热门问卷', '按回收量排序', renderBoardTopSurveys(data.top_surveys)));
      wrapper.appendChild(grid);
      return wrapper;
    }

    function boardCard(title, subtitle, body) {
      return el('section', { class: 'card' },
        el('div', { class: 'card-head' }, el('h2', { class: 'card-title', text: title }), el('span', { class: 'muted', text: subtitle })),
        body
      );
    }

    function renderDistribution(items) {
      var list = el('div', { class: 'distribution-list' });
      var rows = Array.isArray(items) ? items.filter(function (item) { return item && Number(item.value) > 0; }) : [];
      if (!rows.length) {
        list.appendChild(el('div', { class: 'empty', text: '暂无数据' }));
        return list;
      }
      var max = Math.max.apply(null, rows.map(function (item) { return Number(item.value) || 0; }).concat([1]));
      rows.slice(0, 8).forEach(function (item) {
        var fill = el('span', { class: 'distribution-fill' });
        fill.style.width = Math.max(2, Math.round((Number(item.value) || 0) / max * 100)) + '%';
        list.appendChild(el('div', { class: 'distribution-row' },
          el('span', { class: 'label', text: toText(item.label) || '未分类' }),
          el('span', { class: 'distribution-track' }, fill),
          el('span', { class: 'value', text: String(number(item.value, 0)) })
        ));
      });
      return el('div', { class: 'card-body' }, list);
    }

    function renderApprovalSummary(approvals) {
      var list = el('div', { class: 'list' });
      [['pending', '待审批'], ['approved', '已通过'], ['rejected', '已驳回'], ['withdrawn', '已撤回']].forEach(function (pair) {
        list.appendChild(el('div', { class: 'list-item' },
          el('span', { text: pair[1] }),
          el('strong', { text: String(number(approvals[pair[0]], 0)) })
        ));
      });
      return el('div', { class: 'card-body' }, list);
    }

    function renderBoardTopSurveys(items) {
      var list = el('div', { class: 'list' });
      var rows = Array.isArray(items) ? items : [];
      if (!rows.length) {
        list.appendChild(el('div', { class: 'empty', text: '暂无问卷' }));
        return el('div', { class: 'card-body' }, list);
      }
      rows.forEach(function (item, index) {
        var link = el('button', {
          class: 'button button--link',
          type: 'button',
          text: (index + 1) + '. ' + (toText(item.title) || '未命名问卷')
        });
        link.addEventListener('click', function () { navigate('#/survey/' + item.id + '/stats'); });
        list.appendChild(el('div', { class: 'list-item' },
          link,
          el('span', { class: 'muted', text: String(number(item.response_count, 0)) + ' 份' })
        ));
      });
      return el('div', { class: 'card-body' }, list);
    }

    load();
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
    [{ value: '', name: '全部类型' }].concat(availableSurveyTypes()).forEach(function (type) {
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
        } else if (action === 'publish') {
          confirmPublishIfLinkChanges(id, function () { return runStateAction(id, action, label); });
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
    availableSurveyTypes().forEach(function (item) { type.appendChild(el('option', { value: item.value, text: item.name })); });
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
        return {
          id: opt.id,
          db_id: opt.db_id,
          code: toText(opt.code) || 'A',
          label: toText(opt.label),
          sort_order: opt.sort_order === undefined || opt.sort_order === null ? 0 : number(opt.sort_order, 0),
          is_exclusive: !!opt.is_exclusive,
          is_other: !!opt.is_other,
          score: opt.score === undefined || opt.score === null || opt.score === '' ? null : number(opt.score, 0),
          quota: opt.quota === undefined || opt.quota === null || opt.quota === '' ? null : number(opt.quota, 0),
          quota_used: opt.quota_used === undefined || opt.quota_used === null ? undefined : number(opt.quota_used, 0),
          quota_remaining: opt.quota_remaining === undefined || opt.quota_remaining === null
            ? null : number(opt.quota_remaining, 0)
        };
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
      page: 'questions',
      propertyTab: 'basic',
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
    var status = toText(survey.status);
    var canPublish = status === 'draft' || status === 'paused' || status === 'collecting' || status === 'closed';
    var publishLabel = status === 'collecting' || status === 'closed' ? '更新发布' : '发布';
    var publish = el('button', { class: 'button button--primary', type: 'button', text: publishLabel });
    publish.addEventListener('click', function () {
      validateLogic({ display: true }).then(function (result) {
        if (editor.serial !== state.routeSerial || !result.valid) return false;
        return flushSave({ skipLogicValidation: true }).then(function (ok) {
          if (editor.serial !== state.routeSerial || !ok) return false;
          return confirmPublishIfLinkChanges(editor.id, function () {
            return runSurveyAction('publish', publishLabel).then(function () { navigate('#/surveys'); });
          });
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
    if (canPublish) top.appendChild(publish);

    var tabs = el('div', { class: 'editor-tabs' });
    var tabButtons = {};
    [['questions', '题目'], ['settings', '问卷设置'], ['style', '样式设置']].forEach(function (pair) {
      var button = el('button', { class: 'editor-tab', type: 'button', text: pair[1] });
      button.addEventListener('click', function () { setEditorPage(pair[0]); });
      tabs.appendChild(button);
      tabButtons[pair[0]] = button;
    });

    var left = el('div', { class: 'editor-panel editor-panel--left' });
    var canvas = el('div', { class: 'canvas' });
    var right = el('div', { class: 'editor-panel editor-panel--right' });
    var grid = el('div', { class: 'editor-grid' }, left, canvas, right);
    var settingsPage = el('div', { class: 'editor-settings-page' });
    var stylePage = el('div', { class: 'editor-settings-page' });
    var pages = el('div', { class: 'editor-pages' }, grid, settingsPage, stylePage);
    root.appendChild(top);
    root.appendChild(tabs);
    root.appendChild(pages);
    content.appendChild(root);

    editor.panels = {
      status: statusNode, left: left, canvas: canvas, right: right, title: titleInput,
      tabs: tabs, pages: pages, settingsPage: settingsPage, stylePage: stylePage, tabButtons: tabButtons
    };
    renderTypePanel();
    renderCanvas();
    renderProperties();
    setEditorPage('questions');

    function noop() {}

    function setEditorPage(page) {
      editor.page = page;
      Object.keys(tabButtons).forEach(function (key) {
        tabButtons[key].className = 'editor-tab' + (key === page ? ' is-active' : '');
      });
      grid.className = 'editor-grid' + (page === 'questions' ? '' : ' is-hidden');
      settingsPage.className = 'editor-settings-page' + (page === 'settings' ? '' : ' is-hidden');
      stylePage.className = 'editor-settings-page' + (page === 'style' ? '' : ' is-hidden');
      if (page === 'questions') renderProperties();
      if (page === 'settings') renderSettingsPage();
      if (page === 'style') renderStylePage();
    }

    function renderSettingsPage() {
      clear(settingsPage);
      renderSurveyProperties(settingsPage);
    }

    function renderStylePage() {
      clear(stylePage);
      renderStyleProperties(stylePage);
    }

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
          el('span', { text: type.name })
        );
        if (type.requires_advanced) {
          button.appendChild(el('span', { class: 'badge badge--advanced', text: '高级' }));
        }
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
              preview.appendChild(el('span', { text: option.code + '. ' + (option.label || '未命名选项') + (option.is_other ? '（可填写）' : '') + optionQuotaText(option) }));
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
      if (editor.page === 'settings') { renderSettingsPage(); return; }
      if (editor.page === 'style') { renderStylePage(); return; }
      clear(right);
      var question = findQuestion(editor.selectedCode);
      if (!question) {
        right.appendChild(el('p', { class: 'panel-note', text: '请选择题目编辑属性；问卷级配置请使用上方独立页签。' }));
        return;
      }
      var answerable = !NON_ANSWER_TYPES[question.type];
      var examEnabled = editor.draft.type === 'exam' && isAdvancedTeam(state.team);
      var tabs = [{ key: 'basic', name: '基础' }];
      if (answerable) tabs.push({ key: 'validation', name: '校验规则' });
      if (examEnabled && answerable) tabs.push({ key: 'grading', name: '考试判分' });
      if (!tabs.some(function (tab) { return tab.key === editor.propertyTab; })) {
        editor.propertyTab = 'basic';
      }

      right.appendChild(el('h3', { class: 'panel-heading', text: '题目属性 · ' + question.code }));
      var tabBar = el('div', { class: 'property-tabs' });
      tabs.forEach(function (tab) {
        tabBar.appendChild(el('button', {
          class: 'property-tab' + (editor.propertyTab === tab.key ? ' is-active' : ''),
          type: 'button',
          text: tab.name,
          onclick: function () { editor.propertyTab = tab.key; renderProperties(); }
        }));
      });
      right.appendChild(tabBar);

      var form = el('div', { class: 'property-form' });
      if (editor.propertyTab === 'validation') {
        form.appendChild(renderValidationRules(question));
      } else if (editor.propertyTab === 'grading') {
        form.appendChild(renderExamQuestionSettings(question));
      } else {
        renderBasicProperties(form, question);
      }
      right.appendChild(form);
    }

    function renderBasicProperties(form, question) {
      var code = el('input', { class: 'input', type: 'text', value: question.code });
      code.addEventListener('input', function () {
        question.code = code.value.toUpperCase().replace(/\s+/g, '');
        markDirty();
      });
      form.appendChild(el('div', { class: 'field' }, el('label', { text: '题目代码' }), code, el('span', { class: 'field-hint', text: '提交与错误定位使用该代码' })));
      form.appendChild(renderQuestionTypeField(question));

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

      var settingsFields = renderSettingsFields(question);
      if (settingsFields.childNodes.length) {
        settingsFields.insertBefore(el('h4', { class: 'panel-heading', text: '题型参数' }), settingsFields.firstChild);
        form.appendChild(settingsFields);
      }
      if (OPTION_TYPES[question.type]) form.appendChild(renderOptionEditor(question));
    }

    function renderQuestionTypeField(question) {
      var typeSelect = el('select', { class: 'select' });
      var types = state.questionTypes.slice();
      if (!types.some(function (item) { return item.type === question.type; })) {
        types.unshift({ type: question.type, name: typeName(question.type), priority: '' });
      }
      var priority = { P0: 0, P1: 1, P2: 2 };
      types.sort(function (left, right) {
        var l = priority[left.priority] === undefined ? 3 : priority[left.priority];
        var r = priority[right.priority] === undefined ? 3 : priority[right.priority];
        return l - r;
      });
      types.forEach(function (item) {
        var option = el('option', { value: item.type, text: item.name || item.type });
        if (item.type === question.type) option.selected = true;
        typeSelect.appendChild(option);
      });
      typeSelect.addEventListener('change', function () {
        var previousType = question.type;
        convertQuestionType(question, typeSelect.value, previousType);
        markDirty();
        renderCanvas();
        renderProperties();
      });
      return el('div', { class: 'field' },
        el('label', { text: '题型' }),
        typeSelect,
        el('span', { class: 'field-hint', text: '选项题型之间切换会保留选项；跨类切换会保留题干并重置不兼容配置。' })
      );
    }

    function renderExamQuestionSettings(question) {
      if (!isAdvancedTeam(state.team) || editor.draft.type !== 'exam') return null;
      if (NON_ANSWER_TYPES[question.type]) return null;
      var exam = question.settings.exam && typeof question.settings.exam === 'object' ? question.settings.exam : {};
      question.settings.exam = exam;
      var objective = !!EXAM_OBJECTIVE_TYPES[question.type];
      var wrapper = el('div', { class: 'property-form exam-grading' });

      wrapper.appendChild(el('p', {
        class: 'panel-note',
        text: objective
          ? '客观题自动判分：答案完全匹配得本题分值，否则 0 分；也可切换为人工阅卷。'
          : '主观题固定由阅卷队列人工打分，最高不超过本题分值。'
      }));

      var score = el('input', {
        class: 'input',
        type: 'number',
        min: '0',
        step: 'any',
        placeholder: '默认 1',
        value: exam.score === undefined || exam.score === null ? '' : exam.score
      });
      score.addEventListener('input', function () {
        if (score.value === '') delete exam.score;
        else exam.score = number(score.value, 0);
        markDirty();
      });
      wrapper.appendChild(el('div', { class: 'field' }, el('label', { text: '题目分值' }), score));

      if (objective) {
        var answerHints = {
          single_choice: '填写选项代码，例如 A',
          multiple_choice: '多个选项代码用逗号分隔，例如 A,C',
          true_false: '填写 true 或 false',
          blank_fill: '多个可接受答案用竖线分隔，例如 北京|北京市',
          calculation: '填写数值或标准文本答案'
        };
        var answer = el('input', {
          class: 'input',
          type: 'text',
          value: exam.answer === undefined || exam.answer === null ? '' : exam.answer,
          placeholder: answerHints[question.type] || '填写标准答案'
        });
        answer.addEventListener('input', function () {
          if (answer.value === '') delete exam.answer;
          else exam.answer = answer.value.trim();
          markDirty();
        });
        wrapper.appendChild(el('div', { class: 'field' },
          el('label', { text: '标准答案' }),
          answer,
          el('span', { class: 'field-hint', text: answerHints[question.type] || '用于自动判分' })
        ));

        var manual = el('input', {
          type: 'checkbox',
          checked: !!exam.manual_grading
        });
        manual.addEventListener('change', function () { exam.manual_grading = manual.checked; markDirty(); });
        wrapper.appendChild(el('label', { class: 'switch-row' },
          el('span', { text: '人工阅卷' }),
          el('span', { class: 'switch' }, manual, el('i'))
        ));
        wrapper.appendChild(el('p', {
          class: 'field-hint',
          text: '开启后由阅卷人手动给分，标准答案仍需填写（发布校验要求）。'
        }));
      } else {
        exam.manual_grading = true;
        wrapper.appendChild(el('div', { class: 'field' },
          el('label', { text: '判分方式' }),
          el('span', { class: 'grading-mode-tag', text: '人工阅卷（主观题固定）' })
        ));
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

      var analysis = el('textarea', {
        class: 'textarea',
        rows: '3',
        placeholder: '阅卷或成绩单中展示的解析（选填）'
      });
      analysis.value = toText(exam.analysis);
      analysis.addEventListener('input', function () {
        var value = analysis.value.trim();
        if (value) exam.analysis = value;
        else delete exam.analysis;
        markDirty();
      });
      wrapper.appendChild(el('div', { class: 'field' }, el('label', { text: '答案解析' }), analysis));
      return wrapper;
    }

    function renderSurveyProperties(target) {
      var host = target || right;
      host.appendChild(el('h3', { class: 'panel-heading', text: '问卷设置' }));
      host.appendChild(el('p', { class: 'panel-note', text: '集中配置访问方式、提交限制与成功页文案' }));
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
      availableSurveyTypes().forEach(function (item) {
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

      if (editor.draft.type === 'exam' && !isAdvancedTeam(state.team)) {
        form.appendChild(el('div', { class: 'form-error', text: '考试模式属于高级功能，当前团队未开通，无法保存或发布考试。' }));
      }
      if (editor.draft.type === 'exam' && isAdvancedTeam(state.team)) {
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

      if (editor.draft.type === 'query') {
        var queryConfig = editor.draft.settings.query && typeof editor.draft.settings.query === 'object'
          ? editor.draft.settings.query
          : {};
        form.appendChild(el('h4', { class: 'panel-heading exam-section-title', text: '查询模式配置' }));
        form.appendChild(el('p', {
          class: 'panel-note',
          text: '已导入 ' + number(queryConfig.row_count, 0) + ' 行数据' + (queryConfig.imported_at ? '，更新时间 ' + toText(queryConfig.imported_at) : '，尚未导入')
        }));
        var importButton = el('button', { class: 'button', type: 'button', text: '导入表格' });
        importButton.addEventListener('click', function () { openQueryImport(editor.id); });
        var ruleButton = el('button', { class: 'button', type: 'button', text: '编辑查询规则' });
        ruleButton.addEventListener('click', function () { openQueryConfig(editor.id); });
        form.appendChild(el('div', { class: 'field' }, importButton, el('span', { text: ' ' }), ruleButton));
      }

      host.appendChild(form);
    }

    function renderStyleProperties(target) {
      var host = target || right;
      clear(host);
      host.appendChild(el('h3', { class: 'panel-heading', text: '样式设置' }));
      host.appendChild(el('p', { class: 'panel-note', text: '留空继承租户中心默认值；当前问卷独立样式保存后即时生效，无需重新发布。' }));
      var form = el('div', { class: 'property-form' });
      var theme = editor.draft.settings.theme && typeof editor.draft.settings.theme === 'object' ? editor.draft.settings.theme : {};
      editor.draft.settings.theme = theme;

      function setTheme(key, value) {
        theme[key] = value;
        markDirty();
      }
      function appendText(label, key, placeholder) {
        var input = el('input', { class: 'input', type: 'text', value: toText(theme[key]), placeholder: placeholder || '' });
        input.addEventListener('input', function () { setTheme(key, input.value.trim()); });
        form.appendChild(el('div', { class: 'field' }, el('label', { text: label }), input));
      }
      function appendColor(label, key, fallback) {
        var input = el('input', { class: 'input', type: 'color', value: toText(theme[key]) || fallback });
        input.addEventListener('input', function () { setTheme(key, input.value); });
        form.appendChild(el('div', { class: 'field' }, el('label', { text: label }), input));
      }

      appendText('问卷头文字', 'header_text', '留空显示“轻舟调研”');
      appendColor('主题颜色', 'color', '#2563eb');
      appendColor('页面背景', 'background_color', '#f5f7fb');
      appendColor('问卷头背景', 'header_background', '#1d4ed8');
      appendText('正文字体', 'font_family', '例如：system-ui, sans-serif');
      appendText('正文字号', 'font_size', '例如：16px');
      appendColor('正文颜色', 'text_color', '#1f2937');
      appendText('字间距', 'letter_spacing', '例如：0 或 1px');

      var align = el('select', { class: 'select' });
      [['', '继承默认'], ['left', '左对齐'], ['center', '居中'], ['right', '右对齐'], ['justify', '两端对齐']].forEach(function (pair) {
        var option = el('option', { value: pair[0], text: pair[1] });
        if (toText(theme.text_align) === pair[0]) option.selected = true;
        align.appendChild(option);
      });
      align.addEventListener('change', function () { setTheme('text_align', align.value); });
      form.appendChild(el('div', { class: 'field' }, el('label', { text: '对齐方式' }), align));

      form.appendChild(el('h4', { class: 'panel-heading exam-section-title', text: '高级样式' }));
      if (isAdvancedTeam(state.team)) {
        var logoId = number(theme.logo_attachment_id, 0);
        var logoBox = el('div', { class: 'logo-preview' });
        if (logoId > 0) {
          var logoImage = el('img', { class: 'logo-preview-image', alt: '问卷 Logo' });
          logoBox.appendChild(logoImage);
          api('/api/v1/attachments/' + logoId + '/signed-url').then(function (result) {
            logoImage.src = result && result.url ? result.url : '';
          }).catch(noop);
        } else {
          logoBox.appendChild(el('span', { class: 'muted', text: '尚未上传 Logo' }));
        }
        form.appendChild(el('div', { class: 'field' }, el('label', { text: '问卷 Logo' }), logoBox));
        var logoActions = el('div', { class: 'field-actions' });
        var uploadLogo = el('button', { class: 'button button--small', type: 'button', text: '上传 Logo' });
        uploadLogo.addEventListener('click', function () {
          openImageUpload({
            ownerType: 'survey',
            ownerId: editor.id,
            serial: serial,
            onInsert: function (image) {
              setTheme('logo_attachment_id', number(image && image.getAttribute('data-attachment-id'), 0));
              renderStylePage();
            }
          });
        });
        logoActions.appendChild(uploadLogo);
        var removeLogo = el('button', { class: 'button button--small button--danger', type: 'button', text: '移除 Logo' });
        removeLogo.disabled = logoId === 0;
        removeLogo.addEventListener('click', function () {
          setTheme('logo_attachment_id', 0);
          renderStylePage();
        });
        logoActions.appendChild(removeLogo);
        form.appendChild(logoActions);
      } else {
        form.appendChild(el('p', { class: 'field-hint', text: '上传自定义 Logo 属于高级功能，请联系平台管理员开通高级团队。' }));
      }

      var reset = el('button', { class: 'button button--ghost', type: 'button', text: '恢复统一样式' });
      reset.addEventListener('click', function () {
        confirmModal('恢复统一样式', '将清除当前问卷的独立样式，确定继续吗？', function () {
          editor.draft.settings.theme = {};
          markDirty();
          renderStylePage();
        }, true);
      });
      form.appendChild(el('div', { class: 'field-actions' }, reset));
      host.appendChild(form);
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
      wrapper.appendChild(el('p', {
        class: 'panel-note',
        text: '控制作答格式与必答校验，不影响考试得分；考试分值、标准答案与人工阅卷请在「考试判分」中设置。'
      }));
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
      var isExam = editor.draft.type === 'exam';
      var showQuota = !!QUOTA_TYPES[question.type];
      var showScore = !isExam;
      var hasOther = !!OTHER_TYPES[question.type];
      var columns = ['42px', '1fr'];
      if (showQuota) columns.push('62px');
      if (showScore) columns.push('58px');
      if (hasOther) columns.push('auto');
      columns.push('28px');
      var gridTemplate = columns.join(' ');
      var header = el('div', { class: 'option-row option-row--head' },
        el('span', { text: '代码' }),
        el('span', { text: '选项文字' }),
        showQuota ? el('span', { text: '名额' }) : null,
        showScore ? el('span', { text: '计分' }) : null,
        hasOther ? el('span', { text: '其他' }) : null,
        el('span')
      );
      header.style.gridTemplateColumns = gridTemplate;
      wrapper.appendChild(header);

      var list = el('div', { class: 'option-editor' });
      question.options.forEach(function (option, index) {
        var codeInput = el('input', { class: 'input', type: 'text', value: option.code });
        codeInput.addEventListener('input', function () { option.code = codeInput.value.toUpperCase().replace(/\s+/g, ''); markDirty(); renderCanvas(); });
        var labelInput = el('input', { class: 'input', type: 'text', value: option.label, placeholder: '选项文字' });
        labelInput.addEventListener('input', function () { option.label = labelInput.value; markDirty(); renderCanvas(); });
        var quotaInput = null;
        if (showQuota) {
          quotaInput = el('input', {
            class: 'input', type: 'number', min: '1', step: '1',
            value: option.quota === null || option.quota === undefined ? '' : option.quota,
            placeholder: '名额', title: '选项名额上限，留空表示不限'
          });
          quotaInput.addEventListener('input', function () {
            option.quota = quotaInput.value === '' ? null : number(quotaInput.value, 0);
            markDirty();
            renderCanvas();
          });
        }
        var scoreInput = null;
        if (showScore) {
          scoreInput = el('input', {
            class: 'input', type: 'number', step: 'any',
            value: option.score === null || option.score === undefined ? '' : option.score,
            placeholder: '计分', title: '选项分值（问卷计分，不参与考试判分）'
          });
          scoreInput.addEventListener('input', function () {
            option.score = scoreInput.value === '' ? null : number(scoreInput.value, 0);
            markDirty();
          });
        }
        var otherToggle = null;
        if (hasOther) {
          otherToggle = el('label', { class: 'option-flag', title: '勾选后答卷人选择该项时可自行填写文字' },
            el('input', { type: 'checkbox', checked: !!option.is_other, onchange: function () {
              option.is_other = this.checked;
              if (option.is_other && !toText(option.label).trim()) option.label = '其他（请填写）';
              markDirty();
              renderProperties();
              renderCanvas();
            } }),
            el('span', { text: '其他' })
          );
        }
        var remove = el('button', { class: 'icon-button', type: 'button', text: '×', title: '删除选项' });
        remove.addEventListener('click', function () {
          question.options.splice(index, 1);
          markDirty();
          renderProperties();
          renderCanvas();
        });
        var row = el('div', { class: 'option-row', title: optionQuotaText(option) },
          codeInput, labelInput, quotaInput, scoreInput, otherToggle, remove
        );
        row.style.gridTemplateColumns = gridTemplate;
        list.appendChild(row);
      });
      wrapper.appendChild(list);
      if (showScore) {
        wrapper.appendChild(el('p', {
          class: 'field-hint',
          text: '「计分」用于问卷/投票的答卷得分汇总（按所选选项累加），不参与考试判分。'
        }));
      }
      if (isExam) {
        wrapper.appendChild(el('p', {
          class: 'field-hint',
          text: '考试模式下选项分值不参与判分，题目分值、标准答案与人工阅卷请在「考试判分」中配置。'
        }));
      }
      if (showQuota) {
        wrapper.appendChild(el('p', {
          class: 'field-hint',
          text: '名额留空表示不限；设置后按提交顺序抢占名额，满额选项将不可选择，可在统计中查看剩余名额。'
        }));
      }
      var actions = el('div', { class: 'option-editor-actions' });
      var add = el('button', { class: 'button button--small', type: 'button', text: '+ 添加选项' });
      add.addEventListener('click', function () {
        question.options.push({
          code: nextOptionCode(question),
          label: '新选项',
          score: null,
          quota: null,
          sort_order: question.options.length,
          is_exclusive: false,
          is_other: false
        });
        markDirty();
        renderProperties();
        renderCanvas();
      });
      actions.appendChild(add);
      if (OTHER_TYPES[question.type]) {
        var addOther = el('button', { class: 'button button--small', type: 'button', text: '+ 添加其他选项' });
        addOther.addEventListener('click', function () {
          question.options.push({
            code: nextOptionCode(question),
            label: '其他（请填写）',
            score: null,
            quota: null,
            sort_order: question.options.length,
            is_exclusive: false,
            is_other: true
          });
          markDirty();
          renderProperties();
          renderCanvas();
        });
        actions.appendChild(addOther);
      }
      wrapper.appendChild(actions);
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
              block.appendChild(el('div', { class: 'preview-option', text: option.code + '. ' + option.label + (option.is_other ? '（可填写）' : '') + optionQuotaText(option) }));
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
      labels.forEach(function (label, index) {
        question.options.push({
          code: nextOptionCode(question),
          label: toText(label),
          score: null,
          quota: null,
          sort_order: index,
          is_exclusive: false,
          is_other: false
        });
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

  function shapeOf(type) {
    for (var i = 0; i < QUESTION_SHAPES.length; i += 1) {
      if (QUESTION_SHAPES[i].types[type]) return QUESTION_SHAPES[i].name;
    }
    return 'other';
  }

  function defaultOptionsForType(type) {
    if (!OPTION_TYPES[type]) return [];
    return ['选项一', '选项二', '选项三'].map(function (label, index) {
      return {
        code: String.fromCharCode(65 + index),
        label: label,
        score: null,
        quota: null,
        sort_order: index,
        is_exclusive: false,
        is_other: false
      };
    });
  }

  function clearLogicOptionActions(question) {
    var code = toText(question.code).toUpperCase();
    var logic = (state.editor && state.editor.draft && state.editor.draft.logic) || [];
    logic.forEach(function (rule) {
      if (!Array.isArray(rule.actions)) return;
      rule.actions = rule.actions.filter(function (action) {
        return toText(action.target_question_code).toUpperCase() !== code || !toText(action.target_option_code);
      });
    });
  }

  function convertQuestionType(question, nextType, previousType) {
    if (!nextType || nextType === previousType) return;
    var prevShape = shapeOf(previousType);
    var nextShape = shapeOf(nextType);
    var oldSettings = question.settings && typeof question.settings === 'object' ? question.settings : {};
    var nextSettings = {};

    ['sensitive', 'exam', 'validation_rules'].forEach(function (key) {
      if (oldSettings[key] !== undefined) nextSettings[key] = oldSettings[key];
    });
    if (prevShape === nextShape) {
      (SHAPE_SETTINGS[nextShape] || []).forEach(function (key) {
        if (oldSettings[key] !== undefined) nextSettings[key] = oldSettings[key];
      });
    } else {
      if (nextType === 'rating') {
        nextSettings.min = 1;
        nextSettings.max = 5;
        nextSettings.step = 1;
      } else if (nextType === 'number') {
        nextSettings.min = 0;
        nextSettings.max = 100;
      } else if (nextType === 'text') {
        nextSettings.maxlength = 200;
      } else if (nextType === 'textarea') {
        nextSettings.maxlength = 1000;
        nextSettings.rows = 4;
      }
    }
    if (nextSettings.exam && typeof nextSettings.exam === 'object') {
      if (!EXAM_OBJECTIVE_TYPES[nextType]) delete nextSettings.exam.answer;
      if (prevShape !== nextShape) delete nextSettings.exam.manual_grading;
    }
    question.settings = nextSettings;

    var previousUsesOptions = !!OPTION_TYPES[previousType];
    var nextUsesOptions = !!OPTION_TYPES[nextType];
    if (nextUsesOptions) {
      if (!previousUsesOptions || !Array.isArray(question.options) || !question.options.length) {
        question.options = defaultOptionsForType(nextType);
      }
    } else {
      if (previousUsesOptions) clearLogicOptionActions(question);
      question.options = [];
    }

    if (NON_ANSWER_TYPES[nextType]) question.required = false;
    else if (NON_ANSWER_TYPES[previousType]) question.required = true;

    question.type = nextType;
  }

  /* ---------- 统计 ---------- */

  var RESPONSE_FILTER_FIELDS = ['channel_id', 'date_from', 'date_to', 'region', 'status'];

  function defaultResponseFilters() {
    return { channel_id: '', date_from: '', date_to: '', region: '', status: '' };
  }

  function getResponseFilters(id) {
    var current = state.responseFilters[id];
    var result = defaultResponseFilters();
    if (!current || typeof current !== 'object') return result;
    RESPONSE_FILTER_FIELDS.forEach(function (key) { result[key] = toText(current[key]); });
    return result;
  }

  function setResponseFilters(id, filters) {
    var next = defaultResponseFilters();
    var source = filters || {};
    RESPONSE_FILTER_FIELDS.forEach(function (key) { next[key] = toText(source[key]); });
    state.responseFilters[id] = next;
    state.responsePages[id] = 1;
    return next;
  }

  function responseFilterQuery(id, page, perPage) {
    var filters = getResponseFilters(id);
    var params = new URLSearchParams();
    if (page !== undefined && page !== null) params.set('page', String(Math.max(1, number(page, 1))));
    if (perPage !== undefined && perPage !== null) params.set('per_page', String(Math.max(1, number(perPage, 20))));
    RESPONSE_FILTER_FIELDS.forEach(function (key) {
      if (filters[key] !== '') params.set(key, filters[key]);
    });
    return params.toString();
  }

  function responseFilterSummary(id) {
    var filters = getResponseFilters(id);
    var parts = [];
    if (filters.channel_id) parts.push('渠道：' + filters.channel_id);
    if (filters.date_from) parts.push('开始：' + filters.date_from);
    if (filters.date_to) parts.push('结束：' + filters.date_to);
    if (filters.region) parts.push('地区：' + filters.region);
    if (filters.status) parts.push('状态：' + filters.status);
    return parts.length ? parts.join('，') : '全部答卷';
  }

  function fetchSurveyChannels(id) {
    return api('/api/v1/surveys/' + id + '/channels').catch(function () { return []; });
  }

  function channelList(data) {
    if (Array.isArray(data)) return data;
    if (data && Array.isArray(data.items)) return data.items;
    if (data && Array.isArray(data.channels)) return data.channels;
    return [];
  }

  function channelValue(channel) {
    return toText(firstDefined(channel.id, channel.channel_id, channel.code));
  }

  function channelLabel(channel) {
    return toText(firstDefined(channel.name, channel.label, channel.code, channel.channel_id, channel.id)) || '未命名渠道';
  }

  function renderResponseFilters(id, channels, serial, content) {
    var filters = getResponseFilters(id);
    var channelSelect = el('select', { class: 'select' }, el('option', { value: '', text: '全部渠道' }));
    var hasSelectedChannel = false;
    channelList(channels).forEach(function (channel) {
      var value = channelValue(channel);
      if (!value) return;
      if (filters.channel_id === value) hasSelectedChannel = true;
      channelSelect.appendChild(el('option', {
        value: value,
        text: channelLabel(channel),
        selected: filters.channel_id === value
      }));
    });
    if (filters.channel_id && !hasSelectedChannel) {
      channelSelect.appendChild(el('option', { value: filters.channel_id, text: '渠道 ' + filters.channel_id, selected: true }));
    }
    if (filters.channel_id) channelSelect.value = filters.channel_id;
    var dateFrom = el('input', { class: 'input', type: 'date', value: filters.date_from });
    var dateTo = el('input', { class: 'input', type: 'date', value: filters.date_to });
    var region = el('input', { class: 'input', type: 'text', placeholder: '输入地区关键词', value: filters.region });
    var statusSelect = el('select', { class: 'select' },
      el('option', { value: '', text: '全部', selected: filters.status === '' }),
      el('option', { value: 'valid', text: '有效', selected: filters.status === 'valid' }),
      el('option', { value: 'invalid', text: '无效', selected: filters.status === 'invalid' })
    );
    statusSelect.value = filters.status;

    function apply() {
      if (dateFrom.value && dateTo.value && dateFrom.value > dateTo.value) {
        toast('开始日期不能晚于结束日期', 'warning');
        return;
      }
      setResponseFilters(id, {
        channel_id: channelSelect.value,
        date_from: dateFrom.value,
        date_to: dateTo.value,
        region: region.value.trim(),
        status: statusSelect.value
      });
      renderStats(content, id, serial);
    }

    var applyButton = el('button', { class: 'button button--small button--primary', type: 'button', text: '应用筛选', onclick: apply });
    var resetButton = el('button', {
      class: 'button button--small',
      type: 'button',
      text: '重置',
      onclick: function () {
        setResponseFilters(id, defaultResponseFilters());
        channelSelect.value = '';
        dateFrom.value = '';
        dateTo.value = '';
        region.value = '';
        statusSelect.value = '';
        renderStats(content, id, serial);
      }
    });
    return el('div', { class: 'toolbar response-filters' },
      el('div', { class: 'field' }, el('label', { text: '渠道' }), channelSelect),
      el('div', { class: 'field' }, el('label', { text: '开始日期' }), dateFrom),
      el('div', { class: 'field' }, el('label', { text: '结束日期' }), dateTo),
      el('div', { class: 'field field--grow' }, el('label', { text: '地区' }), region),
      el('div', { class: 'field' }, el('label', { text: '有效状态' }), statusSelect),
      el('div', { class: 'toolbar-actions' }, applyButton, resetButton)
    );
  }

  function renderStats(content, id, serial) {
    content.appendChild(loadingNode());
    var filterQuery = responseFilterQuery(id);
    var responseQuery = responseFilterQuery(id, 1, 20);
    Promise.all([
      api('/api/v1/surveys/' + id + '/stats' + (filterQuery ? '?' + filterQuery : '')),
      api('/api/v1/surveys/' + id),
      api('/api/v1/surveys/' + id + '/responses?' + responseQuery).catch(function () { return { items: [], total: 0, page: 1, per_page: 20 }; }),
      fetchSurveyChannels(id)
    ]).then(function (results) {
      if (serial !== state.routeSerial) return;
      clear(content);
      var stats = results[0] || {};
      var survey = results[1] || {};
      var responses = results[2] || {};
      var channels = results[3] || [];
      state.responsePages[id] = number(responses.page, 1);
      content.appendChild(el('div', { class: 'card' },
        el('div', { class: 'card-head' },
          el('div', {}, el('h2', { class: 'card-title', text: toText(survey.title) || '问卷统计' }), el('p', { class: 'card-subtitle', text: '统计口径以服务端聚合结果为准' })),
          el('div', { class: 'card-actions' },
            el('button', { class: 'button button--small', type: 'button', text: '导出', onclick: function () { openExportModal(id); } }),
            el('button', { class: 'button button--small', type: 'button', text: '返回列表', onclick: function () { navigate('#/surveys'); } })
          )
        )
      ));
      var overview = stats.overview || stats.counts || {};
      var totalValue = firstDefined(overview.response_count, overview.total, stats.response_count, stats.total, responses.total);
      var validValue = firstDefined(overview.valid, overview.response_count, stats.valid, stats.response_count, totalValue);
      var avgDurationValue = firstDefined(overview.avg_duration_sec, overview.avg_duration, stats.avg_duration_sec, stats.avg_duration);
      var cards = el('div', { class: 'stat-grid' });
      [
        { label: '总答卷', value: totalValue },
        { label: '有效答卷', value: validValue },
        { label: '完成率', value: firstDefined(overview.completion_rate, stats.completion_rate, 0), suffix: '%' },
        { label: '平均用时', value: avgDurationValue, suffix: '秒' }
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
      responseHost.appendChild(renderResponseFilters(id, channels, serial, content));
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
        var quotaText = option.quota ? '（配额 ' + option.quota + '，剩余 ' + option.quota_remaining + '）' : '';
        block.appendChild(el('div', { class: 'stat-bar-row' },
          el('span', { class: 'label', text: option.label }),
          el('div', { class: 'stat-bar-track' }, fill),
          el('span', { class: 'value', text: option.count + ' / ' + Math.round((option.count / max) * 100) + '%' + quotaText })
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
            count: number(option.count !== undefined ? option.count : (option.value !== undefined ? option.value : option.cnt), 0),
            quota: option.quota === undefined || option.quota === null ? null : number(option.quota, 0),
            quota_remaining: option.quota_remaining === undefined || option.quota_remaining === null
              ? null : number(option.quota_remaining, 0)
          };
        })
      };
    });
  }

  function answerValueText(answer) {
    var value = answer && answer.answer_text;
    if (value !== undefined && value !== null && value !== '') return toText(value);
    var json = answer && answer.answer_json;
    if (typeof json === 'string') {
      try { json = JSON.parse(json); } catch (error) { json = {}; }
    }
    if (json && typeof json === 'object') {
      if (json.text !== undefined) return toText(json.text);
      if (json.plain !== undefined) return toText(json.plain);
      if (json.option_code !== undefined) return toText(json.option_code);
      if (Array.isArray(json.option_codes)) return json.option_codes.map(toText).join('、');
      if (Array.isArray(json.rows)) return JSON.stringify(json.rows);
      if (Array.isArray(json.items)) return JSON.stringify(json.items);
      if (Array.isArray(json.attachment_ids)) return json.attachment_ids.map(toText).join('、');
      if (Array.isArray(json.files)) return JSON.stringify(json.files);
    }
    return '—';
  }

  function openResponseDetail(item) {
    var answers = Array.isArray(item && item.answers) ? item.answers : [];
    var body = el('div', { class: 'modal-form' });
    var meta = [
      '答卷 #' + (item.id || item.record_id || '—'),
      '状态：' + toText(item.status || 'valid'),
      '提交时间：' + formatDate(item.submitted_at || item.created_at)
    ];
    if (number(item.duration_sec, 0) > 0) meta.push('用时：' + number(item.duration_sec, 0) + ' 秒');
    if (responseHasExamInfo(item)) {
      meta.push('成绩：' + responseScoreText(item));
      meta.push('阅卷：' + responseGradingText(item));
    }
    body.appendChild(el('p', { class: 'muted', text: meta.join(' · ') }));
    if (!answers.length) {
      body.appendChild(el('div', { class: 'empty', text: '该答卷没有答案记录' }));
    } else {
      answers.forEach(function (answer) {
        var label = toText(answer.title || answer.question_code || '题目');
        var code = toText(answer.question_code);
        if (code && label !== code) label = code + ' · ' + label;
        body.appendChild(el('div', { class: 'field' },
          el('label', { text: label }),
          el('div', { class: 'response-answer-value', text: answerValueText(answer) })
        ));
      });
    }
    openModal({
      title: '答卷明细',
      wide: true,
      body: body,
      actions: [{ label: '关闭', onClick: function (close) { close(); } }]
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
    headerCells.push(el('th', { text: '操作' }));
    table.appendChild(el('thead', {}, el('tr', {}, headerCells)));
    if (!items.length) {
      tbody.appendChild(el('tr', {}, el('td', { colspan: hasExamInfo ? '7' : '5' }, el('div', { class: 'empty', text: '暂无答卷明细' }))));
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
      var detailButton = el('button', {
        class: 'button button--small button--ghost', type: 'button', text: '查看'
      });
      detailButton.addEventListener('click', function (event) {
        if (event && event.stopPropagation) event.stopPropagation();
        openResponseDetail(item);
      });
      cells.push(el('td', {}, detailButton));
      var row = el('tr', { class: 'response-row', title: '点击查看该答卷明细' }, cells);
      row.addEventListener('click', function () { openResponseDetail(item); });
      tbody.appendChild(row);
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
    api('/api/v1/surveys/' + id + '/responses?' + responseFilterQuery(id, page, 20)).then(function (data) {
      if (serial !== state.routeSerial) return;
      state.responsePages[id] = number(data && data.page, page);
      clear(host);
      host.appendChild(renderResponses(id, data || {}, serial));
    }).catch(function (error) { showError(error); });
  }

  function openExportModal(id) {
    var formatSelect = el('select', { class: 'select' },
      el('option', { value: 'csv', text: 'CSV（.csv）' }),
      el('option', { value: 'xls', text: 'Excel（.xls）' }),
      el('option', { value: 'doc', text: 'Word（.doc）' })
    );
    var modeSelect = el('select', { class: 'select' },
      el('option', { value: 'masked', text: '脱敏导出' }),
      el('option', { value: 'full', text: '完整导出（需权限）' })
    );
    var errorNode = el('div', { class: 'form-error' });
    var statusNode = el('p', { class: 'export-status', text: '任务提交后将自动下载，请勿关闭页面。' });
    var body = el('div', { class: 'modal-form' },
      el('div', { class: 'field' }, el('label', { text: '导出格式' }), formatSelect),
      el('div', { class: 'field' },
        el('label', { text: '导出模式' }),
        modeSelect,
        el('span', { class: 'field-hint', text: '完整导出会包含敏感字段原文，需具备相应权限。' })
      ),
      el('div', { class: 'export-summary', text: '导出范围：' + responseFilterSummary(id) }),
      statusNode,
      errorNode
    );
    openModal({
      title: '导出答卷',
      body: body,
      cancelText: '取消',
      confirmText: '开始导出',
      onConfirm: function (close) {
        clear(errorNode);
        var format = formatSelect.value;
        var mode = modeSelect.value;
        statusNode.textContent = '正在创建导出任务…';
        return api('/api/v1/surveys/' + id + '/exports', {
          method: 'POST',
          body: {
            format: format,
            mode: mode,
            filters: getResponseFilters(id)
          }
        }).then(function (job) {
          if (!job || !toText(job.job_id)) throw new Error('导出任务创建失败，请稍后重试');
          statusNode.textContent = '导出任务已创建，正在生成文件…';
          return pollExportJob(job.job_id, statusNode, 0);
        }).then(function (job) {
          statusNode.textContent = '文件已生成，正在获取下载链接…';
          return resolveExportUrl(job).then(function (url) {
            return triggerDownload(url, exportFileName(job, format)).then(function () {
              statusNode.textContent = '导出完成，已开始下载。';
              toast('导出完成', 'success');
              close();
            });
          });
        }).catch(function (error) {
          var message = exportErrorMessage(error, mode);
          statusNode.textContent = '导出失败';
          showError({ message: message }, errorNode);
          return false;
        });
      }
    });
  }

  function exportErrorMessage(error, mode) {
    var detail = errorMessage(error);
    if (mode === 'full' && ((error && error.status === 403) || /权限|forbidden|denied|not allowed|unauthorized|不允许|无权/i.test(detail))) {
      return '完整导出被拒绝：' + detail + '。请确认您具备完整数据导出权限，或改用脱敏导出。';
    }
    return '导出失败：' + detail;
  }

  function isExportDoneStatus(status) {
    return status === 'completed' || status === 'success' || status === 'succeeded' || status === 'done' || status === 'finished';
  }

  function isExportFailedStatus(status) {
    return status === 'failed' || status === 'error' || status === 'cancelled' || status === 'canceled';
  }

  function pollExportJob(jobId, statusNode, attempt) {
    if (attempt >= 60) return Promise.reject(new Error('导出任务超时，请稍后重试'));
    return api('/api/v1/exports/' + encodeURIComponent(jobId)).then(function (job) {
      job = job || {};
      var status = toText(job.status).toLowerCase();
      if (statusNode && status) statusNode.textContent = '导出任务处理中（' + status + '）…';
      if (isExportFailedStatus(status)) throw new Error(toText(job.error_msg) || '导出任务失败');
      if (isExportDoneStatus(status)) return job;
      return new Promise(function (resolve, reject) {
        window.setTimeout(function () {
          pollExportJob(jobId, statusNode, attempt + 1).then(resolve, reject);
        }, 1200);
      });
    });
  }

  function resolveExportUrl(job) {
    var attachmentId = toText(job.attachment_id);
    if (attachmentId) {
      return api('/api/v1/attachments/' + encodeURIComponent(attachmentId) + '/signed-url').then(function (data) {
        return toText(data && data.url) || toText(job.download_url);
      });
    }
    return Promise.resolve(toText(job.download_url));
  }

  function exportFileName(job, fallbackFormat) {
    var formats = { csv: 1, xls: 1, doc: 1 };
    var format = toText(job && job.format) || fallbackFormat || 'csv';
    if (!formats[format]) format = 'csv';
    return 'survey-export-' + Date.now() + '.' + format;
  }

  function triggerDownload(url, filename) {
    var safeUrl = safeLink(url);
    if (!safeUrl) return Promise.reject(new Error('下载链接无效，请稍后重试'));
    return new Promise(function (resolve) {
      var link = el('a', { href: safeUrl, download: filename || 'export' });
      link.style.display = 'none';
      document.body.appendChild(link);
      link.click();
      window.setTimeout(function () {
        if (link.parentNode) link.parentNode.removeChild(link);
        resolve();
      }, 0);
    });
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
    if (!isAdvancedTeam(state.team)) {
      content.appendChild(el('div', { class: 'empty' },
        el('strong', { text: '考试模式未启用' }),
        el('p', { text: '考试属于高级功能，请联系平台管理员在租户中心为当前团队开通高级功能。' })
      ));
      return;
    }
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
    [['pending', '待审批'], ['approved', '已通过'], ['rejected', '已驳回'], ['withdrawn', '已撤回'], ['all', '全部']].forEach(function (pair) {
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
      var thead = el('thead');
      var headerRow = el('tr');
      ['问卷', '状态', '申请人', '审批人', '提交时间', '意见/原因', '操作'].forEach(function (label) {
        headerRow.appendChild(el('th', { text: label }));
      });
      thead.appendChild(headerRow);
      table.appendChild(thead);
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
          el('td', { text: toText(item.applicant_name || item.requester_name || item.creator_name || item.applicant || '—') }),
          el('td', { text: toText(item.approver_name || '—') }),
          el('td', { class: 'muted', text: formatDate(item.submitted_at || item.created_at) + (item.decided_at ? ' / ' + formatDate(item.decided_at) : '') }),
          el('td', { text: toText(item.comment || '—') }),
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

  /* ---------- 开放平台 ---------- */

  function renderOpenPlatform(content, serial) {
    var tabs = el('div', { class: 'toolbar' });
    var host = el('div');
    var tabButtons = {};
    [
      { key: 'tokens', label: 'API Token' },
      { key: 'endpoints', label: 'Webhook 端点' },
      { key: 'deliveries', label: '投递日志' }
    ].forEach(function (tab) {
      var button = el('button', { type: 'button', class: 'button button--small', text: tab.label });
      button.addEventListener('click', function () {
        state.openPlatformTab = tab.key;
        drawTabs();
        load();
      });
      tabButtons[tab.key] = button;
      tabs.appendChild(button);
    });
    content.appendChild(tabs);
    content.appendChild(host);

    function drawTabs() {
      Object.keys(tabButtons).forEach(function (key) {
        tabButtons[key].className = 'button button--small' + (state.openPlatformTab === key ? ' button--primary' : '');
      });
    }

    function load() {
      drawTabs();
      if (state.openPlatformTab === 'tokens') renderTokens();
      else if (state.openPlatformTab === 'endpoints') renderEndpoints();
      else renderDeliveries();
    }

    function renderTokens() {
      clear(host);
      host.appendChild(loadingNode());
      api('/api/v1/open-platform/tokens').then(function (data) {
        if (serial !== state.routeSerial) return;
        clear(host);
        var items = Array.isArray(data) ? data : [];
        var toolbar = el('div', { class: 'toolbar' });
        toolbar.appendChild(el('div', { class: 'toolbar-actions' },
          el('button', { class: 'button button--primary', type: 'button', text: '+ 创建 Token', onclick: openTokenForm })
        ));
        host.appendChild(toolbar);
        var wrapper = el('div', { class: 'card' });
        if (!items.length) {
          wrapper.appendChild(el('div', { class: 'empty', text: '暂无 API Token' }));
          host.appendChild(wrapper);
          return;
        }
        var table = el('table');
        var thead = el('tr');
        ['名称', '指纹', '权限', '有效期', '最近使用', '状态', '操作'].forEach(function (label) {
          thead.appendChild(el('th', { text: label }));
        });
        var head = el('thead');
        head.appendChild(thead);
        table.appendChild(head);
        var tbody = el('tbody');
        items.forEach(function (item) {
          var actions = el('div', { class: 'cell-actions' });
          actions.appendChild(el('button', {
            class: 'button button--small button--danger',
            type: 'button',
            text: '停用',
            onclick: function () {
              confirmModal('停用 Token', '确定停用该 Token 吗？停用后立即失效。', function () {
                return api('/api/v1/open-platform/tokens/' + item.id, { method: 'DELETE' }).then(function () {
                  toast('已停用 Token', 'success');
                  renderTokens();
                });
              });
            }
          }));
          tbody.appendChild(el('tr', {},
            el('td', {}, el('strong', { text: toText(item.name) || '未命名' })),
            el('td', { class: 'muted', text: toText(item.fingerprint) }),
            el('td', { text: (item.scopes || []).join(', ') || '—' }),
            el('td', { text: item.expired_at ? formatDate(item.expired_at) : '长期有效' }),
            el('td', { class: 'muted', text: formatDate(item.last_used_at) }),
            el('td', {}, el('span', { class: 'badge badge--' + (item.active ? 'published' : 'draft'), text: item.active ? '启用' : '已停用' })),
            el('td', {}, actions)
          ));
        });
        table.appendChild(tbody);
        wrapper.appendChild(el('div', { class: 'table-wrap' }, table));
        host.appendChild(wrapper);
      }).catch(function (error) {
        if (serial !== state.routeSerial) return;
        clear(host);
        host.appendChild(pageError(error, renderTokens));
      });
    }

    function openTokenForm() {
      var name = el('input', { class: 'input', placeholder: '例如 数据分析系统' });
      var days = el('input', { class: 'input', type: 'number', min: '1', max: '365', placeholder: '留空表示长期有效' });
      var scopeBoxes = {};
      var scopeFields = el('div', { class: 'check-grid' });
      [
        { value: 'surveys:read', label: ' surveys:read · 问卷列表' },
        { value: 'stats:read', label: ' stats:read · 问卷统计' },
        { value: 'responses:read', label: ' responses:read · 答卷明细' }
      ].forEach(function (scope) {
        var box = el('input', { type: 'checkbox', value: scope.value });
        if (scope.value === 'surveys:read') box.checked = true;
        scopeBoxes[scope.value] = box;
        scopeFields.appendChild(el('label', { class: 'check-label' }, box, el('span', { text: scope.label })));
      });
      var errorNode = el('div', { class: 'form-error' });
      var body = el('div', { class: 'modal-form' },
        el('div', { class: 'field' }, el('label', { text: '名称' }), name),
        el('div', { class: 'field' }, el('label', { text: '权限范围' }), scopeFields),
        el('div', { class: 'field' }, el('label', { text: '有效期（天）' }), days),
        errorNode
      );
      openModal({
        title: '创建 API Token',
        body: body,
        confirmText: '创建',
        onConfirm: function () {
          clear(errorNode);
          if (!name.value.trim()) {
            errorNode.appendChild(el('div', { class: 'form-error', text: '名称不能为空' }));
            return false;
          }
          var scopes = Object.keys(scopeBoxes).filter(function (key) { return scopeBoxes[key].checked; });
          if (!scopes.length) {
            errorNode.appendChild(el('div', { class: 'form-error', text: '至少选择一个权限' }));
            return false;
          }
          var payload = { name: name.value.trim(), scopes: scopes };
          if (days.value.trim() !== '') payload.expires_in_days = Number(days.value);
          return api('/api/v1/open-platform/tokens', { method: 'POST', body: payload }).then(function (data) {
            toast('Token 已创建', 'success');
            showToken(data && data.token ? data.token : '');
            renderTokens();
          });
        }
      });
    }

    function showToken(token) {
      var code = el('div', { class: 'token-secret', text: token || '—' });
      openModal({
        title: '请保存 API Token',
        body: el('div', { class: 'modal-form' },
          el('p', { class: 'muted', text: 'Token 仅显示一次，请立即复制并妥善保存。' }),
          code
        ),
        actions: [
          {
            label: '复制',
            className: 'button',
            closeOnClick: false,
            onClick: function () { copyText(token); return false; }
          },
          { label: '我已保存', className: 'button button--primary' }
        ]
      });
    }

    function renderEndpoints() {
      clear(host);
      host.appendChild(loadingNode());
      api('/api/v1/open-platform/endpoints').then(function (data) {
        if (serial !== state.routeSerial) return;
        clear(host);
        var items = Array.isArray(data) ? data : [];
        var toolbar = el('div', { class: 'toolbar' });
        toolbar.appendChild(el('div', { class: 'toolbar-actions' },
          el('button', { class: 'button button--primary', type: 'button', text: '+ 新建端点', onclick: function () { openEndpointForm(null); } })
        ));
        host.appendChild(toolbar);
        var wrapper = el('div', { class: 'card' });
        if (!items.length) {
          wrapper.appendChild(el('div', { class: 'empty', text: '暂无 Webhook 端点' }));
          host.appendChild(wrapper);
          return;
        }
        var table = el('table');
        var headRow = el('tr');
        ['名称', '地址', '订阅事件', '状态', '操作'].forEach(function (label) {
          headRow.appendChild(el('th', { text: label }));
        });
        var head = el('thead');
        head.appendChild(headRow);
        table.appendChild(head);
        var tbody = el('tbody');
        items.forEach(function (item) {
          var actions = el('div', { class: 'cell-actions' });
          actions.appendChild(el('button', {
            class: 'button button--small', type: 'button', text: '编辑',
            onclick: function () { openEndpointForm(item); }
          }));
          actions.appendChild(el('button', {
            class: 'button button--small button--danger', type: 'button', text: '停用',
            onclick: function () {
              confirmModal('停用端点', '确定停用该端点吗？', function () {
                return api('/api/v1/open-platform/endpoints/' + item.id, { method: 'DELETE' }).then(function () {
                  toast('已停用端点', 'success');
                  renderEndpoints();
                });
              });
            }
          }));
          tbody.appendChild(el('tr', {},
            el('td', {}, el('strong', { text: toText(item.name) || '未命名' })),
            el('td', { class: 'muted', text: toText(item.url) }),
            el('td', { text: (item.events || []).join(', ') || '—' }),
            el('td', {}, el('span', { class: 'badge badge--' + (Number(item.status) === 1 ? 'published' : 'draft'), text: Number(item.status) === 1 ? '启用' : '已停用' })),
            el('td', {}, actions)
          ));
        });
        table.appendChild(tbody);
        wrapper.appendChild(el('div', { class: 'table-wrap' }, table));
        host.appendChild(wrapper);
      }).catch(function (error) {
        if (serial !== state.routeSerial) return;
        clear(host);
        host.appendChild(pageError(error, renderEndpoints));
      });
    }

    function openEndpointForm(item) {
      var name = el('input', { class: 'input', value: item ? item.name : '', placeholder: '端点名称' });
      var url = el('input', { class: 'input', value: item ? item.url : '', placeholder: 'https://example.com/webhook' });
      var secret = el('input', { class: 'input', type: 'password', placeholder: item ? '留空保持不变' : '用于 HMAC-SHA256 签名' });
      var status = el('select', { class: 'select' });
      [[1, '启用'], [0, '停用']].forEach(function (pair) {
        var option = el('option', { value: String(pair[0]), text: pair[1] });
        if (item && Number(item.status) === pair[0]) option.selected = true;
        status.appendChild(option);
      });
      var eventBoxes = {};
      var selected = item && Array.isArray(item.events) ? item.events : [];
      var eventFields = el('div', { class: 'check-grid' });
      [
        'survey.published', 'approval.approved', 'approval.rejected', 'answer.submitted'
      ].forEach(function (event) {
        var box = el('input', { type: 'checkbox', value: event });
        box.checked = selected.indexOf(event) >= 0;
        eventBoxes[event] = box;
        eventFields.appendChild(el('label', { class: 'check-label' }, box, el('span', { text: event })));
      });
      var errorNode = el('div', { class: 'form-error' });
      var body = el('div', { class: 'modal-form' },
        el('div', { class: 'field' }, el('label', { text: '名称' }), name),
        el('div', { class: 'field' }, el('label', { text: '地址' }), url),
        el('div', { class: 'field' }, el('label', { text: 'Secret' }), secret),
        el('div', { class: 'field' }, el('label', { text: '订阅事件' }), eventFields),
        el('div', { class: 'field' }, el('label', { text: '状态' }), status),
        errorNode
      );
      openModal({
        title: item ? '编辑 Webhook 端点' : '新建 Webhook 端点',
        body: body,
        confirmText: item ? '保存' : '创建',
        onConfirm: function () {
          clear(errorNode);
          if (!name.value.trim() || !url.value.trim()) {
            errorNode.appendChild(el('div', { class: 'form-error', text: '名称和地址不能为空' }));
            return false;
          }
          var events = Object.keys(eventBoxes).filter(function (key) { return eventBoxes[key].checked; });
          if (!events.length) {
            errorNode.appendChild(el('div', { class: 'form-error', text: '至少选择一个事件' }));
            return false;
          }
          var payload = { name: name.value.trim(), url: url.value.trim(), events: events, status: Number(status.value) };
          if (secret.value !== '') payload.secret = secret.value;
          var path = item ? '/api/v1/open-platform/endpoints/' + item.id : '/api/v1/open-platform/endpoints';
          return api(path, { method: item ? 'PUT' : 'POST', body: payload }).then(function () {
            toast(item ? '端点已保存' : '端点已创建', 'success');
            renderEndpoints();
          });
        }
      });
    }

    function renderDeliveries() {
      clear(host);
      host.appendChild(loadingNode());
      api('/api/v1/open-platform/deliveries').then(function (data) {
        if (serial !== state.routeSerial) return;
        clear(host);
        var items = Array.isArray(data) ? data : [];
        var wrapper = el('div', { class: 'card' });
        if (!items.length) {
          wrapper.appendChild(el('div', { class: 'empty', text: '暂无投递记录' }));
          host.appendChild(wrapper);
          return;
        }
        var table = el('table');
        var headRow = el('tr');
        ['ID', '端点', '事件', '状态', '响应码', '尝试', '时间', '错误'].forEach(function (label) {
          headRow.appendChild(el('th', { text: label }));
        });
        var head = el('thead');
        head.appendChild(headRow);
        table.appendChild(head);
        var tbody = el('tbody');
        var labels = { pending: '待投递', success: '成功', failed: '失败' };
        items.forEach(function (item) {
          tbody.appendChild(el('tr', {},
            el('td', { text: String(item.id) }),
            el('td', { text: toText(item.endpoint_name) || '端点 ' + item.endpoint_id }),
            el('td', { text: toText(item.event) }),
            el('td', {}, el('span', { class: 'badge badge--' + (item.status === 'success' ? 'published' : 'draft'), text: labels[item.status] || item.status })),
            el('td', { text: item.response_code ? String(item.response_code) : '—' }),
            el('td', { text: String(number(item.attempts, 0)) }),
            el('td', { class: 'muted', text: formatDate(item.created_at) }),
            el('td', { class: 'muted', text: toText(item.error_msg) || '—' })
          ));
        });
        table.appendChild(tbody);
        wrapper.appendChild(el('div', { class: 'table-wrap' }, table));
        host.appendChild(wrapper);
      }).catch(function (error) {
        if (serial !== state.routeSerial) return;
        clear(host);
        host.appendChild(pageError(error, renderDeliveries));
      });
    }

    load();
  }

  /* ---------- 企微投放 ---------- */

  function renderWecom(content, serial) {
    if (!isAdvancedTeam(state.team)) {
      content.appendChild(el('div', { class: 'empty' },
        el('strong', { text: '企业微信功能未启用' }),
        el('p', { text: '请联系平台管理员在租户中心的高级功能中为当前团队开通高级功能。' })
      ));
      return;
    }
    var tabs = el('div', { class: 'toolbar' });
    var host = el('div');
    var tabButtons = {};
    [
      { key: 'config', label: '应用配置' },
      { key: 'directory', label: '通讯录与成员' },
      { key: 'messages', label: '投放与通知' }
    ].forEach(function (tab) {
      var button = el('button', { type: 'button', class: 'button button--small', text: tab.label });
      button.addEventListener('click', function () {
        state.wecomTab = tab.key;
        load();
      });
      tabButtons[tab.key] = button;
      tabs.appendChild(button);
    });
    content.appendChild(tabs);
    content.appendChild(host);

    function drawTabs() {
      Object.keys(tabButtons).forEach(function (key) {
        tabButtons[key].className = 'button button--small' + (state.wecomTab === key ? ' button--primary' : '');
      });
    }

    function load() {
      drawTabs();
      if (state.wecomTab === 'config') renderConfig();
      else if (state.wecomTab === 'directory') renderDirectory();
      else renderMessages();
    }

    function renderConfig() {
      clear(host);
      host.appendChild(loadingNode());
      api('/api/v1/wecom/config').then(function (data) {
        if (serial !== state.routeSerial) return;
        clear(host);
        var current = data || {};
        var corpId = el('input', { class: 'input', value: toText(current.corp_id), placeholder: 'ww1234567890abcdef' });
        var corpName = el('input', { class: 'input', value: toText(current.corp_name), placeholder: '企业名称（选填）' });
        var agentId = el('input', { class: 'input', value: toText(current.agent_id), placeholder: '应用 AgentID' });
        var secret = el('input', { class: 'input', type: 'password', placeholder: current.secret_configured ? '已配置，留空保持不变' : '应用 Secret' });
        var callbackUrl = toText(current.callback_url || current.redirect_uri);
        var callbackField = el('div', { class: 'cell-actions' },
          el('input', { class: 'input', value: callbackUrl, disabled: true }),
          el('button', {
            class: 'button button--small',
            type: 'button',
            text: '复制',
            onclick: function () { return copyText(callbackUrl); }
          })
        );
        var status = el('select', { class: 'select' });
        [[1, '启用'], [0, '停用']].forEach(function (pair) {
          var option = el('option', { value: String(pair[0]), text: pair[1] });
          if (Number(current.status) === pair[0]) option.selected = true;
          status.appendChild(option);
        });
        var syncEnabled = el('select', { class: 'select' });
        [[0, '关闭通讯录同步'], [1, '开启通讯录同步']].forEach(function (pair) {
          var option = el('option', { value: String(pair[0]), text: pair[1] });
          if (Number(current.sync_enabled) === pair[0]) option.selected = true;
          syncEnabled.appendChild(option);
        });
        var errorNode = el('div', { class: 'form-error' });
        var save = el('button', { class: 'button button--primary', type: 'button', text: '保存配置' });
        save.addEventListener('click', function () {
          clear(errorNode);
          if (!corpId.value.trim()) {
            errorNode.appendChild(el('div', { class: 'form-error', text: '企业 ID 不能为空' }));
            return;
          }
          var payload = {
            corp_id: corpId.value.trim(),
            corp_name: corpName.value.trim(),
            agent_id: agentId.value.trim(),
            status: Number(status.value),
            sync_enabled: Number(syncEnabled.value)
          };
          if (secret.value !== '') payload.secret = secret.value;
          api('/api/v1/wecom/config', { method: 'PUT', body: payload }).then(function () {
            toast('企微配置已保存', 'success');
            renderConfig();
          }).catch(function (error) {
            clear(errorNode);
            errorNode.appendChild(el('div', { class: 'form-error', text: errorMessage(error) }));
          });
        });
        var card = el('section', { class: 'card' },
          el('div', { class: 'card-head' }, el('h2', { class: 'card-title', text: '企业微信应用' }),
            el('span', { class: 'muted', text: current.last_sync_at ? '最近同步 ' + formatDate(current.last_sync_at) : '尚未同步通讯录' })),
          el('div', { class: 'card-body' },
            el('div', { class: 'form-grid' },
              el('div', { class: 'field' }, el('label', { text: '企业 ID' }), corpId),
              el('div', { class: 'field' }, el('label', { text: '企业名称' }), corpName),
              el('div', { class: 'field' }, el('label', { text: 'AgentID' }), agentId),
              el('div', { class: 'field' }, el('label', { text: '应用 Secret' }), secret),
              el('div', { class: 'field field--grow' }, el('label', { text: '固定回调地址（含团队 ID）' }), callbackField),
              el('div', { class: 'field' }, el('label', { text: '状态' }), status),
              el('div', { class: 'field' }, el('label', { text: '通讯录同步' }), syncEnabled)
            ),
            errorNode,
            el('div', { class: 'toolbar-actions' }, save)
          )
        );
        host.appendChild(card);
      }).catch(function (error) {
        if (serial !== state.routeSerial) return;
        clear(host);
        host.appendChild(pageError(error, renderConfig));
      });
    }

    function renderDirectory() {
      clear(host);
      host.appendChild(loadingNode());
      Promise.all([api('/api/v1/wecom/departments'), api('/api/v1/wecom/members')]).then(function (results) {
        if (serial !== state.routeSerial) return;
        clear(host);
        var departments = Array.isArray(results[0]) ? results[0] : [];
        var members = Array.isArray(results[1]) ? results[1] : [];
        var toolbar = el('div', { class: 'toolbar' });
        toolbar.appendChild(el('button', {
          class: 'button button--primary', type: 'button', text: '导入通讯录快照',
          onclick: openImportModal
        }));
        toolbar.appendChild(el('button', {
          class: 'button', type: 'button', text: '绑定成员',
          onclick: openBindModal
        }));
        host.appendChild(toolbar);
        host.appendChild(simpleTable('部门', ['部门名称', '外部 ID', '上级 ID', '同步时间'], departments.map(function (item) {
          return [toText(item.name), toText(item.external_dept_id), toText(item.parent_external_id) || '—', formatDate(item.synced_at)];
        }), '暂无部门数据'));
        host.appendChild(simpleTable('企微成员', ['平台用户', '企微 UserID', '状态', '绑定时间'], members.map(function (item) {
          return [
            toText(item.real_name || item.username) || ('用户 ' + item.user_id),
            toText(item.wechat_userid),
            Number(item.status) === 1 ? '已绑定' : '已解绑',
            formatDate(item.bound_at)
          ];
        }), '暂无成员绑定'));
      }).catch(function (error) {
        if (serial !== state.routeSerial) return;
        clear(host);
        host.appendChild(pageError(error, renderDirectory));
      });
    }

    function simpleTable(title, headers, rows, emptyText) {
      var card = el('section', { class: 'card' },
        el('div', { class: 'card-head' }, el('h2', { class: 'card-title', text: title }))
      );
      if (!rows.length) {
        card.appendChild(el('div', { class: 'empty', text: emptyText }));
        return card;
      }
      var table = el('table');
      var head = el('thead');
      var headRow = el('tr');
      headers.forEach(function (label) { headRow.appendChild(el('th', { text: label })); });
      head.appendChild(headRow);
      table.appendChild(head);
      var tbody = el('tbody');
      rows.forEach(function (row) {
        var tr = el('tr');
        row.forEach(function (cell) { tr.appendChild(el('td', { text: String(cell === undefined || cell === null ? '—' : cell) })); });
        tbody.appendChild(tr);
      });
      table.appendChild(tbody);
      card.appendChild(el('div', { class: 'table-wrap', style: { border: '0' } }, table));
      return card;
    }

    function openImportModal() {
      var input = el('textarea', {
        class: 'textarea',
        placeholder: '{"departments":[{"external_dept_id":"1","name":"研发部"}],"members":[{"external_dept_id":"1","wechat_userid":"zhangsan","user_id":1}]}'
      });
      input.rows = 12;
      var errorNode = el('div', { class: 'form-error' });
      openModal({
        title: '导入通讯录快照',
        body: el('div', { class: 'modal-form' },
          el('p', { class: 'muted', text: '粘贴企微通讯录快照 JSON，包含 departments 与 members 数组。' }),
          input,
          errorNode
        ),
        confirmText: '导入',
        onConfirm: function () {
          clear(errorNode);
          var payload;
          try {
            payload = JSON.parse(input.value);
          } catch (error) {
            errorNode.appendChild(el('div', { class: 'form-error', text: 'JSON 格式不正确' }));
            return false;
          }
          return api('/api/v1/wecom/departments/import', { method: 'POST', body: payload }).then(function (data) {
            toast('已导入 ' + number(data && data.departments, 0) + ' 个部门、' + number(data && data.members, 0) + ' 名成员', 'success');
            renderDirectory();
          }).catch(function (error) {
            clear(errorNode);
            errorNode.appendChild(el('div', { class: 'form-error', text: errorMessage(error) }));
            return false;
          });
        }
      });
    }

    function openBindModal() {
      var userId = el('input', { class: 'input', type: 'number', min: '1', placeholder: '平台用户 ID' });
      var wechatUserId = el('input', { class: 'input', placeholder: '企微成员 UserID' });
      var unionid = el('input', { class: 'input', placeholder: 'UnionID（选填）' });
      var errorNode = el('div', { class: 'form-error' });
      openModal({
        title: '绑定企微成员',
        body: el('div', { class: 'modal-form' },
          el('div', { class: 'field' }, el('label', { text: '平台用户 ID' }), userId),
          el('div', { class: 'field' }, el('label', { text: '企微 UserID' }), wechatUserId),
          el('div', { class: 'field' }, el('label', { text: 'UnionID' }), unionid),
          errorNode
        ),
        confirmText: '绑定',
        onConfirm: function () {
          clear(errorNode);
          if (Number(userId.value) <= 0 || !wechatUserId.value.trim()) {
            errorNode.appendChild(el('div', { class: 'form-error', text: '请填写平台用户 ID 与企微 UserID' }));
            return false;
          }
          var payload = { user_id: Number(userId.value), wechat_userid: wechatUserId.value.trim() };
          if (unionid.value.trim() !== '') payload.unionid = unionid.value.trim();
          return api('/api/v1/wecom/members', { method: 'POST', body: payload }).then(function () {
            toast('成员已绑定', 'success');
            renderDirectory();
          }).catch(function (error) {
            clear(errorNode);
            errorNode.appendChild(el('div', { class: 'form-error', text: errorMessage(error) }));
            return false;
          });
        }
      });
    }

    function renderMessages() {
      clear(host);
      host.appendChild(loadingNode());
      Promise.all([
        api('/api/v1/surveys?per_page=100'),
        api('/api/v1/wecom/departments'),
        api('/api/v1/wecom/messages')
      ]).then(function (results) {
        if (serial !== state.routeSerial) return;
        clear(host);
        var surveyData = results[0];
        var surveys = Array.isArray(surveyData) ? surveyData : (surveyData && Array.isArray(surveyData.items) ? surveyData.items : []);
        var departments = Array.isArray(results[1]) ? results[1] : [];
        var messages = Array.isArray(results[2]) ? results[2] : [];
        var surveySelect = el('select', { class: 'select' });
        surveys.forEach(function (item) {
          surveySelect.appendChild(el('option', { value: String(item.id), text: toText(item.title) || ('问卷 ' + item.id) }));
        });
        var typeSelect = el('select', { class: 'select' });
        [['invite', '邀请投放'], ['remind', '催填提醒'], ['result', '结果通知']].forEach(function (pair) {
          typeSelect.appendChild(el('option', { value: pair[0], text: pair[1] }));
        });
        var departmentSelect = el('select', { class: 'select' });
        departmentSelect.appendChild(el('option', { value: '', text: '指定成员' }));
        departments.forEach(function (item) {
          departmentSelect.appendChild(el('option', { value: String(item.id), text: toText(item.name) || ('部门 ' + item.id) }));
        });
        var userId = el('input', { class: 'input', type: 'number', min: '1', placeholder: '平台用户 ID' });
        var templateCode = el('input', { class: 'input', value: 'invite', placeholder: '模板编码' });
        var content = el('textarea', { class: 'textarea', placeholder: '消息内容（选填）' });
        var errorNode = el('div', { class: 'form-error' });
        var queue = el('button', { class: 'button button--primary', type: 'button', text: '加入发送队列' });
        queue.addEventListener('click', function () {
          clear(errorNode);
          if (!surveySelect.value) {
            errorNode.appendChild(el('div', { class: 'form-error', text: '请先选择问卷' }));
            return;
          }
          var payload = {
            survey_id: Number(surveySelect.value),
            msg_type: typeSelect.value,
            template_code: templateCode.value.trim() || typeSelect.value,
            content: content.value.trim()
          };
          if (departmentSelect.value) payload.department_id = Number(departmentSelect.value);
          else if (Number(userId.value) > 0) payload.user_id = Number(userId.value);
          else {
            errorNode.appendChild(el('div', { class: 'form-error', text: '请选择部门或填写平台用户 ID' }));
            return;
          }
          api('/api/v1/wecom/messages', { method: 'POST', body: payload }).then(function () {
            toast('消息已加入队列', 'success');
            renderMessages();
          }).catch(function (error) {
            clear(errorNode);
            errorNode.appendChild(el('div', { class: 'form-error', text: errorMessage(error) }));
          });
        });
        host.appendChild(el('section', { class: 'card' },
          el('div', { class: 'card-head' }, el('h2', { class: 'card-title', text: '新建投放任务' })),
          el('div', { class: 'card-body' },
            el('div', { class: 'form-grid' },
              el('div', { class: 'field' }, el('label', { text: '问卷' }), surveySelect),
              el('div', { class: 'field' }, el('label', { text: '消息类型' }), typeSelect),
              el('div', { class: 'field' }, el('label', { text: '投放部门' }), departmentSelect),
              el('div', { class: 'field' }, el('label', { text: '或指定用户 ID' }), userId),
              el('div', { class: 'field field--grow' }, el('label', { text: '模板编码' }), templateCode),
              el('div', { class: 'field field--grow' }, el('label', { text: '消息内容' }), content)
            ),
            errorNode,
            el('div', { class: 'toolbar-actions' }, queue)
          )
        ));

        var table = el('table');
        var head = el('thead');
        var headRow = el('tr');
        ['问卷', '类型', '用户', '状态', '尝试', '创建时间', '操作'].forEach(function (label) {
          headRow.appendChild(el('th', { text: label }));
        });
        head.appendChild(headRow);
        table.appendChild(head);
        var tbody = el('tbody');
        var labels = { pending: '待发送', sent: '已发送', failed: '失败' };
        messages.forEach(function (item) {
          var actions = el('div', { class: 'cell-actions' });
          actions.appendChild(el('button', {
            class: 'button button--small', type: 'button', text: '发送',
            onclick: function () {
              return api('/api/v1/wecom/messages/' + item.id + '/send', { method: 'POST' }).then(function (result) {
                toast('发送结果：' + labels[(result && result.status) || item.status], (result && result.status) === 'sent' ? 'success' : 'warning');
                renderMessages();
              });
            }
          }));
          tbody.appendChild(el('tr', {},
            el('td', { text: toText(item.survey_title) || ('问卷 ' + item.survey_id) }),
            el('td', { text: toText(item.msg_type) }),
            el('td', { text: '用户 ' + item.user_id }),
            el('td', { text: labels[item.status] || toText(item.status) }),
            el('td', { text: String(number(item.attempts, 0)) }),
            el('td', { class: 'muted', text: formatDate(item.created_at) }),
            el('td', {}, actions)
          ));
        });
        table.appendChild(tbody);
        var listCard = el('section', { class: 'card' },
          el('div', { class: 'card-head' }, el('h2', { class: 'card-title', text: '消息任务' })),
          el('div', {}, messages.length ? el('div', { class: 'table-wrap', style: { border: '0' } }, table) : el('div', { class: 'empty', text: '暂无消息任务' }))
        );
        host.appendChild(listCard);
      }).catch(function (error) {
        if (serial !== state.routeSerial) return;
        clear(host);
        host.appendChild(pageError(error, renderMessages));
      });
    }

    load();
  }

  /* ---------- 可信链与 AI ---------- */

  function renderInsights(content, serial) {
    var tabs = el('div', { class: 'toolbar' });
    var host = el('div');
    var tabButtons = {};
    var selectedSurveyId = 0;
    [
      { key: 'chain', label: '可信链' },
      { key: 'ai', label: '智能分析' },
      { key: 'events', label: '用户洞察' }
    ].forEach(function (tab) {
      var button = el('button', { type: 'button', class: 'button button--small', text: tab.label });
      button.addEventListener('click', function () {
        state.insightsTab = tab.key;
        load();
      });
      tabButtons[tab.key] = button;
      tabs.appendChild(button);
    });
    content.appendChild(tabs);
    content.appendChild(host);

    function drawTabs() {
      Object.keys(tabButtons).forEach(function (key) {
        tabButtons[key].className = 'button button--small' + (state.insightsTab === key ? ' button--primary' : '');
      });
    }

    function load() {
      drawTabs();
      api('/api/v1/surveys?per_page=100').then(function (data) {
        if (serial !== state.routeSerial) return;
        var surveys = Array.isArray(data) ? data : (data && Array.isArray(data.items) ? data.items : []);
        if (!selectedSurveyId && surveys.length) selectedSurveyId = Number(surveys[0].id);
        if (state.insightsTab === 'chain') renderChain(surveys);
        else if (state.insightsTab === 'ai') renderAi(surveys);
        else renderEvents();
      }).catch(function (error) {
        if (serial !== state.routeSerial) return;
        clear(host);
        host.appendChild(pageError(error, load));
      });
    }

    function surveySelect(surveys, onChange) {
      var select = el('select', { class: 'select' });
      surveys.forEach(function (item) {
        var option = el('option', { value: String(item.id), text: toText(item.title) || ('问卷 ' + item.id) });
        if (Number(item.id) === selectedSurveyId) option.selected = true;
        select.appendChild(option);
      });
      select.addEventListener('change', function () {
        selectedSurveyId = Number(select.value);
        onChange();
      });
      return select;
    }

    function renderChain(surveys) {
      clear(host);
      host.appendChild(loadingNode());
      if (!selectedSurveyId) {
        clear(host);
        host.appendChild(el('div', { class: 'card' }, el('div', { class: 'empty', text: '暂无问卷' })));
        return;
      }
      api('/api/v1/trust/surveys/' + selectedSurveyId + '/chain').then(function (data) {
        if (serial !== state.routeSerial) return;
        clear(host);
        var toolbar = el('div', { class: 'toolbar' }, surveySelect(surveys, function () { renderChain(surveys); }));
        host.appendChild(toolbar);
        var summary = el('div', { class: 'stat-grid' },
          el('div', { class: 'stat-card' }, el('div', { class: 'label', text: '链状态' }),
            el('div', { class: 'value', text: data && data.valid ? '有效' : '异常' }), el('div', { class: 'meta', text: '重新计算哈希与链接关系' })),
          el('div', { class: 'stat-card' }, el('div', { class: 'label', text: '区块数量' }),
            el('div', { class: 'value', text: String(number(data && data.block_count, 0)) }), el('div', { class: 'meta', text: '仅记录非敏感元数据' })),
          el('div', { class: 'stat-card' }, el('div', { class: 'label', text: '当前链根' }),
            el('div', { class: 'value value--hash', text: toText(data && data.root_hash).slice(0, 16) + '…' }), el('div', { class: 'meta', text: toText(data && data.root_hash) }))
        );
        host.appendChild(summary);

        var anchorType = el('select', { class: 'select' });
        [['object_storage', '对象存储'], ['email', '邮件存证'], ['worm', 'WORM 归档'], ['chain', '链上存证']].forEach(function (pair) {
          anchorType.appendChild(el('option', { value: pair[0], text: pair[1] }));
        });
        api('/api/v1/team-center/settings').then(function (settings) {
          var method = settings && settings.ai_config ? settings.ai_config.trust_method : '';
          if (method) anchorType.value = method;
        }).catch(function () { /* 使用服务端默认值 */ });
        var anchorRef = el('input', { class: 'input', placeholder: '版本 ID / 邮件 ID / 交易哈希' });
        var anchorButton = el('button', { class: 'button button--primary', type: 'button', text: '提交存证' });
        anchorButton.addEventListener('click', function () {
          if (!anchorRef.value.trim()) { toast('请填写存证引用', 'warning'); return; }
          api('/api/v1/trust/surveys/' + selectedSurveyId + '/anchor', {
            method: 'POST',
            body: { anchor_type: anchorType.value, anchor_ref: anchorRef.value.trim() }
          }).then(function () {
            toast('链根已存证', 'success');
            renderChain(surveys);
          });
        });
        host.appendChild(el('section', { class: 'card' },
          el('div', { class: 'card-head' }, el('h2', { class: 'card-title', text: '链根存证' })),
          el('div', { class: 'card-body' }, el('div', { class: 'toolbar' },
            el('div', { class: 'field' }, el('label', { text: '存证方式' }), anchorType),
            el('div', { class: 'field field--grow' }, el('label', { text: '存证引用' }), anchorRef),
            el('div', { class: 'toolbar-actions' }, anchorButton)
          ))
        ));

        var blocks = (data && data.blocks) || [];
        var table = el('table');
        var head = el('thead');
        var headRow = el('tr');
        ['序号', '类型', '引用', '前序哈希', '区块哈希', '时间'].forEach(function (label) {
          headRow.appendChild(el('th', { text: label }));
        });
        head.appendChild(headRow);
        table.appendChild(head);
        var tbody = el('tbody');
        blocks.forEach(function (block) {
          tbody.appendChild(el('tr', {},
            el('td', { text: String(block.block_index) }),
            el('td', { text: toText(block.block_type) }),
            el('td', { text: String(block.ref_id || '—') }),
            el('td', { class: 'muted', text: toText(block.prev_hash).slice(0, 12) + '…' }),
            el('td', { class: 'muted', text: toText(block.block_hash).slice(0, 12) + '…' }),
            el('td', { text: formatDate(block.occurred_at) })
          ));
        });
        table.appendChild(tbody);
        host.appendChild(el('section', { class: 'card' },
          el('div', { class: 'card-head' }, el('h2', { class: 'card-title', text: '链上区块' })),
          el('div', {}, blocks.length ? el('div', { class: 'table-wrap', style: { border: '0' } }, table) : el('div', { class: 'empty', text: '暂无区块，发布问卷或提交答卷后自动生成' }))
        ));
      }).catch(function (error) {
        if (serial !== state.routeSerial) return;
        clear(host);
        host.appendChild(pageError(error, function () { renderChain(surveys); }));
      });
    }

    function renderAi(surveys) {
      clear(host);
      host.appendChild(loadingNode());
      var surveyId = selectedSurveyId || (surveys.length ? Number(surveys[0].id) : 0);
      Promise.all([
        api('/api/v1/ai/templates'),
        api('/api/v1/ai/tasks?survey_id=' + surveyId),
        api('/api/v1/ai/reports?survey_id=' + surveyId)
      ]).then(function (results) {
        if (serial !== state.routeSerial) return;
        clear(host);
        var templates = Array.isArray(results[0]) ? results[0] : [];
        var tasks = Array.isArray(results[1]) ? results[1] : [];
        var reports = Array.isArray(results[2]) ? results[2] : [];
        host.appendChild(el('div', { class: 'toolbar' }, surveySelect(surveys, function () { renderAi(surveys); })));

        var typeSelect = el('select', { class: 'select' });
        templates.forEach(function (item) {
          typeSelect.appendChild(el('option', { value: toText(item.type), text: toText(item.name) || toText(item.type) }));
        });
        var createButton = el('button', { class: 'button button--primary', type: 'button', text: '生成分析' });
        createButton.addEventListener('click', function () {
          api('/api/v1/ai/tasks', {
            method: 'POST',
            body: { survey_id: surveyId, type: typeSelect.value }
          }).then(function () {
            toast('分析任务已创建', 'success');
            renderAi(surveys);
          });
        });
        host.appendChild(el('section', { class: 'card' },
          el('div', { class: 'card-head' }, el('h2', { class: 'card-title', text: '本地规则分析' }), el('span', { class: 'muted', text: '不上传答卷明文' })),
          el('div', { class: 'card-body' }, el('div', { class: 'toolbar' },
            el('div', { class: 'field' }, el('label', { text: '分析模板' }), typeSelect),
            el('div', { class: 'toolbar-actions' }, createButton)
          ))
        ));

        var taskTable = el('table');
        var taskHead = el('tr');
        ['任务', '类型', '状态', '创建时间', '操作'].forEach(function (label) { taskHead.appendChild(el('th', { text: label })); });
        var thead = el('thead');
        thead.appendChild(taskHead);
        taskTable.appendChild(thead);
        var tbody = el('tbody');
        tasks.forEach(function (task) {
          var action = el('div', { class: 'cell-actions' });
          action.appendChild(el('button', {
            class: 'button button--small', type: 'button',
            text: task.status === 'success' ? '查看报告' : '运行分析',
            onclick: function () {
              api('/api/v1/ai/tasks/' + task.id + '/run', { method: 'POST' }).then(function () {
                toast('分析已完成', 'success');
                renderAi(surveys);
              });
            }
          }));
          tbody.appendChild(el('tr', {},
            el('td', { text: '#' + task.id }),
            el('td', { text: toText(task.type) }),
            el('td', { text: toText(task.status) }),
            el('td', { class: 'muted', text: formatDate(task.created_at) }),
            el('td', {}, action)
          ));
        });
        taskTable.appendChild(tbody);
        host.appendChild(el('section', { class: 'card' },
          el('div', { class: 'card-head' }, el('h2', { class: 'card-title', text: '分析任务' })),
          el('div', {}, tasks.length ? el('div', { class: 'table-wrap', style: { border: '0' } }, taskTable) : el('div', { class: 'empty', text: '暂无分析任务' }))
        ));

        var reportCard = el('section', { class: 'card' },
          el('div', { class: 'card-head' }, el('h2', { class: 'card-title', text: '分析报告' }))
        );
        if (!reports.length) reportCard.appendChild(el('div', { class: 'empty', text: '暂无分析报告' }));
        reports.slice(0, 5).forEach(function (report) {
          var content = jsonSafeParse(report.content_json) || {};
          var list = el('div', { class: 'list' });
          (content.highlights || []).forEach(function (line) {
            list.appendChild(el('div', { class: 'list-item' }, el('span', { text: toText(line) })));
          });
          (content.recommendations || []).forEach(function (line) {
            list.appendChild(el('div', { class: 'list-item' }, el('span', { class: 'muted', text: toText(line) })));
          });
          reportCard.appendChild(el('div', { class: 'card-body' },
            el('h3', { text: toText(report.title) || '分析报告' }), list
          ));
        });
        host.appendChild(reportCard);
      }).catch(function (error) {
        if (serial !== state.routeSerial) return;
        clear(host);
        host.appendChild(pageError(error, function () { renderAi(surveys); }));
      });
    }

    function renderEvents() {
      clear(host);
      host.appendChild(loadingNode());
      api('/api/v1/insights/overview').then(function (data) {
        if (serial !== state.routeSerial) return;
        clear(host);
        host.appendChild(el('div', { class: 'stat-grid' },
          el('div', { class: 'stat-card' }, el('div', { class: 'label', text: '用户画像' }), el('div', { class: 'value', text: String(number(data && data.profile_count, 0)) }), el('div', { class: 'meta', text: '去重后的用户档案' })),
          el('div', { class: 'stat-card' }, el('div', { class: 'label', text: '行为事件' }), el('div', { class: 'value', text: String(number(data && data.event_count, 0)) }), el('div', { class: 'meta', text: '按 event_id 幂等去重' })),
          el('div', { class: 'stat-card' }, el('div', { class: 'label', text: '用户分群' }), el('div', { class: 'value', text: String((data && data.segments && data.segments.length) || 0) }), el('div', { class: 'meta', text: '团队内已配置分群' }))
        ));

        var eventId = el('input', { class: 'input', placeholder: '例如 event-2026-12-01-001' });
        var eventName = el('input', { class: 'input', placeholder: '例如 survey_view' });
        var externalId = el('input', { class: 'input', placeholder: '用户外部 ID（选填）' });
        var properties = el('textarea', { class: 'textarea', placeholder: '{"source":"admin"}' });
        var record = el('button', { class: 'button button--primary', type: 'button', text: '记录事件' });
        record.addEventListener('click', function () {
          if (!eventId.value.trim() || !eventName.value.trim()) { toast('请填写事件 ID 与事件名称', 'warning'); return; }
          var payload = { event_id: eventId.value.trim(), event_name: eventName.value.trim() };
          if (externalId.value.trim()) payload.external_id = externalId.value.trim();
          var parsed = jsonSafeParse(properties.value);
          if (parsed) payload.properties = parsed;
          api('/api/v1/insights/events', { method: 'POST', body: payload }).then(function () {
            toast('事件已记录', 'success');
            renderEvents();
          });
        });
        host.appendChild(el('section', { class: 'card' },
          el('div', { class: 'card-head' }, el('h2', { class: 'card-title', text: '记录行为事件' })),
          el('div', { class: 'card-body' }, el('div', { class: 'form-grid' },
            el('div', { class: 'field' }, el('label', { text: '事件 ID' }), eventId),
            el('div', { class: 'field' }, el('label', { text: '事件名称' }), eventName),
            el('div', { class: 'field' }, el('label', { text: '外部用户 ID' }), externalId),
            el('div', { class: 'field field--grow' }, el('label', { text: '属性 JSON' }), properties)
          ), el('div', { class: 'toolbar-actions' }, record))
        ));

        var top = (data && data.top_events) || [];
        var list = el('section', { class: 'card' },
          el('div', { class: 'card-head' }, el('h2', { class: 'card-title', text: '高频事件' }))
        );
        if (!top.length) list.appendChild(el('div', { class: 'empty', text: '暂无行为事件' }));
        top.forEach(function (item) {
          list.appendChild(el('div', { class: 'list-item' },
            el('span', { text: toText(item.label) }),
            el('strong', { text: String(number(item.value, 0)) })
          ));
        });
        host.appendChild(list);
      }).catch(function (error) {
        if (serial !== state.routeSerial) return;
        clear(host);
        host.appendChild(pageError(error, renderEvents));
      });
    }

    function jsonSafeParse(value) {
      try {
        if (!String(value || '').trim()) return null;
        return JSON.parse(value);
      } catch (error) {
        return null;
      }
    }

    load();
  }

  /* ---------- 租户中心 ---------- */

  var TENANT_ROLE_LABELS = {
    viewer: '查看者',
    analyst: '分析员',
    editor: '编辑者',
    owner: '所有者'
  };

  var TENANT_MODE_LABELS = {
    open: '开放注册',
    closed: '不开放注册（凭令牌加入）'
  };

  function tenantRoleLabel(role) {
    return TENANT_ROLE_LABELS[role] || toText(role) || '查看者';
  }

  function tenantBadge(status) {
    return el('span', {
      class: 'badge badge--' + (Number(status) === 1 ? 'published' : 'draft'),
      text: Number(status) === 1 ? '启用' : '禁用'
    });
  }

  var AI_PROVIDER_LABELS = { local: '本地规则引擎', external: '外部 AI 服务' };
  var TRUST_METHOD_LABELS = {
    object_storage: '对象存储', email: '邮件存证', worm: 'WORM 归档', chain: '链上存证'
  };

  function renderAiConfigCard(config, options) {
    var opts = options || {};
    var cfg = config && typeof config === 'object' ? config : {};
    var card = el('section', { class: 'card' });
    var body = el('div', { class: 'card-body' });

    var enabled = el('input', { class: 'input', type: 'checkbox' });
    enabled.checked = cfg.enabled !== false;
    var provider = el('select', { class: 'select' });
    Object.keys(AI_PROVIDER_LABELS).forEach(function (key) {
      var option = el('option', { value: key, text: AI_PROVIDER_LABELS[key] });
      if ((cfg.provider || 'local') === key) option.selected = true;
      provider.appendChild(option);
    });
    var model = el('input', { class: 'input', type: 'text', value: cfg.model || '', placeholder: '例如：gpt-4o-mini（可选）' });
    var baseUrl = el('input', { class: 'input', type: 'text', value: cfg.base_url || '', placeholder: 'https://api.example.com/v1' });
    var apiKey = el('input', { class: 'input', type: 'password', placeholder: cfg.api_key_set ? '已配置，留空表示不修改' : 'API Key' });
    var clearKey = el('input', { class: 'input', type: 'checkbox' });
    clearKey.disabled = cfg.api_key_set !== true;
    var timeout = el('input', { class: 'input', type: 'number', value: cfg.timeout_ms || 30000 });
    var quota = el('input', { class: 'input', type: 'number', value: cfg.quota_per_day || 0 });
    var allowExternal = el('input', { class: 'input', type: 'checkbox' });
    allowExternal.checked = cfg.allow_external === true || cfg.allow_external === 1;
    var trustMethod = el('select', { class: 'select' });
    Object.keys(TRUST_METHOD_LABELS).forEach(function (key) {
      var option = el('option', { value: key, text: TRUST_METHOD_LABELS[key] });
      if ((cfg.trust_method || 'object_storage') === key) option.selected = true;
      trustMethod.appendChild(option);
    });

    body.appendChild(el('p', {
      class: 'field-hint',
      text: opts.isTeam
        ? '团队配置仅对高级团队生效；API 密钥加密存储，不会回显。'
        : '平台配置作为团队默认值；团队可单独覆盖。API 密钥加密存储，不会回显。'
    }));
    body.appendChild(el('div', { class: 'form-grid' },
      el('label', { class: 'field' }, enabled, el('span', { text: '启用 AI 分析' })),
      el('div', { class: 'field' }, el('label', { text: 'AI 供应商' }), provider),
      el('div', { class: 'field' }, el('label', { text: '模型' }), model),
      el('div', { class: 'field' }, el('label', { text: '接口地址' }), baseUrl),
      el('div', { class: 'field' }, el('label', { text: 'API 密钥' }), apiKey),
      el('label', { class: 'field' }, clearKey, el('span', { text: '清除已配置密钥' })),
      el('div', { class: 'field' }, el('label', { text: '超时（毫秒）' }), timeout),
      el('div', { class: 'field' }, el('label', { text: '每日任务配额（0 表示不限）' }), quota),
      el('label', { class: 'field' }, allowExternal, el('span', { text: '允许使用外部 AI 服务' })),
      el('div', { class: 'field' }, el('label', { text: '可信链默认存证方式' }), trustMethod)
    ));
    body.appendChild(el('button', {
      class: 'button button--primary',
      type: 'button',
      text: '保存 AI 配置',
      onclick: function () {
        var values = {
          enabled: enabled.checked,
          provider: provider.value,
          model: model.value.trim(),
          base_url: baseUrl.value.trim(),
          timeout_ms: number(timeout.value, 30000),
          quota_per_day: number(quota.value, 0),
          allow_external: allowExternal.checked,
          trust_method: trustMethod.value
        };
        if (apiKey.value.trim() !== '') values.api_key = apiKey.value.trim();
        if (clearKey.checked) values.clear_api_key = true;
        return api(opts.endpoint, { method: 'PUT', body: { ai_config: values } }).then(function () {
          toast('AI 配置已保存', 'success');
          if (typeof opts.onSaved === 'function') opts.onSaved();
        });
      }
    }));
    card.appendChild(el('div', { class: 'card-head' }, el('h3', { text: 'AI 与可信链配置' })));
    card.appendChild(body);
    return card;
  }

  function renderTenant(content, serial) {
    if (!state.user || state.user.is_platform_admin !== true) {
      content.appendChild(el('div', { class: 'empty' },
        el('strong', { text: '无权访问' }),
        el('p', { text: '仅平台管理员可以访问租户中心，管理员由环境变量 PLATFORM_ADMIN_USERNAMES 指定。' })
      ));
      return;
    }

    var tabsHost = el('div', { class: 'toolbar' });
    var host = el('div');
    content.appendChild(tabsHost);
    content.appendChild(host);
    var activeTab = 'settings';
    var platformTeams = [];
    var platformUsers = [];
    var platformMembers = [];

    function renderTabs() {
      clear(tabsHost);
      [
        { key: 'settings', label: '平台设置' },
        { key: 'ai', label: 'AI 配置' },
        { key: 'users', label: '用户管理' },
        { key: 'teams', label: '团队管理' },
        { key: 'advanced', label: '高级功能' },
        { key: 'members', label: '成员管理' }
      ].forEach(function (item) {
        var button = el('button', {
          class: 'button button--small' + (activeTab === item.key ? ' button--primary' : ''),
          type: 'button',
          onclick: function () { activeTab = item.key; load(); }
        }, el('span', { text: item.label }));
        if (item.key === 'advanced') {
          button.appendChild(el('span', { class: 'badge badge--advanced', text: '高级' }));
        }
        tabsHost.appendChild(button);
      });
    }

    function load() {
      renderTabs();
      clear(host);
      host.appendChild(loadingNode());
      api('/api/v1/tenant').then(function (data) {
        if (serial !== state.routeSerial) return;
        clear(host);
        var payload = data || {};
        platformTeams = Array.isArray(payload.teams) ? payload.teams : [];
        platformUsers = Array.isArray(payload.users) ? payload.users : [];
        platformMembers = Array.isArray(payload.members) ? payload.members : [];
        if (activeTab === 'settings') host.appendChild(renderSettings(payload.settings || {}));
        else if (activeTab === 'ai') host.appendChild(renderAiConfigCard((payload.settings || {}).ai_config || {}, {
          endpoint: '/api/v1/tenant/settings',
          onSaved: load
        }));
        else if (activeTab === 'users') host.appendChild(renderUsers(Array.isArray(payload.users) ? payload.users : [], load));
        else if (activeTab === 'teams') host.appendChild(renderTeams(Array.isArray(payload.teams) ? payload.teams : [], load));
        else if (activeTab === 'advanced') host.appendChild(renderAdvanced(Array.isArray(payload.teams) ? payload.teams : [], load));
        else if (activeTab === 'members') host.appendChild(renderMembers(Array.isArray(payload.members) ? payload.members : [], load));
      }).catch(function (error) {
        if (serial !== state.routeSerial) return;
        clear(host);
        host.appendChild(pageError(error, load));
      });
    }

    function renderSettings(settings) {
      var card = el('div', { class: 'card' });
      var body = el('div', { class: 'card-body' });
      var siteName = el('input', { class: 'input', type: 'text', value: settings.site_name || '' });
      var mode = el('select', { class: 'select' });
      Object.keys(TENANT_MODE_LABELS).forEach(function (key) {
        var option = el('option', { value: key, text: TENANT_MODE_LABELS[key] });
        if (settings.registration_mode === key) option.selected = true;
        mode.appendChild(option);
      });

      var theme = settings.answer_theme && typeof settings.answer_theme === 'object' ? settings.answer_theme : {};
      var themeInputs = {};
      [
        { key: 'background_color', label: '背景色' },
        { key: 'font_family', label: '字体' },
        { key: 'font_size', label: '字体大小' },
        { key: 'color', label: '字体颜色' },
        { key: 'letter_spacing', label: '字间距' },
        { key: 'text_align', label: '对齐方式' }
      ].forEach(function (item) {
        themeInputs[item.key] = el('input', { class: 'input', type: 'text', value: theme[item.key] || '' });
        body.appendChild(el('div', { class: 'field' }, el('label', { text: item.label }), themeInputs[item.key]));
      });

      var save = el('button', {
        class: 'button button--primary',
        type: 'button',
        text: '保存平台设置',
        onclick: function () {
          var values = {};
          Object.keys(themeInputs).forEach(function (key) { values[key] = themeInputs[key].value.trim(); });
          return api('/api/v1/tenant/settings', {
            method: 'PUT',
            body: { site_name: siteName.value.trim(), registration_mode: mode.value, answer_theme: values }
          }).then(function () {
            toast('平台设置已保存', 'success');
            load();
          });
        }
      });
      card.appendChild(el('div', { class: 'card-head' }, el('h3', { text: '平台设置' })));
      body.insertBefore(el('div', { class: 'field' }, el('label', { text: '平台名称' }), siteName), body.firstChild);
      body.insertBefore(el('div', { class: 'field' }, el('label', { text: '注册方式' }), mode), themeInputs.background_color.parentNode);
      body.insertBefore(el('p', { class: 'card-subtitle', text: '不开放注册时，用户必须凭团队生成的注册令牌加入；邀请码和注册链接使用同一令牌。' }), themeInputs.background_color.parentNode);
      body.appendChild(save);
      card.appendChild(body);
      return card;
    }

    function renderUsers(items, reload) {
      var card = el('div', { class: 'card' });
      var toolbar = el('div', { class: 'toolbar' });
      toolbar.appendChild(el('button', {
        class: 'button button--primary',
        type: 'button',
        text: '新增用户',
        onclick: function () { openUserModal(null, reload); }
      }));
      card.appendChild(el('div', { class: 'card-head' }, el('h3', { text: '全平台用户' }), toolbar));
      if (!items.length) {
        card.appendChild(el('div', { class: 'empty', text: '平台暂无用户' }));
        return card;
      }
      var wrap = el('div', { class: 'table-wrap', style: { border: '0' } });
      var table = el('table');
      var tbody = el('tbody');
      items.forEach(function (item) {
        var actions = el('div', { class: 'cell-actions' },
          el('button', {
            class: 'button button--small',
            type: 'button',
            text: '编辑',
            onclick: function () { openUserModal(item, reload); }
          })
        );
        if (Number(item.status) === 1) {
          actions.appendChild(el('button', {
            class: 'button button--small button--danger',
            type: 'button',
            text: '禁用',
            onclick: function () {
              confirmModal('禁用用户', '确定禁用「' + toText(item.username) + '」吗？', function () {
                return api('/api/v1/tenant/users/' + item.id, { method: 'PUT', body: { status: 0 } }).then(function () {
                  toast('用户已禁用', 'success');
                  reload();
                });
              }, true);
            }
          }));
        } else {
          actions.appendChild(el('button', {
            class: 'button button--small',
            type: 'button',
            text: '启用',
            onclick: function () {
              return api('/api/v1/tenant/users/' + item.id, { method: 'PUT', body: { status: 1 } }).then(function () {
                toast('用户已启用', 'success');
                reload();
              });
            }
          }));
        }
        tbody.appendChild(el('tr', {},
          el('td', { class: 'cell-title' }, el('strong', { text: toText(item.username) }), el('small', { text: 'ID ' + item.id })),
          el('td', { text: toText(item.real_name || '—') }),
          el('td', { text: toText(item.email || item.phone || '—') }),
          el('td', { text: String(item.team_count || 0) + ' 个团队' }),
          el('td', {}, tenantBadge(item.status)),
          el('td', {}, actions)
        ));
      });
      table.appendChild(tbody);
      wrap.appendChild(table);
      card.appendChild(wrap);
      return card;
    }

    function openUserModal(user, reload) {
      var editing = !!user;
      var username = el('input', { class: 'input', type: 'text', value: user ? user.username : '', disabled: editing });
      var realName = el('input', { class: 'input', type: 'text', value: user ? (user.real_name || '') : '' });
      var email = el('input', { class: 'input', type: 'email', value: user ? (user.email || '') : '' });
      var phone = el('input', { class: 'input', type: 'text', value: user ? (user.phone || '') : '' });
      var password = el('input', { class: 'input', type: 'password', placeholder: editing ? '留空表示不修改' : '至少 6 位' });
      var team = el('select', { class: 'select' });
      team.appendChild(el('option', { value: '', text: '不加入团队（可在成员管理中分配）' }));
      platformTeams.forEach(function (item) {
        team.appendChild(el('option', { value: item.id, text: toText(item.name) || ('团队 ' + item.id) }));
      });
      var role = el('select', { class: 'select' });
      Object.keys(TENANT_ROLE_LABELS).forEach(function (key) {
        role.appendChild(el('option', { value: key, text: TENANT_ROLE_LABELS[key] }));
      });
      openModal({
        title: editing ? '编辑平台用户' : '新增平台用户',
        wide: true,
        body: el('div', { class: 'modal-form' },
          el('div', { class: 'field' }, el('label', { text: '用户名' }), username),
          el('div', { class: 'field' }, el('label', { text: '姓名' }), realName),
          el('div', { class: 'field' }, el('label', { text: '邮箱' }), email),
          el('div', { class: 'field' }, el('label', { text: '手机号' }), phone),
          el('div', { class: 'field' }, el('label', { text: '密码' }), password),
          editing ? el('div') : el('div', { class: 'field' }, el('label', { text: '加入团队（选填）' }), team),
          editing ? el('div') : el('div', { class: 'field' }, el('label', { text: '团队角色' }), role)
        ),
        confirmText: editing ? '保存' : '创建',
        onConfirm: function () {
          var body = {
            username: username.value.trim(),
            real_name: realName.value.trim(),
            email: email.value.trim(),
            phone: phone.value.trim()
          };
          if (password.value !== '') body.password = password.value;
          if (!editing && team.value) {
            body.team_id = Number(team.value);
            body.role = role.value;
          }
          return api(editing ? '/api/v1/tenant/users/' + user.id : '/api/v1/tenant/users', {
            method: editing ? 'PUT' : 'POST',
            body: body
          }).then(function () {
            toast(editing ? '用户已更新' : '用户已创建', 'success');
            reload();
          });
        }
      });
    }

    function renderTeams(items, reload) {
      var card = el('div', { class: 'card' });
      var toolbar = el('div', { class: 'toolbar' });
      toolbar.appendChild(el('button', {
        class: 'button button--primary',
        type: 'button',
        text: '新建团队',
        onclick: function () { openTeamModal(reload); }
      }));
      toolbar.appendChild(el('button', {
        class: 'button button--small',
        type: 'button',
        text: '合并团队',
        onclick: function () { openMergeTeamModal(reload); }
      }));
      toolbar.appendChild(el('button', {
        class: 'button button--small',
        type: 'button',
        text: '拆分团队',
        onclick: function () { openSplitTeamModal(reload); }
      }));
      card.appendChild(el('div', { class: 'card-head' }, el('h3', { text: '全平台团队' }), toolbar));
      if (!items.length) {
        card.appendChild(el('div', { class: 'empty', text: '平台暂无团队' }));
        return card;
      }
      var wrap = el('div', { class: 'table-wrap', style: { border: '0' } });
      var table = el('table');
      var tbody = el('tbody');
      items.forEach(function (item) {
        tbody.appendChild(el('tr', {},
          el('td', { class: 'cell-title' }, el('strong', { text: toText(item.name) }), el('small', { text: 'ID ' + item.id })),
          el('td', { text: Number(item.owner_id) > 0 ? toText(item.owner_name || ('用户 ' + item.owner_id)) : '—' }),
          el('td', { text: String(item.member_count || 0) + ' 人' }),
          el('td', { text: state.team && String(item.id) === String(state.team.id) ? '当前团队' : '—' }),
          el('td', {}, el('button', {
            class: 'button button--small',
            type: 'button',
            text: '重命名',
            onclick: function () { openTeamModal(reload, item); }
          }))
        ));
      });
      table.appendChild(tbody);
      wrap.appendChild(table);
      card.appendChild(wrap);
      return card;
    }

    function advancedExpiryText(item) {
      if (item.advanced_expired) return '已到期（' + toText(item.advanced_expires_at || '').slice(0, 10) + '）';
      if (!item.advanced_enabled) return '未开通';
      if (!item.advanced_expires_at) return '长期有效';
      return '至 ' + toText(item.advanced_expires_at).slice(0, 10);
    }

    function todayDateValue() {
      var now = new Date();
      return now.getFullYear() + '-' + ('0' + (now.getMonth() + 1)).slice(-2) + '-' + ('0' + now.getDate()).slice(-2);
    }

    function renderAdvanced(items, reload) {
      var card = el('div', { class: 'card' });
      card.appendChild(el('div', { class: 'card-head' },
        el('h3', { text: '高级功能' }),
        el('span', { class: 'badge badge--advanced', text: '高级' })
      ));
      card.appendChild(el('div', { class: 'card-body' },
        el('p', { class: 'card-subtitle', text: '高级团队可使用考试模式与考试题型、企微投放、可信链与 AI 分析、人工阅卷、问卷 Logo 及团队品牌样式。到期后自动停答已发布考试，续期后恢复；企微已归入高级能力，不单独开关。' })
      ));
      if (!items.length) {
        card.appendChild(el('div', { class: 'empty', text: '平台暂无团队' }));
        return card;
      }

      function saveAdvanced(item, enabled, expiresDate, checkbox, dateInput) {
        checkbox.disabled = true;
        dateInput.disabled = true;
        api('/api/v1/tenant/teams/' + item.id, {
          method: 'PUT',
          body: {
            name: item.name,
            advanced_enabled: enabled,
            advanced_expires_at: enabled ? (expiresDate || 'never') : 'never'
          }
        }).then(function (data) {
          if (state.team && String(state.team.id) === String(item.id)) {
            state.team.advanced_enabled = !!(data && data.advanced_enabled);
            state.team.wecom_enabled = !!(data && data.wecom_enabled);
            state.team.advanced_expired = !!(data && data.advanced_expired);
            state.team.advanced_expires_at = (data && data.advanced_expires_at) || null;
            syncAdvancedNav();
          }
          toast(enabled ? '高级功能已保存' : '高级功能已关闭', 'success');
          reload();
        }).catch(function (error) {
          checkbox.checked = !!item.advanced_enabled || !!item.advanced_expired;
          dateInput.value = item.advanced_expires_at ? toText(item.advanced_expires_at).slice(0, 10) : '';
          toast(errorMessage(error), 'error');
        }).then(function () {
          checkbox.disabled = false;
          dateInput.disabled = !checkbox.checked;
        });
      }

      var wrap = el('div', { class: 'table-wrap', style: { border: '0' } });
      var table = el('table');
      var thead = el('thead', {}, el('tr', {},
        el('th', { text: '团队' }),
        el('th', { text: '高级能力' }),
        el('th', { text: '有效期（留空长期）' }),
        el('th', { text: '企微回调地址' }),
        el('th', { text: '状态' })
      ));
      var tbody = el('tbody');
      items.forEach(function (item) {
        var expiredNow = !!item.advanced_expired;
        var enabledNow = item.advanced_enabled === true || item.advanced_enabled === 1 || expiredNow;
        var expiresDate = item.advanced_expires_at ? toText(item.advanced_expires_at).slice(0, 10) : '';
        var checkbox = el('input', { type: 'checkbox', checked: enabledNow });
        var dateInput = el('input', {
          class: 'input', type: 'date',
          value: expiresDate,
          disabled: !enabledNow
        });
        checkbox.addEventListener('change', function () {
          dateInput.disabled = !checkbox.checked;
          var nextDate = dateInput.value;
          if (checkbox.checked && expiredNow && nextDate && nextDate <= todayDateValue()) {
            nextDate = '';
            dateInput.value = '';
          }
          saveAdvanced(item, checkbox.checked, nextDate, checkbox, dateInput);
        });
        dateInput.addEventListener('change', function () {
          if (!checkbox.checked) return;
          saveAdvanced(item, true, dateInput.value, checkbox, dateInput);
        });
        tbody.appendChild(el('tr', {},
          el('td', { class: 'cell-title' }, el('strong', { text: toText(item.name) }), el('small', { text: 'ID ' + item.id })),
          el('td', {}, el('label', { class: 'checkbox-line' }, checkbox, el('span', { text: '开通高级团队' }))),
          el('td', {}, dateInput),
          el('td', {}, el('span', { class: 'muted', text: '/api/v1/wecom/callback/' + item.id })),
          el('td', {}, el('span', { class: 'muted', text: advancedExpiryText(item) }))
        ));
      });
      table.appendChild(thead);
      table.appendChild(tbody);
      wrap.appendChild(table);
      card.appendChild(wrap);
      return card;
    }

    function openTeamModal(reload, team) {
      var name = el('input', { class: 'input', type: 'text', value: team ? team.name : '', placeholder: '团队名称' });
      var owner = el('select', { class: 'select' });
      platformUsers.forEach(function (item) {
        var option = el('option', { value: item.id, text: toText(item.username) || ('用户 ' + item.id) });
        if (team ? String(item.id) === String(team.owner_id) : Number(item.id) === Number(state.user && state.user.id)) option.selected = true;
        owner.appendChild(option);
      });
      var advanced = el('input', { type: 'checkbox', checked: !!(team && team.advanced_enabled) });
      var expiresAt = el('input', {
        class: 'input', type: 'date',
        value: team && team.advanced_expires_at ? toText(team.advanced_expires_at).slice(0, 10) : '',
        disabled: !advanced.checked
      });
      advanced.addEventListener('change', function () { expiresAt.disabled = !advanced.checked; });
      openModal({
        title: team ? '编辑团队' : '新建团队',
        wide: !team,
        body: el('div', { class: 'modal-form' },
          el('div', { class: 'field' }, el('label', { text: '团队名称' }), name),
          team ? el('div') : el('div', { class: 'field' }, el('label', { text: '所有者' }), owner),
          el('div', { class: 'field' }, el('label', { text: '高级功能' }),
            el('label', { class: 'checkbox-line' }, advanced, el('span', { text: '开通高级团队（含企微投放）' }))),
          el('div', { class: 'field' }, el('label', { text: '高级有效期（留空长期）' }), expiresAt)
        ),
        confirmText: team ? '保存' : '创建',
        onConfirm: function () {
          var body = {
            name: name.value.trim(),
            advanced_enabled: advanced.checked,
            advanced_expires_at: advanced.checked ? (expiresAt.value || 'never') : 'never'
          };
          if (!team && owner.value) body.owner_id = Number(owner.value);
          return api(team ? '/api/v1/tenant/teams/' + team.id : '/api/v1/tenant/teams', {
            method: team ? 'PUT' : 'POST',
            body: body
          }).then(function () {
            if (state.team && team && String(state.team.id) === String(team.id)) {
              state.team.advanced_enabled = advanced.checked;
              state.team.wecom_enabled = advanced.checked;
              syncAdvancedNav();
            }
            toast(team ? '团队已更新' : '团队已创建', 'success');
            reload();
          });
        }
      });
    }

    function openMergeTeamModal(reload) {
      var source = el('select', { class: 'select' });
      var target = el('select', { class: 'select' });
      platformTeams.forEach(function (item) {
        source.appendChild(el('option', { value: item.id, text: toText(item.name) || ('团队 ' + item.id) }));
      });
      function refreshTarget() {
        clear(target);
        platformTeams.forEach(function (item) {
          if (String(item.id) === String(source.value)) return;
          target.appendChild(el('option', { value: item.id, text: toText(item.name) || ('团队 ' + item.id) }));
        });
      }
      source.addEventListener('change', refreshTarget);
      refreshTarget();
      var includeData = el('input', { type: 'checkbox' });
      var keepSource = el('input', { type: 'checkbox' });
      includeData.checked = true;
      keepSource.checked = true;
      openModal({
        title: '合并团队',
        wide: true,
        body: el('div', { class: 'modal-form' },
          el('div', { class: 'field' }, el('label', { text: '源团队（并入后清空成员）' }), source),
          el('div', { class: 'field' }, el('label', { text: '目标团队' }), target),
          el('div', { class: 'field' }, el('label', { text: '选项' }),
            el('label', { class: 'checkbox-line' }, includeData, el('span', { text: '合并问卷与附件数据' })),
            el('label', { class: 'checkbox-line' }, keepSource, el('span', { text: '保留源团队空壳' }))
          ),
          el('p', { class: 'card-subtitle', text: '不勾选数据合并时仅转移成员；不保留源团队时必须已完成数据迁移且无残留。唯一键冲突会跳过并阻止删除源团队。' })
        ),
        confirmText: '合并',
        onConfirm: function () {
          if (!source.value || !target.value) {
            toast('请选择源团队和目标团队', 'warning');
            return Promise.resolve();
          }
          return api('/api/v1/tenant/teams/merge', {
            method: 'POST',
            body: {
              source_team_id: Number(source.value),
              target_team_id: Number(target.value),
              include_data: includeData.checked,
              keep_source: keepSource.checked
            }
          }).then(function () {
            toast('团队已合并', 'success');
            reload();
          });
        }
      });
    }

    function openSplitTeamModal(reload) {
      var source = el('select', { class: 'select' });
      platformTeams.forEach(function (item) {
        source.appendChild(el('option', { value: item.id, text: toText(item.name) || ('团队 ' + item.id) }));
      });
      var name = el('input', { class: 'input', type: 'text', placeholder: '新团队名称' });
      var memberList = el('div', { class: 'field' });
      var owner = el('select', { class: 'select' });
      var carryMemberData = el('input', { type: 'checkbox' });

      function selectedIds() {
        return Array.prototype.slice.call(memberList.querySelectorAll('input[type="checkbox"]:checked')).map(function (item) {
          return Number(item.value);
        });
      }
      function refreshOwner() {
        clear(owner);
        selectedIds().forEach(function (id) {
          var member = platformMembers.filter(function (item) { return Number(item.id) === id; })[0];
          if (!member) return;
          owner.appendChild(el('option', {
            value: member.user_id,
            text: toText(member.username) || ('用户 ' + member.user_id)
          }));
        });
      }
      function refreshMembers() {
        clear(memberList);
        platformMembers.forEach(function (item) {
          if (String(item.team_id) !== String(source.value)) return;
          var checkbox = el('input', { type: 'checkbox', value: item.id });
          checkbox.addEventListener('change', refreshOwner);
          memberList.appendChild(el('label', { class: 'checkbox-line' },
            checkbox,
            el('span', { text: (toText(item.username) || ('用户 ' + item.user_id)) + ' · ' + tenantRoleLabel(item.role) })
          ));
        });
        refreshOwner();
      }
      source.addEventListener('change', refreshMembers);
      refreshMembers();

      openModal({
        title: '拆分团队',
        wide: true,
        body: el('div', { class: 'modal-form' },
          el('div', { class: 'field' }, el('label', { text: '源团队' }), source),
          el('div', { class: 'field' }, el('label', { text: '新团队名称' }), name),
          el('div', { class: 'field' }, el('label', { text: '选择要分离的成员' }), memberList),
          el('div', { class: 'field' }, el('label', { text: '新团队所有者' }), owner),
          el('div', { class: 'field' }, el('label', { text: '数据选项' }),
            el('label', { class: 'checkbox-line' }, carryMemberData, el('span', { text: '带走成员关联数据与成员创建的问卷' }))
          ),
          el('p', { class: 'card-subtitle', text: '默认仅转移成员归属；勾选后会迁移所选成员在团队内的记录及其创建的问卷，唯一键冲突会跳过。源团队需保留至少一名所有者。' })
        ),
        confirmText: '拆分',
        onConfirm: function () {
          var ids = selectedIds();
          if (!ids.length || !owner.value || name.value.trim() === '') {
            toast('请填写名称并选择成员与所有者', 'warning');
            return Promise.resolve();
          }
          return api('/api/v1/tenant/teams/split', {
            method: 'POST',
            body: {
              source_team_id: Number(source.value),
              name: name.value.trim(),
              member_ids: ids,
              owner_id: Number(owner.value),
              carry_member_data: carryMemberData.checked
            }
          }).then(function () {
            toast('团队已拆分', 'success');
            reload();
          });
        }
      });
    }

    function renderMembers(items, reload) {
      var card = el('div', { class: 'card' });
      var toolbar = el('div', { class: 'toolbar' });
      toolbar.appendChild(el('button', {
        class: 'button button--primary',
        type: 'button',
        text: '添加成员',
        onclick: function () { openMemberModal(reload); }
      }));
      card.appendChild(el('div', { class: 'card-head' }, el('h3', { text: '全平台成员' }), toolbar));
      if (!items.length) {
        card.appendChild(el('div', { class: 'empty', text: '平台暂无成员' }));
        return card;
      }
      var wrap = el('div', { class: 'table-wrap', style: { border: '0' } });
      var table = el('table');
      var tbody = el('tbody');
      items.forEach(function (item) {
        var actions = el('div', { class: 'cell-actions' }, el('button', {
          class: 'button button--small',
          type: 'button',
          text: '改角色',
          onclick: function () { openMemberRoleModal(item, reload); }
        }));
        actions.appendChild(el('button', {
          class: 'button button--small button--danger',
          type: 'button',
          text: '移除',
          onclick: function () {
            confirmModal('移除成员', '确定移除「' + toText(item.username) + '」吗？', function () {
              return api('/api/v1/tenant/members/' + item.id, { method: 'DELETE' }).then(function () {
                toast('成员已移除', 'success');
                reload();
              });
            }, true);
          }
        }));
        tbody.appendChild(el('tr', {},
          el('td', { class: 'cell-title' }, el('strong', { text: toText(item.team_name || ('团队 ' + item.team_id)) }), el('small', { text: 'ID ' + item.team_id })),
          el('td', { text: toText(item.username) }),
          el('td', { text: tenantRoleLabel(item.role) }),
          el('td', {}, tenantBadge(item.status)),
          el('td', {}, actions)
        ));
      });
      table.appendChild(tbody);
      wrap.appendChild(table);
      card.appendChild(wrap);
      return card;
    }

    function openMemberModal(reload) {
      var team = el('select', { class: 'select' });
      platformTeams.forEach(function (item) {
        team.appendChild(el('option', { value: item.id, text: toText(item.name) || ('团队 ' + item.id) }));
      });
      var user = el('select', { class: 'select' });
      platformUsers.forEach(function (item) {
        user.appendChild(el('option', { value: item.id, text: toText(item.username) || ('用户 ' + item.id) }));
      });
      var role = el('select', { class: 'select' });
      Object.keys(TENANT_ROLE_LABELS).forEach(function (key) {
        role.appendChild(el('option', { value: key, text: TENANT_ROLE_LABELS[key] }));
      });
      openModal({
        title: '添加平台成员',
        body: el('div', { class: 'modal-form' },
          el('div', { class: 'field' }, el('label', { text: '团队' }), team),
          el('div', { class: 'field' }, el('label', { text: '用户' }), user),
          el('div', { class: 'field' }, el('label', { text: '角色' }), role)
        ),
        confirmText: '添加',
        onConfirm: function () {
          if (!team.value || !user.value) {
            toast('请选择团队和用户', 'warning');
            return Promise.resolve();
          }
          var body = { team_id: Number(team.value), user_id: Number(user.value), role: role.value };
          return api('/api/v1/tenant/members', { method: 'POST', body: body }).then(function () {
            toast('成员已添加', 'success');
            reload();
          });
        }
      });
    }

    function openMemberRoleModal(member, reload) {
      var role = el('select', { class: 'select' });
      Object.keys(TENANT_ROLE_LABELS).forEach(function (key) {
        var option = el('option', { value: key, text: TENANT_ROLE_LABELS[key] });
        if (member.role === key) option.selected = true;
        role.appendChild(option);
      });
      openModal({
        title: '修改成员角色',
        body: el('div', { class: 'field' }, el('label', { text: '角色' }), role),
        confirmText: '保存',
        onConfirm: function () {
          return api('/api/v1/tenant/members/' + member.id, {
            method: 'PUT',
            body: { role: role.value }
          }).then(function () {
            toast('角色已更新', 'success');
            reload();
          });
        }
      });
    }

    load();
  }

  /* ---------- 团队中心 ---------- */

  function renderTeamThemeCard(settings, onSaved) {
    var theme = settings.answer_theme && typeof settings.answer_theme === 'object' ? settings.answer_theme : {};
    var overrides = settings.answer_theme_overrides && typeof settings.answer_theme_overrides === 'object'
      ? settings.answer_theme_overrides : {};
    var inputs = {};
    var card = el('section', { class: 'card' });
    card.appendChild(el('div', { class: 'card-head' },
      el('h3', { text: '团队品牌样式' }),
      el('span', { class: 'badge badge--advanced', text: '高级' })
    ));
    var body = el('div', { class: 'card-body' });
    body.appendChild(el('p', {
      class: 'card-subtitle',
      text: '作为本团队所有答卷的默认样式；留空表示继承平台默认样式，单问卷自定义样式优先于本设置。'
    }));
    [
      { key: 'background_color', label: '背景色', placeholder: '#f5f7fb' },
      { key: 'font_family', label: '字体', placeholder: 'system-ui, sans-serif' },
      { key: 'font_size', label: '字体大小', placeholder: '16px' },
      { key: 'color', label: '字体颜色', placeholder: '#1f2937' },
      { key: 'letter_spacing', label: '字间距', placeholder: '0' },
      { key: 'text_align', label: '对齐方式', placeholder: 'left' }
    ].forEach(function (item) {
      inputs[item.key] = el('input', {
        class: 'input', type: 'text',
        value: overrides[item.key] !== undefined ? overrides[item.key] : '',
        placeholder: item.placeholder
      });
      body.appendChild(el('div', { class: 'field' },
        el('label', { text: item.label + (overrides[item.key] !== undefined ? '（团队覆盖）' : '（继承平台）') }),
        inputs[item.key]
      ));
    });
    body.appendChild(el('p', { class: 'field-hint', text: '当前生效值：' + (theme.background_color || '平台默认') + ' / ' + (theme.color || '平台默认') + ' / ' + (theme.font_size || '平台默认') }));
    body.appendChild(el('button', {
      class: 'button button--primary', type: 'button', text: '保存团队样式',
      onclick: function () {
        var values = {};
        Object.keys(inputs).forEach(function (key) { values[key] = inputs[key].value.trim(); });
        return api('/api/v1/team-center/settings', {
          method: 'PUT',
          body: { answer_theme: values }
        }).then(function () {
          toast('团队品牌样式已保存', 'success');
          onSaved();
        });
      }
    }));
    card.appendChild(body);
    return card;
  }

  function renderTeamCenter(content, serial) {
    var permissions = Array.isArray(state.permissions) ? state.permissions : [];
    if (permissions.indexOf('team:manage') === -1) {
      content.appendChild(el('div', { class: 'empty' },
        el('strong', { text: '无权访问' }),
        el('p', { text: '仅团队所有者可以管理团队中心。' })
      ));
      return;
    }

    var tabsHost = el('div', { class: 'toolbar' });
    var host = el('div');
    content.appendChild(tabsHost);
    content.appendChild(host);
    var activeTab = 'profile';

    function renderTabs() {
      clear(tabsHost);
      var tabs = [
        { key: 'profile', label: '团队资料' },
        { key: 'users', label: '团队成员' }
      ];
      if (isAdvancedTeam(state.team)) {
        tabs.push({ key: 'theme', label: '品牌样式' });
        tabs.push({ key: 'ai', label: 'AI 配置' });
      }
      tabs.push({ key: 'tokens', label: '注册令牌' });
      tabs.forEach(function (item) {
        tabsHost.appendChild(el('button', {
          class: 'button button--small' + (activeTab === item.key ? ' button--primary' : ''),
          type: 'button',
          text: item.label,
          onclick: function () { activeTab = item.key; load(); }
        }));
      });
    }

    function load() {
      renderTabs();
      clear(host);
      host.appendChild(loadingNode());
      api('/api/v1/team-center').then(function (data) {
        if (serial !== state.routeSerial) return;
        clear(host);
        var payload = data || {};
        if (activeTab === 'profile') {
          host.appendChild(renderProfile(payload.team || {}));
        } else if (activeTab === 'users') {
          host.appendChild(renderUsers(Array.isArray(payload.users) ? payload.users : [], load));
        } else if (activeTab === 'theme' || activeTab === 'ai') {
          api('/api/v1/team-center/settings').then(function (settings) {
            if (serial !== state.routeSerial) return;
            clear(host);
            if (activeTab === 'theme') host.appendChild(renderTeamThemeCard(settings || {}, load));
            else host.appendChild(renderAiConfigCard((settings || {}).ai_config || {}, {
              endpoint: '/api/v1/team-center/settings',
              isTeam: true,
              onSaved: load
            }));
          }).catch(function (error) {
            if (serial !== state.routeSerial) return;
            clear(host);
            host.appendChild(pageError(error, load));
          });
        } else {
          api('/api/v1/team-center/registration-tokens').then(function (items) {
            if (serial !== state.routeSerial) return;
            clear(host);
            host.appendChild(renderTokens(Array.isArray(items) ? items : [], load));
          }).catch(function (error) {
            if (serial !== state.routeSerial) return;
            clear(host);
            host.appendChild(pageError(error, load));
          });
        }
      }).catch(function (error) {
        if (serial !== state.routeSerial) return;
        clear(host);
        host.appendChild(pageError(error, load));
      });
    }

    function renderProfile(team) {
      var card = el('div', { class: 'card' });
      var body = el('div', { class: 'card-body' });
      var name = el('input', { class: 'input', type: 'text', value: toText(team.name) });
      body.appendChild(el('div', { class: 'field' }, el('label', { text: '团队名称' }), name));
      body.appendChild(el('p', { class: 'card-subtitle', text: '注册方式由租户中心统一配置；团队中心仅管理本团队数据与注册令牌。' }));
      body.appendChild(el('button', {
        class: 'button button--primary',
        type: 'button',
        text: '保存团队资料',
        onclick: function () {
          return api('/api/v1/team-center', { method: 'PUT', body: { name: name.value.trim() } }).then(function () {
            toast('团队资料已保存', 'success');
            load();
          });
        }
      }));
      card.appendChild(el('div', { class: 'card-head' }, el('h3', { text: '团队资料' })));
      card.appendChild(body);
      return card;
    }

    function renderUsers(items, reload) {
      var card = el('div', { class: 'card' });
      card.appendChild(el('div', { class: 'card-head' }, el('h3', { text: '团队成员' })));
      card.appendChild(el('p', { class: 'card-subtitle', text: '团队中心仅管理已有成员；新用户请通过注册令牌加入。' }));
      if (!items.length) {
        card.appendChild(el('div', { class: 'empty', text: '当前团队暂无成员' }));
        return card;
      }
      var wrap = el('div', { class: 'table-wrap', style: { border: '0' } });
      var table = el('table');
      var tbody = el('tbody');
      items.forEach(function (item) {
        var actions = el('div', { class: 'cell-actions' }, el('button', {
          class: 'button button--small',
          type: 'button',
          text: '改角色',
          onclick: function () { openMemberRoleModal(item, reload); }
        }));
        actions.appendChild(el('button', {
          class: 'button button--small button--danger',
          type: 'button',
          text: '移除',
          onclick: function () {
            confirmModal('移除成员', '确定移除「' + toText(item.username) + '」吗？', function () {
              return api('/api/v1/team-center/members/' + item.membership_id, { method: 'DELETE' }).then(function () {
                toast('成员已移除', 'success');
                reload();
              });
            }, true);
          }
        }));
        tbody.appendChild(el('tr', {},
          el('td', { class: 'cell-title' }, el('strong', { text: toText(item.username) }), el('small', { text: 'ID ' + item.id })),
          el('td', { text: toText(item.real_name || '—') }),
          el('td', { text: toText(item.email || item.phone || '—') }),
          el('td', { text: tenantRoleLabel(item.role) }),
          el('td', {}, tenantBadge(item.status)),
          el('td', {}, actions)
        ));
      });
      table.appendChild(tbody);
      wrap.appendChild(table);
      card.appendChild(wrap);
      return card;
    }

    function openMemberRoleModal(member, reload) {
      var role = el('select', { class: 'select' });
      Object.keys(TENANT_ROLE_LABELS).forEach(function (key) {
        var option = el('option', { value: key, text: TENANT_ROLE_LABELS[key] });
        if (member.role === key) option.selected = true;
        role.appendChild(option);
      });
      openModal({
        title: '修改成员角色',
        body: el('div', { class: 'field' }, el('label', { text: '团队角色' }), role),
        confirmText: '保存',
        onConfirm: function () {
          return api('/api/v1/team-center/users/' + member.id, {
            method: 'PUT',
            body: { role: role.value }
          }).then(function () {
            toast('成员角色已更新', 'success');
            reload();
          });
        }
      });
    }

    function renderTokens(items, reload) {
      var card = el('div', { class: 'card' });
      var toolbar = el('div', { class: 'toolbar' });
      toolbar.appendChild(el('button', {
        class: 'button button--primary',
        type: 'button',
        text: '生成令牌',
        onclick: function () { openTokenModal(reload); }
      }));
      card.appendChild(el('div', { class: 'card-head' }, el('h3', { text: '团队注册令牌' }), toolbar));
      card.appendChild(el('p', { class: 'card-subtitle', text: '注册码与注册链接使用同一令牌；令牌仅在生成时显示一次，请立即复制保存。' }));
      if (!items.length) {
        card.appendChild(el('div', { class: 'empty', text: '暂无注册令牌，不开放注册时需先生成令牌' }));
        return card;
      }
      var wrap = el('div', { class: 'table-wrap', style: { border: '0' } });
      var table = el('table');
      var tbody = el('tbody');
      items.forEach(function (item) {
        var actions = el('div', { class: 'cell-actions' });
        if (item.status === 'active') {
          actions.appendChild(el('button', {
            class: 'button button--small button--danger',
            type: 'button',
            text: '停用',
            onclick: function () {
              confirmModal('停用令牌', '确定停用该令牌吗？', function () {
                return api('/api/v1/team-center/registration-tokens/' + item.id, { method: 'PUT' }).then(function () {
                  toast('令牌已停用', 'success');
                  reload();
                });
              }, true);
            }
          }));
        }
        tbody.appendChild(el('tr', {},
          el('td', { class: 'cell-title' }, el('strong', { text: '令牌 #' + item.id })),
          el('td', { text: (item.used_count || 0) + ' / ' + (item.max_uses || 0) }),
          el('td', { text: formatDate(item.expires_at) }),
          el('td', {}, el('span', {
            class: 'badge badge--' + (item.status === 'active' ? 'published' : 'draft'),
            text: item.status === 'active' ? '生效中' : '已停用'
          })),
          el('td', { text: toText(item.note || '—') }),
          el('td', {}, actions)
        ));
      });
      table.appendChild(tbody);
      wrap.appendChild(table);
      card.appendChild(wrap);
      return card;
    }

    function openTokenModal(reload) {
      var maxUses = el('input', { class: 'input', type: 'number', value: '1', min: '1', max: '10000' });
      var expiresAt = el('input', { class: 'input', type: 'datetime-local' });
      var note = el('input', { class: 'input', type: 'text', placeholder: '选填，例如：渠道 A 注册' });
      openModal({
        title: '生成注册令牌',
        wide: true,
        body: el('div', { class: 'modal-form' },
          el('div', { class: 'field' }, el('label', { text: '可用次数（注册码/链接共用）' }), maxUses),
          el('div', { class: 'field' }, el('label', { text: '过期时间（选填）' }), expiresAt),
          el('div', { class: 'field' }, el('label', { text: '备注' }), note)
        ),
        confirmText: '生成',
        onConfirm: function () {
          var body = {
            max_uses: Number(maxUses.value || 1),
            note: note.value.trim()
          };
          if (expiresAt.value) body.expires_at = expiresAt.value.replace('T', ' ').slice(0, 19);
          return api('/api/v1/team-center/registration-tokens', { method: 'POST', body: body }).then(function (data) {
            reload();
            showTokenModal(data);
          });
        }
      });
    }

    function showTokenModal(data) {
      var token = toText(data && data.token);
      var link = token ? absoluteUrl('/admin/?register_token=' + encodeURIComponent(token)) : '';
      openModal({
        title: '令牌已生成',
        wide: true,
        body: el('div', { class: 'modal-form' },
          el('p', { class: 'card-subtitle', text: '请立即复制并保存；令牌明文不会再次显示。' }),
          el('div', { class: 'field' }, el('label', { text: '注册码' }),
            el('div', { class: 'toolbar' },
              el('input', { class: 'input', type: 'text', value: token, readonly: true }),
              el('button', { class: 'button button--small', type: 'button', text: '复制注册码', onclick: function () { return copyText(token); } })
            )
          ),
          el('div', { class: 'field' }, el('label', { text: '注册链接' }),
            el('div', { class: 'toolbar' },
              el('input', { class: 'input', type: 'text', value: link, readonly: true }),
              el('button', { class: 'button button--small', type: 'button', text: '复制注册链接', onclick: function () { return copyText(link); } })
            )
          )
        ),
        confirmText: '完成',
        onConfirm: function () { reload(); }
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
  probeAuth().then(function () {
    renderRoute();
  });
}());
