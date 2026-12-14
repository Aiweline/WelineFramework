# Theme — 长安汉服 / Chang'an Hanfu (UI v2 design system)

Source of truth: `websites/changanhanfu.com/ui/design/_design-v2.css` (1310 lines) and
`websites/changanhanfu.com/ui/SPEC.md` (visual hard pins).

## Part 1 — Compact token summary (read this first)

### Color tokens (`:root`)
| Token | Value | Role |
|---|---|---|
| `--paper` | `#f6f2eb` | Page canvas (绢本米 silk-paper base) |
| `--paper-2` | `#f3f5f4` | Alternating section band (celadon-tinted) |
| `--raised` | `#fbf8f2` | Card / panel surface (raised ivory) |
| `--celadon` | `#f3f5f4` | Celadon tint |
| `--mountain` | `#1e2725` | Dark band background (黛墨) |
| `--ink` | `#111312` | Primary text |
| `--ink-2` | `#3a3833` | Secondary text |
| `--ink-3` | `#514c45` | Muted text |
| `--line` | `#d8d2c6` | Border / rule |
| `--line-2` | `#bcb4a4` | Stronger border, input stroke |
| `--cinnabar` | `#9e2a2b` | Primary CTA / 胭脂 red |
| `--cinnabar-d` | `#7d1f20` | Deep cinnabar (hover, links, stars) |
| `--cinnabar-l` | `#e8a29c` | Light cinnabar — ONLY on dark surfaces (ink 8.95:1) |
| `--mute-on-dark` | `#c9c0ad` | Muted text on dark surfaces |
| `--white` | `#fbf8f2` | Text on cinnabar |
| `--lake` | `#45625a` | Lake green swatch |
| `--indigo` | `#33475c` | Indigo swatch |
| `--madder` | `#8e2b26` | Madder swatch |
| `--sale` | `#9e2a2b` | Sale flag = cinnabar |
| `--sale-bg` | `#f4e6e2` | Sale background |
| `--gold` | `#c5a880` | Gold accent (dark surfaces, small rules) |
| `--gold-d` | `#5f4521` | Deep gold (white text on gold) |
| `--lake-d` | `#3a534c` | Deep celadon (white text on celadon) |
| `--hair` | `rgba(17,19,18,0.13)` | Hairline rule |
| `--hair-2` | `rgba(17,19,18,0.28)` | Stronger hairline |
| `--ivory-hair` | `rgba(253,249,239,0.24)` | Hairline on dark surfaces |

### Typography
- `--serif`: "Didot", "Baskerville", "Iowan Old Style", "Songti SC", "Source Han Serif SC", "Noto Serif SC", Georgia, serif
- `--display-cn`: "Songti SC", "STSong", "Source Han Serif SC", "Noto Serif SC", serif (Chinese display only)
- `--sans`: "Avenir Next", "PingFang SC", "Hiragino Sans GB", "Noto Sans SC", "Helvetica Neue", sans-serif
- `--track-cn`: `0.18em` (CJK letter-spacing)
- Type scale: `--fs-1` 11px · `--fs-2` 12.5px · `--fs-3` 14px · `--fs-4` 16px · `--fs-5` 19px · `--fs-6` 24px · `--fs-7` 32px · `--fs-8` 40px · `--fs-9` 52px · `--fs-10` 64px
- Headings use `--serif`; `.h1` 52px/1.12 · `.h2` 40px/1.18 · `.h3` 24px/1.25
- Body: 14px/1.6 sans, `font-feature-settings: "tnum" 1`

### Spacing / radius
- `--sp-1` 4 · `--sp-2` 8 · `--sp-3` 12 · `--sp-4` 16 · `--sp-5` 24 · `--sp-6` 32 · `--sp-7` 48 · `--sp-8` 64 · `--sp-9` 96
- `--r-1` 2px (near-square corners everywhere)

### Layout (single gutter rail — never literal 1280)
- `--weline-layout-content-max-width`: 1280px
- `--weline-container-gutter`: `clamp(1rem, 0.9rem + 1.5vw, 2.5rem)`
- `--gutter`: `calc(max(0px, (100vw - 1280px)/2) + container-gutter)` — header/body/footer/breadcrumb/bottom-slot all reference this one track
- `--hd-h`: 84px desktop / 90px ≤960px

### Breakpoints
1180 / 960 / 560 (plus 1400 / 1100 for the article layout)

### Visual hard pins (SPEC.md — do not violate)
- Paper base `#f8f4eb` on live theme; design v2 uses `#f6f2eb`
- Primary CTA cinnabar `#a3302b` on live theme (`#b13f3c` fails contrast, so it was deepened); design v2 uses `#9e2a2b`
- PDP media column must be transparent — image left edge aligns with the content column
- No Amazon-style giant search as the primary header voice
- Thin nav: Hanfu / Mamian / Fabric / Size guide / Journal
- Real language + currency switchers must stay in the chrome (never `display:none`)
- All new bitmaps must be `.webp`

