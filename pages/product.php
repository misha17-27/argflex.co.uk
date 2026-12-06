<?php
/**
 * Single product: gallery, spec table, variant picker, description, related.
 * @var array $product
 */
declare(strict_types=1);

/* Past this many options, chips stop helping: ten bores wrap to three ragged
   lines and push the button below the fold, and picking one out of a block
   that size is slower than reading a list. Under it every choice is visible
   at once, which is quicker. The quick-view popup uses the same figure. */
const SWATCH_MAX = 6;

$p        = $product;
$specs    = parse_specs($p['short']);
$primary  = primary_category($p);
$parent   = $primary && $primary['parent'] !== '' ? find_category($primary['parent']) : null;
$related  = related_products($p, 4);
$img      = $p['images'][0] ?? null;

$crumbs = [];
if ($parent)  $crumbs[] = ['label' => $parent['name'],  'url' => category_url($parent)];
if ($primary) $crumbs[] = ['label' => $primary['name'], 'url' => category_url($primary)];
$crumbs[] = ['label' => $p['name']];

$metaBits = array_slice(array_map(fn($s) => $s['label'] . ': ' . $s['value'], $specs), 0, 2);

$schema = [
    '@context'    => 'https://schema.org',
    '@type'       => 'Product',
    'name'        => $p['name'],
    /* Plain text, as the page shows it: entities decoded (&#8217; was reaching
       the markup as six characters), line breaks collapsed, and cut at a
       sentence or word rather than mid-word. */
    'description' => snippet(html_entity_decode(strip_tags(preg_replace(
                         '~<(?:br|/p|/li|/div|/h[1-6]|/tr|/td)\b[^>]*>~i', ' ', (string) $p['short'])),
                         ENT_QUOTES | ENT_HTML5, 'UTF-8'), 400),
    'url'         => SITE_URL . product_url($p),
    'brand'       => ['@type' => 'Brand', 'name' => SITE_NAME],
];
if ($img) $schema['image'] = SITE_URL . '/' . $img;

/* What it is made of and, for a listing that is one bore, its size — both
   already on the page in the specification, and both what a buyer filters
   by. A listing sold in several bores claims none: one size would be wrong
   for the rest. */
foreach ($specs as $spec) {
    if (preg_match('~^(tube|tube and cover|inner tube|material|lining)$~i', trim((string) $spec['label']))) {
        $schema['material'] = rtrim(snippet((string) $spec['value'], 100), '. ');   // whole words
        break;
    }
}
foreach ((array) ($p['attrs'] ?? []) as $attr) {
    if (!preg_match('~\b(bore|inner diameter|diameter|size|id)\b~i', (string) ($attr['name'] ?? ''))) continue;
    $boreTerms = (array) ($attr['terms'] ?? []);
    if (count($boreTerms) === 1 && preg_match('~\d~', (string) ($boreTerms[0]['name'] ?? ''))) {
        $schema['size'] = (string) $boreTerms[0]['name'];
    }
    break;
}

/* Something to identify the item by. Not one product in the catalogue carries
   a SKU, so every Product block was offered to Google with nothing to
   recognise it by from one crawl to the next — see product_sku(), which falls
   back to the product's own id. */
if (($sku = product_sku($p)) !== '') $schema['sku'] = $sku;

/* One Offer per option, each with its own price, name and availability — see
   product_offers_schema() for why this is no longer an AggregateOffer, and
   for what is deliberately not claimed about tax, delivery and returns. */
$offers = product_offers_schema($p);
if ($offers) $schema['offers'] = count($offers) === 1 ? $offers[0] : $offers;

$headline = price_headline($p);

// Only claim a rating when there is one. An aggregateRating with no reviews
// behind it is invalid structured data and Google is right to distrust it.
if (reviews_enabled() && ($rvSchema = rating_summary($p['slug']))) {
    $schema['aggregateRating'] = [
        '@type'       => 'AggregateRating',
        'ratingValue' => (string) $rvSchema['average'],
        'reviewCount' => (string) $rvSchema['count'],
        'bestRating'  => '5',
        'worstRating' => '1',
    ];
    $schema['review'] = array_map(fn($r) => [
        '@type'         => 'Review',
        'author'        => ['@type' => 'Person', 'name' => $r['author']],
        'datePublished' => $r['created'],
        'reviewBody'    => clip($r['body'], 500),
        'reviewRating'  => ['@type' => 'Rating', 'ratingValue' => (string) (int) $r['rating'],
                            'bestRating' => '5', 'worstRating' => '1'],
    ], array_slice(product_reviews($p['slug']), 0, 8));
}

