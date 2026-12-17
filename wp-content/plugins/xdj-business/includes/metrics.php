<?php
if (!defined('ABSPATH')) exit;

const XDJ_EVENTS = [
    'view'=>'浏览','visitor'=>'自愿计数的浏览器','phone'=>'电话点击','email'=>'邮件点击','wechat'=>'微信展开',
    'start'=>'开始填写','saved'=>'提交成功','assistant'=>'助手搜索','draft'=>'生成草稿',
    'lcp'=>'LCP','cls'=>'CLS','inp'=>'INP',
];

function xdj_install_metrics() {
    global $wpdb;
    require_once ABSPATH.'wp-admin/includes/upgrade.php';
    dbDelta("CREATE TABLE {$wpdb->prefix}xdj_daily (
        day date NOT NULL,
        metric varchar(12) NOT NULL,
        page_id bigint unsigned NOT NULL,
        locale varchar(10) NOT NULL,
        channel varchar(12) NOT NULL,
        samples bigint unsigned NOT NULL DEFAULT 0,
        good bigint unsigned NOT NULL DEFAULT 0,
        PRIMARY KEY  (day,metric,page_id,locale,channel)
    ) ".$wpdb->get_charset_collate().';');
    if ($wpdb->last_error || !$wpdb->get_var("SHOW TABLES LIKE '{$wpdb->prefix}xdj_daily'")) WP_CLI::error('Analytics schema failed.');
    update_option('xdj_daily_ready', 1);
}
add_action('xdj_process_notifications', function () {
    global $wpdb;
    if (get_option('xdj_daily_ready')) {
        $wpdb->query("DELETE FROM {$wpdb->prefix}xdj_daily WHERE day < UTC_DATE() - INTERVAL 89 DAY");
    }
});

add_action('wp_enqueue_scripts', function () {
    if (!get_option('xdj_daily_ready') || is_user_logged_in() || !is_singular(['page','product'])) return;
    $base = plugins_url('assets/', dirname(__DIR__).'/xdj-business.php');
    wp_enqueue_script('xdj-vitals', $base.'vendor/web-vitals-5.1.0.js', [], '5.1.0', true);
    wp_enqueue_script('xdj-metrics', $base.'metrics.js', ['xdj-vitals'], filemtime(dirname(__DIR__).'/assets/metrics.js'), true);
    $page = get_queried_object_id();
    $lang = xdj_lang();
    $data = ['page'=>$page,'lang'=>$lang,'url'=>rest_url('xdj/v1/metrics'),
        'token'=>wp_create_nonce("xdj_metrics_{$page}_{$lang}")];
    wp_add_inline_script('xdj-metrics', 'window.xdjMetrics = '.wp_json_encode($data).';', 'before');
});

add_action('rest_api_init', function () {
    register_rest_route('xdj/v1','/metrics', [
        'methods'=>'POST','permission_callback'=>'__return_true','callback'=>'xdj_metrics_receive',
    ]);
});

