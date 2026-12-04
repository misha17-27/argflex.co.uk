<?php
/**
 * Reviews are written by people who bought the thing, and by nobody else.
 *
 * The owner's decision of 04.12.2026: the open form on every product page went,
 * because an open form is an invitation to spam, and he would rather have ten
 * real reviews than a moderating job. What replaced it:
 *
 *   1. An order moves to Shipped in the admin.
 *   2. A few days later (Settings → Products, 7 by default) the customer gets
 *      ONE email, "How did it go?", with a link per product on the order.
 *   3. The link carries the order reference, the product, and a signature
 *      over both made with storage/app.key. Nothing else opens the form: no
 *      link, no review. A link cannot be edited into another order or another
 *      product, because the signature would no longer match.
 *   4. One review per product per order. A second visit says thank you.
 *
 * The signature is stateless — nothing is stored per link — so a link works
 * from any device, and changing app.key invalidates every link at once, which
 * is the right lever to have if one ever leaks.
 *
 * WHEN THE MAIL GOES. There is no cron on this host that anybody has set up,
 * so review_requests_sweep() runs at most once an hour, at the END of an
 * ordinary page request, after the page has been handed to the visitor (see
 * index.php). The admin dashboard runs it too. A shop with cron can call
 * `php inc/reviews.php` instead; it does the same thing.
 */
declare(strict_types=1);

/* --------------------------------------------------------------- settings */

/** The longest delay the settings accept. */
const REVIEW_REQUEST_MAX_DAYS = 30;

/** Days between Shipped and the email: 1 to 30. */
function review_request_days(): int
{
    $days = (int) setting('review_request_days');
    return $days >= 1 && $days <= REVIEW_REQUEST_MAX_DAYS ? $days : 7;
}

/**
 * The window in which the email may go: from the delay to this many days
 * AFTER it. Without a ceiling, the day this went live every order ever marked
 * shipped would have been asked at once, months after the hose went into an
 * engine. It is relative to the delay, so no setting can make the window
 * empty — a fixed 45 against a delay of 50 sent nothing to anybody.
 */
const REVIEW_REQUEST_WINDOW = 38;

/** The last moment this order may still be emailed, or null if it never shipped. */
function review_request_deadline(array $order): ?int
{
    $shipped = order_shipped_at($order);
    return $shipped === null ? null : $shipped + (review_request_days() + REVIEW_REQUEST_WINDOW) * 86400;
}

/** Is the "Review request" email switched on, on the Emails tab? */
function review_request_mail_on(): bool
{
    return !empty(email_conf('review_request')['enabled']);
}

/** A link stops opening the form this long after the email was sent. */
const REVIEW_LINK_DAYS = 120;

/* ------------------------------------------------------------- the link */

/** The signature over one order and one product. */
function review_link_sig(string $reference, string $slug): string
{
    return substr(hash_hmac('sha256', "review-link|{$reference}|{$slug}", app_secret()), 0, 32);
}

/** The address in the email. */
function review_link(string $reference, string $slug): string
{
    return SITE_URL . '/review/?' . http_build_query([
        'o' => $reference, 'p' => $slug, 't' => review_link_sig($reference, $slug),
    ]);
}

/** The products of an order that can still be reviewed: published, each once. */
function order_review_products(array $order): array
{
    $out = [];
    foreach ((array) ($order['order']['items'] ?? []) as $item) {
        $slug = (string) ($item['slug'] ?? '');
        if ($slug === '' || isset($out[$slug])) continue;
        if ($p = find_product($slug)) $out[$slug] = $p;
    }
    return $out;
}

/** Has this order already reviewed this product? */
function review_exists_for(string $reference, string $slug): bool
{
    foreach (all_reviews() as $r) {
        if ((string) ($r['order'] ?? '') === $reference && (string) $r['product'] === $slug) return true;
    }
    return false;
}

/**
 * What a review link opens, or why it opens nothing.
 *
 * Returns ['ok' => true, 'order' => …, 'product' => …] or
 *         ['ok' => false, 'why' => closed|bad|void|expired|done]
 *
 * The signature is checked before the order is even looked up, so a guessed
 * reference learns nothing about whether that order exists.
 */
