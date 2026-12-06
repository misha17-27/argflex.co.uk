<?php
/**
 * Money, tax, delivery, payment and email behaviour.
 *
 * Everything here reads from settings(), so the admin panel drives it:
 * change the currency, the tax rate or a delivery zone and the catalogue,
 * the cart, the checkout and the order emails all follow together.
 */
declare(strict_types=1);

/** Countries the shop can sell and deliver to. */
const COUNTRIES = [
    'GB' => 'United Kingdom (UK)',
    'IE' => 'Ireland',
    'FR' => 'France',
    'DE' => 'Germany',
    'NL' => 'Netherlands',
    'BE' => 'Belgium',
    'LU' => 'Luxembourg',
    'ES' => 'Spain',
    'PT' => 'Portugal',
    'IT' => 'Italy',
    'AT' => 'Austria',
    'CH' => 'Switzerland',
    'DK' => 'Denmark',
    'SE' => 'Sweden',
    'NO' => 'Norway',
    'FI' => 'Finland',
    'IS' => 'Iceland',
    'PL' => 'Poland',
    'CZ' => 'Czechia',
    'SK' => 'Slovakia',
    'HU' => 'Hungary',
    'SI' => 'Slovenia',
    'HR' => 'Croatia',
    'RO' => 'Romania',
    'BG' => 'Bulgaria',
    'GR' => 'Greece',
    'CY' => 'Cyprus',
    'MT' => 'Malta',
    'EE' => 'Estonia',
    'LV' => 'Latvia',
    'LT' => 'Lithuania',
    'RS' => 'Serbia',
    'BA' => 'Bosnia and Herzegovina',
    'MK' => 'North Macedonia',
    'AL' => 'Albania',
    'ME' => 'Montenegro',
    'MD' => 'Moldova',
    'UA' => 'Ukraine',
    'BY' => 'Belarus',
    'RU' => 'Russia',
    'TR' => 'Turkey',
    'GE' => 'Georgia',
    'AM' => 'Armenia',
    'AZ' => 'Azerbaijan',
    'KZ' => 'Kazakhstan',
    'UZ' => 'Uzbekistan',
    'IL' => 'Israel',
    'AE' => 'United Arab Emirates',
    'SA' => 'Saudi Arabia',
    'QA' => 'Qatar',
    'KW' => 'Kuwait',
    'OM' => 'Oman',
    'BH' => 'Bahrain',
    'EG' => 'Egypt',
    'MA' => 'Morocco',
    'TN' => 'Tunisia',
    'DZ' => 'Algeria',
    'ZA' => 'South Africa',
    'NG' => 'Nigeria',
    'KE' => 'Kenya',
    'US' => 'United States (US)',
    'CA' => 'Canada',
    'MX' => 'Mexico',
    'BR' => 'Brazil',
    'AR' => 'Argentina',
    'CL' => 'Chile',
    'AU' => 'Australia',
    'NZ' => 'New Zealand',
    'IN' => 'India',
    'PK' => 'Pakistan',
    'CN' => 'China',
    'HK' => 'Hong Kong',
    'JP' => 'Japan',
    'KR' => 'South Korea',
    'SG' => 'Singapore',
    'MY' => 'Malaysia',
    'TH' => 'Thailand',
    'VN' => 'Vietnam',
    'ID' => 'Indonesia',
    'PH' => 'Philippines',
];

/** The list of country codes making up mainland Europe, for the default zone. */
const EUROPE = ['IE','FR','DE','NL','BE','LU','ES','PT','IT','AT','DK','SE','FI','PL','CZ','SK',
                'HU','SI','HR','RO','BG','GR','EE','LV','LT'];

/* ------------------------------------------------------------- currency */

/** Currencies offered in the admin, code => [name, symbol]. */
const CURRENCIES = [
    'GBP' => ['Pound sterling', '£'],
    'EUR' => ['Euro', '€'],
    'USD' => ['US dollar', '$'],
    'CHF' => ['Swiss franc', 'CHF'],
    'PLN' => ['Polish złoty', 'zł'],
    'SEK' => ['Swedish krona', 'kr'],
    'NOK' => ['Norwegian krone', 'kr'],
    'DKK' => ['Danish krone', 'kr'],
    'TRY' => ['Turkish lira', '₺'],
    'AZN' => ['Azerbaijani manat', '₼'],
    'AED' => ['UAE dirham', 'د.إ'],
    'CAD' => ['Canadian dollar', '$'],
    'AUD' => ['Australian dollar', '$'],
];

const CURRENCY_POSITIONS = [
    'left'        => 'Left (£10.00)',
    'right'       => 'Right (10.00£)',
    'left_space'  => 'Left with a space (£ 10.00)',
    'right_space' => 'Right with a space (10.00 £)',
];

function currency_symbol(): string
{
    return CURRENCIES[(string) setting('currency')][1] ?? '£';
}

/**
 * Pence to a display price.
 *
 * Prices are stored as whole pence so nothing rounds badly; only the way
 * they are printed is configurable.
 */
function money(int $pence): string
{
    static $c = null;
    if ($c === null) {
        $s = settings();
        $c = [
            'sym'  => currency_symbol(),
            'pos'  => (string) $s['currency_pos'],
            'dec'  => max(0, min(4, (int) $s['decimals'])),
            'dsep' => (string) $s['decimal_sep'],
            'tsep' => (string) $s['thousand_sep'],
        ];
    }
    $n = number_format($pence / 100, $c['dec'], $c['dsep'], $c['tsep']);
    return match ($c['pos']) {
        'right'       => $n . $c['sym'],
        'left_space'  => $c['sym'] . ' ' . $n,
        'right_space' => $n . ' ' . $c['sym'],
        default       => $c['sym'] . $n,
    };
}

/* ------------------------------------------------------------------ tax */

function tax_enabled(): bool { return (bool) setting('enable_taxes'); }
function tax_rate(): float   { return tax_enabled() ? (float) setting('vat_rate') : 0.0; }
function tax_label(): string { return (string) setting('tax_label') ?: 'VAT'; }

/**
 * The tax that applies to a customer in a given country.
 *
 * The shop-wide rate is the default and what the catalogue quotes. A rule
 * naming that country wins; a rule naming no country at all is the catch-all
 * for everywhere the earlier rules did not mention — that is how "zero-rated
 * outside the UK" is expressed without listing every other country on earth.
 */
function tax_for(string $country = ''): array
{
    $base = ['rate' => tax_rate(), 'label' => tax_label(), 'note' => ''];
    if (!tax_enabled()) return ['rate' => 0.0, 'label' => tax_label(), 'note' => ''];

    $want  = strtoupper($country !== '' ? $country : (string) setting('default_country'));
    $catch = null;

    foreach ((array) setting('tax_rates') as $rule) {
        if (empty($rule['enabled'])) continue;
        $list = array_map('strtoupper', (array) ($rule['countries'] ?? []));
        if (!$list) { $catch = $catch ?? $rule; continue; }
        if (in_array($want, $list, true)) {
            return ['rate'  => max(0.0, (float) $rule['rate']),
                    'label' => trim((string) $rule['label']) ?: tax_label(),
                    'note'  => (string) ($rule['note'] ?? '')];
        }
    }

    // the shop's own country always keeps the standard rate; a catch-all is
    // meant for everywhere else, not for home
    $home = strtoupper((string) setting('store_country'));
    if ($catch && $want !== $home) {
        return ['rate'  => max(0.0, (float) $catch['rate']),
                'label' => trim((string) $catch['label']) ?: tax_label(),
                'note'  => (string) ($catch['note'] ?? '')];
    }
    return $base;
}

/** Tax due on a net amount, in pence, at the shop's default rate. */
function tax_on(int $net): int
{
    return (int) round($net * tax_rate() / 100);
}

/** Tax due on a net amount for a customer in a given country. */
function tax_on_for(int $net, string $country): int
{
    return (int) round($net * tax_for($country)['rate'] / 100);
}

/**
 * The name of the tax where a SENTENCE names it: "Prices shown exclude VAT."
 *
 * tax_label() is the heading of a money row — "Tax at 20%" on the basket, the
 * invoice and the order e-mail — and it stays whatever Settings -> Tax holds,
 * because those rows are the shop's accounting and the stored orders carry
 * the label they were placed under. The live shop holds "Tax" there, which is
 * WooCommerce's placeholder rather than anybody's choice, and in a sentence
 * it read as a typo: the footer of every page said "Prices shown exclude
 * Tax." A shop in the UK that has left the generic word in place means VAT,
 * so the sentences say VAT. A label somebody actually chose ("GST", "IVA")
 * is used as it stands.
 */
function tax_word(): string
{
    $label = trim(tax_label());
    $home  = strtoupper((string) setting('store_country'));
    return (strcasecmp($label, 'tax') === 0 && ($home === 'GB' || $home === '')) ? 'VAT' : $label;
}

/**
 * One spelling for "this price has no VAT in it": ex VAT.
 *
 * The note beside every price is a SETTING, and the shop's stored copy of it
 * is "Exl vat" — the misspelling came across from the WordPress site with
 * everything else and was then printed beside the price on every product
 * page, in the table heading, on every card and in the quick view. Correcting
 * the default in inc/config.php does not reach a shop that is already
 * running: storage/settings.php holds its own copy and shadows the default,
 * and neither storage/ nor data/ travels with a deploy.
 *
 * So the spelling is put right where the value is READ. Only a note that says
 * exactly this and nothing else is rewritten — "Exl vat", "Exl. VAT", "excl
 * vat", "ex. vat", "Excluding VAT", "exclude Tax" in any case. Anything the
 * shopkeeper has written beyond that ("+ VAT", "incl. VAT", "trade price") is
 * theirs and is returned untouched.
 */
function price_note_wording(string $note): string
{
    $note = trim((string) preg_replace('/\s+/', ' ', $note));
    if (!preg_match('~^(?:ex|exl|exc|excl|exclude|excludes|excluding|exclusive)\.?(?: of)? ?(vat|tax)\.?$~i',
                    $note, $m)) {
        return $note;
    }
    return 'ex ' . (strcasecmp($m[1], 'vat') === 0 ? 'VAT' : tax_word());
}

/**
 * "ex VAT" for the catalogue, or nothing when tax is switched off.
 *
 * THE single place the stored note is read: the price line, its data-suffix
 * (which site.js rebuilds the line from), the "Price (…)" table heading, the
 * cards, the quick view, the basket subtotal and the terms all come here.
 */
function price_suffix(): string
{
    return tax_enabled() ? price_note_wording((string) setting('price_suffix')) : '';
}

/* ------------------------------------------------------------- delivery */

const SHIPPING_TYPES = [
    'flat'   => 'Flat rate',
    'free'   => 'Free delivery',
    'pickup' => 'Collection in person',
    'quote'  => 'Quoted after ordering',
];

/** Shipping classes, by name. A product names one; a zone method can charge extra for it. */
function shipping_classes(): array
{
    $names = array_map('trim', (array) setting('shipping_classes'));
    return array_values(array_unique(array_filter($names)));
}

/**
 * The delivery zone, presented the way the rest of the site expects it.
 *
 * The rules themselves live in data/shipping.php and are applied by
 * inc/shipping.php. This is the shop-window version — one zone, its eight
 * rates — kept so the footer, the admin summary and the settings screen can
 * describe delivery without knowing how a basket is split.
 */
function shipping_zones(): array
{
    $cfg   = shipping_config();
    $rates = [];
    foreach ((array) ($cfg['rates'] ?? []) as $r) {
        $rates[] = [
            'type'       => 'flat',
            'title'      => (string) $r['title'],
            'cost'       => (int) $r['cost'],
            'min_amount' => 0,
            'estimate'   => '',
            'enabled'    => true,
        ];
    }
    return [[
        'name'      => (string) ($cfg['zone']['name'] ?? 'UK'),
        'countries' => (array) ($cfg['zone']['countries'] ?? ['GB']),
        'methods'   => $rates,
    ]];
}

/**
 * The zone a country falls in, or an empty one.
 *
 * There is exactly one zone and it covers the United Kingdom. Anywhere else
 * has no methods at all, which is what stops the checkout: the live shop
 * sells worldwide and ships only to GB, and a customer outside it reaches
 * the last step and is told there is nothing available.
 */
function shipping_zone(string $country = ''): array
{
    $want = strtoupper($country !== '' ? $country : (string) setting('default_country'));
    foreach (shipping_zones() as $zone) {
        $list = array_map('strtoupper', (array) ($zone['countries'] ?? []));
        if (in_array($want, $list, true)) return $zone;
    }
    return ['name' => '', 'countries' => [], 'methods' => []];
}

/**
 * The shipping classes a basket carries.
 *
 * Two variations of the oxygen hose name one; nothing else does, and no rate
 * charges for one, so this changes no price today. It is kept because the
 * data is real and the order archive refers to it.
 */
function basket_classes(array $items): array
{
    $classes = [];
    foreach ($items as $item) {
        $class = trim((string) ($item['shipping_class'] ?? ''));
        if ($class === '') {
            $p = find_product((string) ($item['slug'] ?? ''), true);
            $class = trim((string) (product_defaults($p ?? [])['shipping_class'] ?? ''));
        }
        if ($class !== '') $classes[$class] = true;
    }
    return array_keys($classes);
}

/** The countries the checkout offers, following the shipping settings. */
function delivery_countries(): array
{
    $mode = (string) setting('ship_to');
    if ($mode === 'none') return [];

    $codes = $mode === 'selected'
        ? (array) setting('ship_countries')
        : ((string) setting('sell_to') === 'selected' ? (array) setting('sell_countries') : []);

    if (!$codes) return COUNTRIES;

    $out = [];
    foreach ($codes as $code) {
        $code = strtoupper((string) $code);
        if (isset(COUNTRIES[$code])) $out[$code] = COUNTRIES[$code];
    }
    return $out ?: COUNTRIES;
}

/* ------------------------------------------------------------- payments */

