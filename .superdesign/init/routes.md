# Routes — 长安汉服 / Chang'an Hanfu

Two layers exist: the **live Weline storefront** (PHP module routes) and the **UI v2 design masters**
(static HTML in `websites/changanhanfu.com/ui/design/`). The design masters are the current
source of truth for visuals (SPEC.md: "当前唯一在用的设计稿 = design/*.html 12 页").

## A. Live storefront routes (verified on www.changanhanfu.com)
| URL | Page | Notes |
|---|---|---|
| `/` | Home | Hero + factory trust + dynasty tiles + new season + curated picks |
| `/products` | PLP / Shop All | 333 products, filters: Department / Price / Dynasty; sort + Load more |
| `/products?dynasty=Tang` | Dynasty-filtered PLP | `af_hanfu_chao_dai` facet |
| `/products?category=Skirts` | Category PLP | |
| `/shop` | Curated collection | "THE CHANG'AN COLLECTION" |
| `/categories` | Form (形制) discovery | |
| `/products/{slug}` | PDP | Gallery, size, buybox slots, reviews, sticky bar |
| `/cart` | Bag | Line totals, savings, duties, size-swap credit |
| `/checkout` | Checkout | 3 steps: Bag → Delivery → Payment |
| `/customer/account` | Account | |
| `/search` | Search | |
| `/size-guide` → `/guide` | Size Guide | cm + inch tables, fit-by-form matrix |
| `/about` | About | Source factories, 4-step process, partner factory cards, FAQ |
| `/blog` | Journal index | 50 items, category tree, RSS |
| `/blog/{slug}` | Journal article | |
| `/faq` | Help center | Topic landing |
| `/faq/b2b-wholesale` | **B2B wholesale identity & credit guide** | 13 VIP tiers, deposit/credit rules |
| `/policy/shipping`, `/policy/refund`, `/policy/term-condition` | Policies | |
| `/guide/shipping`, `/guide/returns` | Guides | |
| `/inquiry/suppliers` | Supplier inquiry | |
| `/currency` | Currency page | |
| `/sitemap.xml` | Sitemap | 70 sub-sitemaps, 10 languages |

## B. UI v2 design masters (`ui/design/`) — the visual source of truth
| File | Page |
|---|---|
| `home.html` | Home (hero banner + statement + form tiles + new season + chapters + sale band + atelier + evidence band + editorial + reviews) |
| `category.html` | PLP (toolbar + filter chips + 8 product cards + dynasty strip + size evidence band) |
| `product.html` | PDP (gallery + buybox slots + affiliate + accordion + narrative + related + reviews + sticky bar) |
| `cart.html` | Bag (lines + summary + complete-the-look) |
| `checkout.html` | Checkout (steps + contact/address/shipping/payment + summary) |
| `login.html` | Login (split visual/panel) |
| `register.html` | Register |
| `search.html` | Search results |
| `size-guide.html` | Size guide (cm/inch tables + fit-by-form + fit philosophy) |
| `journal.html` | Journal list |
| `journal-article.html` | Article (3-column layout: left rail / body / right rail) |
| `404.html` | Not found |

## C. Static demo storefront (`changan-hanfu-store/`)
`index.html`, `shop.html`, `forms.html`, `dynasties.html`, `product.html`, `size-guide.html`,
`journal.html`, `article.html`, `about.html`, `contact.html`, `account.html`, `cart.html`,
`checkout.html`, `search.html`, `faq.html`, `shipping.html`, `returns.html`.
Assets: `assets/css/styles.css`, `assets/js/products.js`, `assets/js/store.js`, `assets/images/`, `assets/icons/`.

## D. Data layer (for B2B logic)
- 333 published hanfu products · 4,576 EAV SKUs · 7,030 media assets
- 16 scanned 1688 source suppliers (6 with qualifying hanfu) + 2 unverifiable external
- Dynasty facet values: 唐制 106 / 明制 104 / 晋制 50 / 宋制 7 / 汉朝 6 / 魏晋 1
- Brand master data: 64 active records (known duplicates: 醉欢楼 ×2, 花朝记/华朝记 alias)
