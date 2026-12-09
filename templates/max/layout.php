<?php
declare(strict_types=1);

$cmSite = (string)($c['site'] ?? 'LiteBBS');
$cmUser = is_array($user ?? null) ? $user : null;
$cmCommerce = function_exists('commerce_ready') && commerce_ready();
$cmSidebar = !array_key_exists('show_sidebar', $settings) || !empty($settings['show_sidebar']);
$cmPath = (string)($requestPath ?? '/');
$cmWide = $cmPath === '/login' || $cmPath === '/register' || $cmPath === '/new'
    || $cmPath === '/me' || $cmPath === '/messages'
    || str_starts_with($cmPath, '/buy/') || str_starts_with($cmPath, '/pay/')
    || preg_match('~^/p/[0-9]+/edit$~D', $cmPath) === 1;
$cmShowAside = $cmSidebar && !$cmWide;
$cmNotifications = 0;
$cmMessages = 0;
if ($cmUser !== null) {
    [$cmNotifications, $cmMessages] = unread_counts((int)$cmUser['id']);
}
$cmVip = false;
if ($cmUser !== null && function_exists('commerce_is_vip')) {
    $cmVip = commerce_is_vip((int)$cmUser['id']);
}
$cmBodyClass = 'cm-body';
if (!empty($isHomePage)) $cmBodyClass .= ' cm-home';
if (!empty($isTopicPage)) $cmBodyClass .= ' cm-topic-page';
if ($cmWide) $cmBodyClass .= ' cm-narrow-page';
$cmNavHome = $cmPath === '/';
$cmNavShop = $cmPath === '/shop' || str_starts_with($cmPath, '/shop/');
$cmNavVip = $cmPath === '/vip' || str_starts_with($cmPath, '/vip/');
?>
<!doctype html>
<html lang="<?= e((string)($c['locale'] ?? 'zh-CN')) ?>">
<head>
  <meta charset="utf-8">
  <meta name="viewport" content="width=device-width,initial-scale=1,viewport-fit=cover">
  <meta name="color-scheme" content="light">
  <meta name="theme-color" content="#ffffff">
  <link rel="icon" href="data:image/svg+xml,%3Csvg xmlns='http://www.w3.org/2000/svg' viewBox='0 0 32 32'%3E%3Crect width='32' height='32' rx='8' fill='%232c63ff'/%3E%3Cpath d='M10 22V10h5.4c2.6 0 4.1 1.2 4.1 3.3 0 1.4-.8 2.4-2.1 2.8 1.6.4 2.6 1.5 2.6 3.2 0 2.3-1.7 3.7-4.5 3.7H10Zm3-7.1h2.1c1.1 0 1.7-.5 1.7-1.4 0-.9-.6-1.4-1.7-1.4H13v2.8Zm0 4.9h2.4c1.2 0 1.9-.5 1.9-1.5s-.7-1.5-1.9-1.5H13v3Z' fill='%23fff'/%3E%3C/svg%3E" type="image/svg+xml">
  <?= seo_head($isHomePage ? $cmSite : (string)($title ?? ''), (string)($description ?? ''), (bool)($indexable ?? false), (string)($canonical ?? ''), $c) ?>
  <?= $theme_assets ?>
  <?= $plugin_stylesheets ?>
  <?= $theme_slots['head'] ?? '' ?>
