<?php
/**
 * Site configuration, data access and view helpers.
 */
declare(strict_types=1);

define('ROOT_DIR', dirname(__DIR__));

/* The shop keeps its own time, and it is British.
 *
 * Nothing set one before, so every date the shop produced was in whatever the
 * host's php.ini happened to say — UTC here, and whatever the hosting company
 * chose there. That decides the date on an invoice, the timestamp on an order,
 * the day a sale ends and the "today" a discount code is measured against. A
 * shop in London whose server thinks it is in Arizona issues invoices dated
 * the day before, and nothing anywhere would say why.
 *
 * Europe/London rather than UTC because British Summer Time is an hour of the
 * year when those two disagree, and the shop's customers, its VAT returns and
 * its couriers all use the clock on the wall.
 *
 * Stored timestamps carry their offset — date('c') — so everything already
 * written stays unambiguous and simply renders in the right zone from now on.
 */
date_default_timezone_set('Europe/London');

/* Currencies, countries, tax, delivery and email behaviour. Loaded first so
   the defaults below can name its constants. */
require_once __DIR__ . '/commerce.php';
require_once __DIR__ . '/shipping.php';
require_once __DIR__ . '/gateways.php';
require_once __DIR__ . '/pending.php';
require_once __DIR__ . '/accounts.php';
require_once __DIR__ . '/families.php';
require_once __DIR__ . '/tracking.php';
require_once __DIR__ . '/security.php';
require_once __DIR__ . '/reviews.php';

/* Claim the form cookie here, while nothing has been printed yet.
   Leaving it to the first form on the page does not work: by the time a
   <form> is being written the headers have gone, setcookie() is a no-op, and
   every token minted from that seed is checked against a cookie the browser
   was never given. It is one strictly-necessary cookie, exempt from consent,
   and the shop serves no page from a cache that this could poison. */
if (PHP_SAPI !== 'cli') form_seed();

/**
 * Editable settings live in storage/settings.php, written by the admin panel.
 * The defaults below are what ships, and what is used until anything is saved.
 */
function settings(): array
{
    static $cache = null;
    if ($cache === null) {
        $defaults = [
            'site_name'     => 'Arg Flex Ltd',
            'site_tag'      => 'Solutions for fluid transfer and industrial applications',
            'phone'         => '+44 (0) 7717 217388',
            'phone_href'    => '+447717217388',
            // Digits only, no + and no spaces — that is the shape wa.me wants.
            // Blank hides the WhatsApp button everywhere.
            'whatsapp'      => '447717217388',
            'email'         => 'sales@argflex.co.uk',
            'address'       => 'Moor Hall Garages, Unit 2 Romford Rd, Aveley, Rainham, South Ockendon RM15 4UU',
            'hours_week'    => 'Mon–Fri 9:00–17:00',
            'hours_weekend' => 'Sat–Sun 10:00–18:00',
            'asset_ver'     => '24',

            /* --- where the business is; used on the contacts page and in emails --- */
            /* Blank on purpose. The invoice falls back to 'address' above, so a
               new shop keeps ONE record of where it is. These exist for a
               company whose registered office differs from where it trades —
               two copies of one fact is how this shop came to print three
               different addresses. See admin/views/document.php. */
            'store_addr1'    => '',
            'store_addr2'    => '',
            'store_city'     => '',
            'store_postcode' => '',
            'store_country'  => 'GB',

            /* --- who can order, and where we deliver --- */
            'sell_to'         => 'all',      // all | selected
            'sell_countries'  => [],
            'ship_to'         => 'sell',     // sell | selected | none
            'ship_countries'  => [],
            'default_country' => 'GB',

            /* --- currency; this is only how prices are printed --- */
            'currency'     => 'GBP',
            'currency_pos' => 'left',        // left | right | left_space | right_space
            'thousand_sep' => ',',
            'decimal_sep'  => '.',
            'decimals'     => 2,

            /* --- tax --- */
            'enable_taxes'  => true,
            'vat_rate'      => 20,           // percent
            'tax_label'     => 'Tax',        // live says Tax, not VAT
            'display_shop'  => 'excl',       // excl | incl - how the catalogue shows prices
            'display_cart'  => 'excl',
            /* Was 'Exl vat', "the live wording, typo and all". A shop already
               running keeps its own stored copy, so the misspelling is also
               put right where the note is read: price_note_wording(). */
            'price_suffix'  => 'ex VAT',

            /* Rates that differ by country. The rate above is the default and
               what the catalogue quotes; a country listed here overrides it
               once the customer says where they are. Exporting outside the UK
               is usually zero-rated, which is why this exists at all. */
            'tax_rates'     => [
                ['countries' => [], 'rate' => 0, 'label' => 'Zero-rated export',
                 'note' => 'Outside the UK', 'enabled' => false],
            ],
            'enable_coupons' => false,

            /* --- catalogue --- */
            'shop_per_page'     => 48,   // the live shop lists all 37 on one page; paging starts beyond this
            'default_sort'      => 'default',   // default | name | price-asc | price-desc | new
            'hide_out_of_stock' => false,
            'enable_wishlist'   => true,
            'enable_compare'    => true,
            'enable_reviews'    => false,
            'review_approval'   => true,    // hold new reviews until approved
            'review_verified'   => false,   // only people who ordered it may review
            'review_request_days' => 7,     // days after Shipped before the review email
            'shop_notice'       => '',
            'weight_unit'       => 'kg',
            'dimension_unit'    => 'cm',

            /* --- stock --- */
            'manage_stock'      => false,   // the default for a new product
            'low_stock_qty'     => 2,
            'stock_display'     => 'low',   // always | low | never
            'placeholder_image' => '',

            /* --- delivery ---

               The rates, the rules that decide which of them a basket may
               use, and the two packages that can split one order into two
               consignments all live in data/shipping.php, taken from the
               live shop. Nothing about carriage is configured here any more:
               it depends on the metres in the basket, not on its value, and
               a settings screen with a flat price per zone could not express
               that without lying about it. */
            'shipping_classes' => ['1m', '5m', '1-2 days delivery', '3-4 days delivery'],

            /* --- how customers pay ---

               The live shop shows exactly two options, in this order, with
               PayPal selected by default and no description under either.
               Nothing hides one: no minimum, no country rule, no tie to a
               delivery method. The only real condition in the whole payment
               configuration is Stripe's £0.30 floor, and carriage starts at
               £3.20, so no order can reach it.

               The titles are the ones the customer actually sees, which are
               not the ones stored in the WordPress settings — Stripe's plugin
               overwrites `Credit Card (Stripe)` with `Credit / Debit Card` at
               run time, and the stored description with an empty string.

               Taking the money still needs the gateways themselves: a Stripe
               account and a PayPal merchant account, with their keys entered
               under Settings. Until that is done these two record the
               customer's choice and the order is confirmed by email, exactly
               as the proforma route below does. */
            'payment_methods' => [
                ['id' => 'ppcp', 'enabled' => true, 'title' => 'PayPal',
                 'description'  => '',
                 'instructions' => 'After clicking "Pay with PayPal", you will be redirected to PayPal to complete your purchase securely.'],
                ['id' => 'stripe', 'enabled' => true, 'title' => 'Credit / Debit Card',
                 'description'  => '',
                 'instructions' => 'Your card is charged when the order is placed.'],

                /* Kept, switched off, for the invoice route the new site was
                   built around. Turn one on if the gateways are not ready. */
                ['id' => 'proforma', 'enabled' => false, 'title' => 'Proforma invoice',
                 'description'  => 'We confirm stock and cut lengths, then email a proforma invoice with our bank details.',
                 'instructions' => 'Please quote your order reference with the payment. Goods are despatched once it clears.'],
                ['id' => 'bacs', 'enabled' => false, 'title' => 'Direct bank transfer',
                 'description'  => 'Pay straight into our account.',
                 'instructions' => 'Arg Flex Ltd - the sort code and account number are on the invoice.'],
                ['id' => 'collection', 'enabled' => false, 'title' => 'Pay on collection',
                 'description'  => 'Settle up when you pick the order up.',
                 'instructions' => 'Card or cash accepted at the counter.'],
            ],

            /* --- what the site emails, and how those emails look --- */
            'emails' => [
                'new_order'    => ['enabled' => true,  'to' => '',
                                   'subject' => 'New order {reference}',
                                   'heading' => 'You have a new order'],
                'order_placed' => ['enabled' => true,  'to' => '',
                                   'subject' => 'Your {site} order {reference}',
                                   'heading' => 'Thank you for your order'],
                'order_status' => ['enabled' => false, 'to' => '',
                                   'subject' => 'Order {reference} is now {status}',
                                   'heading' => 'Your order has been updated'],
                'enquiry'      => ['enabled' => true,  'to' => '',
                                   'subject' => 'Website enquiry from {name}',
                                   'heading' => 'New enquiry from the website'],
                'enquiry_ack'  => ['enabled' => true,  'to' => '',
                                   'subject' => 'We have your message - {site}',
                                   'heading' => 'Thanks for getting in touch'],
                'review'       => ['enabled' => true,  'to' => '',
                                   'subject' => 'New review of {product}',
                                   'heading' => 'A review is waiting for you'],
                'password_reset' => ['enabled' => true, 'to' => '',
                                   'subject' => 'Reset your {site} password',
                                   'heading' => 'Set a new password'],
            ],
            'email_logo'    => 'assets/img/site/logo.png',
            'email_accent'  => '#ff5a1f',
            'email_bg'      => '#f6f8fb',
            'email_body_bg' => '#ffffff',
            'email_text'    => '#0b1220',
            // {address} rather than the street typed out, so the footer of
            // every message the shop sends follows the one field it edits.
            'email_footer'  => "{site}\n{address}\nSent automatically - replies reach a real person.",

            /* --- what goes on an invoice --- */
            'company_number' => '',
            'vat_number'     => '',
            'bank_name'      => '',
            'bank_sort'      => '',
            'bank_account'   => '',
            'bank_iban'      => '',
            'bank_bic'       => '',
            'invoice_prefix' => 'AF-',
            'invoice_next'   => 1,
            'invoice_days'   => 0,      // 0 means due on receipt
            'invoice_terms'  => 'Goods remain the property of Arg Flex Ltd until paid for in full. '
                              . 'Cut lengths are made to order and cannot be returned unless faulty.',

            /* --- advanced: URLs the WordPress site served that this build renames.
                   They 301 rather than 404 so no inbound link or ranking is lost. --- */
            'redirects' => [
                '/refund-returns/'   => '/refund_returns/',
                '/about/'            => '/about-us/',
                '/contact/'          => '/contacts/',
                '/contact-us/'       => '/contacts/',
                '/products/'         => '/shop/',
                '/product-category/' => '/shop/',
                '/news/'             => '/blog/',
                '/home/'             => '/',
            ],
            /* Adding to the list above does NOT reach a shop that is already
               running: the stored settings hold their own copy of it and
               shadow this one entirely. So a URL the old site served that must
               301 for ever — the WordPress taxonomy prefixes, the paged
               listings — is written into .htaccess instead, where it travels
               with a deploy. This list is what a NEW install starts with, and
               what the shopkeeper edits under Settings -> Advanced. */
            /* Delivery the shop decides on, as opposed to delivery it
               inherited. The eight rates in data/shipping.php are a record of
               what the WooCommerce site charged and are never written to;
               these two say which of them to offer and what to offer beside
               them. Switching one off leaves its figure on file, so switching
               it back on restores exactly what was there. */
            'shipping_off'   => [],     // ids not offered at the moment
            'shipping_extra' => [],     // [['id'=>1000,'title'=>…,'cost'=>0,'min_goods'=>5000]]

            'terms_path'     => '/refund_returns/',
            'shop_notice'    => '',
            'catalogue_mode' => false,   // hide prices and the basket entirely

            // where enquiries and orders are sent
            'mail_to'        => 'sales@argflex.co.uk',
            'mail_from'      => 'website@argflex.co.uk',
            'mail_from_name' => 'Arg Flex website',

            // SMTP; leave the host empty to fall back to PHP mail()
            'smtp_host'   => '',
            'smtp_port'   => 587,
            'smtp_user'   => '',
            'smtp_pass'   => '',
            'smtp_secure' => 'tls',     // tls, ssl or none

            /* Google and Meta. Every one of these is blank until the shop
               pastes an id in under Settings -> Tracking, and a blank id
               loads nothing at all — see inc/tracking.php. */
            'ga4_id'           => '',    // G-XXXXXXXXXX
            'gtm_id'           => '',    // GTM-XXXXXXX, an alternative to the above
            'google_ads_id'    => '',    // AW-XXXXXXXXX
            'google_ads_label' => '',    // the conversion label that goes with it
            'google_verify'    => '',    // Search Console meta token
            'meta_pixel_id'    => '',    // Meta (Facebook) Pixel
            'meta_verify'      => '',    // Meta domain verification token
            /* On, and it should stay on for a shop selling into the UK: PECR
               wants consent before a non-essential cookie is set, and the ICO
               is explicit that analytics is not exempt. */
            'consent_required' => true,

            // Cloudflare Turnstile; leave blank to switch the checks off
            'turnstile_site'   => '',
            'turnstile_secret' => '',

            /* Blank follows the shop's address — see map_embed_url(). A URL
               typed in here wins, for a pin that has to sit somewhere other
               than where the postcode lands. The old default had the street
               percent-encoded inside it, which is a copy of the address that
               no search for "George Lane" would ever have found. */
            'map_url' => '',

            'soc1_name' => 'Facebook',  'soc1_url' => 'https://www.facebook.com/',
            'soc2_name' => 'Instagram', 'soc2_url' => 'https://www.instagram.com/',
            'soc3_name' => 'WhatsApp',  'soc3_url' => 'https://wa.me/447717217388',
            'soc4_name' => '',          'soc4_url' => '',
        ];
        $file  = ROOT_DIR . '/storage/settings.php';
        $saved = is_file($file) ? (require $file) : [];
        $cache = array_merge($defaults, is_array($saved) ? $saved : []);
    }
    return $cache;
}

