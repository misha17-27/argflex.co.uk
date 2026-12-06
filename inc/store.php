<?php
/**
 * Reading and writing the file-backed store.
 *
 * Catalogue data lives in data/*.php as plain PHP arrays. The admin panel
 * rewrites those files; every write goes to a temp file first and is then
 * renamed over the target, so a crash mid-write cannot leave a half-file
 * that would take the whole site down.
 */
declare(strict_types=1);
// Reviews and enquiries record who sent them, and behind Cloudflare that is
// not REMOTE_ADDR — client_ip() lives here.
require_once ROOT_DIR . '/inc/security.php';
// place_order() sends the confirmation, so this file needs the mailer
// whether or not the page that included it happens to have one. Leaving
// that to the caller is how a page ends up fatal on the one path that
// actually places an order — which has happened here more than once.
require_once __DIR__ . '/mail.php';


/** Render a value as PHP source, the same shape the generator produces. */
function php_export($value, int $indent = 0): string
{
    $pad = str_repeat('    ', $indent);
    if ($value === null)     return 'null';
    if (is_bool($value))     return $value ? 'true' : 'false';
    if (is_int($value) || is_float($value)) return (string) $value;
    if (is_array($value)) {
        if (!$value) return '[]';
        $isList = array_is_list($value);
        $parts  = [];
        foreach ($value as $key => $item) {
            $prefix = $isList ? '' : "'" . str_replace(["\\", "'"], ["\\\\", "\\'"], (string) $key) . "' => ";
            $parts[] = $pad . '    ' . $prefix . php_export($item, $indent + 1);
        }
        return "[\n" . implode(",\n", $parts) . ",\n" . $pad . ']';
    }
    return "'" . str_replace(["\\", "'"], ["\\\\", "\\'"], (string) $value) . "'";
}

/** Write a PHP array file atomically. Returns false if anything went wrong. */
function write_php_file(string $path, array $data, string $header): bool
{
    // The same guard the generator writes: if .htaccess is ever ignored, a
    // direct request for one of these still 404s instead of serving the source.
    $body = "<?php\n/**\n * " . str_replace("\n", "\n * ", $header) . "\n */\n"
          . "if (!defined('ROOT_DIR')) { http_response_code(404); exit; }\n\nreturn "
          . php_export($data) . ";\n";

    $dir = dirname($path);
    if (!is_dir($dir) && !@mkdir($dir, 0775, true)) return false;

    $tmp = $path . '.' . bin2hex(random_bytes(4)) . '.tmp';
    if (@file_put_contents($tmp, $body, LOCK_EX) === false) return false;

    // never replace a good file with one that will not parse
    if (@php_check_syntax_shim($tmp) === false) { @unlink($tmp); return false; }

    if (!@rename($tmp, $path)) { @unlink($tmp); return false; }
    if (function_exists('opcache_invalidate')) @opcache_invalidate($path, true);

    // Once the catalogue has been edited here, this server owns it and a
    // deploy must stop overwriting it. Until then the repository is the
    // better copy, so a deploy should bring changes through. One marker
    // file is the whole difference.
    if (str_starts_with($path, ROOT_DIR . '/data/')) {
        @touch(ROOT_DIR . '/storage/.catalogue-edited');
    }
    return true;
}

/** Cheap parse check: include the file and confirm it yields an array. */
function php_check_syntax_shim(string $file): bool
{
    try {
        $result = @include $file;
        return is_array($result);
    } catch (Throwable $e) {
        return false;
    }
}

/**
 * $edited says whether somebody changed the catalogue, or the shop only
 * counted stock down after an order (take_stock(), the one caller that passes
 * false). The file is written either way; the day in
 * storage/products-edited.txt moves only for an edit. The sitemap dates every
 * product, category and size listing from that day — see products_day() — and
 * it used to read the file's own time instead, so one order for one counted
 * hose re-dated sixty-eight pages that had not changed.
 *
 * A stock write that finds no day recorded yet records the day the file held
 * BEFORE it was written: that is the last moment its time still meant an
 * edit, and the server this is deployed to has been taking orders since
 * before the record existed.
 */
