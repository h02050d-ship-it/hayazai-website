// =====================================================
// Google Analytics 4（全ページ共通・components.js経由で一括導入）
// =====================================================
(function () {
  var s = document.createElement('script');
  s.async = true;
  s.src = 'https://www.googletagmanager.com/gtag/js?id=G-EQLK2295RN';
  document.head.appendChild(s);
  window.dataLayer = window.dataLayer || [];
  window.gtag = function () { dataLayer.push(arguments); };
  gtag('js', new Date());
  gtag('config', 'G-EQLK2295RN');

  // 自前アクセス計測（js/hz.js・gtagイベントもミラーする。adblock対策で名前は hz）
  var hz = document.createElement('script');
  hz.src = '/js/hz.js?v=3';
  document.head.appendChild(hz);

  // LINEリンククリック計測
  document.addEventListener('click', function (e) {
    var a = e.target.closest && e.target.closest('a[href*="line.me"], a[href*="lin.ee"]');
    if (a) gtag('event', 'line_click', { page_path: location.pathname });
  });

  // 電話番号タップ計測（広告の成果として数える）
  document.addEventListener('click', function (e) {
    var a = e.target.closest && e.target.closest('a[href^="tel:"]');
    if (a) gtag('event', 'tel_click', { page_path: location.pathname });
  });

  // 主要ボタンのクリック計測（data-cta="hero_quote" など）
  document.addEventListener('click', function (e) {
    var a = e.target.closest && e.target.closest('[data-cta]');
    if (a) gtag('event', 'cta_click', { cta: a.getAttribute('data-cta'), page_path: location.pathname });
  });

  // フォーム送信計測（type別: sample=サンプル請求 / quote=法人見積もり / その他=問い合わせ）
  document.addEventListener('submit', function (e) {
    var f = e.target;
    if (!f || f.tagName !== 'FORM') return;
    var typeInput = f.querySelector('input[name="type"], select[name="type"]');
    var type = (typeInput && typeInput.value) || 'contact';
    var isOrder = f.id === 'order-form' || /order\.php/.test(f.getAttribute('action') || '');
    var eventName = isOrder ? 'order_submit'
                  : type === 'sample' ? 'sample_request'
                  : type === 'quote'  ? 'quote_request'
                  : 'contact_submit';
    gtag('event', eventName, { page_path: location.pathname });
  });
})();

// =====================================================
// 共通ヘッダー・フッター生成
// =====================================================