/** Payment methods, in the order the admin put them. */
function payment_methods(bool $enabledOnly = true): array
{
    $rows = (array) setting('payment_methods');
    if ($enabledOnly) $rows = array_filter($rows, fn($m) => !empty($m['enabled']));
    return array_values($rows);
}

function find_payment_method(string $id): ?array
{
    foreach (payment_methods(false) as $m) {
        if (($m['id'] ?? '') === $id) return $m;
    }
    return null;
}

/** The method a checkout should default to. */
function default_payment_method(): array
{
    // What can actually take money, not what somebody once switched on.
    $rows = usable_payment_methods();
    return $rows[0] ?? ['id' => '', 'title' => 'Proforma invoice', 'description' => '', 'instructions' => ''];
}

/* ------------------------------------------------------------- products */

/** Everything a product record carries beyond what the importer produced. */
const PRODUCT_EXTRAS = [
    'sale_min'          => 0,       // pence; 0 means not on sale
    'sale_max'          => 0,
    'sale_from'         => '',      // Y-m-d, blank for no start
    'sale_to'           => '',      // Y-m-d, blank for no end
    'manage_stock'      => false,
    'stock_qty'         => 0,
    'backorders'        => 'no',    // no | notify | yes
    'low_stock'         => 0,       // 0 falls back to the shop-wide figure
    'sold_individually' => false,
    'weight'            => '',
    'length'            => '',
    'width'             => '',
    'height'            => '',
    'shipping_class'    => '',
    // A delivery price of its own, band by band, keyed by rate id. Empty
    // means the common table in data/shipping.php applies.
    'delivery'          => [],
    /* Products that are the same model in a different bore, listed separately.
       The live shop sells thirteen "Oil resistant hose SAE J30 R6 (Xmm)" as
       thirteen products, and each of those URLs is indexed — so they cannot be
       merged into one variable product without throwing away thirteen ranking
       pages. Instead they name a family here, and each one offers the whole
       family's bores: its own in the page, its siblings' as a link. A shared
       slug, blank for a product that stands alone. */
    'family'            => '',
    'upsells'           => [],
    'crosssells'        => [],
    'purchase_note'     => '',
    'menu_order'        => 0,
    'virtual'           => false,
];

const BACKORDER_MODES = [
    'no'     => 'Do not allow',
    'notify' => 'Allow, but tell the customer',
    'yes'    => 'Allow',
];

const STOCK_DISPLAY = [
    'always' => 'Always show how many are left',
    'low'    => 'Only when stock is low',
    'never'  => 'Never show a number',
];

/** Fill in anything an older record is missing, so views can read it freely. */
function product_defaults(array $p): array
{
    return $p + PRODUCT_EXTRAS;
}

/** Is this product's sale price live today? */
function on_sale(array $p): bool
{
    $p = product_defaults($p);
    if ((int) $p['sale_min'] <= 0) return false;

    $today = date('Y-m-d');
    if ($p['sale_from'] !== '' && $today < $p['sale_from']) return false;
    if ($p['sale_to']   !== '' && $today > $p['sale_to'])   return false;
    return true;
}

/** What a product costs today: the sale price when one is running. */
function effective_min(array $p): int
{
    return on_sale($p) ? (int) product_defaults($p)['sale_min'] : (int) $p['price_min'];
}

function effective_max(array $p): int
{
    return on_sale($p) ? (int) product_defaults($p)['sale_max'] : (int) $p['price_max'];
}

/** What one variant costs today. */
function variant_price(array $v, array $p): int
{
    $sale = (int) ($v['sale'] ?? 0);
    return ($sale > 0 && on_sale($p)) ? $sale : (int) $v['price'];
}

/** How much off, as a percentage, for the sale badge. */
function sale_percent(array $p): int
{
    if (!on_sale($p) || (int) $p['price_min'] <= 0) return 0;
    return (int) round((1 - effective_min($p) / (int) $p['price_min']) * 100);
}

/**
 * What the shop can say about this product's stock.
 *
 * Returns state (in | low | backorder | out), how many are left when that is
 * being shown, and the words to print.
 */
function stock_state(array $p): array
{
    $p = product_defaults($p);

    /* A product sold in options has no availability of its own. What is on
       the shelf is what its options say is on the shelf, and nothing else:
       every length sold out means the product is sold out, however the
       product's own flag reads.

       It used to read that flag instead, so a hose whose every length was
       marked Out of stock went on saying "In stock" on its page, its card
       and its popup — and the flag that said otherwise was in a different
       box on a different card of the editor, which is exactly the arrangement
       that let the two drift apart. There is now only one place to set it.

       with_variant() drops 'variants' from what it returns, so an option
       asked about its own stock comes back here down the plain path rather
       than folding all the options together again. */
    if (!empty($p['variants']) && ($fromOptions = variants_stock($p))) {
        return $fromOptions;
    }

    $out = ($p['stock'] ?? 'instock') === 'outofstock';

    /* Nothing to buy means nothing to be in stock of. Eight products carry no
       price and are quoted on request; saying "In stock" beside "Price on
       request" reads as a contradiction, and promises availability nobody
       has checked.

       After the out-of-stock flag, not before it: a quoted product that is
       genuinely unavailable should still say so, and putting this first made
       it claim to be orderable. */
    if (!$out && empty($p['purchasable'])) {
        return ['state' => 'preorder', 'qty' => null, 'label' => 'Preorder'];
    }

    if (!$p['manage_stock']) {
        return $out
            ? ['state' => 'out', 'qty' => null, 'label' => 'Out of stock']
            : ['state' => 'in',  'qty' => null, 'label' => 'In stock'];
    }

    $qty  = (int) $p['stock_qty'];
    $low  = (int) ($p['low_stock'] ?: setting('low_stock_qty'));
    $show = (string) setting('stock_display');

    if ($qty <= 0) {
        if ($p['backorders'] === 'no' || $out) {
            return ['state' => 'out', 'qty' => 0, 'label' => 'Out of stock'];
        }
        return ['state' => 'backorder', 'qty' => 0,
                'label' => $p['backorders'] === 'notify' ? 'Available on backorder' : 'In stock'];
    }

    $isLow  = $qty <= $low;
    $number = $show === 'always' || ($show === 'low' && $isLow);

    return [
        'state' => $isLow ? 'low' : 'in',
        'qty'   => $qty,
        'label' => $number ? ($qty . ' in stock') : 'In stock',
    ];
}

/**
 * The availability of a product sold in options, taken from the options.
 *
 * Returns null when there is nothing usable to read — no options, or options
 * that carry no stock fields at all, which is what a CSV import leaves behind
 * — and stock_state() then falls back to the product's own flag.
 *
 * Nothing here invents a number. One option left says exactly what that option
 * says, count included; several say only that the shop has some, because "3
 * left" read off one length is a promise about a length nobody chose yet.
 */
function variants_stock(array $p): ?array
{
    $live  = [];
    $heard = 0;
    foreach ((array) ($p['variants'] ?? []) as $v) {
        if (!is_array($v) || !$v) continue;
        $heard++;
        /* Every option is asked, including one carrying no stock fields at
           all — the CSV import builds them that way. with_variant() overlays
           only the keys an option actually has, so such an option answers
           with the product's own flag, which is the right fallback.

           Skipping them was worse than useless: a product with two annotated
           options both sold out and sixteen bare ones was declared out of
           stock on the evidence of two, and the other sixteen were never
           asked. */
        $state = stock_state(with_variant($p, $v));
        if ($state['state'] !== 'out') $live[] = $state;
    }
    if (!$heard) return null;                      // no options worth reading

    if (!$live) return ['state' => 'out', 'qty' => null, 'label' => 'Out of stock'];
    if (count($live) === 1) return $live[0];       // one option left: its own words

    /* Several are available. The weakest of them decides only when they all
       agree — every option on backorder is a shop with none of it in the
       building, and saying "In stock" there would be a straight untruth. */
    $states = array_unique(array_column($live, 'state'));
    if (count($states) === 1 && in_array($states[0], ['backorder', 'preorder'], true)) {
        return ['state' => $states[0], 'qty' => null, 'label' => $live[0]['label']];
    }
    return ['state' => 'in', 'qty' => null, 'label' => 'In stock'];
}

/**
 * The same answer, in the vocabulary Google reads.
 *
 * The product page used to write InStock into its structured data whatever
 * the shop actually held, so a sold-out hose told Search and Merchant Center
 * it was on the shelf — the same untruth as the page itself, but the one that
 * ends in a shopper clicking an ad for something nobody can send them.
 */
function stock_schema(array $p): string
{
    switch (stock_state($p)['state']) {
        case 'out':       return 'https://schema.org/OutOfStock';
        case 'backorder': return 'https://schema.org/BackOrder';
        case 'preorder':  return 'https://schema.org/PreOrder';
        default:          return 'https://schema.org/InStock';
    }
}

/* ------------------------------------------- what one option really is */

/**
 * How many metres of hose one option is, and what the shop calls that length.
 *
 * Read from the Length attribute and from nothing else: "50m" is 50, "0.5m"
 * is a half, and an option that names no length answers 0 — which every
 * caller takes to mean "say nothing about metres", never "assume one".
 * Pass no option for a product sold without any; a length it carries as a
 * fixed, single-valued attribute then counts as its own.
 *
 * @return array{metres: float, length: string}
 */
function option_length(array $p, ?array $option = null): array
{
    $none = ['metres' => 0.0, 'length' => ''];

    foreach ((array) ($p['attrs'] ?? []) as $attr) {
        if (stripos((string) $attr['name'], 'length') === false) continue;

        $terms = (array) ($attr['terms'] ?? []);
        $slug  = $option !== null ? (string) ($option['attrs'][$attr['name']] ?? '') : '';
        // not one of the choices: a fixed length is every option's length
        if ($slug === '' && empty($attr['variation']) && count($terms) === 1) {
            $slug = (string) $terms[0]['slug'];
        }
        foreach ($terms as $lengthTerm) {
            // An imported option stores the term's slug ("0-5m"), one added in
            // the admin its name ("0.5m"): either names the same length.
            if (strcasecmp((string) $lengthTerm['slug'], $slug) !== 0
                && strcasecmp(trim((string) $lengthTerm['name']), trim($slug)) !== 0) continue;
            $written = trim((string) $lengthTerm['name']);
            if (preg_match('~^(\d+(?:\.\d+)?)\s*m$~i', $written, $found) && (float) $found[1] > 0) {
                return ['metres' => (float) $found[1], 'length' => $written];
            }
        }
        return $none;
    }
    return $none;
}

/** "per metre" for one metre, "for a 50m length" for anything else, '' for neither. */
function option_per_words(array $length): string
{
    if ((float) $length['metres'] === 1.0) return 'per metre';
    return $length['length'] !== '' ? 'for a ' . $length['length'] . ' length' : '';
}

/**
 * Everything this product can be bought as today, one row per priced option.
 *
 * The product page's headline, its structured data and the quick-view popup
 * all describe the same set of things, and each used to work it out its own
 * way from price_min and price_max — two figures that say what the cheapest
 * and dearest options cost and nothing at all about what they ARE. That is
 * how "£2.04 – £96.52 Per metre" came to be printed over a hose whose £96.52
 * is a fifty-metre coil.
 *
 * A product sold without options is one row. An option with no price is not
 * for sale and is left out.
 *
 * @return list<array{label: string, pence: int, was: int, metres: float,
 *                    length: string, sku: string, availability: string}>
 */
function product_offer_rows(array $p): array
{
    $rows = [];

    if (!empty($p['variants'])) {
        foreach ((array) $p['variants'] as $option) {
            $pence = variant_price($option, $p);
            if ($pence <= 0) continue;
            $rows[] = [
                'key'   => (string) ($option['key'] ?? ''),
                'label' => (string) ($option['label'] ?? ''),
                'pence' => $pence,
                'was'   => $pence < (int) $option['price'] ? (int) $option['price'] : 0,
                'sku'   => trim((string) ($option['sku'] ?? '')),
                'availability' => stock_schema(with_variant($p, $option)),
            ] + option_length($p, $option);
        }
        return $rows;
    }

    if ((int) ($p['price_min'] ?? 0) <= 0) return [];
    $pence = effective_min($p);
    if ($pence <= 0) return [];
    return [[
        'key'   => '',
        'label' => '',
        'pence' => $pence,
        'was'   => $pence < (int) $p['price_min'] ? (int) $p['price_min'] : 0,
        'sku'   => '',
        'availability' => stock_schema($p),
    ] + option_length($p)];
}

/**
 * The offers of a product, as schema.org Offer objects for its JSON-LD.
 *
 * ONE OFFER PER OPTION, NOT A RANGE. This was a single AggregateOffer with
 * lowPrice 2.04 and highPrice 96.52 — a one-metre price and a fifty-metre
 * coil presented as the span of one price. Google's documentation keeps
 * AggregateOffer for one product sold by several merchants and asks for Offer
 * on a shop's own page, so each option is now stated as what it is: its own
 * price, its own name, its own availability. A length that is sold out says
 * OutOfStock while the one beside it says InStock.
 *
 * THE PRICES ARE NET AND SAY SO. The catalogue is priced excluding VAT and
 * the checkout adds it to the goods (price_order() in inc/order-form.php), so
 * a UK visitor pays more than the figure printed here. valueAddedTaxIncluded
 * is therefore false whenever the shop charges tax, and absent when it does
 * not. Nothing here grosses the price up: the page shows the net figure, and
 * markup quoting a different number from the page is the worse fault.
 *
 * referenceQuantity is the hose in the option — 50 MTR for a fifty-metre
 * length — against a base of one metre, which is how Google derives a price
 * per metre. It is given only when the option's own Length attribute states
 * the metres; nothing is inferred from a weight or a name.
 *
 * shippingDetails IS WHAT THIS OPTION ALONE COSTS TO SEND — see
 * offer_shipping_schema(). Carriage is priced on the metres in the whole
 * basket, so no figure is true of every basket; but Google asks what it costs
 * to buy THIS item, and that the checkout can answer exactly, through the same
 * shipping_quote() it charges with. One entry per speed on offer.
 *
 * hasMerchantReturnPolicy follows the returns page as the owner read it on
 * 04.12.2026: a whole coil, as it left the factory, may go back within 30 days
 * at the customer's cost; a length cut from the coil cannot, unless faulty.
 * See offer_return_schema().
 *
 * @return list<array<string, mixed>>
 */
