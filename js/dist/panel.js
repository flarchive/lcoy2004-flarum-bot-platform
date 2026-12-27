    (function () {
        'use strict';

        var BP = window.__BP__;
        var state = {
            accounts: BP.accounts.map(function (a) {
                return {
                    userId: a.userId,
                    username: a.username,
                    isEnabled: a.isEnabled,
                    priority: a.priority || 50,
                    persona: a.persona,
                    tasks: a.tasks.map(function (t) { return { key: t.key, config: normalizeConfig(t.config) }; })
                };
            })
        };

        var taskMap = {};
        BP.tasks.forEach(function (t) { taskMap[t.key] = t; });

        // 论坛标签（由服务端按需读取）：id / slug / 名称索引，供标签选择器使用。
        var tags = Array.isArray(BP.tags) ? BP.tags : [];
        var tagById = {};
        var tagByRef = {};
        var tagDrag = null;      // { kind: 'tag', tag } | { kind: 'chip', key }

        var drag = null;         // { key, fromUserId }
        var saveTimers = {};
        // 当前打开的任务配置抽屉：{ account, task } | null。
        var configDrawer = null;
        // 「+」点击添加时的目标任务 key（null 表示没有展开选择器）。
        var pickerKey = null;

        // -- 工具 ---------------------------------------------------------

        function toast(message, kind) {
            var el = document.getElementById('bp-toast');
            // 内嵌在 admin SPA 里：切换标签页后面板 DOM 可能已卸载。
            if (!el) return;
            el.textContent = message;
            el.className = 'BpToast BpToast--show' + (kind ? ' BpToast--' + kind : '');
            clearTimeout(toast._t);
            toast._t = setTimeout(function () {
                el.className = 'BpToast';
            }, 2600);
        }

        function el(tag, className, text) {
            var node = document.createElement(tag);
            if (className) node.className = className;
            if (text !== undefined) node.textContent = text;
            return node;
        }

        function post(payload) {
            return postTo(BP.endpoint, payload);
        }

        /** 统一的写请求：admin 面板与 API 路由共用 CSRF 头。 */
        function postTo(url, payload) {
            return fetch(url, {
                method: 'POST',
                credentials: 'same-origin',
                headers: {
                    'Content-Type': 'application/json',
                    'X-CSRF-Token': BP.csrf,
                    'Accept': 'application/json'
                },
                body: JSON.stringify(payload)
            }).then(function (res) {
                return res.json().catch(function () { return {}; }).then(function (json) {
                    if (!res.ok || json.ok !== true) {
                        throw new Error(json.error || ('HTTP ' + res.status));
                    }
                    return json;
                });
            });
        }

        /** 立即运行一次（入队，不等 cron）；便于扩展作者验证任务。 */
        function runTask(account, key) {
            // 先落库尚未保存的拖拽/配置改动，否则后端可能仍看不到刚挂上的任务。
            flushSave(account)
                .then(function () {
                    return postTo(BP.runEndpoint, { taskKey: key, userId: account.userId });
                })
                .then(function (json) {
                    var run = (json.queued && json.queued[0]) || null;
                    toast(run
                        ? '已入队（运行 #' + run.runId + '），正在刷新运行记录'
                        : '未入队：' + JSON.stringify(json.skipped || []), run ? 'ok' : 'error');
                    if (run) loadRuns(runsState.page);
                })
                .catch(function (err) {
                    toast('触发失败：' + err.message, 'error');
                });
        }

        function findAccount(userId) {
            for (var i = 0; i < state.accounts.length; i++) {
                if (state.accounts[i].userId === userId) return state.accounts[i];
            }
            return null;
        }

        function taskMeta(task) {
            var bits = [];
            if (task.schedule) bits.push('cron ' + task.schedule);
            if (task.events && task.events.length) bits.push('事件 ' + task.events.length + ' 个');
            if (task.capabilities && task.capabilities.length) bits.push('需要 ' + task.capabilities.join(', '));
            return bits.join(' · ');
        }

        /** 任务来源扩展（用于回答「扩展是否成功加载」）。 */
        function taskSource(task) {
            return (task.source && task.source.title) || '未知来源';
        }

        function hasSchema(task) {
            return !!(task.schema && Object.keys(task.schema).length);
        }

        function assignedCount(key) {
            return state.accounts.filter(function (a) {
                return a.tasks.some(function (t) { return t.key === key; });
            }).length;
        }

        /** 任务池统计：任务数 + 来源扩展数。 */
        function renderPoolSummary() {
            var elSum = document.getElementById('bp-pool-summary');
            if (!elSum) return;

            var extensions = {};
            BP.tasks.forEach(function (t) {
                var id = (t.source && t.source.id) || taskSource(t);
                extensions[id] = true;
            });

            var extCount = Object.keys(extensions).length;

            elSum.textContent = BP.tasks.length === 0
                ? ''
                : '加载 ' + BP.tasks.length + ' 个任务 · ' + extCount + ' 个扩展';
        }

        // -- 渲染 ---------------------------------------------------------

        function renderPool() {
            var pool = document.getElementById('bp-pool');
            pool.innerHTML = '';

            BP.tasks.forEach(function (task) {
                var card = el('div', 'BpTask BpTask--pool');
                card.draggable = true;
                card.dataset.key = task.key;

                var body = el('div', 'BpTaskBody');
                body.appendChild(el('span', 'BpTaskName', task.label));
                body.appendChild(el('span', 'BpTaskMeta', taskMeta(task) || '无调度声明'));
                // 来源扩展：一眼确认该扩展是否成功加载。
                body.appendChild(el('span', 'BpTaskSource', '来自 ' + taskSource(task)));

                var count = assignedCount(task.key);
                var badge = el('span', 'BpTaskBadge', count > 0 ? '已分配 ' + count : '未分配');

                // 拖拽是首选，但触摸屏、键盘与自动化环境无法触发 HTML5 DnD，
                // 因此提供等价的「+ 点击添加」入口。
                var addBtn = el('button', 'BpTaskAction BpTaskAdd', '+');
                addBtn.type = 'button';
                addBtn.title = '添加到机器人（不拖拽也可用）';
                addBtn.addEventListener('click', function (ev) {
                    ev.stopPropagation();
                    pickerKey = pickerKey === task.key ? null : task.key;
                    renderPool();
                });

                card.appendChild(body);
                card.appendChild(badge);
                card.appendChild(addBtn);

                if (pickerKey === task.key) {
                    card.appendChild(renderPicker(task));
                }

                card.addEventListener('dragstart', function (ev) {
                    drag = { key: task.key, fromUserId: 0 };
                    card.classList.add('BpDragging');
                    ev.dataTransfer.effectAllowed = 'copy';
                    ev.dataTransfer.setData('text/plain', task.key);
                });

                card.addEventListener('dragend', function () {
                    card.classList.remove('BpDragging');
                });

                pool.appendChild(card);
            });

            document.getElementById('bp-pool-empty').hidden = BP.tasks.length > 0;
            renderPoolSummary();
        }

        /** 「+」展开的机器人选择器：点击即可分配，不依赖拖拽。 */
        function renderPicker(task) {
            var box = el('div', 'BpPicker');
            box.appendChild(el('span', 'BpPickerTitle', '添加到：'));

            if (state.accounts.length === 0) {
                box.appendChild(el('span', 'BpPickerEmpty', '还没有机器人账号，先在右侧机器人面板添加。'));
                return box;
            }

            state.accounts.forEach(function (acc) {
                var taken = acc.tasks.some(function (t) { return t.key === task.key; });

                var btn = el('button', 'BpPickerItem', acc.username + ' #' + acc.userId + (taken ? ' ✓' : ''));
                btn.type = 'button';
                btn.disabled = taken;
                btn.title = taken ? '该机器人已启用此任务' : '添加到该机器人';

                btn.addEventListener('click', function (ev) {
                    ev.stopPropagation();
                    pickerKey = null;
                    attachTask(acc, task.key, acc.tasks.length);
                });

                box.appendChild(btn);
            });

            return box;
        }

        function renderBots() {
            var host = document.getElementById('bp-bots');
            host.innerHTML = '';

            state.accounts.forEach(function (account) {
                host.appendChild(renderBot(account));
            });

            var summary = document.getElementById('bp-bot-summary');
            if (summary) {
                var enabled = state.accounts.filter(function (a) { return a.isEnabled; }).length;
                summary.textContent = state.accounts.length > 0
                    ? state.accounts.length + ' 个 · 启用 ' + enabled
                    : '';
            }

            document.getElementById('bp-bots-empty').hidden = state.accounts.length > 0;
        }

        function renderBot(account) {
            var card = el('article', 'BpBot' + (account.isEnabled ? '' : ' BpBot--off'));

            // 头部：身份信息 / 权重 / 启停 / 移除
            var head = el('div', 'BpBotHead');

            var identity = el('div', 'BpBotId');
            identity.appendChild(el(
                'span',
                'BpBotAvatar',
                account.username ? account.username.charAt(0).toUpperCase() : '?'
            ));

            var idText = el('div', 'BpBotIdText');
            var name = el('div', 'BpBotName', account.username);
            name.appendChild(el('small', '', '#' + account.userId));

            var sub = el('div', 'BpBotSub');
            var statusTag = el(
                'span',
                'BpTag ' + (account.isEnabled ? 'BpTag--on' : 'BpTag--off'),
                account.isEnabled ? '已启用' : '已停用'
            );
            sub.appendChild(statusTag);
            var customCount = customConfigCount(account);
            sub.appendChild(el(
                'span',
                '',
                account.tasks.length + ' 个任务' + (customCount > 0 ? ' · ' + customCount + ' 个已配置' : '')
            ));

            idText.appendChild(name);
            idText.appendChild(sub);
            identity.appendChild(idText);

            var controls = el('div', 'BpBotControls');

            // 调度权重 1..100：Drain 每波按此降序领取运行，权重大者
            // 优先占用并发槽位，同权重保持触发顺序。
            var priorityField = el('label', 'BpWeightField');
            priorityField.appendChild(el('span', 'BpControlLabel', '权重'));

            var priority = document.createElement('input');
            priority.type = 'number';
            priority.min = '1';
            priority.max = '100';
            priority.step = '1';
            priority.className = 'BpPriority';
            priority.title = '调度权重 1-100，越大越先启动（默认 50）';
            priority.value = String(account.priority || 50);
            priority.addEventListener('change', function () {
                var next = Math.min(100, Math.max(1, parseInt(priority.value, 10) || 50));
                priority.value = String(next);

                if (next === (account.priority || 50)) return;

                post({ action: 'priority', userId: account.userId, priority: next })
                    .then(function () {
                        account.priority = next;
                        toast('权重已保存', 'ok');
                    })
                    .catch(function (err) {
                        priority.value = String(account.priority || 50);
                        toast('保存失败：' + err.message, 'error');
                    });
            });
            priorityField.appendChild(priority);

            var switchLabel = el('label', 'BpSwitch');
            var toggle = document.createElement('input');
            toggle.type = 'checkbox';
            toggle.checked = account.isEnabled;
            toggle.addEventListener('change', function () {
                var next = toggle.checked;
                post({ action: 'toggle', userId: account.userId, isEnabled: next })
                    .then(function () {
                        account.isEnabled = next;
                        statusTag.className = 'BpTag ' + (next ? 'BpTag--on' : 'BpTag--off');
                        statusTag.textContent = next ? '已启用' : '已停用';
                        toast(next ? '已启用该机器人' : '已停用该机器人', 'ok');
                    })
                    .catch(function (err) {
                        toggle.checked = !next;
                        toast('保存失败：' + err.message, 'error');
                    });
            });
            switchLabel.appendChild(toggle);
            switchLabel.appendChild(document.createTextNode('启用'));

            var remove = el('button', 'BpButton BpButton--danger BpButton--sm', '移除');
            remove.type = 'button';
            remove.addEventListener('click', function () {
                if (!confirm('确定移除机器人「' + account.username + '」？\n只删除平台接管声明，不会删除该用户。')) return;

                remove.disabled = true;
                post({ action: 'remove', userId: account.userId })
                    .then(function () { window.location.reload(); })
                    .catch(function (err) {
                        remove.disabled = false;
                        toast('移除失败：' + err.message, 'error');
                    });
            });

            controls.appendChild(priorityField);
            controls.appendChild(switchLabel);
            controls.appendChild(remove);

            head.appendChild(identity);
            head.appendChild(controls);

            // 主体：人格 / 已启用任务列表
            var body = el('div', 'BpBotBody');

            var personaField = el('label', 'BpField');
            personaField.appendChild(el('span', 'BpFieldLabel', '人格 / 备注'));

            var persona = document.createElement('input');
            persona.className = 'BpFieldInput BpPersonaInput';
            persona.type = 'text';
            persona.placeholder = '任务可读取该说明，可为空';
            persona.value = account.persona || '';
            persona.addEventListener('change', function () {
                var value = persona.value;
                post({ action: 'persona', userId: account.userId, persona: value })
                    .then(function () {
                        account.persona = value;
                        toast('人格已保存', 'ok');
                    })
                    .catch(function (err) { toast('保存失败：' + err.message, 'error'); });
            });
            personaField.appendChild(persona);

            var listHead = el('div', 'BpTaskListHead');
            listHead.appendChild(el('span', 'BpListTitle', '已启用任务'));
            listHead.appendChild(el('span', 'BpCount', String(account.tasks.length)));
            listHead.appendChild(el('span', 'BpListHint', '拖动可调整顺序'));

            var drop = el('div', 'BpDrop');
            drop.dataset.userId = String(account.userId);

            var list = el('div', 'BpDropTasks');

            if (account.tasks.length === 0) {
                list.appendChild(el('div', 'BpDropEmpty', '还没有启用任务：从左侧把任务拖到这里，或点任务右侧的「+」添加。'));
            }

            account.tasks.forEach(function (task, index) {
                list.appendChild(renderAssigned(account, task, index));
            });

            drop.appendChild(list);

            // 拖拽进入（池 → 机器人，任务排序）
            drop.addEventListener('dragover', function (ev) {
                if (!drag) return;
                ev.preventDefault();
                ev.dataTransfer.dropEffect = drag.fromUserId === 0 ? 'copy' : 'move';
                drop.classList.add('BpDropActive');

                highlightInsert(drop, list, ev.clientY);
            });

            drop.addEventListener('dragleave', function (ev) {
                if (ev.target === drop) {
                    drop.classList.remove('BpDropActive');
                    clearInsert(list);
                }
            });

            drop.addEventListener('drop', function (ev) {
                ev.preventDefault();
                drop.classList.remove('BpDropActive');

                var index = insertIndex(list, ev.clientY);
                clearInsert(list);

                if (!drag) return;

                var payload = drag;
                drag = null;

                if (payload.fromUserId === account.userId) {
                    moveWithin(account, payload.key, index);
                } else if (payload.fromUserId === 0) {
                    attachTask(account, payload.key, index);
                } else {
                    moveAcross(payload.fromUserId, account, payload.key, index);
                }
            });

            body.appendChild(personaField);
            body.appendChild(listHead);
            body.appendChild(drop);

            card.appendChild(head);
            card.appendChild(body);

            return card;
        }

        function renderAssigned(account, task, index) {
            var def = taskMap[task.key];

            var wrap = el('div', 'BpTaskWrap');

            var card = el('div', 'BpTask BpTask--assigned' + (def ? '' : ' BpTask--missing'));
            card.draggable = true;
            card.dataset.key = task.key;

            var body = el('div', 'BpTaskBody');
            var nameRow = el('div', 'BpTaskNameRow');
            nameRow.appendChild(el('span', 'BpTaskName', def ? def.label : task.key + '（未注册）'));

            if (def && hasSchema(def)) {
                var configured = hasCustomConfig(task);
                nameRow.appendChild(el(
                    'span',
                    'BpTaskConfigState' + (configured ? ' BpTaskConfigState--set' : ''),
                    configured ? '已配置' : '默认'
                ));
            }

            body.appendChild(nameRow);
            body.appendChild(el('span', 'BpTaskMeta', def ? (taskMeta(def) || '无调度声明') : '提供该任务的扩展可能已被禁用或移除'));
            body.appendChild(el('span', 'BpTaskSource', def ? '来自 ' + taskSource(def) : '来源未知'));

            var actions = el('div', 'BpTaskActions');

            // 立即运行：入队一次真实执行，便于扩展作者验证。
            if (def) {
                var runBtn = el('button', 'BpTaskAction', '运行');
                runBtn.type = 'button';
                runBtn.title = '立即运行一次（入队，不等 cron）';
                runBtn.addEventListener('click', function (ev) {
                    ev.stopPropagation();
                    runTask(account, task.key);
                });
                actions.appendChild(runBtn);
            }

            // 配置：仅当任务声明了 configSchema 时才出现；复杂表单进抽屉承载。
            if (def && hasSchema(def)) {
                var configBtn = el('button', 'BpTaskAction', '配置');
                configBtn.type = 'button';
                configBtn.title = '编辑该机器人的任务配置';
                configBtn.addEventListener('click', function (ev) {
                    ev.stopPropagation();
                    openConfigDrawer(account, task);
                });
                actions.appendChild(configBtn);
            }

            var remove = el('button', 'BpTaskRemove', '×');
            remove.type = 'button';
            remove.title = '禁用该任务';
            remove.addEventListener('click', function (ev) {
                ev.stopPropagation();
                detachTask(account, task.key);
            });
            actions.appendChild(remove);

            card.appendChild(el('span', 'BpOrder', String(index + 1)));
            card.appendChild(body);
            card.appendChild(actions);

            card.addEventListener('dragstart', function (ev) {
                drag = { key: task.key, fromUserId: account.userId };
                card.classList.add('BpDragging');
                ev.dataTransfer.effectAllowed = 'move';
                ev.dataTransfer.setData('text/plain', task.key);
            });

            card.addEventListener('dragend', function () {
                card.classList.remove('BpDragging');
            });

            wrap.appendChild(card);

            return wrap;
        }

        // -- 任务配置抽屉 ----------------------------------------------------

        /** 该机器人的这个任务是否已有自定义配置值（未改动过 schema 默认值不算）。 */
        function hasCustomConfig(task) {
            var cfg = normalizeConfig(task.config);
            return Object.keys(cfg).some(function (key) {
                var value = cfg[key];
                return value !== undefined && value !== null && value !== '';
            });
        }

        function customConfigCount(account) {
            return account.tasks.filter(function (task) {
                var def = taskMap[task.key];
                return !!(def && hasSchema(def) && hasCustomConfig(task));
            }).length;
        }

        function openConfigDrawer(account, task) {
            var def = taskMap[task.key];
            if (!def || !hasSchema(def)) return;

            var drawer = document.getElementById('bp-drawer');
            var backdrop = document.getElementById('bp-drawer-backdrop');
            var title = document.getElementById('bp-drawer-title');
            var sub = document.getElementById('bp-drawer-sub');
            var body = document.getElementById('bp-drawer-body');
            if (!drawer || !backdrop || !title || !sub || !body) return;

            configDrawer = { account: account, task: task };

            title.textContent = def.label || task.key;
            sub.textContent = account.username + ' #' + account.userId + ' · 修改后自动保存';

            body.innerHTML = '';
            body.appendChild(renderConfigForm(account, task, def));

            backdrop.hidden = false;
            drawer.hidden = false;
            drawer.setAttribute('aria-hidden', 'false');

            var closeBtn = document.getElementById('bp-drawer-close');
            if (closeBtn) closeBtn.focus();
        }

        function closeConfigDrawer() {
            var drawer = document.getElementById('bp-drawer');
            var backdrop = document.getElementById('bp-drawer-backdrop');
            if (!drawer || drawer.hidden) return;

            // 输入框的 change 事件在失焦时触发；先 blur 再保存，避免最后一次编辑丢失。
            var active = document.activeElement;
            if (active && drawer.contains(active) && typeof active.blur === 'function') active.blur();

            drawer.hidden = true;
            drawer.setAttribute('aria-hidden', 'true');
            backdrop.hidden = true;

            var closing = configDrawer;
            configDrawer = null;

            if (closing) {
                // 配置修改走 180ms 防抖；关闭时立即落库并刷新卡片上的「已配置」标记。
                flushSave(closing.account).then(function () {
                    if (!configDrawer) renderBots();
                }).catch(function () {});
            }
        }

        (function bindConfigDrawer() {
            var closeBtn = document.getElementById('bp-drawer-close');
            var backdrop = document.getElementById('bp-drawer-backdrop');

            if (closeBtn) closeBtn.addEventListener('click', closeConfigDrawer);
            if (backdrop) backdrop.addEventListener('click', closeConfigDrawer);
            document.addEventListener('keydown', function (ev) {
                if (ev.key === 'Escape' && configDrawer) closeConfigDrawer();
            });
        })();

        // -- 标签索引与工具 --------------------------------------------------

        /** 服务端空配置会被 JSON 序列化成 []：统一归一为对象，避免字段写到数组上后保存丢失。 */
        function normalizeConfig(cfg) {
            return cfg && typeof cfg === 'object' && !Array.isArray(cfg) ? cfg : {};
        }

        /** 建立标签索引：ID、slug、去前缀 slug、名称都能反查到标签。 */
        function buildTagIndex() {
            tagById = {};
            tagByRef = {};

            tags.forEach(function (tag) {
                var id = String(tag.id);
                tagById[id] = tag;

                if (!tagByRef[id]) tagByRef[id] = tag;

                if (tag.slug) {
                    var slug = String(tag.slug);

                    if (!tagByRef[slug]) tagByRef[slug] = tag;

                    // Flarum 2 的 slug 形如 "3-general"：同时兼容只写后半段。
                    var dash = slug.indexOf('-');
                    if (dash > 0) {
                        var plain = slug.slice(dash + 1);
                        if (plain && !tagByRef[plain]) tagByRef[plain] = tag;
                    }
                }

                if (tag.name && !tagByRef[tag.name]) tagByRef[tag.name] = tag;
            });
        }

        function tagParents(tag) {
            var chain = [];
            var cursor = tag;
            var guard = 0;

            while (cursor && cursor.parentId && tagById[String(cursor.parentId)] && guard < 20) {
                cursor = tagById[String(cursor.parentId)];
                chain.unshift(cursor);
                guard += 1;
            }

            return chain;
        }

        function tagMeta(tag) {
            var bits = [];

            if (tag.slug) bits.push('#' + tag.slug);

            var parents = tagParents(tag).map(function (parent) { return parent.name; });
            if (parents.length) bits.push(parents.join(' / '));

            return bits.join(' · ');
        }

        function tagFlags(tag) {
            var flags = [];
            if (tag.isHidden) flags.push('隐藏');
            if (tag.isRestricted) flags.push('受限');

            return flags;
        }

        /** 搜索标签：名称包含关键词，或 slug 的某一段以关键词开头（避免子串误伤）。 */
        function tagMatchesSearch(tag, keyword) {
            if (!keyword) return true;

            if (String(tag.name || '').toLowerCase().indexOf(keyword) !== -1) return true;

            var slug = String(tag.slug || '').toLowerCase();
            if (!slug) return false;

            return slug.split(/[-_/\s]+/).some(function (part) {
                var plain = part.replace(/^\d+/, '');

                return part.indexOf(keyword) === 0 || (plain !== '' && plain.indexOf(keyword) === 0);
            });
        }

        /** 配置值兼容旧格式：逗号分隔字符串，或数组。 */
        function rawTagTokens(value) {
            var list = Array.isArray(value) ? value : String(value == null ? '' : value).split(',');

            return list
                .map(function (v) { return String(v == null ? '' : v).trim(); })
                .filter(Boolean);
        }

        /** 按 ID / slug / 名称解析配置里保存的历史值。 */
        function resolveTagToken(token) {
            return tagByRef[token] || tagById[token] || null;
        }

        // -- 任务配置表单 ----------------------------------------------------

        /**
         * 按任务的 getConfigSchema() 生成配置表单。
         *
         * 字段声明：label（短标题，缺省回退 description / 字段名）、
         * description（说明文案）、required（星号提示）、type（string /
         * number / boolean / select（带 options）/ textarea / tag / tags）。
         * tag 与 tags 使用读取自论坛的标签选择器，无需手填 slug 或 ID。
         */
        function renderConfigForm(account, task, def) {
            var schema = def.schema || {};
            task.config = normalizeConfig(task.config);

            var wrap = el('section', 'BpConfig');

            var head = el('div', 'BpConfigHead');
            var title = el('div', 'BpConfigTitle', '任务配置');
            title.appendChild(el('span', '', def.label));
            head.appendChild(title);
            head.appendChild(el('span', 'BpConfigState', '修改后自动保存'));
            wrap.appendChild(head);

            var body = el('div', 'BpConfigBody');

            Object.keys(schema).forEach(function (name) {
                var field = schema[name] || {};
                var type = field.type || 'string';
                // 兼容旧 schema：没有 label 时把 description 当标题，不重复展示说明。
                var labelText = field.label || field.description || name;
                var helpText = field.label && field.description ? field.description : '';

                body.appendChild(renderField(account, task, name, field, type, labelText, helpText));
            });

            wrap.appendChild(body);

            return wrap;
        }

        function renderField(account, task, name, field, type, labelText, helpText) {
            if (type === 'boolean') {
                var checkRow = el('label', 'BpCheckRow');

                var check = document.createElement('input');
                check.type = 'checkbox';
                // 未显式保存过时按 schema 的 default 展示，别把默认 true 画成未勾选。
                check.checked = task.config[name] != null ? !!task.config[name] : !!field.default;
                check.addEventListener('change', function () {
                    task.config[name] = check.checked;
                    persist(account);
                });

                var checkText = el('span', 'BpCheckText');
                var checkTitle = el('span', 'BpFieldLabel', labelText);
                if (field.required) checkTitle.appendChild(el('span', 'BpFieldReq', ' *'));
                checkText.appendChild(checkTitle);
                if (helpText) checkText.appendChild(el('span', 'BpFieldHelp', helpText));

                checkRow.appendChild(check);
                checkRow.appendChild(checkText);

                return checkRow;
            }

            var fieldWrap = el('div', 'BpField');

            var fieldHead = el('div', 'BpFieldHead');
            var label = el('span', 'BpFieldLabel', labelText);
            if (field.required) label.appendChild(el('span', 'BpFieldReq', ' *'));
            fieldHead.appendChild(label);
            fieldWrap.appendChild(fieldHead);

            if (helpText) fieldWrap.appendChild(el('p', 'BpFieldHelp', helpText));

            if (type === 'tag' || type === 'tags') {
                fieldWrap.appendChild(renderTagPicker(account, task, name, field, type === 'tags'));

                return fieldWrap;
            }

            var input;

            if (type === 'number') {
                input = document.createElement('input');
                input.type = 'number';
                input.value = task.config[name] != null ? task.config[name] : (field.default != null ? field.default : '');
            } else if (field.options && typeof field.options === 'object') {
                input = document.createElement('select');
                Object.keys(field.options).forEach(function (optValue) {
                    var opt = document.createElement('option');
                    opt.value = optValue;
                    opt.textContent = field.options[optValue];
                    input.appendChild(opt);
                });
                input.value = task.config[name] != null ? task.config[name] : (field.default != null ? field.default : '');
            } else if (type === 'textarea') {
                input = document.createElement('textarea');
                input.rows = 3;
                input.value = task.config[name] != null ? task.config[name] : (field.default != null ? field.default : '');
            } else {
                input = document.createElement('input');
                input.type = 'text';
                input.value = task.config[name] != null ? task.config[name] : (field.default != null ? field.default : '');
                input.placeholder = field.placeholder != null
                    ? String(field.placeholder)
                    : (field.default != null ? String(field.default) : '');
            }

            input.className = 'BpFieldInput';
            input.setAttribute('aria-label', labelText);
            input.addEventListener('change', function () {
                task.config[name] = type === 'number'
                    ? (input.value === '' ? null : Number(input.value))
                    : input.value;

                persist(account);
            });

            fieldWrap.appendChild(input);

            return fieldWrap;
        }

        /**
         * 标签选择器：左侧读取自论坛的标签列表（支持搜索），右侧为已选区。
         * 支持点击增删与 HTML5 拖入；多选时可在已选区拖动调整顺序。
         * 保存格式保持兼容：单选存标签 ID，多选存英文逗号分隔的标签 ID 列表。
         * 历史配置里无法匹配的旧值保留为警告项，由管理员决定是否移除。
         */
        function renderTagPicker(account, task, name, field, multiple) {
            var rawValue = task.config[name] != null ? task.config[name] : field.default;
            var selected = [];
            var seen = {};

            function entryKey(item) {
                return item.tag ? 'id:' + item.tag.id : 'raw:' + item.raw;
            }

            rawTagTokens(rawValue).forEach(function (token) {
                var tag = resolveTagToken(token);
                var item = tag ? { tag: tag, raw: '' } : { tag: null, raw: token };
                var key = entryKey(item);

                if (seen[key]) return;
                seen[key] = true;
                selected.push(item);
            });

            var searchText = '';

            var picker = el('div', 'BpTagPicker');

            // 左侧：论坛标签列表（点击选择 / 拖拽来源）
            var pool = el('div', 'BpTagPane');
            var poolHead = el('div', 'BpTagPaneHead');
            poolHead.appendChild(el('span', 'BpTagPaneTitle', '论坛标签'));
            var poolCount = el('span', 'BpTagCount', String(tags.length));
            poolHead.appendChild(poolCount);

            if (tags.length > 0) {
                var search = document.createElement('input');
                search.type = 'search';
                search.className = 'BpTagSearch';
                search.placeholder = '搜索标签';
                search.setAttribute('aria-label', '搜索标签');
                search.addEventListener('input', function () {
                    searchText = search.value.trim().toLowerCase();
                    renderPool();
                    // 过滤条件变化后回到列表顶部，避免停留在旧滚动位置裁掉第一个匹配项。
                    poolList.scrollTop = 0;
                });
                poolHead.appendChild(search);
            }

            var poolList = el('div', 'BpTagList');
            pool.appendChild(poolHead);
            pool.appendChild(poolList);

            // 右侧：已选标签（拖入区）
            var chosen = el('div', 'BpTagPane');
            var chosenHead = el('div', 'BpTagPaneHead');
            chosenHead.appendChild(el('span', 'BpTagPaneTitle', multiple ? '已选标签' : '已选目标标签'));
            var chosenCount = el('span', 'BpTagCount', '0');
            chosenHead.appendChild(chosenCount);
            chosen.appendChild(chosenHead);

            var drop = el('div', 'BpTagDrop');
            chosen.appendChild(drop);

            picker.appendChild(pool);
            picker.appendChild(chosen);

            function isChosen(tag) {
                return selected.some(function (item) {
                    return item.tag && String(item.tag.id) === String(tag.id);
                });
            }

            function serialize() {
                return selected.map(function (item) {
                    return item.tag ? String(item.tag.id) : item.raw;
                }).join(',');
            }

            function commit() {
                task.config[name] = serialize();
                persist(account);
            }

            function refresh() {
                renderPool();
                renderChosen();
            }

            function clickOption(tag) {
                if (!multiple) {
                    if (selected.length === 1 && selected[0].tag && String(selected[0].tag.id) === String(tag.id)) return;
                    selected = [{ tag: tag, raw: '' }];
                } else if (isChosen(tag)) {
                    selected = selected.filter(function (item) {
                        return !(item.tag && String(item.tag.id) === String(tag.id));
                    });
                } else {
                    selected.push({ tag: tag, raw: '' });
                }

                refresh();
                commit();
            }

            function dropTagAt(tag, index) {
                var at = Math.max(0, Math.min(index == null ? selected.length : index, selected.length));

                if (!multiple) {
                    if (selected.length === 1 && selected[0].tag && String(selected[0].tag.id) === String(tag.id)) return;
                    selected = [{ tag: tag, raw: '' }];
                } else {
                    var existing = -1;
                    selected.forEach(function (item, i) {
                        if (item.tag && String(item.tag.id) === String(tag.id)) existing = i;
                    });

                    if (existing >= 0) {
                        var moved = selected.splice(existing, 1)[0];
                        if (at > existing) at -= 1;
                        selected.splice(Math.min(at, selected.length), 0, moved);
                    } else {
                        selected.splice(at, 0, { tag: tag, raw: '' });
                    }
                }

                refresh();
                commit();
            }

            function moveChip(key, index) {
                var from = -1;
                selected.forEach(function (item, i) { if (entryKey(item) === key) from = i; });
                if (from < 0) return;

                var item = selected.splice(from, 1)[0];
                var at = Math.max(0, Math.min(index, selected.length));

                if (at > from) at -= 1;

                selected.splice(Math.min(at, selected.length), 0, item);

                // 拖动后清掉可能残留的插入指示线。
                clearTagDropState();
                refresh();
                commit();
            }

            function removeEntry(key) {
                selected = selected.filter(function (item) { return entryKey(item) !== key; });
                refresh();
                commit();
            }

            function renderPool() {
                poolList.innerHTML = '';

                if (tags.length === 0) {
                    poolCount.textContent = '0';
                    poolList.appendChild(el('div', 'BpTagEmpty', '未读取到论坛标签（flarum/tags 未启用，或站点还没有标签）。'));

                    return;
                }

                var matched = tags.filter(function (tag) {
                    return tagMatchesSearch(tag, searchText);
                });

                poolCount.textContent = matched.length === tags.length
                    ? String(tags.length)
                    : matched.length + '/' + tags.length;

                if (matched.length === 0) {
                    poolList.appendChild(el('div', 'BpTagEmpty', '没有匹配「' + searchText + '」的标签。'));

                    return;
                }

                matched.forEach(function (tag) {
                    var chosenNow = isChosen(tag);
                    // 用 div 而非 button：部分浏览器对原生表单控件禁用拖拽，div 才能稳定触发 dragstart。
                    var option = el('div', 'BpTagOption' + (chosenNow ? ' is-selected' : ''));
                    option.setAttribute('role', 'button');
                    option.tabIndex = 0;
                    option.draggable = true;
                    option.title = multiple
                        ? (chosenNow ? '点击取消选择，或拖到已选区域调整顺序' : '点击选择，或拖到已选区域')
                        : (chosenNow ? '当前已选' : '点击选择，或拖到已选区域');

                    var dot = el('span', 'BpTagDot');
                    if (tag.color) dot.style.background = tag.color;
                    option.appendChild(dot);

                    var body = el('span', 'BpTagOptionBody');
                    body.appendChild(el('span', 'BpTagOptionName', tag.name || ('#' + tag.id)));
                    var meta = tagMeta(tag);
                    if (meta) body.appendChild(el('span', 'BpTagOptionMeta', meta));
                    option.appendChild(body);

                    tagFlags(tag).forEach(function (flag) {
                        option.appendChild(el('span', 'BpTagFlag', flag));
                    });

                    option.addEventListener('click', function () {
                        clickOption(tag);
                    });

                    option.addEventListener('keydown', function (ev) {
                        if (ev.key === 'Enter' || ev.key === ' ') {
                            ev.preventDefault();
                            clickOption(tag);
                        }
                    });

                    option.addEventListener('dragstart', function (ev) {
                        tagDrag = { kind: 'tag', tag: tag };
                        option.classList.add('is-dragging');
                        ev.dataTransfer.effectAllowed = 'copyMove';
                        ev.dataTransfer.setData('text/plain', String(tag.id));
                    });

                    option.addEventListener('dragend', function () {
                        option.classList.remove('is-dragging');
                        tagDrag = null;
                        clearTagDropState();
                    });

                    poolList.appendChild(option);
                });
            }

            function renderChosen() {
                drop.innerHTML = '';
                chosenCount.textContent = String(selected.length);
                chosenCount.className = 'BpTagCount' + (field.required && selected.length === 0 ? ' BpTagCount--warn' : '');

                if (selected.length === 0) {
                    drop.appendChild(el('div', 'BpTagDropEmpty', multiple
                        ? '尚未选择标签。点击标签列表中的标签，或直接拖到这里；可多选并拖动排序。'
                        : '尚未选择标签。点击标签列表中的标签，或直接拖到这里（只能选 1 个）。'));

                    return;
                }

                selected.forEach(function (item) {
                    var key = entryKey(item);
                    var chip = el('div', 'BpTagChip'
                        + (multiple ? '' : ' BpTagChip--static')
                        + (item.tag ? '' : ' BpTagChip--warn'));
                    chip.draggable = multiple;
                    chip.dataset.key = key;

                    if (item.tag) {
                        var dot = el('span', 'BpTagDot');
                        if (item.tag.color) dot.style.background = item.tag.color;
                        chip.appendChild(dot);

                        var body = el('span', 'BpTagChipBody');
                        body.appendChild(el('span', 'BpTagChipName', item.tag.name || ('#' + item.tag.id)));
                        var meta = tagMeta(item.tag);
                        if (meta) body.appendChild(el('span', 'BpTagChipMeta', meta));
                        chip.appendChild(body);
                    } else {
                        var warnBody = el('span', 'BpTagChipBody');
                        warnBody.appendChild(el('span', 'BpTagChipName', item.raw));
                        warnBody.appendChild(el('span', 'BpTagChipMeta', '论坛中不存在该标签（可能已删除，或为历史手填值）'));
                        chip.appendChild(warnBody);
                    }

                    var remove = el('button', 'BpTagChipRemove', '×');
                    remove.type = 'button';
                    remove.title = '移除该标签';
                    remove.setAttribute('aria-label', '移除标签');
                    remove.addEventListener('click', function (ev) {
                        ev.stopPropagation();
                        removeEntry(key);
                    });
                    chip.appendChild(remove);

                    if (multiple) {
                        chip.addEventListener('dragstart', function (ev) {
                            tagDrag = { kind: 'chip', key: key };
                            chip.classList.add('is-dragging');
                            ev.dataTransfer.effectAllowed = 'move';
                            ev.dataTransfer.setData('text/plain', item.raw || String(item.tag && item.tag.id));
                        });

                        chip.addEventListener('dragend', function () {
                            chip.classList.remove('is-dragging');
                            tagDrag = null;
                            clearTagDropState();
                        });
                    }

                    drop.appendChild(chip);
                });
            }

            function clearTagDropState() {
                drop.classList.remove('BpTagDrop--active');
                clearInsert(drop);
            }

            // dragenter 也要接受拖拽：某些环境（触控板/自动化）进入落点后立刻松开，
            // 不会再有 dragover，若只在 dragover 里 preventDefault 则 drop 不会被触发。
            drop.addEventListener('dragenter', function (ev) {
                if (!tagDrag) return;
                ev.preventDefault();
                ev.dataTransfer.dropEffect = tagDrag.kind === 'tag' && multiple ? 'copy' : 'move';
                drop.classList.add('BpTagDrop--active');
            });

            drop.addEventListener('dragover', function (ev) {
                if (!tagDrag) return;
                ev.preventDefault();
                ev.dataTransfer.dropEffect = tagDrag.kind === 'tag' && multiple ? 'copy' : 'move';
                drop.classList.add('BpTagDrop--active');

                clearInsert(drop);
                var index = dropIndexIn(drop, '.BpTagChip', ev.clientY);
                var chips = Array.prototype.slice.call(drop.querySelectorAll('.BpTagChip'));
                var line = el('div', 'BpInsert');
                if (index >= chips.length) {
                    drop.appendChild(line);
                } else {
                    drop.insertBefore(line, chips[index]);
                }
            });

            drop.addEventListener('dragleave', function (ev) {
                if (ev.relatedTarget && drop.contains(ev.relatedTarget)) return;
                drop.classList.remove('BpTagDrop--active');
                clearInsert(drop);
            });

            drop.addEventListener('drop', function (ev) {
                if (!tagDrag) return;
                ev.preventDefault();
                ev.stopPropagation();

                var payload = tagDrag;
                tagDrag = null;
                var index = dropIndexIn(drop, '.BpTagChip', ev.clientY);
                clearTagDropState();

                if (payload.kind === 'tag') {
                    dropTagAt(payload.tag, index);
                } else {
                    moveChip(payload.key, index);
                }
            });

            renderPool();
            renderChosen();

            return picker;
        }

        // -- 插入位置指示 --------------------------------------------------

        function insertIndex(list, clientY) {
            var items = Array.prototype.slice.call(list.querySelectorAll('.BpTask'));
            for (var i = 0; i < items.length; i++) {
                var rect = items[i].getBoundingClientRect();
                if (clientY < rect.top + rect.height / 2) return i;
            }
            return items.length;
        }

        /** 通用插入位置：按鼠标纵坐标在容器内同类元素间定位。 */
        function dropIndexIn(container, selector, clientY) {
            var items = Array.prototype.slice.call(container.querySelectorAll(selector));
            for (var i = 0; i < items.length; i++) {
                var rect = items[i].getBoundingClientRect();
                if (clientY < rect.top + rect.height / 2) return i;
            }
            return items.length;
        }

        function clearInsert(list) {
            Array.prototype.slice.call(list.querySelectorAll('.BpInsert')).forEach(function (n) { n.remove(); });
        }

        function highlightInsert(drop, list, clientY) {
            clearInsert(list);

            var items = Array.prototype.slice.call(list.querySelectorAll('.BpTask'));
            var index = insertIndex(list, clientY);
            var anchor = index < items.length ? items[index].closest('.BpTaskWrap') : null;

            var line = el('div', 'BpInsert');
            if (anchor && anchor.parentNode === list) {
                list.insertBefore(line, anchor);
            } else {
                list.appendChild(line);
            }
        }

        // -- 状态变更与保存 ------------------------------------------------

        function attachTask(account, key, index) {
            var exists = account.tasks.some(function (t) { return t.key === key; });
            if (exists) {
                toast('该机器人已启用此任务', 'error');
                return;
            }
            if (!taskMap[key]) return;

            account.tasks.splice(Math.min(index, account.tasks.length), 0, { key: key, config: {} });
            renderBots();
            renderPool();
            persist(account);
        }

        function detachTask(account, key) {
            account.tasks = account.tasks.filter(function (t) { return t.key !== key; });
            renderBots();
            renderPool();
            persist(account);
        }

        function moveWithin(account, key, index) {
            var from = -1;
            account.tasks.forEach(function (t, i) { if (t.key === key) from = i; });
            if (from < 0) return;

            var item = account.tasks.splice(from, 1)[0];

            // 移除自身后，目标下标需要按原位置修正。
            if (index > from) index -= 1;

            account.tasks.splice(Math.min(index, account.tasks.length), 0, item);
            renderBots();
            persist(account);
        }

        function moveAcross(fromUserId, toAccount, key, index) {
            var fromAccount = findAccount(fromUserId);
            if (!fromAccount || fromAccount === toAccount) return;

            // 目标已启用同一任务：保持两边原状，否则会从源机器人上被静默移除。
            if (toAccount.tasks.some(function (t) { return t.key === key; })) {
                toast('目标机器人已启用此任务', 'error');
                return;
            }

            var item = null;
            fromAccount.tasks = fromAccount.tasks.filter(function (t) {
                if (t.key === key) { item = t; return false; }
                return true;
            });

            if (!item) return;

            toAccount.tasks.splice(Math.min(index, toAccount.tasks.length), 0, item);

            renderBots();
            renderPool();
            persist(fromAccount);
            persist(toAccount);
        }

        /**
         * 保存该机器人的任务编排（顺序即启用顺序）。同一机器人的连续操作
         * 合并为一次请求，避免拖动过程中产生大量写请求。
         */
        /** 真正发出一次 assign 保存；saving 节点可能因切换标签页脱离文档，访问前判空。 */
        function saveAssignments(account, saving) {
            return post({
                action: 'assign',
                userId: account.userId,
                tasks: account.tasks.map(function (t) { return { key: t.key, config: normalizeConfig(t.config) }; })
            }).then(function () {
                if (saving) saving.textContent = '已保存';
                setTimeout(function () {
                    if (saving && saving.textContent === '已保存') saving.textContent = '';
                }, 1800);
            }).catch(function (err) {
                if (saving) saving.textContent = '';
                toast('保存失败：' + err.message + '（刷新页面可恢复）', 'error');
                throw err;
            });
        }

        function persist(account) {
            clearTimeout(saveTimers[account.userId]);

            var saving = document.getElementById('bp-saving');
            if (saving) saving.textContent = '保存中…';

            saveTimers[account.userId] = setTimeout(function () {
                delete saveTimers[account.userId];
                // 即使标签页已切换到别处也照常保存，不静默丢弃改动；DOM 更新由判空保护。
                saveAssignments(account, saving).catch(function () {});
            }, 180);
        }

        /** 若有尚未落库的延迟保存，立即发出；无待保存则立即 resolve。 */
        function flushSave(account) {
            if (!saveTimers[account.userId]) return Promise.resolve();

            clearTimeout(saveTimers[account.userId]);
            delete saveTimers[account.userId];

            var saving = document.getElementById('bp-saving');
            if (saving) saving.textContent = '保存中…';

            return saveAssignments(account, saving);
        }

        // -- 池的拖放区（把任务拖回池 = 禁用） ------------------------------

        var poolHost = document.getElementById('bp-pool');

        poolHost.addEventListener('dragover', function (ev) {
            if (!drag || drag.fromUserId === 0) return;
            ev.preventDefault();
            ev.dataTransfer.dropEffect = 'move';
            poolHost.classList.add('BpDropActive');
        });

        poolHost.addEventListener('dragleave', function (ev) {
            if (ev.target === poolHost) poolHost.classList.remove('BpDropActive');
        });

        poolHost.addEventListener('drop', function (ev) {
            if (!drag || drag.fromUserId === 0) return;
            ev.preventDefault();
            poolHost.classList.remove('BpDropActive');

            var payload = drag;
            drag = null;

            var account = findAccount(payload.fromUserId);
            if (account) detachTask(account, payload.key);
        });

        // -- 添加机器人 ----------------------------------------------------

        document.getElementById('bp-add-btn').addEventListener('click', function () {
            var input = document.getElementById('bp-add-user');
            // 严格整数：避免 "12.5" 被 parseInt 截断后误加 12 号用户。
            var userId = Number(input.value);

            if (!Number.isInteger(userId) || userId < 1) {
                toast('请输入有效的用户 ID', 'error');
                return;
            }

            var btn = this;
            btn.disabled = true;

            post({ action: 'add', userId: userId })
                .then(function () { window.location.reload(); })
                .catch(function (err) {
                    btn.disabled = false;
                    toast('添加失败：' + err.message, 'error');
                });
        });

        document.getElementById('bp-add-user').addEventListener('keydown', function (ev) {
            if (ev.key === 'Enter') document.getElementById('bp-add-btn').click();
        });

        // -- 运行记录浏览器（筛选 / 分页 / 刷新） ----------------------------

        var runsState = { page: 1, pageCount: 1, loading: false, pending: 0 };

        /**
         * 经 /api/bot-platform/runs 拉取运行记录（admin 会话鉴权，GET 无需 CSRF）。
         * 「运行」按钮入队成功后会带当前页码重取，验证链路不用手点刷新。
         * 加载中再次触发（快速连点筛选/翻页）不丢弃：记下最后一次请求，
         * 当前请求结束后自动补发，界面始终落到管理员最新想看的页。
         */
        function loadRuns(page) {
            if (runsState.loading) {
                runsState.pending = page || 1;

                return;
            }

            runsState.loading = true;

            var meta = document.getElementById('bp-run-meta');
            meta.textContent = '加载中…';

            var params = new URLSearchParams();
            params.set('page', String(page || 1));
            var task = document.getElementById('bp-run-task').value;
            var status = document.getElementById('bp-run-status').value;
            var bot = document.getElementById('bp-run-bot').value;
            if (task) params.set('task', task);
            if (status) params.set('status', status);
            if (bot) params.set('bot', bot);

            fetch(BP.runsEndpoint + '?' + params.toString(), {
                credentials: 'same-origin',
                headers: { 'Accept': 'application/json' }
            }).then(function (res) {
                return res.json().then(function (json) { return { ok: res.ok, json: json }; });
            }).then(function (outcome) {
                runsState.loading = false;
                meta.textContent = '';

                if (!outcome.ok) {
                    throw new Error(outcome.json.error || 'HTTP 错误');
                }

                renderRuns(outcome.json);
                rerunPending();
            }).catch(function (err) {
                runsState.loading = false;
                meta.textContent = '';
                toast('运行记录加载失败：' + err.message, 'error');
                rerunPending();
            });
        }

        function rerunPending() {
            if (!runsState.pending) return;

            var next = runsState.pending;
            runsState.pending = 0;
            loadRuns(next);
        }

        function renderRuns(data) {
            runsState.page = data.page;
            runsState.pageCount = data.pageCount;

            var host = document.getElementById('bp-run-host');
            host.innerHTML = '';

            if (!data.rows || !data.rows.length) {
                host.appendChild(el('div', 'BpEmpty', '暂无符合条件的运行记录。'));
            } else {
                var table = el('table', 'BpTable');
                var thead = el('thead');
                var headRow = el('tr');
                ['ID', '任务', '机器人', '状态', '尝试', '时间', '错误'].forEach(function (name) {
                    headRow.appendChild(el('th', '', name));
                });
                thead.appendChild(headRow);
                table.appendChild(thead);

                var statusLabels = {
                    pending: '待执行',
                    running: '执行中',
                    success: '成功',
                    failed: '失败',
                    skipped: '已跳过'
                };

                var tbody = el('tbody');
                data.rows.forEach(function (row) {
                    var tr = el('tr');

                    tr.appendChild(el('td', 'BpNowrap', String(row.id)));

                    var def = taskMap[row.taskKey];
                    var taskCell = el('td', '', def ? def.label : row.taskKey);
                    taskCell.title = row.taskKey;
                    tr.appendChild(taskCell);

                    var account = state.accounts.filter(function (a) { return a.userId === row.botUserId; })[0];
                    tr.appendChild(el(
                        'td',
                        'BpNowrap',
                        account ? account.username + ' #' + row.botUserId : '#' + row.botUserId
                    ));

                    var statusCell = el('td');
                    statusCell.appendChild(el(
                        'span',
                        'BpBadge BpBadge--' + row.status,
                        statusLabels[row.status] || row.status
                    ));
                    tr.appendChild(statusCell);

                    tr.appendChild(el('td', 'BpNowrap', String(row.attempts)));
                    tr.appendChild(el('td', 'BpNowrap', row.finishedAt || row.startedAt || row.claimedAt || '—'));

                    var errCell = el('td', 'BpErr', row.error || '—');
                    tr.appendChild(errCell);
                    tbody.appendChild(tr);
                });
                table.appendChild(tbody);
                host.appendChild(table);
            }

            var pager = document.getElementById('bp-run-pager');
            pager.hidden = data.pageCount <= 1;
            document.getElementById('bp-run-page').textContent = '第 ' + data.page + ' / ' + data.pageCount + ' 页 · 共 ' + data.total + ' 条';
            document.getElementById('bp-run-prev').disabled = data.page <= 1;
            document.getElementById('bp-run-next').disabled = data.page >= data.pageCount;
        }

        ['bp-run-task', 'bp-run-status', 'bp-run-bot'].forEach(function (id) {
            document.getElementById(id).addEventListener('change', function () { loadRuns(1); });
        });
        document.getElementById('bp-run-refresh').addEventListener('click', function () { loadRuns(runsState.page); });
        document.getElementById('bp-run-prev').addEventListener('click', function () {
            if (runsState.page > 1) loadRuns(runsState.page - 1);
        });
        document.getElementById('bp-run-next').addEventListener('click', function () {
            if (runsState.page < runsState.pageCount) loadRuns(runsState.page + 1);
        });

        // -- 启动 ----------------------------------------------------------

        buildTagIndex();
        renderPool();
        renderBots();
        loadRuns(1);
    })();
