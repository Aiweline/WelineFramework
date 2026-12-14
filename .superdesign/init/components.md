# Components — 长安汉服 / Chang'an Hanfu UI v2

Shared UI primitives, full source. Source: `websites/changanhanfu.com/ui/design/_design-v2.css`
plus the markup patterns in `home.html` / `category.html` / `product.html` / `cart.html` / `checkout.html`.

## ProductCard (`.card`)
4:5 portrait image, dynasty seal, name (serif, 2-line clamp), meta line, rating, price row, CTA.
The garment is vertical — never crop to a horizontal strip.
```html
<article class="card">
  <div class="ph">
    <img src="assets/products/shaohua.webp" alt="Huazhaoji shao hua Tang-style waist-high panelled skirt set" width="1200" height="1200" loading="lazy" />
    <span class="tag sale">−5%</span>
  </div>
  <h3 class="name"><a href="product.html?p=shaohua">Shao hua, panelled skirt</a></h3>
  <p class="meta">Tang · printed silk blend, 180 g/m²</p>
  <div class="rating"><span class="stars">★★★★☆</span><span>4.7 · 63</span></div>
  <div class="buyrow"><span class="p">$113.24 <s>$119.20</s></span><button class="add" data-add data-name="Shao hua, panelled skirt" data-price="113.24">Add to bag</button></div>
</article>
```
```css
.products { display: grid; grid-template-columns: repeat(4, 1fr); gap: var(--sp-6) var(--sp-4); }
.card { position: relative; }
.card .ph { position: relative; aspect-ratio: 4 / 5; background: var(--paper-2); border: 1px solid var(--hair); }
.card .ph:hover img { transform: scale(1.12); }
.card .ph::after {
  content: "刺繡細節"; position: absolute; left: var(--sp-3); bottom: var(--sp-3); z-index: 3;
  background: none; color: #fdf9ef;
  font-size: 11px; letter-spacing: var(--track-cn); padding: 0;
  text-shadow: 0 1px 10px rgba(17, 19, 18, 0.75);
  opacity: 0; transition: opacity 0.3s ease-out;
}
.card .ph:hover::after { opacity: 1; }
.card .name { font-family: var(--serif); font-size: var(--fs-4); line-height: 1.35; margin-top: var(--sp-3); display: -webkit-box; -webkit-line-clamp: 2; -webkit-box-orient: vertical; overflow: hidden; min-height: 2.7em; letter-spacing: 0.01em; }
.card .meta { margin-top: var(--sp-2); letter-spacing: 0.04em; }
.card .buyrow { display: flex; flex-wrap: wrap; align-items: baseline; gap: var(--sp-2); margin-top: var(--sp-2); }
.card .p { font-family: var(--serif); font-size: var(--fs-5); font-weight: 600; color: var(--ink); font-variant-numeric: tabular-nums; }
.card .p s { font-family: var(--sans); font-size: var(--fs-2); color: var(--ink-3); font-weight: 400; margin-left: 6px; }
.card .add {
  display: inline-flex; align-items: center; justify-content: center;
  width: 100%; height: 42px; margin-top: var(--sp-2);
  background: var(--ink); color: var(--white); border: 1px solid var(--ink);
  font-size: var(--fs-2); font-weight: 600;
}
.card .add:hover { background: var(--cinnabar); border-color: var(--cinnabar); color: var(--white); }
.card .tag { position: absolute; left: var(--sp-3); top: var(--sp-3); background: var(--raised); border: 1px solid var(--line-2); font-size: 10.5px; letter-spacing: 0.04em; padding: 3px 8px; }
.card .tag.sale { background: var(--cinnabar); border-color: var(--cinnabar); color: var(--white); font-weight: 600; }
.seal {
  position: absolute; left: var(--sp-3); top: var(--sp-3); z-index: 1;
  display: inline-grid; place-items: center; width: 34px; height: 34px;
  border: 1px solid currentColor; border-radius: 2px;
  font-family: var(--display-cn); font-size: 12.5px; line-height: 1; letter-spacing: 0.03em; font-weight: 600;
  color: var(--white); background: var(--cinnabar);
  box-shadow: inset 0 0 0 2px rgba(251, 248, 242, 0.22);
  transform: rotate(-3deg); transition: transform 0.28s ease-out;
}
.card:hover .seal { transform: rotate(0deg); }
.seal--moon { background: #eef1ef; color: var(--ink); border-color: var(--line-2); }
.seal--jade { background: var(--lake-d); color: var(--white); }
.seal--agar { background: #3a322a; color: var(--white); }
.seal--gold { background: var(--gold-d); color: var(--white); }
.rating { display: flex; align-items: center; gap: var(--sp-2); font-size: var(--fs-2); color: var(--ink-2); }
.stars { color: var(--cinnabar-d); letter-spacing: 2px; font-size: 13px; }
.price-now { font-family: var(--serif); font-weight: 600; font-size: var(--fs-5); color: var(--ink); line-height: 1.15; letter-spacing: 0.02em; font-variant-numeric: tabular-nums; }
.deal { display: inline-block; background: none; color: var(--cinnabar-d); font-weight: 500; font-size: 11px; letter-spacing: 0.08em; padding: 0 0 1px; border-bottom: 1px solid rgba(125, 31, 32, 0.34); }
.saving { font-size: var(--fs-2); color: var(--cinnabar-d); font-weight: 600; }
```

