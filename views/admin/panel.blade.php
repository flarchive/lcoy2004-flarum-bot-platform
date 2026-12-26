<style>
    /*
     * 面板以片段形式内嵌在 admin SPA 的扩展页面里（不单开页面）。
     * 所有样式都以 .BpRoot / .Bp* 为作用域，绝不污染 Flarum 后台自身
     * 的 :root、body、* 或 .Button 等全局样式。
     */
    .BpRoot {
        --bp-bg: var(--body-bg, #ffffff);
        --bp-panel: var(--control-bg, #f4f6f8);
        --bp-text: var(--text-color, #333333);
        --bp-muted: var(--muted-color, #7a8594);
        --bp-primary: var(--primary-color, #4a90d9);
        --bp-border: color-mix(in srgb, var(--text-color, #333333) 14%, transparent);
        --bp-border-strong: color-mix(in srgb, var(--text-color, #333333) 24%, transparent);
        --bp-radius: var(--border-radius, 6px);
        --bp-shadow: 0 1px 2px rgba(0, 0, 0, .04);
        --bp-danger: #d9534f;
        --bp-ok: #3c9d5d;

        color: var(--bp-text);
        font-family: system-ui, -apple-system, "Segoe UI", "PingFang SC", "Microsoft YaHei", sans-serif;
        font-size: 14px;
        line-height: 1.5;
    }

    .BpRoot, .BpRoot * { box-sizing: border-box; }

    .BpWrap { max-width: 1280px; margin: 0 auto; padding-bottom: 32px; }

    /* -- 页头 ---------------------------------------------------------- */
    .BpHeader { margin-bottom: 18px; }
    .BpHeader h1 { margin: 0 0 4px; font-size: 22px; font-weight: 700; }
    .BpSub { margin: 0; color: var(--bp-muted); max-width: 760px; line-height: 1.6; }

    /* -- 运行概览：四张指标卡 + 元信息条 --------------------------------- */
    .BpOverview { margin-bottom: 20px; }

    .BpStatGrid {
        display: grid;
        grid-template-columns: repeat(4, minmax(0, 1fr));
        gap: 12px;
        margin-bottom: 10px;
    }

    @media (max-width: 1000px) {
        .BpStatGrid { grid-template-columns: repeat(2, minmax(0, 1fr)); }
    }

    @media (max-width: 560px) {
        .BpStatGrid { grid-template-columns: 1fr; }
    }

    .BpStat {
        display: flex;
        flex-direction: column;
        gap: 4px;
        padding: 14px 16px;
        background: var(--bp-bg);
        border: 1px solid var(--bp-border);
        border-radius: 8px;
        box-shadow: var(--bp-shadow);
        min-width: 0;
    }

    .BpStatLabel { font-size: 12px; font-weight: 600; color: var(--bp-muted); }
    .BpStatValue { display: flex; align-items: center; gap: 7px; font-size: 20px; font-weight: 700; line-height: 1.25; }
    .BpStatSub { font-size: 12px; color: var(--bp-muted); overflow: hidden; text-overflow: ellipsis; white-space: nowrap; }

    .BpDot { width: 8px; height: 8px; border-radius: 50%; display: inline-block; flex: none; }
    .BpDot--on { background: var(--bp-ok); }
    .BpDot--off { background: var(--bp-danger); }

    .BpMetaBar {
        display: flex;
        flex-wrap: wrap;
        gap: 6px 22px;
        padding: 9px 16px;
        background: var(--bp-panel);
        border: 1px solid var(--bp-border);
        border-radius: var(--bp-radius);
        font-size: 12.5px;
    }

    .BpMetaItem { color: var(--bp-muted); }
    .BpMetaItem b { margin-left: 6px; color: var(--bp-text); font-weight: 600; }

    /* -- 主体工作区：左侧任务池，右侧机器人 ----------------------------- */
    .BpWorkspace {
        display: grid;
        grid-template-columns: minmax(280px, 340px) minmax(0, 1fr);
        gap: 20px;
        align-items: start;
    }

    @media (max-width: 900px) {
        .BpWorkspace { grid-template-columns: 1fr; }
    }

    .BpCard {
        background: var(--bp-panel);
        border: 1px solid var(--bp-border);
        border-radius: 8px;
        padding: 16px 18px 18px;
        min-width: 0;
    }

    @media (min-width: 901px) {
        .BpPoolPanel {
            position: sticky;
            top: 16px;
            max-height: calc(100vh - 32px);
            overflow-y: auto;
        }
    }

    .BpSectionHead {
        display: flex;
        align-items: flex-start;
        justify-content: space-between;
        gap: 12px 18px;
        flex-wrap: wrap;
        margin-bottom: 14px;
    }

    .BpSectionHeadText { min-width: 0; flex: 1 1 240px; }
    .BpSectionHead h2 { display: flex; align-items: center; gap: 6px; margin: 0 0 4px; font-size: 16px; font-weight: 700; }
    .BpHint { margin: 0; color: var(--bp-muted); font-size: 12.5px; line-height: 1.55; }

    .BpCount {
        font-size: 11.5px;
        font-weight: 500;
        color: var(--bp-muted);
        padding: 1px 7px;
        border: 1px solid var(--bp-border);
        border-radius: 999px;
        background: var(--bp-bg);
        white-space: nowrap;
    }

        /* -- 任务池 -------------------------------------------------------- */
        .BpPoolList { display: flex; flex-direction: column; gap: 10px; min-height: 64px; }
        .BpPoolList.BpDropActive { outline: 2px dashed var(--bp-primary); outline-offset: 4px; border-radius: var(--bp-radius); }

        .BpTask {
            display: flex;
            align-items: flex-start;
            gap: 8px;
            padding: 11px 12px;
            background: var(--bp-bg);
            border: 1px solid var(--bp-border);
            border-left: 3px solid var(--bp-primary);
            border-radius: 6px;
            box-shadow: var(--bp-shadow);
            cursor: grab;
            user-select: none;
            transition: border-color .12s, box-shadow .12s;
        }

        .BpTask:hover { box-shadow: 0 2px 6px rgba(0, 0, 0, .06); }
        .BpTask:active { cursor: grabbing; }
        .BpTask.BpDragging { opacity: .45; }
        .BpTaskBody { min-width: 0; flex: 1; }
        .BpTaskName { display: block; font-size: 13.5px; font-weight: 600; line-height: 1.4; overflow: hidden; text-overflow: ellipsis; white-space: nowrap; }
        .BpTaskMeta { display: block; margin-top: 1px; color: var(--bp-muted); font-size: 12px; overflow: hidden; text-overflow: ellipsis; white-space: nowrap; }
        .BpTaskBadge {
            flex: none;
            margin-top: 1px;
            font-size: 11px;
            padding: 1px 7px;
            border-radius: 999px;
            background: var(--bp-panel);
            border: 1px solid var(--bp-border);
            color: var(--bp-muted);
            white-space: nowrap;
        }

        /* -- 任务来源 / 操作 / 配置表单 -------------------------------------- */
        .BpTaskSource {
            display: block;
            margin-top: 2px;
            font-size: 11.5px;
            color: var(--bp-muted);
            opacity: .85;
            overflow: hidden;
            text-overflow: ellipsis;
            white-space: nowrap;
        }

        .BpTaskWrap { display: flex; flex-direction: column; min-width: 0; }

        .BpTaskActions { display: flex; align-items: center; gap: 4px; flex: none; }

        .BpTaskAction {
            border: 1px solid var(--bp-border);
            background: var(--bp-bg);
            color: var(--bp-muted);
            font: inherit;
            font-size: 12px;
            padding: 3px 9px;
            border-radius: var(--bp-radius);
            cursor: pointer;
            white-space: nowrap;
            transition: color .12s, border-color .12s, background .12s;
        }

        .BpTaskAction:hover { color: var(--bp-primary); border-color: var(--bp-primary); }

        /* 任务类型已不在注册表中：扩展被禁用或移除，需要用视觉警告提醒。 */
        .BpTask--missing { border-left-color: var(--bp-danger); }

        /* -- 任务配置面板 ---------------------------------------------------- */
        .BpConfig {
            margin: 0 12px 12px;
            background: var(--bp-bg);
            border: 1px solid var(--bp-border);
            border-radius: var(--bp-radius);
            overflow: hidden;
        }

        .BpConfigHead {
            display: flex;
            align-items: center;
            justify-content: space-between;
            gap: 10px 14px;
            flex-wrap: wrap;
            padding: 10px 14px;
            background: color-mix(in srgb, var(--bp-primary) 7%, var(--bp-bg));
            border-bottom: 1px solid var(--bp-border);
        }

        .BpConfigTitle { font-size: 13px; font-weight: 700; }
        .BpConfigTitle span { margin-left: 6px; font-size: 12px; font-weight: 400; color: var(--bp-muted); }
        .BpConfigState { font-size: 12px; color: var(--bp-muted); }

        .BpConfigBody {
            display: flex;
            flex-direction: column;
            gap: 16px;
            padding: 14px;
        }

        .BpField { display: flex; flex-direction: column; gap: 6px; min-width: 0; }
        .BpFieldHead { display: flex; align-items: baseline; gap: 6px; flex-wrap: wrap; }
        .BpFieldLabel { font-size: 13px; font-weight: 600; color: var(--bp-text); }
        .BpFieldReq { color: var(--bp-danger); font-weight: 400; }
        .BpFieldHelp { font-size: 12px; color: var(--bp-muted); line-height: 1.55; }

        .BpFieldInput {
            width: 100%;
            padding: 8px 10px;
            border: 1px solid var(--bp-border);
            border-radius: var(--bp-radius);
            background: var(--bp-bg);
            color: inherit;
            font: inherit;
            font-size: 13px;
            transition: border-color .12s, box-shadow .12s;
        }

        .BpFieldInput:focus {
            outline: none;
            border-color: var(--bp-primary);
            box-shadow: 0 0 0 2px color-mix(in srgb, var(--bp-primary) 16%, transparent);
        }

        textarea.BpFieldInput { min-height: 78px; resize: vertical; line-height: 1.55; }
        select.BpFieldInput { cursor: pointer; }

        /* 布尔字段：整行可点击，标题与说明对齐复选框右侧。 */
        .BpCheckRow {
            display: flex;
            align-items: flex-start;
            gap: 10px;
            padding: 10px 12px;
            background: var(--bp-bg);
            border: 1px solid var(--bp-border);
            border-radius: var(--bp-radius);
            cursor: pointer;
        }

        .BpCheckRow:hover { border-color: var(--bp-primary); }
        .BpCheckRow input { width: 16px; height: 16px; margin: 2px 0 0; flex: none; accent-color: var(--bp-primary); cursor: pointer; }
        .BpCheckText { display: flex; flex-direction: column; gap: 2px; min-width: 0; }

        /* -- 标签选择器（读取论坛标签，点选 / 拖入 / 排序） ------------------ */
        .BpTagPicker { display: grid; grid-template-columns: minmax(0, 1fr) minmax(0, 1fr); gap: 12px; }

        @media (max-width: 720px) {
            .BpTagPicker { grid-template-columns: 1fr; }
        }

        .BpTagPane {
            display: flex;
            flex-direction: column;
            min-width: 0;
            background: var(--bp-bg);
            border: 1px solid var(--bp-border);
            border-radius: var(--bp-radius);
            overflow: hidden;
        }

        .BpTagPaneHead {
            display: flex;
            align-items: center;
            gap: 8px;
            padding: 8px 10px;
            background: var(--bp-panel);
            border-bottom: 1px solid var(--bp-border);
        }

        .BpTagPaneTitle { font-size: 12px; font-weight: 600; color: var(--bp-muted); white-space: nowrap; }
        .BpTagCount {
            padding: 0 6px;
            font-size: 11px;
            line-height: 18px;
            border: 1px solid var(--bp-border);
            border-radius: 999px;
            background: var(--bp-bg);
            color: var(--bp-muted);
        }
        .BpTagCount--warn { color: var(--bp-danger); border-color: color-mix(in srgb, var(--bp-danger) 45%, transparent); }

        .BpTagSearch {
            margin-left: auto;
            width: 116px;
            padding: 4px 7px;
            font: inherit;
            font-size: 12px;
            color: inherit;
            background: var(--bp-bg);
            border: 1px solid var(--bp-border);
            border-radius: var(--bp-radius);
        }

        .BpTagSearch:focus { outline: none; border-color: var(--bp-primary); }

        .BpTagList {
            display: flex;
            flex-direction: column;
            gap: 4px;
            padding: 8px;
            max-height: 214px;
            overflow-y: auto;
        }

        .BpTagEmpty { padding: 16px 8px; text-align: center; font-size: 12px; color: var(--bp-muted); line-height: 1.6; }

        .BpTagOption {
            display: flex;
            align-items: center;
            gap: 8px;
            width: 100%;
            padding: 6px 8px;
            font: inherit;
            font-size: 13px;
            color: inherit;
            text-align: left;
            background: transparent;
            border: 1px solid transparent;
            border-radius: var(--bp-radius);
            cursor: pointer;
            user-select: none;
        }

        .BpTagOption:hover { background: var(--bp-panel); border-color: var(--bp-border); }
        .BpTagOption:focus-visible { outline: 2px solid var(--bp-primary); outline-offset: -2px; }
        .BpTagOption.is-selected { background: color-mix(in srgb, var(--bp-primary) 10%, transparent); border-color: color-mix(in srgb, var(--bp-primary) 40%, transparent); }
        .BpTagOption.is-dragging { opacity: .45; }
        .BpTagOptionName { overflow: hidden; text-overflow: ellipsis; white-space: nowrap; }
        .BpTagOption.is-selected .BpTagOptionName::after { content: ' ✓'; color: var(--bp-primary); font-weight: 700; }

        .BpTagDot {
            flex: none;
            width: 9px;
            height: 9px;
            border-radius: 50%;
            background: var(--bp-muted);
            box-shadow: 0 0 0 1px rgba(0, 0, 0, .08) inset;
        }

        .BpTagOptionBody { flex: 1; min-width: 0; display: flex; flex-direction: column; }
        .BpTagOptionMeta { font-size: 11.5px; color: var(--bp-muted); overflow: hidden; text-overflow: ellipsis; white-space: nowrap; }
        .BpTagFlag {
            flex: none;
            padding: 1px 5px;
            font-size: 10.5px;
            line-height: 1.5;
            border: 1px solid var(--bp-border);
            border-radius: 999px;
            background: var(--bp-panel);
            color: var(--bp-muted);
            white-space: nowrap;
        }

        .BpTagDrop {
            display: flex;
            flex-direction: column;
            gap: 6px;
            flex: 1;
            min-height: 76px;
            max-height: 214px;
            padding: 8px;
            overflow-y: auto;
            transition: background .12s, box-shadow .12s;
        }

        .BpTagDrop--active {
            background: color-mix(in srgb, var(--bp-primary) 7%, transparent);
            box-shadow: inset 0 0 0 2px color-mix(in srgb, var(--bp-primary) 45%, transparent);
        }

        .BpTagDropEmpty {
            margin: auto 0;
            padding: 8px;
            text-align: center;
            font-size: 12px;
            line-height: 1.6;
            color: var(--bp-muted);
            border: 1px dashed var(--bp-border);
            border-radius: var(--bp-radius);
        }

        .BpTagDrop .BpInsert { margin: 0; }

        .BpTagChip {
            display: flex;
            align-items: center;
            gap: 8px;
            padding: 6px 8px;
            background: var(--bp-panel);
            border: 1px solid var(--bp-border);
            border-radius: var(--bp-radius);
            cursor: grab;
            user-select: none;
        }

        .BpTagChip--static { cursor: default; }
        .BpTagChip.is-dragging { opacity: .45; }
        .BpTagChip--warn { border-color: color-mix(in srgb, var(--bp-danger) 45%, transparent); }
        .BpTagChipBody { flex: 1; min-width: 0; display: flex; flex-direction: column; }
        .BpTagChipName { font-size: 13px; font-weight: 500; overflow: hidden; text-overflow: ellipsis; white-space: nowrap; }
        .BpTagChipMeta { font-size: 11.5px; color: var(--bp-muted); overflow: hidden; text-overflow: ellipsis; white-space: nowrap; }
        .BpTagChip--warn .BpTagChipMeta { color: var(--bp-danger); }

        .BpTagChipRemove {
            flex: none;
            padding: 2px 6px;
            font-size: 15px;
            line-height: 1;
            color: var(--bp-muted);
            background: transparent;
            border: 0;
            border-radius: var(--bp-radius);
            cursor: pointer;
        }

        .BpTagChipRemove:hover { color: var(--bp-danger); background: var(--bp-bg); }

        /* -- 「+」点击添加（无拖拽环境下的等价操作） ------------------------ */
        .BpTask { flex-wrap: wrap; }

        .BpTaskAdd {
            margin-left: 2px;
            font-size: 14px;
            line-height: 1;
            padding: 4px 8px;
        }

        .BpTaskAdd:hover { color: var(--bp-primary); border-color: var(--bp-primary); background: var(--bp-bg); }

        .BpPicker {
            flex-basis: 100%;
            display: flex;
            flex-wrap: wrap;
            align-items: center;
            gap: 6px;
            margin-top: 2px;
            padding-top: 8px;
            border-top: 1px dashed var(--bp-border);
        }

        .BpPickerTitle { font-size: 12px; color: var(--bp-muted); }
        .BpPickerEmpty { font-size: 12px; color: var(--bp-muted); }

        .BpPickerItem {
            border: 1px solid var(--bp-border);
            background: var(--bp-bg);
            color: inherit;
            font: inherit;
            font-size: 12px;
            padding: 3px 9px;
            border-radius: 999px;
            cursor: pointer;
        }

        .BpPickerItem:hover:not([disabled]) { border-color: var(--bp-primary); color: var(--bp-primary); }
        .BpPickerItem[disabled] { opacity: .5; cursor: not-allowed; }

        /* -- 机器人卡片内的已启用任务（列表行，而非嵌套卡片） ---------------- */
        .BpTask--assigned {
            align-items: flex-start;
            padding: 11px 12px;
            background: transparent;
            border: 0;
            border-left: 3px solid var(--bp-ok);
            border-radius: 0;
            box-shadow: none;
            cursor: grab;
            transition: background .12s;
        }

        .BpTask--assigned:hover { background: color-mix(in srgb, var(--bp-text) 4%, transparent); box-shadow: none; }
        .BpTask--assigned.BpTask--missing { border-left-color: var(--bp-danger); }

        .BpTaskNameRow { display: flex; align-items: center; gap: 6px; min-width: 0; }
        .BpTaskNameRow .BpTaskName { flex: 0 1 auto; min-width: 0; }

        .BpTaskConfigState {
            flex: none;
            padding: 0 6px;
            line-height: 18px;
            border-radius: 999px;
            font-size: 11px;
            font-weight: 600;
            color: var(--bp-muted);
            background: var(--bp-panel);
            border: 1px solid var(--bp-border);
            white-space: nowrap;
        }

        .BpTaskConfigState--set {
            color: var(--bp-primary);
            border-color: color-mix(in srgb, var(--bp-primary) 35%, transparent);
            background: color-mix(in srgb, var(--bp-primary) 9%, transparent);
        }

        .BpOrder {
            flex: none;
            display: inline-flex;
            align-items: center;
            justify-content: center;
            width: 20px;
            height: 20px;
            margin-top: 1px;
            border-radius: 50%;
            background: var(--bp-panel);
            border: 1px solid var(--bp-border);
            color: var(--bp-muted);
            font-size: 11px;
            font-weight: 600;
        }

        /* -- 机器人面板 ---------------------------------------------------- */
        .BpAddRow { display: flex; gap: 8px; align-items: center; flex-wrap: wrap; }

        .BpAddRow input {
            width: 120px;
            padding: 7px 10px;
            border: 1px solid var(--bp-border);
            border-radius: var(--bp-radius);
            background: var(--bp-bg);
            color: inherit;
            font: inherit;
            font-size: 13px;
            transition: border-color .12s, box-shadow .12s;
        }

        .BpAddRow input:focus {
            outline: none;
            border-color: var(--bp-primary);
            box-shadow: 0 0 0 2px color-mix(in srgb, var(--bp-primary) 16%, transparent);
        }

        .BpBotList { display: flex; flex-direction: column; gap: 14px; }

        .BpBot {
            background: var(--bp-bg);
            border: 1px solid var(--bp-border);
            border-radius: 8px;
            box-shadow: var(--bp-shadow);
            overflow: hidden;
        }

        .BpBotHead {
            display: flex;
            align-items: center;
            justify-content: space-between;
            gap: 10px 16px;
            flex-wrap: wrap;
            padding: 13px 16px;
            border-bottom: 1px solid var(--bp-border);
        }

        .BpBotId { display: flex; align-items: center; gap: 10px; min-width: 0; }

        .BpBot--off .BpBotAvatar { opacity: .55; }

        .BpBotAvatar {
            flex: none;
            display: inline-flex;
            align-items: center;
            justify-content: center;
            width: 34px;
            height: 34px;
            border-radius: 50%;
            background: color-mix(in srgb, var(--bp-primary) 14%, transparent);
            color: var(--bp-primary);
            font-size: 14px;
            font-weight: 700;
        }

        .BpBotIdText { min-width: 0; }
        .BpBotName { font-weight: 700; font-size: 15px; line-height: 1.35; overflow: hidden; text-overflow: ellipsis; white-space: nowrap; }
        .BpBotName small { font-weight: 400; color: var(--bp-muted); margin-left: 4px; }
        .BpBotSub { display: flex; align-items: center; gap: 8px; margin-top: 2px; font-size: 12px; color: var(--bp-muted); }

        .BpTag {
            display: inline-block;
            padding: 0 6px;
            line-height: 18px;
            border-radius: 999px;
            font-size: 11px;
            font-weight: 600;
        }

        .BpTag--on { color: var(--bp-ok); background: color-mix(in srgb, var(--bp-ok) 14%, transparent); }
        .BpTag--off { color: var(--bp-danger); background: color-mix(in srgb, var(--bp-danger) 12%, transparent); }

        .BpBotControls { display: flex; align-items: center; gap: 12px; flex-wrap: wrap; margin-left: auto; }
        .BpWeightField { display: inline-flex; align-items: center; gap: 6px; }
        .BpControlLabel { font-size: 12px; color: var(--bp-muted); white-space: nowrap; }

        .BpSwitch { display: inline-flex; align-items: center; gap: 6px; color: var(--bp-muted); font-size: 12.5px; cursor: pointer; white-space: nowrap; }
        .BpSwitch input { accent-color: var(--bp-primary); margin: 0; }

        .BpPriority {
            width: 64px;
            padding: 4px 6px;
            border: 1px solid var(--bp-border);
            border-radius: var(--bp-radius);
            background: var(--bp-bg);
            color: inherit;
            font: inherit;
            font-size: 12px;
        }

        .BpPriority:focus {
            outline: none;
            border-color: var(--bp-primary);
            box-shadow: 0 0 0 2px color-mix(in srgb, var(--bp-primary) 16%, transparent);
        }

        .BpBotBody { display: flex; flex-direction: column; gap: 12px; padding: 14px 16px 16px; }
        .BpPersonaInput { margin: 0; }

        .BpTaskListHead { display: flex; align-items: center; gap: 6px; }
        .BpListTitle { font-size: 12.5px; font-weight: 600; }
        .BpListHint { margin-left: auto; font-size: 11.5px; color: var(--bp-muted); }

        .BpDrop {
            min-height: 64px;
            padding: 0;
            border: 1px dashed var(--bp-border-strong);
            border-radius: 6px;
            background: var(--bp-panel);
            overflow: hidden;
            transition: border-color .12s, background .12s;
        }

        .BpDrop.BpDropActive { border-color: var(--bp-primary); background: color-mix(in srgb, var(--bp-primary) 6%, var(--bp-panel)); }
        .BpDropTasks { display: flex; flex-direction: column; }
        .BpDropTasks > .BpTaskWrap + .BpTaskWrap { border-top: 1px solid var(--bp-border); }

        .BpDropEmpty { padding: 18px 14px; text-align: center; color: var(--bp-muted); font-size: 12.5px; line-height: 1.6; }
        .BpInsert {
            flex: none;
            height: 3px;
            border-radius: 3px;
            background: var(--bp-primary);
            margin: 0 10px;
        }

        .BpTaskRemove {
            flex: none;
            border: 0;
            background: transparent;
            color: var(--bp-muted);
            font-size: 16px;
            line-height: 1;
            cursor: pointer;
            padding: 4px 6px;
            border-radius: var(--bp-radius);
        }

        .BpTaskRemove:hover { color: var(--bp-danger); background: var(--bp-bg); }

        .BpEmptyBox { padding: 22px 14px; text-align: center; border: 1px dashed var(--bp-border-strong); border-radius: 6px; background: var(--bp-bg); font-size: 12.5px; }

        /* -- 运行记录 ------------------------------------------------------ */
        .BpRuns { margin-top: 20px; }

        .BpRunsBar {
            display: flex;
            align-items: center;
            justify-content: space-between;
            gap: 10px;
            flex-wrap: wrap;
            margin-bottom: 12px;
        }

        .BpRunsFilters { display: flex; align-items: center; gap: 8px; flex-wrap: wrap; }
        .BpRunsFilters .BpFieldInput { width: auto; min-width: 140px; padding: 6px 9px; background: var(--bp-bg); }
        .BpRunsTools { display: flex; align-items: center; gap: 10px; margin-left: auto; }

        .BpTableWrap {
            border: 1px solid var(--bp-border);
            border-radius: 6px;
            background: var(--bp-bg);
            overflow-x: auto;
        }

        .BpTableWrap .BpEmpty { padding: 24px 14px; text-align: center; }

        .BpTable { width: 100%; min-width: 820px; border-collapse: collapse; font-size: 13px; }
        .BpTable th, .BpTable td { text-align: left; padding: 9px 12px; border-bottom: 1px solid var(--bp-border); vertical-align: top; }
        .BpTable tr:last-child td { border-bottom: 0; }
        .BpTable th { color: var(--bp-muted); font-weight: 600; font-size: 12px; white-space: nowrap; background: var(--bp-panel); }
        .BpTable tbody tr:hover { background: color-mix(in srgb, var(--bp-text) 3%, transparent); }
        .BpTable td.BpErr { color: var(--bp-danger); word-break: break-word; max-width: 360px; }
        .BpNowrap { white-space: nowrap; }

        .BpRunsPager { display: flex; align-items: center; justify-content: space-between; gap: 10px; margin-top: 12px; }
        .BpPagerButtons { display: flex; gap: 6px; }

        .BpBadge { display: inline-block; padding: 1px 8px; border-radius: 999px; font-size: 11.5px; font-weight: 600; white-space: nowrap; }
        .BpBadge--success { color: var(--bp-ok); background: color-mix(in srgb, var(--bp-ok) 14%, transparent); }
        .BpBadge--failed { color: var(--bp-danger); background: color-mix(in srgb, var(--bp-danger) 14%, transparent); }
        .BpBadge--pending, .BpBadge--running { color: #c08b1e; background: rgba(192, 139, 30, .14); }
        .BpBadge--skipped { color: var(--bp-muted); background: var(--bp-panel); }

        .BpEmpty { color: var(--bp-muted); font-size: 13px; padding: 8px 2px; }

        /* -- 按钮与提示 ---------------------------------------------------- */
        /* 不使用 Flarum 的 .Button 类名，避免内嵌后与后台自身按钮样式互相覆盖。 */
        .BpButton {
            display: inline-flex;
            align-items: center;
            gap: 6px;
            padding: 7px 12px;
            border: 1px solid var(--bp-border);
            border-radius: var(--bp-radius);
            background: var(--bp-bg);
            color: inherit;
            font: inherit;
            text-decoration: none;
            cursor: pointer;
        }

        .BpButton:hover:not([disabled]) { border-color: var(--bp-primary); }
        .BpButton--primary { background: var(--bp-primary); border-color: var(--bp-primary); color: #fff; }
        .BpButton--primary:hover:not([disabled]) { filter: brightness(1.06); }
        .BpButton--danger { color: var(--bp-danger); border-color: color-mix(in srgb, var(--bp-danger) 45%, transparent); }
        .BpButton--danger:hover { background: color-mix(in srgb, var(--bp-danger) 10%, transparent); }
        .BpButton--sm { padding: 4px 10px; font-size: 12.5px; }
        .BpButton[disabled] { opacity: .55; cursor: not-allowed; }

        .BpToast {
            position: fixed;
            right: 20px;
            bottom: 20px;
            max-width: 380px;
            padding: 10px 14px;
            border-radius: var(--bp-radius);
            background: #2f3540;
            color: #fff;
            font-size: 13px;
            opacity: 0;
            transform: translateY(8px);
            transition: opacity .18s, transform .18s;
            pointer-events: none;
            z-index: 1200;
        }

        .BpToast.BpToast--show { opacity: 1; transform: translateY(0); }
        .BpToast.BpToast--error { background: var(--bp-danger); }
        .BpToast.BpToast--ok { background: var(--bp-ok); }

        .BpSaving { color: var(--bp-muted); font-size: 12px; }

        /* -- 任务配置抽屉：承载任意复杂度的 schema -------------------------- */
        .BpDrawerBackdrop {
            position: fixed;
            inset: 0;
            background: rgba(15, 20, 28, .34);
            z-index: 1100;
        }

        .BpDrawer {
            position: fixed;
            top: 0;
            right: 0;
            bottom: 0;
            display: flex;
            flex-direction: column;
            width: min(560px, 100vw);
            background: var(--bp-bg);
            color: var(--bp-text);
            border-left: 1px solid var(--bp-border);
            box-shadow: -12px 0 32px rgba(0, 0, 0, .14);
            z-index: 1101;
        }

        .BpDrawer[hidden], .BpDrawerBackdrop[hidden] { display: none; }

        .BpDrawerHead {
            display: flex;
            align-items: flex-start;
            justify-content: space-between;
            gap: 12px;
            padding: 16px 20px 14px;
            background: var(--bp-panel);
            border-bottom: 1px solid var(--bp-border);
        }

        .BpDrawerTitleWrap { min-width: 0; }
        .BpDrawerEyebrow { display: block; font-size: 11.5px; font-weight: 600; color: var(--bp-muted); }
        .BpDrawerTitle { margin: 2px 0 0; font-size: 17px; font-weight: 700; line-height: 1.35; overflow-wrap: anywhere; }
        .BpDrawerSub { margin: 3px 0 0; font-size: 12.5px; color: var(--bp-muted); overflow-wrap: anywhere; }
        .BpDrawerBody { flex: 1; overflow-y: auto; padding: 18px 20px 24px; }
        .BpDrawerBody .BpConfig { margin: 0; border: 0; background: transparent; }
        .BpDrawerBody .BpConfigHead { display: none; }
        .BpDrawerBody .BpConfigBody { padding: 0; }

        @media (max-width: 560px) {
            .BpDrawerHead { padding: 14px 16px 12px; }
            .BpDrawerBody { padding: 14px 16px 20px; }
        }
    </style>
<div class="BpRoot">
<div class="BpWrap">
    <header class="BpHeader">
        <div>
            <h1>机器人编排</h1>
            <p class="BpSub">
                左侧是可用任务池，右侧是机器人列表。把任务拖到机器人卡片即可启用，拖动可调整执行顺序；
                点任务右侧的「+」或机器人卡片内的「×」也能完成同样的操作。
            </p>
        </div>
    </header>

    @php
        $frequencyLabels = [
            'minute' => '每分钟',
            '5min' => '每 5 分钟',
            '10min' => '每 10 分钟',
            '15min' => '每 15 分钟',
            '30min' => '每 30 分钟',
            'hour' => '每小时',
        ];
        $frequencyLabel = $frequencyLabels[$settings['tickFrequency']] ?? $settings['tickFrequency'];
        $statusLabels = [
            'pending' => '待执行',
            'running' => '执行中',
            'success' => '成功',
            'failed' => '失败',
            'skipped' => '已跳过',
        ];
    @endphp

    <section class="BpOverview" aria-label="运行概览">
        <div class="BpStatGrid">
            <div class="BpStat">
                <span class="BpStatLabel">调度心跳</span>
                <span class="BpStatValue">
                    <span class="BpDot {{ $settings['tickEnabled'] ? 'BpDot--on' : 'BpDot--off' }}"></span>
                    {{ $settings['tickEnabled'] ? '已启用' : '已停用' }}
                </span>
                <span class="BpStatSub">{{ $frequencyLabel }}检查一次到期任务</span>
            </div>
            <div class="BpStat">
                <span class="BpStatLabel">并发执行</span>
                <span class="BpStatValue">最多 {{ $settings['concurrency'] }} 个任务</span>
                <span class="BpStatSub">同时运行，单任务超时 300 秒</span>
            </div>
            <div class="BpStat">
                <span class="BpStatLabel">近 24 小时运行</span>
                <span class="BpStatValue">{{ $stats['runs']['last24h']['total'] }} 次</span>
                <span class="BpStatSub">成功 {{ $stats['runs']['last24h']['success'] }} · 失败 {{ $stats['runs']['last24h']['failed'] }}</span>
            </div>
            <div class="BpStat">
                <span class="BpStatLabel">近 7 天成功率</span>
                <span class="BpStatValue">{{ $stats['successRate7d'] !== null ? $stats['successRate7d'].'%' : '—' }}</span>
                <span class="BpStatSub">{{ $stats['successRate7d'] !== null ? '按全部终态运行计算' : '暂无终态运行记录' }}</span>
            </div>
        </div>
        <div class="BpMetaBar">
            <span class="BpMetaItem">Bot 分组<b>{{ $settings['groupName'] ?: '自动创建中…' }}</b></span>
            <span class="BpMetaItem">运行记录保留<b>{{ $settings['retentionDays'] }} 天</b></span>
            <span class="BpMetaItem">卡死清扫阈值<b>{{ $settings['staleMinutes'] }} 分钟</b></span>
            <span class="BpMetaItem">忽略机器人自触发<b>{{ $settings['ignoreBotActors'] ? '是' : '否' }}</b></span>
        </div>
    </section>

    <div class="BpWorkspace">
        <aside class="BpCard BpPoolPanel">
            <div class="BpSectionHead">
                <div class="BpSectionHeadText">
                    <h2>任务池 <span class="BpCount" id="bp-pool-summary"></span></h2>
                    <p class="BpHint">由已启用扩展注册的任务会实时出现在这里；看到卡片即表示该扩展已成功加载。</p>
                </div>
            </div>
            <div class="BpPoolList" id="bp-pool"></div>
            <div class="BpEmpty BpEmptyBox" id="bp-pool-empty" hidden>暂无已注册任务。</div>
        </aside>

        <section class="BpCard BpBotsPanel">
            <div class="BpSectionHead">
                <div class="BpSectionHeadText">
                    <h2>机器人 <span class="BpCount" id="bp-bot-summary"></span></h2>
                    <p class="BpHint">机器人必须是普通用户（管理员账号会被拒绝）。添加后自动加入 Bot 分组，无需手动建组。</p>
                </div>
                <div class="BpAddRow">
                    <input id="bp-add-user" type="number" min="1" placeholder="用户 ID" aria-label="机器人用户 ID">
                    <button class="BpButton BpButton--primary" id="bp-add-btn" type="button">添加机器人</button>
                    <span class="BpSaving" id="bp-saving"></span>
                </div>
            </div>
            <div class="BpBotList" id="bp-bots"></div>
            <div class="BpEmpty BpEmptyBox" id="bp-bots-empty" hidden>还没有机器人账号，在上方输入用户 ID 添加即可。</div>
        </section>
    </div>

    <section class="BpCard BpRuns">
        <div class="BpSectionHead">
            <div class="BpSectionHeadText">
                <h2>运行记录</h2>
                <p class="BpHint">由队列 worker 实际执行的结果，失败原因直接显示；可按任务、状态、机器人筛选翻页。</p>
            </div>
        </div>
        <div class="BpRunsBar">
            <div class="BpRunsFilters">
                <select id="bp-run-task" class="BpFieldInput" aria-label="按任务筛选">
                    <option value="">全部任务</option>
                    @foreach ($tasks as $task)
                        <option value="{{ $task['key'] }}">{{ $task['label'] }}（{{ $task['key'] }}）</option>
                    @endforeach
                </select>
                <select id="bp-run-status" class="BpFieldInput" aria-label="按状态筛选">
                    <option value="">全部状态</option>
                    @foreach (\Lcoy\BotPlatform\Run\TaskRun::STATUSES as $status)
                        <option value="{{ $status }}">{{ $statusLabels[$status] ?? $status }}</option>
                    @endforeach
                </select>
                <select id="bp-run-bot" class="BpFieldInput" aria-label="按机器人筛选">
                    <option value="">全部机器人</option>
                    @foreach ($accounts as $account)
                        <option value="{{ $account['userId'] }}">{{ $account['username'] }} #{{ $account['userId'] }}</option>
                    @endforeach
                </select>
            </div>
            <div class="BpRunsTools">
                <span class="BpSaving" id="bp-run-meta"></span>
                <button class="BpButton" id="bp-run-refresh" type="button">刷新</button>
            </div>
        </div>
        <div class="BpTableWrap" id="bp-run-host">
            <div class="BpEmpty">加载中…</div>
        </div>
        <div class="BpRunsPager" id="bp-run-pager" hidden>
            <span id="bp-run-page" class="BpSaving"></span>
            <div class="BpPagerButtons">
                <button class="BpButton BpButton--sm" id="bp-run-prev" type="button">上一页</button>
                <button class="BpButton BpButton--sm" id="bp-run-next" type="button">下一页</button>
            </div>
        </div>
    </section>
</div>

<div class="BpDrawerBackdrop" id="bp-drawer-backdrop" hidden></div>
<aside class="BpDrawer" id="bp-drawer" hidden aria-hidden="true" aria-labelledby="bp-drawer-title">
    <div class="BpDrawerHead">
        <div class="BpDrawerTitleWrap">
            <span class="BpDrawerEyebrow">机器人任务配置</span>
            <h3 class="BpDrawerTitle" id="bp-drawer-title"></h3>
            <p class="BpDrawerSub" id="bp-drawer-sub"></p>
        </div>
        <button class="BpTaskRemove" id="bp-drawer-close" type="button" title="关闭配置" aria-label="关闭配置">×</button>
    </div>
    <div class="BpDrawerBody" id="bp-drawer-body"></div>
</aside>

<div class="BpToast" id="bp-toast"></div>

<script>
    window.__BP__ = {
        csrf: @json($csrfToken),
        tasks: @json($tasks),
        tags: @json($tags ?? []),
        accounts: @json($accounts),
        endpoint: @json($panelEndpoint),
        runEndpoint: @json($runEndpoint),
        runsEndpoint: @json($runsEndpoint),
    };
</script>
<script>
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
</script>
</div>
</div>
