<?php
/**
 * /review/?o=REF&p=slug&t=signature — the only way to write a review.
 *
 * The link comes from the email sent after an order ships (inc/reviews.php).
 * Without a valid one this page says so and shows no form at all. noindex,
 * through NO_INDEX_PATHS, and never in the sitemap.
 */
declare(strict_types=1);

require_once ROOT_DIR . '/inc/security.php';

$ref  = is_string($_GET['o'] ?? null) ? trim($_GET['o']) : '';
$slug = is_string($_GET['p'] ?? null) ? trim($_GET['p']) : '';
$sig  = is_string($_GET['t'] ?? null) ? trim($_GET['t']) : '';
$said = is_string($_GET['state'] ?? null) ? $_GET['state'] : '';

$invite = review_invitation($ref, $slug, $sig);

$why = [
    'closed'  => 'Reviews are closed at the moment.',
    'bad'     => 'This review link is not complete. Please open it straight from our email, or ask us for a new one.',
    'void'    => 'This order was cancelled or refunded, so it cannot be reviewed.',
    'expired' => 'This review link has expired. If you would still like to write one, reply to our email and we will send a fresh link.',
    'done'    => 'Thank you — you have already reviewed this product for this order.',
];
$notes = [
    'incomplete' => 'Please add your name and a few words about how it went.',
    'stale'      => 'This page had been open a while. Please send your review once more.',
    'toomany'    => 'That is several attempts in a short time. Give it a few minutes.',
];

set_page([
    'title'     => 'Write a review — ' . SITE_NAME,
    'robots'    => 'noindex, nofollow',
    'canonical' => false,
    'crumbs'    => [['label' => 'Write a review']],
]);
header('Referrer-Policy: no-referrer');    // the link is a key; it goes nowhere else

require ROOT_DIR . '/inc/header.php';
?>

<section class="pg-head">
  <div class="wrap">
    <span class="eyebrow">Your review</span>
    <h1><?= $invite['ok'] ? e($invite['product']['name']) : 'Write a review' ?></h1>
    <?php if ($invite['ok']): ?>
      <p>From order <?= e((string) $invite['order']['reference']) ?>. Tell other buyers what you used it for
        and how it held up — two lines are plenty. We read every review before it appears.</p>
    <?php endif; ?>
  </div>
</section>

<section style="padding-top:32px">
  <div class="wrap" style="max-width:720px">
    <?php if (!$invite['ok']): ?>
      <p class="rv-note <?= $invite['why'] === 'done' ? 'ok' : 'bad' ?>"><?= e($why[$invite['why']] ?? $why['bad']) ?></p>
      <p><a class="btn btn-primary" href="/shop/">Back to the shop</a></p>
    <?php else: ?>
      <?php if (isset($notes[$said])): ?>
        <p class="rv-note bad"><?= e($notes[$said]) ?></p>
      <?php endif; ?>

      <form class="rv-form" method="post" action="/review-send" novalidate>
        <?= form_field('review') ?>
        <input type="hidden" name="o" value="<?= e($ref) ?>">
        <input type="hidden" name="p" value="<?= e($slug) ?>">
        <input type="hidden" name="t" value="<?= e($sig) ?>">

        <div class="rv-stars">
          <span class="rv-label">Your rating</span>
          <div class="rv-pick" data-rating>
            <?php for ($i = 5; $i >= 1; $i--): ?>
              <input type="radio" id="rv-<?= $i ?>" name="rating" value="<?= $i ?>" <?= $i === 5 ? 'checked' : '' ?>>
              <label for="rv-<?= $i ?>" title="<?= $i ?> out of 5">
                <svg width="26" height="26" viewBox="0 0 24 24" aria-hidden="true">
                  <path d="M12 2.6l2.9 6 6.6.9-4.8 4.6 1.2 6.5-5.9-3.1-5.9 3.1 1.2-6.5L2.5 9.5l6.6-.9z"/>
                </svg>
                <span class="sr"><?= $i ?> out of 5</span>
              </label>
            <?php endfor; ?>
          </div>
        </div>

        <div class="fld">
          <label for="rv-author">Your name, as it will appear *</label>
          <input id="rv-author" name="author" type="text" maxlength="60" autocomplete="name" required
                 value="<?= e(review_default_name($invite['order'])) ?>">
        </div>

        <div class="fld">
          <label for="rv-body">Your review *</label>
          <textarea id="rv-body" name="body" rows="5" maxlength="2000" required
                    placeholder="What did you use it for? How did it hold up?"></textarea>
        </div>

        <div class="hp" aria-hidden="true">
          <label for="rv-website">Leave this field empty</label>
          <input id="rv-website" name="website" type="text" tabindex="-1" autocomplete="off">
        </div>

        <button class="btn btn-primary" type="submit">Send review</button>
      </form>
    <?php endif; ?>
  </div>
</section>

<?php require ROOT_DIR . '/inc/footer.php'; ?>