set_page([
    'title'       => $p['name'] . ' — ' . SITE_NAME,
    'description' => clip($metaBits ? implode('. ', $metaBits) : strip_tags($p['short']), 160),
    'crumbs'      => $crumbs,
    'preload'     => $img ? '/' . $img : null,
    'image'       => $img ? SITE_URL . '/' . $img : null,
    /* "product" is a claim that there is something here to buy at a price.
       The eight quoted on request made it with no price anywhere on the
       page; they are pages about a product, which is what "website" says. */
    'og_type'     => $offers ? 'product' : 'website',

    /* A PRODUCT WITH NO PRICE IS NOT A PRODUCT GOOGLE CAN LIST.
       Eight of these are "price on request" — the four clamp ranges, the LPG
       hose, the silicone, the oil delivery hose and one PVC tube — and they
       have been emitting a Product block with no offer in it, which is
       invalid: an offer is what a Product is for. Eight warnings in Search
       Console saying nothing the shop can act on, on pages that are perfectly
       good pages otherwise. The Organization block and the breadcrumbs still
       go out; only the claim that this is a purchasable item is dropped, and
       it comes back the moment a price is entered. */
    'schema'      => $offers ? [$schema] : [],
]);

/* One product looked at. Queued, not sent: nothing reaches Google or Meta
   until the visitor has agreed — see inc/tracking.php. */
track_event('view_item', [
    'value' => round(((int) effective_min($p)) / 100, 2),
    'items' => [track_item($p)],
]);

require ROOT_DIR . '/inc/header.php';
require_once ROOT_DIR . '/inc/tracking.php';   // what Google and Meta are told
?>