function product_offers_schema(array $p): array
{
    $url      = SITE_URL . product_url($p);
    $currency = (string) setting('currency') ?: 'GBP';
    $offers   = [];
    $allRows  = product_offer_rows($p);
    $coil     = product_coil_metres($allRows);

    foreach ($allRows as $row) {
        $price = number_format($row['pence'] / 100, 2, '.', '');
        $spec  = ['@type' => 'UnitPriceSpecification', 'price' => $price, 'priceCurrency' => $currency];
        if (tax_rate() > 0) $spec['valueAddedTaxIncluded'] = false;
        if ($row['metres'] > 0) {
            $spec['referenceQuantity'] = [
                '@type'    => 'QuantitativeValue',
                'value'    => (string) $row['metres'],
                'unitCode' => 'MTR',
                'valueReference' => ['@type' => 'QuantitativeValue', 'value' => '1', 'unitCode' => 'MTR'],
            ];
        }

        $offer = ['@type' => 'Offer'];
        if ($row['label'] !== '') $offer['name'] = $p['name'] . ' — ' . $row['label'];
        if ($row['sku'] !== '')   $offer['sku']  = $row['sku'];
        $offers[] = $offer + [
            'url'                => $url,
            'priceCurrency'      => $currency,
            'price'              => $price,
            'priceSpecification' => $spec,
            'availability'       => $row['availability'],
            'itemCondition'      => 'https://schema.org/NewCondition',
        ];
        $n = count($offers) - 1;
        if ($ship = offer_shipping_schema($p, $row, $currency)) {
            $offers[$n]['shippingDetails'] = count($ship) === 1 ? $ship[0] : $ship;
        }
        if ($return = offer_return_schema($row, $coil)) {
            $offers[$n]['hasMerchantReturnPolicy'] = $return;
        }
    }
    return $offers;
}

/**
 * The length a product's whole coil is: the longest it is sold in, when that
 * is ten metres or more. Every shorter option is cut from it.
 *
 * Deliberately the narrow reading. A garden hose sold in 25 m and 50 m may
 * well come as two coil sizes, but only the longer is claimed returnable:
 * a return window the shop then refuses is worse than one it does not
 * advertise. A product whose longest option is a metre has no coil to offer.
 */
function product_coil_metres(array $rows): float
{
    $longest = 0.0;
    foreach ($rows as $row) $longest = max($longest, (float) $row['metres']);
    return $longest >= 10 ? $longest : 0.0;
}

/**
 * What one option costs to send to a UK address, as OfferShippingDetails.
 *
 * Built as a one-line basket and priced by shipping_quote(), so the figure is
 * the one the checkout would charge for this option bought on its own — its
 * metres, its own delivery prices, any free-delivery threshold it reaches.
 * Stock is not asked: a sold-out length costs the same to send when it is
 * back, and saying so is not an offer to sell it.
 *
 * The transit days are read from the rate's own title ("1-2 days(1-5m)"); a
 * rate whose title states no days — free delivery — is given no deliveryTime
 * rather than a guessed one. Handling is 0-1 working days: same day before
 * 14:00, and a cut order may take one more (pages/delivery.php).
 *
 * @return list<array<string, mixed>>
 */
function offer_shipping_schema(array $p, array $row, string $currency): array
{
    $v = $row['key'] !== '' ? find_variant($p, $row['key']) : null;
    if ($row['key'] !== '' && !$v) return [];
    $sellable = with_variant($p, $v);

    $line = [
        'slug'   => $p['slug'],
        'option' => $row['key'],
        'attrs'  => (array) ($v['attrs'] ?? []),
        'qty'    => 1,
        'price'  => $row['pence'],
        'line'   => $row['pence'],
        'weight' => (int) ($sellable['weight'] ?? 0),
        'delivery' => array_replace((array) (product_defaults($p)['delivery'] ?? []),
                                    (array) ($v['delivery'] ?? [])),
        'shipping_class' => (string) ($sellable['shipping_class'] ?? ''),
    ];
    $quote = shipping_quote([$line], 'GB');
    if (!$quote['deliverable'] || count($quote['packages']) !== 1) return [];

    $out = [];
    foreach ((array) $quote['packages'][0]['rates'] as $rate) {
        $details = [
            '@type'        => 'OfferShippingDetails',
            'shippingRate' => ['@type' => 'MonetaryAmount',
                               'value' => number_format((int) $rate['cost'] / 100, 2, '.', ''),
                               'currency' => $currency],
            'shippingDestination' => ['@type' => 'DefinedRegion', 'addressCountry' => 'GB'],
        ];
        if (preg_match('~^\s*(\d+)\s*-\s*(\d+)\s*days?~i', (string) $rate['title'], $days)) {
            $details['deliveryTime'] = [
                '@type'        => 'ShippingDeliveryTime',
                'handlingTime' => ['@type' => 'QuantitativeValue', 'minValue' => 0, 'maxValue' => 1, 'unitCode' => 'DAY'],
                'transitTime'  => ['@type' => 'QuantitativeValue', 'minValue' => (int) $days[1],
                                   'maxValue' => (int) $days[2], 'unitCode' => 'DAY'],
            ];
        }
        $out[] = $details;
    }
    return $out;
}

/**
 * The returns policy of one option, as MerchantReturnPolicy — or nothing,
 * for an option whose length is not stated, which cannot be told apart.
 *
 *   the whole coil   30 days from delivery, by post, the customer paying
 *                    the postage (pages/refund-returns.php)
 *   a cut length     not returnable — "Hose cut to a length you specified is
 *                    made to order and cannot be returned unless it is faulty"
 */
function offer_return_schema(array $row, float $coil): array
{
    if ((float) $row['metres'] <= 0) return [];

    if ($coil > 0 && (float) $row['metres'] === $coil) {
        return [
            '@type'                => 'MerchantReturnPolicy',
            'applicableCountry'    => 'GB',
            'returnPolicyCategory' => 'https://schema.org/MerchantReturnFiniteReturnWindow',
            'merchantReturnDays'   => 30,
            'returnMethod'         => 'https://schema.org/ReturnByMail',
            'returnFees'           => 'https://schema.org/ReturnFeesCustomerResponsibility',
            'url'                  => SITE_URL . '/refund_returns/',
        ];
    }
    return [
        '@type'                => 'MerchantReturnPolicy',
        'applicableCountry'    => 'GB',
        'returnPolicyCategory' => 'https://schema.org/MerchantReturnNotPermitted',
        'url'                  => SITE_URL . '/refund_returns/',
    ];
}

/**
 * The price line at the top of a product: the figure, and what it is for.
 *
 *   price  "From £2.04", or one price, or "Price on request"
 *   was    the struck-through price beside it while a sale runs, else ''
 *   per    "per metre" / "for a 20m length" — what that figure buys
 *   also   "50m length £96.52" — the longest length, named as a length
 *
 * "Per metre" is said of a one-metre option and of nothing else. Where every
 * option names its length the headline is the cheapest of them, in words that
 * are true of it; the dearest stops being the top of a range and becomes what
 * it is. Where the options do not say how long they are, the old range stays
 * and no unit is claimed for it.
 *
 * A product sold without options keeps "per metre" unless it names a length
 * of its own: one price, nothing beside it to contradict the shop's stated
 * convention, and no evidence here for changing what its page says.
 *
 * @return array{price: string, was: string, per: string, also: string}
 */
function price_headline(array $p): array
{
    $rows = product_offer_rows($p);
    if (!$rows) return ['price' => 'Price on request', 'was' => '', 'per' => '', 'also' => ''];

    $plain = ['price' => price_label($p), 'was' => was_label($p), 'per' => '', 'also' => ''];

    if (empty($p['variants'])) {
        $plain['per'] = $rows[0]['length'] !== '' ? option_per_words($rows[0]) : 'per metre';
        return $plain;
    }
    foreach ($rows as $row) {
        if ($row['metres'] <= 0) return $plain;      // a length nobody stated
    }

    /* Only what can be bought is quoted. "50m length from £50.00" stood over
       a hose whose one £50.00 coil was sold out, the cheapest fifty metres on
       sale being £62.00 — a figure the page's own option table and its
       markup both contradicted. Where every option is sold out there is
       nothing better to say than what it costs when it is back, so then, and
       only then, all of them count. */
    $rows = buyable_rows($rows);

    // cheapest first; at the same price, the shorter length
    $cheapest = $rows[0];
    $longest  = 0.0;
    foreach ($rows as $row) {
        if ($row['pence'] < $cheapest['pence']
            || ($row['pence'] === $cheapest['pence'] && $row['metres'] < $cheapest['metres'])) {
            $cheapest = $row;
        }
        $longest = max($longest, $row['metres']);
    }

    $also = '';
    if ($longest > $cheapest['metres']) {
        $atLongest = array_values(array_filter($rows, fn($row) => $row['metres'] === $longest));
        $prices    = array_unique(array_column($atLongest, 'pence'));
        $also      = $atLongest[0]['length'] . ' length '
                   . (count($prices) > 1 ? 'from ' : '') . money((int) min($prices));
    }

    return [
        'price' => (count(array_unique(array_column($rows, 'pence'))) > 1 ? 'From ' : '')
                 . money($cheapest['pence']),
        'was'   => $cheapest['was'] > 0 ? money($cheapest['was']) : '',
        'per'   => option_per_words($cheapest),
        'also'  => $also,
    ];
}

/**
 * The rows of product_offer_rows() that are not sold out — or all of them,
 * when every one is. A price is quoted from these; the full list is still
 * what the option table and the structured data print.
 */
function buyable_rows(array $rows): array
{
    $open = array_values(array_filter($rows,
        fn($row) => $row['availability'] !== 'https://schema.org/OutOfStock'));
    return $open ?: $rows;
}

/** The small print beside the headline price: what it is per, the long length, the tax. */
function price_headline_note(array $headline): string
{
    return implode(' · ', array_filter([$headline['per'], $headline['also'], price_suffix()],
                                       fn($part) => $part !== ''));
}

/** Can this many be added to a basket? */
function stock_allows(array $p, int $qty): bool
{
    $p = product_defaults($p);
    // A product sold in options is as orderable as its options are; the
    // option itself is checked separately, once one has been chosen.
    if (!empty($p['variants'])) return stock_state($p)['state'] !== 'out';
    if (($p['stock'] ?? 'instock') === 'outofstock') return false;
    if (!$p['manage_stock']) return true;
    if ($p['backorders'] !== 'no') return true;
    return $qty <= (int) $p['stock_qty'];
}

/** The most one order may take, or 0 for no limit. */
function stock_ceiling(array $p): int
{
    $p = product_defaults($p);
    if (!empty($p['sold_individually'])) return 1;
    /* The parent of several options counts nothing itself. It used to hand
       back its own quantity, which the quick-view popup then applied to every
       length in the product — a count belonging to none of them. */
    if (!empty($p['variants'])) return 0;
    if (!$p['manage_stock'] || $p['backorders'] !== 'no') return 0;
    return max(0, (int) $p['stock_qty']);
}

/* --------------------------------------------------------------- basket */

/**
 * Re-price posted basket lines from the catalogue.
 *
 * The basket lives in the visitor's browser, so nothing it says about price
 * is trusted: only the slug, the chosen option and the quantity are read
 * back, and the money comes from data/products.php every time.
 */
/**
 * A product as it behaves once a particular option is chosen.
 *
 * A variation carries its own price, weight, stock and shipping class, and
 * on this shop those differ: two lengths of the same hose weigh 1 and 50,
 * and two of the fuel hose's fifty-metre coils are out of stock while every
 * other length is on the shelf. Laying the variation over the product lets
 * stock_state(), stock_allows() and stock_ceiling() stay as they are and
 * still answer about the thing actually being bought.
 */
function with_variant(array $p, ?array $v): array
{
    if (!$v) return $p;
    foreach (['weight', 'shipping_class'] as $field) {
        if (isset($v[$field])) $p[$field] = $v[$field];
    }
    foreach (['stock', 'manage_stock', 'stock_qty'] as $field) {
        if (array_key_exists($field, $v)) $p[$field] = $v[$field];
    }
    /* One option is a thing to sell, not the parent of anything. The options
       go with it, so that asking this array about its stock answers about
       THIS length — variants_stock() calls straight back into stock_state()
       and would otherwise fold every length together again, for ever. */
    $p['variants'] = [];
    return $p;
}

/** The variation a basket line names, matched on key and falling back to label. */
function find_variant(array $p, string $option): ?array
{
    if (empty($p['variants']) || $option === '') return null;

    // `key` is the stable identifier — the attribute slugs. `label` is display
    // text, and a basket that matched on it lost its lines the moment a name
    // was edited in the admin.
    foreach ($p['variants'] as $v) {
        if ((string) ($v['key'] ?? '') === $option) return $v;
    }
    foreach ($p['variants'] as $v) {
        if ((string) ($v['label'] ?? '') === $option) return $v;
    }
    return null;
}

/**
 * The basket as a set of DISTINCT things, with quantities added together.
 *
 * The cart lives in the browser, so the browser decides how many LINES carry
 * the same product and the same option — and every stock check below runs per
 * line. Ten of a variation with ten in stock is capped to ten and allowed;
 * the same ten sent as two lines is two lines of ten, each capped to ten on
 * its own, and the order goes through for twenty. Nine lines of 999 bought
 * ninety. Nothing downstream noticed: check_order_form() compares how many
 * lines came in against how many could be priced, and that matched, and
 * take_stock() then subtracted each line separately and stopped at zero.
 * "Sold individually" was defeated the same way, one line at a time.
 *
 * So the basket is made distinct here, before a single stock question is
 * asked. It is also simply what a basket is: two entries for the same cut of
 * the same hose are one line of twice the length.
 */
