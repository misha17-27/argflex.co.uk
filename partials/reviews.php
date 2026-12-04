<?php
/**
 * The reviews panel on a product page: the summary, what people wrote, and
 * how one gets written (by email link only — see inc/reviews.php).
 *
 * @var array $p  the product being viewed
 */
$summary = rating_summary($p['slug']);
$rows    = product_reviews($p['slug']);
$said    = (string) ($_GET['review'] ?? '');

$notes = [
    'thanks'     => ['ok',  'Thank you — your review is on the page.'],
    'pending'    => ['ok',  'Thank you. We read every review before it appears, so give us a day.'],
];
?>

<div class="rv" id="reviews">

  <?php if (isset($notes[$said])): ?>
    <p class="rv-note <?= e($notes[$said][0]) ?>"><?= e($notes[$said][1]) ?></p>
  <?php endif; ?>

  <?php if ($summary): ?>
    <div class="rv-top">
      <div class="rv-score">
        <b><?= e(rtrim(rtrim(number_format($summary['average'], 1), '0'), '.')) ?></b>
        <?= stars($summary['average'], 18) ?>
        <span><?= (int) $summary['count'] ?> review<?= $summary['count'] === 1 ? '' : 's' ?></span>
      </div>
      <div class="rv-spread">
        <?php foreach ($summary['spread'] as $starCount => $howMany): ?>
          <div class="rv-bar">
            <span><?= (int) $starCount ?>★</span>
            <i><b style="width:<?= $summary['count'] ? round($howMany / $summary['count'] * 100) : 0 ?>%"></b></i>
            <em><?= (int) $howMany ?></em>
          </div>
        <?php endforeach; ?>
      </div>
    </div>

    <ul class="rv-list">
      <?php foreach ($rows as $r): ?>
        <li>
          <div class="rv-head">
            <?= stars((float) $r['rating']) ?>
            <b><?= e($r['author']) ?></b>
            <?php if (!empty($r['verified'])): ?>
              <span class="rv-verified" title="This customer ordered it">Verified purchase</span>
            <?php endif; ?>
            <time datetime="<?= e($r['created']) ?>"><?= e(date('j M Y', strtotime($r['created']))) ?></time>
          </div>
          <p><?= nl2br(e($r['body'])) ?></p>
        </li>
      <?php endforeach; ?>
    </ul>
  <?php else: ?>
    <p class="rv-none"><?= page_text('/product/', 'reviews_none',
        'No reviews yet. If you have used this, we would like to hear how it went.') ?></p>
  <?php endif; ?>

  <?php /* No form here, deliberately (04.12.2026). A review can only be
           written through the link emailed to the customer after their order
           ships — see inc/reviews.php — so nobody who did not buy it can post. */ ?>
  <p class="rv-how"><?= page_text('/product/', 'reviews_how',
      'Reviews here are written only by customers who ordered this product. A few days after your order is delivered we email you a personal link to review it.') ?></p>
</div>