## DynastySeal (`.seal`)
Traditional square seal — 方印 + inner double line + slight rotation, straightens on hover.
Variants: `seal--moon` (celadon white), `seal--jade` (deep celadon), `seal--agar` (dark agarwood), `seal--gold` (deep gold).
A dynasty mark for Tang / Song / Ming / Wei-Jin / Mamian.

## FormTile / PlateLarge (`.form-tile`, `.plate-lg`)
Image + caption strip below it. Same card language for form tiles and the three-up dynasty strip.
```html
<a class="form-tile" href="category.html">
  <img src="assets/products/jinyu.webp" alt="Jin yu waist-high ruqun" width="1200" height="1200" loading="lazy" />
  <div class="cap"><b>Ruqun</b><span>3</span></div>
</a>
```
```css
.forms { display: grid; grid-template-columns: repeat(4, 1fr); gap: var(--sp-4); }
.form-tile, .plate-lg { position: relative; border: 1px solid var(--line); background: var(--raised); }
.form-tile img { height: 120px; }
.plate-lg img { height: 460px; }
.form-tile .cap, .plate-lg .cap { display: flex; justify-content: space-between; align-items: center; padding: 10px var(--sp-3); }
.form-tile .cap b, .plate-lg .cap b { font-family: var(--serif); font-size: var(--fs-3); font-weight: 600; }
.form-tile .cap span { font-size: var(--fs-1); color: var(--ink-3); }
.form-tile:hover, .plate-lg:hover { border-color: var(--ink); }
```

## DynastyTile (`.dynasty`)
4-up, 3:4 portrait, gradient caption overlay bottom-left with dynasty name + description.
```html
<a href="product.html?p=chunbu">
  <img src="assets/ui-v2/chapter-tang.webp" alt="Tang dynasty qixiong ruqun" width="768" height="1024" loading="lazy" />
  <div class="cap"><b>唐 · Tang</b><span>High Tang · chest-high hezi</span></div>
</a>
```
```css
.dynasty { display: grid; grid-template-columns: repeat(4, 1fr); gap: var(--sp-3); }
.dynasty a { position: relative; overflow: hidden; border: 1px solid var(--line); background: var(--paper-2); }
.dynasty img { aspect-ratio: 3 / 4; transition: transform 0.9s cubic-bezier(0.2, 0.6, 0.2, 1); }
.dynasty a:hover img { transform: scale(1.05); }
.dynasty .cap {
  position: absolute; inset: auto 0 0 0; padding: var(--sp-4);
  background: linear-gradient(180deg, rgba(26,26,26,0) 0%, rgba(26,26,26,0.82) 70%);
  color: var(--white);
}
.dynasty .cap b { display: block; font-family: var(--serif); font-size: var(--fs-5); font-weight: 600; letter-spacing: 0.06em; }
.dynasty .cap span { font-size: var(--fs-2); color: #ded5c4; }
```

## CatChip / FormChip (`.cat-chip`, `.fchip`)
`.cat-chip` is a rail of hairline-separated chips (shop-by-form bar). `.fchip` is a filter pill.
```css
.cat-nav { display: flex; gap: 0; padding: var(--sp-3) var(--gutter); border-bottom: 1px solid var(--hair); background: var(--paper); overflow-x: auto; scrollbar-width: none; }
.cat-chip { flex: 0 0 auto; display: inline-flex; align-items: center; gap: 8px; height: 40px; padding: 0 var(--sp-4); border-right: 1px solid var(--hair); font-size: var(--fs-2); letter-spacing: 0.05em; color: var(--ink-2); }
.cat-chip:first-child { padding-left: 0; }
.cat-chip:last-child { border-right: 0; }
.cat-chip:hover { color: var(--cinnabar-d); }
.cat-chip b { color: var(--cinnabar-d); font-weight: 600; font-variant-numeric: tabular-nums; }
.filters { display: flex; gap: var(--sp-2); flex-wrap: wrap; justify-content: flex-end; }
.fchip { height: 36px; padding: 0 var(--sp-4); border: 1px solid var(--line-2); border-radius: var(--r-1); font-size: var(--fs-2); display: inline-flex; align-items: center; }
.fchip.is-on { background: var(--ink); border-color: var(--ink); color: var(--white); }
.fchip:hover { border-color: var(--ink); }
```

## SizePicker (`.sizes` / `.size`)
Sold-out uses strike-through + dashed border (not low-contrast grey).
```html
<div class="sizes">
  <button class="size">S</button>
  <button class="size is-on">M</button>
  <button class="size">L</button>
  <button class="size is-out" disabled>XL</button>
</div>
```
```css
.sizes { display: flex; gap: var(--sp-2); }
.size { min-width: 54px; height: 44px; display: grid; place-items: center; border: 1px solid var(--line-2); border-radius: var(--r-1); font-size: var(--fs-3); }
.size:hover { border-color: var(--ink); }
.size.is-on { border-color: var(--cinnabar-d); color: var(--cinnabar-d); font-weight: 600; box-shadow: inset 0 0 0 1px var(--cinnabar-d); }
.size.is-out { color: var(--ink-3); border-style: dashed; text-decoration: line-through; cursor: not-allowed; }
.size-wide { min-width: 88px; padding: 0 var(--sp-3); }
```

