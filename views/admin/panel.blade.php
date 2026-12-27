<link rel="stylesheet" href="{{ $panelAssetCss }}?v={{ $panelCssVersion }}">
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
<script src="{{ $panelAssetJs }}?v={{ $panelJsVersion }}"></script>