function merge_basket_lines(array $lines): array
{
    $out = [];
    foreach ($lines as $line) {
        $slug = (string) ($line['slug'] ?? '');
        if ($slug === '') continue;

        $option = (string) ($line['option'] ?? '');
        $qty    = max(1, min(999, (int) ($line['qty'] ?? 1)));
        $key    = $slug . "\0" . $option;

        if (isset($out[$key])) {
            // The same ceiling the browser is held to for one line.
            $out[$key]['qty'] = min(999, $out[$key]['qty'] + $qty);
        } else {
            $out[$key] = ['slug' => $slug, 'option' => $option, 'qty' => $qty];
        }
    }
    return array_values($out);
}

function price_basket_lines(array $lines): array
{
    $items = [];
    foreach (merge_basket_lines($lines) as $line) {
        $p = find_product((string) ($line['slug'] ?? ''));
        if (!$p) continue;

        $qty    = max(1, min(999, (int) ($line['qty'] ?? 1)));
        $option = (string) ($line['option'] ?? '');
        $price  = null;
        $v      = null;

        if ($p['variants']) {
            $v = find_variant($p, $option);
            if ($v) $price = variant_price($v, $p);
        } elseif ($p['price_min'] > 0) {
            $price = effective_min($p);
        }
        if ($price === null) continue;      // unknown option, or price on request

        // stock has the last word, and it is the variation's stock: the
        // browser can ask for any quantity it likes, but a sold-individually
        // or limited line is capped here
        $sellable = with_variant($p, $v);
        $ceiling  = stock_ceiling($sellable);
        if ($ceiling > 0) $qty = min($qty, $ceiling);
        if (!stock_allows($sellable, $qty)) continue;

        $items[] = [
            'slug'   => $p['slug'],
            'title'  => $p['name'],
            'option' => $option,
            'label'  => (string) ($v['label'] ?? ''),
            'key'    => (string) ($v['key'] ?? ''),
            // the bore, because a few models are priced on it — see rate_overrides
            'attrs'  => (array) ($v['attrs'] ?? []),
            'qty'    => $qty,
            'price'  => $price,
            'line'   => $price * $qty,
            // metres, which is what carriage is priced on — see inc/shipping.php
            'weight' => (int) ($sellable['weight'] ?? 0),
            // a delivery price of its own: the option's wins over the product's
            'delivery' => array_replace(
                (array) (product_defaults($p)['delivery'] ?? []),
                (array) ($v['delivery'] ?? [])),
            'shipping_class' => (string) ($sellable['shipping_class'] ?? ''),
        ];
    }
    return $items;
}

/* -------------------------------------------------------------- reviews */

const REVIEW_STATUSES = [
    'approved' => 'Published',
    'pending'  => 'Awaiting approval',
    'spam'     => 'Spam',
];

function reviews_enabled(): bool
{
    return (bool) setting('enable_reviews');
}

function compare_enabled(): bool
{
    return (bool) setting('enable_compare');
}

/**
 * The shop's WhatsApp number in the shape wa.me wants, or '' when there is
 * none — which is how every WhatsApp button on the site is hidden at once.
 */
function whatsapp_number(): string
{
    $digits = preg_replace('/\D+/', '', (string) setting('whatsapp')) ?? '';
    return strlen($digits) >= 8 ? $digits : '';
}

/** A wa.me link that opens with the message already written. */
function whatsapp_link(string $message): string
{
    $number = whatsapp_number();
    return $number === '' ? '' : 'https://wa.me/' . $number . '?text=' . rawurlencode($message);
}

function all_reviews(): array
{
    return data('reviews');
}

/** The published reviews of one product, newest first. */
function product_reviews(string $slug): array
{
    $rows = array_values(array_filter(all_reviews(),
        fn($r) => $r['product'] === $slug && $r['status'] === 'approved'));
    usort($rows, fn($a, $b) => strcmp($b['created'], $a['created']));
    return $rows;
}

/**
 * The star summary for a product: average, count, and how many gave each
 * score. Returns null when there is nothing to show, so callers can leave
 * the whole block out rather than print an empty one.
 */
function rating_summary(string $slug): ?array
{
    $rows = product_reviews($slug);
    if (!$rows) return null;

    $spread = array_fill_keys([5, 4, 3, 2, 1], 0);
    $total  = 0;
    foreach ($rows as $r) {
        $stars = max(1, min(5, (int) $r['rating']));
        $spread[$stars]++;
        $total += $stars;
    }

    return [
        'count'   => count($rows),
        'average' => round($total / count($rows), 1),
        'spread'  => $spread,
    ];
}

/** Five stars as inline SVG, filled to the given score. */
function stars(float $score, int $size = 15): string
{
    $out = '<span class="stars" role="img" aria-label="'
         . e(rtrim(rtrim(number_format($score, 1), '0'), '.')) . ' out of 5">';
    for ($i = 1; $i <= 5; $i++) {
        $on = $score >= $i - 0.25;
        $out .= '<svg width="' . $size . '" height="' . $size . '" viewBox="0 0 24 24" '
              . 'class="' . ($on ? 'on' : 'off') . '" aria-hidden="true">'
              . '<path d="M12 2.6l2.9 6 6.6.9-4.8 4.6 1.2 6.5-5.9-3.1-5.9 3.1 1.2-6.5L2.5 9.5l6.6-.9z"/></svg>';
    }
    return $out . '</span>';
}

/** Has this email address actually ordered this product? */
function has_bought(string $email, string $slug): bool
{
    $email = lower(trim($email));
    if ($email === '' || !function_exists('all_orders')) return false;

    foreach (all_orders() as $order) {
        if (lower((string) ($order['customer']['email'] ?? '')) !== $email) continue;
        if (($order['status'] ?? 'new') === 'cancelled') continue;
        foreach ($order['order']['items'] ?? [] as $item) {
            if (($item['slug'] ?? '') === $slug) return true;
        }
    }
    return false;
}

/* -------------------------------------------------------------- coupons */

const COUPON_TYPES = [
    'percent' => 'Percentage off',
    'fixed'   => 'Fixed amount off',
];

function coupons_enabled(): bool
{
    return (bool) setting('enable_coupons');
}

function all_coupons(): array
{
    return data('coupons');
}

function find_coupon(string $code): ?array
{
    $want = lower(trim($code));
    if ($want === '') return null;
    foreach (all_coupons() as $c) {
        if (lower((string) $c['code']) === $want) return $c;
    }
    return null;
}

/** "10% off" or "£15.00 off". */
function coupon_label(array $c): string
{
    if (($c['type'] ?? 'percent') === 'percent') {
        $n = rtrim(rtrim(number_format((float) $c['amount'], 2, '.', ''), '0'), '.');
        return $n . '% off';
    }
    return money((int) $c['amount']) . ' off';
}

/** Does this coupon cover a given product? No list means everything. */
function coupon_covers(array $c, string $slug): bool
{
    $products   = (array) ($c['products'] ?? []);
    $categories = (array) ($c['categories'] ?? []);
    if (!$products && !$categories) return true;
    if (in_array($slug, $products, true)) return true;

    $p = find_product($slug, true);
    if (!$p) return false;
    foreach ($categories as $cat) {
        if (in_array($cat, $p['cats'], true)) return true;
    }
    return false;
}

/**
 * Check a code against a basket and work out what it takes off.
 *
 * Every rule lives here and nowhere else, so the cart, the checkout and the
 * stored order can never disagree about what a coupon is worth. Returns
 * ['ok' => false, 'error' => 'why'] when it does not apply.
 */
function coupon_apply(string $code, array $items, int $subtotal): array
{
    $fail = fn(string $why) => ['ok' => false, 'error' => $why, 'code' => '', 'title' => '',
                                'discount' => 0, 'free_shipping' => false];

    if (!coupons_enabled())   return $fail('Discount codes are not being accepted at the moment.');
    if (trim($code) === '')   return $fail('Enter a code.');

    $c = find_coupon($code);
    if (!$c || empty($c['enabled'])) return $fail('That code was not recognised.');

    $today = date('Y-m-d');
    if (($c['starts'] ?? '')  !== '' && $today < $c['starts'])  return $fail('That code is not active yet.');
    if (($c['expires'] ?? '') !== '' && $today > $c['expires']) return $fail('That code has expired.');
    if ((int) ($c['usage_limit'] ?? 0) > 0 && (int) ($c['used'] ?? 0) >= (int) $c['usage_limit']) {
        return $fail('That code has been used up.');
    }
    if ((int) ($c['min_spend'] ?? 0) > 0 && $subtotal < (int) $c['min_spend']) {
        return $fail('That code needs an order of at least ' . money((int) $c['min_spend']) . '.');
    }
    if ((int) ($c['max_spend'] ?? 0) > 0 && $subtotal > (int) $c['max_spend']) {
        return $fail('That code only applies to orders up to ' . money((int) $c['max_spend']) . '.');
    }

    // only the lines the coupon covers count towards the discount
    $eligible = 0;
    foreach ($items as $item) {
        if (coupon_covers($c, (string) ($item['slug'] ?? ''))) $eligible += (int) ($item['line'] ?? 0);
    }
    if ($eligible <= 0) return $fail('That code does not apply to anything in your basket.');

    $discount = ($c['type'] ?? 'percent') === 'percent'
        ? (int) round($eligible * min(100, max(0, (float) $c['amount'])) / 100)
        : min((int) $c['amount'], $eligible);

    return [
        'ok'            => true,
        'error'         => '',
        'code'          => (string) $c['code'],
        'title'         => trim((string) ($c['description'] ?? '')) !== ''
                              ? (string) $c['description'] : coupon_label($c),
        'discount'      => max(0, min($discount, $subtotal)),
        'free_shipping' => !empty($c['free_shipping']),
    ];
}

/* --------------------------------------------------------------- emails */

/**
 * The messages the site can send. "to" says who receives it: shop means the
 * address on the Emails tab, customer means whoever placed the order.
 */
const EMAIL_KINDS = [
    'new_order'   => ['label' => 'New order',            'to' => 'shop',
                      'when'  => 'Sent to you as soon as an order is placed.'],
    'order_placed' => ['label' => 'Order received',      'to' => 'customer',
                      'when'  => 'The confirmation the customer gets with their order summary.'],
    'order_status' => ['label' => 'Order status changed', 'to' => 'customer',
                      'when'  => 'Sent when you move an order to confirmed, invoiced or shipped.'],
    'enquiry'     => ['label' => 'New enquiry',          'to' => 'shop',
                      'when'  => 'Sent to you when someone uses the contact form.'],
    'enquiry_ack' => ['label' => 'Enquiry received',     'to' => 'customer',
                      'when'  => 'The acknowledgement the sender gets back.'],
    'review'      => ['label' => 'Review to approve',    'to' => 'shop',
                      'when'  => 'Sent to you when somebody reviews a product.'],
    'review_request' => ['label' => 'Review request',   'to' => 'customer',
                      'when'  => 'Sent once, a few days after an order is marked Shipped, with a link per product. Only these links open the review form.'],
    'password_reset' => ['label' => 'Password reset',    'to' => 'customer',
                      'when'  => 'The link a customer gets after forgetting their password.'],
    'account_opened' => ['label' => 'Account opened',    'to' => 'customer',
                      'when'  => 'Sent with a one-time password when ordering opens an account. Turning this off turns off the automatic accounts.'],
];

/**
 * The subject and heading each message goes out with when the shop has not
 * written its own.
 *
 * These used to exist only as seeded values in the stored settings, which
 * means a kind added afterwards reached a shop already running with both
 * fields empty and nothing to fall back on. account_opened was exactly that:
 * a customer was sent their one-time password under "(no subject)".
 *
 * In the code, so they travel with a deploy and a new kind is never mute. The
 * Emails tab still overrides them, and shows these as the placeholder.
 */
const EMAIL_WORDING = [
    'new_order'      => ['New order {reference}',              'You have a new order'],
    'order_placed'   => ['Your {site} order {reference}',      'Thank you for your order'],
    'order_status'   => ['Order {reference} is now {status}',  'Your order has been updated'],
    'enquiry'        => ['Website enquiry from {name}',        'New enquiry from the website'],
    'enquiry_ack'    => ['We have your message - {site}',      'Thanks for getting in touch'],
    'review'         => ['New review of {product}',            'A review is waiting for you'],
    'review_request' => ['How did your {site} order go?',      'Tell other buyers how it went'],
    'password_reset' => ['Reset your {site} password',         'Set a new password'],
    // No {reference} here: send_account_opened_email() knows the customer and
    // the password, not the order, and a token with nothing behind it is worse
    // in a subject line than a word fewer.
    'account_opened' => ['Your {site} account',                'Your account is ready'],
];

/** One notification's settings, with anything unsaved filled from the defaults. */
function email_conf(string $kind): array
{
    $all  = (array) setting('emails');
    $row  = (array) ($all[$kind] ?? []);
    $mine = EMAIL_WORDING[$kind] ?? ['', ''];

    $conf = array_merge(
        ['enabled' => true, 'to' => '', 'subject' => $mine[0], 'heading' => $mine[1]],
        $row
    );

    /* A BLANK on file is a shop that never filled the box in, not a shop that
       wants an email with no subject line — nobody wants that. What is stored
       wins whenever there is something stored; the wording above stands in
       when there is not. */
    if (trim((string) $conf['subject']) === '') $conf['subject'] = $mine[0];
    if (trim((string) $conf['heading']) === '') $conf['heading'] = $mine[1];

    return $conf;
}

/** Replace {reference}, {name}, {site} and friends in a subject or heading. */
function email_tokens(string $text, array $vars): string
{
    foreach ($vars as $key => $value) {
        $text = str_replace('{' . $key . '}', (string) $value, $text);
    }
    return $text;
}

