<?php
declare(strict_types=1);
use Bulbula\Core\Csrf;
use Bulbula\Core\View;

$categories = $categories ?? [];
$imageColumnReady = $imageColumnReady ?? true;
$aliasText = static fn(array $rows): string => implode("\n", array_map(static fn(array $a): string => (($a['language_code'] ?? 'en') === 'en' ? '' : $a['language_code'] . ':') . $a['alias_term'], $rows));
$subcategoryCount = 0;
$publishedBranches = 0;
foreach ($categories as $category) {
    $publishedBranches += (int) ($category['published_branch_count'] ?? 0);
    foreach ($category['subcategories'] ?? [] as $subcategory) {
        $subcategoryCount++;
        $publishedBranches += (int) ($subcategory['published_branch_count'] ?? 0);
    }
}

/**
 * Row editor. A modal dialog, not an inline popover: the register is a
 * horizontally scrollable card and anything positioned inside it gets clipped
 * at the table edge on some widths. A top-layer dialog cannot be clipped, it
 * keeps the table row tidy, and the delete steps stay out of the way until
 * they are asked for.
 */
$renderEdit = static function (array $row, bool $isChild) use ($categories, $aliasText, $imageColumnReady): string {
    $id       = (int) $row['id'];
    $dialogId = 'tax-edit-' . $id;
    $title    = View::e((string) $row['name_en']);

    $html  = '<button type="button" class="b-tax-edit" data-tax-dialog="' . $dialogId . '">Edit</button>';
    $html .= '<dialog class="b-tax-dialog" id="' . $dialogId . '" aria-labelledby="' . $dialogId . '-title">';
    $html .= '<div class="b-tax-dialog__sheet">';

    $html .= '<header class="b-tax-dialog__head">';
    $html .= '<div class="b-tax-dialog__heading">';
    $html .= '<span class="b-tax-dialog__eyebrow">' . ($isChild ? 'Subcategory' : 'Primary category') . '</span>';
    $html .= '<h2 id="' . $dialogId . '-title">' . $title . '</h2>';
    $html .= '</div>';
    $html .= '<button type="button" class="b-tax-dialog__close" data-tax-dialog-close aria-label="Close this editor">&times;</button>';
    $html .= '</header>';

    $html .= '<form action="/staff/taxonomy/save" method="POST" enctype="multipart/form-data" class="b-tax-dialog__form" data-busy-label="Saving…">' . Csrf::field();
    $html .= '<input type="hidden" name="id" value="' . $id . '">';
    $html .= '<div class="b-tax-dialog__fields">';

    if ($isChild) {
        $html .= '<label><span>Parent category</span><select name="parent_id" class="b-select">';
        foreach ($categories as $parent) {
            $selected = (int) $parent['id'] === (int) ($row['parent_id'] ?? 0) ? ' selected' : '';
            $html .= '<option value="' . (int) $parent['id'] . '"' . $selected . '>' . View::e((string) $parent['name_en']) . '</option>';
        }
        $html .= '</select></label>';
    }

    $html .= '<label><span>English name</span><input class="b-input" name="name_en" value="' . $title . '" required></label>';
    $html .= '<label><span>URL slug</span><input class="b-input" name="slug" value="' . View::e((string) $row['slug']) . '" pattern="[a-z0-9]+(?:-[a-z0-9]+)*" required></label>';
    $html .= '<label><span>Search aliases <em>one per line</em></span><textarea class="b-input" name="aliases" rows="2">' . View::e($aliasText($row['aliases'] ?? [])) . '</textarea></label>';

    // Cover image: upload, preview and an explicit way to fall back to stock art.
    $html .= '<div class="b-tax-image">';
    if (!$imageColumnReady) {
        $html .= '<p class="b-tax-image__blocked"><strong>Cover images need a database update.</strong>'
            . 'Run <code>php database/migrate.php migrate</code> on the server, then reload this page. '
            . 'Everything else on this screen already works.</p>';
    } else {
        if (!empty($row['image_path'])) {
            $html .= '<img src="' . View::e(View::media((string) $row['image_path'], true)) . '" alt="" class="b-tax-image__preview">';
            $html .= '<label class="b-tax-menu__check"><input type="checkbox" name="remove_image" value="1"> <span>Remove this image and use the default artwork</span></label>';
        }
        $html .= '<div class="b-dropzone" data-image-drop-zone>';
        $html .= '<input type="file" name="category_image" accept="image/jpeg,image/png,image/webp" class="b-sr-file" data-image-drop>';
        $html .= '<div class="b-dropzone__body"><strong>Drag a cover image here</strong><span>or paste one with Ctrl+V / ⌘V · JPEG, PNG or WebP · max 8 MB</span><button type="button" class="b-btn b-btn--outline b-btn--sm" data-dropzone-browse>Choose image</button></div>';
        $html .= '<ul class="b-dropzone__thumbs" data-dropzone-thumbs hidden></ul>';
        $html .= '</div>';
        $html .= '<p class="b-tax-image__hint">Shown on the home page, category cards and the category banner. New images are resized automatically.</p>';
    }
    $html .= '</div>';

    $html .= '<div class="b-tax-menu__row">';
    $html .= '<label><span>Order</span><input type="number" class="b-input" name="display_order" value="' . (int) ($row['display_order'] ?? 0) . '"></label>';
    $html .= '<label class="b-tax-menu__check"><input type="checkbox" name="is_active" value="1"' . (!empty($row['is_active']) ? ' checked' : '') . '> <span>Active</span></label>';
    $html .= '</div>';

    $html .= '</div>'; // .b-tax-dialog__fields
    $html .= '<footer class="b-tax-dialog__foot">';
    $html .= '<button class="b-btn b-btn--primary b-btn--sm" type="submit">Save classification</button>';
    $html .= '</footer>';
    $html .= '</form>';

    // Delete: disclosure -> type the slug -> tick the box -> submit (three deliberate steps).
    $childCount = count($row['subcategories'] ?? []);
    $assigned   = (int) ($row['published_branch_count'] ?? 0);
    $html .= '<details class="b-tax-danger">';
    $html .= '<summary>Delete ' . ($isChild ? 'subcategory' : 'category') . '</summary>';
    $html .= '<div class="b-tax-danger__body">';
    if ($childCount > 0) {
        $html .= '<p class="b-tax-danger__note">Locked: ' . $childCount . ' subcategor' . ($childCount === 1 ? 'y' : 'ies') . ' still sit under this category. Delete or move them first.</p>';
    } elseif ($assigned > 0) {
        $html .= '<p class="b-tax-danger__note">Locked: ' . $assigned . ' published listing' . ($assigned === 1 ? '' : 's') . ' use this category. Move them first.</p>';
    } else {
        $html .= '<p class="b-tax-danger__note">This cannot be undone. Step 1: type <code>' . View::e((string) $row['slug']) . '</code>. Step 2: tick the box. Step 3: delete.</p>';
        $html .= '<form action="/staff/taxonomy/delete" method="POST">' . Csrf::field();
        $html .= '<input type="hidden" name="id" value="' . $id . '">';
        $html .= '<label><span>Type the slug to confirm</span><input class="b-input" type="text" name="confirm_slug" required autocomplete="off" spellcheck="false" pattern="' . View::e((string) $row['slug']) . '" placeholder="' . View::e((string) $row['slug']) . '"></label>';
        $html .= '<label class="b-tax-danger__check"><input type="checkbox" name="confirm_delete" value="1" required> <span>I understand this deletes permanently</span></label>';
        $html .= '<button class="b-btn b-tax-danger__submit" type="submit">Delete permanently</button>';
        $html .= '</form>';
    }
    $html .= '</div></details>';

    $html .= '</div></dialog>';

    return $html;
};
?>
<section class="b-tax-stats" aria-label="Taxonomy summary">
  <div class="b-tax-stat"><strong class="b-tax-stat__num b-tabular"><?= count($categories) ?></strong><span class="b-tax-stat__label">Primary categories</span></div>
  <div class="b-tax-stat"><strong class="b-tax-stat__num b-tabular"><?= $subcategoryCount ?></strong><span class="b-tax-stat__label">Subcategories</span></div>
  <div class="b-tax-stat"><strong class="b-tax-stat__num b-tabular"><?= $publishedBranches ?></strong><span class="b-tax-stat__label">Listings assigned</span></div>