function save_products(array $products, bool $edited = true): bool
{
    $file   = ROOT_DIR . '/data/products.php';
    $before = is_file($file) ? gmdate('Y-m-d', (int) filemtime($file)) : '';

    /* Each product carries its own 'modified' day, so the sitemap can date
       the one page that changed instead of every catalogue page at once.
       A product is stamped when anything in its record differs from what was
       on disk, or it is new; an unchanged one keeps the day it already had,
       even if the caller built it without that key. Stock counted down after
       an order ($edited false) stamps nothing, as before. */
    if ($edited) {
        $old = [];
        if (is_file($file)) {
            foreach ((array) (require $file) as $o) {
                if (isset($o['slug'])) $old[(string) $o['slug']] = $o;
            }
        }
        $today = gmdate('Y-m-d');
        foreach ($products as $i => $p) {
            if (!is_array($p)) continue;
            $prev = $old[(string) ($p['slug'] ?? '')] ?? null;
            $a = $p;    unset($a['modified']);
            $b = $prev; if (is_array($b)) unset($b['modified']);
            if ($prev === null || $a != $b) {
                $products[$i]['modified'] = $today;
            } elseif (!empty($prev['modified'])) {
                $products[$i]['modified'] = $prev['modified'];
            }
        }
    }

    $ok = write_php_file($file, array_values($products),
        'Products with variants and prices (pence, excl. VAT).');
    if ($ok) {
        data('products', true);      // what we just wrote is now the truth
        if ($edited) {
            record_products_edited(gmdate('Y-m-d'));
        } elseif (products_edited_day() === '' && $before !== '') {
            record_products_edited($before);
        }
    }
    return $ok;
}

/** Write the day products_edited_day() (inc/commerce.php) reads back. */
function record_products_edited(string $day): void
{
    @file_put_contents(ROOT_DIR . '/' . PRODUCTS_EDITED_FILE, $day . "\n", LOCK_EX);
    clearstatcache(true, ROOT_DIR . '/' . PRODUCTS_EDITED_FILE);
}

function save_categories(array $categories): bool
{
    $ok = write_php_file(ROOT_DIR . '/data/categories.php', array_values($categories),
        'Product categories.');
    if ($ok) data('categories', true);
    return $ok;
}

function save_attributes(array $attributes): bool
{
    $ok = write_php_file(ROOT_DIR . '/data/attributes.php', array_values($attributes),
        "Global product attributes and their terms.\nProducts reference these by name; the terms give every variant its key.");
    if ($ok) data('attributes', true);
    return $ok;
}

function save_coupons(array $coupons): bool
{
    $ok = write_php_file(ROOT_DIR . '/data/coupons.php', array_values($coupons),
        "Discount codes, written by the admin panel.\n"
      . "Amounts are a percentage for 'percent' coupons and pence for 'fixed' ones.");
    if ($ok) data('coupons', true);
    return $ok;
}

/** Count one more use of a code. Silent if the code has since been deleted. */
function record_coupon_use(string $code): void
{
    $coupons = all_coupons();
    $want    = lower(trim($code));
    $hit     = false;
    foreach ($coupons as $i => $c) {
        if (lower((string) $c['code']) !== $want) continue;
        $coupons[$i]['used'] = (int) ($c['used'] ?? 0) + 1;
        $hit = true;
        break;
    }
    if ($hit) save_coupons($coupons);
}

function save_reviews(array $reviews): bool
{
    $ok = write_php_file(ROOT_DIR . '/data/reviews.php', array_values($reviews),
        "Product reviews, written by the site and moderated in the admin panel.\nRatings are whole stars, 1 to 5.");
    if ($ok) data('reviews', true);
    return $ok;
}

/**
 * Record a review. Returns its id.
 *
 * Whether it is published straight away is the shop's decision, not the
 * writer's, so the status is worked out here rather than passed in.
 */
function add_review(array $fields): string
{
    $reviews = all_reviews();
    $id      = date('ymd-His') . '-' . bin2hex(random_bytes(2));

    $reviews[] = array_merge([
        'id'       => $id,
        'product'  => '',
        'author'   => '',
        'email'    => '',
        'rating'   => 5,
        'body'     => '',
        'created'  => date('Y-m-d'),
        'status'   => setting('review_approval') ? 'pending' : 'approved',
        'verified' => false,
        'ip'       => client_ip(),
    ], $fields);

    save_reviews($reviews);
    return $id;
}

function find_review(string $id): ?array
{
    foreach (all_reviews() as $r) {
        if ($r['id'] === $id) return $r;
    }
    return null;
}

function save_posts(array $posts): bool
{
    $ok = write_php_file(ROOT_DIR . '/data/posts.php', array_values($posts), 'Blog posts.');
    if ($ok) data('posts', true);
    return $ok;
}

