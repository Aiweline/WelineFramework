# Pages — component dependency trees

This project is **static HTML design masters + a live Weline PHP storefront**, not a React/Vue app.
The "dependency tree" below is therefore the **layout + component composition** of each page —
the set of blocks that must be rendered for the page to be faithful.

Shared chrome on every page (verbatim): `.bar` → `.hd` → [page body] → `.trust-strip` → `.foot`

## / (Home) — `design/home.html`
Entry: `websites/changanhanfu.com/ui/design/home.html`
- Shared chrome
  - `.bar` (top info strip, dark)
  - `.hd` (sticky header: logo / nav / tools)
  - `.trust-strip` (4-up promise band)
  - `.foot` (4-column dark footer)
- `.promo-bar` (sale strip, ink)
- `.banner` — hero: background photo + `.mist` + `.banner-frame` (gold corner ticks) + `.banner-copy` (`.banner-title` vertical-rl spans, `.banner-body` kicker/lede/CTA, `.banner-seal`) + `.banner-meta`
- `.statement` — oversized 漢 watermark + serif statement line
- `.cat-nav` — form chips rail (Ruqun 3 / Panelled skirt 2 / Wide-sleeve 2 / Mamian 1 / Under $150 2 / New in 1)
- `.sec` "Shop by form" → `.forms` grid of 4 × `.form-tile`
- `.sec sec-2` "New this season" → `.products` grid of 4 × `.card`
- `.chapters` — horizontal scroll, 3 × `.chapter` (Tang / Song / Ming narrative)
- `.sale-band` — dark promo band + gold timer
- `.atelier` — dark split: image + copy + `.atelier-stats` (42 褶 / 3 日压烫 / 8 套)
- `.darkband` "What you get before you pay" → `.evidence` 3 × `.ev` (Fabric / Fit / Exchange) — Fit card holds a mini size table
- `.editorial` — full-bleed image with `.overlay` panel
- `.sec` "Worn, then reviewed" → `.reviews` 3 × `.review`

## /products (PLP) — `design/category.html`
- `.crumbs` (Home / Hanfu)
- `.page-head page-head--tight` — kicker + `h1` + "Size guide" link
- `.toolbar` — `.filters` (`.fchip` × 4: All 8 / Tang 6 / Song 1 / Ming 1) + `.sortbox` (select)
- `.sec sec--lead` → `.products` 8 × `.card` (image + tag + name + meta + rating + price + add)
- `.sec sec--lead` "四時形制 · by dynasty" → `.dynasty` 4-up
- `.darkband` "Not sure of the size?" → `.evidence` 3 × `.ev` (height→size)

## /products/{slug} (PDP) — `design/product.html`
- `.crumbs` (Home / Hanfu / Song / product)
- `.pdp` two-column:
  - `.pdp-gallery` → `.gallery-main` (1:1 image + tag) + `.thumbs` (4 × `.thumb-btn`)
  - `.pdp-info`:
    - `.kicker` (dynasty · form) + `.h1` + `.rating`
    - `.price-block` (price-now / price-was / deal / chip)
    - `.lede` (construction note)
    - `.opt-row` Edition + `.opt-row` Size (opens size-table modal)
    - `.sizes` (4 × `.size`, one `.is-out`) + `.note` + `.urgency` + `.stock-bar`
    - `.pdp-actions` (Add to bag / Buy now / wish)
    - `.buybox-slots` — **order is pinned**: Availability → Delivery → Payment
    - `.affiliate` (Affiliate share, 8% commission, promo code, monthly payouts)
    - `.share-row` + `.trustline`
    - `.acc` — About this item / Technical details / Fit & model / Care / Shipping & exchange
- `.narrative` "服飾札記 · the making" → `.narrative-grid` 3 × `.narr` + `.detail-strip` 3 figures
- `.sec sec-2` "Worn with" → `.products` 3 × `.card`
- `.sec` reviews → `.reviews` 3 × `.review` (with `.helpful`)
- `.pdp-sticky` — mobile only

