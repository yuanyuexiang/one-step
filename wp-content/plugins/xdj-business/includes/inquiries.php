<?php
if (!defined('ABSPATH')) exit;
function xdj_client_address() {
    $remote=$_SERVER['REMOTE_ADDR']??'unknown';
    // Bulk imports and audit hooks share a request; resolve the trusted proxy once.
    static $proxy = null;
    if ($proxy === null) $proxy = gethostbyname('traefik');
    if($proxy!=='traefik'&&hash_equals($proxy,$remote)){
        $real=$_SERVER['HTTP_X_REAL_IP']??'';
        if(filter_var($real,FILTER_VALIDATE_IP))return $real;
    }
    return $remote;
}
function xdj_inquiry_table() { global $wpdb; return $wpdb->prefix.'xdj_inquiries'; }
// New installations need a table before the first submission. Existing sites are
// upgraded only via the explicit post-backup WP-CLI migration.
add_action('init', function () {
    if (!get_option('xdj_inquiry_schema')) xdj_install_inquiries();
});
function xdj_install_inquiries() {
    global $wpdb;
    require_once ABSPATH.'wp-admin/includes/upgrade.php';
    dbDelta('CREATE TABLE '.xdj_inquiry_table()." (
        id bigint unsigned NOT NULL AUTO_INCREMENT,
        request_key varchar(64) NOT NULL,
        payload_hash varchar(64) NOT NULL,
        reference varchar(40) NOT NULL,
        name varchar(120) NOT NULL,
        email varchar(190) NOT NULL DEFAULT '',
        phone varchar(80) NOT NULL DEFAULT '',
        country varchar(2) NOT NULL,
        service varchar(40) NOT NULL,
        message text NOT NULL,
        locale varchar(20) NOT NULL,
        status varchar(20) NOT NULL DEFAULT 'new',
        notification varchar(20) NOT NULL DEFAULT 'pending',
        product_id bigint unsigned NOT NULL DEFAULT 0,
        source_url varchar(500) NOT NULL DEFAULT '',
        topic varchar(120) NOT NULL DEFAULT '',
        notification_attempts int NOT NULL DEFAULT 0,
        created_at datetime NOT NULL,
        owner_id bigint unsigned NOT NULL DEFAULT 0,
        follow_at datetime DEFAULT NULL,
        mail_ready tinyint unsigned NOT NULL DEFAULT 0,
        next_attempt datetime DEFAULT NULL,
        channel varchar(20) NOT NULL DEFAULT 'direct',
        PRIMARY KEY  (id),
        UNIQUE KEY request_key (request_key),
        UNIQUE KEY reference (reference),
        KEY follow_due (status,follow_at),
        KEY mails (mail_ready,notification,next_attempt),
        KEY received (created_at)
    ) ".$wpdb->get_charset_collate().';');
    dbDelta('CREATE TABLE '.xdj_inquiry_table()."_history (
        id bigint unsigned NOT NULL AUTO_INCREMENT,
        inquiry_id bigint unsigned NOT NULL,
        actor bigint unsigned NOT NULL,
        note text NOT NULL,
        created_at datetime NOT NULL,
        PRIMARY KEY  (id),
        KEY inquiry (inquiry_id,id)
    ) ".$wpdb->get_charset_collate().';');
    $required = ['owner_id','mail_ready','next_attempt','follow_at','channel'];
    $columns = $wpdb->get_col('SHOW COLUMNS FROM '.xdj_inquiry_table());
    if (!array_diff($required, $columns) && $wpdb->get_var('SHOW TABLES LIKE "'.xdj_inquiry_table().'_history"')) {
        update_option('xdj_inquiry_schema','3');
    }
}
add_action('rest_api_init', function () {
    register_rest_route('xdj/v1','/inquiry', [
        'methods'=>'POST','permission_callback'=>'__return_true','callback'=>'xdj_submit_inquiry',
    ]);
});
function xdj_submit_inquiry(WP_REST_Request $request) {
    if (strlen($request->get_body()) > 32768) return new WP_Error('too_large','提交内容过长。',['status'=>413]);
    $origin=$request->get_header('origin');
    if ($origin && wp_parse_url($origin,PHP_URL_HOST)!==wp_parse_url(home_url(),PHP_URL_HOST)) return new WP_Error('origin','请求来源不正确。',['status'=>403]);
    $v=$request->get_json_params();
    if (!is_array($v) || !empty($v['website'])) return new WP_Error('invalid','无法处理此提交。',['status'=>400]);
    foreach ($v as $value) {
        if (!is_scalar($value)) return new WP_Error('invalid', 'Invalid input', ['status'=>400]);
    }
    $key=sanitize_text_field($request->get_header('idempotency-key'));
    if (!preg_match('/^[a-zA-Z0-9-]{20,64}$/',$key)) return new WP_Error('key','提交标识无效，请刷新后重试。',['status'=>422]);
    $data=['name'=>sanitize_text_field($v['name']??''),'email'=>sanitize_email($v['email']??''),'phone'=>sanitize_text_field($v['phone']??''),'country'=>sanitize_text_field($v['country']??''),'service'=>sanitize_text_field($v['service']??''),'message'=>sanitize_textarea_field($v['message']??''),'locale'=>sanitize_key($v['locale']??'zh-hans')];
    if (!$data['name'] || mb_strlen($data['name'])>80 || !$data['message'] || mb_strlen($data['message'])>5000 || !in_array($data['country'],['GB','FR','DE','IT','ES','US','CN','ZZ'],true) || !in_array($data['service'],['print','ordering','equipment','other'],true)) return new WP_Error('fields','请填写姓名、所在国家、服务类型和需求。',['status'=>422]);
    if ((!$data['email'] && !$data['phone']) || (!empty($v['email']) && !is_email($v['email'])) || strlen($data['phone'])>80 || strlen($data['email'])>190) return new WP_Error('contact','请填写有效邮箱或联系电话。',['status'=>422]);
    if (!in_array($v['consent'] ?? null, [true, 'on', '1', 1], true)) return new WP_Error('consent','请确认允许业务人员联系你。',['status'=>422]);
    global $wpdb;
    if (!in_array($data['locale'],['zh-hans','zh-hant','en','fr','de','it','es'],true)) return new WP_Error('locale','Invalid language.',['status'=>422]);
    $product_id=absint($v['product_id']??0);
    if($product_id&&(get_post_type($product_id)!=='product'||get_post_status($product_id)!=='publish'))return new WP_Error('product','Invalid product.',['status'=>422]);
    $source=esc_url_raw($v['source_url']??'');
    if($source&&wp_parse_url($source,PHP_URL_HOST)!==wp_parse_url(home_url(),PHP_URL_HOST))return new WP_Error('source','Invalid source page.',['status'=>422]);
    $data['product_id']=$product_id;$data['source_url']=$source?mb_substr(home_url(wp_parse_url($source,PHP_URL_PATH)?:'/'),0,500):'';$data['topic']=mb_substr(sanitize_text_field($v['topic']??''),0,120);
    $hash=hash('sha256',wp_json_encode($data));
    $existing=$wpdb->get_row($wpdb->prepare('SELECT reference,payload_hash FROM '.xdj_inquiry_table().' WHERE request_key=%s',$key));
    if ($existing) return hash_equals($existing->payload_hash,$hash)?new WP_REST_Response(['reference'=>$existing->reference,'saved'=>true],200):new WP_Error('conflict','这次提交的信息已改变，请重新提交。',['status'=>409]);
    $ip_key='xdj_rate_'.hash_hmac('sha256',xdj_client_address(),wp_salt());
    $count=(int)get_transient($ip_key);
    if ($count>=20) return new WP_Error('rate','提交过于频繁，请稍后重试。',['status'=>429]);
    set_transient($ip_key,$count+1,HOUR_IN_SECONDS);
    $data+=['request_key'=>$key,'payload_hash'=>$hash,'reference'=>'OS-'.strtoupper(wp_generate_password(12,false,false)),'created_at'=>current_time('mysql',true)];
    $data['owner_id'] = xdj_assign_owner($data);
    $data['follow_at'] = gmdate('Y-m-d H:i:s', time() + DAY_IN_SECONDS);
    $data['mail_ready'] = (int)xdj_mail_ready();
    $data['notification'] = $data['mail_ready'] ? 'pending' : 'disabled';
    $data['channel'] = in_array($v['channel'] ?? '', ['search','social','referral','assistant','market','campaign'], true) ? $v['channel'] : 'direct';
    // Preserve intake during the short gap between code refresh and schema upgrade.
    if (get_option('xdj_inquiry_schema') !== '3') {
        unset($data['owner_id'], $data['follow_at'], $data['mail_ready'], $data['channel']);
        $data['notification'] = 'disabled';
    }
    $ok=$wpdb->insert(xdj_inquiry_table(),$data);
    if (!$ok) {
        $existing=$wpdb->get_row($wpdb->prepare('SELECT reference,payload_hash FROM '.xdj_inquiry_table().' WHERE request_key=%s',$key));
        if ($existing && hash_equals($existing->payload_hash,$hash)) return new WP_REST_Response(['reference'=>$existing->reference,'saved'=>true],200);
        return new WP_Error('save_failed','暂时无法保存，请保留信息并稍后重试。',['status'=>503]);
    }
    if(!empty($data['mail_ready']))wp_schedule_single_event(time()+5,'xdj_process_notifications');
    return new WP_REST_Response(['reference'=>$data['reference'],'saved'=>true,'notification'=>$data['notification']],201);
}
add_action('phpmailer_init',function($mail){
    if(!getenv('ONESTEP_SMTP_HOST'))return;
    $mail->isSMTP();$mail->Host=getenv('ONESTEP_SMTP_HOST');$mail->Port=(int)(getenv('ONESTEP_SMTP_PORT')?:587);$mail->SMTPAuth=true;$mail->Username=getenv('ONESTEP_SMTP_USER');
    $file=getenv('ONESTEP_SMTP_PASSWORD_FILE');$mail->Password=$file&&is_readable($file)?trim(file_get_contents($file)):(getenv('ONESTEP_SMTP_PASSWORD')?:'');$mail->SMTPSecure=getenv('ONESTEP_SMTP_ENCRYPTION')?:'tls';
    if(getenv('ONESTEP_SMTP_FROM'))$mail->setFrom(getenv('ONESTEP_SMTP_FROM'),'One Step Group',false);
});
