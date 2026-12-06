<?php
/**
 * Single blog article.
 * @var array $post
 */
declare(strict_types=1);

$all  = all_posts();
$idx  = array_search($post['slug'], array_column($all, 'slug'), true);
$prev = $idx !== false && $idx > 0 ? $all[$idx - 1] : null;
$next = $idx !== false && $idx < count($all) - 1 ? $all[$idx + 1] : null;
/* What to read next: the articles about the same hose, model or category, not
   the three newest on every page. See related_posts_plan(). */
$more = related_posts($post, 3);

/* The standfirst, repaired and then fitted — see post_lede() and snippet().
   This used to be clip($post['excerpt'], 160), which counts characters and
   stops: eleven of the twenty-three articles offered Google a line ending
   "…and what ", "…does no", "…submerged in it. P". */
$lede = post_lede($post);

set_page([
    'title'       => $post['title'] . ' — ' . SITE_NAME,
    'description' => snippet($lede, 160),
    'crumbs'      => [['label' => 'Blog', 'url' => '/blog/'], ['label' => $post['title']]],
    'preload'     => $post['image'] ? '/' . $post['image'] : null,
    'image'       => $post['image'] ? SITE_URL . '/' . $post['image'] : null,
    'og_type'     => 'article',
    'schema'      => [array_filter([
        '@context'      => 'https://schema.org',
        '@type'         => 'Article',
        'headline'      => $post['title'],
        'description'   => $lede,
        'datePublished' => $post['date'],
        'dateModified'  => later_day((string) $post['date'], (string) ($post['modified'] ?? '')),
        'image'         => $post['image'] ? SITE_URL . '/' . $post['image'] : null,
        'mainEntityOfPage' => SITE_URL . post_url($post),
        /* The guides are written by the company, so the author is the
           Organization block every page carries: the same @id, plus a url
           saying who that is. */
        'author'        => ['@type' => 'Organization', '@id' => SITE_URL . '/#organization',
                            'name' => SITE_NAME, 'url' => SITE_URL . '/about-us/'],
        'publisher'     => ['@type' => 'Organization', '@id' => SITE_URL . '/#organization',
                            'name' => SITE_NAME, 'url' => SITE_URL . '/',
                            'logo' => ['@type' => 'ImageObject', 'url' => SITE_URL . '/assets/img/site/logo.png']],
    ])],
]);

require ROOT_DIR . '/inc/header.php';
?>

