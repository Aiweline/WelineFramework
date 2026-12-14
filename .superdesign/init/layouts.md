# Layouts — 长安汉服 / Chang'an Hanfu UI v2

Every page repeats the same four chrome blocks verbatim: **top bar → header → breadcrumb → footer**.
Source: `websites/changanhanfu.com/ui/design/*.html`.

## Top info bar (`.bar`) — dark ink strip, 40px
Renders on EVERY page. Left: shipping/duty promise. Right: track order, size help, locale chip.
```html
<div class="bar">
  <div class="set">
    <span>Free shipping over <strong>US$300</strong> · 30-day size exchange</span>
  </div>
  <div class="set">
    <a href="#">Track order</a>
    <a href="size-guide.html">Size help</a>
    <span class="locale">USD · EN</span>
  </div>
</div>
```
```css
.bar {
  display: flex; align-items: center; justify-content: space-between;
  height: 40px; padding: 0 var(--gutter);
  background: var(--ink); color: #e6dfd0;
  font-size: var(--fs-1); letter-spacing: 0.02em;
}
.bar .set { display: flex; gap: var(--sp-5); align-items: center; }
.bar a { color: #e6dfd0; }
.bar strong { color: #fffcf5; font-weight: 600; }
.locale { border: 1px solid var(--line-2); border-radius: var(--r-1); padding: 6px 10px; font-size: var(--fs-2); }
```
On the checkout page the left message changes to `Duties prepaid to US, EU and UK · 30-day size exchange`.

## Header (`.hd`) — sticky, 3-column grid
Logo (seal mark + wordmark) · nav · tools. On the home page the header is transparent over the
banner and flips to `.hd--solid` after scroll. Below 1280 the nav collapses into a menu button.
```html
<header class="hd">
  <div class="logo">
    <span class="seal-mark" aria-hidden="true">長安</span>
    <div class="logo-txt">
      <div class="zh">長安漢服</div>
      <div class="en">CHANG'AN HANFU</div>
    </div>
  </div>
  <nav class="nav">
    <a href="category.html">Hanfu<small>漢服</small></a>
    <a href="category.html">Mamian<small>馬面裙</small></a>
    <a href="journal.html">Fabric<small>面料</small></a>
    <a href="size-guide.html">Size guide<small>尺碼</small></a>
    <a href="journal.html">Journal<small>手記</small></a>
  </nav>
  <div class="tools">
    <button class="menu-btn" data-menu aria-label="Open menu" aria-expanded="false">☰</button>
    <button class="icon" data-search aria-label="Search">⌕</button>
    <button class="icon" aria-label="Account">☺</button>
    <button class="icon" data-cart aria-label="Open bag">▤<span class="badge" data-cart-count>0</span></button>
  </div>
</header>
```
```css
.hd {
  display: grid; grid-template-columns: minmax(200px, 248px) 1fr auto; align-items: center;
  gap: var(--sp-5); padding: var(--sp-4) var(--gutter);
  background: var(--paper); border-bottom: 1px solid var(--line);
  position: sticky; top: 0; z-index: 30;
}
.logo { display: flex; align-items: center; gap: var(--sp-3); }
.logo-txt { display: flex; flex-direction: column; }
.seal-mark {
  flex: 0 0 auto; width: 36px; height: 36px; display: grid; place-items: center;
  border: 1px solid var(--cinnabar); border-radius: 2px;
  background: var(--cinnabar); color: var(--white);
  font-family: var(--display-cn); font-size: 13px; line-height: 1; letter-spacing: 0.02em;
  box-shadow: inset 0 0 0 2px rgba(251, 248, 242, 0.22);
  transform: rotate(-3deg); transition: transform 0.28s ease-out;
}
.logo .zh { font-family: var(--display-cn); font-size: 26px; font-weight: 600; letter-spacing: 0.16em; line-height: 1.05; }
.logo .en { margin-top: 6px; font-size: 9.5px; letter-spacing: 0.34em; color: var(--ink-3); }
.nav { display: flex; justify-content: center; gap: var(--sp-6); font-size: var(--fs-3); }
.nav a { padding: 6px 0; border-bottom: 1px solid transparent; }
.nav a:hover { color: var(--hd-accent, var(--cinnabar-d)); border-bottom-color: var(--hd-accent, var(--cinnabar-d)); }
.nav a small { display: block; font-size: 10px; color: var(--ink-3); letter-spacing: 0.08em; }
.tools { display: flex; justify-content: flex-end; align-items: center; gap: var(--sp-3); font-size: var(--fs-2); color: var(--ink-2); }
.icon {
  width: 40px; height: 40px; border: 1px solid var(--line-2); border-radius: var(--r-1);
  display: grid; place-items: center; position: relative; color: var(--ink);
}
.icon:hover { border-color: var(--ink); }
.badge {
  position: absolute; top: -6px; right: -6px; min-width: 17px; height: 17px; padding: 0 4px;
  background: var(--cinnabar); color: var(--white); border-radius: 9px;
  font-size: 10px; font-weight: 600; display: grid; place-items: center;
}
@media (max-width: 1279px) {
  .hd .nav { display: none; }
  .hd .menu-btn { display: grid; width: 44px; height: 44px; border: 1px solid var(--line-2); border-radius: var(--r-1); place-items: center; }
}
@media (max-width: 960px) {
  .hd { grid-template-columns: 1fr auto; gap: var(--sp-3); padding: var(--sp-3) var(--gutter); }
  .nav { display: none; }
  .icon { width: 44px; height: 44px; }
}
```