## BuyBoxSlots (`.buybox-slots`)
The PDP buy-area slot stack — availability → delivery → payment → affiliate → share.
This order is a hard pin from SPEC.md and must not be reordered.
```html
<div class="buybox-slots">
  <div class="slot-row"><b>Availability</b><span>In stock · ships in 3–5 working days</span></div>
  <div class="slot-row"><b>Delivery</b><span>DHL Express, free · duties prepaid to US, EU, UK</span></div>
  <div class="slot-row">
    <b>Payment</b>
    <span class="pay-icons"><span>Visa</span><span>Mastercard</span><span>PayPal</span><span>Apple Pay</span></span>
  </div>
</div>
```
```css
.buybox-slots { display: flex; flex-direction: column; gap: var(--sp-2); margin-top: var(--sp-2); padding-top: var(--sp-3); border-top: 1px solid var(--line); font-size: var(--fs-2); color: var(--ink-2); }
.slot-row { display: flex; flex-wrap: wrap; gap: var(--sp-1) var(--sp-3); align-items: baseline; }
.slot-row b { min-width: 92px; font-weight: 600; color: var(--ink); }
.pay-icons { display: inline-flex; gap: var(--sp-2); flex-wrap: wrap; }
.pay-icons span { border: 1px solid var(--line-2); border-radius: var(--r-1); padding: 2px 8px; font-size: var(--fs-1); }
```

## AffiliatePanel (`.affiliate`)
Distribution / affiliate share disclosure — expands in place.
```html
<details class="affiliate">
  <summary><b>Affiliate share</b><span class="hint">Earn commission</span></summary>
  <div class="body">
    Share this piece and earn 8% commission on each order. Members of the affiliate plan get a dedicated promo code,
    a share link per piece and monthly payouts. <a href="#">Join the affiliate plan</a>
  </div>
</details>
```
```css
.affiliate { border: 1px solid var(--line); background: var(--raised); padding: var(--sp-3) var(--sp-4); }
.affiliate summary { display: flex; align-items: center; justify-content: space-between; gap: var(--sp-3); cursor: pointer; list-style: none; font-size: var(--fs-2); }
.affiliate summary b { font-weight: 600; color: var(--ink); }
.affiliate summary .hint { color: var(--ink-3); }
.affiliate .body { margin-top: var(--sp-2); font-size: var(--fs-2); line-height: 1.75; color: var(--ink-2); }
```

## Accordion (`.acc`)
Used for About this item / Technical details / Fit & model / Care / Shipping & exchange.
```html
<div class="acc">
  <div class="acc-item is-open">
    <button class="acc-btn" data-acc-btn aria-expanded="true"><span>About this item</span><span class="sign">+</span></button>
    <div class="acc-body">
      <ul class="include">
        <li><span>1</span> Waist-high ruqun skirt, embroidered panel</li>
        <li><span>2</span> Beizi jacket, half sleeve</li>
        <li><span>3</span> Sash, 220 cm</li>
      </ul>
      <p>Sold as a full set. We do not split the sash from the skirt.</p>
    </div>
  </div>
</div>
```
```css
.acc { border-top: 1px solid var(--line); margin-top: var(--sp-5); }
.acc-item { border-bottom: 1px solid var(--line); }
.acc-btn { width: 100%; display: flex; align-items: center; justify-content: space-between; gap: var(--sp-4); padding: var(--sp-4) 0; text-align: left; font-size: var(--fs-3); }
.acc-btn .sign { color: var(--ink-3); font-size: var(--fs-4); transition: transform 0.16s ease-out; }
.acc-item.is-open .acc-btn .sign { transform: rotate(45deg); }
.acc-body { display: none; padding-bottom: var(--sp-4); font-size: var(--fs-2); line-height: 1.8; color: var(--ink-2); }
.acc-item.is-open .acc-body { display: block; }
.include { list-style: none; margin: 0; padding: 0; font-size: var(--fs-2); color: var(--ink-2); }
.include li { display: flex; gap: var(--sp-2); padding: 3px 0; }
.spec { display: grid; grid-template-columns: auto 1fr; gap: 6px var(--sp-5); margin: var(--sp-2) 0 0; font-size: var(--fs-2); color: var(--ink-2); }
.spec dt { color: var(--ink-3); }
.spec dd { margin: 0; }
```

## StockBar + Urgency (`.stock-bar`, `.urgency`)
```html
<div class="urgency"><span class="dot"></span>Only 3 left in M · 12 people viewing this piece</div>
<div class="stock-bar"><i></i></div>
```
```css
.urgency { display: flex; align-items: center; gap: var(--sp-2); font-size: var(--fs-2); font-weight: 600; color: var(--cinnabar-d); }
.dot { width: 6px; height: 6px; border-radius: 50%; background: var(--cinnabar); }
.stock-bar { height: 6px; background: var(--line); margin: var(--sp-2) 0 var(--sp-1); }
.stock-bar i { display: block; height: 100%; background: var(--sale); }
```

## SizeTable (`.sizetable`)
Authoritative cm table: Size · US · EU · Bust · Waist · Hip · Height · Hem (XS–2XL).
An inch table mirrors it. Centimetres are authoritative; inches are approximations.
```css
.table-wrap { overflow-x: auto; }
.table-wrap .sizetable { min-width: 520px; }
.sizetable { width: 100%; border-collapse: collapse; font-size: var(--fs-3); }
.sizetable th, .sizetable td { text-align: left; padding: 12px var(--sp-3); border-bottom: 1px solid var(--line); }
.sizetable th { font-size: var(--fs-2); color: var(--ink-3); font-weight: 600; }
.sizetable td { font-variant-numeric: tabular-nums; }
```