/**
 * Wrap body HTML in the email template.
 *
 * Deliberately table-based with inline styles — that is the only thing every
 * mail client still renders the same way.
 */
function email_html(string $heading, string $bodyHtml, string $preheader = ''): string
{
    $accent = (string) setting('email_accent');
    $bg     = (string) setting('email_bg');
    $card   = (string) setting('email_body_bg');
    $ink    = (string) setting('email_text');
    /* {address} as well, so the footer of every message follows the one field
       the shop edits. It used to carry the street and postcode as literal text
       inside the default, which is how a customer came to be given a different
       address from the one on the page they bought from. */
    $footer = email_tokens((string) setting('email_footer'), [
        'site'    => SITE_NAME,
        'year'    => date('Y'),
        'address' => (string) setting('address'),
        'phone'   => SITE_PHONE,
        'email'   => SITE_EMAIL,
    ]);
    $logo   = (string) setting('email_logo');
    $font   = "-apple-system,BlinkMacSystemFont,'Segoe UI',Roboto,Helvetica,Arial,sans-serif";

    $logoTag = '';
    if ($logo !== '') {
        $src = str_starts_with($logo, 'http') ? $logo : SITE_URL . '/' . ltrim($logo, '/');
        $logoTag = '<img src="' . e($src) . '" alt="' . e(SITE_NAME) . '" width="150" '
                 . 'style="display:block;border:0;max-width:150px;height:auto;margin:0 auto 6px">';
    }

    /* A charset in the document as well as in the MIME header. Most clients
       take the header and this changes nothing for them — but every price in
       here is a pound sign, and one that is read as Latin-1 becomes "Â£8.56".
       A message that is forwarded, saved to disk or opened in something that
       ignores the envelope is where that shows up, and it is one line. */
    return '<!doctype html><html><head><meta charset="utf-8">'
         . '<meta name="viewport" content="width=device-width,initial-scale=1"></head>'
         . '<body style="margin:0;padding:0;background:' . e($bg) . ';">'
      . ($preheader !== '' ? '<div style="display:none;max-height:0;overflow:hidden;opacity:0">' . e($preheader) . '</div>' : '')
      . '<table role="presentation" width="100%" cellpadding="0" cellspacing="0" style="background:' . e($bg) . ';padding:24px 12px;">'
      . '<tr><td align="center">'
      . '<table role="presentation" width="600" cellpadding="0" cellspacing="0" style="width:100%;max-width:600px;background:' . e($card) . ';border-radius:12px;overflow:hidden;font-family:' . $font . ';color:' . e($ink) . ';">'
      . '<tr><td style="background:' . e($accent) . ';padding:26px 30px;text-align:center;">'
      . $logoTag
      . '<h1 style="margin:0;font-size:21px;line-height:1.25;color:#fff;font-weight:700;">' . e($heading) . '</h1>'
      . '</td></tr>'
      . '<tr><td style="padding:28px 30px;font-size:15px;line-height:1.6;">' . $bodyHtml . '</td></tr>'
      . '<tr><td style="padding:18px 30px 26px;border-top:1px solid #e6e9ef;font-size:12.5px;line-height:1.6;color:#6b7688;">'
      . nl2br(e($footer)) . '</td></tr>'
      . '</table></td></tr></table></body></html>';
}

/** An order's lines as an HTML table for the email template. */
function email_order_table(array $order): string
{
    /* The picture, looked up by slug rather than read off the line: an order
       stores what was bought and what it cost, not how it looked, and the
       archive holds orders for products that have since been renamed or
       withdrawn. A product that is no longer there simply has no picture, and
       the cell keeps its width so the column does not stagger.

       An ABSOLUTE url, because an email is not on this site — and sized in the
       tag as well as the style, because mail clients that ignore CSS still
       honour width and height, and the ones that block remote images
       altogether leave a box of the right shape rather than a broken icon. */
    $picture = function (array $item): string {
        $cell = 'padding:9px 10px 9px 0;border-bottom:1px solid #eef1f6;width:56px;';
        $p    = find_product((string) ($item['slug'] ?? ''));
        $src  = $p['images'][0] ?? null;

        if (!$src) return '<td style="' . $cell . '"></td>';

        return '<td style="' . $cell . '">'
             . '<img src="' . e(rtrim(SITE_URL, '/') . '/' . ltrim((string) $src, '/')) . '"'
             . ' width="46" height="46" alt=""'
             . ' style="width:46px;height:46px;object-fit:cover;border-radius:6px;'
             . 'background:#eef1f6;display:block;border:0;">'
             . '</td>';
    };

    $rows = '';
    foreach ($order['items'] as $item) {
        $name = e($item['title']) . ($item['option'] !== '' ? '<br><span style="color:#6b7688;font-size:13px">' . e($item['option']) . '</span>' : '');
        $rows .= '<tr>'
              . $picture($item)
              . '<td style="padding:9px 0;border-bottom:1px solid #eef1f6;font-size:14px;">' . $name . '</td>'
              . '<td style="padding:9px 0;border-bottom:1px solid #eef1f6;font-size:14px;text-align:center;">' . (int) $item['qty'] . '</td>'
              . '<td style="padding:9px 0;border-bottom:1px solid #eef1f6;font-size:14px;text-align:right;white-space:nowrap;">' . e(money((int) $item['line'])) . '</td>'
              . '</tr>';
    }

    $total = function (string $label, string $value, bool $strong = false) {
        $w = $strong ? 'font-weight:700;font-size:16px;' : '';
        // colspan 3: the picture column counts too.
        return '<tr><td colspan="3" style="padding:6px 0;text-align:right;color:#5b6880;' . $w . '">' . e($label) . '</td>'
             . '<td style="padding:6px 0;text-align:right;white-space:nowrap;' . $w . '">' . e($value) . '</td></tr>';
    };

    return '<table role="presentation" width="100%" cellpadding="0" cellspacing="0" style="width:100%;border-collapse:collapse;margin:6px 0 4px;">'
      . '<tr><th style="padding:0 0 8px;width:56px;"></th>'
      . '<th align="left" style="padding:0 0 8px;font-size:11.5px;letter-spacing:.08em;text-transform:uppercase;color:#5b6880;">Item</th>'
      . '<th style="padding:0 0 8px;font-size:11.5px;letter-spacing:.08em;text-transform:uppercase;color:#5b6880;">Qty</th>'
      . '<th align="right" style="padding:0 0 8px;font-size:11.5px;letter-spacing:.08em;text-transform:uppercase;color:#5b6880;">Total</th></tr>'
      . $rows
      . $total('Subtotal', money((int) $order['subtotal']))
      . (!empty($order['discount'])
            ? $total(trim('Discount ' . ($order['coupon'] ?? '')), '-' . money((int) $order['discount']))
            : '')
      . $total($order['shipping_title'] ?? 'Delivery', $order['shipping'] ? money((int) $order['shipping']) : 'Free')
      . (tax_enabled() ? $total(tax_label() . ' at ' . (int) tax_rate() . '%', money((int) $order['vat'])) : '')
      . $total('Total', money((int) $order['total']), true)
      . '</table>';
}

/* ------------------------------------------------- every page the site has */

/**
 * Every address this site serves that a search engine is meant to see.
 *
 * One list, used by sitemap.xml and by the SEO screen in the admin. They were
 * going to be written twice, and the second copy is always the one that
 * forgets the attribute archives.
 *
 * Each row carries what the admin needs as well as what the sitemap needs:
 * `kind` groups them on screen, `name` is what the shop calls the thing, and
 * `edit` is the screen that owns it — the SEO for a product belongs on the
 * product, not in a separate list somebody has to remember to visit.
 */
/**
 * The day the newest of these files was last written, as YYYY-MM-DD, or ''.
 *
 * What the sitemap says for a page that carries no date of its own. Only an
 * article does: a product has `created`, which the import set to 2024-01-01
 * on all of them, and a category has nothing. But the catalogue is a file,
 * the admin rewrites it on every save, and a deploy never uploads it — so
 * when data/products.php was last written is when the catalogue last
 * changed. That is coarser than a date per product (one price edit moves all
 * of them) and it is true, which a per-request date('Y-m-d') would not be.
 * (The product list is the one file an ORDER also writes, so it is dated by
 * products_day() below and not by this.)
 *
 * Paths are relative to the site root. A file that is missing counts for
 * nothing; with none found the answer is '' and the sitemap prints no
 * <lastmod> at all rather than inventing one.
 */
function files_day(string ...$relative): string
{
    $newest = 0;
    foreach ($relative as $path) {
        $stamp = @filemtime(ROOT_DIR . '/' . ltrim($path, '/'));
        if ($stamp && $stamp > $newest) $newest = $stamp;
    }
    return $newest ? gmdate('Y-m-d', $newest) : '';
}

/**
 * The day a fixed page last changed: its template, and the copy saved for it
 * in the admin where there is one. The sitemap's <lastmod> for the page and
 * the "Last updated" line printed on it are both this, so they cannot
 * disagree.
 */
function fixed_page_day(string $loc, string $view, string ...$alsoFiles): string
{
    $files = ['pages/' . $view . '.php', ...$alsoFiles];
    if (page_has_saved_copy($loc)) $files[] = 'data/pages.php';
    return files_day(...$files);
}

/**
 * "Last updated 24 November 2026." — or nothing.
 *
 * The three policy pages printed date('j F Y'): today, on every request, so
 * each claimed every day to have been revised that day. A policy's date is
 * the one thing on it somebody may rely on. With no day to give, the sentence
 * is left out rather than made up.
 */
function last_updated(string $loc, string $view): string
{
    $day = fixed_page_day($loc, $view);
    if ($day === '') return '';
    return 'Last updated <time datetime="' . e($day) . '">'
         . e(gmdate('j F Y', (int) strtotime($day . ' 00:00:00 UTC'))) . '</time>. ';
}

/** The later of two YYYY-MM-DD days; a blank one loses. */
function later_day(string $one, string $other): string
{
    return strcmp($one, $other) >= 0 ? $one : $other;
}

/** Where save_products() (inc/store.php) keeps the day of the last edit. */
const PRODUCTS_EDITED_FILE = 'storage/products-edited.txt';

/**
 * The day the catalogue was last EDITED, as YYYY-MM-DD, or '' when no save
 * has recorded one yet.
 *
 * Not the time of data/products.php: an order for a hose whose stock is
 * counted rewrites that file (take_stock() in inc/store.php), and nothing a
 * visitor or a search engine can see has changed.
 */
function products_edited_day(): string
{
    $file = ROOT_DIR . '/' . PRODUCTS_EDITED_FILE;
    $held = is_file($file) ? trim((string) @file_get_contents($file)) : '';
    return preg_match('/^\d{4}-\d{2}-\d{2}$/', $held) ? $held : '';
}

/**
 * The day the sitemap gives for anything made of the product list.
 *
 * The recorded day of the last edit. Where none is recorded the file has not
 * been written by this code at all — every write goes through save_products()
 * and every one of them leaves a record — so its own time is still the time
 * of the last edit, or of the deploy that brought it, and that is used.
 */
function products_day(): string
{
    return products_edited_day() ?: files_day('data/products.php');
}

/**
 * When a product's page last changed: the record's own `modified` if it ever
 * carries one, otherwise the day the catalogue was last edited.
 */
function product_lastmod(array $product): string
{
    $own = (string) ($product['modified'] ?? '');
    if (preg_match('/^\d{4}-\d{2}-\d{2}/', $own)) return substr($own, 0, 10);

    return products_day();
}

/**
 * The newest product_lastmod() among a listing's products, or '' for none.
 * A category or size page changes when what it lists changes, so it takes
 * its products' dates rather than the one catalogue-wide day.
 */
function newest_product_day(array $products): string
{
    $day = '';
    foreach ($products as $p) $day = later_day($day, product_lastmod($p));
    return $day;
}

/** Has anything been saved under Pages for this address? */
function page_has_saved_copy(string $path): bool
{
    static $pages = null;
    if ($pages === null) {
        $file  = ROOT_DIR . '/data/pages.php';
        $pages = is_file($file) ? (array) require $file : [];
    }
    return !empty($pages[$path]);
}

