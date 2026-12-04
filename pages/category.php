<?php
/**
 * Product category listing.
 * @var array $category
 */
declare(strict_types=1);

$items  = products_in_category($category['slug']);
$kids   = child_categories($category['slug']);
$parent = $category['parent'] !== '' ? find_category($category['parent']) : null;

$sort = (string) ($_GET['sort'] ?? 'default');
$items = sort_products($items, $sort);

$crumbs = [];
if ($parent) $crumbs[] = ['label' => $parent['name'], 'url' => category_url($parent)];
$crumbs[] = ['label' => $category['name']];

$blurbs = [
    'rubber-hoses'    => 'Synthetic rubber hose for fuel, oil, gas, coolant, water, chemicals and abrasive media, with textile or steel reinforcement.',
    'pvcpu-hoses'     => 'Lightweight, flexible PVC and polyurethane hose for liquids, compressed air, ventilation and irrigation.',
    /* The thinnest page on the site at 110 words, because this is the one
       category whose stored description is empty, so the stub below was the
       whole of its prose. Written out properly from what the four ranges
       actually are — the facts here are off their own spec sheets. */
    'hose-couplings'  => 'Hose clamps in four ranges, covering hose from 7 mm to 265 mm. '
                       . 'ASFA is the general-purpose clamp, 9 mm band, 8–12 mm up to 140–160 mm. '
                       . 'GBS is the heavy-duty one for thick reinforced hose on agricultural, marine '
                       . 'and biogas work, with three welding points on the larger sizes and a band '
                       . 'range to 253–265 mm. MINI seals small thin-walled hose from 7–9 mm, with a '
                       . 'smooth inner face so it grips a petrol line without cutting it. ST ORIGINAL '
                       . 'takes a 9 mm or 12 mm band and locks in a seamless moulded housing that '
                       . 'resists slipping. Every range comes W1 zinc-plated; stainless W2, W4 and W5 '
                       . 'are offered too, some to order, as are band widths and sizes outside '
                       . 'those listed. All four have rolled band edges and a smooth underside, which '
                       . 'is what stops a clamp cutting into the hose it is holding.',
    'oil-products'    => 'Fuel and oil transfer hose to SAE J30 R6, R10 and DIN 73379 specifications.',
    'gas'             => 'Oxygen, acetylene, LPG and twin line welding hose.',
    'water'           => 'PVC garden and water hose for irrigation and general water supply.',
    'cooling-system'  => 'Coolant and heater hose resistant to glycol at temperatures up to +125 °C.',
    'chemicals'       => 'Silicone and chemical resistant hose for laboratory, pharmaceutical and industrial transfer.',
    'abrasive-materials' => 'Abrasion resistant hose for sandblasting and the conveying of abrasive solids.',
    'ventilation'     => 'Steel helix reinforced PVC ducting for conditioning and ventilation plants.',
    'flat-water'      => 'PVC water hose and clear PVC tube for water supply and irrigation.',
    'oil-products-pvcpu-hoses' => 'Clear, flexible PVC tube for petrol, diesel and water.',
];
$blurb = $category['description'] ?: ($blurbs[$category['slug']] ?? 'Products in the ' . $category['name'] . ' range, priced per metre and excluding VAT.');

$paged = paginate($items, (int) ($_GET['page'] ?? 1));
$items = $paged['items'];

set_page([
    'title'       => $category['name'] . ' — ' . SITE_NAME,
    'description' => snippet($blurb, 160),
    'crumbs'      => $crumbs,
]);

require ROOT_DIR . '/inc/header.php';
?>

<section class="pg-head">
  <div class="wrap">
    <span class="eyebrow"><?= $parent ? e($parent['name']) : 'Category' ?></span>
    <h1><?= e(($category['h1'] ?? '') ?: $category['name']) ?></h1>
    <p><?= e($blurb) ?></p>
  </div>
</section>

<?php if ($kids): ?>
<section style="padding:0 0 8px">
  <div class="wrap">
    <div class="subcats">
      <?php foreach ($kids as $k): ?>
        <a href="<?= e(category_url($k)) ?>">
          <b><?= e($k['name']) ?></b>
          <span><?= count(products_in_category($k['slug'])) ?> products</span>
        </a>
      <?php endforeach; ?>
    </div>
  </div>
</section>
<?php endif; ?>

<section style="padding-top:40px">
  <div class="wrap">
    <div class="toolbar">
      <span><?= count($items) ?> product<?= count($items) === 1 ? '' : 's' ?></span>
      <form method="get" class="sorter">
        <label for="sort">Sort</label>
        <select id="sort" name="sort" onchange="this.form.submit()">
          <option value="default"    <?= $sort === 'default'    ? 'selected' : '' ?>>Default</option>
          <option value="name"       <?= $sort === 'name'       ? 'selected' : '' ?>>Name A–Z</option>
          <option value="price-asc"  <?= $sort === 'price-asc'  ? 'selected' : '' ?>>Price: low to high</option>
          <option value="price-desc" <?= $sort === 'price-desc' ? 'selected' : '' ?>>Price: high to low</option>
        </select>
      </form>
    </div>

    <?php if ($items): ?>
      <h2 class="sr">Products in this category</h2>
      <div class="prods">
        <?php foreach ($items as $i => $p) { $eager = $i < 4; include ROOT_DIR . '/partials/product-card.php'; } ?>
      </div>
      <?php
      $query = ['sort' => $sort !== 'default' ? $sort : null];
      $base  = category_url($category);
      require ROOT_DIR . '/partials/pager.php';
      ?>
    <?php else: ?>
      <div class="empty">
        <h2>Nothing listed here yet</h2>
        <p>This category is in the catalogue but has no stocked lines at the moment. Tell us what you need and we will source it.</p>
        <a class="btn btn-primary" href="/contacts/">Request a quote</a>
      </div>
    <?php endif; ?>
  </div>
</section>

<?php /* The articles about these hoses rank on page one and the category
         page does not; linked both ways, see category_guides(). */ ?>
<?php $catGuides = category_guides($category, 3); ?>
<?php if ($catGuides): ?>
<section id="category-guides" style="padding-top:0">
  <div class="wrap">
    <div class="sec-head">
      <div>
        <span class="eyebrow">From the blog</span>
        <h2 style="margin-top:12px">Guides for this range</h2>
      </div>
      <a class="link-more" href="/blog/">All articles
        <svg width="15" height="15" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.6"><path d="M5 12h14M13 6l6 6-6 6"/></svg>
      </a>
    </div>
    <div class="posts">
      <?php foreach ($catGuides as $post) { include ROOT_DIR . '/partials/post-card.php'; } ?>
    </div>
  </div>
</section>
<?php endif; ?>

<section style="padding-top:0">
  <div class="wrap">
    <div class="cta">
      <div>
        <h2>Not sure which one fits?</h2>
        <p>Send the medium, the bore size and the working pressure — we will confirm the right hose and the coupling to match it.</p>
      </div>
      <a class="btn" href="/contacts/">Ask a technical question</a>
    </div>
  </div>
</section>

<?php require ROOT_DIR . '/inc/footer.php'; ?>