function renderHeader() {
  const html = `
  <header class="site-header">
    <div class="header-inner">
      <a href="/" class="site-logo" aria-label="桧といえば 林材木店 トップへ">
        <svg class="logo-bubble" viewBox="0 0 142 36" width="142" height="36" aria-hidden="true" focusable="false"><path d="M18 2H99C107 2 112.5 6.3 114.4 12C122 13.8 131 13.2 140 10C134 17 124 21.8 114.8 21.6C113 28.8 107 34 99 34H18A16 16 0 0 1 18 2Z"/><text x="62" y="23" text-anchor="middle">桧といえば<tspan>！</tspan></text></svg>
        <span class="logo-stack">
          <span class="logo-name">林材木店</span>
          <span class="logo-bar" aria-hidden="true"></span>
          <span class="logo-tag">無垢桧フローリング・羽目板専門</span>
        </span>
      </a>
      <nav class="header-nav">
        <a href="/products.html">商品一覧</a>
        <a href="/markets.html">取扱店一覧</a>
        <a href="/gallery.html">施工事例</a>
        <a href="/faq.html">お悩み解決</a>
        <a href="/blog.html">ブログ</a>
        <span class="nav-pills">
        <a href="/order.html" class="nav-pill nav-pill-quote">お見積もり</a>
        <a href="/contact.html" class="nav-pill nav-pill-contact">お問い合わせ</a>
        <a href="https://line.me/R/ti/p/@352ngeni" target="_blank" rel="noopener" class="nav-pill nav-line-link" aria-label="LINEで相談">
          <svg viewBox="0 0 24 24" width="14" height="14" fill="currentColor" aria-hidden="true"><path d="M12 3C6.48 3 2 6.76 2 11.4c0 2.93 1.97 5.5 4.94 6.96-.18 1.05-.71 3-.81 3.47-.12.59.22.59.46.43.19-.12 3.04-2.07 4.27-2.92.37.05.74.07 1.14.07 5.52 0 10-3.76 10-8.4S17.52 3 12 3z"/></svg>
          LINEで相談
        </a>
        <a href="/sample.html" class="nav-pill nav-sample-link">無料サンプル</a>
        </span>
      </nav>
      <div class="header-actions">
        <button class="hamburger" id="hamburger" aria-label="メニューを開く">
          <span></span><span></span><span></span>
        </button>
      </div>
    </div>
  </header>

  <div class="mobile-nav" id="mobile-nav">
    <div class="mobile-nav-inner">
      <button class="mobile-nav-close" id="mobile-close">✕</button>
      <a href="/">トップ</a>
      <a href="/products.html">商品一覧</a>
      <a href="/markets.html">取扱店一覧</a>
      <a href="/gallery.html">施工事例</a>
      <a href="/faq.html">お悩み解決</a>
      <a href="/blog.html">ブログ</a>
      <a href="/order.html">お見積もり</a>
      <a href="/contact.html">お問い合わせ</a>
      <a href="https://line.me/R/ti/p/@352ngeni" target="_blank" rel="noopener" class="mobile-line-link">💬 LINEで相談</a>
      <a href="/sample.html">無料サンプル請求</a>
    </div>
  </div>`;

  const el = document.getElementById('site-header');
  if (el) el.outerHTML = html;
  else document.body.insertAdjacentHTML('afterbegin', html);
  // ≡メニュー開閉（cart.js を読まないページ＝トップ等でも動くようにここで結ぶ）
  const hb = document.getElementById('hamburger');
  const mn = document.getElementById('mobile-nav');
  const mc = document.getElementById('mobile-close');
  if (hb && mn && !hb.dataset.bound) {
    hb.dataset.bound = '1';
    hb.addEventListener('click', () => mn.classList.add('open'));
    if (mc) mc.addEventListener('click', () => mn.classList.remove('open'));
    mn.addEventListener('click', e => { if (e.target === mn) mn.classList.remove('open'); });
  }
}

function renderFooter() {
  const html = `
  <footer class="site-footer">
    <div class="footer-inner">
      <div class="footer-top">
        <div>
          <div class="footer-logo">林材木店</div>
          <p class="footer-desc">
            創業昭和43年。自社工場で、天然乾燥・超仕上げにこだわった
            無垢桧フローリング・羽目板を製造し、全国へお届けしています。
          </p>
          <div class="footer-contact">
            <a href="tel:0538582395">📞 0538-58-2395（平日 9:00〜17:00）</a>
            <a href="mailto:info@hayazai.com">✉ info@hayazai.com</a>
            <a href="https://line.me/R/ti/p/@352ngeni" target="_blank" rel="noopener">💬 LINEで相談（友だち追加）</a>
          </div>
        </div>
        <div class="footer-nav">
          <h4>商品・サービス</h4>
          <ul>
            <li><a href="/products.html?cat=flooring15">桧フローリング 15mm</a></li>
            <li><a href="/products.html?cat=flooring12">桧フローリング 12mm</a></li>
            <li><a href="/products.html?cat=panel">桧羽目板</a></li>
            <li><a href="/sample.html">🎁 無料サンプル請求</a></li>
            <li><a href="/fushi-jissun.html">🖨 節の大きさ 実寸大見本（印刷用）</a></li>
          </ul>
        </div>
        <div class="footer-nav">
          <h4>情報・サポート</h4>
          <ul>
            <li><a href="/diy.html">🔨 DIYの方へ（張り方ガイド）</a></li>
            <li><a href="/gallery.html">施工事例</a></li>
            <li><a href="/voice.html">お客様の声</a></li>
            <li><a href="/blog.html">ブログ・コラム</a></li>
            <li><a href="/faq.html">よくある質問</a></li>
            <li><a href="/shipping.html">送料のご案内</a></li>
            <li><a href="/markets.html">取扱店一覧（市場・代理店）</a></li>
            <li><a href="/download.html">取扱店様専用（販促チラシDL）</a></li>
            <li><a href="/dealer.html">取扱店募集（市場・販売店さま）</a></li>
            <li><a href="/contact.html">お問い合わせ</a></li>
          </ul>
        </div>
        <div class="footer-nav">
          <h4>会社情報</h4>
          <ul>
            <li><a href="/company.html">会社概要</a></li>
            <li><a href="/tokushoho.html">特定商取引法に基づく表記</a></li>
            <li><a href="/privacy.html">プライバシーポリシー</a></li>
          </ul>
        </div>
      </div>
      <div class="footer-bottom">
        <span>〒437-1203 静岡県磐田市福田5490-47</span>
        <span>© ${new Date().getFullYear()} 株式会社林材木店 All Rights Reserved.</span>
      </div>
    </div>
  </footer>`;

  const el = document.getElementById('site-footer');
  if (el) el.outerHTML = html;
  else document.body.insertAdjacentHTML('beforeend', html);
}

