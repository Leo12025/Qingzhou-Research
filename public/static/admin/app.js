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
  var TEXT_TYPES = { text: 1, textarea: 1, phone: 1, email: 1, url: 1, blank_fill: 1, essay: 1, rich_text: 1 };
  var NON_ANSWER_TYPES = { statement: 1, page_break: 1 };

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
      headers['Content-Type'] = 'application/json';
      body = JSON.stringify(body);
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
      { key: 'approvals', hash: '#/approvals', label: '审批中心' }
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
      setupEditor(content, survey || {});
    }).catch(function (error) {
      if (serial !== state.routeSerial) return;
      clear(content);
      content.appendChild(pageError(error, renderRoute));
    });
  }

  function setupEditor(content, survey) {
    var draft = normalizeDraft(survey.draft || survey);
    var revision = number(survey.draft_version_no !== undefined ? survey.draft_version_no : survey.revision, 0);
    var editor = {
      id: survey.id,
      survey: survey,
      draft: draft,
      revision: revision,
      dirty: false,
      saving: false,
      saveTimer: null,
      selectedCode: null,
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
    var save = el('button', { class: 'button', type: 'button', text: '保存草稿' });
    save.addEventListener('click', function () { performSave().catch(noop); });
    var publish = el('button', { class: 'button button--primary', type: 'button', text: '发布' });
    publish.addEventListener('click', function () { flushSave().then(function (ok) { if (!ok) return; return runSurveyAction('publish', '发布') .then(function () { navigate('#/surveys'); }); }).catch(function (error) { showError(error); }); });
    var approval = el('button', { class: 'button', type: 'button', text: '提交审批' });
    approval.addEventListener('click', function () { flushSave().then(function (ok) { if (!ok) return; return runSurveyAction('approval', '提交审批').then(function () { navigate('#/approvals'); }); }).catch(function (error) { showError(error); }); });
    var back = el('button', { class: 'button button--ghost', type: 'button', text: '返回列表' });
    back.addEventListener('click', function () { navigate('#/surveys'); });
    top.appendChild(titleInput);
    top.appendChild(statusNode);
    top.appendChild(back);
    top.appendChild(preview);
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

    function performSave(options) {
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

    function flushSave() {
      if (!editor.dirty) return Promise.resolve(true);
      return performSave().then(function () { return true; }).catch(function () { return false; });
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
              return api('/api/v1/surveys/' + editor.id + '/draft', {
                method: 'PUT',
                body: { revision: 0, draft: editor.draft }
              }).then(function (data) {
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
      var paragraph = intro.querySelector('p');
      if (heading) heading.textContent = editor.draft.title;
      if (paragraph) paragraph.textContent = editor.draft.description || '请填写问卷说明';
    }

    function renderTypePanel() {
      clear(left);
      left.appendChild(el('h3', { class: 'panel-heading', text: '题型面板' }));
      left.appendChild(el('p', { class: 'panel-note', text: '点击题型添加到当前分组' }));
      var groups = { P0: '常用题型', P1: '扩展题型', P2: '高级题型', '': '其他题型' };
      var types = state.questionTypes.slice().sort(function (a, b) {
        var priority = { P0: 0, P1: 1, P2: 2 };
        return (priority[a.priority] === undefined ? 3 : priority[a.priority]) - (priority[b.priority] === undefined ? 3 : priority[b.priority]);
      });
      var currentKey = null;
      var list = el('div', { class: 'type-list' });
      types.forEach(function (type) {
        var key = groups[type.priority] ? type.priority : '';
        if (key !== currentKey) {
          currentKey = key;
          list.appendChild(el('div', { class: 'type-section-label', text: groups[key] || '其他题型' }));
        }
        var button = el('button', { class: 'type-item', type: 'button' },
          el('span', { text: type.name }),
          el('span', { class: 'badge badge--' + (type.priority || 'P2'), text: type.priority || '扩展' })
        );
        button.addEventListener('click', function () { addQuestion(type); });
        list.appendChild(button);
      });
      left.appendChild(list);
    }

    function renderCanvas() {
      clear(canvas);
      canvas.appendChild(el('div', { class: 'survey-intro' },
        el('h2', { text: editor.draft.title }),
        el('p', { text: editor.draft.description || '请填写问卷说明' })
      ));
      editor.draft.groups.forEach(function (group, groupIndex) {
        var block = el('div', { class: 'group-block' });
        var groupInput = el('input', { class: 'input', type: 'text', value: group.title, 'aria-label': '分组标题' });
        groupInput.addEventListener('input', function () { group.title = groupInput.value; markDirty(); });
        var descriptionInput = el('input', { class: 'input', type: 'text', value: group.description, placeholder: '分组说明（选填）', 'aria-label': '分组说明' });
        descriptionInput.addEventListener('input', function () { group.description = descriptionInput.value; markDirty(); });
        var addQuestionButton = el('button', { class: 'button button--small', type: 'button', text: '+ 添加题目' });
        addQuestionButton.addEventListener('click', function () { addQuestion(state.questionTypes[0] || FALLBACK_QUESTION_TYPES[0], group); });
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
          upGroup,
          downGroup,
          removeGroup
        ));
        block.appendChild(el('div', { style: { padding: '10px 14px 0' } }, descriptionInput));

        group.questions.forEach(function (question, questionIndex) {
          var card = el('div', { class: 'question-card' + (editor.selectedCode === question.code ? ' is-selected' : '') });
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
          head.appendChild(el('span', { class: 'question-index', text: String(questionIndex + 1) }));
          head.appendChild(el('div', { class: 'question-main' },
            el('div', { class: 'question-title', text: question.title }),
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

      var title = el('textarea', { class: 'textarea', text: question.title });
      title.addEventListener('input', function () { question.title = title.value; markDirty(); renderCanvas(); });
      form.appendChild(el('div', { class: 'field' }, el('label', { text: '题目标题' }), title));

      var description = el('textarea', { class: 'textarea', text: question.description, placeholder: '补充说明（选填）' });
      description.addEventListener('input', function () { question.description = description.value; markDirty(); });
      form.appendChild(el('div', { class: 'field' }, el('label', { text: '题目描述' }), description));

      var requiredInput = el('input', { type: 'checkbox', checked: question.required });
      requiredInput.addEventListener('change', function () { question.required = requiredInput.checked; markDirty(); renderCanvas(); });
      form.appendChild(el('label', { class: 'switch-row' },
        el('span', { text: '必答题' }),
        el('span', { class: 'switch' }, requiredInput, el('i'))
      ));

      form.appendChild(renderSettingsFields(question));
      if (OPTION_TYPES[question.type]) form.appendChild(renderOptionEditor(question));

      right.appendChild(form);
    }

    function renderSurveyProperties() {
      right.appendChild(el('h3', { class: 'panel-heading', text: '问卷设置' }));
      right.appendChild(el('p', { class: 'panel-note', text: '未选中题目时显示问卷级设置' }));
      var form = el('div', { class: 'property-form' });
      var description = el('textarea', { class: 'textarea', text: editor.draft.description, placeholder: '问卷说明' });
      description.addEventListener('input', function () { editor.draft.description = description.value; markDirty(); refreshIntro(); });
      form.appendChild(el('div', { class: 'field' }, el('label', { text: '问卷说明' }), description));

      var type = el('select', { class: 'select' });
      SURVEY_TYPES.forEach(function (item) {
        var option = el('option', { value: item.value, text: item.name });
        if (editor.draft.type === item.value) option.selected = true;
        type.appendChild(option);
      });
      type.addEventListener('change', function () { editor.draft.type = type.value; markDirty(); });
      form.appendChild(el('div', { class: 'field' }, el('label', { text: '场景类型' }), type));

      var progress = el('input', { type: 'checkbox', checked: editor.draft.settings.show_progress !== false });
      progress.addEventListener('change', function () { editor.draft.settings.show_progress = progress.checked; markDirty(); });
      form.appendChild(el('label', { class: 'switch-row' },
        el('span', { text: '显示答题进度' }),
        el('span', { class: 'switch' }, progress, el('i'))
      ));
      var captcha = el('input', { type: 'checkbox', checked: !!editor.draft.settings.captcha_enabled });
      captcha.addEventListener('change', function () { editor.draft.settings.captcha_enabled = captcha.checked; markDirty(); });
      form.appendChild(el('label', { class: 'switch-row' },
        el('span', { text: '启用验证码' }),
        el('span', { class: 'switch' }, captcha, el('i'))
      ));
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
      body.appendChild(el('div', { class: 'survey-intro' },
        el('h2', { text: editor.draft.title }),
        el('p', { text: editor.draft.description || '问卷说明' })
      ));
      editor.draft.groups.forEach(function (group) {
        body.appendChild(el('h4', { class: 'panel-heading', text: group.title }));
        group.questions.forEach(function (question) {
          var block = el('div', { class: 'preview-question' },
            el('h4', { text: question.title + (question.required && !NON_ANSWER_TYPES[question.type] ? ' *' : '') }),
            el('p', { text: question.description || typeName(question.type) })
          );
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

    function addQuestion(typeMeta, targetGroup) {
      var type = toText((typeMeta && (typeMeta.type || typeMeta.code)) || 'text');
      var name = toText((typeMeta && (typeMeta.name || typeMeta.title)) || type) || '题目';
      var group = targetGroup || editor.draft.groups[0];
      if (!group) return;
      var question = {
        code: nextQuestionCode(),
        type: type,
        title: NON_ANSWER_TYPES[type] ? name : '请填写题目内容',
        description: '',
        required: !NON_ANSWER_TYPES[type],
        settings: {},
        options: []
      };
      if (OPTION_TYPES[type]) {
        ['选项一', '选项二', '选项三'].forEach(function (label) {
          question.options.push({ code: nextOptionCode(question), label: label, score: null });
        });
      }
      if (type === 'rating') question.settings = { min: 1, max: 5, step: 1 };
      if (type === 'number') question.settings = { min: 0, max: 100 };
      if (type === 'text') question.settings = { maxlength: 200 };
      if (type === 'textarea') question.settings = { maxlength: 1000, rows: 4 };
      group.questions.push(question);
      editor.selectedCode = question.code;
      markDirty();
      renderCanvas();
      renderProperties();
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
    if (!items.length) tbody.appendChild(el('tr', {}, el('td', {}, el('div', { class: 'empty', text: '暂无答卷明细' }))));
    items.forEach(function (item) {
      tbody.appendChild(el('tr', {},
        el('td', { text: '#' + (item.id || item.record_id || '—') }),
        el('td', { text: summarizeAnswers(item.answers) }),
        el('td', { text: item.status || 'valid' }),
        el('td', { class: 'muted', text: formatDate(item.submitted_at || item.created_at) })
      ));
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