function xdj_metrics_receive($request) {
    global $wpdb;
    $bad = new WP_Error('invalid', 'Invalid event', ['status'=>400]);
    if (!get_option('xdj_daily_ready') || strlen($request->get_body()) > 1024) return $bad;
    $origin = $request->get_header('origin');
    if (!$origin || wp_parse_url($origin, PHP_URL_HOST) !== wp_parse_url(home_url(), PHP_URL_HOST)) return $bad;
    $data = $request->get_json_params();
    if (!is_array($data) || array_filter($data, fn($v)=>!is_scalar($v))) return $bad;
    $page = absint($data['page'] ?? 0);
    $lang = sanitize_key($data['lang'] ?? '');
    $event = sanitize_key($data['event'] ?? '');
    $channel = sanitize_key($data['channel'] ?? '');
    if (!isset(XDJ_EVENTS[$event]) || !in_array($lang, XDJ_LANGUAGES, true) ||
        !in_array($channel, ['direct','campaign','search','social','referral','market','assistant'], true) ||
        !wp_verify_nonce($data['token'] ?? '', "xdj_metrics_{$page}_{$lang}") ||
        get_post_status($page) !== 'publish') return $bad;
    $rate = 'xdj_daily_'.hash_hmac('sha256', xdj_client_address().gmdate('YmdHi'), wp_salt());
    $count = (int)get_transient($rate);
    if ($count >= 240) return new WP_Error('rate','Try later',['status'=>429]);
    set_transient($rate, $count + 1, 90);
    $targets = ['lcp'=>2500,'inp'=>200,'cls'=>0.1];
    $good = 0;
    if (isset($targets[$event])) {
        if (!is_numeric($data['value'] ?? null) || $data['value'] < 0) return $bad;
        $good = (int)($data['value'] <= $targets[$event]);
    }
    $ok = $wpdb->query($wpdb->prepare("INSERT INTO {$wpdb->prefix}xdj_daily
        (day,metric,page_id,locale,channel,samples,good) VALUES (UTC_DATE(),%s,%d,%s,%s,1,%d)
        ON DUPLICATE KEY UPDATE samples=samples+1,good=good+%d", $event, $page, $lang, $channel, $good, $good));
    return new WP_REST_Response(null, $ok === false ? 503 : 204);
}

add_action('admin_menu', function () {
    add_menu_page('获客与性能', '获客与性能', 'manage_options', 'xdj-metrics', 'xdj_metrics_dashboard', 'dashicons-chart-bar', 27);
});

function xdj_report_table($title, $fields, $rows) {
    echo '<section class="xdj-panel"><h2>'.esc_html($title).'</h2>';
    if (!$rows) {
        echo '<p>本期暂无样本</p></section>';
        return;
    }
    echo '<table class="widefat striped"><thead><tr>';
    foreach ($fields as $field) echo '<th>'.esc_html($field).'</th>';
    echo '</tr></thead><tbody>';
    foreach ($rows as $row) {
        echo '<tr>';
        foreach ($row as $cell) echo '<td>'.esc_html($cell).'</td>';
        echo '</tr>';
    }
    echo '</tbody></table></section>';
}

// A fixed UTC calendar keeps missing days in place. The detail table retains daily precision.
function xdj_view_series($daily, $days, $today) {
    $views = array_column($daily, 1, 0);
    $step = $days > 7 ? intdiv($days, 6) : 1;
    $first = strtotime($today.' UTC') - ($days - 1) * DAY_IN_SECONDS;
    $series = [];
    for ($i = 0; $i < $days; $i += $step) {
        $start = $first + $i * DAY_IN_SECONDS;
        $label = gmdate('m/d', $start);
        if ($step > 1) $label .= '–'.gmdate('m/d', $start + ($step - 1) * DAY_IN_SECONDS);
        $total = 0;
        for ($j = 0; $j < $step; $j++) {
            $total += (int)($views[gmdate('Y-m-d', $start + $j * DAY_IN_SECONDS)] ?? 0);
        }
        $series[$label] = $total;
    }
    return $series;
}

function xdj_views_chart($series, $days) {
    $peak = max($series);
    $unit = 10 ** max(0, floor(log10(max(1, $peak / 4))));
    $tick = (int)(ceil($peak / (4 * $unit)) * $unit);
    ?>
    <section class="xdj-panel xdj-trend">
        <div class="xdj-panel-heading">
            <h2><?php echo $days > 7 ? '每 '.(int)($days / 6).' 天浏览量' : '每日浏览趋势'; ?></h2>
            <?php if ($peak): ?>
                <div class="xdj-views-switch hide-if-no-js" role="group" aria-label="浏览量展示方式">
                    <button type="button" aria-label="柱状图" title="柱状图" aria-pressed="true" aria-controls="xdj-bars"><?php echo xdj_admin_icon('chart'); ?></button>
                    <button type="button" aria-label="表格" title="表格" aria-pressed="false" aria-controls="xdj-view-table"><?php echo xdj_admin_icon('table'); ?></button>
                </div>
            <?php endif; ?>
        </div>
        <?php if ($peak): ?>
            <div id="xdj-bars">
                <div class="xdj-axis" aria-hidden="true">
                    <?php for ($i = 4; $i >= 0; $i--): ?>
                        <span><?php echo esc_html(number_format_i18n($tick * $i)); ?></span>
                    <?php endfor; ?>
                </div>
                <ul class="xdj-bars">
                    <?php foreach ($series as $label=>$count): ?>
                        <li style="--xdj-height:<?php echo esc_attr(round(25 * $count / $tick, 3)); ?>%">
                            <span><?php echo esc_html($label); ?></span>
                            <strong><?php echo esc_html(number_format_i18n($count)); ?></strong>
                        </li>
                    <?php endforeach; ?>
                </ul>
            </div>
            <table id="xdj-view-table" class="widefat striped" hidden>
                <thead><tr><th>日期（UTC）</th><th>浏览量</th></tr></thead>
                <tbody>
                <?php foreach ($series as $label=>$count): ?>
                    <tr><td><?php echo esc_html($label); ?></td><td><?php echo esc_html(number_format_i18n($count)); ?></td></tr>
                <?php endforeach; ?>
                </tbody>
            </table>
        <?php else: ?>
            <p class="xdj-empty">本期暂无浏览记录</p>
        <?php endif; ?>
    </section>
    <?php
}

function xdj_metrics_dashboard() {
    if (!current_user_can('manage_options')) return;
    global $wpdb;
    $days = (int)($_GET['days'] ?? 7);
    if (!in_array($days, [1,7,30,90], true)) $days = 7;
    $today = gmdate('Y-m-d');
    $from = $wpdb->prepare('DATE(%s) - INTERVAL %d DAY', $today, $days - 1);
    $stats = $wpdb->prefix.'xdj_daily';
    $leads = xdj_inquiry_table();
    $summary = $wpdb->get_results("SELECT metric, SUM(samples) n, SUM(good) ok FROM $stats WHERE day >= $from GROUP BY metric", OBJECT_K);
    $daily = $wpdb->get_results("SELECT day,SUM(IF(metric='view',samples,0)),SUM(IF(metric='visitor',samples,0)),
        SUM(IF(metric='start',samples,0)),SUM(IF(metric='saved',samples,0)) FROM $stats WHERE day >= $from GROUP BY day ORDER BY day DESC", ARRAY_N);
    $series = xdj_view_series($daily, $days, $today);
    $count = static fn($key) => (int)($summary[$key]->n ?? 0);
    $cards = [
        ['页面浏览', 'eye', array_sum($series)],
        ['联系互动', 'phone', $count('phone') + $count('email') + $count('wechat')],
        ['开始填写', 'pen', $count('start')],
        ['提交成功', 'sent', $count('saved')],
    ];
    ?>
    <div class="wrap xdj-report">
        <div class="xdj-report-header">
            <h1>获客与性能</h1>
            <details class="xdj-report-help">
                <summary><?php echo xdj_admin_icon('info'); ?>统计说明</summary>
                <div>
                    <p>按 UTC 日汇总，保留 90 天。趋势图中没有浏览记录的日期按 0 次展示。浏览器数只统计自愿开启的浏览器，每日去重。匿名事件可能受拦截、刷新或自动访问影响。</p>
                    <p>联系互动为电话点击、邮件点击和微信展开的次数之和。开始填写和提交成功为浏览器事件，原生表单与成交以数据库统计为准。</p>
                    <p>询盘统计排除 .invalid 测试邮箱。市场浏览表示页面兴趣，国家来自询盘填写。</p>
                </div>
            </details>
            <nav aria-label="统计周期" class="xdj-period">
                <?php foreach ([1,7,30,90] as $n): ?>
                    <a href="<?php echo esc_url(add_query_arg('days', $n)); ?>"<?php if ($days === $n) echo ' aria-current="page"'; ?>>近 <?php echo $n; ?> 天</a>
                <?php endforeach; ?>
            </nav>
        </div>
        <hr class="wp-header-end">
        <div class="xdj-summary">
            <?php foreach ($cards as [$label,$icon,$value]): ?>
                <div class="xdj-panel">
                    <span><?php echo esc_html($label).xdj_admin_icon($icon); ?></span>
                    <strong><?php echo esc_html(number_format_i18n($value)); ?></strong>
                </div>
            <?php endforeach; ?>
        </div>
        <div class="xdj-insights">
            <?php xdj_views_chart($series, $days); ?>
            <section class="xdj-panel">
                <div class="xdj-panel-heading"><h2>互动明细</h2><span>次数</span></div>
                <ul class="xdj-interactions">
                    <?php foreach (['phone'=>'phone','email'=>'mail','wechat'=>'speech','assistant'=>'search','draft'=>'note'] as $event=>$icon): ?>
                        <li><?php echo xdj_admin_icon($icon).esc_html(XDJ_EVENTS[$event]); ?><strong><?php echo esc_html(number_format_i18n($count($event))); ?></strong></li>
                    <?php endforeach; ?>
                </ul>
            </section>
        </div>
    <?php
    xdj_report_table('每日访问与表单', ['日期','浏览','自愿计数浏览器','开始','成功'], $daily);
    $pages = $wpdb->get_results("SELECT page_id,locale,SUM(IF(metric='view',samples,0)),SUM(IF(metric='start',samples,0)),SUM(IF(metric='saved',samples,0))
        FROM $stats WHERE day >= $from GROUP BY page_id,locale ORDER BY 3 DESC LIMIT 30", ARRAY_N);
    foreach ($pages as &$row) $row[0] = get_the_title($row[0]) ?: '已移除';
    unset($row);
    xdj_report_table('市场页浏览', ['市场','浏览','开始','提交'], $wpdb->get_results("SELECT m.meta_value,
        SUM(IF(metric='view',samples,0)),SUM(IF(metric='start',samples,0)),SUM(IF(metric='saved',samples,0))
        FROM $stats s JOIN {$wpdb->postmeta} m ON m.post_id=s.page_id AND m.meta_key='_xdj_market'
        WHERE day >= $from GROUP BY m.meta_value ORDER BY 2 DESC", ARRAY_N));
    xdj_report_table('热门页面 · 前 30', ['页面','语言','浏览','开始','成功'], $pages);
    xdj_report_table('访问来源', ['类型','浏览','提交'], $wpdb->get_results("SELECT channel,SUM(IF(metric='view',samples,0)),SUM(IF(metric='saved',samples,0)) FROM $stats WHERE day >= $from GROUP BY channel", ARRAY_N));
    foreach (['country'=>'门店国家','product_id'=>'产品','channel'=>'提交来源','locale'=>'语言','owner_id'=>'负责人'] as $key=>$label) {
        $rows = $wpdb->get_results("SELECT $key,COUNT(*),SUM(status='converted'),ROUND(100*AVG(status='converted'),1)
            FROM $leads WHERE created_at >= $from AND email NOT LIKE '%.invalid' GROUP BY $key ORDER BY 2 DESC", ARRAY_N);
        foreach ($rows as &$row) {
            if ($key === 'product_id') $row[0] = $row[0] ? get_the_title($row[0]) : '未指定';
            if ($key === 'owner_id') $row[0] = xdj_lead_owners()[$row[0]] ?? '未分配';
        }
        unset($row);
        xdj_report_table('询盘与成交 · '.$label, [$label,'询盘','已转化','转化率 %'], $rows);
    }
    $vitals = [];
    foreach (['lcp'=>'LCP ≤ 2.5 秒','cls'=>'CLS ≤ 0.1','inp'=>'INP ≤ 200 毫秒'] as $key=>$name) {
        $n = (int)($summary[$key]->n ?? 0);
        $vitals[] = [$name,$n,$n ? round(100*$summary[$key]->ok/$n, 1).'%' : '暂无样本'];
    }
    xdj_report_table('用户体验 · 支持该指标的浏览器', ['指标','样本','达标占比'], $vitals);
    echo '</div>';
}