function setting(string $key, $fallback = null)
{
    return settings()[$key] ?? $fallback;
}

define('SITE_NAME',          setting('site_name'));
define('SITE_TAG',           setting('site_tag'));
define('SITE_PHONE',         setting('phone'));
define('SITE_PHONE_HREF',    setting('phone_href'));
define('SITE_EMAIL',         setting('email'));
define('SITE_ADDR',          setting('address'));
define('SITE_HOURS_WEEK',    setting('hours_week'));
define('SITE_HOURS_WEEKEND', setting('hours_weekend'));
/**
 * The number on the end of every stylesheet and script URL.
 *
 * The stored half is a counter the admin can step by hand. The other half is
 * taken from the files themselves, and it is the half that matters: these are
 * served with `immutable` and a year's max-age, so a browser that already has
 * one will not ask again until 2027. Change the file without changing the URL
 * and nobody who has ever visited sees the new one.
 *
 * That is not a hypothetical. The one-letter fix that restored card payments
 * sat correct on the server for a day while Cloudflare and every returning
 * customer went on serving the broken copy, because the URL had not moved and
 * nothing had thought to press the button.
 *
 * Three stat() calls a request, and the URL now changes whenever the file
 * does. The counter stays, because a deliberate bump is still sometimes what
 * you want.
 */
/**
 * One of the site's own images, with its own version on the end.
 *
 * .htaccess serves everything under assets/ as immutable for a year, which is
 * right — and it means a file REPLACED IN PLACE is never fetched again. The
 * stylesheet and the scripts have carried ?v= for that reason all along;
 * images had nothing, so re-encoding the hero from 427 KB to 175 KB changed
 * the file on the server and changed nothing anybody saw. Cloudflare went on
 * answering HIT with a copy dated three weeks earlier, and would have for a
 * year.
 *
 * The stamp is this file's own modification time, so replacing one image
 * re-fetches that one and leaves the rest alone. And because the address is
 * new, nothing has to be purged: a URL Cloudflare has never seen cannot be
 * stale.
 *
 * For the handful of images that belong to the SITE — the hero, the logo, the
 * photograph on the about page. A product photograph does not need it: the
 * admin saves an upload under a new name rather than over the old one.
 */
function img_src(string $path): string
{
    $path  = '/' . ltrim($path, '/');
    $mtime = @filemtime(ROOT_DIR . $path);

    return $mtime ? $path . '?v=' . substr(md5((string) $mtime), 0, 6) : $path;
}

function asset_version(): string
{
    static $ver = null;
    if ($ver !== null) return $ver;

    /* The ADMIN stylesheets are in this list too, and were not: the version
       they are stamped with was worked out from the public files alone, so a
       change to admin.css moved nothing — while .htaccess serves it immutable
       for a year. The browser and Cloudflare both went on holding a copy from
       before the change, for ever, and the shop saw an admin screen styled by
       rules that no longer existed. The picker's thumbnails were the visible
       end of it: a grid whose newer `.pick img` rules never arrived. */
    $stamp = '';
    foreach (['assets/css/site.css', 'assets/js/site.js',
              'assets/js/pay.js', 'assets/js/track.js',
              'admin/assets/admin.css', 'admin/assets/print.css'] as $file) {
        $stamp .= (string) @filemtime(ROOT_DIR . '/' . $file);
    }
    return $ver = (string) setting('asset_ver') . '-' . substr(md5($stamp), 0, 6);
}

define('ASSET_VER',          asset_version());

/* ------------------------------------------------------------------ data */

/**
 * One of the data/*.php files, read once per request.
 *
 * $fresh re-reads it, and every writer in inc/store.php passes it after
 * saving. Without that a request that writes and then reads gets what was
 * there before its own change — which is what taking stock does: an order
 * of two lines counted the first down, then read the untouched list again
 * for the second and wrote the original figure back over it.
 */
function data(string $name, bool $fresh = false): array
{
    static $cache = [];
    if ($fresh || !isset($cache[$name])) {
        $cache[$name] = require ROOT_DIR . "/data/{$name}.php";
    }
    return $cache[$name];
}

/**
 * Products for the public site: drafts are left out. The admin passes
 * $includeDrafts so it can list and edit them.
 */
function all_products(bool $includeDrafts = false): array
{
    $rows = data('products');
    if ($includeDrafts) return $rows;

    static $public = null;
    static $from   = null;
    /* $from is pointed at $rows every time, not only when they differ: two
       arrays that are the same array compare in no time, two equal copies are
       walked to the end, and a save that changed nothing leaves exactly that —
       an equal copy — which was then walked on every call for the rest of
       the request. */
    $same = $public !== null && $from === $rows;
    $from = $rows;
    if (!$same) {
        $public = array_map('product_sold_terms', array_values(array_filter(
            $rows, fn($p) => ($p['status'] ?? 'published') === 'published')));
    }
    return $public;
}

/**
 * A size the shop does not sell is not a size of the product.
 *
 * An attribute the buyer chooses by ("Length: 1m, 20m, 50m") can name a value
 * that no option carries: WooCommerce kept the term when the variation was
 * deleted, and the import brought both across. The page then offered a 20m
 * button that selected nothing, the specification said 20m, and the hose stood
 * on the 20m listing with nothing at 20m to buy.
 *
 * So the public catalogue drops such a term. Only there: the admin reads the
 * stored record (all_products(true)), because that is where the owner either
 * removes the term or adds the option, and a save must write back what was
 * stored, not what was shown.
 *
 * Left alone, on purpose:
 *  - an attribute that is not chosen by (a fixed specification row);
 *  - a product with no options, which has nothing to compare against;
 *  - an axis on which some option carries no value: that is WooCommerce's
 *    "any", and every term is sold;
 *  - an axis none of whose terms any option carries: the record is too far
 *    out to guess from, and an empty row helps nobody.
 */
