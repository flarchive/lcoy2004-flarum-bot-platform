/*
 * This file is part of lcoy/bot-platform.
 *
 * Copyright (c) 2026 Lcoy.
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 *
 * 手写的 Admin 前端模块（无需构建工具）。
 *
 * Flarum 2.x 会把扩展 JS 包成 `var module = {}; <本文件> flarum.extensions[id] = module.exports;`
 * （见 Flarum\Extend\Frontend::registerAssets）。因此这里直接写 CommonJS 导出，
 * 并通过 `flarum.reg` 取核心模块，不依赖 npm/webpack。
 *
 * 做三件事：
 *  1. 声明式注册后台设置项（Flarum 原生 Settings 页面渲染）；
 *  2. 用自定义扩展页面把「机器人编排」作为标签页内嵌进 admin SPA
 *     （不单开页面）；
 *  3. 在设置页底部放一个按钮，SPA 内跳转到编排面板标签页。
 */
(function () {
    'use strict';

    var app = flarum.reg.get('core', 'admin/app');
    var Extend = flarum.reg.get('core', 'common/extenders');
    var Link = flarum.reg.get('core', 'common/components/Link');
    var ExtensionPage = flarum.reg.get('core', 'admin/components/ExtensionPage');
    var m = window.m;

    var NS = 'lcoy-bot-platform.admin.settings.';
    var EXTENSION_ID = 'lcoy-bot-platform';
    // 标签页 id 同时是 URL 的 ?tab= 值，保持简短稳定（文档与旧地址重定向都用它）。
    var PANEL_TAB = 'panel';
    // 后台侧边栏的独立分类：机器人相关扩展单独成组，不与普通功能扩展混排。
    var BOT_CATEGORY = 'bot';

    // 设置页「面板入口」视觉块的样式。admin.js 无构建链，因此直接注入
    // <head>；类名带 Bp 前缀，不与 Flarum 后台自身样式冲突。
    (function injectEntryStyles() {
        if (document.getElementById('bp-admin-entry-style')) return;

        var style = document.createElement('style');
        style.id = 'bp-admin-entry-style';
        style.textContent = ''
            + '.BpPanelEntry{display:flex;align-items:center;gap:12px;flex-wrap:wrap;padding:2px 0 6px;}'
            + '.BpPanelEntryHint{color:var(--muted-color,#7a8594);font-size:13px;}';

        document.head.appendChild(style);
    })();

    /**
     * 注册后台导航分类「机器人」。
     *
     * Flarum 核心只预置 feature / theme / forum-widget / language 四个分类，
     * 不在其中的扩展一律落入 Features。这里补一个 bot 分类（排序 35，排在
     * Features 30 之前，避免被几十个普通扩展挤到列表底部），并依赖
     * locale 文件里的 core.admin.nav.categories.bot 提供显示名。
     */
    function registerBotCategory() {
        if (!app.extensionCategories) {
            app.extensionCategories = {};
        }

        app.extensionCategories[BOT_CATEGORY] = 35;
    }

    /**
     * 把某个扩展标记为「机器人」分类。
     *
     * composer.json 的 category 需要刷新 installed.json 才生效（本地路径包
     * 常见情况），这里在客户端补齐，保证无需重装即可正确分组。
     *
     * 注意：扩展模块的顶层代码在 app.load(data) 之前执行，此时 app.data
     * 还不存在，因此这里只在数据就绪后才会成功；未就绪的调用会被
     * registerBotExtension 暂存，等 extend 阶段统一落盘。
     *
     * @param {string} extensionId 扩展 id，如 'lcoy-bot-platform'
     * @returns {boolean} 是否成功标记（数据未就绪或扩展不存在时返回 false）
     */
    function markAsBotExtension(extensionId) {
        var extension = app.data && app.data.extensions ? app.data.extensions[extensionId] : null;
        var meta = extension && extension.extra ? extension.extra['flarum-extension'] : null;

        if (!meta) {
            return false;
        }

        meta.category = BOT_CATEGORY;

        return true;
    }

    // 数据就绪前调用 registerBotExtension 的扩展 id，延后到 extend 阶段处理。
    var deferredExtensions = [];

    function flushDeferredExtensions() {
        for (var i = 0; i < deferredExtensions.length; i++) {
            markAsBotExtension(deferredExtensions[i]);
        }

        deferredExtensions = [];
    }

    function registerBotExtension(extensionId) {
        registerBotCategory();

        if (markAsBotExtension(extensionId)) {
            return true;
        }

        // app.data 尚未加载：先记账，extend 阶段再标记。
        if (!app.data) {
            deferredExtensions.push(extensionId);

            return true;
        }

        return false;
    }

    // 分类本身只依赖 app 实例，模块加载时即可注册。
    registerBotCategory();

    // 返回 Mithril 节点（Flarum 的 label/help 接受 Children）。
    var t = function (key) {
        return app.translator.trans(NS + key);
    };

    // 返回纯字符串：<select> 的 options 只接受字符串。
    var text = function (key) {
        return app.translator.trans(NS + key, {}, true);
    };

    /**
     * 内嵌的编排面板：拉取服务端渲染的 HTML 片段并挂载，然后按顺序
     * 执行片段里的初始化脚本（innerHTML / template 插入的 script 不会
     * 自动执行）。加载失败时显示可读错误，不影响设置页其他内容。
     */
    var PanelFragment = {
        oninit: function (vnode) {
            vnode.state.status = 'loading';
            vnode.state.error = '';
        },

        oncreate: function (vnode) {
            var host = vnode.dom;
            var state = vnode.state;

            var adminBase = String(app.forum.attribute('adminUrl') || '/admin').replace(/\/$/, '');

            fetch(adminBase + '/bot-platform/fragment', {
                credentials: 'same-origin',
                headers: { Accept: 'text/html' }
            }).then(function (res) {
                if (!res.ok) throw new Error('HTTP ' + res.status);
                return res.text();
            }).then(function (html) {
                // 异步返回时用户可能已经切走标签页。
                if (!document.body.contains(host)) return;

                var tpl = document.createElement('template');
                tpl.innerHTML = html;

                var scripts = Array.prototype.slice.call(tpl.content.querySelectorAll('script'));
                scripts.forEach(function (node) { node.parentNode.removeChild(node); });

                host.appendChild(tpl.content);

                scripts.forEach(function (node) {
                    var script = document.createElement('script');
                    if (node.src) {
                        script.src = node.src;
                    } else {
                        script.textContent = node.textContent;
                    }
                    host.appendChild(script);
                });
            }).catch(function (err) {
                state.status = 'error';
                state.error = err.message;
                m.redraw();
            });
        },

        view: function (vnode) {
            if (vnode.state.status === 'error') {
                return m('div', { class: 'BpRoot' },
                    m('div', { class: 'BpEmpty' }, '加载编排面板失败：' + vnode.state.error + '（请刷新后台重试）'));
            }

            return m('div', { class: 'BpEmbedRoot' });
        }
    };

    /**
     * 自定义扩展页面：标签 = 原生「通用」（设置分区化呈现）+「机器人编排」。
     * 平台不注册自有权限（机器人能力全部走 Flarum 原生分组权限），
     * 所以没有「权限」tab；任何入口的管理操作都要求管理员会话。
     */
    class BotPlatformExtensionPage extends ExtensionPage {
        pageTabItems() {
            var items = super.pageTabItems();

            items.add(PANEL_TAB, {
                id: PANEL_TAB,
                label: t('panel_tab_label'),
                icon: 'fas fa-robot'
            }, 0);

            return items;
        }

        pageTabContent(tab, vnode) {
            if (tab === PANEL_TAB) {
                return m(PanelFragment);
            }

            return super.pageTabContent(tab, vnode);
        }
    }

    var extender = new Extend.Admin();

    // -- 分区标题 -----------------------------------------------------------
    //
    // 7 个平台设置分入 4 个命名分区（Flarum 原生 SettingsSection 渲染）。
    // 「编排面板」入口是独立分区且优先级最高（110 > 调度 100），因此它
    // 是设置页的第一块；实测验证：无 section 的 customSetting 会被并入
    // 最后一个分区的 body 而非置顶，所以这里显式建区，不依赖 ungrouped。
    extender.section(function () {
        return {
            id: 'panel-entry',
            label: t('section_panel_entry'),
            description: t('section_panel_entry_help'),
            icon: 'fas fa-robot'
        };
    }, 110);

    extender.section(function () {
        return {
            id: 'schedule',
            label: t('section_schedule'),
            description: t('section_schedule_help'),
            icon: 'fas fa-clock'
        };
    }, 100);

    extender.section(function () {
        return {
            id: 'throughput',
            label: t('section_throughput'),
            description: t('section_throughput_help'),
            icon: 'fas fa-tachometer-alt'
        };
    }, 95);

    extender.section(function () {
        return {
            id: 'reliability',
            label: t('section_reliability'),
            description: t('section_reliability_help'),
            icon: 'fas fa-heartbeat'
        };
    }, 90);

    extender.section(function () {
        return {
            id: 'events',
            label: t('section_events'),
            description: t('section_events_help'),
            icon: 'fas fa-bolt'
        };
    }, 80);

    // -- 调度（section: schedule）-------------------------------------------
    extender.setting(function () {
        return {
            setting: 'lcoy-bot-platform.tick.enabled',
            type: 'boolean',
            label: t('tick_enabled_label'),
            help: t('tick_enabled_help'),
            section: 'schedule'
        };
    }, 100);

    extender.setting(function () {
        return {
            setting: 'lcoy-bot-platform.tick.frequency',
            type: 'select',
            label: t('tick_frequency_label'),
            help: t('tick_frequency_help'),
            section: 'schedule',
            options: {
                minute: text('frequency_minute'),
                '5min': text('frequency_5min'),
                '10min': text('frequency_10min'),
                '15min': text('frequency_15min'),
                '30min': text('frequency_30min'),
                hour: text('frequency_hour')
            }
        };
    }, 90);

    // -- 并发与吞吐（section: throughput）------------------------------------
    extender.setting(function () {
        return {
            setting: 'lcoy-bot-platform.dispatch.concurrency',
            type: 'number',
            min: 1,
            max: 16,
            label: t('concurrency_label'),
            help: t('concurrency_help'),
            section: 'throughput'
        };
    }, 90);

    // -- 运行记录与自愈（section: reliability）------------------------------
    extender.setting(function () {
        return {
            setting: 'lcoy-bot-platform.runs.retention_days',
            type: 'number',
            min: 1,
            label: t('retention_days_label'),
            help: t('retention_days_help'),
            section: 'reliability'
        };
    }, 80);

    extender.setting(function () {
        return {
            setting: 'lcoy-bot-platform.stale.minutes',
            type: 'number',
            min: 1,
            label: t('stale_minutes_label'),
            help: t('stale_minutes_help'),
            section: 'reliability'
        };
    }, 70);

    // -- 事件（section: events）----------------------------------------------
    extender.setting(function () {
        return {
            setting: 'lcoy-bot-platform.events.ignore_bot_actors',
            type: 'boolean',
            label: t('ignore_bot_actors_label'),
            help: t('ignore_bot_actors_help'),
            section: 'events'
        };
    }, 60);

    // -- 编排面板入口（独立分区 panel-entry，排在所有设置分区之前）----------
    //
    // 面板已经内嵌为扩展设置页的「机器人编排」标签页，这里用 SPA 内部
    // 链接跳转，不整页跳转。按钮与提示合成一个视觉块。
    extender.customSetting(function () {
        return m('div', { className: 'BpPanelEntry' }, [
            m(Link, {
                href: app.route('extension', { id: EXTENSION_ID, tab: PANEL_TAB }),
                className: 'Button Button--primary'
            }, text('panel_open_button')),
            m('span', { className: 'BpPanelEntryHint' }, t('panel_open_help'))
        ]);
    }, 110, 'panel-entry');

    // 自定义扩展页面：把编排面板作为标签页内嵌在 admin SPA 中。
    extender.page(BotPlatformExtensionPage);

    /**
     * 在 extend 阶段（app.load 之后、mount 之前）完成分类接线。
     *
     * 侧边栏 AdminNav 在 mount 时读取 app.data.extensions 的 category，
     * 所以只要在这里（或更早）改写就一定能生效。
     */
    var botCategoryExtender = {
        extend: function (adminApp, extension) {
            registerBotCategory();
            markAsBotExtension(EXTENSION_ID);
            flushDeferredExtensions();

            extender.extend(adminApp, extension);
        }
    };

    module.exports = {
        extend: [botCategoryExtender],

        /**
         * 供其他机器人功能扩展调用：把自己的扩展并入后台「机器人」分组，
         * 不再混在 Features 大列表里。
         *
         * 用法（在你的扩展 admin JS 中）：
         *   var botPlatform = flarum.extensions['lcoy-bot-platform'];
         *   if (botPlatform) botPlatform.registerBotExtension('acme-greeter');
         *
         * 更推荐的做法：直接在自己的 composer.json 里写
         *   "extra": { "flarum-extension": { "category": "bot" } }
         * 这样连调用都不需要。
         *
         * @param {string} extensionId 你的扩展 id
         * @returns {boolean} 是否成功归类（数据未就绪时会延后处理并返回 true）
         */
        registerBotExtension: registerBotExtension,

        /** 后台「机器人」分类的 key，可用于 composer.json 的 category。 */
        botCategory: BOT_CATEGORY
    };
})();
