<?php
declare(strict_types=1);

$cmTopic = is_array($topic ?? null) ? $topic : [];
$cmContext = (string)($context ?? 'home');
$cmShowCategory = !empty($show_category);
$cmIndex = (int)($index ?? 0);
$cmTone = 'cm-tone-'.(($cmIndex % 6) + 1);
$cmItem = new TopicListItem($cmTopic, $viewer, $cmContext);
$cmHref = topic_url($cmTopic);
$cmTitle = (string)($cmTopic['title'] ?? '');
$cmCategory = (string)($cmTopic['category'] ?? '');
$cmReplies = (int)($cmTopic['reply_count'] ?? 0);
$cmViews = (int)($cmTopic['view_count'] ?? 0);
$cmCreated = (string)($cmTopic['created_at'] ?? '');
$cmReplyAt = (string)($cmTopic['reply_created_at'] ?? '');
$cmReplyUser = (string)($cmTopic['reply_username'] ?? '');
$cmInitial = text_slice($cmCategory !== '' ? $cmCategory : $cmTitle, 0, 1);
$cmBadge = function_exists('commerce_feed_badge') ? commerce_feed_badge($cmTopic, $viewer) : '';
$cmDatetime = static fn(string $value): string => $value === '' ? '' : str_replace(' ', 'T', substr($value, 0, 19));
?>
<article class="cm-card<?= !empty($cmTopic['is_pinned']) ? ' is-pinned' : '' ?>" data-topic-id="<?= (int)($cmTopic['id'] ?? 0) ?>">
  <a class="cm-card-cover <?= e($cmTone) ?>" href="<?= e($cmHref) ?>" aria-hidden="true" tabindex="-1">
    <span class="cm-card-cover-cat"><?= e($cmCategory) ?></span>
    <b><?= e($cmInitial) ?></b>
    <?php if (!empty($cmTopic['is_pinned'])): ?><em class="cm-pin">置顶</em><?php endif; ?>
  </a>
  <div class="cm-card-body">
    <div class="cm-card-tags">
      <?php if ($cmShowCategory && $cmCategory !== ''): ?>
        <a class="cm-chip" href="<?= e(category_url(['id' => (int)($cmTopic['category_id'] ?? 0), 'slug' => (string)($cmTopic['category_slug'] ?? '')])) ?>"><?= e($cmCategory) ?></a>
      <?php endif; ?>
      <?php if (!empty($cmTopic['is_pinned'])): ?><span class="cm-chip cm-chip-pin">置顶</span><?php endif; ?>
      <?= $cmBadge ?>
    </div>
    <h2 class="cm-card-title"><a href="<?= e($cmHref) ?>"><?= e($cmTitle) ?></a><?= extension_topic_title_suffix($cmItem) ?></h2>
    <div class="cm-card-meta">
      <a class="cm-author" href="<?= e(user_url((string)($cmTopic['username'] ?? ''))) ?>">
        <span class="cm-author-avatar" aria-hidden="true"><?= e(text_slice((string)($cmTopic['username'] ?? '?'), 0, 1)) ?></span>
        <?= e((string)($cmTopic['username'] ?? '')) ?>
      </a>
      <?php if ($cmCreated !== ''): ?>
        <time datetime="<?= e($cmDatetime($cmCreated)) ?>"><?= e(relative_time_label($cmCreated)) ?></time>
      <?php endif; ?>
      <span class="cm-views"><?= $cmViews ?> 浏览</span>
      <?= extension_topic_list_columns($cmItem) ?>
    </div>
    <?php if ($cmReplies > 0 && $cmReplyUser !== '' && $cmReplyAt !== ''): ?>
      <p class="cm-card-last">最后回复 <b><?= e($cmReplyUser) ?></b> · <?= e(relative_time_label($cmReplyAt)) ?></p>
    <?php endif; ?>
  </div>
  <a class="cm-card-replies" href="<?= e($cmHref) ?>#replies" aria-label="<?= $cmReplies ?> 条回复">
    <b><?= $cmReplies ?></b><span>回复</span>
  </a>
</article>