## EvidenceCard (`.ev`) — dark evidence band
Three-up proof block. Has a light variant `.evidence--light`.
```html
<div class="evidence">
  <div class="ev">
    <div class="k">Fabric 面料</div>
    <div class="v">Weighed, not described</div>
    <p>Every piece lists grams per square metre and fibre content.</p>
  </div>
</div>
```
```css
.darkband { background: var(--mountain); color: #efe8d8; padding: calc(var(--sp-8) + var(--sp-4)) var(--gutter); }
.darkband .h2 { font-size: var(--fs-7); color: #fffcf5; }
.darkband .sec-sub { color: #bdb4a3; }
.evidence { display: grid; grid-template-columns: repeat(3, 1fr); gap: var(--sp-7); margin-top: var(--sp-7); }
.ev { border-left: 1px solid rgba(255, 255, 255, 0.18); padding-left: var(--sp-5); }
.ev .k { font-size: var(--fs-2); color: #c9c0ae; }
.ev .v { font-family: var(--serif); font-size: var(--fs-6); color: #fffcf5; margin: var(--sp-2) 0; }
.ev p { margin: 0; font-size: var(--fs-2); line-height: 1.75; color: #c9c0ae; }
.ev table { width: 100%; border-collapse: collapse; margin-top: var(--sp-2); font-size: var(--fs-2); color: #d9d1c0; }
.ev td, .ev th { text-align: left; padding: 5px 0; border-bottom: 1px solid rgba(255,255,255,0.12); font-weight: 400; }
.ev th { color: var(--mute-on-dark); font-weight: 500; }
.evidence--light .ev { border-left-color: var(--line); }
.evidence--light .ev .k { color: var(--ink-3); }
.evidence--light .ev .v { color: var(--ink); }
.evidence--light .ev p { color: var(--ink-2); }
.evidence--light .ev table { color: var(--ink-2); }
.evidence--light .ev th { color: var(--ink-3); }
.evidence--light .ev td, .evidence--light .ev th { border-bottom-color: var(--line); }
```

## ReviewCard (`.review`)
Cinnabar 「 opening mark, serif quote, attribution line, optional helpful count.
```html
<div class="review">
  <span class="stars">★★★★★</span>
  <q>I am 171 cm and took the L on the size table's advice.</q>
  <div class="who"><b>Mira K.</b> · Berlin · size L · verified</div>
  <button class="helpful" data-helpful>Helpful · <span>24</span></button>
</div>
```
```css
.reviews { display: grid; grid-template-columns: repeat(3, 1fr); gap: var(--sp-7); }
.review { border-top: 1px solid var(--hair-2); padding-top: var(--sp-4); }
.review::before { content: "「"; display: block; font-family: var(--display-cn); font-size: var(--fs-6); line-height: 1; color: var(--cinnabar-d); margin-bottom: var(--sp-2); }
.review q { display: block; font-family: var(--serif); font-size: var(--fs-4); line-height: 1.78; quotes: none; color: var(--ink-2); }
.review .stars { font-size: 11px; letter-spacing: 1.5px; }
.review .who { margin-top: var(--sp-4); font-size: var(--fs-2); color: var(--ink-3); letter-spacing: 0.05em; }
.review .who b { color: var(--ink-2); font-weight: 600; }
.helpful { font-size: var(--fs-2); color: var(--ink-3); border-bottom: 1px solid var(--line-2); }
```

## SectionHeader (`.sec-head`) + FASC volume mark (`.fasc`)
```html
<div class="sec-head">
  <div>
    <h2 class="h2">New this season</h2>
    <p class="sec-sub">Cut in the atelier this month. Prices include the lining; nothing is sold as a half-set.</p>
  </div>
  <a class="link" href="#">See all new</a>
</div>
```
```css
.sec { padding: calc(var(--sp-8) + var(--sp-4)) var(--gutter); }
.sec-2 { background: var(--paper-2); }
.sec-head { display: flex; align-items: flex-end; justify-content: space-between; gap: var(--sp-5); margin-bottom: var(--sp-6); padding-bottom: var(--sp-4); border-bottom: 1px solid var(--hair); }
.sec-sub { margin-top: var(--sp-2); font-size: var(--fs-3); color: var(--ink-3); max-width: 56ch; }
.fasc { display: inline-flex; align-items: baseline; gap: var(--sp-3); font-family: var(--display-cn); font-size: var(--fs-2); letter-spacing: 0.20em; color: var(--cinnabar-d); }
.fasc::after { content: ""; width: 34px; height: 1px; background: var(--hair-2); }
.h2 { font-family: var(--serif); font-size: var(--fs-8); line-height: 1.18; font-weight: 600; letter-spacing: 0.02em; margin: 0; }
.h3 { font-family: var(--serif); font-size: var(--fs-6); line-height: 1.25; font-weight: 600; margin: 0; }
.h1 { font-family: var(--serif); font-size: var(--fs-9); line-height: 1.12; font-weight: 600; letter-spacing: 0.02em; margin: var(--sp-3) 0 0; }
.kicker { font-size: var(--fs-2); color: var(--ink-3); letter-spacing: 0.08em; }
.lede { font-size: var(--fs-4); line-height: 1.7; color: var(--ink-2); }
.meta { font-size: var(--fs-2); color: var(--ink-3); }
.link { border-bottom: 1px solid var(--line-2); padding-bottom: 2px; }
.link:hover { color: var(--cinnabar-d); border-bottom-color: var(--cinnabar-d); }
.chip { display: inline-flex; align-items: center; height: 26px; padding: 0 10px; border: 1px solid var(--line-2); border-radius: var(--r-1); font-size: var(--fs-1); color: var(--ink-2); background: var(--paper); }
.note { font-size: var(--fs-2); color: var(--ink-3); }
```