function product_sold_terms(array $p): array
{
    /* Sizes in size order. WooCommerce kept the order terms were created
       in, so the DIN hose offered 10, 12, 4, 5, 6, 8 mm; the picker, the
       specification and the size pages all read from here. Only where every
       term is a number — a list of words keeps the order it was given. */
    foreach ((array) ($p['attrs'] ?? []) as $i => $attr) {
        $terms = (array) ($attr['terms'] ?? []);
        if (count($terms) < 2) continue;
        if (array_filter($terms, fn($t) => !preg_match('~^\s*\d~', (string) ($t['name'] ?? '')))) continue;
        // by the leading number as a number (1.25 before 1.5, 1/2 before
        // 3/4 before 1 1/4), then by name
        $lead = function (array $t): float {
            $n = (string) $t['name'];
            if (preg_match('~^\s*(?:(\d+)[\s-]+)?(\d+)\s*/\s*(\d+)~', $n, $f) && (int) $f[3] > 0) {
                return (float) ($f[1] ?: 0) + (int) $f[2] / (int) $f[3];
            }
            return (float) str_replace(',', '.', (string) preg_replace('~^\s*([\d.,]+).*$~s', '$1', $n));
        };
        usort($terms, fn($a, $b) => [$lead($a), strnatcasecmp((string) $a['name'], (string) $b['name'])]
                                <=> [$lead($b), 0]);
        $p['attrs'][$i]['terms'] = $terms;
    }

    $options = (array) ($p['variants'] ?? []);
    if (!$options || empty($p['attrs'])) return $p;

    foreach ($p['attrs'] as $i => $attr) {
        if (empty($attr['variation']) || empty($attr['terms'])) continue;

        $sold = [];
        foreach ($options as $option) {
            $value = (string) ($option['attrs'][$attr['name']] ?? '');
            if ($value === '') continue 2;              // "any": leave the axis as it is
            $sold[strtolower($value)] = true;
        }

        /* By slug OR by name. An imported option holds the term's slug
           ("0-5m"); one added in the admin holds its name ("0.5m"), because
           that is what the editor posts. Matching the slug alone took a size
           the owner had just added, and was selling, off its own page. */
        $kept = array_values(array_filter((array) $attr['terms'],
            fn($t) => isset($sold[strtolower((string) ($t['slug'] ?? ''))])
                   || isset($sold[strtolower((string) ($t['name'] ?? ''))])));
        if ($kept && count($kept) < count($attr['terms'])) $p['attrs'][$i]['terms'] = $kept;
    }
    return $p;
}

/** Everything the shop search looks through for one product. */
function product_haystack(array $p): string
{
    /* The sizes are in here because the search box says "by product, standard
       or bore size" and did not honour the third: bore sizes live on the
       attributes, and searching 16mm found the one hose with it in the name.
       Both the slug and the printed name go in, since a term can be stored as
       3-2mm and shown as 3.2mm and people type either. */
    $sizes = [];
    foreach ((array) ($p['attrs'] ?? []) as $attr) {
        foreach ((array) ($attr['terms'] ?? []) as $term) {
            $sizes[] = (string) ($term['name'] ?? '');
            $sizes[] = (string) ($term['slug'] ?? '');
        }
    }

    return lower($p['name'] . ' ' . strip_tags($p['short']) . ' ' . $p['sku'] . ' '
        . implode(' ', $p['cats']) . ' ' . implode(' ', $p['tags'] ?? []) . ' '
        . implode(' ', array_unique(array_filter($sizes))));
}

/**
 * Can this be bought right now?
 *
 * Not just the in/out flag: a product tracking quantity with none left and
 * backorders switched off is out of stock however the flag reads.
 */
function product_in_stock(array $p): bool
{
    return stock_state($p)['state'] !== 'out';
}
function all_categories(): array { return data('categories'); }
function all_posts(): array      { return data('posts'); }

function all_attributes(): array
{
    return is_file(ROOT_DIR . '/data/attributes.php') ? data('attributes') : [];
}

function find_attribute(string $slug): ?array
{
    foreach (all_attributes() as $a) {
        if ($a['slug'] === $slug) return $a;
    }
    return null;
}

/**
 * One term of one attribute — the thing an archive page is about.
 *
 * These have their own indexed URLs on the live site: /inner-diameter/8mm/
 * and /length/50m/, thirty-five of them. They are ordinary pages to Google,
 * so they have to keep working.
 */
function find_attribute_term(string $attribute, string $slug): ?array
{
    $a = find_attribute($attribute);
    if (!$a) return null;
    $want = rawurldecode($slug);
    foreach ((array) $a['terms'] as $t) {
        if ($t['slug'] === $slug || rawurldecode($t['slug']) === $want) {
            return $t + ['attribute' => $a['name'], 'attribute_slug' => $a['slug']];
        }
    }
    return null;
}

function attribute_term_url(string $attribute, string $slug): string
{
    return '/' . $attribute . '/' . $slug . '/';
}

/**
 * The products offering a term, with the cheapest variation that carries it.
 *
 * A product qualifies if any of its variations names the term, or if the
 * term is one of its attribute values — a fixed diameter shown as a spec row
 * still belongs on that diameter's page, which is how the live archives read.
 */
/**
 * The one product an archive is really about, when there is only one.
 *
 * Twelve of the thirty-five size archives list a single product — the 3 mm
 * bore, the 11 mm, the 22 mm and so on. Such a page is strictly worse than the
 * product page it points at: the same one item, described in less detail, with
 * no price and nothing to buy. Google has been told about all thirty-five and
 * has declined most of them; this is the third of them there is nothing to
 * argue about.
 *
 * Returns null the moment a second product carries the term, so an archive
 * that becomes worth having stops redirecting on its own. Counted at the
 * moment it is asked rather than written into a list, so the route and the
 * sitemap cannot come to disagree about which ones these are.
 */
function attribute_term_lone_product(string $attribute, string $slug): ?array
{
    $found = products_with_term($attribute, $slug);
    return count($found) === 1 ? $found[0] : null;
}

/**
 * Where a link to a size should point.
 *
 * The listing's own address, unless the listing holds one product — then the
 * route answers 301 to that product, and a link written to the listing is a
 * link to a redirect. 178 of those were on the site: every product's spec
 * table and every listing's "other sizes" strip named all twelve of them.
 * Everything that prints a link to a size asks here, so the link and the
 * route are answered by the same question and cannot drift.
 */
function attribute_term_link(string $attribute, string $slug): string
{
    $lone = attribute_term_lone_product($attribute, $slug);
    return $lone ? product_url($lone) : attribute_term_url($attribute, $slug);
}

/** A listing needs at least this many products to be offered to a search engine. */
const ATTRIBUTE_LISTING_MIN_PRODUCTS = 3;

/**
 * Is this size listing worth a place in the index?
 *
 * THE one place that decides it. pages/attribute.php asks here for its robots
 * meta and site_content() asks here for sitemap.xml, so a page can never be
 * in the sitemap and noindex at once, or the reverse.
 *
 * A listing is indexable when BOTH hold:
 *   1. it lists at least ATTRIBUTE_LISTING_MIN_PRODUCTS products — two cards
 *      under a heading is a page with nothing a category does not say better;
 *   2. its set of products is not the set of a category page, and not the set
 *      of a listing that comes before it. /length/5m/ and /length/30m/ listed
 *      the same three hoses, and Google kept one and dropped the other.
 *
 * "Before" is the order of data/attributes.php: attributes in file order,
 * then each attribute's terms in the order stored there (smallest size
 * first). So of two identical listings the first in that file is kept — the
 * smaller bore, the shorter length, and a bore ahead of a length.
 *
 * Every other listing keeps its address and goes on working for visitors; it
 * is sent with "noindex, follow" and left out of the sitemap. Worked out from
 * the catalogue each time, so a listing that gains a third product, or stops
 * mirroring another, becomes indexable again without anybody editing a list.
 */
function attribute_term_indexable(string $attribute, string $slug): bool
{
    static $verdicts = null;

    if ($verdicts === null) {
        $verdicts = [];
        $fingerprint = function (array $products): string {
            $slugs = array_map(fn($p) => (string) $p['slug'], $products);
            sort($slugs, SORT_STRING);
            return implode("\n", $slugs);
        };

        // every set a category page already shows
        $taken = [];
        foreach (all_categories() as $category) {
            $taken[$fingerprint(products_in_category((string) $category['slug']))] = true;
        }

        foreach (all_attributes() as $axis) {
            foreach ((array) $axis['terms'] as $axisTerm) {
                $listed = products_with_term((string) $axis['slug'], (string) $axisTerm['slug']);
                $print  = $fingerprint($listed);
                $ok     = count($listed) >= ATTRIBUTE_LISTING_MIN_PRODUCTS && !isset($taken[$print]);
                $verdicts[$axis['slug'] . '/' . $axisTerm['slug']] = $ok;
                $taken[$print] = true;
            }
        }
    }

    return $verdicts[$attribute . '/' . $slug] ?? false;
}

/**
 * The cheapest thing actually sold in this size, and what it is.
 *
 * The listings used to quote each product's overall minimum, which is the
 * price of its SMALLEST bore at its SHORTEST length. So the 10 mm page said
 * "from £0.23 per metre" off a 3 mm tube, where the cheapest 10 mm option was
 * £0.76; and the 12.5 mm page called £9.25 "per metre" when that is a 20 m
 * coil. This reads the option rows instead — the same rows the product page
 * prints under "Price per option" — and keeps only those that carry the term.
 *
 * Returns null when nothing can be said honestly, otherwise:
 *   pence   what the cheapest matching option costs today
 *   metres  the length that option is sold in, or 0.0 when it has none
 *   length  that length as the shop prints it ("20m"), or ''
 *
 * A caller may say "per metre" only when metres is exactly 1.
 */
function attribute_term_from_price(string $attribute, string $slug, ?array $listed = null): ?array
{
    // $listed: the products of the listing, when a check supplies its own
    $axis = find_attribute($attribute);
    if (!$axis) return null;
    $axisName = (string) $axis['name'];

    $lengthAxis  = find_attribute('length');
    $lengthName  = $lengthAxis ? (string) $lengthAxis['name'] : 'Length';
    $lengthTerms = [];
    foreach ((array) ($lengthAxis['terms'] ?? []) as $lengthTerm) {
        $lengthTerms[(string) $lengthTerm['slug']] = (string) $lengthTerm['name'];
    }

    /* The cheapest option that can be bought, and the cheapest of all; the
       second is used only where the first does not exist. "From £0.76" off an
       option that is sold out is a price nobody can pay — the same rule as
       the product page's own headline, buyable_rows() in inc/commerce.php. */
    $best = ['open' => null, 'any' => null];
    foreach ($listed ?? products_with_term($attribute, $slug) as $product) {
        /* Does this product choose the term per option, or is it fixed? The
           thirteen SAE J30 R6 pages carry their bore as a plain spec row: the
           whole product is that bore, so every one of its options matches. */
        $varies = false;
        foreach ((array) $product['attrs'] as $attr) {
            if ($attr['name'] === $axisName) { $varies = !empty($attr['variation']); break; }
        }

        foreach ((array) ($product['variants'] ?? []) as $option) {
            if ($varies && (string) ($option['attrs'][$axisName] ?? '') !== $slug) continue;

            $pence = variant_price($option, $product);
            if ($pence <= 0) continue;

            $lengthSlug = (string) ($option['attrs'][$lengthName] ?? '');
            $length     = $lengthTerms[$lengthSlug] ?? '';
            $metres     = preg_match('~^([\d.]+)\s*m$~i', $length, $found) ? (float) $found[1] : 0.0;

            $soldOut = stock_state(with_variant($product, $option))['state'] === 'out';

            // cheapest first; at the same price, the shorter length
            foreach ($soldOut ? ['any'] : ['open', 'any'] as $pool) {
                $held = $best[$pool];
                if ($held === null || $pence < $held['pence']
                    || ($pence === $held['pence'] && $metres < $held['metres'])) {
                    $best[$pool] = ['pence' => $pence, 'metres' => $metres, 'length' => $metres > 0 ? $length : ''];
                }
            }
        }
    }
    return $best['open'] ?? $best['any'];
}