<section class="product">
  <div class="wrap">
    <div class="p-grid">
      <div class="p-media">
        <div class="p-main">
          <?php if ($img): ?>
            <img id="p-img" src="/<?= e($img) ?>" alt="<?= e($p['name']) ?>" width="756" height="588" fetchpriority="high">
          <?php endif; ?>
        </div>
        <?php if (count($p['images']) > 1): ?>
          <div class="p-thumbs">
            <?php /* A photo's tile repeats the photo above it and stays
                     alt="". The specification card is a different picture and
                     is named — see product_image_alt(). data-alt goes with
                     data-src: site.js puts both on the large image, so the
                     card is not announced under the photo's name once it is
                     the one on show. */ ?>
            <?php foreach ($p['images'] as $i => $src): ?>
              <?php $tileAlt = product_image_alt($p, (string) $src); ?>
              <button type="button" class="<?= $i === 0 ? 'on' : '' ?>" data-src="/<?= e($src) ?>"
                      data-alt="<?= e($tileAlt !== '' ? $tileAlt : $p['name']) ?>"
                      aria-label="<?= $tileAlt !== '' ? 'View the specification' : 'View image ' . ($i + 1) ?>">
                <img src="/<?= e($src) ?>" alt="<?= e($tileAlt) ?>" loading="lazy" width="90" height="68">
              </button>
            <?php endforeach; ?>
          </div>
        <?php endif; ?>
      </div>

      <div class="p-info">
        <span class="eyebrow"><?= e(product_cat_label($p)) ?></span>
        <h1><?= e($p['name']) ?></h1>

        <?php if (!product_in_stock($p)): ?>
          <p class="p-oos">Out of stock at the moment — tell us what you need and we will confirm when it is back.</p>
        <?php endif; ?>

        <?php if (reviews_enabled() && ($rvTop = rating_summary($p['slug']))): ?>
          <a class="p-rating" href="#reviews" data-tab-jump="reviews">
            <?= stars((float) $rvTop['average']) ?>
            <span><?= (int) $rvTop['count'] ?> review<?= $rvTop['count'] === 1 ? '' : 's' ?></span>
          </a>
        <?php endif; ?>

        <?php /* Price, what the price is per, and whether it is on the shelf
                 all on one line. Three stacked blocks pushed the options and
                 the button below the fold on a laptop, and none of the three
                 is long enough to need a line of its own. */ ?>
        <?php $stockNow = stock_state($p); ?>
        <div class="p-price">
          <?php if ($headline['was'] !== ''): ?><s><?= e($headline['was']) ?></s><?php endif; ?>
          <b><?= e($headline['price']) ?></b>
          <?php if (on_sale($p)): ?><span class="p-save"><?= (int) sale_percent($p) ?>% off</span><?php endif; ?>
          <?php /* What the figure is FOR. This said "Per metre" under a range
                   whose top was a fifty-metre coil — see price_headline().
                   data-price-note, because once an option is chosen the
                   figure is that option's and so are these words: update()
                   in site.js writes the option's own "per" and the suffix,
                   and puts this text back when nothing is chosen. */ ?>
          <?php if ($offers): ?>
            <small data-price-note data-suffix="<?= e(price_suffix()) ?>"><?= e(price_headline_note($headline)) ?></small>
          <?php else: ?>
            <small>Contact us for a quotation</small>
          <?php endif; ?>
          <?php /* data-stock, because on a product sold in options this line
                   belongs to whichever option is chosen — see the variant map
                   below and update() in site.js. The suffix is the product's
                   own and is left out of what the browser rewrites. */ ?>
          <?php if ($stockNow['state'] !== 'out'): ?>
            <span class="p-stock <?= e($stockNow['state']) ?>" data-stock
                  data-base-state="<?= e($stockNow['state']) ?>"
                  data-base-label="<?= e($stockNow['label']) ?>"><?= e($stockNow['label']) ?></span>
            <?php /* Kept out of the span above: that one is rewritten as the
                     option changes, and one per order is the product's rule
                     whichever option that is. */ ?>
            <?php if (!empty($p['sold_individually'])): ?><small>One per order</small><?php endif; ?>
          <?php endif; ?>
        </div>

        <?php /* The specification used to sit between the price and the
                 options, so on anything with two attributes the button was
                 below the fold. It reads better after the total anyway: the
                 price and the size decide whether to look at all, and the
                 standards and temperature range are what confirm the choice. */ ?>

        <?php
        /* Share sits in the buy row, beside Add to cart, because that is where
           somebody is when they decide to send the page to whoever asked them
           to price the job. Built once here rather than written out in both
           branches below — two copies of it would drift. */
        $shareButton =
            '<button class="pill share" type="button" data-share'
          . ' data-title="' . e($p['name']) . '"'
          . ' data-url="' . e(SITE_URL . product_url($p)) . '">'
          . '<svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor"'
          . ' stroke-width="1.9" aria-hidden="true"><circle cx="18" cy="5" r="2.6"/>'
          . '<circle cx="6" cy="12" r="2.6"/><circle cx="18" cy="19" r="2.6"/>'
          . '<path d="M8.3 10.8l7.4-4.3M8.3 13.2l7.4 4.3"/></svg>'
          . '<span>Share</span></button>';
        ?>

        <?php
        /* The family row belongs to all four arms below, not just the one
           that sells variations. It lived inside that arm, so a member that
           went out of stock — or is priced on request, or has a single price —
           lost the picker entirely, while every sibling's picker went on
           linking into it exactly as before. That is the one page state where
           offering a different bore matters most.

           $familyStandalone renders it where there is no <form> to hang it
           on; the variants arm draws its own, merged with the real swatches. */
        /* The sibling listings as plain links: see family_links() for why the
           picker alone does not link them. $chips says the picker on this page
           is drawn as chips, which are links already, so only a listing the
           chips leave out is repeated here; under a <select> it is all of
           them. data-family-jump is what site.js looks for to carry the
           chosen length along — the href itself stays the canonical URL. */
        $familyAlso = function (array $p, bool $chips): void {
            $linked = [];
            if ($chips) {
                foreach (family_options($p) as $opt) {
                    if (!$opt['mine']) $linked[] = (string) $opt['url'];
                }
            }
            $links = family_links($p, $linked);
            if (!$links) return;
            ?>
            <div class="sw-also">
              <span>Also in:</span>
              <?php foreach ($links as $link): ?>
                <a href="<?= e($link['url']) ?>" data-family-jump
                   title="<?= e($link['product']) ?>"><?= e($link['label']) ?></a>
              <?php endforeach; ?>
            </div>
            <?php
        };

        $familyStandalone = function (array $p) use ($familyAlso): void {
            $opts = family_options($p);
            if (!$opts) return;
            ?>
            <div class="swatches">
              <div class="sw-row" data-attr="<?= e(family_axis($p)) ?>" data-family-only>
                <span class="sw-label"><?= e(family_axis($p)) ?></span>
                <div class="sw-opts">
                  <?php foreach ($opts as $opt): ?>
                    <?php if ($opt['mine']): ?>
                      <button type="button" class="sw on" aria-pressed="true"
                              data-value="<?= e($opt['slug']) ?>"><?= e($opt['name']) ?></button>
                    <?php else: ?>
                      <a class="sw sw-away" href="<?= e($opt['url']) ?>" data-family-jump
                         title="<?= e($opt['product']) ?>"><?= e($opt['name']) ?></a>
                    <?php endif; ?>
                  <?php endforeach; ?>
                  <?php $familyAlso($p, true); ?>
                </div>
              </div>
            </div>
            <?php
        };
        ?>

        <?php if (!product_in_stock($p)): ?>
          <?php $familyStandalone($p); ?>
          <div class="p-actions">
            <a class="btn btn-primary" href="/contacts/?product=<?= e($p['slug']) ?>">Ask about availability</a>
            <?= $shareButton ?>
          </div>
        <?php elseif ($p['variants']):
            $variantMap = [];
            foreach ($p['variants'] as $v) {
                /* Each option answers about its own stock, not the product's.
                   The page opens on one of them, so the line beside the price
                   has to change with the choice — a 0.5 m offcut on the shelf
                   and a sold-out 50 m coil are one page, and only one of the
                   two is true at a time. */
                $vStock = stock_state(with_variant($p, $v));
                $variantMap[$v['key']] = [
                    'price' => variant_price($v, $p),          // what it costs today
                    'was'   => variant_price($v, $p) < (int) $v['price'] ? (int) $v['price'] : 0,
                    'label' => $v['label'],
                    // "per metre" or "for a 50m length": what that price buys
                    'per'   => option_per_words(option_length($p, $v)),
                    // its own picture, when it has one
                    'image' => ($v['image'] ?? '') !== '' ? '/' . ltrim((string) $v['image'], '/') : '',
                    'state' => $vStock['state'],
                    'stock' => $vStock['label'],
                    'buy'   => $vStock['state'] !== 'out',
                    // what one order may take of THIS option, 0 for no limit
                    'max'   => stock_ceiling(with_variant($p, $v)),
                ];
            }
            $pickable = array_values(array_filter($p['attrs'], fn($a) => $a['variation'] && $a['terms']));
            // an attribute with a single option is fixed, so preselect it
        ?>
          <form class="p-buy" data-buy data-variants='<?= e(json_encode($variantMap, JSON_UNESCAPED_UNICODE)) ?>'>
            <div class="swatches">
              <?php
                // Each product opens on a chosen combination, the way it does
                // on the live shop — the page arrives priced rather than
                // asking before it will say anything. One attribute with a
                // single option is fixed and preselects itself regardless.
                $opensOn = (array) ($p['default_attrs'] ?? []);
              ?>
              <?php
                /* This model may be sold as several listings, one per bore —
                   thirteen of the SAE J30 R6 are. They stay separate URLs
                   because each of them is indexed, so the page offers the
                   whole family: its own bores as swatches, a sibling's as a
                   link to the sibling. See inc/families.php. */
                $familyOpts = family_options($p);
                $familyAxis = $familyOpts ? family_axis($p) : '';
                $keepLength = requested_length($p);

                /* On these thirteen the bore is not a variation attribute —
                   each listing has exactly one, so there is nothing to vary
                   and it never appears in $pickable. Without this the family
                   row was simply not drawn, which is how the whole feature
                   rendered nothing on the products it was built for. */
                $axisIsPickable = false;
                foreach ($pickable as $a) {
                    if ($familyAxis !== '' && $a['name'] === $familyAxis) $axisIsPickable = true;
                }
                if ($familyAxis !== '' && !$axisIsPickable) {
                    array_unshift($pickable, ['name' => $familyAxis, 'terms' => [], 'variation' => false]);
                }
              ?>
              <?php foreach ($pickable as $a):
                  $isAxis  = $familyAxis !== '' && $a['name'] === $familyAxis;
                  $single  = !$isAxis && count($a['terms']) === 1;
                  $default = (string) ($opensOn[$a['name']] ?? '');
                  // A length carried over from a sibling beats the product's own default
                  if ($keepLength !== '' && stripos($a['name'], 'length') !== false) {
                      $default = $keepLength;
                  }
                  /* A bore row that exists only to offer the family is
                     navigation, not an axis of this product's variations —
                     its value is in no variation key, so counting it as a
                     choice made every combination look unstocked. */
                  $familyOnly = $isAxis && empty($a['variation']); ?>
                <div class="sw-row" data-attr="<?= e($a['name']) ?>"<?= $familyOnly ? ' data-family-only' : '' ?>>
                  <span class="sw-label"><?= e($a['name']) ?></span>
                  <div class="sw-opts">
                    <?php if ($isAxis && count($familyOpts) > SWATCH_MAX): ?>
                      <?php /* Ten bores wrap to three ragged lines and push the
                               button out of the window. A list is quicker to
                               read and quicker to pick from at that size.
                               "go:" marks a bore sold as its own listing —
                               site.js follows it, carrying the chosen length. */ ?>
                      <select class="sw-sel" data-attr-select="<?= e($a['name']) ?>"
                              aria-label="<?= e($a['name']) ?>">
                        <?php foreach ($familyOpts as $opt):
                            $on = $opt['mine'] && (count(product_bores($p)) === 1
                                                   || $opt['slug'] === $default
                                                   || count($familyOpts) === 1); ?>
                          <option value="<?= $opt['mine'] ? e($opt['slug']) : 'go:' . e($opt['url']) ?>"
                                  <?= $on ? 'selected' : '' ?>><?= e($opt['name']) ?></option>
                        <?php endforeach; ?>
                      </select>
                      <?php /* A <select> option is not a link. Turning the row
                               into a list therefore took twelve internal links
                               per page off a site whose whole constraint is
                               search — quietly, since the page looks fine. They
                               were put back inside <noscript>, which was no
                               repair: Google does not take links from
                               <noscript> in a page body. So they are an
                               ordinary row under the list, for everybody. */ ?>
                      <?php $familyAlso($p, false); ?>
                    <?php elseif ($isAxis): ?>
                      <?php foreach ($familyOpts as $opt): ?>
                        <?php if ($opt['mine']): ?>
                          <?php $on = count($familyOpts) === 1
                                   || $opt['slug'] === $default
                                   || (count(product_bores($p)) === 1); ?>
                          <button type="button" class="sw<?= $on ? ' on' : '' ?>"
                                  data-value="<?= e($opt['slug']) ?>"
                                  aria-pressed="<?= $on ? 'true' : 'false' ?>"><?= e($opt['name']) ?></button>
                        <?php else: ?>
                          <?php /* The plain URL, which is also its canonical one.
                                   The chosen length is appended by site.js when
                                   the link is followed, so somebody on 50 m of
                                   the 10 mm lands on 50 m of the 16 mm — without
                                   putting 156 parameterised copies of pages that
                                   already exist in front of a crawler. */ ?>
                          <a class="sw sw-away" href="<?= e($opt['url']) ?>"
                             data-family-jump
                             title="<?= e($opt['product']) ?>"><?= e($opt['name']) ?></a>
                        <?php endif; ?>
                      <?php endforeach; ?>
                      <?php $familyAlso($p, true); ?>
                    <?php elseif (count($a['terms']) > SWATCH_MAX): ?>
                      <select class="sw-sel" data-attr-select="<?= e($a['name']) ?>"
                              aria-label="<?= e($a['name']) ?>">
                        <?php foreach ($a['terms'] as $t): ?>
                          <option value="<?= e($t['slug']) ?>"
                                  <?= $t['slug'] === $default ? 'selected' : '' ?>><?= e($t['name']) ?></option>
                        <?php endforeach; ?>
                      </select>
                    <?php else: ?>
                      <?php foreach ($a['terms'] as $t):
                          $on = $single || $t['slug'] === $default; ?>
                        <button type="button" class="sw<?= $on ? ' on' : '' ?>"
                                data-value="<?= e($t['slug']) ?>"
                                aria-pressed="<?= $on ? 'true' : 'false' ?>"><?= e($t['name']) ?></button>
                      <?php endforeach; ?>
                    <?php endif; ?>
                  </div>
                </div>
              <?php endforeach; ?>
              <button type="button" class="sw-clear" data-clear hidden>
                <svg width="13" height="13" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.4"><path d="M6 6l12 12M18 6L6 18"/></svg>
                Clear
              </button>
            </div>
            <p class="sw-none" hidden>That combination is not stocked — <a href="/contacts/?product=<?= e($p['slug']) ?>">ask us about it</a>.</p>
            <?php /* Not the same sentence as the one above it. "Not stocked"
                     means we have never made that combination; this one means
                     we make it and it is off the shelf today, which is worth
                     asking about and worth waiting for. */ ?>
            <p class="sw-oos" hidden><b data-oos-label></b> is out of stock —
              <a href="/contacts/?product=<?= e($p['slug']) ?>">ask us when it is back</a>.</p>
            <div class="p-actions">
              <div class="qty">
                <button type="button" data-step="-1" aria-label="Decrease quantity">&minus;</button>
                <input type="number" name="qty" value="1" min="1" max="999" aria-label="Quantity">
                <button type="button" data-step="1" aria-label="Increase quantity">+</button>
              </div>
              <button class="btn btn-primary" type="submit"
                      data-add-to-cart
                      data-slug="<?= e($p['slug']) ?>"
                      data-title="<?= e($p['name']) ?>"
                      data-image="/<?= e($img ?? '') ?>">Add to cart</button>
              <?= $shareButton ?>
            </div>
            <p class="p-total" hidden>Total: <b>—</b></p>
            <?php require ROOT_DIR . '/partials/buy-extras.php'; ?>
          </form>
        <?php elseif ($p['price_min'] > 0): ?>
          <form class="p-buy" data-buy>
            <?php $familyStandalone($p); ?>
            <div class="p-actions">
              <div class="qty">
                <button type="button" data-step="-1" aria-label="Decrease quantity">&minus;</button>
                <input type="number" name="qty" value="1" min="1" max="999" aria-label="Quantity">
                <button type="button" data-step="1" aria-label="Increase quantity">+</button>
              </div>
              <button class="btn btn-primary" type="submit"
                      data-add-to-cart
                      data-slug="<?= e($p['slug']) ?>"
                      data-title="<?= e($p['name']) ?>"
                      data-price="<?= (int) effective_min($p) ?>"
                      data-max="<?= (int) stock_ceiling($p) ?>"
                      data-image="/<?= e($img ?? '') ?>">Add to cart</button>
              <?= $shareButton ?>
            </div>
            <p class="p-total" hidden>Total: <b>—</b></p>
            <?php require ROOT_DIR . '/partials/buy-extras.php'; ?>
          </form>
        <?php else: ?>
          <?php $familyStandalone($p); ?>
          <div class="p-actions">
            <a class="btn btn-primary" href="/contacts/?product=<?= e($p['slug']) ?>">Request a price</a>
            <?= $shareButton ?>
          </div>
        <?php endif; ?>

        <?php if ($specs): ?>
          <div class="p-facts">
            <?php foreach ($specs as $s): ?>
              <p><b><?= e($s['label']) ?>:</b> <?= e($s['value']) ?></p>
            <?php endforeach; ?>
          </div>
        <?php elseif ($p['short']): ?>
          <div class="p-facts p-short"><?= $p['short'] ?></div>
        <?php endif; ?>

        <?php /* Comparing, saving and asking sit together as pills under the
                 button rather than as a row of underlined links: they are the
                 same kind of thing and they are all secondary to buying.
                 Share is NOT among them — it moved up into the buy row, and
                 having it in both places would be two buttons doing one job. */ ?>
        <div class="p-actions-2">
          <?php if (compare_enabled()): ?>
            <a class="pill icon-only" rel="nofollow" href="/compare/?a=<?= e($p['slug']) ?>"
               title="Compare with another hose" aria-label="Compare with another hose">
              <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.9"><path d="M12 4v16M4 8h16"/><path d="M4 8l-2 6a3 3 0 0 0 6 0z"/><path d="M20 8l-2 6a3 3 0 0 0 6 0z" transform="translate(-2)"/></svg>
            </a>
          <?php endif; ?>
          <button class="pill icon-only" type="button" data-wishlist data-slug="<?= e($p['slug']) ?>"
                  title="Add to wishlist" aria-label="Add to wishlist">
            <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.9"><path d="M12 20s-7.5-4.6-7.5-9.4A4.1 4.1 0 0 1 12 7.6a4.1 4.1 0 0 1 7.5 3C19.5 15.4 12 20 12 20z"/></svg>
          </button>
          <a class="pill" href="/contacts/?product=<?= e($p['slug']) ?>">
            <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.9"><path d="M21 15a2 2 0 0 1-2 2H8l-4 3V6a2 2 0 0 1 2-2h13a2 2 0 0 1 2 2z"/></svg>
            <span>Ask about this</span>
          </a>
        </div>

        <ul class="p-meta">
          <?php if ($p['sku'] !== ''): ?>
            <li><span>SKU</span><b><?= e($p['sku']) ?></b></li>
          <?php endif; ?>
          <li><span>Categories</span><b>
            <?php $names = [];
              foreach ($p['cats'] as $slug) { if ($c = find_category($slug)) $names[] = '<a href="' . e(category_url($c)) . '">' . e($c['name']) . '</a>'; }
              echo implode(', ', $names) ?: '—';
            ?>
          </b></li>
          <li><span>Delivery</span><b>Dispatched from the UK</b></li>
        </ul>
      </div>
    </div>
  </div>
