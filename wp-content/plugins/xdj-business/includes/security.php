<?php
/** Authentication controls and private, persistent incident audit records. */
if (!defined('ABSPATH')) exit;

function xdj_security_log($event, array $details = []) {
    // Never record passwords, cookies, tokens, enquiry bodies, or request payloads.
    $directory = WP_CONTENT_DIR.'/xdj-private';
    if (!is_dir($directory) && !wp_mkdir_p($directory)) return;
    @chmod($directory, 0700);
    $file = $directory.'/security.log';
    $handle = @fopen($file, 'a');
    if (!$handle) return;
    if (flock($handle, LOCK_EX)) {
        // Bounded retention; the directory is part of the persistent WordPress volume.
        if (fstat($handle)['size'] > 5 * 1024 * 1024) {
            for ($i = 3; $i >= 1; $i--) {
                $old = $file.'.'.$i;
                if (is_file($old)) @rename($old, $file.'.'.($i+1));
            }
            @rename($file, $file.'.1');
            flock($handle, LOCK_UN);
            fclose($handle);
            $handle = @fopen($file, 'a');
            if (!$handle) return;
            flock($handle, LOCK_EX);
        }
        fwrite($handle, wp_json_encode([
            'time_utc'=>gmdate('c'), 'event'=>$event, 'actor'=>get_current_user_id(),
            'ip'=>xdj_client_address(),
        ] + $details, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)."\n");
        @chmod($file, 0600);
        flock($handle, LOCK_UN);
    }
    fclose($handle);
}

function xdj_login_rate_key() {
    return 'xdj_login_'.hash_hmac('sha256', xdj_client_address(), wp_salt('auth'));
}
add_filter('authenticate', function ($result, $username, $password) {
    if (!$username && !$password) return $result;
    if ((int)get_transient(xdj_login_rate_key()) >= 8) {
        return new WP_Error('xdj_login_throttled', '登录尝试过多，请在 15 分钟后重试。');
    }
    return $result;
}, 100, 3);
add_action('wp_login_failed', function ($username, $error) {
    if ($error instanceof WP_Error && $error->get_error_code() === 'xdj_login_throttled') return;
    $key = xdj_login_rate_key();
    $count = (int)get_transient($key) + 1;
    set_transient($key, $count, 15 * MINUTE_IN_SECONDS);
    if ($count === 8) xdj_alert('lock');
    xdj_security_log('login_failed', ['login'=>mb_substr(sanitize_user($username),0,80),'attempt'=>$count]);
}, 10, 2);
add_action('wp_login', function ($username, $user) {
    delete_transient(xdj_login_rate_key());
    xdj_security_log('login_success', ['user_id'=>$user->ID,
        'user_agent'=>mb_substr(sanitize_text_field($_SERVER['HTTP_USER_AGENT']??''),0,300)]);
}, 10, 2);
add_filter('user_profile_update_errors', function ($errors, $update, $user) {
    $password = $user->user_pass ?? '';
    if ($password !== '' && (strlen($password) < 16 || preg_match('/^(.)\1+$/', $password))) {
        $errors->add('xdj_password', '请使用至少 16 位的独立密码，建议采用密码管理器生成的随机密码。');
    }
}, 10, 3);
// This site does not use Jetpack, remote publishing clients, or XML-RPC integrations.
add_filter('xmlrpc_enabled', '__return_false');
add_filter('xmlrpc_methods', '__return_empty_array');
add_filter('wp_headers', function ($headers) { unset($headers['X-Pingback']); return $headers; });
add_action('profile_update', function ($id, $old) {
    $current = get_userdata($id);
    if ($current && $current->user_pass !== $old->user_pass) xdj_alert('password');
    xdj_security_log('user_updated', ['user_id'=>$id,
        'password_changed'=>$current && $current->user_pass !== $old->user_pass]);
}, 10, 2);
add_action('set_user_role', function ($id, $role, $old) {
    xdj_alert('role');
    xdj_security_log('role_changed', ['user_id'=>$id,'role'=>$role,'previous_roles'=>$old]);
}, 10, 3);
add_action('wp_after_insert_post', function ($id, $post, $update, $before) {
    if (wp_is_post_revision($id) || $post->post_type === 'attachment') return;
    if ($post->post_status === 'auto-draft') return;
    if ($post->post_type === 'post' && $post->post_status === 'publish' && ($before->post_status ?? '') !== 'publish') xdj_alert('publish');
    xdj_security_log('content_saved', ['post_id'=>$id,'post_type'=>$post->post_type,
        'post_author'=>(int)$post->post_author,'status'=>$post->post_status,
        'previous_status'=>$before ? $before->post_status : null,
        'transport'=>defined('WP_CLI') && WP_CLI ? 'cli' : (defined('REST_REQUEST') && REST_REQUEST ? 'rest' : 'web')]);
}, 10, 4);
add_action('current_screen', function ($screen) {
    if ($screen->id === 'toplevel_page_xdj-inquiries' && current_user_can('manage_options')) {
        xdj_security_log('inquiries_viewed');
    }
});

