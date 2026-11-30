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

  var state = {
    link: null,
    sessionToken: '',
    questions: [],
    settings: {},
    questionMap: {},
    answers: {},
    visibleMap: {},
    hiddenMap: {},
    hasVisibilityMap: false,
    submitting: false,
    saveTimer: null,
    saveStatus: null,
    progressFill: null,
    progressText: null,
    submitButton: null,
    startedAt: Date.now()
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
      if (attachmentId) {
        node.setAttribute('data-attachment-id', attachmentId);
        node.className = 'rich-image';
        if (!src && state.sessionToken) {
          node.classList.add('rich-image--pending');
          api('/api/s/sessions/' + encodeURIComponent(state.sessionToken) + '/attachments/'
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
    if (body !== undefined && body !== null) {
      headers['Content-Type'] = 'application/json';
      body = JSON.stringify(body);
    }
    if (opts.idempotencyKey) headers['Idempotency-Key'] = opts.idempotencyKey;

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
    var card = el('div', { class: 'modal-card' });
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

  function init() {
    if (!shareHash) {
      renderBlock('链接无效', '请在正确的问卷链接中打开本页。');
      return;
    }
    renderLoading('正在加载问卷信息…');
    loadLink().then(function (link) {
      state.link = link;
      state.settings = link.settings && typeof link.settings === 'object' ? link.settings : {};
      var savedToken = getStored('session', '');
      if (savedToken) {
        state.sessionToken = savedToken;
        return resumeSession(savedToken).catch(function () {
          removeStored('session');
          state.sessionToken = '';
          return startSession();
        });
      }
      return startSession();
    }).catch(function (error) {
      renderBlock('无法打开问卷', errorMessage(error), '重新加载', function () { window.location.reload(); });
      toast(errorMessage(error), 'error');
    });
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
      var token = toText(data && (data.session_token || data.token));
      if (!token) throw new ApiError(200, null, '会话创建失败：未返回会话令牌');
      state.sessionToken = token;
      setStored('session', token);
      return loadQuestions(token);
    }).then(function () {
      return true;
    });
  }

  function resumeSession(token) {
    return checkResult(token).then(function (submitted) {
      if (submitted) return true;
      return loadQuestions(token);
    });
  }

  function checkResult(token) {
    return api('/api/s/sessions/' + encodeURIComponent(token) + '/result').then(function (result) {
      renderSuccess(result || {});
      return true;
    }).catch(function () {
      return false;
    });
  }

  function loadQuestions(token) {
    renderLoading('正在加载题目…');
    state.visibleMap = {};
    state.hiddenMap = {};
    state.hasVisibilityMap = false;
    return api('/api/s/sessions/' + encodeURIComponent(token) + '/questions').then(function (data) {
      var payload = data || {};
      state.questions = Array.isArray(payload.groups) ? payload.groups.map(normalizeGroup) : [];
      state.settings = payload.settings && typeof payload.settings === 'object' ? payload.settings : (state.settings || {});
      state.questionMap = {};
      state.questions.forEach(function (group) {
        group.questions.forEach(function (question) { state.questionMap[normalizeCode(question.code)] = question; });
      });
      applyVisibilityPayload(payload);
      renderForm();
      return loadDraftAnswers(token);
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
        return { code: toText(item.code), label: toText(item.label), score: item.score };
      }) : []
    };
  }

  function applyVisibilityPayload(payload) {
    var visible = payload.visible_question_codes;
    var hidden = payload.hidden_question_codes;
    if (!Array.isArray(visible) && !Array.isArray(hidden)) return;
    var nextVisible = {};
    var nextHidden = {};
    if (Array.isArray(visible)) visible.forEach(function (code) { nextVisible[normalizeCode(code)] = true; });
    if (Array.isArray(hidden)) hidden.forEach(function (code) { nextHidden[normalizeCode(code)] = true; });
    state.visibleMap = nextVisible;
    state.hiddenMap = nextHidden;
    state.hasVisibilityMap = Array.isArray(visible) || Array.isArray(hidden);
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
    state.submitButton = el('button', { class: 'submit-button', type: 'button', text: '提交答卷' });
    state.submitButton.addEventListener('click', submit);
    shell.appendChild(el('div', { class: 'submit-bar' },
      state.saveStatus,
      state.submitButton,
      el('div', { class: 'submit-note', text: '提交前请确保必答题已填写' })
    ));
    app.appendChild(shell);
    applyAnswersToDom();
    updateProgress();
  }

  function renderHeader() {
    var link = state.link || {};
    var header = el('div', { class: 'hero-card' },
      el('div', { class: 'hero-brand' }, el('span', { class: 'hero-brand-mark', text: '舟' }), el('span', { text: '轻舟调研' })),
      el('h1', { text: toText(link.title) || '在线问卷' }),
      renderSafeRich(el('p', { class: 'hero-desc' }), toText(link.description), '感谢您的参与，请按真实情况填写。'),
      el('div', { class: 'hero-meta' },
        el('span', { text: toText(link.type) || '问卷' }),
        el('span', { text: (number(link.question_count, visibleQuestions().length)) + ' 道题' }),
        link.version_no ? el('span', { text: '版本 ' + link.version_no }) : null
      )
    );
    return header;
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

  function appendQuestionInput(host, question, code) {
    var type = question.type;
    var settings = question.settings || {};

    if (NON_ANSWER[type]) return;

    if (type === 'dropdown') {
      var select = el('select', { class: 'select' });
      select.appendChild(el('option', { value: '', text: '请选择' }));
      question.options.forEach(function (option) { select.appendChild(el('option', { value: option.code, text: option.label || option.code })); });
      select.addEventListener('change', function () {
        var option = question.options.filter(function (item) { return item.code === select.value; })[0];
        handleChange(question, select.value, option ? option.label : '');
      });
      host.appendChild(select);
      return;
    }

    if (SINGLE_TYPES[type]) {
      var list = el('div', { class: 'choice-list' });
      question.options.forEach(function (option) {
        var input = el('input', { type: 'radio', name: 'q_' + code, value: option.code });
        input.addEventListener('change', function () { handleChange(question, option.code, option.label); });
        list.appendChild(el('label', { class: 'choice-item' }, input,
          el('span', {}, el('span', { class: 'choice-code', text: option.code + '.' }), el('span', { text: option.label || '选项' }))
        ));
      });
      if (!question.options.length) list.appendChild(el('div', { class: 'inline-error', text: '该题暂无可选项' }));
      host.appendChild(list);
      return;
    }

    if (MULTI_TYPES[type]) {
      var multiList = el('div', { class: 'choice-list' });
      question.options.forEach(function (option) {
        var input = el('input', { type: 'checkbox', value: option.code });
        input.addEventListener('change', function () {
          var selected = collectChecked(multiList);
          var labels = question.options.filter(function (item) { return selected.indexOf(item.code) !== -1; })
            .map(function (item) { return item.label || item.code; });
          handleChange(question, selected, labels.join('、'));
        });
        multiList.appendChild(el('label', { class: 'choice-item' }, input,
          el('span', {}, el('span', { class: 'choice-code', text: option.code + '.' }), el('span', { text: option.label || '选项' }))
        ));
      });
      if (!question.options.length) multiList.appendChild(el('div', { class: 'inline-error', text: '该题暂无可选项' }));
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
      var max = Math.max(1, Math.min(20, number(settings.max, 5)));
      var min = Math.min(max, number(settings.min, 1));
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

    if (type === 'textarea') {
      var textarea = el('textarea', { class: 'textarea', placeholder: '请输入' });
      if (settings.maxlength) textarea.setAttribute('maxlength', String(number(settings.maxlength, 1000)));
      if (settings.rows) textarea.setAttribute('rows', String(number(settings.rows, 4)));
      textarea.addEventListener('input', function () { handleChange(question, textarea.value, textarea.value); });
      host.appendChild(textarea);
      return;
    }

    if (type === 'date') {
      var date = el('input', { class: 'input', type: 'date' });
      date.addEventListener('change', function () { handleChange(question, date.value, date.value); });
      host.appendChild(date);
      return;
    }

    var fallbackInput = el('input', { class: 'input', type: inputType(type), placeholder: '请输入' });
    if (settings.maxlength) fallbackInput.setAttribute('maxlength', String(number(settings.maxlength, 200)));
    if (settings.min !== undefined) fallbackInput.setAttribute('min', String(settings.min));
    if (settings.max !== undefined) fallbackInput.setAttribute('max', String(settings.max));
    fallbackInput.addEventListener('input', function () { handleChange(question, fallbackInput.value, fallbackInput.value); });
    host.appendChild(fallbackInput);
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

  function handleChange(question, rawValue, textValue) {
    var code = normalizeCode(question.code);
    if (isEmptyValue(rawValue)) delete state.answers[code];
    else state.answers[code] = buildAnswer(question, rawValue, textValue);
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

  function buildAnswer(question, rawValue, textValue) {
    var code = normalizeCode(question.code);
    var type = question.type;
    var json = {};
    var answerText = textValue === undefined || textValue === null ? '' : toText(textValue);

    if (SINGLE_TYPES[type]) {
      json.option_code = normalizeCode(rawValue);
      answerText = optionLabel(question, json.option_code);
    } else if (MULTI_TYPES[type]) {
      json.option_codes = (rawValue || []).map(normalizeCode);
      answerText = (rawValue || []).map(function (item) { return optionLabel(question, item); }).join('、');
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

  function hasAnswer(code) {
    var answer = state.answers[normalizeCode(code)];
    if (!answer) return false;
    var json = answer.answer_json || {};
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
    setStored('answers.' + state.sessionToken, answerArray());
  }

  function scheduleAutosave() {
    if (!state.sessionToken) return;
    if (state.saveStatus) state.saveStatus.textContent = '正在等待自动保存…';
    window.clearTimeout(state.saveTimer);
    state.saveTimer = window.setTimeout(saveDraft, 700);
  }

  function saveDraft() {
    if (!state.sessionToken || state.submitting) return;
    var answers = answerArray();
    api('/api/s/sessions/' + encodeURIComponent(state.sessionToken) + '/answers', {
      method: 'PUT',
      body: { answers: answers }
    }).then(function (data) {
      if (state.saveStatus) state.saveStatus.textContent = '草稿已自动保存';
      if (data && (data.visible_question_codes || data.hidden_question_codes)) {
        var before = JSON.stringify([state.visibleMap, state.hiddenMap]);
        applyVisibilityPayload(data);
        var after = JSON.stringify([state.visibleMap, state.hiddenMap]);
        if (before !== after) renderForm();
      }
    }).catch(function (error) {
      if (state.saveStatus) state.saveStatus.textContent = '自动保存失败，将继续重试';
      toast(errorMessage(error), 'error');
    });
  }

  function loadDraftAnswers(token) {
    var merged = {};
    var local = getStored('answers.' + token, []);
    if (Array.isArray(local)) local.forEach(function (item) { addToAnswerMap(merged, item); });
    return api('/api/s/sessions/' + encodeURIComponent(token) + '/answers').then(function (data) {
      var server = Array.isArray(data) ? data : (data && (data.answers || data.items)) || [];
      if (Array.isArray(server)) server.forEach(function (item) { addToAnswerMap(merged, item); });
      state.answers = merged;
      persistLocal();
      applyAnswersToDom();
      updateProgress();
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

      if (SINGLE_TYPES[type]) {
        var value = normalizeCode(json.option_code || json.option_id);
        Array.prototype.forEach.call(card.querySelectorAll('input[type="radio"]'), function (input) {
          input.checked = input.value === value;
        });
        var select = card.querySelector('select');
        if (select) select.value = value;
        return;
      }
      if (MULTI_TYPES[type]) {
        var selected = json.option_codes || json.option_ids || [];
        Array.prototype.forEach.call(card.querySelectorAll('input[type="checkbox"]'), function (input) {
          input.checked = selected.indexOf(normalizeCode(input.value)) !== -1;
        });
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
    var key = getStored('idem.' + state.sessionToken, '');
    if (!key) {
      key = uuid();
      setStored('idem.' + state.sessionToken, key);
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

  function submit() {
    if (state.submitting || !state.sessionToken) return;
    clearAllErrors();
    var missing = visibleQuestions().filter(function (question) {
      return question.required && !hasAnswer(question.code);
    });
    if (missing.length) {
      markQuestionError(missing[0].code, '本题为必答');
      scrollToQuestion(missing[0].code);
      toast('还有 ' + missing.length + ' 道必答题未完成', 'warning');
      return;
    }

    state.submitting = true;
    state.submitButton.disabled = true;
    state.submitButton.textContent = '提交中…';
    if (state.saveStatus) state.saveStatus.textContent = '正在提交答卷…';

    var answers = answerArray();
    api('/api/s/sessions/' + encodeURIComponent(state.sessionToken) + '/submit', {
      method: 'POST',
      body: { answers: answers },
      idempotencyKey: getIdempotencyKey()
    }).then(function (result) {
      return showSuccess(result || {});
    }).catch(function (error) {
      if (error.status === 422) {
        applyValidationErrors(error.errors);
      } else if (error.status === 409) {
        api('/api/s/sessions/' + encodeURIComponent(state.sessionToken) + '/result')
          .then(function (result) { renderSuccess(result || {}); })
          .catch(function () { toast(errorMessage(error), 'warning'); });
      } else {
        toast(errorMessage(error), 'error');
      }
    }).then(function () {
      state.submitting = false;
      if (state.submitButton) {
        state.submitButton.disabled = false;
        state.submitButton.textContent = '重新提交';
      }
    });
  }

  function showSuccess(result) {
    if (result.score === undefined || result.score === null) {
      return api('/api/s/sessions/' + encodeURIComponent(state.sessionToken) + '/result')
        .then(function (fullResult) { renderSuccess(fullResult || {}); })
        .catch(function () { renderSuccess(result); });
    }
    renderSuccess(result);
  }

  function renderSuccess(result) {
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
    var home = el('a', { class: 'button button--primary', href: '/', text: '返回首页' });
    children.push(el('div', { class: 'success-actions' }, home));
    clear(app);
    app.appendChild(el('div', { class: 'success-card' }, children));
  }

  init();
}());