function save_pages(array $pages): bool
{
    $ok = write_php_file(ROOT_DIR . '/data/pages.php', $pages,
        "Editable page copy, written by the admin panel.
Any key left out falls back to the wording in pages/*.php.");
    if ($ok) data('pages', true);
    return $ok;
}

function save_seo(array $seo): bool
{
    $ok = write_php_file(ROOT_DIR . '/data/seo.php', $seo,
        "Titles, descriptions and canonicals.\n\n"
      . "The TITLES of pages that earn clicks are the old site's, byte for byte, and\n"
      . ".data/check_seo.py holds them to that. Pages with no clicks to lose were\n"
      . "retitled on 06.11.2026; the same check lists them in RETITLED.\n\n"
      . "The DESCRIPTIONS are ours. A description does not rank a page, it decides\n"
      . "whether the result gets clicked, so they say what the hose is for, which\n"
      . "standard it meets, the bore range and the price it starts at. Regenerate\n"
      . "them all with .data/write_seo_descriptions.php; edit one under Admin -> SEO.");
    if ($ok) data('seo', true);
    return $ok;
}

/**
 * Change what the shop charges for carriage.
 *
 * $rates is [id => ['cost' => pence, 'title' => string]]; ids not listed are
 * left exactly as they were.
 *
 * This edits data/shipping.php IN PLACE rather than rewriting it through
 * write_php_file(). That file is the one piece of data in the shop that is
 * mostly prose: where every figure came from in the 26.08.26 dump, which four
 * faults in the live configuration were corrected and why, and the two
 * oddities in the weights that the rules are written around. Regenerating it
 * from an array would replace all of that with a var_export, and the next
 * person to wonder why a 25 m coil is tagged 24 would have nothing to read.
 * So only the numbers move, and the file is otherwise byte-identical.
 *
 * The bands themselves are deliberately NOT writable from here. Getting a
 * boundary wrong silently reprices every order that lands on it, and the
 * rules, the packages and the rate ids they name have to agree with each
 * other — which is a thing to change in the file with the tests in front of
 * you, not in a form.
 */
function save_shipping_rates(array $rates): bool
{
    $file = ROOT_DIR . '/data/shipping.php';
    $src  = @file_get_contents($file);
    if ($src === false) return false;

    /* Only inside the rates block. The same integers appear again in every
       rule's disable list and every package's exclude list, and a loose
       replace would rewrite carriage by editing a list of ids.

       \r?\n rather than \n: *.php is not pinned in .gitattributes, so a clone
       made on Windows with core.autocrlf=true has this file in CRLF and a
       bare \n would never match at all. */
    if (!preg_match("/('rates'\s*=>\s*\[\r?\n)(.*?)(\r?\n\s*\],)/s", $src, $m)) return false;

    [$whole, $open, $block, $close] = $m;
    $applied = 0;

    foreach ($rates as $id => $row) {
        $id = (int) $id;
        if ($id <= 0) return false;

        $setCost  = array_key_exists('cost', $row);
        $setTitle = array_key_exists('title', $row) && trim((string) $row['title']) !== '';

        if (!$setCost && !$setTitle) continue;      // this row asks for nothing

        $cost  = max(0, (int) ($row['cost'] ?? 0));
        $title = $setTitle ? trim((string) $row['title']) : '';

        /* A control character in a title is refused rather than escaped. A
           newline is legal inside a single-quoted PHP string, so a title
           holding "\n]," would write a file that parses, still holds eight
           rates, and passes every check below — while giving the block regex
           above a new place to stop. From then on nothing past that line
           could ever be edited again, and every save would report success. */
        if ($setTitle && preg_match('/[\x00-\x1F\x7F]/', $title)) return false;

        $hits  = 0;
        $block = preg_replace_callback(
            "/(\[\s*'id'\s*=>\s*{$id}\s*,\s*'title'\s*=>\s*')((?:\\\\.|[^'\\\\])*)('\s*,\s*'cost'\s*=>\s*)(\d+)/",
            function (array $hit) use ($cost, $title, $setCost, $setTitle) {
                return $hit[1]
                     . ($setTitle ? str_replace(['\\', "'"], ['\\\\', "\\'"], $title) : $hit[2])
                     . $hit[3]
                     . ($setCost ? $cost : $hit[4]);
            },
            $block, 1, $hits);

        /* $hits, not "did the text change". preg_replace_callback returns the
           subject untouched when nothing matched, so without this a batch in
           which one id matched and the rest did not was written and reported
           as a success — and the count check below cannot see it, because an
           unmatched rate is still physically in the file. Refuse the whole
           batch: a carriage price the shop believes it changed and did not is
           worse than a save that says it failed. */
        if ($block === null || $hits !== 1) return false;
        $applied++;
    }

    if ($applied === 0) return true;               // nothing was asked for

    $body = str_replace($whole, $open . $block . $close, $src);

    $tmp = $file . '.' . bin2hex(random_bytes(4)) . '.tmp';
    if (@file_put_contents($tmp, $body, LOCK_EX) === false) return false;

    /* Parses, and still holds the eight rates it held before. This catches a
       regex that ate a bracket; it cannot catch a rate that was simply not
       matched, which is what the $hits check above is for. */
    $parsed = @php_check_syntax_shim($tmp) ? (@include $tmp) : null;
    $ok = is_array($parsed)
       && count((array) ($parsed['rates'] ?? [])) === count((array) (shipping_config()['rates'] ?? []));

    if (!$ok || !@rename($tmp, $file)) { @unlink($tmp); return false; }
    if (function_exists('opcache_invalidate')) @opcache_invalidate($file, true);

    /* The same marker write_php_file() drops for every other data/ writer.
       Without it .cpanel/deploy.sh still believes nobody has edited the
       catalogue on this server, and its `rm -rf data && cp -a data` puts the
       repository's prices back — so a shop whose only admin edit was a
       carriage price would find it silently reverted by the next deploy. */
    @touch(ROOT_DIR . '/storage/.catalogue-edited');

    shipping_config(true);                        // what we just wrote is now the truth
    return true;
}

function save_settings(array $values): bool
{
    return write_php_file(ROOT_DIR . '/storage/settings.php', $values, 'Site settings, written by the admin panel.');
}

/* ----------------------------------------------------------------- orders */

function orders_dir(): string
{
    return ROOT_DIR . '/storage/orders';
}

/** All orders, newest first. */
function all_orders(): array
{
    $dir = orders_dir();
    if (!is_dir($dir)) return [];
    $out = [];
    foreach (glob($dir . '/*.json') ?: [] as $file) {
        $data = json_decode((string) file_get_contents($file), true);
        if (is_array($data) && !empty($data['reference'])) {
            $data['status'] = $data['status'] ?? 'new';
            $out[] = $data;
        }
    }
    usort($out, fn($a, $b) => strcmp($b['placed_at'] ?? '', $a['placed_at'] ?? ''));
    return $out;
}

function find_order(string $reference): ?array
{
    if (!preg_match('/^[A-Za-z0-9-]{4,32}$/', $reference)) return null;   // no traversal
    $file = orders_dir() . '/' . $reference . '.json';
    if (!is_file($file)) return null;
    $data = json_decode((string) file_get_contents($file), true);
    if (!is_array($data)) return null;
    $data['status'] = $data['status'] ?? 'new';
    return $data;
}

function save_order(array $order): bool
{
    $ref = (string) ($order['reference'] ?? '');
    if (!preg_match('/^[A-Za-z0-9-]{4,32}$/', $ref)) return false;
    $dir = orders_dir();
    if (!is_dir($dir) && !@mkdir($dir, 0775, true)) return false;
    return @file_put_contents(
        $dir . '/' . $ref . '.json',
        json_encode($order, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
        LOCK_EX
    ) !== false;
}

/**
 * Write an order down and tell everybody about it, once.
 *
 * Three things can reach this point: the ordinary form, a browser coming
 * back from a gateway, and that gateway's webhook. Only one of them should
 * end in an invoice, so an order that already exists is left exactly as it
 * is — and that is not paranoia, it is the normal case when a customer
 * returns from PayPal at the same moment PayPal tells us themselves.
 */
/**
 * Take what was sold off the shelf.
 *
 * Only counts down what is actually being counted: a line whose product or
 * option is not managing stock is left alone, which is most of the
 * catalogue. When a counted line reaches nought it goes out of stock by
 * itself, so the next customer cannot order what is no longer there.
 *
 * Called from place_order() and nowhere else, because that is the one door
 * an order comes through — the form, the gateway and the webhook all use
 * it, and it refuses to write an order twice. Anywhere else and a customer
 * returning from PayPal at the same moment PayPal tells us would be charged
 * once and counted twice.
 */
function take_stock(array $items): void
{
    $products = all_products(true);
    $touched  = false;

    foreach ($items as $line) {
        $slug = (string) ($line['slug'] ?? '');
        $qty  = max(1, (int) ($line['qty'] ?? 1));
        $key  = (string) ($line['key'] ?? '');

        foreach ($products as $i => $p) {
            if ($p['slug'] !== $slug) continue;

            // the option, when the line names one and it still exists
            $at = null;
            if ($key !== '') {
                foreach ((array) $p['variants'] as $j => $v) {
                    if ((string) ($v['key'] ?? '') === $key) { $at = $j; break; }
                }
            }

            $holder = $at !== null ? $p['variants'][$at] : $p;
            if (empty($holder['manage_stock'])) break;      // nobody is counting

            /* Only the number changes. Nothing left already means out of
               stock — stock_state() and stock_allows() both read it that way
               — and writing the flag as well made it stick: turning
               backorders on afterwards could not bring the product back,
               because the flag outranks the count. */
            $holder['stock_qty'] = max(0, (int) ($holder['stock_qty'] ?? 0) - $qty);

            if ($at !== null) $products[$i]['variants'][$at] = $holder;
            else              $products[$i] = $holder;
            $touched = true;
            break;
        }
    }

    // counted down, not edited: the sitemap's dates must not move for this
    if ($touched) save_products($products, false);
}

function place_order(array $record): bool
{
    $ref = (string) ($record['reference'] ?? '');
    if (!preg_match('/^[A-Za-z0-9-]{4,32}$/', $ref)) return false;
    if (is_file(orders_dir() . '/' . $ref . '.json')) return true;   // already done

    /* One payment, one order. The guard above only stops the SAME order being
       written twice; this stops one gateway payment paying for two different
       ones. Both checks in payment.php can be satisfied by a payment that
       belongs elsewhere if either is ever weakened, and the cost of that is
       goods leaving the building against money that was never taken — so it
       is worth refusing here as well, where every order can be seen at once.

       Only a real gateway id counts. An order marked paid by hand carries a
       bank reference somebody typed, and two transfers quoted under one
       reference is an ordinary thing that must not be refused. */
    $paidId = trim((string) ($record['paid']['id'] ?? ''));
    $gateway = (string) ($record['paid']['gateway'] ?? '');
    if ($paidId !== '' && in_array($gateway, ['stripe', 'ppcp'], true)) {
        foreach (all_orders() as $seen) {
            if ((string) ($seen['reference'] ?? '') === $ref) continue;
            if (trim((string) ($seen['paid']['id'] ?? '')) !== $paidId) continue;
            if ((string) ($seen['paid']['gateway'] ?? '') !== $gateway) continue;
            error_log("place_order refused {$ref}: payment {$paidId} already paid for "
                    . (string) $seen['reference']);
            return false;
        }
    }

    /* The history starts here, with how the order arrived and whether money
       came with it. Three doors reach this point — the form, the browser
       coming back from a gateway, and that gateway's webhook — and which one
       it was matters afterwards: an order recorded by a webhook is one the
       customer never saw a confirmation page for. */
    $record = order_event($record, 'Order placed',
        (string) (($record['payment']['title'] ?? '') ?: 'No gateway'));
    if ((int) ($record['paid']['amount'] ?? 0) > 0) {
        $record = order_event($record, 'Payment received',
            money((int) $record['paid']['amount'])
            . ' — ' . (string) ($record['paid']['id'] ?? '')
            . ' (' . (string) ($record['paid']['via'] ?? '') . ')');
    }

    if (!save_order($record)) return false;

    take_stock((array) ($record['order']['items'] ?? []));

    // The order is on disk either way, so a mail failure is logged rather
    // than shown — the customer has their reference regardless.
    if (($record['order']['coupon'] ?? '') !== '') record_coupon_use((string) $record['order']['coupon']);
    send_order_emails($record);

    /* Having ordered, they have already typed everything an account needs, so
       one is opened and the password posted. Nothing above depends on this,
       and it never touches an account that already exists — an order from a
       known address simply joins it. */
    $password = open_account_for_order((array) ($record['customer'] ?? []));
    if ($password !== '') {
        send_account_opened_email((array) $record['customer'], $password);
    }
    return true;
}

function delete_order(string $reference): bool
{
    if (!preg_match('/^[A-Za-z0-9-]{4,32}$/', $reference)) return false;
    $file = orders_dir() . '/' . $reference . '.json';
    return is_file($file) ? @unlink($file) : false;
}

/**
 * Give an order its invoice number, once.
 *
 * A VAT invoice needs a unique sequential number, so the counter lives in
 * settings and the number is written onto the order the first time one is
 * asked for. Looking at the same invoice again never moves it.
 */
function issue_invoice(array &$order): array
{
    if (!empty($order['invoice']['number'])) return $order['invoice'];

    $next   = max(1, (int) setting('invoice_next'));
    $days   = max(0, (int) setting('invoice_days'));
    $issued = date('c');

    $order['invoice'] = [
        'number'    => (string) setting('invoice_prefix') . str_pad((string) $next, 5, '0', STR_PAD_LEFT),
        'issued_at' => $issued,
        'due_at'    => $days > 0 ? date('c', strtotime("+{$days} days")) : '',
    ];
    save_order($order);

    $values = settings();
    $values['invoice_next'] = $next + 1;
    save_settings($values);

    return $order['invoice'];
}

const ORDER_STATUSES = ['new' => 'New', 'confirmed' => 'Confirmed', 'invoiced' => 'Invoiced',
                        'shipped' => 'Shipped', 'refunded' => 'Refunded', 'cancelled' => 'Cancelled'];

/**
 * Work an order's totals out again after its lines have been edited.
 *
 * The tax rate stored with the order is used, not today's. An order placed
 * when VAT was 20% is a 20% order for ever, whatever the shop charges now —
 * anything else would quietly rewrite history on the invoice.
 */
function recalculate_order(array $order): array
{
    $o = $order['order'];

    foreach ($o['items'] as $i => $item) {
        $o['items'][$i]['qty']  = max(1, (int) $item['qty']);
        $o['items'][$i]['line'] = (int) $item['price'] * $o['items'][$i]['qty'];
    }

    $o['subtotal'] = array_sum(array_column($o['items'], 'line'));
    $discount      = min((int) ($o['discount'] ?? 0), $o['subtotal']);
    $rate          = (float) ($o['tax_rate'] ?? 0);

    $o['discount'] = $discount;
    $o['vat']      = (int) round(($o['subtotal'] - $discount + (int) $o['shipping']) * $rate / 100);
    $o['total']    = $o['subtotal'] - $discount + (int) $o['shipping'] + $o['vat'];

    $order['order'] = $o;
    return $order;
}

/** What has been refunded against an order, in pence. */
function refunded_total(array $order): int
{
    return array_sum(array_map(fn($r) => (int) $r['amount'], (array) ($order['refunds'] ?? [])));
}

/** What is still owed on it. */
function order_outstanding(array $order): int
{
    return max(0, (int) $order['order']['total'] - refunded_total($order));
}

/**
 * Record a refund. Returns the order with it added, or null if the amount
 * makes no sense — zero or less, or more than is still owed.
 *
 * Refused rather than quietly capped: somebody typing 9999 by accident and
 * getting the outstanding balance refunded without being told is the kind of
 * thing that is only noticed at the year end.
 */
function add_refund(array $order, int $amount, string $reason, string $by): ?array
{
    if ($amount <= 0 || $amount > order_outstanding($order)) return null;

    $order['refunds'][] = [
        'id'     => date('ymd-His') . '-' . bin2hex(random_bytes(2)),
        'amount' => $amount,
        'reason' => $reason,
        'at'     => date('c'),
        'by'     => $by,
    ];

    // fully refunded is a state of its own, not a cancellation: the goods
    // went out, the money came back
    if (order_outstanding($order) === 0) $order['status'] = 'refunded';

    return $order;
}

/* -------------------------------------------------------------- payment */

/**
 * Has the money for this order actually arrived?
 *
 * Every gateway path already wrote a `paid` block — payment.php when the
 * browser came back, and each webhook when the gateway told us itself — and
 * nothing anywhere read it. The admin could show an order as Confirmed and
 * Shipped without ever saying whether a penny had been taken for it, and an
 * order paid by bank transfer had no way of ever being marked paid at all.
 *
 * Returns state, how much has been taken, and words for it:
 *   paid      the full amount is in
 *   part      some of it is — a deposit, or a gateway that took less
 *   refunded  it was paid and has since been given back in full
 *   unpaid    nothing has arrived
 */
function payment_state(array $order): array
{
    $total = (int) ($order['order']['total'] ?? 0);
    $paid  = (int) ($order['paid']['amount'] ?? 0);
    $back  = refunded_total($order);

    if ($paid <= 0) {
        return ['state' => 'unpaid', 'paid' => 0, 'label' => 'Not paid'];
    }
    if ($back > 0 && $back >= $paid) {
        return ['state' => 'refunded', 'paid' => $paid, 'label' => 'Paid, then refunded'];
    }
    if ($paid < $total) {
        return ['state' => 'part', 'paid' => $paid,
                'label' => money($paid) . ' of ' . money($total)];
    }
    return ['state' => 'paid', 'paid' => $paid, 'label' => 'Paid'];
}

/** Shorthand for the places that only want a yes or a no. */
function order_is_paid(array $order): bool
{
    return payment_state($order)['state'] === 'paid';
}

/**
 * Add a line to an order's history.
 *
 * The single free-text note on the order screen is somewhere for a person to
 * write "rang them, cutting Thursday". It is not a record of what happened,
 * because saving the screen overwrites it — so a payment arriving, a status
 * moving and a refund going out all left no trace of WHEN, or of who did it.
 * This is that trace: append-only, and never shown to the customer.
 */
function order_event(array $order, string $what, string $detail = '', string $by = ''): array
{
    $order['events'][] = [
        'at'     => date('c'),
        'what'   => clip($what, 60),
        'detail' => clip($detail, 300),
        'by'     => clip($by, 190),      // '' means the shop itself did it
    ];
    // A long-lived order should not grow without limit; the oldest go first.
    if (count($order['events']) > 200) {
        $order['events'] = array_slice($order['events'], -200);
    }
    return $order;
}

/**
 * Record that money arrived, by whatever route.
 *
 * $how is for the history — 'by hand', 'webhook', 'browser' — and $reference
 * is whatever identifies the payment on the other side: a Stripe payment
 * intent, a PayPal capture, or a bank transfer reference typed in by the
 * shop. Marking an order paid twice is refused rather than added up: it is
 * far more often a double click than a second payment.
 */
function mark_paid(array $order, int $amount, string $how, string $reference, string $by): ?array
{
    if ($amount <= 0) return null;
    if ((int) ($order['paid']['amount'] ?? 0) > 0) return null;

    $order['paid'] = [
        'gateway' => (string) ($order['payment']['id'] ?? ''),
        'id'      => clip($reference, 190),
        'amount'  => $amount,
        'at'      => date('c'),
        'via'     => clip($how, 40),
    ];
    return order_event($order, 'Payment recorded',
        money($amount) . ($reference !== '' ? ' — ' . $reference : '') . ' (' . $how . ')', $by);
}

/**
 * Take that record back off again.
 *
 * Kept because the alternative is a shop that cannot correct a mistake, and
 * an order wrongly marked paid is worse than one wrongly marked unpaid — it
 * is the one nobody chases. What was there is written into the history, so
 * undoing it is not the same as it never having happened.
 */
function mark_unpaid(array $order, string $by): array
{
    $was = (array) ($order['paid'] ?? []);
    unset($order['paid']);
    return order_event($order, 'Payment record removed',
        $was ? money((int) ($was['amount'] ?? 0)) . ' — ' . (string) ($was['id'] ?? '') : '', $by);
}

/* ------------------------------------------------------------ customers */

/**
 * Everyone who has ordered or written in, keyed by email address.
 *
 * The shop takes orders without a login, so there is no customer table to
 * read — this is assembled from what the orders and enquiries actually
 * contain. Orders arrive newest first, so the newest details win and older
 * ones only fill in what is still blank.
 */
function all_customers(): array
{
    $people = [];

    $touch = function (string $email) use (&$people): ?string {
        $key = lower(trim($email));
        if ($key === '' || !filter_var($key, FILTER_VALIDATE_EMAIL)) return null;
        if (!isset($people[$key])) {
            $people[$key] = [
                'email' => $key, 'name' => '', 'company' => '', 'phone' => '',
                'address' => '', 'city' => '', 'postcode' => '', 'country' => '',
                'orders' => 0, 'cancelled' => 0, 'spent' => 0, 'enquiries' => 0,
                'first_at' => '', 'last_at' => '', 'references' => [],
            ];
        }
        return $key;
    };

    $fill = function (string $key, array $fields) use (&$people): void {
        foreach ($fields as $field => $value) {
            $value = trim((string) $value);
            if ($value !== '' && ($people[$key][$field] ?? '') === '') {
                $people[$key][$field] = $value;
            }
        }
    };

    foreach (all_orders() as $order) {
        $c   = (array) ($order['customer'] ?? []);
        $key = $touch((string) ($c['email'] ?? ''));
        if ($key === null) continue;

        $fill($key, [
            'name'    => $c['name']    ?? '', 'company'  => $c['company']  ?? '',
            'phone'   => $c['phone']   ?? '', 'address'  => $c['address']  ?? '',
            'city'    => $c['city']    ?? '', 'postcode' => $c['postcode'] ?? '',
            'country' => $c['country'] ?? '',
        ]);

        $placed    = (string) ($order['placed_at'] ?? '');
        $cancelled = ($order['status'] ?? 'new') === 'cancelled';

        $people[$key]['orders']++;
        if ($cancelled) {
            $people[$key]['cancelled']++;
        } else {
            // net of anything refunded, or a returned order would still read
            // as money this customer spent
            $people[$key]['spent'] += (int) ($order['order']['total'] ?? 0) - refunded_total($order);
        }
        $people[$key]['references'][] = (string) ($order['reference'] ?? '');

        if ($placed !== '') {
            if ($people[$key]['last_at'] === '' || $placed > $people[$key]['last_at']) {
                $people[$key]['last_at'] = $placed;
            }
            if ($people[$key]['first_at'] === '' || $placed < $people[$key]['first_at']) {
                $people[$key]['first_at'] = $placed;
            }
        }
    }

    foreach (all_submissions() as $row) {
        $key = $touch((string) ($row['email'] ?? ''));
        if ($key === null) continue;
        $fill($key, ['name' => $row['name'] ?? '', 'phone' => $row['phone'] ?? '']);
        $people[$key]['enquiries']++;
    }

    uasort($people, fn($a, $b) => [$b['spent'], $b['last_at']] <=> [$a['spent'], $a['last_at']]);
    return $people;
}

function find_customer(string $email): ?array
{
    return all_customers()[lower(trim($email))] ?? null;
}

/** That customer's orders, newest first. */
function customer_orders(string $email): array
{
    $want = lower(trim($email));
    return array_values(array_filter(all_orders(),
        fn($o) => lower((string) ($o['customer']['email'] ?? '')) === $want));
}

/** That customer's enquiries, newest first. */
function customer_enquiries(string $email): array
{
    $want = lower(trim($email));
    return array_values(array_filter(all_submissions(),
        fn($s) => lower((string) ($s['email'] ?? '')) === $want));
}

/* ------------------------------------------------------------ enquiries */

function submissions_file(): string
{
    return ROOT_DIR . '/storage/submissions.json';
}

/** Every enquiry sent from the site, newest first. */
function all_submissions(): array
{
    $file = submissions_file();
    if (!is_file($file)) return [];
    $rows = json_decode((string) file_get_contents($file), true);
    if (!is_array($rows)) return [];
    usort($rows, fn($a, $b) => strcmp($b['created_at'] ?? '', $a['created_at'] ?? ''));
    return $rows;
}

function save_submissions(array $rows): bool
{
    $dir = dirname(submissions_file());
    if (!is_dir($dir) && !@mkdir($dir, 0775, true)) return false;
    return @file_put_contents(submissions_file(),
        json_encode(array_values($rows), JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
        LOCK_EX) !== false;
}

/** Record one enquiry. Returns its id. */
function add_submission(array $fields): string
{
    $rows = all_submissions();
    $id   = date('ymd-His') . '-' . bin2hex(random_bytes(2));
    array_unshift($rows, array_merge([
        'id'         => $id,
        'created_at' => date('c'),
        'is_read'    => false,
        'source'     => 'contact',
        'name'       => '',
        'email'      => '',
        'phone'      => '',
        'message'    => '',
        'product'    => '',
        'ip'         => client_ip(),
    ], $fields));
    // keep the file from growing without bound
    save_submissions(array_slice($rows, 0, 2000));
    return $id;
}

function find_submission(string $id): ?array
{
    foreach (all_submissions() as $row) {
        if (($row['id'] ?? '') === $id) return $row;
    }
    return null;
}

function mark_submission(string $id, bool $read): bool
{
    $rows = all_submissions();
    foreach ($rows as $i => $row) {
        if (($row['id'] ?? '') === $id) { $rows[$i]['is_read'] = $read; return save_submissions($rows); }
    }
    return false;
}

/**
 * Overturns the spam verdict. The message comes back into the list unread, so
 * it is answered rather than quietly restored and forgotten.
 */
function unmark_spam(string $id): bool
{
    $rows = all_submissions();
    foreach ($rows as $i => $row) {
        if (($row['id'] ?? '') === $id) {
            $rows[$i]['spam']     = false;
            $rows[$i]['spam_why'] = '';
            $rows[$i]['is_read']  = false;
            return save_submissions($rows);
        }
    }
    return false;
}

function delete_submission(string $id): bool
{
    $rows = array_values(array_filter(all_submissions(), fn($r) => ($r['id'] ?? '') !== $id));
    return save_submissions($rows);
}

/** Empties the spam tab in one write rather than one per row. */
function delete_spam_submissions(): int
{
    $rows = all_submissions();
    $keep = array_values(array_filter($rows, fn($r) => empty($r['spam'])));
    $gone = count($rows) - count($keep);
    if ($gone) save_submissions($keep);
    return $gone;
}

function unread_submissions(): int
{
    // Spam is never "unread". The badge is a count of things to answer, and a
    // number that includes rubbish is a number the shop learns to ignore.
    return count(array_filter(all_submissions(),
        fn($r) => empty($r['is_read']) && empty($r['spam'])));
}

/* ------------------------------------------------------------------ slugs */

function make_slug(string $text): string
{
    $text = strtolower(trim($text));
    $text = str_replace(['&', '+'], ['and', 'plus'], $text);
    $text = preg_replace('/[^a-z0-9]+/', '-', $text) ?? '';
    return trim($text, '-') ?: 'item-' . bin2hex(random_bytes(3));
}

/** A slug not already taken by another entry in $rows. */
function unique_slug(string $slug, array $rows, string $except = ''): string
{
    $taken = array_column($rows, 'slug');
    $taken = array_values(array_diff($taken, [$except]));
    if (!in_array($slug, $taken, true)) return $slug;
    $i = 2;
    while (in_array($slug . '-' . $i, $taken, true)) $i++;
    return $slug . '-' . $i;
}
