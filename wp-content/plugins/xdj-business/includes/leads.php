<?php
if (!defined('ABSPATH')) exit;

const XDJ_STATES = ['new'=>'新询盘','assigned'=>'已分配','contacted'=>'已联系','following'=>'跟进中','converted'=>'已转化','closed'=>'已关闭'];

function xdj_assign_owner($data) {
    foreach (get_option('xdj_routes', []) as $rule) {
        foreach (['country','locale','service','product_id'] as $field) {
            if (!empty($rule[$field]) && $rule[$field] != $data[$field]) continue 2;
        }
        if (user_can($rule['owner_id'], 'manage_options')) return (int)$rule['owner_id'];
    }
    return 0;
}

function xdj_mail_ready() {
    return is_email(get_option('xdj_notification_email', '')) && getenv('ONESTEP_SMTP_HOST')
        && getenv('ONESTEP_SMTP_USER') && (getenv('ONESTEP_SMTP_PASSWORD') || is_readable(getenv('ONESTEP_SMTP_PASSWORD_FILE') ?: ''))
        && is_email(getenv('ONESTEP_SMTP_FROM') ?: '');
}

add_action('init', function () {
    if (!wp_next_scheduled('xdj_process_notifications')) {
        wp_schedule_event(time() + 60, 'hourly', 'xdj_process_notifications');
    }
}, 50);
add_action('xdj_process_notifications', 'xdj_deliver_leads');
function xdj_deliver_leads() {
    global $wpdb;
    if (!xdj_mail_ready() || get_option('xdj_inquiry_schema') !== '3') return;
    $table = xdj_inquiry_table();
    $lock = $table.'_mail';
    if (!$wpdb->get_var($wpdb->prepare('SELECT GET_LOCK(%s,0)', $lock))) return;
    try {
        // Only the submission path can opt a new row into the queue.
        $rows = $wpdb->get_results("SELECT id,reference,email,notification_attempts FROM $table
            WHERE mail_ready=1 AND notification IN ('pending','failed') AND notification_attempts<5
            AND (next_attempt IS NULL OR next_attempt<=UTC_TIMESTAMP()) ORDER BY id LIMIT 10");
        foreach ($rows as $lead) {
            if (str_ends_with(strtolower($lead->email), '.invalid')) {
                $wpdb->update($table, ['notification'=>'test-skipped'], ['id'=>$lead->id]);
                continue;
            }
            $url = admin_url('admin.php?page=xdj-inquiries&lead='.(int)$lead->id);
            $ok = wp_mail(get_option('xdj_notification_email'), '[One Step] '.$lead->reference, "新询盘已保存，请登录后台跟进。\n".$url);
            $attempt = 1 + (int)$lead->notification_attempts;
            $wpdb->update($table, ['notification'=>$ok ? 'sent' : 'failed','notification_attempts'=>$attempt,
                'next_attempt'=>$ok ? null : gmdate('Y-m-d H:i:s', time() + 300 * (2 ** ($attempt - 1)))], ['id'=>$lead->id]);
        }
        if (count($rows) === 10) wp_schedule_single_event(time()+60, 'xdj_process_notifications');
    } finally {
        $wpdb->get_var($wpdb->prepare('SELECT RELEASE_LOCK(%s)', $lock));
    }
}

add_action('admin_menu', function () {
    add_menu_page('网站询盘', '网站询盘', 'manage_options', 'xdj-inquiries', 'xdj_inquiry_admin', 'dashicons-email-alt', 26);
    add_options_page('网站服务设置', '网站服务设置', 'manage_options', 'xdj-service-settings', 'xdj_service_settings');
});

function xdj_lead_owners() {
    static $owners;
    if (!isset($owners)) {
        $owners = [];
        foreach (get_users(['capability'=>'manage_options']) as $user) $owners[$user->ID] = $user->display_name;
    }
    return $owners;
}
function xdj_pick($name, $options, $value, $label) {
    echo '<label>'.esc_html($label).' <select name="'.esc_attr($name).'">';
    foreach ($options as $key=>$name) {
        echo '<option value="'.esc_attr($key).'" '.selected((string)$value, (string)$key, false).'>'.esc_html($name).'</option>';
    }
    echo '</select></label> ';
}

function xdj_service_settings() {
    if (!current_user_can('manage_options')) return;
    $dimensions = [
        'country'=>['国家', array_combine($codes = [...array_keys(XDJ_MARKETS),'CN','ZZ'], $codes)],
        'locale'=>['语言', array_combine(XDJ_LANGUAGES, XDJ_LANGUAGES)],
        'service'=>['业务', ['print'=>'印刷','ordering'=>'点餐','equipment'=>'设备','other'=>'其他']],
        'owner_id'=>['负责人', xdj_lead_owners()],
    ];
    if ($_SERVER['REQUEST_METHOD'] === 'POST') {
        check_admin_referer('xdj_service_settings');
        $email = trim(wp_unslash($_POST['notification_email'] ?? ''));
        if ($email && !is_email($email)) wp_die('请填写有效邮箱。');
        $rules = [];
        foreach (array_slice((array)($_POST['routes'] ?? []), 0, 50) as $rule) {
            if (empty($rule['owner_id'])) continue;
            $row = [];
            foreach ($dimensions as $field=>[, $options]) {
                $value = sanitize_text_field($rule[$field] ?? '');
                if ($value !== '' && !isset($options[$value])) wp_die('分配条件无效。');
                $row[$field] = $value;
            }
            $row['product_id'] = absint($rule['product_id'] ?? 0);
            if ($row['product_id'] && get_post_type($row['product_id']) !== 'product') wp_die('产品编号无效。');
            $rules[] = $row;
        }
        update_option('xdj_routes', $rules);
        update_option('xdj_notification_email', sanitize_email($email));
        echo '<div class="notice notice-success"><p>设置已保存。</p></div>';
    }
    echo '<div class="wrap"><h1>网站服务设置</h1><form method="post">';
    wp_nonce_field('xdj_service_settings');
    echo '<h2>询盘提醒</h2><label>通知收件人 <input type="email" name="notification_email" value="'.esc_attr(get_option('xdj_notification_email','')).'"></label>';
    echo '<p>'.(xdj_mail_ready() ? '传输参数和收件人已配置，实际投递待核验。' : '邮件配置不完整，使用后台提醒。').' 仅为配置完成后的新询盘创建邮件任务，邮件只含编号和后台链接。</p>';
    echo '<h2>自动分配</h2><p>从上到下匹配第一条规则。产品编号对应具体语言版本，留空不限。负责人仅限有网站管理权限的账号，改为“不启用”后保存可删除该行。</p>';
    $routes = get_option('xdj_routes', []);
    foreach (array_merge($routes, [[],[],[]]) as $i=>$rule) {
        echo '<p>';
        foreach ($dimensions as $field=>[$label,$options]) {
            xdj_pick("routes[$i][$field]", [''=>$field === 'owner_id' ? '不启用' : '不限'] + $options, $rule[$field] ?? '', $label);
        }
        echo '<label>产品编号 <input type="number" min="1" class="small-text" name="routes['.(int)$i.'][product_id]" value="'.esc_attr(($rule['product_id'] ?? 0) ?: '').'"></label></p>';
    }
    echo '<h2>资料助手</h2><p>'.(xdj_ai_available() ? '已配置模型接口，仅在访客主动同意后调用。' : '仅检索本站公开资料。').'</p>';
    submit_button();
    echo '</form></div>';
}

function xdj_save_lead($id, $input) {
    global $wpdb;
    if (!current_user_can('manage_options')) return false;
    $table = xdj_inquiry_table();
    $status = sanitize_key($input['status'] ?? '');
    $owner = absint($input['owner_id'] ?? 0);
    $note = mb_substr(sanitize_textarea_field($input['note'] ?? ''), 0, 2000);
    $date = sanitize_text_field($input['follow_at'] ?? '');
    $due = $date ? DateTimeImmutable::createFromFormat('!Y-m-d\TH:i', $date, new DateTimeZone('UTC')) : null;
    if (!isset(XDJ_STATES[$status]) || ($owner && !user_can($owner, 'manage_options')) ||
        ($date && (!$due || $due->format('Y-m-d\TH:i') !== $date))) return false;
    $wpdb->query('START TRANSACTION');
    $previous = $wpdb->get_row($wpdb->prepare("SELECT * FROM $table WHERE id=%d FOR UPDATE", $id));
    if (!$previous) {
        $wpdb->query('ROLLBACK');
        return false;
    }
    $fields = ['status'=>$status,'owner_id'=>$owner,'follow_at'=>$due ? $due->format('Y-m-d H:i:s') : null];
    $entry = XDJ_STATES[$status].' · '.(xdj_lead_owners()[$owner] ?? '未分配').' · '.($date ?: '无定时提醒')."\n".$note;
    if ($wpdb->update($table, $fields, ['id'=>$id]) === false ||
        !$wpdb->insert($table.'_history', ['inquiry_id'=>$id,'actor'=>get_current_user_id(),'note'=>$entry,'created_at'=>gmdate('Y-m-d H:i:s')])) {
        $wpdb->query('ROLLBACK');
        return false;
    }
    return $wpdb->query('COMMIT') !== false;
}

add_action('admin_post_xdj_follow', function () {
    $id = absint($_POST['lead_id'] ?? 0);
    check_admin_referer('xdj_follow_'.$id);
    if (!xdj_save_lead($id, wp_unslash($_POST))) wp_die('无法更新，请检查权限或填写内容。', '', 403);
    wp_safe_redirect(admin_url('admin.php?page=xdj-inquiries&lead='.$id.'&updated=1'));
    exit;
});

function xdj_lead_filters() {
    return [
        'new'=>"status='new'",
        'late'=>"status NOT IN ('closed','converted') AND COALESCE(follow_at, DATE_ADD(created_at, INTERVAL 1 DAY)) < UTC_TIMESTAMP()",
        'failed'=>"notification='failed' AND mail_ready=1",
        'mine'=>'owner_id='.(int)get_current_user_id(),
    ];
}
function xdj_lead_alerts() {
    if (!current_user_can('manage_options')) return;
    global $wpdb;
    $table = xdj_inquiry_table();
    echo '<p class="xdj-reminders">';
    $totals = [];
    foreach (xdj_lead_filters() as $key=>$condition) $totals[] = "SUM($condition) AS total_$key";
    $counts = $wpdb->get_row('SELECT '.implode(', ', $totals)." FROM $table", ARRAY_A);
    foreach (['new'=>'新询盘','late'=>'跟进超时','failed'=>'邮件失败','mine'=>'分配给我'] as $key=>$name) {
        $count = (int)($counts['total_'.$key] ?? 0);
        echo '<a class="button" href="'.esc_url(admin_url('admin.php?page=xdj-inquiries&view='.$key)).'">'.esc_html($name.' · '.$count).'</a> ';
    }
    echo '</p>';
}
function xdj_inquiry_admin() {
    if (!current_user_can('manage_options')) return;
    global $wpdb;
    $id = absint($_GET['lead'] ?? 0);
    $page = max(1, absint($_GET['paged'] ?? 1));
    $table = xdj_inquiry_table();
    $where = $id ? $wpdb->prepare('id=%d', $id) : (xdj_lead_filters()[sanitize_key($_GET['view'] ?? '')] ?? '1=1');
    $rows = $wpdb->get_results($wpdb->prepare("SELECT * FROM $table WHERE $where ORDER BY id DESC LIMIT 26 OFFSET %d", ($page-1)*25));
    $history = [];
    if ($rows) {
        $ids = implode(',', array_map('absint', wp_list_pluck($rows, 'id')));
        foreach ($wpdb->get_results("SELECT * FROM {$table}_history WHERE inquiry_id IN ($ids) ORDER BY id DESC") as $event) {
            $history[$event->inquiry_id][] = $event;
        }
    }
    echo '<div class="wrap"><h1>网站询盘</h1><p>时间均为 UTC。未设提醒时，收到 24 小时后提示。成交和关闭后停止提示。<a href="'.esc_url(admin_url('admin.php?page=xdj-inquiries')).'">全部询盘</a></p>';
    xdj_lead_alerts();
    if (!empty($_GET['updated'])) echo '<p>跟进记录已保存。</p>';
    if (!$rows) echo '<p>暂无符合条件的询盘。</p>';
    foreach (array_slice($rows, 0, 25) as $row) {
        $statuses = ['disabled'=>'未启用','pending'=>'等待发送','failed'=>'发送失败','sent'=>'邮件服务已接受','test-skipped'=>'测试跳过'];
        $mail = !$row->mail_ready && in_array($row->notification, ['pending','failed'], true) ? '历史任务不补发' : ($statuses[$row->notification] ?? $row->notification);
        echo '<section class="xdj-panel xdj-lead"><h2>'.esc_html($row->reference.' · '.$row->created_at.' · '.$row->country.' / '.$row->locale.' / '.$row->service).'</h2>';
        echo '<p>'.esc_html(implode(' · ', [$row->name,$row->phone,$row->email])).'</p><p>'.nl2br(esc_html($row->message)).'</p>';
        echo '<p>'.esc_html('产品 #'.$row->product_id.' '.$row->topic.' · '.$row->channel.' · 通知 '.$mail.' ('.$row->notification_attempts.'/5)').' <a href="'.esc_url($row->source_url).'">'.esc_html($row->source_url).'</a></p>';
        echo '<details '.($id ? 'open' : '').'><summary>'.esc_html(XDJ_STATES[$row->status].' · '.(xdj_lead_owners()[$row->owner_id] ?? '未分配').' · '.($row->follow_at ?: '默认提醒')).'　查看与跟进</summary>';
        foreach ($history[$row->id] ?? [] as $event) {
            echo '<p>'.nl2br(esc_html($event->created_at.' · #'.$event->actor.' · '.$event->note)).'</p>';
        }
        echo '<form method="post" action="'.esc_url(admin_url('admin-post.php')).'"><input type="hidden" name="action" value="xdj_follow"><input type="hidden" name="lead_id" value="'.(int)$row->id.'">';
        wp_nonce_field('xdj_follow_'.$row->id);
        xdj_pick('status', XDJ_STATES, $row->status, '状态');
        xdj_pick('owner_id', [0=>'未分配'] + xdj_lead_owners(), $row->owner_id, '负责人');
        echo '<label>下次跟进 UTC <input type="datetime-local" name="follow_at" value="'.esc_attr(str_replace(' ', 'T', substr($row->follow_at ?: '', 0, 16))).'"></label><p><label>内部备注<br><textarea rows="3" class="large-text" name="note" maxlength="2000"></textarea></label></p>';
        submit_button('保存跟进');
        echo '</form></details></section>';
    }
    if ($page > 1) echo '<a href="'.esc_url(add_query_arg('paged', $page-1)).'">上一页</a> ';
    if (count($rows) > 25) echo '<a href="'.esc_url(add_query_arg('paged', $page+1)).'">下一页</a>';
    echo '</div>';
}
