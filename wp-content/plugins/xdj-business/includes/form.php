<?php
if (!defined('ABSPATH')) exit;

function xdj_service($category) {
    return ['print'=>'print','ordering'=>'ordering','management'=>'equipment','kitchen'=>'equipment'][$category] ?? 'other';
}

function xdj_form_field($name, $type, $limit, $required = false) {
    $auto = ['name'=>'name','email'=>'email','phone'=>'tel'][$name];
    printf('<label>%s<input name="%s" type="%s" autocomplete="%s" maxlength="%d"%s></label>',
        esc_html(xdj_copy($name, 'form').($required ? ' *' : '')), esc_attr($name),
        esc_attr($type), esc_attr($auto), $limit, $required ? ' required' : '');
}

function xdj_form_select($name, $options, $value) {
    echo '<label>'.esc_html(xdj_copy($name, 'form')).' *<select name="'.esc_attr($name).'" required>';
    foreach ($options as $key) {
        echo '<option value="'.esc_attr($key).'"'.selected($key, $value, false).'>'.esc_html(xdj_copy($key ?: 'choose', 'form')).'</option>';
    }
    echo '</select></label>';
}

add_shortcode('xdj_inquiry_form', function ($attributes) {
    $draft = !empty($attributes['assistant']);
    wp_enqueue_script('xdj-inquiry', plugins_url('assets/inquiry.js', dirname(__DIR__).'/xdj-business.php'), [],
        filemtime(dirname(__DIR__).'/assets/inquiry.js'), true);
    $product = is_singular('product') ? get_the_ID() : absint($_GET['product'] ?? 0);
    if ($draft) $product = 0;
    if ($product && (get_post_type($product) !== 'product' || get_post_status($product) !== 'publish')) $product = 0;
    $position = (int)get_post_meta($product, '_xdj_position', true);
    $category = $product ? get_post_meta($product, '_xdj_category', true) : '';
    $services = ['print','ordering','equipment','other'];
    $requested = sanitize_key($_GET['service'] ?? '');
    $service = in_array($requested, $services, true) ? $requested : xdj_service($category);
    $market = get_post_meta(get_queried_object_id(), '_xdj_market', true);
    $country = $market ?: strtoupper(sanitize_key($_GET['country'] ?? ''));
    $url = is_singular() ? get_permalink(get_queried_object_id()) : home_url('/');
    $context = [
        'action'=>'xdj_submit', 'request_key'=>wp_generate_uuid4(), 'locale'=>xdj_lang(),
        'source_url'=>$url, 'product_id'=>$product,
        'topic'=>mb_substr(sanitize_text_field(wp_unslash($_GET['topic'] ?? '')), 0, 120),
        'channel'=>$draft ? 'assistant' : ($market ? 'market' : 'direct'),
    ];
    ob_start(); ?>
    <form data-locale="<?php echo esc_attr(xdj_lang()); ?>" class="inquiry-form" method="post"
        action="<?php echo esc_url(admin_url('admin-post.php')); ?>"
        data-endpoint="<?php echo esc_url(rest_url('xdj/v1/inquiry')); ?>"
        data-saved="<?php echo esc_attr(xdj_t('saved')); ?>" data-saved-note="<?php echo esc_attr(xdj_t('saved_note')); ?>">
        <?php foreach ($context as $name => $value): ?>
            <input type="hidden" name="<?php echo esc_attr($name); ?>" value="<?php echo esc_attr($value); ?>">
        <?php endforeach; ?>
        <?php if ($product): ?><p class="inquiry-context"><?php echo esc_html(get_the_title($product)); ?></p><?php endif; ?>
        <div class="form-grid">
            <?php xdj_form_field('name', 'text', 80, true);
            xdj_form_select('country', ['',...array_keys(XDJ_MARKETS),'CN','ZZ'], $country);
            xdj_form_field('email', 'email', 190);
            xdj_form_field('phone', 'tel', 80); ?>
        </div>
        <p class="field-help"><?php echo esc_html(xdj_copy('contact', 'form')); ?></p>
        <?php xdj_form_select('service', $services, $service); ?>
        <label><?php echo esc_html(xdj_copy('message', 'form')); ?> *
            <textarea name="message" rows="5" required maxlength="5000" placeholder="<?php echo esc_attr(xdj_copy($position ? 'spec'.$position : 'hint', $position ? 'products' : 'form')); ?>"></textarea>
        </label>
        <div class="honeypot" aria-hidden="true"><label>Website<input name="website" tabindex="-1" autocomplete="off"></label></div>
        <label class="consent"><input type="checkbox" name="consent" required><?php echo esc_html(xdj_copy('consent', 'form')); ?></label>
        <button class="button" type="submit"><?php echo esc_html(xdj_copy('submit', 'form')); ?></button>
        <div class="form-result" role="status" aria-live="polite"></div>
        <a class="privacy-link" href="<?php echo esc_url(xdj_content_url('privacy')); ?>"><?php echo esc_html(xdj_t('privacy')); ?></a>
    </form>
    <?php return ob_get_clean();
});

// Native submission and JavaScript use the same validation, throttling and replay key.
function xdj_native_inquiry() {
    if ($_SERVER['REQUEST_METHOD'] !== 'POST') wp_die('POST required', '', 405);
    $values = wp_unslash($_POST);
    $lang = sanitize_key($values['locale'] ?? '');
    $GLOBALS['xdj_render_language'] = in_array($lang, XDJ_LANGUAGES, true) ? $lang : 'en';
    $request = new WP_REST_Request('POST', '/xdj/v1/inquiry');
    $request->set_header('Content-Type', 'application/json');
    $request->set_header('Origin', get_http_origin() ?: '');
    $request->set_header('Idempotency-Key', sanitize_text_field($values['request_key'] ?? ''));
    $request->set_body(wp_json_encode($values, JSON_UNESCAPED_UNICODE));
    $result = xdj_submit_inquiry($request);
    nocache_headers();
    header('Referrer-Policy: no-referrer');
    if (is_wp_error($result)) {
        wp_die(esc_html(xdj_copy('error', 'form')), '', ['response'=>$result->get_error_data()['status'] ?? 400,'back_link'=>true]);
    }
    $receipt = xdj_t('saved').' · '.$result->get_data()['reference'].'. '.xdj_t('saved_note');
    wp_die(esc_html($receipt).'<p><a href="'.esc_url(xdj_page_url('services')).'">'.esc_html(xdj_t('all')).'</a></p>', esc_html(xdj_t('saved')), ['response'=>200]);
}
add_action('admin_post_nopriv_xdj_submit', 'xdj_native_inquiry');
add_action('admin_post_xdj_submit', 'xdj_native_inquiry');
