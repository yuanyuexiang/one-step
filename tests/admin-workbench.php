<?php
/** Read-only dashboard rendering and capability checks; run with wp eval-file. */
function xdj_admin_check($condition, $message) {
    if (!$condition) throw new RuntimeException($message);
}
$previous = wp_get_current_user();
$users = get_users(['role'=>'administrator','number'=>1]);
xdj_admin_check((bool)$users, 'Administrator fixture required');
try {
    wp_set_current_user($users[0]->ID);
    ob_start();
    xdj_render_workbench();
    $html = ob_get_clean();
    foreach (['小当家运营工作台','待处理询盘','site-health.php','xdj-inquiries','zh-hans','zh-hant','English','Español'] as $text) {
        xdj_admin_check(str_contains($html, $text), 'Missing dashboard content: '.$text);
    }
    global $wpdb;
    $expected = (int)$wpdb->get_var("SELECT COUNT(*) FROM {$wpdb->posts} p WHERE p.post_type='product' AND p.post_status='publish' AND NOT EXISTS (SELECT 1 FROM {$wpdb->postmeta} m WHERE m.post_id=p.ID AND m.meta_key='_xdj_alias_of')");
    xdj_admin_check(xdj_workbench_count('product') === $expected, 'All-language product count mismatch');
    // Sparse UTC days around New Year, plus an out-of-range record.
    $daily = [['2026-01-03','4'], ['2026-01-01','9'], ['2025-12-29','7'], ['2025-09-01','51']];
    $week = xdj_view_series($daily, 7, '2026-01-03');
    xdj_admin_check(array_values($week) === [0,7,0,0,9,0,4], 'UTC dates missing or reordered');
    xdj_admin_check(xdj_view_series($daily, 1, '2026-01-03') === ['01/03'=>4], 'Today only');
    xdj_admin_check(array_values(xdj_view_series($daily, 30, '2026-01-03')) === [0,0,0,0,7,13], 'Five-day buckets');
    xdj_admin_check(array_values(xdj_view_series($daily, 90, '2026-01-03')) === [0,0,0,0,0,20], 'Fifteen-day buckets');
    ob_start();
    xdj_views_chart(xdj_view_series([], 7, '2026-01-03'), 7);
    $empty = ob_get_clean();
    xdj_admin_check(str_contains($empty, '本期暂无浏览记录') && !str_contains($empty, 'xdj-bars'), 'Empty trend');
    ob_start();
    xdj_metrics_dashboard();
    $report = ob_get_clean();
    foreach (['页面浏览','联系互动','开始填写','提交成功','互动明细','每日访问与表单','询盘与成交','用户体验'] as $text) {
        xdj_admin_check(str_contains($report, $text), 'Missing report section: '.$text);
    }
    $limited = clone wp_get_current_user();
    $limited->allcaps = ['read'=>true,'edit_posts'=>true];
    $GLOBALS['current_user'] = $limited;
    ob_start();
    xdj_render_workbench();
    $limited_html = ob_get_clean();
    foreach (['xdj-inquiries','最近询盘','网站服务设置','site-health.php'] as $private) {
        xdj_admin_check(!str_contains($limited_html, $private), 'Private dashboard content leaked: '.$private);
    }
    ob_start();
    xdj_metrics_dashboard();
    xdj_admin_check(ob_get_clean() === '', 'Restricted account can see metrics');
    wp_set_current_user(0);
    ob_start();
    xdj_render_workbench();
    xdj_admin_check(ob_get_clean() === '', 'Anonymous rendering must be empty');
} finally {
    $GLOBALS['current_user'] = $previous;
}
echo "Admin workbench checks passed\n";