</section>

<section class="p-tabs">
  <div class="wrap">
    <div class="tabs-nav" role="tablist">
      <button class="on" type="button" role="tab" data-tab="desc">Description</button>
      <button type="button" role="tab" data-tab="spec">Additional information</button>
      <button type="button" role="tab" data-tab="ship">Delivery &amp; returns</button>
        <?php if (reviews_enabled()): ?>
          <?php $rvSummary = rating_summary($p['slug']); ?>
          <button type="button" role="tab" data-tab="reviews">Reviews<?= $rvSummary
              ? ' (' . (int) $rvSummary['count'] . ')' : '' ?></button>
        <?php endif; ?>
    </div>

    <div class="tab-panel on" data-panel="desc">
      <?php if ($p['desc']): ?>
        <div class="rich"><?= product_description_html($p) ?></div>
      <?php else: ?>
        <div class="rich"><?= $p['short'] ?: '<p>Technical details on request.</p>' ?></div>
      <?php endif; ?>
    </div>

    <div class="tab-panel" data-panel="spec">
      <table class="spec-table">
        <tbody>
          <?php foreach ($specs as $s): ?>
            <tr><th><?= e($s['label']) ?></th><td><?= e($s['value']) ?></td></tr>
          <?php endforeach; ?>
          <?php foreach ($p['attrs'] as $a): ?>
            <?php
              // Each size links to its own archive, the way the live shop
              // does — those pages are indexed, and this is how a crawler
              // reaches them from inside the site rather than only through
              // the sitemap.
              $axis = null;
              foreach (all_attributes() as $known) {
                  if ($known['name'] === $a['name']) { $axis = $known['slug']; break; }
              }
            ?>
            <tr><th><?= e($a['name']) ?></th>
                <td><?php foreach ($a['terms'] as $i => $t): ?><?= $i ? ', ' : '' ?><?php
                      /* A size only one product is made in has no listing: its
                         address 301s to that product. So the link goes where
                         the redirect would — and when that product is this
                         one, there is nothing to link to but the page the
                         reader is already on, and the size is printed bare. */
                      $sizeLink = $axis ? attribute_term_link($axis, (string) $t['slug']) : '';
                      if ($sizeLink !== '' && $sizeLink !== product_url($p)): ?><a href="<?= e($sizeLink) ?>"><?= e($t['name']) ?></a><?php
                      else: ?><?= e($t['name']) ?><?php endif; ?><?php endforeach; ?></td></tr>
          <?php endforeach; ?>
          <?php if ($p['weight'] !== ''): ?>
            <tr><th>Weight</th><td><?= e($p['weight']) ?> <?= e(setting('weight_unit')) ?></td></tr>
          <?php endif; ?>
          <?php
          $size = array_filter([$p['length'], $p['width'], $p['height']], fn($n) => $n !== '');
          ?>
          <?php if (count($size) === 3): ?>
            <tr><th>Dimensions</th><td><?= e(implode(' × ', $size)) ?> <?= e(setting('dimension_unit')) ?></td></tr>
          <?php endif; ?>
          <?php if ($p['shipping_class'] !== ''): ?>
            <tr><th>Shipping class</th><td><?= e($p['shipping_class']) ?></td></tr>
          <?php endif; ?>
          <?php if (!empty($p['sku'])): ?>
            <tr><th>SKU</th><td><?= e($p['sku']) ?></td></tr>
          <?php endif; ?>
          <?php if (!$specs && !$p['attrs']): ?>
            <tr><th>Details</th><td>Available on request — <a href="/contacts/">contact us</a>.</td></tr>
          <?php endif; ?>
        </tbody>
      </table>

      <?php if ($p['variants']): ?>
        <h2 class="pt-h">Price per option</h2>
        <table class="spec-table">
          <thead><tr><th>Option</th><th>Price<?= price_suffix() !== '' ? ' (' . e(price_suffix()) . ')' : '' ?></th></tr></thead>
          <tbody>
            <?php foreach ($p['variants'] as $v): ?>
              <tr><th><?= e($v['label']) ?></th>
                  <td><?php $now = variant_price($v, $p); ?>
                    <?php if ($now < (int) $v['price']): ?><s><?= e(money((int) $v['price'])) ?></s> <?php endif; ?>
                    <?= e(money($now)) ?></td></tr>
            <?php endforeach; ?>
          </tbody>
        </table>
      <?php endif; ?>
    </div>

    <?php if (reviews_enabled()): ?>
      <div class="tab-panel" data-panel="reviews">
        <?php require ROOT_DIR . '/partials/reviews.php'; ?>
      </div>
    <?php endif; ?>

    <div class="tab-panel" data-panel="ship">
      <div class="rich">
        <p>Stocked lines ordered before 14:00 on a working day are picked and packed the same day and dispatched from the UK. Cut lengths are prepared to order.</p>
        <p>Our refund and returns policy lasts 30 days from delivery. Items must be unused, in their original packaging and accompanied by proof of purchase. Cut-to-length hose prepared to your specification cannot be returned unless it is faulty.</p>
        <p>Full terms are on the <a href="/refund_returns/">refunds and returns</a> page, or call <a href="tel:<?= SITE_PHONE_HREF ?>"><?= SITE_PHONE ?></a>.</p>
      </div>
    </div>
  </div>
