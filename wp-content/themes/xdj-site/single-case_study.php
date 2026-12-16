<?php get_header(); ?>
<main id="main" class="page-content section">
    <?php while (have_posts()): the_post(); ?>
        <div class="eyebrow">ONE STEP GROUP</div>
        <h1><?php the_title(); ?></h1>
        <article><?php the_content(); ?></article>
        <a class="button" href="<?php echo esc_url(xdj_page_url('contact')); ?>"><?php echo esc_html(xdj_t('contact')); ?> ↗</a>
    <?php endwhile; ?>
</main>
<?php get_footer(); ?>
