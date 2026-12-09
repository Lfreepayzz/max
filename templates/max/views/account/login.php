<?php
declare(strict_types=1);
?>
<section class="cm-auth">
  <aside class="cm-auth-aside">
    <p class="cm-kicker">WELCOME BACK</p>
    <h1>回到你的资源社区</h1>
    <p>登录后可发布主题、购买资源、查看订单与管理会员权益。</p>
    <ul class="cm-auth-points">
      <li><b>付费内容</b><span>购买后立即解锁隐藏内容与附件下载</span></li>
      <li><b>会员权益</b><span>VIP 会员价、免费资源与专属标识</span></li>
      <li><b>订单记录</b><span>在线支付、余额充值与已购下载一目了然</span></li>
    </ul>
    <a class="cm-auth-link" href="/register">还没有账号？立即注册</a>
  </aside>
  <div class="cm-auth-card">
    <?= $content ?>
  </div>
</section>