function site_content(): array
{
    $out = [];

    /* What each fixed page is made of. Its template; the saved copy, where
       the admin has saved any for it; and for the three that list things, the
       file holding what they list. A page changes when one of those does. */
    $catalogueDay = later_day(products_day(), files_day('data/categories.php'));
    $newestPost   = '';
    foreach (all_posts() as $datedPost) {
        $newestPost = later_day($newestPost, substr((string) ($datedPost['date'] ?? ''), 0, 10));
    }
    $pageDay = fn(string $loc, string $view, string ...$alsoFiles): string
        => fixed_page_day($loc, $view, ...$alsoFiles);
    $pageDays = [
        '/'                => later_day($pageDay('/', 'home'), $catalogueDay),
        '/shop/'           => later_day($pageDay('/shop/', 'shop'), $catalogueDay),
        '/about-us/'       => $pageDay('/about-us/', 'about'),
        '/contacts/'       => $pageDay('/contacts/', 'contacts'),
        '/blog/'           => later_day($pageDay('/blog/', 'blog'), $newestPost),
        '/delivery/'       => $pageDay('/delivery/', 'delivery', 'data/shipping.php'),
        '/refund_returns/' => $pageDay('/refund_returns/', 'refund-returns'),
        '/terms/'          => $pageDay('/terms/', 'terms'),
        '/privacy/'        => $pageDay('/privacy/', 'privacy'),
    ];

    $add = function (string $loc, string $kind, string $name, string $edit,
                     string $priority, string $freq, string $lastmod = '') use (&$out) {
        $out[] = ['loc' => $loc, 'kind' => $kind, 'name' => $name, 'edit' => $edit,
                  'priority' => $priority, 'freq' => $freq, 'lastmod' => $lastmod];
    };

    foreach ([
        ['/',                'Home',              '0.9', 'weekly'],
        ['/shop/',           'Shop',              '0.9', 'weekly'],
        ['/about-us/',       'About us',          '0.6', 'monthly'],
        ['/contacts/',       'Contacts',          '0.6', 'monthly'],
        ['/blog/',           'Blog',              '0.7', 'weekly'],
        ['/delivery/',       'Delivery',          '0.5', 'monthly'],
        ['/refund_returns/', 'Refunds & returns', '0.3', 'yearly'],
        ['/terms/',          'Terms & conditions', '0.3', 'yearly'],
        ['/privacy/',        'Privacy',           '0.3', 'yearly'],
    ] as [$loc, $name, $priority, $freq]) {
        $add($loc, 'Pages', $name, '/admin/pages?path=' . urlencode($loc), $priority, $freq,
             $pageDays[$loc] ?? '');
    }
    // the home page is 1.0 in the sitemap and always has been
    if (isset($out[0])) $out[0]['priority'] = '1.0';

    foreach (top_categories() as $c) {
        // a category page is its own record and the products filed under it
        $add(category_url($c), 'Categories', (string) $c['name'],
             '/admin/categories', '0.8', 'weekly',
             later_day(newest_product_day(products_in_category((string) $c['slug'])),
                       files_day('data/categories.php')));
        foreach (child_categories($c['slug']) as $k) {
            $add(category_url($k), 'Categories', (string) $c['name'] . ' / ' . $k['name'],
                 '/admin/categories', '0.7', 'weekly',
                 later_day(newest_product_day(products_in_category((string) $k['slug'])),
                           files_day('data/categories.php')));
        }
    }

    foreach (all_products() as $p) {
        $add(product_url($p), 'Products', (string) $p['name'],
             '/admin/products/' . rawurlencode((string) $p['slug']), '0.8', 'weekly',
             product_lastmod($p));
    }

    foreach (all_posts() as $p) {
        $add(post_url($p), 'Blog posts', (string) $p['title'],
             '/admin/posts/' . rawurlencode((string) $p['slug']), '0.6', 'monthly',
             later_day(substr((string) ($p['date'] ?? ''), 0, 10),
                       substr((string) ($p['modified'] ?? ''), 0, 10)));
    }

    /* One page per bore size and per length. Thirty-five of them are indexed
       on the live site, and their templates set no description at all — so a
       blank here is a blank in the search result, not a fall back to something
       the page already says. */
    /* The ones that redirect are not offered. An archive listing a single
       product now 301s to it — see index.php — and a sitemap that keeps
       naming those URLs is a sitemap asking Google to fetch twelve redirects
       and then reporting every one of them back as a problem. The same
       question decides both, asked in the same way, so they cannot drift.

       Nor are the thin ones and the mirrors: a listing of two products, or
       one showing exactly what a category or an earlier listing shows, is
       sent "noindex, follow" by pages/attribute.php, and a sitemap must not
       offer what the page itself declines. attribute_term_indexable() is the
       one rule both read; a single-product listing fails it too. */
    foreach (all_attributes() as $a) {
        foreach ((array) $a['terms'] as $t) {
            if (!attribute_term_indexable((string) $a['slug'], (string) $t['slug'])) continue;

            $add(attribute_term_url((string) $a['slug'], (string) $t['slug']),
                 'Size archives', (string) $a['name'] . ': ' . $t['name'],
                 '/admin/attributes', '0.5', 'monthly',
                 later_day(newest_product_day(products_with_term((string) $a['slug'], (string) $t['slug'])),
                           files_day('data/attributes.php')));
        }
    }

    return $out;
}

/**
 * What a page would say for itself if nothing is written in data/seo.php.
 *
 * MIRRORS the set_page() call in each template — pages/product.php:78,
 * pages/post.php:15, pages/category.php:38, pages/attribute.php:25. Kept to
 * the title alone: a description is built from a blurb or an excerpt and
 * copying that logic would be four more things to keep in step, whereas
 * whether one EXISTS is what the screen needs to say.
 */
function seo_fallback_title(array $row): string
{
    return match ($row['kind']) {
        'Products', 'Blog posts', 'Categories' => $row['name'] . ' — ' . SITE_NAME,
        'Size archives'                        => $row['name'] . ' - argflex.co.uk',
        default                                => '',
    };
}

/** True when the page builds its own description if none is written. */
function seo_has_own_description(array $row): bool
{
    // The size archives pass description => '' and have nothing to fall back on.
    return $row['kind'] !== 'Size archives';
}

/**
 * How a title or a description is doing, for a dot on the SEO screen.
 *
 * 'ok' it is written and a sensible length; 'warn' it is written but Google
 * will cut it or it says too little; 'auto' nothing is written and the page
 * makes its own; 'none' nothing is written and there is nothing behind it.
 */
function seo_state(string $value, string $field, bool $hasOwn): string
{
    $len = mb_strlen(trim($value));
    if ($len === 0) return $hasOwn ? 'auto' : 'none';

    return match ($field) {
        'title'       => ($len < 25 || $len > 65)  ? 'warn' : 'ok',
        'description' => ($len < 70 || $len > 165) ? 'warn' : 'ok',
        default       => 'ok',
    };
}

/**
 * The two dots that say how one page's search appearance is set.
 *
 * Title first, description second. One implementation, so the Products list,
 * the Blog list, Pages, Categories and the SEO screen cannot come to disagree
 * about what a colour means — the category list had its own pair with its own
 * two states, and a second opinion in an admin panel is worse than none.
 *
 * $kind is what site_content() calls it, and only matters for telling a blank
 * that falls back to something the page builds itself from a blank with
 * nothing behind it.
 */
function seo_dots(string $path, string $kind = ''): string
{
    $entry = live_seo($path);
    $own   = seo_has_own_description(['kind' => $kind]);

    $title = (string) ($entry['title'] ?? '');
    $desc  = (string) ($entry['description'] ?? '');

    $words = [
        'ok'   => ['Set', 'Set'],
        'warn' => ['Written, but search results will cut it or it says too little',
                   'Written, but search results will cut it or it says too little'],
        'auto' => ['Nothing written — the page builds its own from the name',
                   'Nothing written — the page builds its own'],
        'none' => ['Nothing written, and nothing behind it',
                   'Nothing written, and nothing behind it'],
    ];

    $out = '';
    foreach ([['title', $title, seo_state($title, 'title', true), 0],
              ['description', $desc, seo_state($desc, 'description', $own), 1]] as [$what, $value, $state, $i]) {
        $out .= '<span class="seo-dot ' . $state . '" title="'
              . e(ucfirst($what) . ': ' . $words[$state][$i]
                  . ($value !== '' ? ' (' . mb_strlen($value) . ' characters)' : ''))
              . '"></span>';
    }
    return $out;
}

/**
 * The products an article is actually about.
 *
 * Twenty articles carry three links between them — not three product links,
 * three links of any kind — and nine of them are named after a product they
 * never link to. An article that ranks and offers no way to buy what it
 * describes is traffic given away.
 *
 * Worked out from the article rather than stored beside it, because data/
 * belongs to the server once the catalogue has been edited there: a 'products'
 * key added to data/posts.php in this repository would never reach the shop.
 * This reads whatever catalogue it is running against, and a product added
 * tomorrow joins the articles that already describe it.
 *
 * Scored on the words in the product's name and slug, weighted by how many
 * OTHER products share each one. "hose" is in almost every name and counts for
 * almost nothing; "j30" is in three and counts for a lot. A match needs most
 * of the name present, not one shared word, or every article about hose would
 * match every hose.
 */
function post_products(array $post, int $limit = 3, ?array $among = null): array
{
    // $among: the articles this one shares the hoses out with — every
    // published one, unless a check hands in a list of its own.
    static $tokens = null, $weight = null;

    if ($tokens === null) {
        $tokens = [];
        foreach (all_products() as $p) {
            $tokens[$p['slug']] = array_values(array_unique(array_filter(
                preg_split('/[^a-z0-9]+/', lower($p['slug'] . ' ' . $p['name'])) ?: [],
                fn($t) => strlen($t) > 1)));
        }

        $shared = [];
        foreach ($tokens as $list) {
            foreach ($list as $t) $shared[$t] = ($shared[$t] ?? 0) + 1;
        }
        $total  = max(1, count($tokens));
        $weight = [];
        foreach ($shared as $t => $n) $weight[$t] = log(1 + $total / $n);
    }

    $flat  = fn($s) => ' ' . trim(preg_replace('/[^a-z0-9]+/', ' ', lower(strip_tags((string) $s)))) . ' ';
    $head  = $flat($post['title'] ?? '');
    $body  = $flat($post['content'] ?? '');

    /* What counts as a distinctive word here — "agoma", "j30", "termoresist"
       — rather than one every hose shares. Half of the heaviest, so it moves
       with the catalogue instead of being a number somebody picked. */
    $rare = $weight ? max($weight) / 2 : 0;

    $scored = [];
    foreach ($tokens as $slug => $list) {
        if (!$list) continue;

        $score = 0.0;
        $hits  = 0;
        $named = false;

        foreach ($list as $t) {
            $inHead = str_contains($head, ' ' . $t . ' ');
            $inBody = str_contains($body, ' ' . $t . ' ');
            if (!$inHead && !$inBody) continue;

            $hits++;
            // The TITLE is where these articles name their product — nine of
            // them are titled after one. A word there is worth far more than
            // the same word somewhere in nine hundred.
            $score += $weight[$t] * ($inHead ? 4 : 1);
            if ($weight[$t] >= $rare && $inHead) $named = true;
        }

        /* Most of the name has to be present, it can never be one word, and
           the article must use at least one word that is not common to the
           whole catalogue — IN ITS TITLE. Without that last test an article
           about acetylene matched the oil delivery hose, because "oil",
           "delivery" and "hose" between them appear in almost everything. */
        if ($named && $hits >= 2 && $hits / count($list) >= 0.6) $scored[$slug] = $score;
    }

    arsort($scored);

    $out = [];

    /* AN ARTICLE THAT NAMES A STANDARD IN ITS TITLE.
       The rule above wants most of a product's NAME present, which an article
       comparing grades never has: "SAE J30 R6 or R10" carries three words of
       "Oil resistant hose SAE J30 R6 (10mm)" out of seven, so thirteen hoses
       in stock matched nothing and the only thing offered was the R10 that is
       out of stock. A standard in the title is as precise as a name and is
       what the reader searched for.

       One per standard, cheapest in stock first, and never a second bore of a
       hose already shown — three sizes of the same hose is a list, not a
       choice. */
    $named = [];
    if (preg_match_all('~\b(SAE\s?J\d+\s?R\d+|DIN\s?\d{4,5}(?:\s?[AB])?)\b~i',
                       (string) ($post['title'] ?? ''), $m)) {
        foreach ($m[1] as $s) $named[strtoupper(preg_replace('~\s+~', ' ', $s))] = true;
    }

    /* A TITLE THAT MEANS R6 WITHOUT SAYING SO.
       "Oil Resistant Hose SAE J30" names no grade, and the name match then
       offered the R10 — out of stock, and a submersible hose besides. "Oil
       resistant" is what the R6 listings are called, and a rubber-versus-PVC
       comparison needs one rubber fuel hose, or every card it shows is PVC. */
    $title    = (string) ($post['title'] ?? '');
    $isFuel   = (bool) preg_match('~\b(fuel|oil|petrol|diesel)\b~i', $title);
    $isRubber = (bool) preg_match('~\b(rubber|SAE|DIN)\b~i', $title);
    $isPvc    = (bool) preg_match('~\bPVC\b~i', $title);
    if (!$named && (preg_match('~\bSAE\s?J30\b(?!\s?R\d)~i', $title)
                    || preg_match('~\boil[\s-]resistant\b~i', $title)
                    || ($isFuel && $isRubber && $isPvc))) {
        $named['SAE J30 R6'] = true;
    }

    /* What an article must never be shown beside. A fuel article offering a
       ventilation duct or a garden hose tells the reader those carry fuel;
       a rubber-hose article whose cards are PVC is not about them. */
    $unfit = function (array $p) use ($isFuel, $isRubber, $isPvc): bool {
        $cats = (array) ($p['cats'] ?? []);
        // a fuel article shows only what the shop files as fuel hose
        if ($isFuel && !array_intersect($cats, ['oil-products', 'oil-products-pvcpu-hoses'])) return true;
        if ($isRubber && !$isPvc && preg_match('~^\s*PVC\b~i', (string) ($p['name'] ?? ''))) return true;
        return false;
    };

    foreach (array_keys($named) as $code) {
        if (count($out) >= $limit) break;

        $re = '~\b' . preg_replace('~\s+~', '\s*',
              preg_replace('~\\\\s\*([AB])$~', '(?:\s*$1)?',
              preg_replace('~\s+(?=[AB]$)~', '\s*', preg_quote($code, '~')))) . '\b~i';

        $pick  = null;
        $meets = [];                                 // every listing that meets this standard
        foreach (all_products() as $p) {
            if (!preg_match($re, (string) ($p['name'] ?? '') . ' ' . strip_tags((string) ($p['short'] ?? '')))) continue;
            if (array_filter($out, fn($x) => same_family($x, $p))) continue;   // already represented
            $meets[] = $p;
            $live = product_in_stock($p) && (int) ($p['price_min'] ?? 0) > 0;
            $best = $pick !== null && product_in_stock($pick) && (int) ($pick['price_min'] ?? 0) > 0;
            if ($pick === null
                || ($live && !$best)
                || ($live === $best && (int) $p['price_min'] > 0
                    && (int) $p['price_min'] < (int) ($pick['price_min'] ?: PHP_INT_MAX))) {
                $pick = $p;
            }
        }
        if ($pick) {
            $sameStandard = array_values(array_filter($among ?? all_posts(),
                fn($article) => (bool) preg_match($re, (string) ($article['title'] ?? ''))));
            $out[] = post_family_member($post, $pick, $meets, $sameStandard);
        }
    }

    /* Then whatever the name match found, skipping anything that is really
       the same hose as one already shown — the submersible is listed twice
       under two slugs, and offering both is offering one.

       What cannot be shipped goes last. An article should not lead with a
       hose the shop has not got: the submersible is out of stock and draws
       most of the site's search traffic, so it was heading articles that were
       not even about it. A standard named in the TITLE still wins outright —
       that pass has already run — so the R10 guide keeps its R10. */
    $order = array_keys($scored);
    usort($order, function ($a, $b) use ($scored) {
        $live = function (string $slug): int {
            $p = find_product($slug);
            return $p && product_in_stock($p) && (int) ($p['price_min'] ?? 0) > 0 ? 1 : 0;
        };
        return [$live($b), $scored[$b]] <=> [$live($a), $scored[$a]];
    });

    foreach ($order as $slug) {
        if (count($out) >= $limit) break;
        $p = find_product($slug);
        if (!$p || array_filter($out, fn($x) => same_family($x, $p))) continue;
        if ($unfit($p)) continue;
        /* A hose the shop cannot ship is shown only when nothing else is:
           the article that NAMES it got it in the pass above. */
        if ($out && !(product_in_stock($p) && (int) ($p['price_min'] ?? 0) > 0)) continue;
        $out[] = $p;
    }

    return array_slice($out, 0, $limit);
}

