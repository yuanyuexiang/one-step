<?php
// Only called by migrate.php with WP-CLI after backup. Never reseed the legacy catalogue.
if (!defined('WP_CLI') || !WP_CLI) exit;
if (get_option('xdj_inquiry_schema') !== '3') xdj_install_inquiries();
if (get_option('xdj_growth_revision') === '1') {
    WP_CLI::success('Content and operations upgrade already applied.');
    return;
}
require_once ABSPATH.'wp-admin/includes/plugin.php';
$active = activate_plugin('two-factor/two-factor.php');
if (is_wp_error($active)) WP_CLI::error($active->get_error_message());
if (get_option('xdj_inquiry_schema') !== '3') WP_CLI::error('Missing inquiry schema.');
xdj_install_metrics();

$redirects = get_option('xdj_product_redirects', []);
$cleaned = 0;
$slugs = ['restaurant-menus','folding-menus','table-menus','wall-calendars','placemats','gift-vouchers',
    'business-cards','online-ordering','ordering-tablets','pos-computers','floor-displays','restaurant-cameras',
    'wall-displays','compact-stir-fry','stir-fry','vegetable-cutters','spring-onion-cutters','meat-slicers'];
foreach (get_posts(['post_type'=>['product','page'],'lang'=>'','post_status'=>'publish','numberposts'=>-1]) as $post) {
    $changes = [];
    foreach (['post_content','post_excerpt'] as $field) {
        $safe = xdj_public_copy($post->$field);
        if ($safe !== $post->$field) $changes[$field] = $safe;
    }
    if ($changes) $cleaned++;
    $pos = (int)get_post_meta($post->ID, '_xdj_position', true);
    $lang = pll_get_post_language($post->ID);
    if ($post->post_type === 'product' && isset($slugs[$pos-1]) && in_array($lang, XDJ_LANGUAGES, true)
        && !get_post_meta($post->ID, '_xdj_alias_of', true)) {
        if (preg_match('/^(legacy-[a-f0-9]+|produkt-\d+)$/', $post->post_name)) {
            $path = untrailingslashit(wp_parse_url(get_permalink($post), PHP_URL_PATH));
            $redirects[$path] = $post->ID;
            update_option('xdj_product_redirects', $redirects, false);
            $changes['post_name'] = $slugs[$pos-1].($lang === 'en' ? '' : '-'.$lang);
        }
        $old = get_post_meta($post->ID, '_xdj_description', true);
        if (!$old || preg_match('/^(查看原站|Explore the original|Découvrez les photos|Entdecken Sie die Originalbilder|Consulta le immagini|Consulta las imágenes)/u', $old)) {
            update_post_meta($post->ID, '_xdj_description', xdj_brief($post, $lang));
        }
    }
    if ($changes) {
        $result = wp_update_post(wp_slash(['ID'=>$post->ID] + $changes), true);
        if (is_wp_error($result)) WP_CLI::error($result->get_error_message());
    }
}
$groups = [];
foreach (XDJ_MARKETS as $code=>$positions) {
    foreach (XDJ_LANGUAGES as $lang) {
        $key = 'region-'.strtolower($code);
        $found = get_posts(['post_type'=>'page','lang'=>$lang,'post_status'=>'any','numberposts'=>1,
            'suppress_filters'=>false,'meta_key'=>'_xdj_page_key','meta_value'=>$key]);
        if ($found) {
            $id = $found[0]->ID;
        } else {
            $id = wp_insert_post(['post_type'=>'page','post_status'=>'publish',
                'post_title'=>xdj_copy($code,'form',$lang).' · '.xdj_copy('market','guide',$lang),
                'post_name'=>$key.'-'.$lang,'post_content'=>'[xdj_market_guide]'], true);
            if (is_wp_error($id)) WP_CLI::error($id->get_error_message());
            update_post_meta($id, '_xdj_page_key', $key);
            pll_set_post_language($id, $lang);
        }
        update_post_meta($id, '_xdj_market', $code);
        $groups[$code][$lang] = $id;
    }
    pll_save_post_translations($groups[$code]);
}
update_option('xdj_market_pages', $groups);
update_option('xdj_growth_revision', '1');
WP_CLI::success("Cleaned $cleaned published records. Six markets in seven languages, redirects and operations installed.");