/**
 * ", from £0.76 per metre" — the price above, in words that are true of it.
 *
 * "Per metre" only for a 1 m option. Anything else is named as the length it
 * is sold in, and an option with no length is quoted bare.
 */
function attribute_term_from_words(?array $from): string
{
    if (!$from) return '';
    $price = 'from ' . money((int) $from['pence']);
    if ((float) $from['metres'] === 1.0) return $price . ' per metre';
    if ($from['length'] !== '')          return $price . ' for a ' . $from['length'] . ' length';
    return $price;
}

function products_with_term(string $attribute, string $slug): array
{
    $a = find_attribute($attribute);
    if (!$a) return [];
    $axis = $a['name'];
    $out  = [];

    foreach (all_products() as $p) {
        $carries = false;
        foreach ((array) $p['attrs'] as $attr) {
            if ($attr['name'] !== $axis) continue;
            foreach ((array) $attr['terms'] as $t) {
                if ($t['slug'] === $slug) { $carries = true; break 2; }
            }
        }
        if ($carries) $out[] = $p;
    }
    return $out;
}

/**
 * Slugs are compared in their decoded form so that a URL carrying a
 * percent-encoded character (e.g. mm%c2%b3) matches the stored slug
 * whichever way round the web server hands it to us.
 */
function slug_key(string $slug): string
{
    return strtolower(rawurldecode($slug));
}

function find_product(string $slug, bool $includeDrafts = false): ?array
{
    $key = slug_key($slug);
    foreach (all_products($includeDrafts) as $p) {
        if (slug_key($p['slug']) === $key) return $p;
    }
    return null;
}

function find_category(string $slug): ?array
{
    $key = slug_key($slug);
    foreach (all_categories() as $c) {
        if (slug_key($c['slug']) === $key) return $c;
    }
    return null;
}

function find_post(string $slug): ?array
{
    $key = slug_key($slug);
    foreach (all_posts() as $p) {
        if (slug_key($p['slug']) === $key) return $p;
    }
    return null;
}

/** Direct children of a category slug. */
function child_categories(string $slug): array
{
    $kids = array_values(array_filter(all_categories(), fn($c) => $c['parent'] === $slug));
    usort($kids, fn($a, $b) => ((int) ($a['sort'] ?? 0)) <=> ((int) ($b['sort'] ?? 0)));
    return $kids;
}

/**
 * A short, searchable name for a sub-category, for links where the full
 * category name would not explain itself ("Water", "Gas", "Oil Products"
 * twice). Unknown slugs fall back to the category's own name, so a category
 * added in the admin still gets a link.
 */
function category_short_label(array $cat): string
{
    static $labels = [
        'oil-products'             => 'Fuel & oil hose',
        'gas'                      => 'Gas & welding hose',
        'cooling-system'           => 'Coolant & heater hose',
        'abrasive-materials'       => 'Sandblast hose',
        'water'                    => 'Garden & water hose',
        'flat-water'               => 'PVC water hose & clear tube',
        'oil-products-pvcpu-hoses' => 'Clear PVC fuel tube',
        'ventilation'              => 'Flexible ducting',
    ];
    return $labels[(string) ($cat['slug'] ?? '')] ?? (string) ($cat['name'] ?? '');
}

/**
 * Sub-categories worth a site-wide link: those with something to sell.
 * Chemicals is left out: the shop does not sell chemical hose, and a link
 * from every page tells Google that it does.
 */
function footer_subcategories(): array
{
    $out = [];
    foreach (top_categories() as $top) {
        foreach (child_categories((string) $top['slug']) as $kid) {
            if ($kid['slug'] === 'chemicals') continue;
            if (!products_in_category((string) $kid['slug'])) continue;
            $out[] = $kid;
        }
    }
    return $out;
}

/**
 * The range an article's "More ... in the shop" link points at, for the hose
 * it shows first. Not primary_category(): the PVC fuel tube's is the PVC
 * water hose range, and the silicone hose's is chemicals. A fuel range wins
 * when the article is about fuel and the hose is in one; otherwise any linked sub-category; never one the
 * footer leaves out. Null means no link.
 */
function post_more_category(array $p, array $post = []): ?array
{
    $linked = array_column(footer_subcategories(), null, 'slug');
    $cats   = (array) ($p['cats'] ?? []);
    // the fuel range only for an article about fuel: the PU air hose is
    // filed under the fuel tubes too
    if (preg_match('~\b(fuel|oil|petrol|diesel)\b~i', (string) ($post['title'] ?? ''))) {
        foreach (['oil-products', 'oil-products-pvcpu-hoses'] as $fuel) {
            if (in_array($fuel, $cats, true) && isset($linked[$fuel])) return $linked[$fuel];
        }
    }
    $primary = primary_category($p);
    if ($primary && isset($linked[$primary['slug']])) return $linked[$primary['slug']];
    foreach ($cats as $slug) {
        if (isset($linked[$slug])) return $linked[$slug];
    }
    return null;
}

/** Top level categories, in catalogue order. */
function top_categories(): array
{
    $order = ['rubber-hoses', 'pvcpu-hoses', 'hose-couplings'];
    $tops  = array_filter(all_categories(), fn($c) => $c['parent'] === '');
    usort($tops, function ($a, $b) use ($order) {
        // an explicit order set in the admin wins over the shipped one
        $sa = (int) ($a['sort'] ?? 0);
        $sb = (int) ($b['sort'] ?? 0);
        if ($sa !== $sb) return $sa <=> $sb;
        $ia = array_search($a['slug'], $order, true);
        $ib = array_search($b['slug'], $order, true);
        return ($ia === false ? 99 : $ia) <=> ($ib === false ? 99 : $ib);
    });
    return $tops;
}

/** Products in a category, including everything filed under its children. */
/**
 * Products a listing should show.
 *
 * Out-of-stock lines are dropped when the shop is set to hide them, and the
 * default order follows each product's catalogue position then its name --
 * what WooCommerce calls menu order.
 */
function listing_order(array $products): array
{
    usort($products, fn($a, $b) =>
        [(int) ($a['menu_order'] ?? 0), lower($a['name'])]
        <=> [(int) ($b['menu_order'] ?? 0), lower($b['name'])]);
    return $products;
}

/** Sort a listing the way the shop or the visitor asked. */
function sort_products(array $products, string $how): array
{
    if ($how === 'default' || $how === '') $how = (string) setting('default_sort');

    /* Hiding what is out of stock is a decision about WHICH products a
       listing shows, so it cannot live in one of the orderings. It used to sit
       inside listing_order(), which only the default arm reaches — so the
       setting worked on /shop/ until a visitor pressed Price, low to high, and
       every sold-out hose came back. Nobody had noticed, because before the
       options decided availability nothing in the catalogue was ever out. */
    if (setting('hide_out_of_stock')) {
        $products = array_values(array_filter($products,
            fn($p) => stock_state($p)['state'] !== 'out'));
    }

    switch ($how) {
        case 'price-asc':  usort($products, fn($a, $b) => effective_min($a) <=> effective_min($b)); break;
        case 'price-desc': usort($products, fn($a, $b) => effective_max($b) <=> effective_max($a)); break;
        case 'name':       usort($products, fn($a, $b) => strcasecmp($a['name'], $b['name']));      break;
        case 'new':        usort($products, fn($a, $b) => strcmp($b['created'] ?? '', $a['created'] ?? '')); break;
        default:           $products = listing_order($products);
    }
    return $products;
}

/**
 * Cut a listing into pages.
 *
 * Returns the slice to show plus everything a pager needs. Page 1 keeps the
 * bare URL — /shop/ and /shop/?page=1 being two addresses for one thing is
 * the sort of duplicate a search engine has to be told about, and not having
 * it is simpler than explaining it.
 */
function paginate(array $items, int $page, ?int $perPage = null): array
{
    $perPage = $perPage ?: max(1, (int) setting('shop_per_page'));
    $total   = count($items);
    $pages   = max(1, (int) ceil($total / $perPage));
    $page    = max(1, min($page, $pages));

    /* Remembered for canonical_url(), which used to read $_GET['page'] raw.
       This function clamps and that one did not, so /shop/?page=999 served
       page one and then declared ITSELF canonical, index,follow — one
       indexable duplicate per integer, in the query-string form the site's own
       pager emits. Recorded after the clamp, which is the number actually
       served. Every listing calls paginate() before it includes the header,
       so the figure is always set by the time the canonical is written. */
    paginated_page($page);

    return [
        'items'   => array_slice($items, ($page - 1) * $perPage, $perPage),
        'page'    => $page,
        'pages'   => $pages,
        'total'   => $total,
        'first'   => $total ? ($page - 1) * $perPage + 1 : 0,
        'last'    => min($page * $perPage, $total),
        'perPage' => $perPage,
    ];
}

/**
 * The page numbers worth printing: always the first and last, always a
 * couple either side of where we are, and a gap marker for the rest.
 */
function pager_numbers(int $page, int $pages, int $around = 1): array
{
    $show = [1, $pages];
    for ($i = $page - $around; $i <= $page + $around; $i++) {
        if ($i > 1 && $i < $pages) $show[] = $i;
    }
    $show = array_values(array_unique(array_filter($show, fn($n) => $n >= 1 && $n <= $pages)));
    sort($show);

    $out = [];
    $previous = 0;
    foreach ($show as $n) {
        if ($previous && $n > $previous + 1) $out[] = null;      // a gap
        $out[] = $n;
        $previous = $n;
    }
    return $out;
}

