# هایپر کتاب — Design System (MASTER)

Source of truth for new screens. Tokens live in `src/theme.ts`; components in `src/components/ui.tsx`.

## Direction
- **Content first, chrome quiet.** Book covers carry the colour; the UI is warm "paper & ink" neutrals (stone scale).
- **Brand red `#C02E2C` is rare:** primary buttons, sale prices/badges, active tab, notification badges. Never as a large background block.
- **Filled surfaces, not outlines.** Containers use `colors.soft` with radius 16–20 and no border. Outlines are only for *selectable* options (edition picker, checkout options): 1 px `border`, selected = 1.5 px `ink`.
- **Dark accent blocks** (`#1C1917`) for premium moments: promo carousel, audiobook shelf, wallet card, "continue reading" hero.
- No pastel info boxes. Helper text = small `text2` line with a 15 px icon.

## Covers
`Cover` → `CoverArt` (`src/components/BookCover.tsx`). Real artwork when available (book 1), otherwise a designed typographic cover:
12 curated schemes × 4 layouts (band / frame / arc / spine), assigned per book id so neighbours never match. Portrait covers get a right-hand spine shade (Persian binding).
When real cover URLs arrive from WooCommerce, extend `CoverArt` to render the image and keep the generator as fallback.

## Type scale (`type` in theme.ts, Vazirmatn)
caption 12 · footnote 13 · subhead 14 · body 15 · callout 16 · headline 17 · title3 19 · title2 22 · title1 26 (tab titles) · large 30.
Section headers: 19 extrabold. Body copy: 15 / line-height 28. Minimum text 11.5 (labels only).

## Spacing & shape
4-pt rhythm (`space`): 4 · 8 · 12 · 16 · 24 · 32. Screen gutter 16. Section gap 32.
Radius: chips 99 · buttons 14 (small 10) · cards 16–20 · covers 4–8.

## Components
- **Button**: primary (red) · secondary (soft fill) · outline · ghost · dark. Height 50 (small 40). Pressed = darker fill, no layout shift.
- **Chip**: soft fill, active = ink fill + bg-coloured text.
- **Section**: title 19 + optional sub; action «مشاهده همه ›» in `text2`, not red.
- **Group + ListRow**: inset-grouped list, hairline dividers inset past the icon, plain 21 px icons in `text2` (no icon tiles).
- **TopBar**: icon-only back (44 px target), centred 17 bold title.
- **Tab bar**: active = red, inactive = `muted`, active icon stroke 2.1.

## RTL
Flex rows already follow RTL on web and native. For absolutely-positioned details that must sit on a physical side use `PHYS_RIGHT` / `PHYS_LEFT` from theme (native RTL swaps left/right, the web build does not).

## Accessibility checklist
Text ≥ 4.5:1 in both themes (all text tokens verified) · touch targets ≥ 44 · every icon button has `accessibilityLabel` · selected/checked state exposed · decorative art hidden from screen readers.
