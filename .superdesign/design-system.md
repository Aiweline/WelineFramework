# Design System — 长安汉服 / Chang'an Hanfu (cross-border B2B/B2C)

Derived from `websites/changanhanfu.com/ui/design/_design-v2.css` + `websites/changanhanfu.com/ui/SPEC.md`.
Status: **created-from** the existing site. The visual language is inherited, not invented.

## Brand
- Wordmark: 長安漢服 / CHANG'AN HANFU. Cinnabar seal mark 「長安」 sits left of the wordmark, rotated −3°, straightens on hover.
- Tagline: ORDER IN DRESS · GRACE IN CHANG'AN
- Voice: plain, factual, quantified. Numbers over adjectives — grams/m², cm, days, tier thresholds.

## Palette
| Token | Value | Use |
|---|---|---|
| paper | `#f6f2eb` | page canvas (silk-paper base) |
| paper-2 | `#f3f5f4` | alternating band |
| raised | `#fbf8f2` | card / panel |
| mountain | `#1e2725` | dark band |
| ink | `#111312` | text |
| ink-2 | `#3a3833` | secondary |
| ink-3 | `#514c45` | muted |
| line | `#d8d2c6` | rules |
| line-2 | `#bcb4a4` | input strokes |
| cinnabar | `#9e2a2b` | primary CTA |
| cinnabar-d | `#7d1f20` | hover / links / stars |
| cinnabar-l | `#e8a29c` | light cinnabar, dark surfaces only |
| gold | `#c5a880` | accent rule on dark, countdown |
| gold-d | `#5f4521` | gold with white text |
| lake-d | `#3a534c` | deep celadon with white text |
| hair | `rgba(17,19,18,.13)` | hairline |

## Type
- Display/serif: Didot, Baskerville, Iowan Old Style, Songti SC, Source Han Serif SC, Noto Serif SC, Georgia
- Chinese display: Songti SC, STSong, Source Han Serif SC, Noto Serif SC
- Sans: Avenir Next, PingFang SC, Hiragino Sans GB, Noto Sans SC
- Scale: 11 · 12.5 · 14 · 16 · 19 · 24 · 32 · 40 · 52 · 64
- Headings serif; body 14/1.6 sans; `font-feature-settings:"tnum" 1` for tabular numbers; CJK tracking `0.18em`

## Space & shape
- Spacing 4 · 8 · 12 · 16 · 24 · 32 · 48 · 64 · 96; radius 2px everywhere (near-square, print-like)
- Single gutter rail: `--gutter` = `max(0px,(100vw−1280px)/2) + clamp(1rem,.9rem+1.5vw,2.5rem)`. Header, body, footer, breadcrumb and bottom-slot all use it.
- Breakpoints 1180 / 960 / 560

## Components
Buttons (`.btn` 52px; primary cinnabar, secondary outlined, ghost underline, dark ink, on-dark outline) ·
Product card (4:5 portrait, dynasty seal, serif name, tabular price, add-to-bag) ·
Form tile / dynasty tile (image + caption strip; 3:4 portrait with gradient overlay for dynasty) ·
Size picker (sold-out = dashed + strike-through, never grey-only) ·
Buy-box slot stack (Availability → Delivery → Payment — order is pinned) ·
Affiliate panel (8% commission disclosure) ·
Accordion (About this item / Technical details / Fit & model / Care / Shipping) ·
Size table (cm authoritative; inch mirror) ·
Evidence card (light + dark variants) ·
Review card (cinnabar 「 mark, serif quote) ·
Summary panel (sticky, order-summary only) ·
Cart line + qty stepper · Form field + radio card · Steps rail · Ledger row · Chapter card ·
Atelier split · Full-bleed banner with vertical-rl title · Statement with 漢 watermark · Trust strip (4-up) · Footer (4-col dark)

## B2B layer (new for the wholesale build)
Visual language is inherited; information density is increased, not restyled.
- **VIP tier card** — tier code, sort order, "System VIP" badge, spend threshold (USD), qualified discount amount (USD). 13 tiers, VIP0–VIP12.
- **Retail / wholesale mode switch** — a segmented control in the PDP buy area, not a separate site.
- **Deposit split panel** — deposit = tax-included subtotal × 30%; balance ≈ 70% + shipping after merchant approval; min cash ratio 20% (credit ≤ 80%); shipping charged to balance; coupons unavailable in wholesale.
- **Credit wallet strip** — B2B only; offsets *this period's deposit* only, never balance/shipping/subtotal; FX converted from site base currency at checkout; submit freezes the FX snapshot.
- **Wholesale returns notice** — quality / carrier-responsibility scope; transit wrinkles, minor threads and batch colour variance within tolerance are not return reasons; per-piece or batch evidence required.
- **Catalogue ledger row** — the dense 7-column `.lrow` table: thumbnail, name, spec, price, size run, action, status.
- **Unverified terms are never invented** — MOQ, wholesale unit price, production lead time, sample policy, Incoterm, payment terms and quote validity must render as *request a quote*, never as invented numbers.

## Hard rules (from SPEC.md — do not violate)
1. Keep the real language switcher and currency switcher in the chrome. Never `display:none` them; never fake a static dropdown; never render static Chinese+English side by side as a substitute for i18n.
2. Prices follow the active currency. Switching off USD must change the PDP price.
3. The PDP media column is transparent — image left edge aligns with the content column.
4. Navigation stays thin: Hanfu / Mamian / Fabric / Size guide / Journal. No Amazon-style giant search hero.
5. Buy-area slot order is pinned: media → selling/availability → delivery → actions → express → payment → affiliate → detail sections → description → reviews.
6. All new bitmaps must be `.webp`. No PNG/JPEG as source.
7. Cinnabar is the only accent; gold is an accent on dark surfaces only. No yellow/orange sticker stacks.
8. Wholesale is a mode switch inside the retail journey — not the primary navigation path.