## Part 2 — Raw source

### `_design-v2.css` — `:root` token block (lines 1-100)
```css
:root {
  --paper: #f6f2eb;
  --paper-2: #f3f5f4;
  --raised: #fbf8f2;
  --celadon: #f3f5f4;
  --mountain: #1e2725;
  --ink: #111312;
  --ink-2: #3a3833;
  --ink-3: #514c45;
  --line: #d8d2c6;
  --line-2: #bcb4a4;
  --cinnabar: #9e2a2b;
  --cinnabar-d: #7d1f20;
  --cinnabar-l: #e8a29c;
  --mute-on-dark: #c9c0ad;
  --white: #fbf8f2;
  --lake: #45625a;
  --indigo: #33475c;
  --madder: #8e2b26;
  --sale: #9e2a2b;
  --sale-bg: #f4e6e2;
  --gold: #c5a880;
  --gold-d: #5f4521;
  --lake-d: #3a534c;
  --sp-1: 4px; --sp-2: 8px; --sp-3: 12px; --sp-4: 16px;
  --sp-5: 24px; --sp-6: 32px; --sp-7: 48px; --sp-8: 64px; --sp-9: 96px;
  --fs-1: 11px; --fs-2: 12.5px; --fs-3: 14px; --fs-4: 16px;
  --fs-5: 19px; --fs-6: 24px; --fs-7: 32px; --fs-8: 40px; --fs-9: 52px; --fs-10: 64px;
  --r-1: 2px;
  --weline-container-gutter: clamp(1rem, 0.9rem + 1.5vw, 2.5rem);
  --weline-layout-content-padding-inline: var(--weline-container-gutter);
  --weline-layout-content-max-width: 1280px;
  --gutter: calc(max(0px, (100vw - var(--weline-layout-content-max-width)) / 2) + var(--weline-layout-content-padding-inline));
  --serif: "Didot", "Baskerville", "Iowan Old Style", "Songti SC", "Source Han Serif SC", "Noto Serif SC", Georgia, serif;
  --display-cn: "Songti SC", "STSong", "Source Han Serif SC", "Noto Serif SC", serif;
  --sans: "Avenir Next", "PingFang SC", "Hiragino Sans GB", "Noto Sans SC", "Helvetica Neue", sans-serif;
  --track-cn: 0.18em;
  --hair: rgba(17, 19, 18, 0.13);
  --hair-2: rgba(17, 19, 18, 0.28);
  --ivory-hair: rgba(253, 249, 239, 0.24);
  --weline-page-canvas-color: var(--paper);
}
```

### Base reset + body
```css
*, *::before, *::after { box-sizing: border-box; }
html, body { margin: 0; padding: 0; }
body {
  font-family: var(--sans);
  font-size: var(--fs-3);
  line-height: 1.6;
  color: var(--ink);
  background: var(--paper);
  font-feature-settings: "tnum" 1;
  -webkit-font-smoothing: antialiased;
  text-rendering: optimizeLegibility;
}
a { color: inherit; text-decoration: none; }
img { display: block; width: 100%; height: 100%; object-fit: cover; }
button { font: inherit; color: inherit; background: none; border: 0; cursor: pointer; }
:focus-visible { outline: 2px solid var(--cinnabar); outline-offset: 2px; }
@media (prefers-reduced-motion: reduce) { * { transition: none !important; animation: none !important; } }
```

### Buttons
```css
.btn {
  display: inline-flex; align-items: center; justify-content: center; gap: var(--sp-2);
  height: 52px; padding: 0 var(--sp-5); border-radius: var(--r-1);
  font-size: var(--fs-3); letter-spacing: 0.04em;
  transition: background 0.16s ease-out, color 0.16s ease-out, border-color 0.16s ease-out;
}
.btn-primary { background: var(--cinnabar); border: 1px solid var(--cinnabar); color: var(--white); font-weight: 600; }
.btn-primary:hover { background: var(--cinnabar-d); border-color: var(--cinnabar-d); }
.btn-secondary { border: 1px solid var(--line-2); color: var(--ink); }
.btn-secondary:hover { border-color: var(--ink); background: var(--paper-2); }
.btn-ghost { height: 44px; border-bottom: 1px solid var(--line-2); border-radius: 0; padding: 0 var(--sp-1); }
.btn-ghost:hover { color: var(--cinnabar-d); border-bottom-color: var(--cinnabar-d); }
.btn-sm { height: 40px; padding: 0 var(--sp-4); font-size: var(--fs-2); }
.btn-dark { background: var(--ink); border: 1px solid var(--ink); color: var(--white); font-weight: 600; }
.btn--on-dark { background: none; border: 1px solid rgba(253, 249, 239, 0.4); color: #fdf9ef; font-weight: 600; }
```