function renderFloatingLineButton() {
  const html = `
  <a href="https://line.me/R/ti/p/@352ngeni" target="_blank" rel="noopener"
     class="floating-line-banner" aria-label="LINEで友だち追加・相談">
    <span class="flb-badge">無料相談OK</span>
    <span class="flb-icon">
      <svg viewBox="0 0 36 36" fill="none" aria-hidden="true">
        <path fill="#fff" d="M18 6C11.4 6 6 10.3 6 15.6c0 4.75 4.3 8.73 10.1 9.48.39.08.92.26 1.06.6.12.3.08.78.04 1.09l-.17 1.03c-.05.3-.24 1.19 1.04.65 1.28-.54 6.9-4.06 9.41-6.96C29.2 19.6 30 17.7 30 15.6 30 10.3 24.6 6 18 6Z"/>
        <path fill="#06C755" d="M14.2 13.1h-1.05c-.16 0-.29.13-.29.29v4.52c0 .16.13.29.29.29h1.05c.16 0 .29-.13.29-.29v-4.52c0-.16-.13-.29-.29-.29Zm9.36 0h-1.05c-.16 0-.29.13-.29.29v2.69l-2.07-2.8a.3.3 0 0 0-.05-.06l-.03-.02h-.02l-.02-.01h-1.13c-.16 0-.29.13-.29.29v4.52c0 .16.13.29.29.29h1.05c.16 0 .29-.13.29-.29v-2.69l2.08 2.81c.01.02.03.04.05.05h.02l.02.01h1.13c.16 0 .29-.13.29-.29v-4.52c0-.16-.13-.29-.29-.29Zm-12.04 3.74H9.5v-3.45c0-.16-.13-.29-.29-.29H8.16c-.16 0-.29.13-.29.29v4.52c0 .08.03.15.08.2.05.05.12.08.2.08h2.91c.16 0 .29-.13.29-.29v-1.05c0-.16-.13-.29-.29-.29Zm6.34-2.4c.16 0 .29-.13.29-.29v-1.05c0-.16-.13-.29-.29-.29h-2.91c-.08 0-.15.03-.2.08a.29.29 0 0 0-.08.2v4.52c0 .08.03.15.08.2.05.05.12.08.2.08h2.91c.16 0 .29-.13.29-.29v-1.05c0-.16-.13-.29-.29-.29h-1.57v-.6h1.57c.16 0 .29-.13.29-.29v-1.05c0-.16-.13-.29-.29-.29h-1.57v-.6h1.57Z"/>
      </svg>
    </span>
    <span class="flb-copy">桧のこと<br>何でも<br>ご相談</span>
    <span class="flb-cta">友だち追加 ›</span>
    <button class="flb-close" aria-label="閉じる" onclick="event.preventDefault();event.stopPropagation();this.closest('.floating-line-banner').style.display='none';sessionStorage.setItem('flb_hidden','1');">×</button>
  </a>`;
  if (sessionStorage.getItem('flb_hidden') !== '1') {
    document.body.insertAdjacentHTML('beforeend', html);
  }
}

function loadAiChat() {
  const s = document.createElement('script');
  const base = location.pathname.indexOf('/blog/') === 0 ? '../' : '';
  s.src = base + 'js/ai-chat.js?v=7';
  s.defer = true;
  document.body.appendChild(s);
}

