(() => {
  const doc = document;
  const header = doc.querySelector('[data-cm-header]');
  const burger = doc.querySelector('[data-cm-burger]');
  const nav = doc.querySelector('[data-cm-nav]');

  if (burger && nav) {
    burger.addEventListener('click', () => {
      const open = nav.classList.toggle('is-open');
      burger.setAttribute('aria-expanded', open ? 'true' : 'false');
      burger.setAttribute('aria-label', open ? '关闭导航菜单' : '打开导航菜单');
    });
    nav.addEventListener('click', (event) => {
      if (event.target.closest('a')) {
        nav.classList.remove('is-open');
        burger.setAttribute('aria-expanded', 'false');
      }
    });
  }

  if (header) {
    const setScrolled = () => header.classList.toggle('is-scrolled', window.scrollY > 8);
    setScrolled();
    window.addEventListener('scroll', setScrolled, { passive: true });
  }

  const userMenu = doc.querySelector('[data-cm-user]');
  if (userMenu) {
    const close = () => userMenu.removeAttribute('open');
    doc.addEventListener('click', (event) => {
      if (!userMenu.contains(event.target)) close();
    });
    doc.addEventListener('keydown', (event) => {
      if (event.key === 'Escape') close();
    });
  }

  const topButton = doc.querySelector('[data-cm-top]');
  if (topButton) {
    const setVisible = () => topButton.classList.toggle('is-visible', window.scrollY > 480);
    setVisible();
    window.addEventListener('scroll', setVisible, { passive: true });
    topButton.addEventListener('click', () => window.scrollTo({ top: 0, behavior: 'smooth' }));
  }

  const topicId = doc.querySelector('.topic-page-heading[data-topic-id]')?.dataset.topicId;
  if (/^[1-9][0-9]*$/.test(topicId || '')) {
    const recordView = () => fetch(`/topic-views/${topicId}`, {
      method: 'POST',
      credentials: 'same-origin',
    }).catch(() => {});
    const scheduleView = () => 'requestIdleCallback' in window
      ? window.requestIdleCallback(recordView, { timeout: 2000 })
      : window.setTimeout(recordView, 250);
    if (doc.readyState === 'complete') scheduleView();
    else window.addEventListener('load', scheduleView, { once: true });
  }

  const composer = doc.querySelector('#reply-composer');
  const textarea = doc.querySelector('#reply-body');
  if (composer && textarea) {
    const note = composer.querySelector('.reply-quote-note');
    const quoteInput = doc.querySelector('#reply-to-post');
    doc.querySelectorAll('.reply-floor').forEach((button) => {
      button.addEventListener('click', () => {
        const post = button.closest('.post');
        const floor = button.dataset.floor || '';
        if (quoteInput) quoteInput.value = post?.id.replace(/^p/, '') || '';
        if (note) {
          note.hidden = false;
          note.querySelector('strong').textContent = `回复 ${floor} 楼`;
          note.querySelector('blockquote').textContent = post?.querySelector('.body')?.textContent?.trim() || '';
        }
        composer.scrollIntoView({ behavior: 'smooth', block: 'start' });
        textarea.focus({ preventScroll: true });
        textarea.setSelectionRange(textarea.value.length, textarea.value.length);
      });
    });
  }

  const quickAmounts = doc.querySelector('[data-commerce-amounts]');
  if (quickAmounts) {
    const amountInput = quickAmounts.closest('form')?.querySelector('input[name="amount"]');
    const amountButtons = quickAmounts.querySelectorAll('button[data-amount]');
    const syncAmount = () => {
      amountButtons.forEach((button) => {
        button.classList.toggle('is-active', !!amountInput && button.dataset.amount === amountInput.value);
      });
    };
    if (amountInput) {
      quickAmounts.addEventListener('click', (event) => {
        const button = event.target.closest('button[data-amount]');
        if (!button) return;
        amountInput.value = button.dataset.amount || '';
        syncAmount();
        amountInput.focus({ preventScroll: true });
      });
      amountInput.addEventListener('input', syncAmount);
    }
  }

  const pay = doc.querySelector('.cm-pay[data-commerce-status-url]');
  if (pay) {
    const statusUrl = pay.getAttribute('data-commerce-status-url') || '';
    const redirectUrl = pay.getAttribute('data-commerce-redirect') || '';
    const statusBox = pay.querySelector('[data-commerce-status]');
    if (statusUrl && redirectUrl) {
      let attempts = 0;
      const timer = window.setInterval(() => {
        attempts += 1;
        if (attempts > 120) {
          window.clearInterval(timer);
          if (statusBox) statusBox.textContent = '支付状态查询超时，请刷新页面查看订单。';
          return;
        }
        fetch(statusUrl, { headers: { Accept: 'application/json' }, credentials: 'same-origin' })
          .then((response) => response.ok ? response.json() : null)
          .then((data) => {
            if (!data || typeof data !== 'object') return;
            if (data.paid === true) {
              window.clearInterval(timer);
              if (statusBox) statusBox.textContent = '支付成功，正在跳转…';
              window.location.assign(redirectUrl);
            } else if (data.status === 'closed' || data.status === 'expired') {
              window.clearInterval(timer);
              if (statusBox) statusBox.textContent = '订单已关闭，请重新下单。';
            }
          })
          .catch(() => {});
      }, 3000);
    }
  }
})();