function review_invitation(string $reference, string $slug, string $sig): array
{
    $no = fn(string $why) => ['ok' => false, 'why' => $why];

    if (!reviews_enabled()) return $no('closed');
    if ($reference === '' || $slug === '' || strlen($sig) !== 32
        || !hash_equals(review_link_sig($reference, $slug), $sig)) {
        return $no('bad');
    }

    require_once ROOT_DIR . '/inc/store.php';
    $order = find_order($reference);
    if (!$order) return $no('bad');

    $products = order_review_products($order);
    if (!isset($products[$slug])) return $no('bad');

    // called off or money back: whatever they think of it, they did not keep it
    if (in_array((string) ($order['status'] ?? 'new'), ['cancelled', 'refunded'], true)) return $no('void');

    $since = (string) ($order['review_request']['sent_at'] ?? '');
    if ($since === '') $since = (string) ($order['placed_at'] ?? '');
    if ($since !== '' && strtotime($since) !== false
        && strtotime($since) < time() - REVIEW_LINK_DAYS * 86400) {
        return $no('expired');
    }

    if (review_exists_for($reference, $slug)) return $no('done');

    return ['ok' => true, 'order' => $order, 'product' => $products[$slug]];
}

/** The name a review is signed with by default: "Jane D." from "Jane Doe". */
function review_default_name(array $order): string
{
    $parts = preg_split('/\s+/', trim((string) ($order['customer']['name'] ?? ''))) ?: [];
    $parts = array_values(array_filter($parts, fn($w) => $w !== ''));
    if (!$parts) return '';
    $first = $parts[0];
    $last  = count($parts) > 1 ? mb_substr((string) end($parts), 0, 1) . '.' : '';
    return clip(trim($first . ' ' . $last), 60);
}

/* --------------------------------------------------------- the email */

/**
 * When this order became Shipped, from its history; null if it never did.
 * The LAST move to Shipped counts: an order sent back and re-sent is asked
 * about the parcel that arrived.
 */
function order_shipped_at(array $order): ?int
{
    if (($order['status'] ?? '') !== 'shipped') return null;
    $at = null;
    foreach ((array) ($order['events'] ?? []) as $ev) {
        if (($ev['what'] ?? '') === 'Status changed'
            && preg_match('/→\s*Shipped\s*$/u', (string) ($ev['detail'] ?? ''))) {
            $t = strtotime((string) $ev['at']);
            if ($t !== false) $at = $t;
        }
    }
    return $at;
}

/**
 * Is this order's email due now? An order is asked once, and only:
 *   - one placed on this site (an order imported from WooCommerce is not:
 *     those customers never agreed to anything from this shop's mail);
 *   - Shipped, by an event in its history, between N and N + 38 days ago;
 *   - not already being sent: a claim is written before the mail goes, so a
 *     run killed between sending and recording cannot email them twice;
 *   - with a usable address and at least one product still on sale.
 */
function review_request_due(array $order, ?int $now = null): bool
{
    $now ??= time();
    if (!empty($order['imported'])) return false;
    if (!empty($order['review_request']['sent_at'])) return false;
    if (!empty($order['review_request']['claimed_at'])) return false;
    if ((int) ($order['review_request']['tries'] ?? 0) >= 3) return false;

    $shipped = order_shipped_at($order);
    if ($shipped === null) return false;
    if ($now - $shipped < review_request_days() * 86400 || $now > review_request_deadline($order)) return false;

    if (!usable_email((string) ($order['customer']['email'] ?? ''))) return false;
    return (bool) order_review_products($order);
}

/**
 * Send one order its email and write down that it went. Returns true when it
 * was sent. $by is the admin who pressed the button, or '' for the sweep.
 */