function products_in_category(string $slug): array
{
    $slugs = [$slug];
    foreach (child_categories($slug) as $c) {
        $slugs[] = $c['slug'];
    }
    return array_values(array_filter(
        all_products(),
        fn($p) => (bool) array_intersect($p['cats'], $slugs)
    ));
}

/**
 * The "Related products" block of a product page.
 *
 * This used to be "whatever shares the most categories, in catalogue order",
 * and catalogue order never changes: every page in Fuel/Oil Products showed
 * the same four hoses, two of them bores the size picker on that very page
 * already links, and fifteen products out of thirty-seven were linked from no
 * block at all. See related_plan(), which decides for the whole catalogue at
 * once so that nobody is left out.
 */
function related_products(array $product, int $limit = 4): array
{
    $out = [];
    foreach (related_plan($limit)[(string) $product['slug']] ?? [] as $slug) {
        if ($other = find_product($slug)) $out[] = $other;
    }
    return $out;
}

/**
 * Which products each product page's related block shows: [slug => [slug, ...]].
 *
 * Worked out for every product together, because "who gets linked" is a
 * question about the catalogue and cannot be answered one page at a time.
 * Nothing here is random and nothing depends on the request, so a page renders
 * the same block every time until the catalogue itself changes.
 *
 * For one page, in order:
 *   - never the product itself, and never a sibling the bore picker on that
 *     page already links (family_options()): a second link to the 8 mm from
 *     the 10 mm page is a slot spent on nothing;
 *   - all but the last slot go to the hoses nearest to it: a different model
 *     in the same primary category, one listing per model. That is what puts
 *     SAE J30 R10 and DIN 73379 on an SAE J30 R6 page and the R6 on theirs;
 *   - the last slot goes to whichever product sharing a category has been
 *     offered least so far, and a product no page has offered yet comes
 *     before everything else;
 *   - a tie anywhere is settled by the next product along in catalogue order
 *     from the page itself, so neighbouring pages do not all pick the same one.
 */
function related_plan(int $limit = 4): array
{
    static $plans = [];
    if (isset($plans[$limit])) return $plans[$limit];

    $all     = all_products();
    $total   = count($all);
    $inbound = [];
    $group   = [];
    $home    = [];
    foreach ($all as $p) {
        $slug           = (string) $p['slug'];
        $inbound[$slug] = 0;
        $group[$slug]   = product_group($p);
        $home[$slug]    = (string) (primary_category($p)['slug'] ?? '');
    }

    $plan = [];
    foreach ($all as $at => $page) {
        $pageSlug = (string) $page['slug'];

        $inPicker = [];
        foreach (family_options($page) as $bore) {
            if (!$bore['mine']) $inPicker[(string) $bore['url']] = true;
        }

        $pool = [];
        foreach ($all as $otherAt => $other) {
            if ($otherAt === $at || isset($inPicker[product_url($other)])) continue;
            if (!array_intersect((array) $other['cats'], (array) $page['cats'])) continue;
            $otherSlug        = (string) $other['slug'];
            $pool[$otherSlug] = [
                'far'  => $home[$otherSlug] !== '' && $home[$otherSlug] === $home[$pageSlug] ? 0 : 1,
                'step' => ($otherAt - $at + $total) % $total,
            ];
        }

        $shownGroups = [$group[$pageSlug] => true];     // its own model counts as shown
        $picked      = [];
        while ($pool && count($picked) < $limit) {
            $nearest = count($picked) < $limit - 1;
            $best    = null;
            $bestKey = null;
            foreach ($pool as $otherSlug => $c) {
                $again = isset($shownGroups[$group[$otherSlug]]) ? 1 : 0;
                $key   = $nearest
                    ? [$again, $c['far'], $inbound[$otherSlug], $c['step']]
                    : [$inbound[$otherSlug] === 0 ? 0 : 1, $again, $inbound[$otherSlug], $c['step']];
                if ($bestKey === null || ($key <=> $bestKey) < 0) { $best = $otherSlug; $bestKey = $key; }
            }
            $picked[]                   = $best;
            $shownGroups[$group[$best]] = true;
            $inbound[$best]++;
            unset($pool[$best]);
        }
        $plan[$pageSlug] = $picked;
    }

    return $plans[$limit] = $plan;
}

/**
 * The model a listing belongs to, as one key: its family where the shop has
 * declared one, otherwise the shortest slug it is a renamed copy of (see
 * same_family()), otherwise itself.
 */
function product_group(array $p): string
{
    $family = trim((string) (product_defaults($p)['family'] ?? ''));
    if ($family !== '') return 'family:' . $family;

    $stem = (string) ($p['slug'] ?? '');
    foreach (all_products() as $other) {
        if (trim((string) (product_defaults($other)['family'] ?? '')) !== '') continue;
        $otherSlug = (string) $other['slug'];
        if (strlen($otherSlug) < strlen($stem) && str_starts_with($stem, $otherSlug . '-')) $stem = $otherSlug;
    }
    return $stem;
}

/** Products flagged as featured in the admin, topped up if there are too few. */
function featured_products(int $limit = 12): array
{
    $out = array_values(array_filter(all_products(), fn($p) => !empty($p['featured'])));
    foreach (all_products() as $p) {
        if (count($out) >= $limit) break;
        if (!in_array($p, $out, true)) $out[] = $p;
    }
    return array_slice($out, 0, $limit);
}

/* --------------------------------------------------------------- helpers */