</head>
<body class="<?= e($cmBodyClass) ?>">
  <a class="cm-skip" href="#cm-main">跳到主要内容</a>

  <header class="cm-header" data-cm-header>
    <div class="cm-topbar">
      <div class="cm-container cm-topbar-inner">
        <a class="cm-brand" href="/" aria-label="<?= e($cmSite) ?> 首页">
          <span class="cm-brand-mark" aria-hidden="true">C</span>
          <span class="cm-brand-text"><b><?= e($cmSite) ?></b><em>RESOURCE COMMUNITY</em></span>
        </a>

        <form class="cm-search" action="/search" method="get" role="search">
          <label class="cm-sr-only" for="cm-search-input">搜索内容</label>
          <input id="cm-search-input" name="q" type="search" maxlength="60" placeholder="搜索主题、资源或关键词…" autocomplete="off">
          <button type="submit" aria-label="搜索">
            <svg viewBox="0 0 24 24" fill="none" aria-hidden="true"><circle cx="11" cy="11" r="6.4" stroke="currentColor" stroke-width="1.8"/><path d="m16 16 4.2 4.2" stroke="currentColor" stroke-width="1.8" stroke-linecap="round"/></svg>
          </button>
        </form>

        <div class="cm-actions">
          <?php if ($cmCommerce): ?>
            <a class="cm-action cm-action-shop" href="/shop">
              <svg viewBox="0 0 24 24" fill="none" aria-hidden="true"><path d="M4 7h16l-1.4 10.2a2 2 0 0 1-2 1.8H7.4a2 2 0 0 1-2-1.8L4 7Z" stroke="currentColor" stroke-width="1.7"/><path d="M9 7a3 3 0 0 1 6 0" stroke="currentColor" stroke-width="1.7"/></svg>
              <span>商城</span>
            </a>
            <a class="cm-action<?= $cmNavVip ? ' is-active' : '' ?>" href="/vip">
              <svg viewBox="0 0 24 24" fill="none" aria-hidden="true"><path d="m12 3 2.6 5.4 5.9.8-4.3 4.1 1.1 5.8L12 16.4 6.7 19.1l1.1-5.8L3.5 9.2l5.9-.8L12 3Z" stroke="currentColor" stroke-width="1.6" stroke-linejoin="round"/></svg>
              <span>VIP</span>
            </a>
          <?php endif; ?>

          <?php if ($cmUser !== null): ?>
            <a class="cm-icon-link" href="/me?tab=notifications" aria-label="通知<?= $cmNotifications > 0 ? '，'.$cmNotifications.' 条未读' : '' ?>">
              <svg viewBox="0 0 24 24" fill="none" aria-hidden="true"><path d="M6.4 9.6a5.6 5.6 0 0 1 11.2 0c0 4 1.4 5.2 1.4 5.2H5s1.4-1.2 1.4-5.2Z" stroke="currentColor" stroke-width="1.7" stroke-linejoin="round"/><path d="M10 18a2.2 2.2 0 0 0 4 0" stroke="currentColor" stroke-width="1.7" stroke-linecap="round"/></svg>
              <?php if ($cmNotifications > 0): ?><em class="cm-dot"><?= $cmNotifications > 99 ? '99+' : $cmNotifications ?></em><?php endif; ?>
            </a>
            <a class="cm-icon-link" href="/messages" aria-label="私信<?= $cmMessages > 0 ? '，'.$cmMessages.' 条未读' : '' ?>">
              <svg viewBox="0 0 24 24" fill="none" aria-hidden="true"><path d="M4 6.5h16v11H4v-11Z" stroke="currentColor" stroke-width="1.7"/><path d="m4.6 7.2 7.4 6 7.4-6" stroke="currentColor" stroke-width="1.7" stroke-linecap="round"/></svg>
              <?php if ($cmMessages > 0): ?><em class="cm-dot"><?= $cmMessages > 99 ? '99+' : $cmMessages ?></em><?php endif; ?>
            </a>

            <details class="cm-user" data-cm-user>
              <summary>
                <span class="cm-avatar" aria-hidden="true"><?php if (!empty($cmUser['avatar_path'])): ?><img src="/avatar/<?= (int)$cmUser['id'] ?>?v=<?= rawurlencode((string)$cmUser['avatar_path']) ?>" alt=""><?php else: ?><?= e(text_slice((string)$cmUser['username'], 0, 1)) ?><?php endif; ?></span>
                <span class="cm-user-name"><?= e((string)$cmUser['username']) ?></span>
                <?php if ($cmVip): ?><b class="cm-vip-tag">VIP</b><?php endif; ?>
              </summary>
              <div class="cm-user-menu">
                <a href="/me">会员中心</a>
                <?php if ($cmCommerce): ?>
                  <a href="/me?tab=orders">我的订单</a>
                  <a href="/me?tab=downloads">已购下载</a>
                  <a href="/me?tab=charge">余额充值</a>
                  <a href="/me?tab=mypost">我的发布</a>
                <?php endif; ?>
                <a href="/u/<?= rawurlencode((string)$cmUser['username']) ?>">公开资料</a>
                <?php if (($cmUser['role'] ?? '') === 'admin'): ?><a class="cm-menu-admin" href="/admin">管理后台</a><?php endif; ?>
                <form method="post" action="/logout">
                  <input type="hidden" name="csrf" value="<?= e(csrf()) ?>">
                  <button type="submit">退出登录</button>
                </form>
              </div>
            </details>
          <?php else: ?>
            <a class="cm-login" href="/login">登录</a>
            <a class="cm-join" href="/register">注册</a>
          <?php endif; ?>
        </div>

        <button class="cm-burger" type="button" data-cm-burger aria-label="打开导航菜单" aria-expanded="false" aria-controls="cm-nav">
          <span></span><span></span><span></span>
        </button>
      </div>
    </div>

    <nav class="cm-nav" id="cm-nav" data-cm-nav aria-label="主导航">
      <div class="cm-container cm-nav-inner">
        <a class="nav-item cm-nav-home<?= $cmNavHome ? ' active' : '' ?>" href="/">首页</a>
        <?= $nav ?>
        <?php if ($cmCommerce): ?>
          <a class="nav-item cm-nav-shop<?= $cmNavShop ? ' active' : '' ?>" href="/shop">资源商城</a>
          <a class="nav-item cm-nav-vip<?= $cmNavVip ? ' active' : '' ?>" href="/vip">VIP 会员</a>
        <?php endif; ?>
        <?php if ($cmUser !== null): ?>
          <a class="nav-item cm-nav-publish" href="/new">发布主题</a>
        <?php endif; ?>
      </div>
    </nav>
  </header>

  <div class="cm-container cm-layout<?= $cmShowAside ? '' : ' cm-layout-wide' ?>">
    <main class="cm-main" id="cm-main" tabindex="-1">
      <?= $theme_slots['content_before'] ?? '' ?>
      <?= $body ?>
      <?= $theme_slots['content_after'] ?? '' ?>
    </main>

    <?php if ($cmShowAside): ?>
      <aside class="cm-aside" aria-label="社区侧栏">
        <section class="cm-widget cm-widget-cta">
          <p class="cm-kicker">COMMUNITY</p>
          <h2>加入 <?= e($cmSite) ?></h2>
          <p>分享经验、获取资源，与同好一起持续成长。</p>
          <?php if ($cmUser !== null): ?>
            <a class="cm-button cm-button-block" href="/new">发布主题</a>
            <a class="cm-button cm-button-ghost cm-button-block" href="/me">进入会员中心</a>
          <?php else: ?>
            <a class="cm-button cm-button-block" href="/register">免费注册</a>
            <a class="cm-button cm-button-ghost cm-button-block" href="/login">已有账号登录</a>
          <?php endif; ?>
        </section>

        <section class="cm-widget">
          <header class="cm-widget-head"><h2>讨论分区</h2><a href="/">全部</a></header>
          <nav class="cm-cats" aria-label="讨论分区"><?= $left ?></nav>
        </section>

        <?php if ($cmCommerce): ?>
          <section class="cm-widget cm-widget-vip">
            <p class="cm-kicker">LITEBBS VIP</p>
            <h2><?= $cmVip ? '会员权益已生效' : '开通 VIP 会员' ?></h2>
            <p>会员价购买、VIP 免费资源与专属标识。</p>
            <a class="cm-button cm-button-block<?= $cmVip ? ' cm-button-ghost' : '' ?>" href="/vip"><?= $cmVip ? '查看会员中心' : '立即开通' ?></a>
          </section>

          <section class="cm-widget">
            <header class="cm-widget-head"><h2>资源入口</h2></header>
            <nav class="cm-quick-links">
              <a href="/shop">资源商城</a>
              <a href="/me?tab=orders">我的订单</a>
              <a href="/me?tab=downloads">已购下载</a>
              <a href="/me?tab=charge">余额充值</a>
            </nav>
          </section>
        <?php endif; ?>

        <?= $theme_slots['sidebar'] ?? '' ?>
      </aside>
    <?php endif; ?>
  </div>

  <?= $theme_slots['footer_before'] ?? '' ?>
  <?= $theme_slots['footer'] ?? '' ?>

  <footer class="cm-footer">
    <div class="cm-container cm-footer-grid">
      <div class="cm-footer-brand">
        <a class="cm-brand" href="/">
          <span class="cm-brand-mark" aria-hidden="true">C</span>
          <span class="cm-brand-text"><b><?= e($cmSite) ?></b><em>RESOURCE COMMUNITY</em></span>
        </a>
        <p>轻量、开放的资源与讨论社区，支持付费内容、会员权益与在线支付。</p>
      </div>
      <nav class="cm-footer-col" aria-label="社区">
        <h2>社区</h2>
        <a href="/">首页</a>
        <a href="/search">搜索</a>
        <?php if ($cmUser !== null): ?><a href="/new">发布主题</a><?php endif; ?>
        <a href="/messages">私信</a>
      </nav>
      <nav class="cm-footer-col" aria-label="商城">
        <h2>商城</h2>
        <?php if ($cmCommerce): ?>
          <a href="/shop">资源商城</a>
          <a href="/vip">VIP 会员</a>
          <a href="/me?tab=orders">我的订单</a>
          <a href="/me?tab=downloads">已购下载</a>
        <?php else: ?>
          <a href="/">最新主题</a>
          <a href="/search">查找资源</a>
        <?php endif; ?>
      </nav>
      <nav class="cm-footer-col" aria-label="账户">
        <h2>账户</h2>
        <?php if ($cmUser !== null): ?>
          <a href="/me">会员中心</a>
          <a href="/me?tab=profile">个人资料</a>
          <a href="/u/<?= rawurlencode((string)$cmUser['username']) ?>">公开资料</a>
          <?php if (($cmUser['role'] ?? '') === 'admin'): ?><a href="/admin">管理后台</a><?php endif; ?>
        <?php else: ?>
          <a href="/login">登录</a>
          <a href="/register">注册账号</a>
          <a href="/search">浏览内容</a>
        <?php endif; ?>
      </nav>
    </div>
    <div class="cm-container cm-footer-bottom">
      <span>© <?= (int)date('Y') ?> <?= e($cmSite) ?></span>
      <span>Powered by LiteBBS · Max Theme</span>
    </div>
  </footer>

  <?php if ($cmCommerce): ?>
    <a class="cm-float-vip" href="/vip" aria-label="开通 VIP 会员">
      <svg viewBox="0 0 24 24" fill="none" aria-hidden="true"><path d="m12 3 2.6 5.4 5.9.8-4.3 4.1 1.1 5.8L12 16.4 6.7 19.1l1.1-5.8L3.5 9.2l5.9-.8L12 3Z" stroke="currentColor" stroke-width="1.6" stroke-linejoin="round"/></svg>
      <span>VIP</span>
    </a>
  <?php endif; ?>
  <button class="cm-back-top" type="button" data-cm-top aria-label="回到顶部">
    <svg viewBox="0 0 24 24" fill="none" aria-hidden="true"><path d="M12 19V5m0 0-5.5 5.5M12 5l5.5 5.5" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round"/></svg>
  </button>

  <?= $plugin_javascripts ?>
  <?= $theme_slots['body_end'] ?? '' ?>
</body>
</html>
