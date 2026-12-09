<?php
declare(strict_types=1);

$cmTopic = is_array($topic ?? null) ? $topic : [];
$cmPosts = is_array($posts ?? null) ? $posts : [];
?>
<nav class="cm-breadcrumb" aria-label="面包屑">
  <a href="/">首页</a>
  <span aria-hidden="true">/</span>
  <a href="<?= e(category_url(['id' => (int)($cmTopic['category_id'] ?? 0), 'slug' => (string)($cmTopic['category_slug'] ?? '')])) ?>"><?= e((string)($cmTopic['category'] ?? '分区')) ?></a>
  <span aria-hidden="true">/</span>
  <span><?= e((string)($cmTopic['title'] ?? '主题')) ?></span>
</nav>

<section class="cm-topic-view" aria-label="<?= e((string)($cmTopic['title'] ?? '主题')) ?>">
  <div class="cm-article-card">
    <?= $content ?>
  </div>
</section>
