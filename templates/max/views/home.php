<?php
declare(strict_types=1);

$cmTopics = is_array($topics ?? null) ? $topics : [];
$cmHeroTitle = trim((string)($settings['hero_title'] ?? '')) ?: '发现资源，连接同好';
$cmHeroText = trim((string)($settings['hero_text'] ?? '')) ?: '精选教程、素材与工具，支持在线购买、会员权益与高速下载。';
$cmSlotContext = ['topics' => $cmTopics, 'viewer' => $viewer, 'next_page' => null];
?>
<section class="cm-hero">
  <div class="cm-hero-copy">
    <p class="cm-kicker">CURATED RESOURCES · OPEN COMMUNITY</p>
    <h1><?= e($cmHeroTitle) ?></h1>
    <p><?= e($cmHeroText) ?></p>
    <div class="cm-hero-actions">
      <a class="cm-button" href="<?= $viewer ? '/new' : '/register' ?>"><?= $viewer ? '发布主题' : '免费加入' ?></a>
      <a class="cm-button cm-button-ghost" href="/search">搜索资源</a>
    </div>
    <ul class="cm-hero-points">
      <li>精选教程</li>
      <li>付费下载</li>
      <li>VIP 权益</li>
      <li>在线支付</li>
    </ul>
  </div>
  <div class="cm-hero-art" aria-hidden="true">
    <span class="cm-hero-orb cm-hero-orb-a"></span>
    <span class="cm-hero-orb cm-hero-orb-b"></span>
    <div class="cm-hero-sheet">
      <span class="cm-hero-line"></span>
      <span class="cm-hero-line"></span>
      <span class="cm-hero-line short"></span>
      <div class="cm-hero-chips"><i></i><i></i><i></i></div>
    </div>
  </div>
</section>

<?= extension_slot('home.feed.before', $cmSlotContext) ?>

<section class="cm-feed-section" aria-labelledby="cm-latest-title">
  <header class="cm-section-head">
    <div>
      <p class="cm-kicker">LATEST TOPICS</p>
      <h2 id="cm-latest-title">最新主题</h2>
    </div>
    <div class="cm-section-actions">
      <span class="cm-count"><?= count($cmTopics) ?> 条内容</span>
      <a class="cm-button cm-button-small" href="<?= $viewer ? '/new' : '/login' ?>"><?= $viewer ? '发布主题' : '登录发布' ?></a>
    </div>
  </header>

  <?php if (!$cmTopics): ?>
    <div class="cm-empty">
      <span class="cm-empty-mark" aria-hidden="true">◇</span>
      <h3>还没有主题</h3>
      <p>成为第一个分享资源与想法的人。</p>
      <a class="cm-button" href="<?= $viewer ? '/new' : '/login' ?>"><?= $viewer ? '发布主题' : '登录后发布' ?></a>
    </div>
  <?php else: ?>
    <div class="cm-feed">
      <?php foreach ($cmTopics as $cmIndex => $cmTopic): ?>
        <?= $partials->render('topic-card', ['topic' => $cmTopic, 'viewer' => $viewer, 'context' => 'home', 'show_category' => true, 'index' => $cmIndex]) ?>
      <?php endforeach; ?>
    </div>
  <?php endif; ?>
</section>

<?= extension_slot('home.feed.after', $cmSlotContext) ?>

<div class="cm-pagination-wrap"><?= $pagination ?></div>
