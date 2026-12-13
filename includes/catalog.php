<?php
// Grouped catalog queries: one entry per product (a Shopify product with
// all its colorways, or a yarn added in admin), built from the per-variant
// rows in the products table.

declare(strict_types=1);

const EFFECTIVE_PRICE_SQL = 'CASE WHEN sale_price_cents > 0 AND sale_price_cents < price_cents THEN sale_price_cents ELSE price_cents END';

const GROUP_SORTS = [
    'featured'   => 'featured DESC, newest DESC',
    'new'        => 'newest DESC',
    'price-asc'  => 'min_price ASC',
    'price-desc' => 'max_price DESC',
    'name'       => 'name ASC',
    'random'     => 'RANDOM',
];

function catalog_group_count(array $where, array $args): int
{
    $st = db()->prepare('SELECT COUNT(DISTINCT group_slug) FROM products WHERE ' . implode(' AND ', $where));
    $st->execute($args);
    return (int)$st->fetchColumn();
}

// Returns groups matching $where (conditions on variant rows), each with
// totals and a representative row ('rep') used for the photo and details.
function catalog_groups(array $where, array $args, string $sort, int $limit, int $offset = 0): array
{
    $eff = EFFECTIVE_PRICE_SQL;
    $order = GROUP_SORTS[$sort] ?? GROUP_SORTS['featured'];
    if ($order === 'RANDOM') {
        $order = db()->getAttribute(PDO::ATTR_DRIVER_NAME) === 'sqlite' ? 'RANDOM()' : 'RAND()';
    }
    $sql = "SELECT group_slug, COUNT(*) AS variants,
                   SUM(CASE WHEN stock > 0 THEN 1 ELSE 0 END) AS in_stock,
                   MIN($eff) AS min_price, MAX($eff) AS max_price,
                   MAX(CASE WHEN $eff < price_cents THEN 100.0 * (price_cents - $eff) / price_cents ELSE 0 END) AS max_off,
                   MIN(CASE WHEN $eff < price_cents THEN 100.0 * (price_cents - $eff) / price_cents ELSE 0 END) AS min_off,
                   MAX(is_featured) AS featured, MAX(created_at) AS newest, MIN(name) AS name,
                   COALESCE(MIN(CASE WHEN stock > 0 THEN id END), MIN(id)) AS rep_id
            FROM products WHERE " . implode(' AND ', $where) . "
            GROUP BY group_slug
            ORDER BY (SUM(CASE WHEN stock > 0 THEN 1 ELSE 0 END) > 0) DESC, $order
            LIMIT " . (int)$limit . ' OFFSET ' . (int)$offset;
    $st = db()->prepare($sql);
    $st->execute($args);
    $groups = $st->fetchAll();
    if (!$groups) {
        return [];
    }
    $ids = array_map(fn($g) => (int)$g['rep_id'], $groups);
    $reps = db()->prepare('SELECT * FROM products WHERE id IN (' . implode(',', array_fill(0, count($ids), '?')) . ')');
    $reps->execute($ids);
    $byId = [];
    foreach ($reps->fetchAll() as $r) {
        $byId[(int)$r['id']] = $r;
    }
    foreach ($groups as &$g) {
        $g['rep'] = $byId[(int)$g['rep_id']] ?? null;
    }
    unset($g);
    return array_values(array_filter($groups, fn($g) => $g['rep'] !== null));
}

// All live colorways of one product page, in-stock first.
function catalog_group_variants(string $groupSlug): array
{
    $st = db()->prepare('SELECT * FROM products WHERE group_slug = ? AND is_active = 1 ORDER BY (stock > 0) DESC, colorway, id');
    $st->execute([$groupSlug]);
    return $st->fetchAll();
}

function group_url(string $groupSlug, ?int $variantId = null): string
{
    return '/product.php?slug=' . rawurlencode($groupSlug) . ($variantId ? '&v=' . $variantId : '');
}

function group_card(array $g): void
{
    $p = $g['rep'];
    $n = (int)$g['variants'];
    $maxOff = (int)round((float)$g['max_off']);
    $minOff = (int)round((float)$g['min_off']);
    $single = $n === 1 || (int)$g['min_price'] === (int)$g['max_price'];
    $href = group_url((string)$g['group_slug']);
    ?>
  <article class="card">
    <a class="card-img" href="<?= e($href) ?>">
      <img src="<?= e(product_image($p, 600)) ?>" alt="<?= e($p['name']) ?>" loading="lazy" width="600" height="600">
      <?php if ($maxOff > 0): ?><span class="badge"><?= $minOff === $maxOff ? '' : 'Up to ' ?><?= $maxOff ?>% off</span><?php endif; ?>
      <?php if ((int)$g['in_stock'] === 0): ?><span class="badge badge-out">Sold out</span><?php endif; ?>
    </a>
    <div class="card-body">
      <?php if ($p['brand'] !== ''): ?><p class="card-brand"><?= e($p['brand']) ?></p><?php endif; ?>
      <h3><a href="<?= e($href) ?>"><?= e($p['name']) ?></a></h3>
      <?php if (($p['category'] ?? 'yarn') === 'accessory'): ?>
        <p class="card-meta"><?= e(implode(' · ', array_filter([$p['product_type'] ?? '', $n > 1 ? $n . ' options' : '']))) ?></p>
      <?php else: ?>
        <p class="card-meta"><?= e(implode(' · ', array_filter([$p['weight'], $n > 1 ? $n . ' colorways' : $p['colorway']]))) ?></p>
      <?php endif; ?>
      <p class="price">
        <?php if ($single): ?>
          <?php if (percent_off($p) > 0): ?><s><?= money((int)$p['price_cents']) ?></s> <?php endif; ?>
          <span><?= money((int)$g['min_price']) ?></span>
        <?php else: ?>
          <span class="from">From <?= money((int)$g['min_price']) ?></span>
        <?php endif; ?>
      </p>
    </div>
  </article>
<?php
}

