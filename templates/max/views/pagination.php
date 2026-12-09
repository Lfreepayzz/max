<?php
declare(strict_types=1);

$cmPagination = is_array($pagination ?? null) ? $pagination : [];
$cmPages = is_array($cmPagination['pages'] ?? null) ? $cmPagination['pages'] : [];
$cmCurrent = (int)($cmPagination['current_page'] ?? 1);
$cmNext = (string)($cmPagination['next_url'] ?? '');
$cmIsTopic = (string)($cmPagination['context'] ?? '') === 'topic';
$cmPrevUrl = '';
foreach ($cmPages as $cmPage) {
    if ((int)($cmPage['number'] ?? 0) === $cmCurrent - 1) {
        $cmPrevUrl = (string)($cmPage['url'] ?? '');
        break;
    }
}
if ($cmPrevUrl === '' && $cmCurrent > 1 && $cmPages) {
    $cmPrevUrl = (string)($cmPages[0]['url'] ?? '');
}
if (!$cmPages && $cmNext === '') return;
if ($cmPrevUrl === '' && $cmNext === '' && count($cmPages) <= 1) return;
?>
<nav class="cm-pagination" aria-label="<?= $cmIsTopic ? '回复分页' : '列表分页' ?>">
  <?php if ($cmPrevUrl !== ''): ?>
    <a class="cm-page cm-page-arrow" rel="prev" href="<?= e($cmPrevUrl) ?>">上一页</a>
  <?php endif; ?>
  <?php foreach ($cmPages as $cmPage): ?>
    <?php $cmNumber = (int)($cmPage['number'] ?? 0); ?>
    <?php if ($cmNumber < 1): continue; endif; ?>
    <?php if (!empty($cmPage['current'])): ?>
      <span class="cm-page is-current" aria-current="page"><?= $cmNumber ?></span>
    <?php else: ?>
      <a class="cm-page" href="<?= e((string)($cmPage['url'] ?? '')) ?>"><?= $cmNumber ?></a>
    <?php endif; ?>
  <?php endforeach; ?>
  <?php if ($cmNext !== ''): ?>
    <a class="cm-page cm-page-arrow" rel="next" href="<?= e($cmNext) ?>"><?= $cmIsTopic ? '更多回复' : '下一页' ?></a>
  <?php endif; ?>
</nav>