function e(?string $s): string
{
    return htmlspecialchars((string) $s, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}

/** Trim to a length without splitting a UTF-8 character, mbstring or not. */
/**
 * A price a person typed, in pence.
 *
 * Accepts the comma a European keyboard produces, and treats blank as zero
 * rather than as a refusal, because on a form a blank box means "none" far
 * more often than it means a mistake.
 */
function money_in(string $typed, int $mostPence = 99999900): int
{
    $typed = trim(str_replace(',', '.', $typed));
    if ($typed === '') return 0;
    return max(0, min($mostPence, (int) round((float) $typed * 100)));
}

/**
 * Prose trimmed to fit a meta description, ending somewhere a reader would.
 *
 * clip() counts characters and stops, which is right for capping what
 * somebody typed into a form and wrong for the line Google prints under the
 * result: eleven of the twenty-three articles ended "…and what ", "…does no",
 * "…submerged in it. P". A snippet that stops mid-word reads as a broken page
 * before anyone has clicked it.
 *
 * A whole sentence is preferred when one fits in most of the space. Failing
 * that it falls back to the last whole word with an ellipsis, which is still
 * better than half of one.
 */
function snippet(string $s, int $len = 160): string
{
    $s = trim(preg_replace('~\s+~u', ' ', strip_tags($s)));
    if ($s === '' || mb_strlen($s) <= $len) return $s;

    $room = mb_substr($s, 0, $len);

    // the last sentence that ends inside the space available
    if (preg_match('~^(.*[.!?])(?:["\')\]]?)\s~u', $room, $m)
        && mb_strlen($m[1]) >= (int) ($len * 0.55)) {
        return $m[1];
    }

    $cut = mb_substr($room, 0, $len - 1);
    $sp  = mb_strrpos($cut, ' ');
    if ($sp !== false && $sp >= (int) ($len * 0.5)) $cut = mb_substr($cut, 0, $sp);
    return rtrim($cut, " ,;:-\u{2014}\u{2013}") . "\u{2026}";
}

function clip(string $s, int $len): string
{
    if (function_exists('mb_substr')) {
        return mb_substr($s, 0, $len, 'UTF-8');
    }
    if (strlen($s) <= $len) return $s;
    $cut = substr($s, 0, $len);
    // step back off a partial multi-byte sequence
    while ($cut !== '' && (ord($cut[strlen($cut) - 1]) & 0xC0) === 0x80) {
        $cut = substr($cut, 0, -1);
    }
    return rtrim(substr($cut, 0, -1));
}

function lower(string $s): string
{
    return function_exists('mb_strtolower') ? mb_strtolower($s, 'UTF-8') : strtolower($s);
}

/** "£1.60 – £79.05" or a single price, at whatever it costs today. */
function price_label(array $p): string
{
    if ($p['price_min'] <= 0) return 'Price on request';

    $min = effective_min($p);
    $max = effective_max($p);
    return $max > $min ? money($min) . ' – ' . money($max) : money($min);
}

/** The struck-through price beside a sale one, or '' when nothing is on sale. */
function was_label(array $p): string
{
    if (!on_sale($p)) return '';
    return $p['price_max'] > $p['price_min']
        ? money((int) $p['price_min']) . ' – ' . money((int) $p['price_max'])
        : money((int) $p['price_min']);
}

/** The picture for a category tile: its own if set, else its first product's. */
function category_image(array $c): ?string
{
    if (!empty($c['image'])) return $c['image'];
    foreach (products_in_category($c['slug']) as $p) {
        if (!empty($p['images'][0])) return $p['images'][0];
    }
    return null;
}

function category_url(array $c): string
{
    return '/product-category/' . $c['path'] . '/';
}

function product_url(array $p): string
{
    return '/product/' . $p['slug'] . '/';
}

function post_url(array $p): string
{
    return '/' . $p['slug'] . '/';
}

/** "Rubber hoses · Fuel/Oil Products" for a product card. */
function product_cat_label(array $p): string
{
    $names = [];
    foreach ($p['cats'] as $slug) {
        if ($c = find_category($slug)) $names[] = $c['name'];
    }
    return implode(' · ', array_slice($names, 0, 2));
}

/**
 * What a gallery tile shows, in words — or '' where words would repeat.
 *
 * Every tile had alt="", on the reasoning that a thumbnail repeats the photo
 * above it, which already carries the product's name. That is true of the
 * photos. It is not true of the specification card (…-spec.svg, drawn by
 * .data/make_spec_cards.php): that is a different picture, with the
 * standard and the dimensions on it, and it was going out unnamed on 37
 * product pages — to a screen reader and to an image search alike.
 *
 * The words are the two facts the page already states: whose card it is and
 * that it is the specification. No figure is repeated from the card, so the
 * alt cannot go stale when the card is redrawn.
 */
function product_image_alt(array $p, string $src): string
{
    return preg_match('~-spec\.svg$~i', $src) ? trim((string) $p['name']) . ' specification' : '';
}

/**
 * The stored description, with a name on any picture that has none.
 *
 * The descriptions came from WordPress with the size tables pasted in as
 * screenshots, and WordPress marked most of them alt="". The table is the
 * most useful thing in the description and a screen reader was told it was
 * decoration. data/ is the owner's and is never edited from here, so the
 * name is added as the HTML is printed, and ONLY where the alt is empty or
 * missing: an alt somebody wrote is theirs.
 *
 * A file whose name starts with "screenshot", or has spec / specs /
 * specification as a word of its own (hose-spec.png), is a specification
 * table (every one in the catalogue is), and says so. The word has to stand
 * alone: "inspection-photo.jpg", "special-offer.webp" and "respect.png" all
 * have the letters s-p-e-c in them and none is a table. Any other picture
 * gets the product's name and nothing more — that much is certain; what
 * else it shows is not.
 *
 * THE TAG IS READ ONE ATTRIBUTE AT A TIME, the way a browser reads it.
 * Searching the whole tag for alt="" got three things wrong: it did not see
 * an alt written without quotes (alt=Coupling), so it put a second alt in
 * front and the browser kept that one, not the owner's; it found the letters
 * alt="" inside a title and rewrote the title; and it could not read an
 * unquoted src, so a screenshot written that way was never called a table.
 */
function product_description_html(array $p): string
{
    $name = trim((string) $p['name']);
    $html = (string) $p['desc'];
    if ($name === '' || stripos($html, '<img') === false) return $html;

    /* The tag ends at the first > that is not inside a quoted value. Ending it
       at the first > of any kind cut title="6mm -> 8mm" in two, the alt after
       it was never read, and a second one went in front of it. */
    /* Description pictures sit below the picker and the gallery, never in
       the first screen, and were fetched with the page: a 57 KB spec table
       competing with the product photo for the first paint. Lazy unless the
       owner chose otherwise; decoded off the main thread. */
    $defer = function (string $tag): string {
        if (!preg_match('~\sloading\s*=~i', $tag))  $tag = '<img loading="lazy"' . substr($tag, 4);
        if (!preg_match('~\sdecoding\s*=~i', $tag)) $tag = '<img decoding="async"' . substr($tag, 4);
        return $tag;
    };

    $out = preg_replace_callback('~<img\b(?:[^>"\']|"[^"]*"|\'[^\']*\')*>~i',
        fn(array $m) => $defer(product_description_img_alt($m, $name)), $html);
    return $out === null ? $html : $out;
}

/** The alt half of product_description_html(), one tag at a time. */
function product_description_img_alt(array $m, string $name): string
{
    {
        $tag = $m[0];

        // name, then optionally = and a value: "…", '…' or bare up to a space.
        // Each match swallows its whole value, so the next one starts after
        // it and words inside a quoted value are never taken for attributes.
        preg_match_all('~([^\s"\'<>/=]+)(?:\s*=\s*("[^"]*"|\'[^\']*\'|[^\s"\'>]*))?~',
            $tag, $attrs, PREG_SET_ORDER | PREG_OFFSET_CAPTURE, 4);          // 4: past "<img"

        $src   = '';
        $empty = null;                                  // where an alt with nothing in it sits: [offset, length]
        foreach ((array) $attrs as $a) {
            $key = strtolower($a[1][0]);
            $val = isset($a[2]) ? $a[2][0] : '';
            if ($val !== '' && ($val[0] === '"' || $val[0] === "'")) $val = (string) substr($val, 1, -1);
            $val = trim($val);

            if ($key === 'alt') {
                // a browser keeps the FIRST of two, so only that one is read
                if ($empty !== null) continue;
                if ($val !== '') return $tag;           // already named, quoted or not: theirs
                $empty = [$a[0][1], strlen($a[0][0])];
            } elseif ($key === 'src' && $src === '') {
                $src = $val;
            }
        }

        $file  = basename((string) preg_replace('~[?#].*$~', '', $src));
        $table = preg_match('~^screenshot|(?<![a-z0-9])spec(?:s|ification)?(?![a-z0-9])~i', $file);
        $alt   = e($name . ($table ? ' specification table' : ''));

        // an empty alt is filled where it stands; a tag with none gains one
        if ($empty !== null) return substr_replace($tag, 'alt="' . $alt . '"', $empty[0], $empty[1]);
        return '<img alt="' . $alt . '"' . substr($tag, 4);
    }
}

/** The most specific category a product belongs to, for breadcrumbs. */
function primary_category(array $p): ?array
{
    // an explicit choice in the admin wins
    if (!empty($p['primary_cat']) && ($chosen = find_category($p['primary_cat']))) {
        return $chosen;
    }
    $best = null;
    foreach ($p['cats'] as $slug) {
        $c = find_category($slug);
        if (!$c) continue;
        if ($best === null || ($c['parent'] !== '' && $best['parent'] === '')) $best = $c;
    }
    return $best;
}

/** Pull "Key: value" lines out of a short description into a spec table. */
function parse_specs(string $short): array
{
    // Any block that closes ends a line, not just <br> and </p>. The short
    // description is edited in a contenteditable box now, and pressing Enter
    // there produces a <div> — which used to leave every spec strung onto one
    // line, so only the first was recognised.
    $text = preg_replace('~<br\s*/?>|</(?:p|div|li|h[1-6]|tr)\s*>~i', "\n", $short) ?? $short;
    $text = html_entity_decode(strip_tags($text), ENT_QUOTES, 'UTF-8');
    $specs = [];
    foreach (preg_split('/\r?\n/', $text) as $line) {
        $line = trim($line);
        if ($line === '') continue;
        if (preg_match('/^([A-Z][A-Za-z\/ ]{2,24}):\s*(.+)$/u', $line, $m)) {
            $specs[] = ['label' => trim($m[1]), 'value' => trim($m[2])];
        } elseif ($specs) {
            $specs[count($specs) - 1]['value'] .= ' ' . $line;
        }
    }
    return $specs;
}

function format_date(string $iso): string
{
    $ts = strtotime($iso);
    return $ts ? date('j F Y', $ts) : $iso;
}

function asset(string $path): string
{
    return '/' . ltrim($path, '/') . '?v=' . ASSET_VER;
}

/* --------------------------------------------------------- page content */

/** The stored value for a page field, or null when nothing is saved. */
function page_value(string $path, string $key): ?string
{
    static $pages = null;
    if ($pages === null) {
        $file  = ROOT_DIR . '/data/pages.php';
        $pages = is_file($file) ? (array) require $file : [];
    }
    $value = $pages[$path][$key] ?? null;
    return ($value === null || $value === '') ? null : (string) $value;
}

/**
 * A piece of editable copy for a page, escaped for output.
 *
 * The default passed in is the wording that ships in the template, so a page
 * reads correctly whether or not anything has been saved in the admin. Only
 * keys actually edited are stored.
 *
 * Escaping is the default so that admin-entered copy can never inject markup.
 * Use page_raw() for the handful of fields that are meant to carry HTML.
 *
 * ALREADY ESCAPED means: print it with <?= ?> and nothing else. The same goes
 * for every line page_lines() returns. Wrapping either in e() escapes twice,
 * and "Fuel & oil" reaches the visitor as the literal text "Fuel &amp; oil" —
 * which is what the home page's scrolling strip showed.
 */
function page_text(string $path, string $key, string $default = ''): string
{
    // the saved value and the shipped default are escaped the same way, so the
    // markup does not change shape depending on whether anything was edited
    return e(page_value($path, $key) ?? $default);
}

/** Editable copy that is allowed to contain HTML — headings, policy text. */
function page_raw(string $path, string $key, string $default = ''): string
{
    return page_value($path, $key) ?? $default;
}

/**
 * Editable copy split into lines, for lists of tags, checks and so on.
 * Every line comes back escaped, like page_text() — the fallback as well,
 * which was handed back raw.
 */
function page_lines(string $path, string $key, array $default = []): array
{
    $raw = page_text($path, $key, implode("\n", $default));
    $out = array_values(array_filter(array_map('trim', preg_split('/\r?\n/', $raw) ?: [])));
    return $out ?: array_map('e', $default);
}

/* ------------------------------------------------------------------- SEO */

const SITE_URL = 'https://argflex.co.uk';

/**
 * Is this the real shop, or a copy of it?
 *
 * A staging or preview host serves identical pages, so it must never be
 * indexed. Anything that is not the canonical host — a subdomain, an IP, a
 * temporary hosting address — is treated as a copy. localhost is a copy too,
 * which costs nothing and keeps the behaviour identical while developing.
 */
function is_live_host(): bool
{
    static $live = null;
    if ($live === null) {
        $here = strtolower(strtok((string) ($_SERVER['HTTP_HOST'] ?? ''), ':'));
        $real = strtolower((string) parse_url(SITE_URL, PHP_URL_HOST));
        $live = $here === '' || $here === $real || $here === 'www.' . $real;
    }
    return $live;
}

/** Send the noindex header on every page a copy of the site serves. */
function guard_copies(): void
{
    if (!is_live_host()) {
        header('X-Robots-Tag: noindex, nofollow, noarchive', true);
    }
}

/**
 * Repairs a meta description that was truncated mid-sentence.
 *
 * The descriptions in data/seo.php were generated by cutting the body text at
 * a length and bolting a stock closing sentence on, and three of them were cut
 * one word early: "…for use inside fuel tanks, where. A practical guide…".
 * That one is on the second-busiest page on the site by impressions, and its
 * click-through is the worst of the top ten — a sentence that dies on "where."
 * is what Google shows the searcher.
 *
 * Fixed here rather than in the file because deploy.sh copies data/ exactly
 * once and never again, so an edit there would never reach the server. Drops
 * the dangling word and the comma holding it; everything else is untouched.
 */
function tidy_description(string $text): string
{
    $words = 'where|which|that|who|whose|when|while|and|but|or|with|without|for|from|to|of|in|on'
           . '|at|by|as|is|are|was|were|be|been|the|a|an|its|their|this|these|such';
    $fixed = preg_replace('~(?:\s*,)?\s+(?:' . $words . ')\.(\s|$)~iu', '.$1', $text, 1);
    return single_length_wording($fixed === null ? $text : $fixed);
}

/**
 * "cut 1-1 m" is not a range.
 *
 * .data/write_seo_descriptions.php wrote every product's lengths as shortest
 * to longest, "cut 1-50 m", and never asked whether the two were the same.
 * The FILCLAIR hose is sold in one length only, so its description — the line
 * Google prints under the result, and what WhatsApp shows for a pasted link —
 * read "From £0.88/m ex VAT, cut 1-1 m."
 *
 * The generator no longer writes that, but what it already wrote is in
 * data/seo.php on the server, which no deploy replaces (see above), so the
 * stored sentence is put right as it is read. Only a range whose two ends are
 * the same number is touched, and it says no more than the stored one did:
 * the one length there is. "cut 1-50 m" and "25-50 m coils" pass through.
 */
function single_length_wording(string $text): string
{
    $same  = fn(array $m): bool => abs((float) $m[1] - (float) $m[2]) < 0.001;
    $num   = '(\d+(?:\.\d+)?)';
    $fixed = preg_replace_callback('~\bcut ' . $num . '-' . $num . ' m\b~u',
        fn(array $m) => $same($m) ? 'in ' . $m[1] . ' m lengths' : $m[0], $text);
    $fixed = preg_replace_callback('~\b' . $num . '-' . $num . ' m coils\b~u',
        fn(array $m) => $same($m) ? $m[1] . ' m coil' : $m[0], $fixed === null ? $text : $fixed);
    return $fixed === null ? $text : $fixed;
}

/**
 * "a", "a and b", "a, b and c" — an English list, not an imploded array.
 * Used where generated prose has to read like somebody wrote it.
 */
function natural_list(array $items, string $last = 'and'): string
{
    $items = array_values(array_filter(array_map('strval', $items), fn($s) => $s !== ''));
    if (!$items)             return '';
    if (count($items) === 1) return $items[0];
    $tail = array_pop($items);
    return implode(', ', $items) . ' ' . $last . ' ' . $tail;
}

/**
 * The path currently being served, normalised with a trailing slash.
 *
 * DECODED, because this is a lookup key: data/seo.php and the catalogue hold
 * slugs in both spellings and a key has to match either. Anything that has to
 * name the page back to a browser or a crawler wants current_path_served()
 * instead — see the note there.
 *
 * Repeated slashes are collapsed so /shop// is the same key as /shop/. It used
 * to be its own page, 200 and canonical to itself, which is a duplicate of the
 * real one with the stored title and robots directive silently lost.
 */
function current_path(): string
{
    $path = parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH) ?: '/';
    $path = rawurldecode($path);
    $path = preg_replace('#/{2,}#', '/', $path);
    if ($path !== '/' && !str_ends_with($path, '/')) $path .= '/';
    return $path;
}