</section>

<?php
// Upsells: what the shop would rather sell instead of this. Drafts and
// anything out of stock are no use as a suggestion, so they are dropped.
$upsells = [];
foreach ((array) product_defaults($p)['upsells'] as $slug) {
    $other = find_product($slug);
    if ($other && product_in_stock($other)) $upsells[] = $other;
}
?>
<?php if ($upsells): ?>
<section style="border-top:1px solid var(--line)">
  <div class="wrap">
    <div class="sec-head">
      <div>
        <span class="eyebrow">Worth considering</span>
        <h2 style="margin-top:12px"><?= page_text('/product/', 'upsell_title', 'You might prefer') ?></h2>
      </div>
    </div>
    <div class="prods">
      <?php $viewing = $p; ?>
      <?php foreach ($upsells as $p) { include ROOT_DIR . '/partials/product-card.php'; } ?>
      <?php $p = $viewing; ?>
    </div>
  </div>
</section>
<?php endif; ?>

<?php
/* THE ARTICLES WRITTEN ABOUT THIS HOSE.
   Every article links the hose it describes and no hose linked back: the
   reader comparing R6 with R10 on a product page had no way to the guide that
   compares them. Worked out from the articles themselves (product_guides()),
   so a guide published tomorrow appears here without anybody listing it, and
   nothing is printed for a hose nobody has written about. */
