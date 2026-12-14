# Extractable components — 长安汉服 / Chang'an Hanfu

Menu of reusable `DraftComponent` entities for Superdesign. Layout components first — they appear
on every page and benefit most from extraction.

## Layout Components

### SiteHeader
- Source: `websites/changanhanfu.com/ui/design/home.html` (+`category/product/cart/checkout`)
- Category: layout
- Description: Sticky 3-column header — cinnabar seal logo + wordmark, thin bilingual nav, tool cluster (menu, search, account, bag with count badge)
- Extractable props: `activeItem` (string, default "none"), `cartCount` (number, default 0), `variant` (string: "solid" | "on-light" | "on-dark", default "solid"), `navItems` (array), `localeLabel` (string, default "USD · EN")
- Hardcoded: seal-mark "長安" glyph, wordmark 長安漢服 / CHANG'AN HANFU, nav labels with CJK sub-labels (Hanfu 漢服 / Mamian 馬面裙 / Fabric 面料 / Size guide 尺碼 / Journal 手記), icon glyphs, all CSS

### TopInfoBar
- Source: `websites/changanhanfu.com/ui/design/home.html`
- Category: layout
- Description: 40px dark strip above the header — left promise line, right track/help/locale cluster
- Extractable props: `promiseText` (string), `showLocale` (boolean, default true)
- Hardcoded: "Free shipping over US$300 · 30-day size exchange", "Track order", "Size help", all CSS

### SiteFooter
- Source: `websites/changanhanfu.com/ui/design/home.html`
- Category: layout
- Description: Dark 4-column footer — brand + statement, Shop / Help / Studio lists, base row with copyright + payment marks
- Extractable props: `columns` (array of {title, links}), `tagline` (string), `copyright` (string)
- Hardcoded: logo wordmark, default link lists, payment marks, all CSS

### Breadcrumbs
- Source: `websites/changanhanfu.com/ui/design/product.html`
- Category: layout
- Description: Horizontal hairline breadcrumb with slash separators
- Extractable props: `items` (array of {label, href?})
- Hardcoded: all CSS

### TrustStrip
- Source: `websites/changanhanfu.com/ui/design/home.html`
- Category: layout
- Description: 4-up hairline promise band (free shipping / duties prepaid / one free size swap / secure checkout), each with a gold tick rule
- Extractable props: `items` (array of {title, text})
- Hardcoded: gold 18px rule pseudo-element, all CSS

### PdpStickyBar
- Source: `websites/changanhanfu.com/ui/design/product.html`
- Category: layout
- Description: Mobile-only fixed bottom buy bar — price + size/stock note + Add-to-bag
- Extractable props: `price` (string), `note` (string), `buttonLabel` (string, default "Add to bag")
- Hardcoded: all CSS

### CheckoutSteps
- Source: `websites/changanhanfu.com/ui/design/checkout.html`
- Category: layout
- Description: 3-step progress rail — Bag → Delivery → Payment with numbered circles
- Extractable props: `steps` (array of {label}), `currentStep` (number, default 1)
- Hardcoded: all CSS

## Basic Components

### ProductCard
- Source: `websites/changanhanfu.com/ui/design/category.html`
- Category: basic
- Description: 4:5 portrait product card — image with hover detail, sale/best-seller tag, dynasty seal, serif name, meta, stars + count, price with strikethrough, Add to bag
- Extractable props: `name` (string), `meta` (string), `price` (string), `wasPrice` (string, default ""), `rating` (number), `reviewCount` (number), `tag` (string, default ""), `sealText` (string, default ""), `sealVariant` (string: "cinnabar" | "moon" | "jade" | "agar" | "gold", default "cinnabar"), `imageUrl` (string)
- Hardcoded: all CSS, the "刺繡細節" hover caption, aspect ratios

### DynastyTile
- Source: `websites/changanhanfu.com/ui/design/category.html`
- Category: basic
- Description: 3:4 dynasty portrait tile with gradient caption overlay (唐 · Tang / 宋 · Song / 明 · Ming / 全部)
- Extractable props: `title` (string), `subtitle` (string), `imageUrl` (string)
- Hardcoded: all CSS

### FormTile
- Source: `websites/changanhanfu.com/ui/design/home.html`
- Category: basic
- Description: Short landscape form tile with caption strip (name + count)
- Extractable props: `label` (string), `count` (string), `imageUrl` (string)
- Hardcoded: all CSS

### SizePicker
- Source: `websites/changanhanfu.com/ui/design/product.html`
- Category: basic
- Description: Row of size buttons; sold-out uses dashed border + strike-through
- Extractable props: `sizes` (array of {label, soldOut?}), `selected` (string)
- Hardcoded: all CSS

### PriceBlock
- Source: `websites/changanhanfu.com/ui/design/product.html`
- Category: basic
- Description: Price + was-price + saving note + free-shipping chip
- Extractable props: `price` (string), `wasPrice` (string, default ""), `saving` (string, default ""), `chipText` (string, default "")
- Hardcoded: all CSS