/**
 * The path exactly as the server can serve it again — percent-encoding intact.
 *
 * current_path() decodes, which is right for a lookup and wrong for a link.
 * One product slug is stored percent-encoded (sandblast-hose-56-mm%c2%b3) and
 * the decoded spelling 404s, so a canonical built from the decoded path handed
 * Google an address that does not exist and the product could never be
 * indexed. Everything written into the page for somebody else to fetch uses
 * this one.
 */
function current_path_served(): string
{
    if (stored_address() !== '') return stored_address();

    $path = parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH) ?: '/';
    $path = preg_replace('#/{2,}#', '/', $path);
    if ($path !== '/' && !str_ends_with($path, '/')) $path .= '/';
    return $path;
}

/**
 * The address this page is stored under, when the one asked for spells its
 * percent-escapes in the other case (%C2%B3 for %c2%b3) — or '' when the
 * request is the stored spelling already, which is nearly always.
 *
 * Set by index.php. The two spellings are one address and both are served
 * (redirecting one to the other loops any client that normalises escapes),
 * so this is what keeps the page from naming a second spelling canonical.
 */
function stored_address(?string $set = null): string
{
    static $address = '';
    if ($set !== null) $address = $set;
    return $address;
}

/**
 * Title/description/canonical as the live WordPress site serves them.
 * Keeping these byte-identical is what stops the migration moving rankings.
 */
function live_seo(?string $path = null): array
{
    static $map = null;
    if ($map === null) {
        $file = ROOT_DIR . '/data/seo.php';
        $map  = is_file($file) ? require $file : [];
    }
    $path = $path ?? current_path();
    if (isset($map[$path])) return $map[$path];

    // percent-encoded slugs are stored decoded and vice versa — try both
    foreach ($map as $key => $entry) {
        if (rawurldecode($key) === $path) return $entry;
    }
    return [];
}

/**
 * Which page of a listing was actually served, after paginate() clamped it.
 *
 * One number for the request. Kept here rather than passed through set_page()
 * because the canonical is written by the header, which every listing includes
 * after it has paginated, and threading it through three templates to reach
 * one line of <head> would be three more places to forget.
 */
function paginated_page(?int $set = null): int
{
    static $page = 1;
    if ($set !== null) $page = max(1, $set);
    return $page;
}

function canonical_url(): string
{
    $seo  = live_seo();
    $here = SITE_URL . current_path_served();
    $base = $seo['canonical'] ?? $here;

    /* A canonical hands the page to the address it names, so naming an address
       that 404s throws the page away. That is not hypothetical: the canonical
       WordPress wrote for the sandblast hose spells the superscript raw, the
       slug on disk spells it percent-encoded, and only one of the two is a
       page. Same address in two spellings — compare them decoded, and when
       they are the same page, name the one being served. */
    if ($base !== $here && rawurldecode($base) === rawurldecode($here)) {
        $base = $here;
    }

    /* Page two of a listing is not a duplicate of page one: it holds
       different products, and pointing it at page one would tell a search
       engine to ignore everything only reachable there.

       The number is the one paginate() SERVED, not the one the address asked
       for. ?page=999 on a listing with one page serves page one, and used to
       name itself canonical while doing it. */
    $page = paginated_page();
    return $page > 1 ? $base . '?page=' . $page : $base;
}

/** Page state, filled in by each page before including the header. */
$GLOBALS['page'] = [
    'title'       => SITE_NAME,
    'description' => SITE_TAG,
    'crumbs'      => [],
    'body_class'  => '',
    'preload'     => null,
    'preload_srcset' => null,     // with preload_sizes, when the image has a srcset
    'preload_sizes'  => null,
    /* 29 pages emitted no robots meta at all, because data/seo.php only covers
       the addresses WordPress used to serve and everything built since — the
       23 size archives, /delivery/, /terms/ and four products — fell through
       to null. The directive is not what gets a page indexed; it is what lets
       Google use a full-size image and an untruncated snippet when it does.
       NO_INDEX_PATHS and any explicit value still override this. */
    'robots'      => 'index, follow, max-image-preview:large, max-snippet:-1, max-video-preview:-1',
    'image'       => null,
    'schema'      => [],
];

/**
 * Pages pass their own title and description; where the live site already
 * has one for this URL it wins, so nothing Google has indexed changes.
 * Anything the live site left blank keeps the value the page supplied.
 */
/**
 * Basket and account pages are not search landing pages. The live site serves
 * /checkout/ under the title "Cart" because WooCommerce redirects it, so
 * copying that across would be plainly wrong — these keep our own titles and
 * are marked noindex, which is what WooCommerce does by default anyway.
 */
const NO_INDEX_PATHS = ['/cart/', '/checkout/', '/wishlist/', '/compare/', '/my-account/', '/review/'];

function set_page(array $values): void
{
    $path = current_path();
    if (in_array($path, NO_INDEX_PATHS, true)) {
        $values['robots'] = $values['robots'] ?? 'noindex, follow';
        $GLOBALS['page']  = array_merge($GLOBALS['page'], $values);
        return;
    }

    $seo = live_seo();
    foreach (['title', 'description'] as $key) {
        if (!empty($seo[$key])) $values[$key] = $seo[$key];
    }
    if (!empty($values['description'])) {
        $values['description'] = tidy_description((string) $values['description']);
    }
    if (!empty($seo['robots']) && !isset($values['robots'])) {
        $values['robots'] = $seo['robots'];
    }
    if (!empty($seo['og_image']) && empty($values['image'])) {
        $values['image'] = $seo['og_image'];
    }
    $GLOBALS['page'] = array_merge($GLOBALS['page'], $values);
}

function page(string $key)
{
    return $GLOBALS['page'][$key] ?? null;
}

/**
 * JSON-LD blocks for the current page: the organisation, whatever the page
 * added, and a breadcrumb trail. Built in here rather than inline in the
 * header so its working variables cannot collide with the page's own.
 */
/**
 * The shop's address as schema.org wants it, taken apart from the one string
 * the admin edits.
 *
 * setting('address') is written as a person would write it — "Moor Hall
 * Garages, Unit 2 Romford Rd, Aveley, Rainham, South Ockendon RM15 4UU" — so
 * the postcode is found by its shape rather than its position, and what is
 * left is split into a street and a town. A UK postcode is the one part of a
 * British address that can be recognised without guessing; everything before
 * it is the street and the last thing before it is the locality. Note that
 * this one has no comma before the postcode, which is the commoner way to
 * write it and the case the first version of this got wrong.
 *
 * If it cannot be read, the parts are simply left out. schema.org accepts an
 * address with only what is known, and a wrong postcode is worse than none.
 */
function postal_address(): array
{
    return postal_address_parts((string) setting('address'));
}

/**
 * The map on the contact page.
 *
 * A URL the shop has typed in wins — a pin sometimes has to sit somewhere
 * other than where the postcode lands, an industrial unit especially. With
 * nothing typed in it is built from the shop's address, so the map follows the
 * address instead of being one more copy of it that nobody remembers to
 * change. The old default had the street percent-encoded inside a query
 * string, which is a copy no search for the street name would have found.
 */
function map_embed_url(): string
{
    $where = trim((string) setting('address'));
    $mine  = $where === '' ? ''
        : 'https://www.google.com/maps?q=' . rawurlencode($where) . '&z=16&hl=en&output=embed';

    $own = trim((string) setting('map_url'));
    if ($own === '') return $mine;

    /* A STORED URL OF OUR OWN SHAPE IS NOT A CHOICE, IT IS AN OLD ANSWER.
       The shipped default used to be this exact query with the street encoded
       into it, and a shop that has ever saved its settings has that string on
       file — so it would go on pointing at the old street however many times
       the address was corrected, and nobody would think to look in a URL. A
       map URL that is anything else — a place id, an embed from Google's own
       dialog, another provider — is a real decision and is left alone. */
    if ($mine !== '' && preg_match('~^https://www\.google\.com/maps\?q=[^&]*&z=\d+&hl=\w+&output=embed$~', $own)) {
        return $mine;
    }
    return $own;
}