// ブログ記事に「商品への導線」を入れる（記事は最後まで読まれるが商品ページへ進まないため）
// 記事中: 3つ目のh2の直前に参考価格＋サンプル/枚数計算/価格表。末尾: 既存CTAに枚数計算・取扱店ボタンを追加
function renderBlogCta() {
  if (location.pathname.indexOf('/blog/') !== 0) return;
  const body = document.querySelector('.article-body');
  if (!body || document.querySelector('.blog-cta-mid')) return;
  const css = document.createElement('style');
  css.textContent = [
    '.blog-cta-mid{background:linear-gradient(135deg,#f8f2ea,#edf5ed);border:2px solid var(--wood-mid,#a8865c);border-radius:12px;padding:20px 22px;margin:36px 0}',
    '.blog-cta-mid .bcm-h{font-weight:700;color:var(--wood-dark,#3d2b1f);font-size:1rem;margin:0 0 6px}',
    '.blog-cta-mid p{font-size:0.86rem;color:var(--text-mid,#5a4a3a);line-height:1.9;margin:0 0 14px}',
    '.blog-cta-mid .bcm-btns{display:flex;gap:10px;flex-wrap:wrap}',
    '.blog-cta-mid .bcm-btns a{display:inline-block;padding:11px 18px;border-radius:8px;font-size:0.88rem;font-weight:700;text-decoration:none;line-height:1.3}',
    '.blog-cta-mid .bcm-btns .p{background:var(--wood-dark,#3d2b1f);color:#fff}',
    '.blog-cta-mid .bcm-btns .s{background:#fff;color:var(--wood-dark,#3d2b1f);border:1.5px solid var(--wood-mid,#a8865c)}',
    '@media(max-width:600px){.blog-cta-mid .bcm-btns a{flex:1 1 100%;text-align:center}}'
  ].join('\n');
  document.head.appendChild(css);
  // お手入れ・補修記事の読者は「これから買う人」ではないので、CTAの中身を変える
  const CARE_POSTS = [
    'hinoki-flooring-care', 'shimi-kabi-cleaning', 'hekomi-iron-repair',
    'sukima-sori-tsukiage', 'robot-cleaner-kaden'
  ];
  // これから張る人（畳からの改装・重ね張り）は「量と入手先」が次の一手
  const PREP_POSTS = ['tatami-to-flooring', 'kasanebari-diy'];
  const slug = location.pathname.split('/').pop().replace('.html', '');
  const isCare = CARE_POSTS.indexOf(slug) !== -1;
  const isPrep = PREP_POSTS.indexOf(slug) !== -1;
  const html = isPrep
    ? '<aside class="blog-cta-mid">' +
        '<div class="bcm-h">📏 この工事に必要な桧フローリングの量と、買える場所</div>' +
        '<p>6畳（約9.9㎡）なら、15×108mmの桧フローリングで<strong>約7束</strong>が目安です（1束8枚・約1.6㎡、ロス分を含む）。<br>お部屋の畳数を入れるだけで必要な束数がその場で分かります。実際のご購入はお近くの取扱店（木材市場・販売店）でご相談いただけます。当店は国産無垢 桧フローリングを自社工場で製材している林材木店です。</p>' +
        '<div class="bcm-btns">' +
          '<a class="p" href="../simulator.html">▶ 必要な束数を10秒で計算</a>' +
          '<a class="s" href="../markets.html">お近くの取扱店を探す</a>' +
          '<a class="s" href="../products.html">価格表を見る</a>' +
        '</div>' +
      '</aside>'
    : isCare
    ? '<aside class="blog-cta-mid">' +
        '<div class="bcm-h">🧴 お手入れの疑問と、傷みが進んだときの選択肢</div>' +
        '<p>お手入れの細かい疑問は「よくある質問」にまとめています。<br>傷みが広い範囲に及ぶ場合は、部分張り替え・全面張り替えのご相談も承ります。当店は国産無垢 桧フローリングを自社工場で製材している林材木店です。</p>' +
        '<div class="bcm-btns">' +
          '<a class="p" href="../faq.html#maintenance">お手入れのよくある質問を見る</a>' +
          '<a class="s" href="../contact.html">張り替えを相談する</a>' +
          '<a class="s" href="../products.html">桧フローリングを見る</a>' +
        '</div>' +
      '</aside>'
    : '<aside class="blog-cta-mid">' +
        '<div class="bcm-h">📐 この記事の床材＝国産無垢 桧フローリング 15×108mm（自社工場・超仕上げ）</div>' +
        '<p>参考価格 節有 <strong>¥9,240／束（8枚・約1.6㎡）〜</strong> 税込（メーカー希望小売価格・取扱店では多くの場合これより割安）。<br>お部屋の畳数を入れるだけで、必要な枚数・束数がその場で分かります。ご購入はお近くの取扱店（木材市場・販売店）でご相談いただけます。桧の質感は<a href="../sample.html">無料サンプル</a>でもご確認いただけます。</p>' +
        '<div class="bcm-btns">' +
          '<a class="p" href="../simulator.html">▶ 必要な枚数・束数を10秒で計算</a>' +
          '<a class="s" href="../markets.html">お近くの取扱店を探す</a>' +
          '<a class="s" href="../products.html">価格表を見る</a>' +
        '</div>' +
      '</aside>';
  const h2s = body.querySelectorAll('h2');
  const anchor = h2s.length >= 3 ? h2s[2] : (h2s.length >= 2 ? h2s[1] : null);
  if (anchor) anchor.insertAdjacentHTML('beforebegin', html);
  else body.insertAdjacentHTML('beforeend', html);
  // 2026-10-13 K022: これから張る人（畳からの改装・重ね張り）の記事は、末尾も「取扱店＋工場直送の見積」を主にする（サンプルは文中リンクへ）
  const endCta = body.querySelector('.article-cta');
  if (isPrep && endCta) {
    const h3 = endCta.querySelector('h3');
    const p = endCta.querySelector('p');
    const btns = endCta.querySelector('div');
    if (h3) h3.textContent = '🔨 この工事の桧フローリング、お近くの取扱店でご用意できます';
    if (p) p.innerHTML = '6畳なら<strong>約7束</strong>が目安（1束8枚・約1.6㎡、ロス分を含む）。全国の木材市場・販売店（取扱店）でご購入いただけます。<br>お近くに取扱店がない場合は工場から直接お届けします（送料込みの見積もりを無料でお返しします）。桧の質感は<a href="../sample.html" style="color:#fff;text-decoration:underline;">無料サンプル</a>で、「畳の厚みが58mmだった」等の具体的なご相談はお電話（0538-58-2395）でも承ります。';
    if (btns) btns.innerHTML =
      '<a href="../markets.html" class="btn btn-lg" style="background:#fff;color:var(--wood-dark);">お近くの取扱店を探す</a>' +
      '<a href="../order.html" class="btn btn-lg btn-outline" style="border-color:rgba(255,255,255,0.7);color:#fff;">工場直送の見積もりを依頼</a>';
    return;
  }
  // 末尾CTA: サンプル1本だけなら枚数計算を主ボタンにし、取扱店も並べる
  const endBtns = body.querySelector('.article-cta div');
  if (endBtns && endBtns.querySelectorAll('a').length === 1) {
    const only = endBtns.querySelector('a');
    // サンプル1本だけの記事は、実績のある「枚数計算」を主ボタンに入れ替える
    if (only && /sample\.html/.test(only.getAttribute('href') || '')) {
      only.style.background = 'transparent';
      only.style.color = '#fff';
      only.style.border = '1.5px solid rgba(255,255,255,0.7)';
      endBtns.insertAdjacentHTML('afterbegin',
        '<a href="../simulator.html" class="btn btn-lg" style="background:#fff;color:var(--wood-dark);">▶ 必要枚数を10秒で計算</a>');
    } else {
      endBtns.insertAdjacentHTML('beforeend',
        '<a href="../simulator.html" class="btn btn-lg btn-outline" style="border-color:rgba(255,255,255,0.7);color:#fff;">必要枚数を計算する</a>');
    }
    endBtns.insertAdjacentHTML('beforeend',
      '<a href="../markets.html" class="btn btn-lg btn-outline" style="border-color:rgba(255,255,255,0.7);color:#fff;">お近くの取扱店を探す</a>');
  }
}

document.addEventListener('DOMContentLoaded', () => {
  renderHeader();
  renderFooter();
  renderFloatingLineButton();
  renderBlogCta();
  // loadAiChat(); // 2026-10-19 AIに質問ボタンを撤去（本人依頼）
});