function send_review_request(array $order, string $by = ''): bool
{
    require_once ROOT_DIR . '/inc/store.php';
    require_once ROOT_DIR . '/inc/mail.php';

    $products = order_review_products($order);
    $to       = (string) ($order['customer']['email'] ?? '');
    // switched off on the Emails tab: not a failure, and nothing is written
    if (!$products || !usable_email($to) || !reviews_enabled() || !review_request_mail_on()) return false;

    /* The claim, written BEFORE the mail goes. If this process dies after the
       message has left and before it is recorded, the order is not asked a
       second time — one email is what the customer was promised. */
    $claim = find_order((string) $order['reference']) ?? $order;
    if (!empty($claim['review_request']['sent_at']) || !empty($claim['review_request']['claimed_at'])) return false;
    $claim['review_request'] = ['claimed_at' => date('c')]
                             + array_intersect_key((array) ($claim['review_request'] ?? []), ['tries' => 1]);
    if (!save_order($claim)) return false;

    $accent = (string) setting('email_accent') ?: '#1f6feb';
    $rows   = '';
    foreach ($products as $slug => $p) {
        $rows .= '<tr><td style="padding:10px 0;border-bottom:1px solid #e6e9ef">' . e($p['name']) . '</td>'
               . '<td style="padding:10px 0 10px 16px;border-bottom:1px solid #e6e9ef;text-align:right">'
               . '<a href="' . e(review_link((string) $order['reference'], (string) $slug)) . '" '
               . 'style="display:inline-block;background:' . e($accent) . ';color:#fff;padding:8px 16px;'
               . 'border-radius:8px;text-decoration:none;font-weight:700;white-space:nowrap">Write a review</a></td></tr>';
    }

    $name = trim((string) ($order['customer']['name'] ?? ''));
    $vars = ['reference' => $order['reference'], 'site' => SITE_NAME, 'name' => $name];

    $sent = mail_notify('review_request', $to, $vars,
        '<p style="margin:0 0 12px">Hello' . ($name !== '' ? ' ' . e($name) : '') . ',</p>'
      . '<p style="margin:0 0 14px">Your order <b>' . e((string) $order['reference']) . '</b> should be with '
      . 'you by now. If you have had a chance to use it, would you tell other buyers how it went? '
      . 'Two lines are plenty.</p>'
      . '<table role="presentation" style="width:100%;border-collapse:collapse;margin:0 0 18px">' . $rows . '</table>'
      . '<p style="margin:0;color:#5b6880;font-size:13px">The link is yours alone — only customers who '
      . 'ordered can review our products. We read every review before it appears. This is the only time '
      . 'we will ask about this order.</p>',
        (string) setting('mail_to'));

    $fresh = find_order((string) $order['reference']) ?? $order;   // never write back a stale copy
    if ($sent) {
        $fresh['review_request'] = ['sent_at' => date('c'), 'to' => $to];
        $fresh = order_event($fresh, 'Review request sent', 'To ' . $to . ', for ' . count($products)
            . ' product' . (count($products) === 1 ? '' : 's'), $by);
    } else {
        // the claim is lifted, so a later sweep (or the button) can try again
        $fresh['review_request'] = ['tries' => (int) ($fresh['review_request']['tries'] ?? 0) + 1,
                                    'failed_at' => date('c')];
        $fresh = order_event($fresh, 'Review request not sent', 'The email could not be sent — see storage/mail-errors.log', $by);
    }
    save_order($fresh);
    return $sent;
}

/**
 * Send whatever is due, at most once an hour and at most $max at a time.
 * Returns how many went. The lock means two requests finishing together do
 * not both send.
 */
function review_requests_sweep(int $max = 5, bool $force = false): int
{
    if (!reviews_enabled() || !review_request_mail_on()) return 0;
    $stamp = ROOT_DIR . '/storage/review-sweep.txt';
    if (!$force && is_file($stamp) && (int) @filemtime($stamp) > time() - 3600) return 0;

    $fh = @fopen($stamp, 'c');
    if (!$fh) return 0;
    if (!flock($fh, LOCK_EX | LOCK_NB)) { fclose($fh); return 0; }
    @touch($stamp);

    require_once ROOT_DIR . '/inc/store.php';
    /* $max counts ATTEMPTS, and the first failure ends the sweep: with the
       mail server down, every due order at a 15-second timeout each would
       otherwise be tried inside one visitor's request. */
    $sent = $tried = 0;
    try {
        foreach (all_orders() as $order) {
            if ($tried >= $max) break;
            if (!review_request_due($order)) continue;
            $tried++;
            if (!send_review_request($order)) break;
            $sent++;
        }
    } finally {
        flock($fh, LOCK_UN);
        fclose($fh);
    }
    return $sent;
}

/**
 * Run the sweep once this request's page has gone to the visitor, so the
 * person whose visit happens to trigger it never waits on an SMTP server.
 * Where the server cannot hand the page over early, the wait is at most one
 * sweep an hour, for one visitor.
 */
function review_sweep_after_response(): void
{
    static $armed = false;
    if ($armed || PHP_SAPI === 'cli' || !reviews_enabled()) return;
    $stamp = ROOT_DIR . '/storage/review-sweep.txt';
    if (is_file($stamp) && (int) @filemtime($stamp) > time() - 3600) return;   // cheap: no work this hour
    $armed = true;

    register_shutdown_function(function (): void {
        /* The session is written and unlocked only after shutdown functions,
           so an open one would hold this visitor's (or the admin's) next
           click until the mail had gone. Nothing below needs it. */
        if (session_status() === PHP_SESSION_ACTIVE) session_write_close();
        if (function_exists('fastcgi_finish_request'))      fastcgi_finish_request();
        elseif (function_exists('litespeed_finish_request')) litespeed_finish_request();
        ignore_user_abort(true);
        try {
            review_requests_sweep();
        } catch (Throwable $e) {
            @file_put_contents(ROOT_DIR . '/storage/mail-errors.log',
                date('c') . "  review_request  sweep  " . $e->getMessage() . "\n", FILE_APPEND | LOCK_EX);
        }
    });
}

/* `php inc/reviews.php` — for a host where somebody does set up cron. */
if (PHP_SAPI === 'cli' && realpath($_SERVER['SCRIPT_FILENAME'] ?? '') === __FILE__) {
    require_once __DIR__ . '/config.php';
    echo review_requests_sweep(20, true), " review request(s) sent\n";
}
