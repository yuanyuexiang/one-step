<?php
if (!defined('ABSPATH')) exit;

const XDJ_LANGUAGES = ['zh-hans','zh-hant','en','fr','de','it','es'];
const XDJ_MARKETS = ['GB'=>[2,8,10],'FR'=>[1,3,10],'DE'=>[9,10,16],'IT'=>[3,5,14],'ES'=>[1,9,8],'US'=>[2,8,18]];

function xdj_copy($key, $group = 'guide', $lang = null) {
    static $cache = [];
    if (!in_array($group, ['products','guide','form'], true)) return '';
    $cache[$group] ??= json_decode(file_get_contents(dirname(__DIR__).'/data/'.$group.'.json'), true, 512, JSON_THROW_ON_ERROR);
    $index = array_search($lang ?: xdj_lang(), XDJ_LANGUAGES, true);
    return $cache[$group][$key][$index === false ? 2 : $index] ?? '';
}

// Load the curated collection once per language, shared by hero, cards and comparisons.
function xdj_products($lang = null) {
    static $groups = [];
    $lang = $lang ?: xdj_lang();
    if (!isset($groups[$lang])) {
        $groups[$lang] = [];
        $posts = get_posts(['post_type'=>'product','lang'=>$lang,'numberposts'=>-1,'suppress_filters'=>false,
            'meta_key'=>'_xdj_position','orderby'=>'meta_value_num','order'=>'ASC',
            'meta_query'=>[['key'=>'_xdj_alias_of','compare'=>'NOT EXISTS']]]);
        foreach ($posts as $post) {
            $number = (int)get_post_meta($post->ID, '_xdj_position', true);
            $groups[$lang][$number] = $post;
        }
    }
    return $groups[$lang];
}

function xdj_brief($post, $lang = null) {
    $number = (int)get_post_meta($post->ID, '_xdj_position', true);
    $use = xdj_copy('use'.$number, 'products', $lang);
    if (!$use) return xdj_public_copy(get_post_meta($post->ID, '_xdj_description', true));
    return $post->post_title.' — '.$use.' '.xdj_copy('spec'.$number, 'products', $lang).'.';
}

add_filter('pre_get_document_title', function ($title) {
    if (is_front_page()) return xdj_words()[6].' · One Step Group';
    return $title;
});
add_filter('the_content', function ($content) {
    if (is_page() && in_the_loop() && get_post_meta(get_the_ID(), '_xdj_page_key', true) === 'privacy') {
        $content .= '<p>'.esc_html(xdj_copy('stats')).'</p>';
    }
    return $content;
});

function xdj_market_links() {
    $pages = get_option('xdj_market_pages', []);
    $out = '<p>'.esc_html(xdj_t('region_note')).'</p><div class="region-grid">';
    foreach (XDJ_MARKETS as $code=>$positions) {
        $id = $pages[$code][xdj_lang()] ?? 0;
        $url = $id && get_post_status($id) === 'publish' ? get_permalink($id) : add_query_arg('country', $code, xdj_page_url('contact'));
        $out .= '<article><span>'.esc_html($code).'</span><h2>'.esc_html(xdj_copy($code,'form')).'</h2>';
        $out .= '<a class="text-link" data-market="'.esc_attr($code).'" href="'.esc_url($url).'">'.esc_html(xdj_copy('market')).' ↗</a></article>';
    }
    return $out.'</div>';
}
add_shortcode('xdj_regions', 'xdj_market_links');
add_shortcode('xdj_market_guide', function () {
    $code = get_post_meta(get_the_ID(), '_xdj_market', true);
    if (!isset(XDJ_MARKETS[$code])) return '';
    $products = xdj_products();
    ob_start(); ?>
    <div class="market-intro">
        <p><?php echo esc_html(xdj_copy($code)); ?></p>
        <a class="button" href="#market-enquiry"><?php echo esc_html(xdj_copy('quote')); ?> ↗</a>
    </div>
    <div class="market-picks">
        <?php foreach (XDJ_MARKETS[$code] as $number):
            $post = $products[$number] ?? null;
            if (!$post) continue;
            $gallery = get_post_meta($post->ID, '_xdj_gallery', true); ?>
            <a href="<?php echo esc_url(get_permalink($post)); ?>">
                <?php if (!empty($gallery[0]['file'])) echo xdj_image_html($gallery[0]['file'], '', 768, [], '(max-width: 700px) 90vw, 30vw'); ?>
                <h2><?php echo esc_html($post->post_title); ?> ↗</h2>
                <p><?php echo esc_html(xdj_copy('use'.$number, 'products')); ?></p>
            </a>
        <?php endforeach; ?>
    </div>
    <section id="market-enquiry">
        <h2><?php echo esc_html(xdj_t('contact')); ?></h2>
        <p><?php echo esc_html(xdj_copy('region')); ?></p>
        <?php echo do_shortcode('[xdj_inquiry_form]'); ?>
    </section>
    <?php return ob_get_clean();
});

