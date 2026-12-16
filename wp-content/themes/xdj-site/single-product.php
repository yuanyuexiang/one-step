<?php get_header();$w=xdj_words(); ?>
<main id="main" class="section product-detail"><?php while(have_posts()):the_post();$id=get_the_ID();$category=get_post_meta($id,'_xdj_category',true);$gallery=get_post_meta($id,'_xdj_gallery',true);
$position=(int)get_post_meta($id,'_xdj_position',true);
if (in_array($position, [10,11,14,15], true) && isset($gallery[1])) {
    $cover = $gallery[1]; unset($gallery[1]); array_unshift($gallery, $cover);
}
 ?>
<nav class="breadcrumbs" aria-label="<?php echo esc_attr(xdj_design_text('breadcrumb')); ?>"><a href="<?php echo esc_url(xdj_page_url('services')); ?>"><?php echo esc_html($w[1]); ?></a><span>/</span><a href="<?php echo esc_url(xdj_category_url($category)); ?>"><?php echo esc_html(xdj_t($category)); ?></a><span>/</span><span><?php the_title(); ?></span></nav>
<div class="product-overview" id="product-overview"><?php echo xdj_render_gallery($gallery?:[],get_the_title()); ?>
    <div class="product-summary">
        <div class="eyebrow"><?php echo esc_html(xdj_t($category)); ?></div>
        <h1><?php the_title(); ?></h1>
        <p><?php echo esc_html(xdj_copy('use'.$position, 'products') ?: get_post_meta($id,'_xdj_description',true)); ?></p>
        <?php if ($specs = get_post_meta($id, '_xdj_specs', true)): ?>
            <div class="product-spec"><strong><?php echo esc_html(xdj_copy('specs')); ?></strong>
                <p><?php echo nl2br(esc_html($specs)); ?></p></div>
        <?php endif; ?>
        <?php if (xdj_copy('spec'.$position, 'products')): ?>
        <div class="product-spec"><strong><?php echo esc_html(xdj_copy('needs')); ?></strong>
            <p><?php echo esc_html(xdj_copy('spec'.$position, 'products')); ?></p></div>
        <?php endif; ?>
        <div class="quote-actions"><a class="button" href="#product-enquiry"><?php echo esc_html(xdj_copy('quote')); ?> ↗</a>
            <a class="text-link" href="tel:+441416286277">+44 (0)141 628 6277</a>
        </div>
        <p><a href="mailto:476638865z@gmail.com">476638865z@gmail.com</a></p>
        <?php echo xdj_source_notice(); ?>
    </div>
</div>
<nav class="product-jump" aria-label="<?php echo esc_attr(get_the_title()); ?>"><a href="#product-overview"><?php echo esc_html(xdj_design_text('overview')); ?></a><a href="#product-information"><?php echo esc_html(xdj_design_text('details')); ?></a><a href="#product-enquiry"><?php echo esc_html(xdj_t('enquire')); ?> ↗</a></nav>
<?php $case_id = absint(get_post_meta($id, '_xdj_case', true));
if (xdj_public_case($id, $case_id)): ?>
    <section class="product-spec">
        <strong><?php echo esc_html(xdj_copy('case')); ?></strong>
        <h2><a href="<?php echo esc_url(get_permalink($case_id)); ?>"><?php echo esc_html(get_the_title($case_id)); ?> ↗</a></h2>
        <p><?php echo esc_html(get_the_excerpt($case_id)); ?></p>
    </section>
<?php endif; ?>
<section class="product-faq">
    <h2><?php echo esc_html(xdj_copy('faq')); ?></h2>
    <details><summary><?php echo esc_html(xdj_copy('what')); ?></summary>
        <p><?php echo esc_html(xdj_copy('spec'.$position,'products')); ?></p>
        <p><?php echo esc_html(in_array($category, ['print','ordering','management','kitchen'], true) ? xdj_design_text($category.'_prompt') : xdj_copy('hint','form')); ?></p>
    </details>
    <details><summary><?php echo esc_html(xdj_copy('where')); ?></summary>
        <p><?php echo esc_html(xdj_copy('region')); ?></p>
        <a class="text-link" href="<?php echo esc_url(xdj_page_url('markets')); ?>"><?php echo esc_html($w[2]); ?> ↗</a>
    </details>
</section>
<article class="technical-content" id="product-information"><h2><?php echo esc_html(xdj_design_text('details')); ?></h2><p class="source-note"><?php echo esc_html(xdj_t('image_note')); ?></p><?php the_content(); ?></article>
<nav class="product-pagination">
    <?php foreach ([-1=>'previous',1=>'next'] as $offset=>$label):
        $near = xdj_products()[$position + $offset] ?? null;
        if (!$near) continue; ?>
        <a href="<?php echo esc_url(get_permalink($near)); ?>"><?php echo esc_html(xdj_t($label).' · '.$near->post_title); ?></a>
    <?php endforeach; ?>
</nav>
<section id="product-enquiry"><h2><?php echo esc_html(xdj_t('enquire')); ?></h2><?php echo do_shortcode('[xdj_inquiry_form]'); ?></section>
<section><h2><?php echo esc_html(xdj_t('related')); ?></h2><?php $related=new WP_Query(['post_type'=>'product','lang'=>xdj_lang(),'posts_per_page'=>3,'post__not_in'=>[$id],'meta_query'=>[['key'=>'_xdj_category','value'=>$category],['key'=>'_xdj_alias_of','compare'=>'NOT EXISTS']]]);?><div class="catalogue"><?php while($related->have_posts()):$related->the_post();?><a class="service-card" href="<?php the_permalink(); ?>"><?php the_post_thumbnail('medium',['loading'=>'lazy','alt'=>get_the_title()]);?><h3><?php the_title(); ?></h3></a><?php endwhile;wp_reset_postdata();?></div></section>
<a class="text-link" href="<?php echo esc_url(xdj_content_url('cases')); ?>"><?php echo esc_html(xdj_t('cases')); ?> ↗</a>
<?php endwhile;?></main><?php get_footer(); ?>