/**
 * Which listing of a hose an article should point at, when the hose is sold
 * as several.
 *
 * "Cheapest in stock" always answers with the same listing, so every article
 * that says "SAE J30 R6" sent its reader, its card and its link in the text to
 * the 3.2 mm page: thirteen bores, one of them linked, and the article that is
 * titled after the 12.7 mm linked the 3.2 mm as well.
 *
 *   - An article whose title or slug names ONE bore gets the listing that
 *     carries that bore. A title that names two ("from 3.2 mm to 25 mm") is
 *     about the range and is treated as naming none.
 *   - Otherwise, where the shop has declared the listings a family, the
 *     articles that name the standard are dealt one listing each, IN TURN.
 *     This was a hash of the article's slug, which read as a spread and was
 *     not one: of four such articles two landed on the 22 mm and none on the
 *     8 or the 10. Now the articles are taken oldest first (then by slug, so
 *     a new article never moves an old one's link) and the listings from the
 *     middle of the range outwards — 8, 10, 7, 6 mm of the thirteen — because
 *     the middle bores are the ones most people fit and the ends are
 *     specialist. A listing that a bore-named article already has is dealt
 *     last, and one that cannot be shipped is not dealt while another can.
 *     No two articles share a listing until there are more articles than
 *     listings.
 *   - A hose with no family keeps the choice already made for it.
 *
 * That gives each article ONE listing, so four articles reach four bores and
 * never thirteen. The article about the whole range links every bore beneath
 * its cards instead: see post_family_sizes().
 *
 * $meets is every listing that meets the standard the article named; $pick is
 * the one the old rule chose; $sameStandard is every article whose title
 * names that standard.
 */
function post_family_member(array $post, array $pick, array $meets, array $sameStandard = []): array
{
    $own = post_bore_listing($post, $meets);
    if ($own) return $own;

    $family = trim((string) (product_defaults($pick)['family'] ?? ''));
    if ($family === '') return $pick;

    $members = array_values(array_filter($meets,
        fn($listing) => trim((string) (product_defaults($listing)['family'] ?? '')) === $family));
    if (count($members) < 2) return $pick;

    $live = array_values(array_filter($members,
        fn($listing) => product_in_stock($listing) && (int) ($listing['price_min'] ?? 0) > 0));
    if ($live) $members = $live;

    // by bore and then by slug, so the order survives a re-sorted catalogue
    $smallest = fn(array $listing) => min(array_map(fn($b) => bore_value($b['name']), product_bores($listing)) ?: [PHP_FLOAT_MAX]);
    usort($members, fn($a, $b) => [$smallest($a), (string) $a['slug']] <=> [$smallest($b), (string) $b['slug']]);

    // the articles sharing these listings out, and the ones named after a bore
    $mine    = (string) ($post['slug'] ?? '');
    $queue   = [$mine => (string) ($post['date'] ?? '')];
    $claimed = [];
    foreach ($sameStandard as $article) {
        $theirs = (string) ($article['slug'] ?? '');
        if ($theirs === $mine) continue;
        $named = post_bore_listing($article, $meets);
        if ($named) $claimed[(string) $named['slug']] = true;
        else        $queue[$theirs] = (string) ($article['date'] ?? '');
    }
    $slugs = array_keys($queue);
    usort($slugs, fn($a, $b) => [$queue[$a], $a] <=> [$queue[$b], $b]);
    $turn = (int) array_search($mine, $slugs, true);

    // from the middle outwards: the median, the one above, the one below, …
    $count = count($members);
    $mid   = intdiv($count - 1, 2);
    $deal  = [];
    $kept  = [];
    for ($step = 0; count($deal) + count($kept) < $count; $step++) {
        $at = $mid + ($step % 2 ? intdiv($step + 1, 2) : -intdiv($step, 2));
        if ($at < 0 || $at >= $count) continue;
        if (isset($claimed[(string) $members[$at]['slug']])) $kept[] = $members[$at];
        else                                                 $deal[] = $members[$at];
    }
    $deal = array_merge($deal, $kept);

    return $deal[$turn % $count];
}

/**
 * The listing an article is named after: the one carrying the single bore its
 * title or slug names, or null when it names none, or several. Where two
 * listings carry that bore, the one that is only that bore.
 */
function post_bore_listing(array $post, array $listings): ?array
{
    $bore = post_named_bore($post, $listings);
    if ($bore === null) return null;

    $carrying = [];
    foreach ($listings as $listing) {
        $bores = array_map(fn($b) => bore_key(bore_value($b['name'])), product_bores($listing));
        if (in_array($bore, $bores, true)) $carrying[] = [count($bores), count($carrying), $listing];
    }
    if (!$carrying) return null;

    sort($carrying);
    return $carrying[0][2];
}

/**
 * Every bore of a hose, for the article that is about the whole range:
 * [['label' => '8mm', 'url' => '/product/…/', 'name' => product name], …] in
 * order of bore, or [] for every other article.
 *
 * An article gets one card per hose, so the guide titled "every bore from
 * 3.2 mm to 25 mm" showed one bore of thirteen and the other twelve had no
 * link from any article. This is that guide's list. It is the article whose
 * title or slug names TWO OR MORE of the family's bores; an article named
 * after one bore is about that bore, and one that names none is about
 * something else and keeps its single card.
 *
 * Two listings of the same bore are both listed — the catalogue has two 6 mm
 * pages of the SAE J30 R6 — and the second says that it is another listing
 * rather than printing an identical label twice.
 */
function post_family_sizes(array $post, array $shown): array
{
    foreach ($shown as $card) {
        $members = family_members((string) (product_defaults($card)['family'] ?? ''));
        if (count($members) < 2 || count(post_named_bores($post, $members)) < 2) continue;

        $smallest = fn(array $listing) => min(array_map(fn($b) => bore_value($b['name']), product_bores($listing)) ?: [PHP_FLOAT_MAX]);
        usort($members, fn($a, $b) => [$smallest($a), (string) $a['slug']] <=> [$smallest($b), (string) $b['slug']]);

        $sizes = [];
        $seen  = [];
        foreach ($members as $member) {
            $label = implode(' / ', array_column(product_bores($member), 'name'));
            if ($label === '') $label = (string) $member['name'];
            $sizes[] = [
                'label' => isset($seen[$label]) ? $label . ' (another listing)' : $label,
                'url'   => product_url($member),
                'name'  => (string) $member['name'],
            ];
            $seen[$label] = true;
        }
        return $sizes;
    }
    return [];
}

/**
 * The one bore an article is named after, as a bore_key(), or null when its
 * title and slug name none of the bores these listings carry, or several.
 */
function post_named_bore(array $post, array $listings): ?string
{
    $named = post_named_bores($post, $listings);
    return count($named) === 1 ? $named[0] : null;
}

/**
 * Every bore these listings carry that the article's title or slug names, as
 * bore_key()s.
 *
 * A slug cannot say "12.7": it says "12-7mm", which also reads as "7mm" after
 * a 12. So the slug is read against the bores that actually exist — 12-7mm is
 * 12.7 where some listing carries 12.7, and "r6-6mm" is 6 because nothing
 * carries 6.6.
 *
 * @return list<string>
 */
function post_named_bores(array $post, array $listings): array
{
    $carried = [];
    foreach ($listings as $listing) {
        foreach (product_bores($listing) as $b) $carried[bore_key(bore_value($b['name']))] = true;
    }
    if (!$carried) return [];

    $named = [];
    if (preg_match_all('~(?<![\d.,])(\d+(?:[.,]\d+)?)\s*mm\b~i', (string) ($post['title'] ?? ''), $m)) {
        foreach ($m[1] as $n) $named[bore_key((float) str_replace(',', '.', $n))] = true;
    }
    if (preg_match_all('~(?<![0-9])(?:(\d+)-)?(\d+)mm(?![a-z0-9])~', lower((string) ($post['slug'] ?? '')), $m, PREG_SET_ORDER)) {
        foreach ($m as $hit) {
            $whole = $hit[1] !== '' ? bore_key((float) ($hit[1] . '.' . $hit[2])) : '';
            $named[$whole !== '' && isset($carried[$whole]) ? $whole : bore_key((float) $hit[2])] = true;
        }
    }

    return array_map('strval', array_keys(array_intersect_key($named, $carried)));
}

/** A bore as a key two spellings of it share: 12.7, "12,7" and 12.70 are one. */
function bore_key(float $mm): string
{
    return (string) (int) round($mm * 100);
}

/**
 * What an article refers to: ['products' => slugs, 'groups' => models,
 * 'cats' => category slugs]. The products are the ones the page itself shows
 * (post_products()) and any the author linked in the text; the categories are
 * the ones those products live in, or the one the article is about when it is
 * about no single hose (post_category()).
 */
function post_topics(array $post): array
{
    static $known = [];
    $slug = (string) ($post['slug'] ?? '');
    if ($slug !== '' && isset($known[$slug])) return $known[$slug];

    $products = [];
    foreach (post_products($post) as $shown) $products[(string) $shown['slug']] = $shown;
    if (preg_match_all('~<a\s[^>]*href="(?:https?://[^/"]+)?/product/([^/"?#]+)/?"~i', (string) ($post['content'] ?? ''), $m)) {
        foreach ($m[1] as $linked) {
            if ($found = find_product(rawurldecode($linked))) $products[(string) $found['slug']] = $found;
        }
    }

    $groups = $cats = [];
    foreach ($products as $referred) {
        $groups[product_group($referred)] = true;
        if ($home = primary_category($referred)) $cats[(string) $home['slug']] = true;
    }
    if ($about = post_category($post)) $cats[(string) $about['slug']] = true;

    $topics = ['products' => array_keys($products), 'groups' => array_keys($groups), 'cats' => array_keys($cats)];
    if ($slug !== '') $known[$slug] = $topics;
    return $topics;
}

/** How much two articles have in common: a shared hose counts for most, then
    a shared model, then a shared category. Nought means nothing at all. */
function post_affinity(array $a, array $b): int
{
    $ta = post_topics($a);
    $tb = post_topics($b);
    $sameProducts = count(array_intersect($ta['products'], $tb['products']));
    $sameGroups   = count(array_intersect($ta['groups'], $tb['groups']));
    return 4 * $sameProducts
         + 3 * max(0, $sameGroups - $sameProducts)
         + 2 * count(array_intersect($ta['cats'], $tb['cats']));
}

/**
 * The "More from the blog" block of an article.
 *
 * It was the three newest articles, on every article: three of them had
 * nineteen links each from this block and sixteen had none. See
 * related_posts_plan().
 */
function related_posts(array $post, int $limit = 3): array
{
    $bySlug = array_column(all_posts(), null, 'slug');
    $out    = [];
    foreach (related_posts_plan($limit)[(string) $post['slug']] ?? [] as $slug) {
        if (isset($bySlug[$slug])) $out[] = $bySlug[$slug];
    }
    return $out;
}

/**
 * Which articles each article's block shows: [slug => [slug, ...]].
 *
 * Decided for all of them together, like related_plan() for products, and for
 * the same reason: nothing random, nothing per request, the same block on
 * every load until an article is added or the catalogue changes.
 *
 *   1. All but the last place go to the articles with the most in common
 *      (post_affinity()), newest first among equals.
 *   2. The last place goes to an article that fewer than two blocks have
 *      offered so far, the closest in subject of those; when nobody is short,
 *      to the next closest.
 *   3. Anything still short of two is then given a place in the block of the
 *      article closest to it, in exchange for one that is offered more than
 *      twice. With fewer than three articles there is nothing to share out.
 */