## SummaryPanel (`.summary`) + SummaryRow (`.srow`)
Sticky order-summary card; only this one sticks, and only in the cart aside.
```html
<div class="summary">
  <h2 class="h3">Order summary</h2>
  <p class="note" data-ship-msg>Free shipping unlocked.</p>
  <div class="ship-bar"><i data-ship-bar></i></div>
  <div class="srow"><span>Subtotal</span><span>$433.59</span></div>
  <div class="srow"><span>You save</span><span class="saving">$5.96</span></div>
  <div class="srow"><span>Shipping</span><span>Free</span></div>
  <div class="srow"><span>Duties &amp; tax</span><span>Included</span></div>
  <div class="srow total"><span>Total</span><b>$433.59</b></div>
  <form class="coupon"><input type="text" placeholder="Promo code" /><button class="btn btn-secondary btn-sm" type="submit">Apply</button></form>
  <a class="btn btn-primary full mt-3" href="checkout.html">Checkout</a>
</div>
```
```css
.summary { border: 1px solid var(--line); background: var(--raised); padding: var(--sp-5); position: sticky; top: 96px; max-height: calc(100vh - 112px); overflow-y: auto; }
.cart-aside > .summary:not(:first-child) { position: static; top: auto; }
.summary .h3 { font-size: var(--fs-5); margin-bottom: var(--sp-3); }
.srow { display: flex; justify-content: space-between; gap: var(--sp-3); padding: 7px 0; font-size: var(--fs-2); color: var(--ink-2); }
.srow.total { border-top: 1px solid var(--line); margin-top: var(--sp-2); padding-top: var(--sp-3); font-size: var(--fs-4); color: var(--ink); }
.srow.total b { font-family: var(--serif); font-size: var(--fs-6); }
.ship-bar { height: 4px; background: var(--line); margin: var(--sp-2) 0; }
.ship-bar i { display: block; height: 100%; width: 0; background: var(--cinnabar); transition: width 0.2s ease-out; }
.coupon { display: flex; gap: var(--sp-2); margin-top: var(--sp-4); }
.coupon input { flex: 1; min-width: 0; height: 40px; border: 1px solid var(--line-2); border-radius: var(--r-1); background: var(--raised); padding: 0 var(--sp-3); font: inherit; color: var(--ink); }
.checkout-trust { display: flex; flex-wrap: wrap; gap: var(--sp-2); margin-top: var(--sp-3); font-size: var(--fs-1); color: var(--ink-3); }
.checkout-trust span { border: 1px solid var(--line); padding: 3px 8px; }
.full { width: 100%; }
```

## CartLine (`.cart-line`) + QtyStepper (`.qty-sm`)
```html
<div class="cart-line" data-line data-price="320.35" data-qty="1">
  <img src="assets/products/jinyu.webp" alt="Jin yu Song-style waist-high ruqun set" width="1200" height="1200" />
  <div>
    <div class="nm"><a href="product.html?p=jinyu">Jin yu, waist-high ruqun</a></div>
    <div class="mt">Song · embroidered silk twill 210 g/m² · Size M</div>
    <div class="qty-sm">
      <button data-line-qty="-1" aria-label="Decrease quantity">−</button>
      <output>1</output>
      <button data-line-qty="1" aria-label="Increase quantity">+</button>
    </div>
    <div class="mt">Ships in 3–5 days · free size swap within 30 days</div>
  </div>
  <div class="rt">
    <div class="lt" data-line-total>$320.35</div>
    <button class="addlink" data-line-remove>Remove</button>
  </div>
</div>
```
```css
.cart-line { display: grid; grid-template-columns: 120px minmax(0, 1fr) auto; gap: var(--sp-4); padding: var(--sp-5) 0; border-bottom: 1px solid var(--line); }
.cart-line img { width: 120px; height: 150px; object-fit: cover; border: 1px solid var(--line); }
.cart-line .nm { font-family: var(--serif); font-size: var(--fs-5); }
.cart-line .mt { font-size: var(--fs-2); color: var(--ink-3); margin-top: 2px; }
.cart-line .rt { text-align: right; display: flex; flex-direction: column; align-items: flex-end; gap: var(--sp-2); }
.cart-line .lt { font-size: var(--fs-5); font-weight: 600; font-family: var(--serif); }
.qty-sm { display: inline-flex; align-items: center; border: 1px solid var(--line-2); border-radius: var(--r-1); margin-top: var(--sp-2); }
.qty-sm button { width: 34px; height: 34px; display: grid; place-items: center; font-size: 13px; }
.qty-sm button:hover { background: var(--paper-2); }
.qty-sm output { min-width: 26px; text-align: center; font-size: var(--fs-2); font-variant-numeric: tabular-nums; }
.addlink { font-size: var(--fs-2); border-bottom: 1px solid var(--line-2); padding-bottom: 2px; white-space: nowrap; display: inline-flex; align-items: center; min-height: 32px; }
.addlink:hover { color: var(--cinnabar-d); border-bottom-color: var(--cinnabar-d); }
```

