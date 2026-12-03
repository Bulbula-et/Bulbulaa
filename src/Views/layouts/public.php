<?php
declare(strict_types=1);
use Bulbula\Core\Config;
use Bulbula\Core\Session;
use Bulbula\Core\View;

$baseUrl=rtrim((string)Config::get('app.url','https://bulbula.et'),'/');
$canonicalHref=!empty($canonicalUrl) ? ($baseUrl.'/'.ltrim((string)$canonicalUrl,'/')) : null;
$flashSuccess = Session::flash('success');
$flashError   = Session::flash('error');
?>
<!DOCTYPE html>
<html lang="en">
<head>
  <meta charset="UTF-8">
  <meta name="viewport" content="width=device-width, initial-scale=1.0, viewport-fit=cover">
  <meta name="theme-color" content="#F7FBF4">
  <meta name="apple-mobile-web-app-capable" content="yes">
  <meta name="apple-mobile-web-app-status-bar-style" content="default">
  <!-- Official Telegram Mini App bridge; only fresh server-verified initData may authenticate a previously linked Customer. -->
  <script src="https://telegram.org/js/telegram-web-app.js"></script>
  <link rel="icon" type="image/png" sizes="32x32" href="<?= View::asset('img/brand/favicon-32.png') ?>">
  <link rel="icon" type="image/png" sizes="192x192" href="<?= View::asset('img/brand/icon-192.png') ?>">
  <link rel="apple-touch-icon" sizes="180x180" href="<?= View::asset('img/brand/apple-touch-icon.png') ?>">
  <meta property="og:site_name" content="Bulbula Brokers">
  <meta property="og:image" content="<?= View::asset('img/brand/logo-512.png') ?>">
  <title><?= View::e($pageTitle ?? 'Bulbula Brokers — Houses, cars and land for sale or rent') ?></title>
  <meta name="description" content="<?= View::e($metaDescription ?? 'Verified broker listings for sale and rent across Addis Ababa.') ?>">
  <?php if ($canonicalHref !== null): ?>
    <link rel="canonical" href="<?= View::e($canonicalHref) ?>">
  <?php endif; ?>

  <!-- Unified Design System CSS (content-hash cache busting) -->
  <link rel="stylesheet" href="<?= View::asset('css/tokens.css') ?>">
  <link rel="stylesheet" href="<?= View::asset('css/base.css') ?>">
  <link rel="stylesheet" href="<?= View::asset('css/layout.css') ?>">
  <link rel="stylesheet" href="<?= View::asset('css/components.css') ?>">
  <?php if (($canonicalUrl ?? '') === '/account'): ?><link rel="stylesheet" href="<?= View::asset('css/account-settings.css') ?>"><?php endif; ?>
  <link rel="stylesheet" href="<?= View::asset('css/futuristic.css') ?>">
  <?php if (str_starts_with((string) ($canonicalUrl ?? ''), '/b/')): ?><link rel="stylesheet" href="<?= View::asset('css/gallery-lightbox.css') ?>"><?php endif; ?>
  <?php if (in_array(($canonicalUrl ?? ''), ['/auth/register','/auth/reset-password','/account'], true)): ?><link rel="stylesheet" href="<?= View::asset('css/password-feedback.css') ?>"><?php endif; ?>
</head>
<body class="b-app-shell" data-telegram-auth-csrf="<?= View::e(\Bulbula\Core\Csrf::token()) ?>" data-telegram-account="<?= !empty($customer) ? 'yes' : 'no' ?>">
  <?= View::component('header', [
      'request'  => $request ?? null,
      'customer' => $customer ?? null,
  ]) ?>

  <main class="b-main">
    <?php if ($flashSuccess !== null || $flashError !== null): ?>
      <div class="b-container" style="padding-top: var(--space-4);">
        <?php if ($flashSuccess !== null): ?>
          <div class="b-alert b-alert--success" role="status">
            <span><?= View::e($flashSuccess) ?></span>
          </div>
        <?php endif; ?>
        <?php if ($flashError !== null): ?>
          <div class="b-alert b-alert--error" role="alert">
            <span><?= View::e($flashError) ?></span>
          </div>
        <?php endif; ?>
      </div>
    <?php endif; ?>

    <?= $content ?? '' ?>
  </main>

  <?= View::component('footer', [
      'request'  => $request ?? null,
      'customer' => $customer ?? null,
  ]) ?>

  <!-- Unified Futuristic Responsive Bottom Navigation Dock (Web + Telegram Mini App + Tablet) -->
  <?= View::component('bottom-nav', [
      'request'  => $request ?? null,
      'customer' => $customer ?? null,
  ]) ?>

  <script src="<?= View::asset('js/modules/telegram-customer-auth.js') ?>" defer></script>
  <?php if (in_array(($canonicalUrl ?? ''), ['/auth/register','/auth/reset-password','/account'], true)): ?>
  <script src="<?= View::asset('js/vendor/password-strength.js') ?>" defer></script>
  <script src="<?= View::asset('js/modules/password-forms.js') ?>" defer></script>
  <?php endif; ?>
  <!-- Self-Hosted GSAP + Progressive Enhancement Modules -->
  <script src="<?= View::asset('js/vendor/gsap.min.js') ?>" defer></script>
  <script src="<?= View::asset('js/core/surface-adapter.js') ?>" defer></script>
  <script src="<?= View::asset('js/core/motion.js') ?>" defer></script>
  <script src="<?= View::asset('js/modules/autocomplete.js') ?>" defer></script>
  <script src="<?= View::asset('js/modules/nearby.js') ?>" defer></script>
  <script src="<?= View::asset('js/modules/modal-drawer.js') ?>" defer></script>
  <script src="<?= View::asset('js/modules/branch-switcher.js') ?>" defer></script>
  <?php if (str_starts_with((string) ($canonicalUrl ?? ''), '/b/')): ?><script src="<?= View::asset('js/modules/gallery-lightbox.js') ?>" defer></script><?php endif; ?>
  <script src="<?= View::asset('js/modules/save-toggle.js') ?>" defer></script>
  <?php if (($canonicalUrl ?? '') === '/account'): ?><script src="<?= View::asset('js/modules/account-settings.js') ?>" defer></script><?php endif; ?>
</body>
</html>
