<?php
// Isolated test fixture only. Mail and HTTP transports are intercepted in this process.
if (getenv('ONESTEP_CI') !== '1' || wp_parse_url(home_url(), PHP_URL_HOST) !== 'localhost') {
    throw new RuntimeException('Requires isolated localhost CI');
}
function xdj_assert_growth($ok, $message) {
    if (!$ok) throw new RuntimeException($message);
}
global $wpdb;
$table = xdj_inquiry_table();
$owner = get_users(['role'=>'administrator','number'=>1])[0];
xdj_assert_growth(get_option('xdj_inquiry_schema') === '3', 'Inquiry schema');
xdj_assert_growth(class_exists('Two_Factor_Core'), 'Missing two-factor enrollment');
foreach (XDJ_LANGUAGES as $language) {
    xdj_assert_growth(count(xdj_products($language)) === 18, 'Product language count');
    foreach (xdj_products($language) as $index=>$post) {
        xdj_assert_growth(pll_get_post_language($post->ID) === $language, 'Cross-language product');
        xdj_assert_growth(xdj_copy('spec'.$index,'products',$language) && xdj_copy('use'.$index,'products',$language), 'Missing copy');
    }
    foreach (XDJ_MARKETS as $market=>$items) {
        $page = get_option('xdj_market_pages')[$market][$language];
        xdj_assert_growth(count(pll_get_post_translations($page)) === 7 && pll_get_post_language($page) === $language, 'Market links');
    }
}
$before = get_option('xdj_routes', []);
$recipient = get_option('xdj_notification_email','');
$sent = 0;
$called = 0;
add_filter('pre_wp_mail', function ($value,$mail) use (&$sent) {
    xdj_assert_growth(str_contains($mail['message'],'admin.php?page=xdj-inquiries') && !str_contains($mail['message'],'PRIVATE TEST'), 'Mail minimisation');
    $sent++;
    return $sent > 1;
}, 10, 2);
add_filter('pre_http_request', function ($value,$args,$url) use (&$called) {
    xdj_assert_growth($url === 'http://anythingllm:3001/api/v1/workspace/demo/chat', 'Unexpected HTTP target');
    $called++;
    xdj_assert_growth(!empty($args['headers']['Authorization']) && str_contains($args['body'],'CONTEXT'), 'Model adapter');
    if ($called > 1) return new WP_Error('offline','simulated');
    return ['body'=>wp_json_encode(['textResponse'=>'Test response']),'response'=>['code'=>200]];
}, 10, 3);
try {
    update_option('xdj_routes', [['country'=>'GB','locale'=>'en','service'=>'ordering','owner_id'=>$owner->ID]]);
    $payload = ['country'=>'GB','locale'=>'en','service'=>'ordering','name'=>'Test','message'=>'PRIVATE TEST',
        'phone'=>'test-only','email'=>'','consent'=>true];
    xdj_assert_growth(xdj_assign_owner($payload)===$owner->ID && !xdj_assign_owner(['locale'=>'de']+$payload),'Routing');
    $create = function () use ($payload,$wpdb,$table) {
        $request = new WP_REST_Request('POST','/xdj/v1/inquiry');
        $request->set_header('Content-Type','application/json');
        $request->set_header('Idempotency-Key',wp_generate_uuid4());
        $request->set_body(wp_json_encode($payload));
        $response = xdj_submit_inquiry($request);
        xdj_assert_growth(!is_wp_error($response) && $response->get_status() === 201,'New inquiry');
        return (int)$wpdb->get_var($wpdb->prepare("SELECT id FROM $table WHERE reference=%s",$response->get_data()['reference']));
    };
    update_option('xdj_notification_email','');
    $old = $create();
    foreach (['HOST'=>'test.invalid','USER'=>'fixture','PASSWORD'=>wp_generate_password(20,false),'FROM'=>'test@example.invalid'] as $key=>$value) {
        putenv('ONESTEP_SMTP_'.$key.'='.$value);
    }
    update_option('xdj_notification_email','ops@example.invalid');
    $new = $create();
    require_once ABSPATH.WPINC.'/PHPMailer/PHPMailer.php';
    $mailer = new PHPMailer\PHPMailer\PHPMailer();
    do_action('phpmailer_init', $mailer);
    xdj_assert_growth($mailer->Mailer === 'smtp' && $mailer->Host === 'test.invalid' && $mailer->SMTPAuth, 'SMTP setup');
    xdj_deliver_leads();
    xdj_assert_growth($sent === 1 && $wpdb->get_var("SELECT notification FROM $table WHERE id=$new")==='failed','Mail fail');
    $wpdb->update($table,['next_attempt'=>null],['id'=>$new]);
    xdj_deliver_leads();
    xdj_assert_growth($sent === 2 && $wpdb->get_var("SELECT notification FROM $table WHERE id=$new")==='sent','Retry');
    xdj_assert_growth($wpdb->get_var("SELECT notification FROM $table WHERE id=$old")==='disabled','Historical mail');
    wp_set_current_user(0);
    $fields = ['status'=>'following','owner_id'=>$owner->ID,'note'=>'Follow up', 'follow_at'=>'2025-01-01T12:00'];
    xdj_assert_growth(!xdj_save_lead($new,$fields),'Anonymous change');
    wp_set_current_user($owner->ID);
    $product_id = xdj_products('en')[1]->ID;
    $case_id = wp_insert_post(['post_type'=>'case_study','post_title'=>'Fictional QA','post_status'=>'draft']);
    pll_set_post_language($case_id,'en');
    xdj_assert_growth(!xdj_public_case($product_id,$case_id),'Draft must stay private');
    wp_update_post(['ID'=>$case_id,'post_status'=>'publish']);
    xdj_assert_growth(xdj_public_case($product_id,$case_id) && !xdj_public_case(xdj_products('de')[1]->ID,$case_id),'Case language gate');
    wp_update_post(['ID'=>$case_id,'post_password'=>wp_generate_password()]);
    xdj_assert_growth(!xdj_public_case($product_id,$case_id),'Protected case');
    xdj_assert_growth(xdj_save_lead($new,$fields),'Admin follow-up');
    xdj_assert_growth($wpdb->get_var("SELECT COUNT(*) FROM $table WHERE id=$new AND ".xdj_lead_filters()['late']) == 1, 'Reminder');
    xdj_assert_growth(xdj_save_lead($new,['status'=>'converted']+$fields),'Conversion');
    xdj_assert_growth($wpdb->get_var("SELECT COUNT(*) FROM {$table}_history WHERE inquiry_id=$new") == 2, 'History');
    ob_start();
    xdj_metrics_dashboard();
    $rendered = ob_get_clean();
    xdj_assert_growth(str_contains($rendered,'询盘与成交') && !str_contains($rendered,'PRIVATE TEST'),'Dashboard privacy');
    putenv('ONESTEP_ANYTHINGLLM_WORKSPACE=demo');
    putenv('ONESTEP_ANYTHINGLLM_API_KEY=fixture');
    $chat = function ($consent) {
        $request = new WP_REST_Request('POST','/xdj/v1/assistant/chat');
        $request->set_header('Content-Type','application/json');
        $request->set_body(wp_json_encode(['lang'=>'en','q'=>'menu','consent'=>$consent]));
        return rest_do_request($request);
    };
    xdj_assert_growth($chat(false)->get_status()===422 && $called===0,'Consent');
    xdj_assert_growth($chat(true)->get_data()['message']==='Test response' && $called===1,'AI response');
    xdj_assert_growth($chat(true)->get_status()===503 && $called===2,'Offline model');
    xdj_assert_growth(!str_contains(xdj_public_copy('<p>密碼：<strong>1977</strong></p>'),'1977'),'Legacy text');
    xdj_assert_growth(xdj_public_copy('<p>1977</p>') === '<p>1977</p>', 'Retain dates without credential labels');
} finally {
    if (!empty($case_id)) wp_delete_post($case_id, true);
    update_option('xdj_routes',$before);
    update_option('xdj_notification_email',$recipient);
    foreach ([$old ?? 0,$new ?? 0] as $id) {
        if (!$id) continue;
        $wpdb->delete($table.'_history', ['inquiry_id'=>$id]);
        $wpdb->delete($table,['id'=>$id]);
    }
}
WP_CLI::success('Routing, follow-up, alerts, metrics, two factor, SMTP and model adapter checks passed.');
