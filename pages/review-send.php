<?php
/**
 * Takes a review — from a customer's review link, and from nobody else.
 *
 * Until 04.12.2026 this took a review from anyone who could fill in the form
 * on a product page: name, any email address, a captcha. The owner closed it:
 * reviews now come only through the link emailed after an order ships, which
 * is signed over the order and the product (inc/reviews.php). Without a link
 * that checks out, nothing is stored — whatever else the post contains.
 *
 * Stored first, moderated after. The email address is the one on the order,
 * never one typed in, and every review taken here is a verified purchase.
 */
declare(strict_types=1);

require_once ROOT_DIR . '/inc/store.php';
require_once ROOT_DIR . '/inc/security.php';   // the form token and the counters
require_once ROOT_DIR . '/inc/mail.php';

$field = fn(string $name): string => is_string($_POST[$name] ?? null) ? trim($_POST[$name]) : '';

$ref  = $field('o');
$slug = $field('p');
$sig  = $field('t');

/** Back to the review page — or, with no link to go back to, the shop. */
function review_back(string $ref, string $slug, string $sig, string $state): never
{
    $to = ($ref !== '' && $slug !== '' && $sig !== '')
        ? '/review/?' . http_build_query(['o' => $ref, 'p' => $slug, 't' => $sig, 'state' => $state])
        : '/shop/';
    header('Location: ' . $to);
    exit;
}

if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
    header('Location: /shop/');
    exit;
}

// the counter first: a stream of forged links is exactly what it is for
if (rate_limited('review', 6, 3600)) {
    review_back($ref, $slug, $sig, 'toomany');
}
rate_hit('review');

$invite = review_invitation($ref, $slug, $sig);
if (!$invite['ok']) {
    review_back($ref, $slug, $sig, $invite['why']);     // the page explains each one
}
$order   = $invite['order'];
$product = $invite['product'];

if (!form_token_ok('review')) {
    review_back($ref, $slug, $sig, 'stale');
}

// the honeypot is hidden from people; anything in it came from a machine
if ($field('website') !== '') {
    header('Location: ' . product_url($product) . '?review=pending#reviews');
    exit;
}

$author = $field('author');
$body   = $field('body');
$rating = max(1, min(5, (int) $field('rating')));
if ($author === '' || $body === '') {
    review_back($ref, $slug, $sig, 'incomplete');
}

$author = clip($author, 60);
$body   = clip($body, 2000);
$email  = (string) ($order['customer']['email'] ?? '');

/* A real customer can still paste a casino link. Filed as spam, not deleted:
   the reviews screen has the status and the way back. */
$junk = looks_like_spam($author, $email, '', $body);

/* Checked again immediately before writing: two quick submissions of the same
   link both passed review_invitation() a moment ago. */
if (review_exists_for((string) $order['reference'], (string) $product['slug'])) {
    review_back($ref, $slug, $sig, 'done');
}

add_review([
    'product'  => $product['slug'],
    'order'    => (string) $order['reference'],
    'author'   => $author,
    'email'    => $email,
    'rating'   => $rating,
    'body'     => $body,
    'verified' => true,
    'status'   => $junk ? 'spam' : (setting('review_approval') ? 'pending' : 'approved'),
]);

if (!$junk && setting('review_approval')) {
    mail_notify('review', (string) setting('mail_to'),
        ['site' => SITE_NAME, 'name' => $author, 'product' => $product['name']],
        '<p style="margin:0 0 12px"><b>' . e($author) . '</b> left '
      . (int) $rating . ' star' . ($rating === 1 ? '' : 's') . ' on '
      . '<a href="' . e(SITE_URL . product_url($product)) . '">' . e($product['name']) . '</a>'
      . ' — from order ' . e((string) $order['reference']) . '.</p>'
      . '<p style="margin:0 0 16px;color:#5b6880">' . nl2br(e($body)) . '</p>'
      . '<p style="margin:0"><a href="' . e(SITE_URL . '/admin/reviews') . '">Approve or bin it</a></p>',
        $email);
}

header('Location: ' . product_url($product) . '?review='
    . (!$junk && !setting('review_approval') ? 'thanks' : 'pending') . '#reviews');
exit;