$guides = product_guides($p, 4);
?>
<?php if ($guides): ?>
<section id="product-guides" style="border-top:1px solid var(--line)">
  <div class="wrap">
    <div class="sec-head">
      <div>
        <span class="eyebrow">From the blog</span>
        <h2 style="margin-top:12px">Guides for this hose</h2>
      </div>
      <a class="link-more" href="/blog/">All articles
        <svg width="15" height="15" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.6"><path d="M5 12h14M13 6l6 6-6 6"/></svg>
      </a>
    </div>
    <div class="posts">
      <?php foreach ($guides as $post) { include ROOT_DIR . '/partials/post-card.php'; } ?>
    </div>
  </div>
</section>
<?php endif; ?>

<?php if ($related): ?>
<section id="related-products" style="background:var(--bg-soft);border-top:1px solid var(--line)">
  <div class="wrap">
    <div class="sec-head">
      <div>
        <span class="eyebrow">You may also need</span>
        <h2 style="margin-top:12px">Related products</h2>
      </div>
      <a class="link-more" href="<?= e($primary ? category_url($primary) : '/shop/') ?>">More from this category
        <svg width="15" height="15" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.6"><path d="M5 12h14M13 6l6 6-6 6"/></svg>
      </a>
    </div>
    <div class="prods">
      <?php $viewing = $p; ?>
      <?php foreach ($related as $p) { include ROOT_DIR . '/partials/product-card.php'; } ?>
      <?php $p = $viewing; ?>
    </div>
  </div>
</section>
<?php endif; ?>

<?php
/* A page that cannot take the order should still take the enquiry. Nine
   products are in that position — eight quoted rather than priced, and the
   submersible J30 R10, which is out of stock and is also the single biggest
   source of search traffic the shop has. See partials/product-ask.php. */
if (!product_in_stock($p) || (int) ($p['price_min'] ?? 0) === 0) {
    require ROOT_DIR . '/partials/product-ask.php';
}
?>

<?php require ROOT_DIR . '/inc/footer.php'; ?>