### BuyBoxSlots
- Source: `websites/changanhanfu.com/ui/design/product.html`
- Category: basic
- Description: Buy-area slot stack — Availability → Delivery → Payment (order is a hard pin)
- Extractable props: `availability` (string), `delivery` (string), `paymentMethods` (array of string)
- Hardcoded: the three slot labels and their order, all CSS

### AffiliatePanel
- Source: `websites/changanhanfu.com/ui/design/product.html`
- Category: basic
- Description: Expandable affiliate/distribution share disclosure with commission rate
- Extractable props: `commissionRate` (string), `bodyText` (string), `linkLabel` (string)
- Hardcoded: "Affiliate share" label, "Earn commission" hint, all CSS

### SummaryPanel
- Source: `websites/changanhanfu.com/ui/design/cart.html`
- Category: basic
- Description: Sticky order-summary card — shipping message + progress bar, subtotal / savings / shipping / duties / size-swap / total rows, promo code form, primary CTA
- Extractable props: `title` (string), `rows` (array of {label, value, kind?}), `shippingMessage` (string), `ctaLabel` (string), `showCoupon` (boolean, default true), `total` (string)
- Hardcoded: "Order summary", all CSS

### CartLine
- Source: `websites/changanhanfu.com/ui/design/cart.html`
- Category: basic
- Description: Bag line — 120×150 image, name, fabric + size, colour, quantity stepper, shipping note, line total, Remove link
- Extractable props: `name` (string), `meta` (string), `variant` (string), `note` (string), `price` (string), `quantity` (number), `imageUrl` (string)
- Hardcoded: all CSS

### AccordionItem
- Source: `websites/changanhanfu.com/ui/design/product.html`
- Category: basic
- Description: Plus-sign accordion row with body; the + rotates 45° when open
- Extractable props: `title` (string), `open` (boolean, default false)
- Hardcoded: all CSS

### EvidenceCard
- Source: `websites/changanhanfu.com/ui/design/home.html`
- Category: basic
- Description: Left-hairline proof block with a kicker key, serif value, body copy and an optional mini table; light and dark variants
- Extractable props: `key` (string), `value` (string), `body` (string), `variant` (string: "dark" | "light", default "dark"), `table` (array of {head, rows})
- Hardcoded: all CSS

### ReviewCard
- Source: `websites/changanhanfu.com/ui/design/home.html`
- Category: basic
- Description: Cinnabar 「-marked serif quote with stars, attribution and optional helpful count
- Extractable props: `quote` (string), `author` (string), `location` (string), `product` (string), `rating` (number), `helpfulCount` (number, default 0)
- Hardcoded: the 「 pseudo-element, all CSS

### ChapterCard
- Source: `websites/changanhanfu.com/ui/design/home.html`
- Category: basic
- Description: Horizontal-scroll narrative card — image left, chapter copy right, number watermark
- Extractable props: `chapterNo` (string), `cnLabel` (string), `title` (string), `body` (string), `linkLabel` (string), `imageUrl` (string)
- Hardcoded: all CSS

### SectionHeader
- Source: `websites/changanhanfu.com/ui/design/home.html`
- Category: basic
- Description: Section title block with optional CJK volume mark, subtitle and a right-aligned link, over a hairline rule
- Extractable props: `title` (string), `subtitle` (string), `linkLabel` (string), `linkHref` (string), `fasc` (string, default "")
- Hardcoded: all CSS

### Field / RadioCard
- Source: `websites/changanhanfu.com/ui/design/checkout.html`
- Category: basic
- Description: Labelled input with hint text, plus a bordered radio option card with title + description
- Extractable props: `label` (string), `hint` (string), `type` (string), `checked` (boolean, default false)
- Hardcoded: all CSS

### VipTierCard
- Source: live `/faq/b2b-wholesale` (no design master yet — NEW for the B2B build)
- Category: basic
- Description: Wholesale tier card — tier code, sort order, "System VIP" label, description, spend threshold (USD) and qualified discount amount (USD), plus the current-tier marker
- Extractable props: `tierCode` (string, e.g. "vip3"), `tierName` (string, e.g. "VIP Level 3"), `sortOrder` (number), `description` (string), `spendThreshold` (string, e.g. "USD 35000.00"), `qualifiedDiscount` (string, e.g. "USD 5000.00"), `isCurrent` (boolean, default false)
- Hardcoded: "System VIP" badge label, the two metric labels "Spend threshold" / "Qualified discount amount", all CSS

### DepositSplitCard
- Source: live `/faq/b2b-wholesale` (NEW for the B2B build)
- Category: basic
- Description: Explains the wholesale deposit/balance split — 30% deposit on tax-included subtotal, ~70% balance + shipping after merchant approval, min-cash ratio 20%
- Extractable props: `depositPercent` (number, default 30), `minCashPercent` (number, default 20), `subtotal` (string), `depositAmount` (string), "balanceAmount" (string), `creditApplied` (string, default "")
- Hardcoded: "This period's deposit = tax-included product subtotal × 30%", all CSS