## Field / FormBlock / Radio (`.field`, `.form-block`, `.radio`)
```css
.field { display: flex; flex-direction: column; gap: var(--sp-1); margin-bottom: var(--sp-4); }
.field label { font-size: var(--fs-2); color: var(--ink-2); font-weight: 600; }
.field input, .field select, .field textarea {
  font: inherit; color: var(--ink); background: var(--raised);
  border: 1px solid var(--line-2); border-radius: var(--r-1);
  height: 46px; padding: 0 var(--sp-3); width: 100%; min-width: 0;
}
.field textarea { height: 88px; padding: var(--sp-2) var(--sp-3); resize: vertical; }
.field input:focus, .field select:focus, .field textarea:focus { outline: 2px solid var(--cinnabar); outline-offset: 1px; }
.field .hint { font-size: var(--fs-1); color: var(--ink-3); }
.field-row { display: grid; grid-template-columns: minmax(0, 1fr) minmax(0, 1fr); gap: var(--sp-3); }
.form-block { border: 1px solid var(--line); background: var(--raised); padding: var(--sp-5); margin-bottom: var(--sp-5); }
.form-block h2 { font-family: var(--serif); font-size: var(--fs-5); margin: 0 0 var(--sp-4); }
.radio { display: flex; gap: var(--sp-3); align-items: flex-start; padding: var(--sp-3); border: 1px solid var(--line); border-radius: var(--r-1); margin-bottom: var(--sp-2); background: var(--paper); }
.radio input { margin-top: 4px; accent-color: var(--cinnabar); }
.radio .t { font-size: var(--fs-3); }
.radio .d { font-size: var(--fs-2); color: var(--ink-3); }
```

## Steps (`.steps`) — checkout progress
```html
<div class="steps">
  <span class="step"><b>1</b> Bag</span>
  <span class="sep"></span>
  <span class="step on"><b>2</b> Delivery</span>
  <span class="sep"></span>
  <span class="step"><b>3</b> Payment</span>
</div>
```
```css
.steps { display: flex; gap: var(--sp-4); align-items: center; padding: var(--sp-3) var(--gutter); border-bottom: 1px solid var(--line); font-size: var(--fs-2); color: var(--ink-3); }
.steps .step { display: flex; align-items: center; gap: var(--sp-2); }
.steps .step b { display: grid; place-items: center; width: 20px; height: 20px; border: 1px solid var(--line-2); border-radius: 50%; font-size: 10px; font-weight: 600; }
.steps .step.on { color: var(--ink); }
.steps .step.on b { border-color: var(--cinnabar-d); color: var(--cinnabar-d); }
.steps .sep { flex: 1; height: 1px; background: var(--line); max-width: 64px; }
```

## Toolbar (`.toolbar`) — PLP filter + sort bar
```html
<div class="toolbar">
  <div class="filters">
    <button class="fchip is-on" data-filter="all">All 8</button>
    <button class="fchip" data-filter="tang">Tang 6</button>
  </div>
  <label class="sortbox">
    Sort
    <select data-sort>
      <option value="default">Newest first</option>
      <option value="price-asc">Price: low to high</option>
      <option value="price-desc">Price: high to low</option>
    </select>
  </label>
</div>
```
```css
.toolbar { display: flex; align-items: center; justify-content: space-between; gap: var(--sp-4); padding: var(--sp-3) var(--gutter); border-bottom: 1px solid var(--line); background: var(--paper-2); }
.toolbar .filters { justify-content: flex-start; }
.sortbox { display: flex; align-items: center; gap: var(--sp-2); font-size: var(--fs-2); color: var(--ink-2); }
.sortbox select { font: inherit; color: var(--ink); background: var(--raised); border: 1px solid var(--line-2); border-radius: var(--r-1); height: 36px; padding: 0 var(--sp-3); }
```

## LedgerRow (`.lrow`) — dense catalogue/table row
7-column grid: thumb · name · meta · price · sizes · action · status.
Used for the B2B catalogue / wholesale price list.
```css
.ledger { padding: 0 var(--gutter); }
.lrow {
  display: grid; grid-template-columns: 88px 1.5fr 0.85fr 0.95fr 92px 124px 72px;
  gap: var(--sp-4); align-items: center;
  padding: var(--sp-5) 0; border-bottom: 1px solid var(--line);
}
.lrow:hover { background: var(--raised); }
.lhead { border-bottom: 1px solid var(--ink); }
.lhead div { font-size: var(--fs-2); font-weight: 600; color: var(--ink-2); }
.thumb { width: 72px; height: 88px; background: var(--paper-2); }
.lname { font-family: var(--serif); font-size: var(--fs-5); line-height: 1.3; }
.lsub { font-size: var(--fs-2); color: var(--ink-3); margin-top: 4px; }
.lprice { font-family: var(--serif); font-size: var(--fs-5); font-weight: 600; }
.lsizes { display: flex; gap: 4px; }
.lsize { width: 32px; height: 32px; display: grid; place-items: center; border: 1px solid var(--line-2); border-radius: var(--r-1); font-size: 11.5px; }
.lsize.off { color: var(--ink-3); border-style: dashed; text-decoration: line-through; }
```