<article class="article">
  <div class="wrap narrow">
    <?php $postModified = (string) ($post['modified'] ?? ''); ?>
    <span class="eyebrow"><?= e(format_date($post['date'])) ?><?php
      if ($postModified !== '' && strcmp($postModified, (string) $post['date']) > 0): ?> · Updated <?= e(format_date($postModified)) ?><?php endif; ?></span>
    <h1><?= e($post['title']) ?></h1>
    <p class="lede"><?= e($lede) ?></p>
  </div>

  <?php if ($post['image']): ?>
    <div class="wrap narrow">
      <div class="article-hero">
        <img src="/<?= e($post['image']) ?>" alt="<?= e($post['title']) ?>" width="820" height="461" fetchpriority="high">
      </div>
    </div>
  <?php endif; ?>

  <div class="wrap narrow">
    <?php /* Worked out once: the body needs it for the standards links, the
             blocks below need it for the cards. */ ?>
    <?php $shown = post_products($post); ?>

    <?php if ($shown): ?>
      <?php /* The reader who searched for this hose should not have to finish
               the article to find it. The card block stays at the bottom for
               whoever reads to the end; this is for whoever does not. */ ?>
      <p class="article-jump">
        On this page:
        <?php foreach ($shown as $i => $jp): ?>
          <a href="<?= e(product_url($jp)) ?>"><?= e($jp['name']) ?></a><?php
          echo $i < count($shown) - 1 ? ', ' : ''; ?>
        <?php endforeach; ?>
      </p>
    <?php endif; ?>

    <div class="rich article-body"><?= link_standards((string) $post['content'], $shown) ?></div>

    <?php /* THE PRODUCTS THIS ARTICLE IS ABOUT.
             Twenty articles carried three links between them, and nine of them
             are titled after a hose they never link to — so an article that
             ranks sent the reader back to Google to buy. Worked out from the
             article itself rather than listed beside it, because data/ belongs
             to the server once the catalogue has been edited there and a list
             written here would never arrive. See post_products(). */ ?>
    <?php if ($shown): ?>
      <aside class="article-buy">
        <h2><?= count($shown) === 1 ? 'The hose in this article' : 'The hoses in this article' ?></h2>
        <div class="prods cols-3">
          <?php foreach ($shown as $p) { include ROOT_DIR . '/partials/product-card.php'; } ?>
        </div>
        <?php /* The article about a whole range shows one bore as a card like
                 any other; the rest of the range is linked here, or twelve of
                 thirteen sizes have no link from any article. Empty for every
                 article that is not such a guide. See post_family_sizes(). */ ?>
        <?php $familySizes = post_family_sizes($post, $shown); ?>
        <?php if ($familySizes): ?>
          <p class="article-buy-more" id="every-size">
            Every size of this hose:
            <?php foreach ($familySizes as $sizeAt => $familySize): ?>
              <a href="<?= e($familySize['url']) ?>" title="<?= e($familySize['name']) ?>"><?= e($familySize['label']) ?></a><?php
              echo $sizeAt < count($familySizes) - 1 ? ', ' : ''; ?>
            <?php endforeach; ?>
          </p>
        <?php endif; ?>
        <?php /* And the range the hose belongs to: no article linked a
                 category page, and those pages rank on page five. */ ?>
        <?php $moreCat = post_more_category($shown[0], $post); ?>
        <?php if ($moreCat): ?>
          <p class="article-buy-more">
            <a href="<?= e(category_url($moreCat)) ?>"><?php $moreLabel = category_short_label($moreCat); ?>More <?= e(preg_match('~^[A-Z]{2}~', $moreLabel) ? $moreLabel : lcfirst($moreLabel)) ?> in the shop</a>
          </p>
        <?php endif; ?>
      </aside>
    <?php elseif ($cat = post_category($post)): ?>
      <?php /* No single hose is the subject, so the kind is. Three articles
               land here, and one of them — hose couplings — is a commercial
               search with four clamp ranges behind it that it never offered.
               See post_category(). */ ?>
      <?php $catItems = array_slice(products_in_category((string) $cat['slug']), 0, 3); ?>
      <aside class="article-buy">
        <h2><?= e($cat['name']) ?> in this catalogue</h2>
        <div class="prods cols-3">
          <?php foreach ($catItems as $p) { include ROOT_DIR . '/partials/product-card.php'; } ?>
        </div>
        <?php $catTotal = count(products_in_category((string) $cat['slug'])); ?>
        <?php if ($catTotal > count($catItems)): ?>
          <p class="article-buy-more">
            <a href="<?= e(category_url($cat)) ?>">All <?= (int) $catTotal ?> in <?= e(lower($cat['name'])) ?></a>
          </p>
        <?php endif; ?>
      </aside>
    <?php endif; ?>

    <div class="share">
      <span>Share</span>
      <a href="https://www.facebook.com/sharer/sharer.php?u=https://argflex.co.uk<?= e(post_url($post)) ?>" rel="noopener" target="_blank" aria-label="Share on Facebook">
        <svg width="16" height="16" viewBox="0 0 24 24" fill="currentColor"><path d="M13.5 22v-8h2.7l.4-3.1h-3.1V8.9c0-.9.25-1.5 1.55-1.5h1.65V4.6c-.3-.04-1.3-.13-2.45-.13-2.42 0-4.08 1.48-4.08 4.2v2.23H7.5V14h2.67v8z"/></svg>
      </a>
      <a href="https://www.linkedin.com/shareArticle?mini=true&url=https://argflex.co.uk<?= e(post_url($post)) ?>" rel="noopener" target="_blank" aria-label="Share on LinkedIn">
        <svg width="16" height="16" viewBox="0 0 24 24" fill="currentColor"><path d="M4.98 3.5a2.5 2.5 0 1 0 0 5 2.5 2.5 0 0 0 0-5zM3 9h4v12H3zM9 9h3.8v1.7h.05c.53-.95 1.83-1.95 3.76-1.95 4.02 0 4.76 2.5 4.76 5.76V21h-4v-5.5c0-1.31-.02-3-1.9-3-1.9 0-2.19 1.42-2.19 2.9V21H9z"/></svg>
      </a>
      <a href="https://wa.me/?text=https://argflex.co.uk<?= e(post_url($post)) ?>" rel="noopener" target="_blank" aria-label="Share on WhatsApp">
        <svg width="16" height="16" viewBox="0 0 24 24" fill="currentColor"><path d="M12 2a10 10 0 0 0-8.6 15.1L2 22l5.1-1.3A10 10 0 1 0 12 2zm5.3 14.1c-.2.6-1.2 1.2-1.7 1.2-.4 0-1 .1-3-.8-2.5-1.1-4.1-3.7-4.2-3.9-.1-.2-1-1.4-1-2.6s.6-1.8.9-2c.2-.3.5-.3.7-.3h.5c.2 0 .4 0 .6.5l.8 2c.1.2.1.4 0 .5l-.4.5c-.1.2-.3.3-.1.6.2.3.7 1.2 1.6 1.9 1.1.9 1.5 1 1.7 1.1.2.1.4.1.5-.1l.7-.8c.2-.2.4-.2.6-.1l1.9.9c.2.1.4.2.4.3.1.1.1.5-.1 1.1z"/></svg>
      </a>
    </div>

    <nav class="pager">
      <?php if ($prev): ?>
        <a class="p-prev" href="<?= e(post_url($prev)) ?>"><span>Newer article</span><b><?= e($prev['title']) ?></b></a>
      <?php else: ?><span></span><?php endif; ?>
      <?php if ($next): ?>
        <a class="p-next" href="<?= e(post_url($next)) ?>"><span>Older article</span><b><?= e($next['title']) ?></b></a>
      <?php endif; ?>
    </nav>
  </div>
</article>

<section id="more-articles" style="background:var(--bg-soft);border-top:1px solid var(--line)">
  <div class="wrap">
    <div class="sec-head">
      <div>
        <span class="eyebrow">Keep reading</span>
        <h2 style="margin-top:12px">More from the blog</h2>
      </div>
      <a class="link-more" href="/blog/">All articles
        <svg width="15" height="15" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.6"><path d="M5 12h14M13 6l6 6-6 6"/></svg>
      </a>
    </div>
    <div class="posts">
      <?php /* The card partial reads $post, which here is also the article
               being shown: put it back for whatever comes after. */ ?>
      <?php $reading = $post; ?>
      <?php foreach ($more as $post): include ROOT_DIR . '/partials/post-card.php'; endforeach; ?>
      <?php $post = $reading; ?>
    </div>
  </div>
</section>

<?php require ROOT_DIR . '/inc/footer.php'; ?>