</section>

<details class="b-tax-create">
  <summary class="b-tax-create__bar">
    <span class="b-tax-create__mark" aria-hidden="true">
      <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round"><path d="M12 5v14M5 12h14"/></svg>
    </span>
    <span class="b-tax-create__text">
      <strong>Add a category or subcategory</strong>
      <span>Two levels only: a primary category, or a subcategory under one of them.</span>
    </span>
  </summary>

  <form action="/staff/taxonomy/save" method="POST" class="b-tax-form">
    <?= Csrf::field() ?>
    <div class="b-tax-field">
      <label class="b-label" for="tax-parent">Parent category</label>
      <select id="tax-parent" name="parent_id" class="b-select">
        <option value="">None — create level one</option>
        <?php foreach ($categories as $cat): ?>
          <option value="<?= (int) $cat['id'] ?>"><?= View::e($cat['name_en']) ?></option>
        <?php endforeach; ?>
      </select>
    </div>
    <div class="b-tax-field">
      <label class="b-label" for="tax-en">English name</label>
      <input id="tax-en" type="text" name="name_en" class="b-input" placeholder="e.g. Apartments" required>
    </div>
    <div class="b-tax-field">
      <label class="b-label" for="tax-slug">URL slug</label>
      <input id="tax-slug" type="text" name="slug" class="b-input" placeholder="e.g. apartments" pattern="[a-z0-9]+(?:-[a-z0-9]+)*" required>
    </div>
    <div class="b-tax-field">
      <label class="b-label" for="tax-aliases">Search aliases</label>
      <textarea id="tax-aliases" name="aliases" class="b-input" rows="2" placeholder="One per line; optional am: or translit: prefix"></textarea>
    </div>
    <div class="b-tax-form__actions">
      <input type="hidden" name="is_active" value="1">
      <button type="submit" class="b-btn b-btn--primary b-btn--sm">Save classification</button>
    </div>
  </form>