// Daily rotation for the home page. The seed is a string such as
// "2026-12-13|hero|worsted", so the same day always gives the same picks and
// the picks change from one day to the next.
function home_rotation_key(string $seed): int
{
    return crc32($seed) & 0x7fffffff;
}

// Groups in slug order, so picks by index do not depend on the database's
// order for ties.
function home_slug_sorted(array $groups): array
{
    usort($groups, fn($a, $b) => strcmp((string)$a['group_slug'], (string)$b['group_slug']));
    return $groups;
}

// The 4 photos at the top of the home page: yarn only, in stock, active, with
// a photo. One per weight for the 4 best-stocked weights, each picked from the
// top 30 candidates for that weight. If fewer than 4 weights qualify, the
// rest come from other yarn, never repeating a group.
function home_hero_photos(string $day): array
{
    $heroWhere = ['is_active = 1', 'stock > 0', "category = 'yarn'", '(image_url IS NOT NULL OR image IS NOT NULL)'];
    $weights = db()->query(
        "SELECT weight FROM products WHERE is_active = 1 AND stock > 0 AND category = 'yarn' AND weight <> ''
         AND (image_url IS NOT NULL OR image IS NOT NULL) GROUP BY weight ORDER BY COUNT(DISTINCT group_slug) DESC, weight"
    )->fetchAll(PDO::FETCH_COLUMN);

    $picks = [];
    $taken = [];
    foreach ($weights as $w) {
        if (count($picks) >= 4) {
            break;
        }
        $cands = home_slug_sorted(catalog_groups([...$heroWhere, 'weight = ?'], [$w], 'featured', 30));
        if (!$cands) {
            continue;
        }
        $g = $cands[home_rotation_key($day . '|hero|' . $w) % count($cands)];
        $picks[] = $g;
        $taken[] = (string)$g['group_slug'];
    }

    // Fewer than 4 weights in stock: fill up with other yarn.
    if (count($picks) < 4) {
        $pool = array_values(array_filter(
            catalog_groups($heroWhere, [], 'featured', 200),
            fn($g) => !in_array((string)$g['group_slug'], $taken, true)
        ));
        usort($pool, fn($a, $b) => home_rotation_key($day . '|hero|fill|' . $a['group_slug'])
            <=> home_rotation_key($day . '|hero|fill|' . $b['group_slug']));
        foreach ($pool as $g) {
            if (count($picks) >= 4) {
                break;
            }
            $picks[] = $g;
        }
    }

    usort($picks, fn($a, $b) => home_rotation_key($day . '|order|' . $a['group_slug'])
        <=> home_rotation_key($day . '|order|' . $b['group_slug']));
    return $picks;
}

// The "In stock now" section: starred in-stock groups first (owner's
// 'featured' order), then the rest of the in-stock catalog in a seeded daily
// order. $avoid (e.g. the hero picks) is skipped unless there are not enough
// other groups to fill the section.
function home_in_stock_groups(string $day, int $count = 8, array $avoid = []): array
{
    $all = catalog_groups(['is_active = 1', 'stock > 0'], [], 'featured', 500);

    $chosen = [];
    foreach ($all as $g) {
        if ((int)$g['featured'] > 0 && count($chosen) < $count) {
            $chosen[] = $g;
        }
    }
    $chosenSlugs = array_map(fn($g) => (string)$g['group_slug'], $chosen);
    $need = $count - count($chosen);
    if ($need <= 0) {
        return $chosen;
    }

    $pool = array_values(array_filter($all, fn($g) => !in_array((string)$g['group_slug'], $chosenSlugs, true)));
    $preferred = array_values(array_filter($pool, fn($g) => !in_array((string)$g['group_slug'], $avoid, true)));
    if (count($preferred) < $need) {
        $preferred = $pool;
    }
    usort($preferred, fn($a, $b) => home_rotation_key($day . '|stock|' . $a['group_slug'])
        <=> home_rotation_key($day . '|stock|' . $b['group_slug']));

    return array_merge($chosen, array_slice($preferred, 0, $need));
}