// Keep the original imported URLs usable even when a slug isn't recognised by WordPress.
add_action('template_redirect', function () {
    if (!is_404() || !in_array($_SERVER['REQUEST_METHOD'] ?? '', ['GET','HEAD'], true)) return;
    $path = untrailingslashit(wp_parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH));
    $id = get_option('xdj_product_redirects', [])[$path] ?? 0;
    if ($id && get_post_status($id) === 'publish') {
        wp_safe_redirect(get_permalink($id), 301);
        exit;
    }
}, 1);

function xdj_public_case($product_id, $case_id) {
    if (!$case_id || get_post_type($case_id) !== 'case_study' || get_post_status($case_id) !== 'publish'
        || get_post_field('post_password', $case_id) !== '' || !function_exists('pll_get_post_language')) return false;
    $language = pll_get_post_language($product_id);
    return $language && $language === pll_get_post_language($case_id);
}

add_action('add_meta_boxes_product', function ($product) {
    if (!current_user_can('manage_options')) return;
    add_meta_box('xdj_verified_info', '已核实的产品资料', function ($product) {
        wp_nonce_field('xdj_verified_'.$product->ID,'xdj_verified_nonce');
        echo '<p>仅填写已核实并允许公开的内容，每个语言版本单独维护。留空时仍显示选型要点。</p>';
        echo '<label>技术规格与适用条件<textarea class="large-text" rows="4" name="xdj_specs" maxlength="1500">'.esc_textarea(get_post_meta($product->ID,'_xdj_specs',true)).'</textarea></label>';
        $id = absint(get_post_meta($product->ID,'_xdj_case',true));
        $cases = [0=>'暂不关联'];
        foreach (get_posts(['post_type'=>'case_study','numberposts'=>-1,'lang'=>pll_get_post_language($product->ID),'suppress_filters'=>false]) as $item) {
            if (xdj_public_case($product->ID,$item->ID)) $cases[$item->ID] = $item->post_title;
        }
        xdj_pick('xdj_case',$cases,$id,'同语种已发布案例');
        echo '<label><input type="checkbox" name="xdj_confirm_case" value="1" '.checked($id && isset($cases[$id]),true,false).'>已核实案例、产品关联和客户展示授权</label>';
    }, 'product');
});
add_action('save_post_product', function ($id) {
    if (!isset($_POST['xdj_verified_nonce']) || !current_user_can('manage_options') || !current_user_can('edit_post',$id)
        || wp_is_post_autosave($id) || wp_is_post_revision($id)
        || !wp_verify_nonce(sanitize_text_field(wp_unslash($_POST['xdj_verified_nonce'])), 'xdj_verified_'.$id)) return;
    $specs = mb_substr(sanitize_textarea_field(wp_unslash($_POST['xdj_specs'] ?? '')),0,1500);
    update_post_meta($id,'_xdj_specs',wp_slash(xdj_public_copy($specs)));
    $case = absint($_POST['xdj_case'] ?? 0);
    if (!empty($_POST['xdj_confirm_case']) && xdj_public_case($id,$case)) {
        update_post_meta($id,'_xdj_case',$case);
    } else {
        delete_post_meta($id,'_xdj_case');
    }
});