</details>

<section class="b-card b-tax-register">
  <header class="b-tax-register__head">
    <h2>Classification register</h2>
    <span><?= count($categories) ?> primary · <?= $subcategoryCount ?> subcategories</span>
  </header>

  <?php if ($categories === []): ?>
    <div class="b-tax-empty"><strong>No categories configured</strong>Create the first level-one category to begin the catalogue taxonomy.</div>
  <?php else: ?>
    <div class="b-table-wrap b-tax-table-wrap">
      <table class="b-table b-tax-table">
        <thead>
          <tr>
            <th>Classification</th>
            <th class="b-tax-col-slug">URL slug</th>
            <th class="b-tax-col-count">Listings</th>
            <th class="b-tax-col-actions">Actions</th>
          </tr>
        </thead>
        <tbody>
          <?php foreach ($categories as $cat): ?>
            <tr class="b-tax-row b-tax-row--parent">
              <td class="b-tax-name">
                <?php if (!empty($cat['image_path'])): ?>
                  <img class="b-tax-thumb" src="<?= View::e(View::media((string) $cat['image_path'], true)) ?>" alt="" loading="lazy">
                <?php else: ?>
                  <span class="b-tax-thumb b-tax-thumb--empty" title="Public site is using default artwork" aria-label="Default artwork in use"></span>
                <?php endif; ?>
                <span class="b-tax-name__rail" aria-hidden="true"></span>
                <span class="b-tax-name__body">
                  <strong><?= View::e($cat['name_en']) ?></strong>
                  <span class="b-tax-name__meta">Level 1 · <?= !empty($cat['is_active']) ? 'Active' : 'Inactive' ?> · <?= count($cat['aliases'] ?? []) ?> <?= count($cat['aliases'] ?? []) === 1 ? 'alias' : 'aliases' ?></span>
                </span>
              </td>
              <td class="b-tax-slug"><code><?= View::e($cat['slug']) ?></code></td>
              <td class="b-tax-count"><span class="b-tax-count__pill b-tabular"><?= (int) ($cat['published_branch_count'] ?? 0) ?></span></td>
              <td class="b-tax-actions"><?= $renderEdit($cat, false) ?></td>
            </tr>
            <?php foreach ($cat['subcategories'] ?? [] as $sub): ?>
              <tr class="b-tax-row b-tax-row--child">
                <td class="b-tax-name b-tax-name--child">
                  <?php if (!empty($sub['image_path'])): ?>
                    <img class="b-tax-thumb" src="<?= View::e(View::media((string) $sub['image_path'], true)) ?>" alt="" loading="lazy">
                  <?php endif; ?>
                  <span class="b-tax-name__rail" aria-hidden="true"></span>
                  <span class="b-tax-name__body">
                    <strong><?= View::e($sub['name_en']) ?></strong>
                    <span class="b-tax-name__meta">Level 2 · under <?= View::e($cat['name_en']) ?> · <?= !empty($sub['is_active']) ? 'Active' : 'Inactive' ?></span>
                  </span>
                </td>
                <td class="b-tax-slug"><code><?= View::e($sub['slug']) ?></code></td>
                <td class="b-tax-count"><span class="b-tax-count__pill b-tabular"><?= (int) ($sub['published_branch_count'] ?? 0) ?></span></td>
                <td class="b-tax-actions"><?= $renderEdit($sub, true) ?></td>
              </tr>
            <?php endforeach; ?>
          <?php endforeach; ?>
        </tbody>
      </table>
    </div>
  <?php endif; ?>
</section>
