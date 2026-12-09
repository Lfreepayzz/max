<?php
declare(strict_types=1);

$cmCategory = is_array($category ?? null) ? $category : [];
$cmTopics = is_array($topics ?? null) ? $topics : [];
$cmSlotContext = ['category' => $cmCategory, 'topics' => $cmTopics, 'viewer' => $viewer, 'next_page' => null];
?>
<nav class="cm-breadcrumb" aria-label="面包屑">
  <a href="/">首页</a>
  <span aria-hidden="true">/</span>
  <span><?= e((string)($cmCategory['title'] ?? '分区')) ?></span>
</nav>

<section class="cm-category-head">
  <div>
    <p class="cm-kicker">CATEGORY</p>
    <h1><?= e((string)($cmCategory['title'] ?? '分区')) ?></h1>
    <p><?= e((string)($cmCategory['description'] ?? '浏览该分区下的全部主题。')) ?></p>
  </div>
  <a class="cm-button" href="<?= $viewer ? '/new' : '/login' ?>"><?= $viewer ? '在此发布' : '登录发布' ?></a>
</section>

<?= extension_slot('category.header.after', $cmSlotContext) ?>
<?= extension_slot('category.feed.before', $cmSlotContext) ?>

<section class="cm-feed-section" aria-label="<?= e((string)($cmCategory['title'] ?? '分区')) ?>主题列表">
  <header class="cm-section-head">
    <div>
      <p class="cm-kicker">TOPICS</p>
      <h2>主题列表</h2>
    </div>
    <span class="cm-count"><?= count($cmTopics) ?> 条内容</span>
  </header>

  <?php if (!$cmTopics): ?>
    <div class="cm-empty">
      <span class="cm-empty-mark" aria-hidden="true">◇</span>
      <h3>该分区还没有主题</h3>
      <p>发布第一篇内容，开启讨论。</p>
      <a class="cm-button" href="<?= $viewer ? '/new' : '/login' ?>"><?= $viewer ? '发布主题' : '登录后发布' ?></a>
    </div>
  <?php else: ?>
    <div class="cm-feed">
      <?php foreach ($cmTopics as $cmIndex => $cmTopic): ?>
        <?= $partials->render('topic-card', ['topic' => $cmTopic, 'viewer' => $viewer, 'context' => 'category', 'show_category' => false, 'index' => $cmIndex]) ?>
      <?php endforeach; ?>
    </div>
  <?php endif; ?>
</section>

<?= extension_slot('category.feed.after', $cmSlotContext) ?>

<div class="cm-pagination-wrap"><?= $pagination ?></div>