## ChapterCard (`.chapter`) — horizontal scroll narrative
Two-column card: image left, copy right. Chapter number sits as a watermark.
```css
.chapters { padding: calc(var(--sp-8) + var(--sp-4)) 0; border-top: 1px solid var(--line); }
.chapters-track { display: flex; gap: var(--sp-4); overflow-x: auto; scroll-snap-type: x mandatory; padding: 0 var(--gutter); scrollbar-width: none; }
.chapter { flex: 0 0 min(880px, 76vw); scroll-snap-align: start; display: grid; grid-template-columns: 1.08fr 1fr; border: 1px solid var(--hair); background: var(--raised); }
.chapter .ph { overflow: hidden; border-right: 1px solid var(--hair); }
.chapter .ph img { width: 100%; height: 100%; min-height: 420px; object-fit: cover; }
.chapter-copy { position: relative; padding: var(--sp-7); display: flex; flex-direction: column; justify-content: center; gap: var(--sp-3); }
.chapter-copy::before { content: attr(data-num); position: absolute; right: var(--sp-5); top: var(--sp-4); font-family: var(--display-cn); font-size: var(--fs-9); line-height: 1; color: rgba(30, 39, 37, 0.10); }
.chapter-copy .cn { font-size: var(--fs-2); letter-spacing: 0.22em; color: var(--cinnabar-d); }
.chapter-copy h3 { margin: 0; font-family: var(--serif); font-size: var(--fs-7); font-weight: 600; letter-spacing: 0.06em; }
.chapter-copy p { margin: 0; font-size: var(--fs-3); line-height: 1.95; color: var(--ink-2); }
```

## AtelierSection (`.atelier`) — dark provenance split
Image left, copy right on ink background, with a 3-stat definition list.
```css
.atelier { display: grid; grid-template-columns: 1.06fr 1fr; background: var(--ink); color: #efe8d8; }
.atelier-media { position: relative; min-height: 520px; overflow: hidden; }
.atelier-media img { width: 100%; height: 100%; object-fit: cover; }
.atelier-copy { display: flex; flex-direction: column; justify-content: center; gap: var(--sp-4); padding: calc(var(--sp-8) + var(--sp-4)) var(--gutter) calc(var(--sp-8) + var(--sp-4)) var(--sp-7); }
.atelier-copy .cn { font-size: var(--fs-2); letter-spacing: var(--track-cn); color: #c9c0ad; }
.atelier-copy h2 { color: #fffcf5; font-size: var(--fs-7); }
.atelier-copy p { margin: 0; max-width: 52ch; color: #cfc6b5; line-height: 1.95; }
.atelier-stats { display: flex; gap: var(--sp-6); margin: var(--sp-2) 0; }
.atelier-stats dt { font-family: var(--serif); font-size: var(--fs-7); color: var(--gold); line-height: 1; }
.atelier-stats dd { margin: var(--sp-1) 0 0; font-size: var(--fs-2); color: #c9c0ad; }
```

## Banner (`.banner`) — full-bleed hero with vertical title
Vertical-rl title spans on the right, body copy on the left, cinnabar seal at the title's foot.
```css
.banner { position: relative; overflow: hidden; background: var(--ink); height: min(88vh, 820px); min-height: 560px; }
.banner-bg { position: absolute; inset: -3% 0; }
.banner-bg img { width: 100%; height: 100%; object-fit: cover; }
.banner::after {
  content: ""; position: absolute; inset: 0; pointer-events: none; z-index: 1;
  background:
    radial-gradient(92% 74% at 14% 90%, rgba(17,19,18,0.62) 0%, rgba(17,19,18,0.26) 42%, rgba(17,19,18,0) 72%),
    linear-gradient(180deg, rgba(17,19,18,0.14) 0%, rgba(17,19,18,0.16) 44%, rgba(17,19,18,0.52) 100%);
}
.banner-frame { position: absolute; inset: var(--sp-5); z-index: 2; pointer-events: none; border: 1px solid var(--ivory-hair); }
.banner-frame::before, .banner-frame::after { content: ""; position: absolute; width: 9px; height: 9px; background: var(--gold); }
.banner-inner { position: relative; z-index: 3; height: 100%; display: flex; flex-direction: column; justify-content: flex-end; gap: var(--sp-4); padding: 0 var(--gutter) var(--sp-8); }
.banner-copy { display: flex; align-items: flex-end; gap: var(--sp-6); max-width: 900px; }
.banner-title { display: flex; flex-direction: row-reverse; gap: var(--sp-3); margin: 0; order: 2; }
.banner-title span { writing-mode: vertical-rl; font-family: var(--display-cn); font-size: clamp(42px, 5.2vw, 68px); line-height: 1.16; font-weight: 600; letter-spacing: 0.14em; color: #fdf9ef; }
.banner-body { display: flex; flex-direction: column; gap: var(--sp-3); max-width: 470px; order: 1; }
.banner-seal { order: 3; flex: 0 0 auto; width: 46px; height: 46px; display: grid; place-items: center; border: 1px solid rgba(158,42,43,0.72); background: rgba(158,42,43,0.88); color: #fdf9ef; font-family: var(--display-cn); font-size: 13px; font-weight: 600; border-radius: 2px; transform: rotate(-4deg); }
.banner-lede { margin: 0; font-size: var(--fs-4); line-height: 1.78; color: #f2e9dc; max-width: 42ch; }
.banner-cta { display: flex; gap: var(--sp-3); margin-top: var(--sp-3); flex-wrap: wrap; }
.banner-meta { display: flex; align-items: center; gap: var(--sp-3); font-size: var(--fs-1); letter-spacing: 0.10em; color: #efe6d7; border-top: 1px solid var(--ivory-hair); padding-top: var(--sp-3); }
.banner-meta::before { content: ""; width: 22px; height: 1px; background: var(--gold); flex: 0 0 auto; }
```