## /cart (Bag) — `design/cart.html`
- `.crumbs` (Home / Bag)
- `.cart-wrap` two-column (1fr + 380px):
  - left: `.sec-head sec-head-tight` + `.cart-lines` (2 × `.cart-line` with `.qty-sm`) + `.cart-empty` + `.summary cart-help`
  - right: `.cart-aside` → `.summary` (ship msg + `.ship-bar` + 5 × `.srow` + coupon form + Checkout CTA)
- `.sec sec-2` "Complete the look" → `.products products--3` 3 × `.card`

## /checkout — `design/checkout.html`
- `.steps` (1 Bag — 2 Delivery — 3 Payment)
- `.cart-wrap`:
  - left: 4 × `.form-block` — Contact / Delivery address / Shipping method / Payment, each with `.field` rows and `.radio` options; plus `.summary cart-help`
  - right: `.cart-aside` → `.summary` (2 × `.mini-line` + `.srow` totals + coupon + Place order + `.checkout-trust`)

## /size-guide — `design/size-guide.html`
- `.crumbs`
- `.page-head` — kicker + `h1` "Measure · Silhouette · Ease into the sleeve"
- `.sizebox` two-column:
  - left: how-to-measure 4 steps (Bust / Waist / Hip / Height)
  - right: `.table-wrap` → `.sizetable` cm (XS–2XL: US, EU, Bust, Waist, Hip, Height, Hem) + inch table + tip
- fit-by-form matrix table (Ruqun / Wei Jin / Tang / Ming / Mamian / Plus — size-by + between-sizes rule)
- fit philosophy 3-up: Close / Relaxed / Inclusive
- "Still unsure?" → Ask Fit Advice

## /blog (Journal) — `design/journal.html`
- `.crumbs` (Home / Blog)
- `.page-head` + category rail (News Center / Hanfu Guide / Styles & Silhouettes / Hanfu Menswear / Dynasties / Fabrics & Craft / Occasions & Etiquette / Styling / Daily & Commute / Wedding & Festival / Beauty & Accessories / Size & Care / Buying Guides …)
- article list → `.post` × N (`.ph` image, `.n` title, `.meta` author · category · date, excerpt)

## /blog/{slug} (Article) — `design/journal-article.html`
- `.article-hero` full-bleed image
- `.article-layout` 3-column (180px left rail / 720px body / 260px right rail)
  - left rail: category nav + `.mini` product cards (thumb + name + cinnabar price)
  - body: `.article` → h1, `.byline`, paragraphs, h2 sections, figures, blockquote, ordered list
  - right rail: newsletter `.news` + related links

## /login, /register — `design/login.html`, `design/register.html`
- `.auth` 2-column split: `.visual` (image + `.cap` overlay) + `.panel` (`h1` + form + `.alt`)

## /404 — `design/404.html`
- `.notfound` centered: 404 code + `.h3` + copy + `.row` of links

## /faq/b2b-wholesale (B2B guide) — live only, no design master yet
- `.crumbs` (Home / FAQ)
- FAQ landing shell: search-by-keyword + topic jump list (Shipping guide / Returns policy / Privacy Policy / Terms of Service / Search)
- **Wholesale identity & VIP tier**: 13 tier cards, each with tier code (vip0–vip12), sort order, "System VIP" label, description, **Spend threshold** (USD) and **Qualified discount amount** (USD)
- **Wholesale returns**: quality/carrier-responsibility rules; transit wrinkles, minor threads, batch colour variance within agreed tolerance are not return reasons; confirmed issues need per-piece/batch evidence
- **Wholesale credit limit**: B2B-only; offsets *this period's deposit* only — not balance, shipping, or full subtotal; wallet debited after use; exhausted → upgrade or ops credit
- **Deposit, balance & credit deduction**: deposit = tax-included subtotal × 30%; balance ≈ 70% + shipping after merchant approval; coupons/full reductions unavailable; shipping to balance; min cash ratio 20% (credit ≤ 80%)
- **Credit deduction & FX conversion**: wallet in base currency; cap = min(available credit in checkout currency, this period's deposit, deposit − min-cash portion); round-trip rounding clamped to wallet base currency; submit freezes the FX snapshot, no reprice
