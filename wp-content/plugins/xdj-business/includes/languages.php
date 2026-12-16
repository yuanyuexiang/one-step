<?php
if(!defined('ABSPATH'))exit;
function xdj_lang(){if(isset($GLOBALS['xdj_render_language']))return $GLOBALS['xdj_render_language'];return function_exists('pll_current_language')?(pll_current_language('slug')?:'zh-hans'):'zh-hans';}
function xdj_words(){
 $all=[
 'zh-hans'=>['首页','产品与服务','服务地区','关于我们','联系与咨询','为海外中餐馆，走好每一步。','菜单、点餐与门店设备服务','从门店的实际需求开始，了解产品、交付和支持。','探索产品','咨询需求','旧站产品目录','以下内容来自旧站，规格与服务条件待审核确认。'],
 'zh-hant'=>['首頁','產品與服務','服務地區','關於我們','聯繫與諮詢','為海外中餐館，走好每一步。','菜單、點餐與門店設備服務','從門店的實際需求開始，了解產品、交付和支援。','探索產品','諮詢需求','舊站產品目錄','以下內容來自舊站，規格與服務條件待審核確認。'],
 'en'=>['Home','Products & services','Service regions','About us','Contact','One step forward for your restaurant.','Menus, ordering and restaurant equipment','Start with your restaurant’s needs. Explore products, delivery and support.','Explore products','Discuss your needs','Legacy product catalogue','Migrated from the previous website. Specifications and service terms await review.'],
 'fr'=>['Accueil','Produits et services','Régions desservies','À propos','Contact','Un pas de plus pour votre restaurant.','Menus, commande et équipement de restaurant','Partez des besoins de votre restaurant pour découvrir les produits et les services.','Voir les produits','Parlons de votre projet','Catalogue du site précédent','Contenu transféré de l’ancien site. Caractéristiques et conditions à vérifier.'],
 'de'=>['Startseite','Produkte und Leistungen','Servicegebiete','Über uns','Kontakt','Ein Schritt weiter für Ihr Restaurant.','Speisekarten, Bestellsysteme und Ausstattung','Entdecken Sie Produkte und Unterstützung für den Alltag Ihres Restaurants.','Produkte ansehen','Anfrage stellen','Produktkatalog','Die deutsche Übersetzung der alten Produktinhalte wird geprüft. Englische Originale sind verfügbar.'],
 'it'=>['Home','Prodotti e servizi','Aree servite','Chi siamo','Contatti','Un passo avanti per il tuo ristorante.','Menu, ordinazioni e attrezzature','Partiamo dalle esigenze del tuo ristorante per individuare prodotti e servizi.','Scopri i prodotti','Parliamo del tuo progetto','Catalogo del sito precedente','Contenuti trasferiti dal vecchio sito. Specifiche e condizioni da verificare.'],
 'es'=>['Inicio','Productos y servicios','Zonas de servicio','Quiénes somos','Contacto','Un paso adelante para tu restaurante.','Menús, pedidos y equipamiento','Partimos de las necesidades de tu restaurante para encontrar productos y servicios.','Ver productos','Cuéntanos tu proyecto','Catálogo del sitio anterior','Contenido migrado del sitio anterior. Especificaciones y condiciones pendientes de revisión.']];
 return $all[xdj_lang()]??$all['en'];
}
function xdj_page_url($slug,$language=null){$language=$language?:xdj_lang();$p=get_page_by_path($slug);if($p&&function_exists('pll_get_post')){$id=pll_get_post($p->ID,$language);if($id)return get_permalink($id);}return home_url('/'.$slug.'/');}
add_filter('pll_get_post_types',function($types){foreach(['product','solution','case_study','market'] as $t)$types[$t]=$t;return $types;});
function xdj_video_markup($ids){$out='<div class="video-library">';foreach($ids as $id){$url=wp_get_attachment_url($id);if(!$url)continue;$poster=content_url('/uploads/legacy/'.pathinfo(basename($url),PATHINFO_FILENAME).'-poster.jpg');$poster=xdj_image_attributes($poster,'100vw',1280)['src']??$poster;$out.='<figure><video poster="'.esc_url($poster).'" controls playsinline width="1280" height="720" preload="none" src="'.esc_url($url).'" style="max-width:100%;width:100%"><a href="'.esc_url($url).'">MP4</a></video><figcaption>'.esc_html(get_the_title($id)).'</figcaption></figure>';}return $out.'</div>';}
add_shortcode('xdj_video_library',function(){return xdj_video_markup(get_option('xdj_video_library',[]));});
add_filter('the_content',function($content){if(is_singular('product')&&in_the_loop()&&is_main_query()){$ids=get_post_meta(get_the_ID(),'_legacy_videos',true);if($ids)$content.=xdj_video_markup($ids);}return $content;});
function xdj_video_page_url(){ $pages=get_posts(['post_type'=>'page','meta_key'=>'_xdj_page_key','meta_value'=>'videos','lang'=>xdj_lang(),'numberposts'=>1]);return $pages?get_permalink($pages[0]->ID):''; }
add_shortcode('xdj_intro_video',function(){ $p=get_posts(['post_type'=>'attachment','meta_key'=>'_legacy_video','meta_value'=>'b943eeb0-1693-47e1-83fd-fb175a6be7cb.mp4','lang'=>'','numberposts'=>1]);return $p?xdj_video_markup([$p[0]->ID]):''; });
// Polylang's locale matcher does not map Chinese script/Hong Kong hints to zh_TW.
add_filter('pll_preferred_language', function ($slug, $from_cookie) {
    if ($from_cookie || !PLL()->options['browser']) return $slug;
    $preferences = [];
    foreach (explode(',', substr($_SERVER['HTTP_ACCEPT_LANGUAGE'] ?? '', 0, 2048)) as $order => $entry) {
        $parts = explode(';', trim($entry));
        $tag = strtolower(trim($parts[0]));
        if (!preg_match('/^[a-z]{2,8}(?:-[a-z0-9]{1,8})*$/', $tag)) continue;
        $quality = 1.0;
        foreach (array_slice($parts, 1) as $parameter) {
            if (preg_match('/^q\s*=\s*(0(?:\.\d{0,3})?|1(?:\.0{0,3})?)$/i', trim($parameter), $match)) {
                $quality = (float)$match[1];
            }
        }
        if ($quality > 0) $preferences[] = compact('tag', 'quality', 'order');
    }
    usort($preferences, fn($a, $b) => ($b['quality'] <=> $a['quality']) ?: ($a['order'] <=> $b['order']));
    foreach ($preferences as $preference) {
        $tag = $preference['tag'];
        $primary = explode('-', $tag)[0];
        if (in_array($primary, ['en','fr','de','it','es'], true)) return $slug;
        if ($primary !== 'zh') continue;
        if (preg_match('/(?:^|-)hant(?:-|$)/', $tag)) return 'zh-hant';
        if (preg_match('/(?:^|-)hans(?:-|$)/', $tag)) return 'zh-hans';
        return preg_match('/(?:^|-)(tw|hk|mo)(?:-|$)/', $tag) ? 'zh-hant' : 'zh-hans';
    }
    return $slug;
}, 10, 2);