## Breadcrumb (`.crumbs`)
Renders on PLP, PDP, cart. Horizontal, hairline bottom rule, muted.
```html
<nav class="crumbs" aria-label="Breadcrumb">
  <a href="home.html">Home</a><span>/</span>
  <a href="category.html">Hanfu</a><span>/</span>
  <a href="category.html">Song</a><span>/</span>
  <span data-p-crumb>Jin yu, waist-high ruqun</span>
</nav>
```
```css
.crumbs {
  display: flex; flex-wrap: nowrap; align-items: center;
  gap: var(--sp-1); padding: var(--sp-2) var(--gutter);
  border-bottom: 1px solid var(--line); font-size: var(--fs-2); color: var(--ink-3);
  overflow-x: auto; scrollbar-width: none;
}
.crumbs > * { flex: 0 0 auto; white-space: nowrap; }
.crumbs a:hover { color: var(--cinnabar-d); }
```

## Footer (`.foot`) — dark ink, 4 columns
Logo + statement · Shop · Help · Studio, then a base row with copyright and payment marks.
```html
<footer class="foot">
  <div class="foot-grid">
    <div>
      <div class="logo"><div class="zh">長安漢服</div><div class="en">CHANG'AN HANFU</div></div>
      <p>Sewn in Xi'an since 2016. Historical cuts, modern sizing, shipped worldwide with duties prepaid.</p>
    </div>
    <div>
      <h4>Shop</h4>
      <ul>
        <li><a href="#">Hanfu sets</a></li>
        <li><a href="#">Mamian skirts</a></li>
        <li><a href="#">Accessories</a></li>
        <li><a href="#">Plus sizes</a></li>
      </ul>
    </div>
    <div>
      <h4>Help</h4>
      <ul>
        <li><a href="#">Size guide</a></li>
        <li><a href="#">Shipping &amp; duties</a></li>
        <li><a href="#">Exchange &amp; returns</a></li>
        <li><a href="#">Care &amp; pressing</a></li>
      </ul>
    </div>
    <div>
      <h4>Studio</h4>
      <ul>
        <li><a href="#">Our atelier</a></li>
        <li><a href="#">Fabric library</a></li>
        <li><a href="#">Journal</a></li>
        <li><a href="#">Contact</a></li>
      </ul>
    </div>
  </div>
  <div class="foot-base">
    <span>© 2026 Chang'an Hanfu · Xi'an, China</span>
    <span>Visa · Mastercard · PayPal · Apple Pay</span>
  </div>
</footer>
```
```css
.foot { background: var(--ink); color: #e6dfd0; padding: var(--sp-8) var(--gutter) var(--sp-5); }
.foot-grid { display: grid; grid-template-columns: 1.4fr 1fr 1fr 1fr; gap: var(--sp-7); padding-bottom: var(--sp-7); border-bottom: 1px solid rgba(255, 255, 255, 0.16); }
.foot .logo .zh { color: #fffcf5; }
.foot .logo .en { color: #bfb6a4; }
.foot p { margin: var(--sp-3) 0 0; font-size: var(--fs-2); line-height: 1.8; color: #bfb6a4; max-width: 34ch; }
.foot h4 { margin: 0 0 var(--sp-3); font-size: var(--fs-2); font-weight: 600; color: #fffcf5; letter-spacing: 0.02em; }
.foot ul { margin: 0; padding: 0; list-style: none; font-size: var(--fs-2); line-height: 2; color: #bfb6a4; }
.foot a:hover { color: #fffcf5; text-decoration: underline; text-underline-offset: 3px; }
.foot-base { display: flex; justify-content: space-between; align-items: center; padding-top: var(--sp-5); font-size: var(--fs-1); color: #b8ae9b; }
@media (max-width: 960px) { .foot-grid { grid-template-columns: 1fr 1fr; gap: var(--sp-5); } }
@media (max-width: 560px) { .foot-grid { grid-template-columns: 1fr; } }
```

## Trust strip (`.trust-strip`) — 4-up hairline band
Repeats above the footer on home / PLP / cart.
```html
<div class="trust-strip">
  <div><b>Free shipping</b>On every order over $300</div>
  <div><b>Duties prepaid</b>US, EU and UK — no surprise bill</div>
  <div><b>One free size swap</b>Within 30 days of delivery</div>
  <div><b>Secure checkout</b>Visa · Mastercard · PayPal · Apple Pay</div>
</div>
```
```css
.trust-strip { display: grid; grid-template-columns: repeat(4, 1fr); border-top: 1px solid var(--hair-2); border-bottom: 1px solid var(--hair-2); }
.trust-strip > div { padding: var(--sp-4) var(--sp-5); border-right: 1px solid var(--hair); font-size: var(--fs-2); color: var(--ink-3); letter-spacing: 0.03em; }
.trust-strip > div::before { content: ""; display: block; width: 18px; height: 1px; background: var(--gold); margin-bottom: var(--sp-2); }
.trust-strip > div:last-child { border-right: 0; }
.trust-strip b { display: block; margin-bottom: 3px; color: var(--ink); font-size: var(--fs-3); letter-spacing: 0.02em; }
```