// Remove credential examples in legacy text without changing asset hashes or product dimensions.
function xdj_public_copy($html) {
    if (!is_string($html) || !preg_match('/1977|00000/', $html)) return $html;
    $parts = wp_html_split($html);
    $preceding = '';
    foreach ($parts as $index => $text) {
        if ($index % 2) continue;
        $context = $preceding.$text;
        $preceding = mb_substr($context, -80);
        if (!preg_match('/密码|密碼|password|mot de passe|contraseña|passwort/iu', $context)) continue;
        $parts[$index] = preg_replace('/(?<!\d)(?:1977|00000)(?!\d)/u', '••••', $text);
    }
    return implode('', $parts);
}
add_filter('wp_insert_post_data', function ($data) {
    if (in_array($data['post_type'], ['product','page','case_study'], true)) {
        foreach (['post_content','post_excerpt'] as $field) {
            $data[$field] = wp_slash(xdj_public_copy(wp_unslash($data[$field])));
        }
    }
    return $data;
});
add_filter('the_content', 'xdj_public_copy', 8);
add_filter('get_the_excerpt', 'xdj_public_copy');

// Store only a time and a count for each alert type. The detailed audit stays private.
function xdj_alert($kind) {
    $alerts = get_option('xdj_admin_alerts', []);
    $alerts[$kind] = ['at'=>time(), 'count'=>1 + ($alerts[$kind]['count'] ?? 0)];
    update_option('xdj_admin_alerts', $alerts, false);
}
add_action('admin_notices', function () {
    if (!current_user_can('manage_options')) return;
    $needs_setup = !class_exists('Two_Factor_Core') || !Two_Factor_Core::is_user_using_two_factor(wp_get_current_user());
    $labels = ['lock'=>'登录失败达到限制','role'=>'账号角色变更','password'=>'账号密码变更','publish'=>'有新文章发布'];
    $alerts = get_option('xdj_admin_alerts', []);
    $seen = (int)get_user_meta(get_current_user_id(), 'xdj_alert_seen', true);
    $lines = [];
    foreach ($alerts as $key => $alert) {
        if ($alert['at'] > $seen && isset($labels[$key])) $lines[] = $labels[$key].' · '.gmdate('m-d H:i:s', $alert['at']).' UTC';
    }
    if (!$needs_setup && !$lines) return;
    ?>
    <div class="notice notice-warning xdj-alerts">
        <?php if ($needs_setup): ?>
            <div class="xdj-alert">
                <?php echo xdj_admin_icon('shield'); ?>
                <span>当前账号尚未启用双因素认证。请绑定验证器并保存恢复码。</span>
                <a href="<?php echo esc_url(admin_url('profile.php')); ?>">绑定验证器 ↗</a>
            </div>
        <?php endif; ?>
        <?php if ($lines): $at = max(array_column($alerts, 'at')); ?>
            <form class="xdj-alert" method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>">
                <?php echo xdj_admin_icon('warning'); ?>
                <span>请核查近期操作　<?php echo esc_html(implode(' / ', $lines)); ?></span>
                <?php wp_nonce_field('xdj_seen_'.$at); ?>
                <input type="hidden" name="action" value="xdj_seen">
                <button type="submit" name="at" value="<?php echo (int)$at; ?>">标为已读</button>
            </form>
        <?php endif; ?>
    </div>
    <?php
});
add_action('admin_post_xdj_seen', function () {
    if (!current_user_can('manage_options')) wp_die('Access denied', '', 403);
    $at = absint($_POST['at'] ?? 0);
    check_admin_referer('xdj_seen_'.$at);
    update_user_meta(get_current_user_id(), 'xdj_alert_seen', min(time(), $at));
    wp_safe_redirect(admin_url());
    exit;
});