/** The parsing on its own, so it can be checked against real addresses. */
function postal_address_parts(string $whole): array
{
    $parts = array_values(array_filter(array_map('trim', explode(',', trim($whole))), fn($p) => $p !== ''));

    $shape    = '[A-Z]{1,2}[0-9][A-Z0-9]?\s*[0-9][A-Z]{2}';
    $postcode = '';

    // A comma of its own: "…, London, E18 1AN"
    foreach ($parts as $i => $part) {
        if (preg_match('/^' . $shape . '$/i', $part)) {
            $postcode = $part;
            unset($parts[$i]);
            $parts = array_values($parts);
            break;
        }
    }

    // Or hanging off the end of the last piece: "…, London E18 1AN", which is
    // how most people write it.
    if ($postcode === '' && $parts) {
        $last = count($parts) - 1;
        if (preg_match('/^(.*?)[,\s]+(' . $shape . ')$/i', $parts[$last], $m)) {
            $postcode = $m[2];
            $parts[$last] = trim($m[1]);
            if ($parts[$last] === '') array_pop($parts);
        }
    }

    /* Normalised to the spaced form. The inward half of a UK postcode is
       always the last three characters, so "e181an" and "E18  1AN" both come
       out "E18 1AN" — which is what anyone comparing this against Companies
       House or a Business Profile will be comparing it with. */
    if ($postcode !== '') {
        $bare     = strtoupper(preg_replace('/\s+/', '', $postcode));
        $postcode = substr($bare, 0, -3) . ' ' . substr($bare, -3);
    }

    // What is left: the last piece is the town, the rest is the street.
    $locality = count($parts) > 1 ? array_pop($parts) : '';
    $street   = implode(', ', $parts);

    return array_filter([
        '@type'           => 'PostalAddress',
        'streetAddress'   => $street,
        'addressLocality' => $locality,
        'postalCode'      => $postcode,
        'addressCountry'  => 'GB',
    ], fn($v) => $v !== '');
}

/**
 * Who the company is on the public registers, for the Organization block:
 * the Companies House number and the VAT number from Settings -> General.
 *
 * The footer, /terms/ and /privacy/ print the two as soon as they are filled
 * in, and the markup said nothing: the one statement on the page that ties
 * this domain to a registered company was the one part of it a machine was
 * not told. Each is added only when its own box is filled, exactly as the
 * footer decides it, so the markup never names a number the page does not
 * show — and an empty box adds no key at all, not an empty one.
 *
 * The values are passed in rather than read here so that
 * .data/small_facts.php can ask what a filled box would add without writing
 * a setting to find out.
 *
 * Deliberately absent: "legalName" (Settings holds one name, and repeating
 * it as the legal one would be a guess about what Companies House has), and
 * "addressRegion" (the address is one line with no county of its own; see
 * postal_address_parts()).
 */
function organization_registration(string $companyNumber, string $vatNumber): array
{
    $companyNumber = trim($companyNumber);
    $vatNumber     = trim($vatNumber);

    $known = [];
    if ($vatNumber !== '') $known['vatID'] = $vatNumber;
    if ($companyNumber !== '') {
        $known['identifier'] = [
            '@type'      => 'PropertyValue',
            'propertyID' => 'Companies House',
            'name'       => 'Company number',
            'value'      => $companyNumber,
        ];
    }
    return $known;
}

/**
 * The Organization block every page carries, for the two register numbers
 * it is handed.
 *
 * A function of its own, taking the numbers as arguments, for one reason:
 * both boxes are empty in the repository's copy of Settings, so no page
 * here can show whether a filled one reaches the markup. The check used to
 * look for the text of the organization_registration() call in this file,
 * which a call whose result is thrown away satisfies just as well. Now
 * .data/small_facts.php asks for this block with made-up numbers and the
 * check looks inside it, and compares every page's block with what this
 * same function builds from the settings.
 */
function organization_block(string $companyNumber, string $vatNumber): array
{
    return [
        '@context'  => 'https://schema.org',
        '@type'     => 'Organization',
        '@id'       => SITE_URL . '/#organization',
        'name'      => SITE_NAME,
        'url'       => SITE_URL . '/',
        'logo'      => SITE_URL . '/assets/img/site/logo.png',
        'telephone' => SITE_PHONE,
        'email'     => SITE_EMAIL,
        /* ONE ADDRESS, FROM THE ONE PLACE IT IS EDITED.
           The street, town and postcode were literals here while the footer,
           the contact page and the order emails read setting('address') — so
           they could never agree, and changing the address in the admin left
           this frozen for ever. It did: the pages say George Lane and the
           footer says somewhere else entirely. Google reads this block to
           decide who the site belongs to, and a shop whose own pages disagree
           about where it is gets no help from it. */
        'address'   => postal_address(),
    ] + organization_registration($companyNumber, $vatNumber);
}

function page_schema_blocks(): array
{
    $blocks = [organization_block((string) setting('company_number'), (string) setting('vat_number'))];
    /* The same list the footer prints, so the two cannot disagree. A wa.me
       link is a way to send a message, not a profile of the business, and is
       left out; with nothing left there is no "sameAs" at all. */
    $profiles = [];
    foreach (social_links() as [$profileName, $profileUrl]) {
        $profileHost = strtolower((string) parse_url($profileUrl, PHP_URL_HOST));
        if (in_array($profileHost, ['wa.me', 'api.whatsapp.com'], true)) continue;
        $profiles[] = $profileUrl;
    }
    if ($profiles) $blocks[0]['sameAs'] = array_values(array_unique($profiles));

    foreach (page('schema') ?: [] as $extra) {
        $blocks[] = $extra;
    }

    if (page('crumbs')) {
        /* Google wants a URL on every step but the last, which may go without
           because it IS the page. The size listings print "Shop > Inner
           Diameter > 10mm", and "Inner Diameter" is a label with no page
           behind it — /inner-diameter/ is a 404 — so it went out as a
           ListItem with no "item" and all 23 were reported invalid. A step
           with nowhere to go stays in the visible trail and is left out of
           this one; the positions are counted from what is actually sent. */
        $trail  = [['@type' => 'ListItem', 'position' => 1, 'name' => 'Home', 'item' => SITE_URL . '/']];
        $crumbs = array_values((array) page('crumbs'));
        $final  = count($crumbs) - 1;
        foreach ($crumbs as $index => $crumb) {
            if (empty($crumb['url']) && $index !== $final) continue;
            $entry = ['@type' => 'ListItem', 'position' => count($trail) + 1, 'name' => $crumb['label']];
            if (!empty($crumb['url'])) $entry['item'] = SITE_URL . $crumb['url'];
            $trail[] = $entry;
        }
        $blocks[] = ['@context' => 'https://schema.org', '@type' => 'BreadcrumbList', 'itemListElement' => $trail];
    }

    return $blocks;
}

/**
 * An image of this site as an absolute https address, or '' when there is no
 * such file.
 *
 * Takes what a page or data/seo.php holds — "assets/img/x.webp", "/assets/…",
 * or the whole https://argflex.co.uk/… address, with or without ?v= — and
 * answers only for a file that is on disk under this document root. An
 * address on another host cannot be vouched for from here and is refused the
 * same way: a share picture is either one of ours or the fallback.
 */
function own_image_url(?string $image): string
{
    $image = trim((string) $image);
    if ($image === '') return '';

    $host = parse_url($image, PHP_URL_HOST);
    if ($host !== null && $host !== false) {
        $real = strtolower((string) parse_url(SITE_URL, PHP_URL_HOST));
        if (!in_array(strtolower((string) $host), [$real, 'www.' . $real], true)) return '';
    }
    $path = (string) parse_url($image, PHP_URL_PATH);
    $path = '/' . ltrim($path, '/');
    if (str_contains($path, '..')) return '';

    $file = ROOT_DIR . rawurldecode($path);
    if (!is_file($file)) return '';

    $query = (string) parse_url($image, PHP_URL_QUERY);
    return SITE_URL . $path . ($query !== '' ? '?' . $query : '');
}

/**
 * The og:image for the current page, falling back to the site hero.
 *
 * The fallback used to be for a page that named NO image. Four pages named
 * one that had stopped existing: data/seo.php carries the og:image WordPress
 * served, the live copy of that file still says /wp-content/uploads/…, and
 * the home page, About, Contacts and the blog index — the four that set no
 * picture of their own — went on offering a 404 as their share preview.
 * .data/fix_og_images.php repaired the copy of the data in the repository,
 * which is the one copy a deploy never uploads.
 *
 * So the template stops trusting the address: a picture that is not a file
 * here is not offered, whatever the data says.
 */
function page_og_image(): string
{
    // Versioned like the tag on the page: a social network caches the picture
    // it fetched the first time, and this is the file that was re-encoded.
    return own_image_url((string) page('image'))
        ?: SITE_URL . img_src('assets/img/site/hero-1.webp');
}

/**
 * The shop's profiles on other sites: [[name, url], …], as set under
 * Settings, minus anything that is not a profile.
 *
 * The settings shipped with https://www.facebook.com/ and
 * https://www.instagram.com/ as placeholders and the footer printed them, so
 * every page of the shop linked two icons to the networks' own front pages.
 * An address with nothing after the host names nobody. It is treated as the
 * blank it is: no icon, and no "sameAs" claiming that Facebook itself is
 * this business.
 */
function social_links(): array
{
    $links = [];
    for ($slot = 1; $slot <= 4; $slot++) {
        $label = trim((string) setting('soc' . $slot . '_name'));
        $url   = trim((string) setting('soc' . $slot . '_url'));
        if ($label === '' || !is_profile_url($url)) continue;
        $links[] = [$label, $url];
    }
    return $links;
}

/** An http(s) address that goes somewhere past the host's front page. */
function is_profile_url(string $url): bool
{
    $parts = parse_url($url);
    if (!is_array($parts) || empty($parts['host'])) return false;
    if (!in_array(strtolower((string) ($parts['scheme'] ?? '')), ['http', 'https'], true)) return false;

    return trim((string) ($parts['path'] ?? ''), '/') !== ''
        || (string) ($parts['query'] ?? '') !== '';
}