function related_posts_plan(int $limit = 3): array
{
    static $plans = [];
    if (isset($plans[$limit])) return $plans[$limit];

    $posts = all_posts();
    // newest first, and the stored order among articles of one day
    $order = array_keys($posts);
    usort($order, fn($a, $b) => [(string) ($posts[$b]['date'] ?? ''), $a] <=> [(string) ($posts[$a]['date'] ?? ''), $b]);

    $slugs = $rank = [];
    foreach ($order as $place => $at) {
        $slugs[]                         = (string) $posts[$at]['slug'];
        $rank[(string) $posts[$at]['slug']] = $place;
    }
    $bySlug = array_column($posts, null, 'slug');

    $close = [];
    foreach ($slugs as $from) {
        foreach ($slugs as $to) {
            if ($from !== $to) $close[$from][$to] = post_affinity($bySlug[$from], $bySlug[$to]);
        }
    }

    $plan    = array_fill_keys($slugs, []);
    $inbound = array_fill_keys($slugs, 0);
    $want    = 2;                                   // blocks that should offer each article

    foreach ($slugs as $from) {                     // 1. the closest
        $others = array_keys($close[$from] ?? []);
        usort($others, fn($a, $b) => [$close[$from][$b], $rank[$a]] <=> [$close[$from][$a], $rank[$b]]);
        foreach (array_slice($others, 0, max(0, $limit - 1)) as $to) {
            $plan[$from][] = $to;
            $inbound[$to]++;
        }
    }

    foreach ($slugs as $from) {                     // 2. the last place
        if (count($plan[$from]) >= $limit) continue;
        $others = array_values(array_diff(array_keys($close[$from] ?? []), $plan[$from]));
        if (!$others) continue;
        usort($others, fn($a, $b) =>
            [$inbound[$a] < $want ? 0 : 1, $close[$from][$b], $inbound[$a], $rank[$a]]
            <=> [$inbound[$b] < $want ? 0 : 1, $close[$from][$a], $inbound[$b], $rank[$b]]);
        $plan[$from][] = $others[0];
        $inbound[$others[0]]++;
    }

    foreach ($slugs as $short) {                    // 3. nobody left with fewer than two
        $guard = count($slugs);
        while ($inbound[$short] < $want && $guard-- > 0) {
            $best = null;
            foreach ($slugs as $from) {
                if ($from === $short || in_array($short, $plan[$from], true)) continue;
                foreach ($plan[$from] as $slot => $to) {
                    if ($inbound[$to] <= $want) continue;
                    // give up the least related article of the closest block
                    $key = [-$close[$from][$short], $close[$from][$to], -$inbound[$to], $rank[$from], $slot];
                    if ($best === null || ($key <=> $best[0]) < 0) $best = [$key, $from, $slot, $to];
                }
            }
            if ($best === null) break;
            [, $from, $slot, $gone] = $best;
            $plan[$from][$slot] = $short;
            $inbound[$gone]--;
            $inbound[$short]++;
        }
    }

    return $plans[$limit] = $plan;
}

/**
 * The articles written about a product, for the "Guides for this hose" block
 * on its page: the ones that are ABOUT this very listing first (it leads the
 * hoses the article shows), then the ones that merely show it, then the ones
 * about another listing of the same model, newest first within each. Empty
 * when there are none, and the page then prints no block.
 */
function product_guides(array $product, int $limit = 4): array
{
    $slug  = (string) ($product['slug'] ?? '');
    $group = product_group($product);

    $found = [];
    foreach (all_posts() as $at => $article) {
        $topics = post_topics($article);
        if (($topics['products'][0] ?? null) === $slug)       $found[] = [0, $article, $at];
        elseif (in_array($slug, $topics['products'], true))  $found[] = [1, $article, $at];
        elseif (in_array($group, $topics['groups'], true))   $found[] = [2, $article, $at];
    }
    usort($found, fn($a, $b) => [$a[0], (string) ($b[1]['date'] ?? ''), $a[2]]
                             <=> [$b[0], (string) ($a[1]['date'] ?? ''), $b[2]]);

    return array_slice(array_column($found, 1), 0, $limit);
}

/**
 * The articles about what a category sells, for "Guides for this range" on
 * its page. Category pages sit at position 40-58 with nothing to read but a
 * product grid, while the articles about the same hoses rank on page one; a
 * link between them helps both. Ranked by how many of the category's
 * products an article covers, then newest. Empty means no block.
 */
function category_guides(array $category, int $limit = 3): array
{
    $count = [];
    $byKey = [];
    foreach (products_in_category((string) ($category['slug'] ?? '')) as $p) {
        foreach (product_guides($p, 8) as $article) {
            $k = (string) ($article['slug'] ?? '');
            if ($k === '') continue;
            $count[$k] = ($count[$k] ?? 0) + 1;
            $byKey[$k] = $article;
        }
    }
    $keys = array_keys($count);
    usort($keys, fn($a, $b) => [$count[$b], (string) ($byKey[$b]['date'] ?? ''), $a]
                           <=> [$count[$a], (string) ($byKey[$a]['date'] ?? ''), $b]);
    return array_map(fn($k) => $byKey[$k], array_slice($keys, 0, $limit));
}

/** Two listings of one hose, told apart only by bore, length or a rename. */
function same_family(array $a, array $b): bool
{
    $sa = (string) ($a['slug'] ?? '');
    $sb = (string) ($b['slug'] ?? '');
    if ($sa === '' || $sa === $sb) return true;

    $fa = (string) ($a['family'] ?? '');
    $fb = (string) ($b['family'] ?? '');
    if ($fa !== '' && $fa === $fb) return true;

    /* A renamed listing keeps the old slug as the head of the new one —
       submersible-fuel-hose-sae-j30-r10 and the same slug with "-0-5m-50m"
       after it are one hose, and the shorter one redirects. Offering both is
       offering one, twice. */
    return str_starts_with($sa, $sb . '-') || str_starts_with($sb, $sa . '-');
}

/**
 * The standfirst under an article's headline, ending on a finished sentence.
 *
 * Three excerpts in data/posts.php were cut at a character count and stop
 * dead — "...are specially designed for" — on the article with the most
 * impressions the site has. The reader sees it before anything else.
 *
 * Rebuilt here rather than in the file: deploy.sh copies data/ once and never
 * again, so an edit there would never reach the server. Whole sentences only,
 * taken from the article's own opening when its excerpt cannot supply one.
 */
function post_lede(array $post, int $most = 240): string
{
    $tidy = fn(string $s) => trim(preg_replace('~\s+~', ' ', html_entity_decode(strip_tags($s))));

    $excerpt = $tidy((string) ($post['excerpt'] ?? ''));
    // a finished sentence ends on punctuation, and not on a word that needs one
    $whole = fn(string $s) => $s !== ''
        && preg_match('~[.!?]["\')]?$~', $s)
        && !preg_match('~\b(where|which|that|and|but|or|with|for|from|to|of|in|on|at|by|as'
                     . '|is|are|was|were|be|the|a|an|its|their|this|such)\s*[.!?]$~i', $s);

    if ($whole($excerpt)) return $excerpt;

    /* Somebody wrote the excerpt, so keep as much of it as finishes properly
       and drop only the hanging fragment. Rebuilding from the body instead
       was the first attempt and it was worse: on the couplings article it
       reprinted the opening paragraph, so the page said the same thing twice
       before the reader got anywhere. */
    $sentences = $excerpt === '' ? [] : preg_split('~(?<=[.!?])\s+~', $excerpt);
    $kept = '';
    foreach ($sentences as $sentence) {
        if (!$whole($sentence)) break;             // the first unfinished one ends it
        $kept = $kept === '' ? $sentence : $kept . ' ' . $sentence;
    }
    if ($whole($kept)) return $kept;

    /* Not one finished sentence, but still a readable clause: cut at the last
       dash, semicolon or comma and close it. "…a premium-grade, kink-free
       watering solution—perfect for" becomes "…watering solution." Preferred
       over the body because reprinting the opening makes the page say the
       same thing twice. */
    if (preg_match('~^(.{60,}?)\s*[—–;,][^—–;,]*$~u', $excerpt, $m)) {
        $clause = rtrim($m[1], " \t—–;,");
        if ($whole($clause . '.')) return $clause . '.';
    }

    /* Nothing usable in the excerpt at all. Only now take the article's own
       opening, trimmed to whole sentences. */
    $source = $tidy((string) ($post['content'] ?? ''));
    if ($source === '') return $excerpt;

    $out = '';
    foreach (preg_split('~(?<=[.!?])\s+~', $source) as $sentence) {
        $next = $out === '' ? $sentence : $out . ' ' . $sentence;
        if ($out !== '' && mb_strlen($next) > $most) break;
        $out = $next;
        if (mb_strlen($out) >= $most) break;
    }
    return $whole($out) ? $out : $excerpt;
}

/**
 * Links the first mention of a hose standard in an article to the hose that
 * meets it.
 *
 * Twenty articles carry no link at all in their prose. The card beneath the
 * text is a path to the product, but it is a path the reader reaches after
 * five hundred words, and a link in the body is worth more than a card below
 * it both to a reader and to a crawler.
 *
 * Only standards, and only the first mention of each: "SAE J30 R10" means one
 * thing and cannot be mislinked, which is not true of "fuel hose". Only when
 * the article's OWN best-matching product names that standard, so the target
 * is never an arbitrary pick out of thirteen bores. Occurrences already inside
 * a link, and anything in a heading, are left alone.
 */
function link_standards(string $html, array $products, int $limit = 2): string
{
    if (!$products) return $html;

    $targets = [];
    foreach ($products as $p) {
        if (!preg_match_all('~\b(SAE\s?J\d+\s?R\d+|DIN\s?\d{4,5}(?:\s?[AB])?)\b~i',
                            (string) ($p['name'] ?? ''), $m)) continue;
        foreach ($m[1] as $s) {
            $key = strtoupper(preg_replace('~\s+~', ' ', $s));
            $targets[$key] = $targets[$key] ?? product_url($p);
        }
    }
    if (!$targets) return $html;

    /* Split on tags so replacement only ever touches text nodes, and track
       whether we are inside an <a> or a heading — rewriting inside either
       produces a nested link or a linked headline, both wrong. */
    $parts  = preg_split('~(<[^>]+>)~', $html, -1, PREG_SPLIT_DELIM_CAPTURE);
    $depth  = 0;
    $done   = 0;
    $hit    = [];

    foreach ($parts as $i => $part) {
        if ($part === '' ) continue;
        if ($part[0] === '<') {
            if (preg_match('~^<\s*(a|h[1-6])\b~i', $part))      $depth++;
            elseif (preg_match('~^<\s*/\s*(a|h[1-6])\b~i', $part)) $depth = max(0, $depth - 1);
            continue;
        }
        if ($depth > 0 || $done >= $limit) continue;

        foreach ($targets as $code => $url) {
            if ($done >= $limit || isset($hit[$code])) continue;
            /* "DIN 73379 B" is how the product is named and "DIN 73379" is
               how the article writes it — same standard, and only one hose
               here meets it. The type letter is optional, the number never
               is, so R6 can still never be read as R10. */
            $body    = preg_replace('~\s+(?=[AB]$)~', '\s*', preg_quote($code, '~'));
            $body    = preg_replace('~\\\\s\*([AB])$~', '(?:\s*$1)?', $body);
            $pattern = '~\b' . preg_replace('~\s+~', '\s*', $body) . '\b~i';
            $part = preg_replace_callback($pattern, function ($m) use ($url, &$done, &$hit, $code) {
                if (isset($hit[$code])) return $m[0];      // first mention only
                $hit[$code] = true;
                $done++;
                return '<a href="' . e($url) . '">' . $m[0] . '</a>';
            }, $part, 1);
        }
        $parts[$i] = $part;
    }
    return implode('', $parts);
}

/**
 * The category an article is about, when no single product is.
 *
 * post_products() is deliberately strict — most of a product's name has to be
 * present and a distinctive word has to be in the title — because a loose rule
 * matched the acetylene article to the oil delivery hose. The cost of that
 * strictness is three articles that match nothing: one about hose couplings,
 * which is a commercial search with four clamp ranges behind it, one about
 * rubber hoses with twenty-six, and one about composite hose for chemical
 * transfer. They ranked and then sent the reader back to Google.
 *
 * A category is the honest answer there. The article is about a kind of hose,
 * not a particular one, so it offers the kind.
 */
function post_category(array $post): ?array
{
    // couplings/coupling, hoses/hose, chemicals/chemical — one rule, both ways
    $stem = fn(string $w) => rtrim($w, 's');
    $words = fn(string $s) => array_filter(
        array_map($stem, preg_split('/[^a-z0-9]+/', lower(strip_tags($s))) ?: []),
        fn($w) => strlen($w) > 2);

    $title = $words((string) ($post['title'] ?? ''));
    $body  = $words((string) ($post['content'] ?? ''));
    if (!$title) return null;

    /* Words every category shares carry no information: "hose" is in half of
       them, so matching on it alone would hand every article the same one. */
    $common = [];
    foreach (all_categories() as $c) {
        foreach (array_unique($words((string) ($c['name'] ?? ''))) as $w) {
            $common[$w] = ($common[$w] ?? 0) + 1;
        }
    }

    $best = null;
    $top  = 0.0;
    foreach (all_categories() as $c) {
        $name = array_unique($words((string) ($c['name'] ?? '')));
        if (!$name) continue;

        $score = 0.0;
        $named = false;
        foreach ($name as $w) {
            $rare = ($common[$w] ?? 1) === 1;
            if (in_array($w, $title, true)) { $score += $rare ? 4 : 1; if ($rare) $named = true; }
            elseif (in_array($w, $body, true)) { $score += $rare ? 1 : 0.25; }
        }

        // the distinctive word must be in the TITLE, as with post_products()
        if (!$named || $score <= $top) continue;
        if (!products_in_category((string) $c['slug'])) continue;
        $top  = $score;
        $best = $c;
    }
    return $best;
}

/**
 * A stable identifier for one product, for structured data.
 *
 * Every product carries a WooCommerce id and not one carries a SKU, so
 * Google is offered a Product with nothing to identify it by — and an
 * identifier is what lets a merchant listing be recognised as the same item
 * from one crawl to the next. Derived from the id rather than invented,
 * because the id is already stable and already unique.
 *
 * WHATEVER SCHEME IS CHOSEN HERE IS PERMANENT. Changing it later reads as a
 * different item and throws away whatever history that item has built up. A
 * SKU typed into the admin always wins, so the shop can adopt its own numbers
 * without this getting in the way.
 *
 * Not shown on the page: the spec table still prints only a SKU somebody
 * actually entered, because a number the shop has never seen is not a number
 * it can be asked about on the telephone.
 */
function product_sku(array $p): string
{
    $own = trim((string) ($p['sku'] ?? ''));
    if ($own !== '') return $own;

    $id = (int) ($p['id'] ?? 0);
    return $id > 0 ? 'ARG-' . $id : '';
}