## Statement (`.statement`) — oversized watermark character
A huge 漢 watermark sits behind a left-aligned serif statement line.
```css
.statement { position: relative; padding: calc(var(--sp-9) + var(--sp-4)) var(--gutter); border-bottom: 1px solid var(--hair); overflow: hidden; }
.statement::before {
  content: "漢"; position: absolute; right: var(--gutter); top: 50%; transform: translateY(-52%);
  font-family: var(--display-cn); font-size: clamp(200px, 26vw, 380px); line-height: 1;
  color: rgba(30, 39, 37, 0.075); pointer-events: none; user-select: none;
}
.statement .line { position: relative; margin: 0; max-width: 30ch; font-family: var(--serif); font-size: var(--fs-8); line-height: 1.3; color: var(--ink); }
```

## SaleBand (`.sale-band`)
Dark full-width promo band with a gold countdown.
```css
.sale-band { display: flex; align-items: center; justify-content: space-between; gap: var(--sp-6); background: var(--ink); color: #f5efe2; padding: var(--sp-6) var(--gutter); }
.sale-band .h2 { color: #fffcf5; font-size: var(--fs-7); }
.sale-band p { margin: var(--sp-1) 0 0; color: #cfc6b5; font-size: var(--fs-3); }
.sale-band .timer { color: var(--gold); font-weight: 700; }
```

## PdpStickyBar (`.pdp-sticky`)
Mobile-only sticky buy bar (hidden on desktop).
```css
.pdp-sticky { display: none; }
@media (max-width: 960px) {
  .pdp-sticky {
    display: flex; align-items: center; gap: var(--sp-3);
    position: fixed; left: 0; right: 0; bottom: 0; z-index: 40;
    background: var(--raised); border-top: 1px solid var(--line);
    padding: var(--sp-3) var(--gutter);
  }
  .pdp-sticky .price { font-size: var(--fs-5); }
  .pdp-sticky .btn { flex: 1; }
}
```

## Drawer / Scrim / Toast / Modal (interaction layer)
```css
.scrim { position: fixed; inset: 0; z-index: 60; background: rgba(22,20,15,0.55); opacity: 0; pointer-events: none; transition: opacity 0.18s ease-out; }
.scrim.is-on { opacity: 1; pointer-events: auto; }
.drawer { position: fixed; top: 0; right: 0; z-index: 61; display: flex; flex-direction: column; width: 440px; max-width: 94vw; height: 100%; background: var(--raised); border-left: 1px solid var(--line); transform: translateX(100%); transition: transform 0.22s ease-out; }
.drawer-left { left: 0; right: auto; border-left: 0; border-right: 1px solid var(--line); transform: translateX(-100%); }
.drawer.is-on { transform: none; }
.drawer-head { display: flex; align-items: center; justify-content: space-between; gap: var(--sp-4); padding: var(--sp-5); border-bottom: 1px solid var(--line); }
.drawer-body { flex: 1; overflow: auto; padding: var(--sp-5); }
.drawer-foot { border-top: 1px solid var(--line); padding: var(--sp-5); background: var(--paper); }
.close-btn { width: 36px; height: 36px; display: grid; place-items: center; border: 1px solid var(--line-2); border-radius: var(--r-1); }
.toast { position: fixed; left: 50%; bottom: var(--sp-6); z-index: 70; transform: translate(-50%, 16px); opacity: 0; pointer-events: none; display: flex; align-items: center; gap: var(--sp-3); background: var(--ink); color: #f2ecdf; padding: 12px var(--sp-4); font-size: var(--fs-2); transition: opacity 0.16s ease-out, transform 0.16s ease-out; }
.toast.is-on { opacity: 1; transform: translate(-50%, 0); }
.modal { position: fixed; inset: 0; z-index: 72; display: none; place-items: center; padding: var(--sp-4); }
.modal.is-on { display: grid; }
.modal-card { width: 760px; max-width: 100%; max-height: 88vh; overflow: auto; background: var(--raised); border: 1px solid var(--line); padding: var(--sp-6); }
.modal-head { display: flex; align-items: flex-start; justify-content: space-between; gap: var(--sp-4); margin-bottom: var(--sp-4); }
.search-panel { position: fixed; top: 0; left: 0; right: 0; z-index: 65; background: var(--raised); border-bottom: 1px solid var(--line); transform: translateY(-100%); transition: transform 0.22s ease-out; padding: var(--sp-6) var(--gutter); }
.search-panel.is-on { transform: none; }
.search-row { display: flex; align-items: center; gap: var(--sp-3); border-bottom: 1px solid var(--ink); padding-bottom: var(--sp-2); }
.search-row input { flex: 1; border: 0; background: none; font-size: var(--fs-5); font-family: var(--serif); padding: var(--sp-2) 0; }
```
