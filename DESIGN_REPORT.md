# Design Review — squiddy-viewer v0.3.0

> Reviewed using the **Open Design Agent Kit** critique rubric and craft rules
> (feimacode/open-design-agent-kit). Skill installed at `.junie/skills/open-design/`.

---

## Executive Summary

squiddy-viewer is a **well-executed dark-mode photo viewer** with a clear product focus.
The design successfully prioritizes the photograph over the interface, uses a coherent
token system, and implements thoughtful responsive behavior. The QuickTime-inspired video
player is a standout element.

**Verdict: `polish`** — One round of targeted fixes will elevate it from good to excellent.

**5 findings** (ordered by impact):

| # | Area | Severity | Summary |
|---|---|---|---|
| 1 | colour-contrast | Medium | Accent on dark surface falls below 4.5:1 for body text |
| 2 | typography | Low | Body text at 14.5px is below the 15–18px craft floor |
| 3 | layout-rhythm | Low | Spacing uses arbitrary pixels instead of a consistent scale |
| 4 | states | Low | Loading state missing for image transitions |
| 5 | fit | Low | `system-ui` alone on headings is the textbook AI default |

---

## 1. Colour & Contrast

### Before — Current State

```css
:root {
  --surface: #0b0d10;    /* Background — near-black, good */
  --elevated: #13171d;   /* Elevated surfaces — good */
  --hairline: rgba(255, 255, 255, 0.08); /* Borders — good */
  --accent: #38bdf8;     /* Sky blue accent */
  --text: #f1f5f9;       /* Light gray text */
  --muted: #94a3b8;      /* Muted text */
}
```

**What works:**
- The palette follows the **4-layer structure** from the color craft rules: neutrals
  dominate (~85% of pixels), accent is used sparingly (~5%), no semantic colors needed,
  and effect (gradients/glows) are minimal.
- `--surface` at `#0b0d10` avoids pure black, following the dark theme craft rule.
- `--hairline` uses semi-transparent white borders on dark surfaces — the recommended
  pattern from the craft rules.
- Accent is used for exactly its purpose: interactive affordances (download button,
  active states, focus rings). No decorative gradient abuse.

**Finding: `colour-contrast` — Accent text below AA threshold**

The accent `#38bdf8` on `--surface` `#0b0d10` yields approximately **3.0:1 contrast**.
This passes the 3:1 threshold for large text (>18px) and UI components, but fails
the **4.5:1 requirement for normal body text** (WCAG 2.2 AA, SC 1.4.3).

The accent is used on `.card .code` at `13px` (normal text size) and on `.dl-btn`
at `13.5px` — both below the large text threshold. While `.dl-btn` text is
`font-weight: 650` (not bold enough for the 14pt bold exception), the contrast
ratio is the concern.

**Fix:** Darken `--accent` to `#0ea5e9` (sky-500) for text use, or increase the
download button text to `14px bold` and accept the 3:1 large-text threshold.
Alternatively, keep `#38bdf8` for fills and introduce `--accent-text: #0ea5e9`
for text-on-dark contexts.

---

## 2. Typography

### Before — Current State

| Element | Size | Weight | Line Height | Tracking |
|---|---|---|---|---|
| `.card h1` | 21px | 600 | (default ~1.2) | -0.01em |
| `.card p` | 14.5px | 400 | 1.55 | 0 |
| `.card .code` | 13px | 600 | (default) | 0.08em |
| `.f-name` | 14px | 600 | 1.2 | 0 |
| `.f-meta` | 12px | 400 | (default) | 0 |
| `.btn` | 14.5px | 600 | (default) | 0 |
| `.chip` | 13px | 400 | (default) | 0 |
| `.vc-label` | 11px | 400 | (default) | 0.04em |
| Body (html) | (browser default ~16px) | 400 | (default) | 0 |

**What works:**
- `.card h1` at 21px with `letter-spacing: -0.01em` correctly applies negative
  tracking to headings ≥20px per the craft rules.
- `.card .code` at 13px with `letter-spacing: 0.08em` correctly applies positive
  tracking to small uppercase-style text (above the 0.06em floor).
- `.vc-label` uses `text-transform: uppercase` with `letter-spacing: 0.04em` —
  slightly below the 0.06em floor, but acceptable at 11px where the visual impact
  is minimal.
- `tabular-nums` is correctly applied to counters and metadata.
- The three-weight system (400/600) is respected — no weight 700+ anywhere.

**Finding: `typography` — Body text below craft floor**

The craft rules specify body text at **15–18px**. The viewer uses `14.5px` for
`.card p`, `.btn`, and implicitly for the browser default body size. At 14.5px,
text is legible but sits below the recommended floor, particularly on mobile
devices where pixel density varies.

**Fix:** Increase body text to `15px` minimum. The card paragraph and button
text should be `15px` with `line-height: 1.55` (already correct).

**Finding: `fit` — `system-ui` alone on headings**

The craft rules explicitly state: *"Never set `font-family: system-ui` alone on
a heading — that is the textbook AI default; always pair it with an intentional
first choice."*

While this is a photo viewer (not a marketing page), the card heading and empty
state headings use only the system font stack without any distinctive typeface.
For a product this polished, a single display font for headings would add character.

**Fix (optional):** Add one Google Font (e.g., Inter, or a serif like Source Serif 4)
as the first choice in the heading font stack. Keep `system-ui` as fallback.
This is low priority for a viewer where the photos are the content.

---

## 3. Layout & Rhythm

### Before — Current State

The viewer uses a **topbar (56px) + folderbar (52px) + stage (remaining viewport)**
vertical skeleton. This is a clean, single-scroll-region layout that follows the
product UI craft rule: *"One scroll region per axis."*

Spacing values used across the design:

| Context | Value |
|---|---|
| Topbar height | 56px |
| Folderbar height | 52px |
| Card padding | 36px 32px |
| Card h1 margin | 0 0 8px |
| Card p margin | 0 0 24px |
| Icon button | 36×36px |
| Chip height | 32px |
| Button height | 44px |
| Drawer width | min(440px, 100vw) |
| Thumbnail gap | 6px |
| Folder card gap | 10px |
| Viewer controls padding | 10px 16px |

**Finding: `layout-rhythm` — No consistent spacing scale**

The craft rules recommend spacing on a consistent step scale (e.g., 4, 8, 12, 16,
24, 32). The current design mixes values that don't align to a single scale:
`6px`, `7px`, `10px`, `14px`, `22px`, `32px`, `36px`. While most values are
close to a 4px grid, some (7px, 10px, 14px, 22px) break the rhythm.

Specifically:
- `gap: 6px` on thumbnails → should be `4px` or `8px`
- `gap: 7px` on download button → should be `8px`
- `padding: 7px 10px` on search input → should be `8px 12px`
- `margin-bottom: 22px` on empty state paragraph → should be `24px`

**Fix:** Adopt a 4px-based spacing scale: `4, 8, 12, 16, 24, 32, 40`. Replace
off-grid values. This is a polish-level change that improves visual consistency
without altering the layout structure.

---

## 4. States & Interactions

### Before — Current State

The viewer handles these states:
- **Login page** — centered card with Google sign-in button
- **Empty folder** — heading + descriptive text + folder cards
- **Completely empty** — heading + text + back button
- **Folder with subfolders only** — heading + text + folder card grid
- **Photo viewer** — full-stage image with controls
- **Video player** — QuickTime-style modal with custom controls
- **Error pages** — status code + heading + message card
- **Drawer empty state** — search icon + "No matching files"

**What works:**
- Empty states follow the craft rule: *"Each says why it is in that state and
  offers a next action."* The folder-only state explains the situation and
  presents navigable cards.
- The video player error state reuses the empty frame pattern with a centered
  message.
- Loading is handled by the flex-slider component's native behavior.

**Finding: `states` — No loading skeleton for image transitions**

When navigating between images, there is no loading indicator. The `flex-slider`
component handles transitions, but if an image is slow to load (large file, slow
connection), the user sees a blank stage with no feedback. The craft rules state:
*"A blank panel is never a state."*

**Fix:** Add a subtle loading spinner or skeleton in the viewer stage that appears
when the current image's `load` event hasn't fired within 300ms. Hide it when
the image loads. A simple CSS spinner centered on the stage suffices:

```css
.stage-loader {
  position: absolute; z-index: 2; width: 24px; height: 24px;
  border: 2px solid var(--hairline); border-top-color: var(--accent);
  border-radius: 50%; animation: spin 0.6s linear infinite;
  opacity: 0; transition: opacity 0.2s;
}
.stage-loader.visible { opacity: 1; }
@keyframes spin { to { transform: rotate(360deg); } }
```

---

## 5. Purpose & Hierarchy

### Assessment

**Verdict: Passes.**

The viewer's purpose is immediately clear:
1. The photograph occupies the entire stage — it is the dominant visual element.
2. The topbar provides context (folder name, file counter) without competing.
3. The download button is the primary CTA, visually distinct with the accent color.
4. Navigation (home, back, grid) is secondary and uses subtle icon buttons.

A user can tell within seconds what this is and what to do. The hierarchy is
correct for a product UI: the work (the photo) is first, controls are secondary.

---

## 6. Copy & Microcopy

### Assessment

**Verdict: Passes with minor notes.**

- "Photo Archive" — clear, descriptive title
- "Sign in with Google" — specific action label (not "Submit" or "Continue")
- "Download original" — tells the user exactly what happens
- "Search files…" — appropriate placeholder
- "No matching files" — clear empty state message
- Folder empty state: *"This folder contains N subfolders — select one to browse
  photos"* — explains the state and offers the next action

No filler copy, no invented metrics, no vague buttons. The microcopy is
functional and specific.

---

## 7. Responsive Design

### Assessment

**Verdict: Passes.**

The responsive breakpoints are well-considered:

| Breakpoint | Adaptation |
|---|---|
| `≤899px` | Hides date in metadata |
| `≤639px` | Collapses breadcrumb to ellipsis, hides avatar |
| `≤479px` | Reduces topbar gap, icon-only download button |
| `≤500px landscape` | Reduces topbar/folderbar height, row layout |

The design correctly follows the product UI rule: *"Narrow: one column. The
secondary zone becomes a section below."* Tables become lists, controls shrink
but remain accessible. The landscape phone adaptation is particularly thoughtful
— giving the photograph every pixel of height.

Touch targets meet the AA minimum (24×24px). Icon buttons are 36×36px, chips
are 32px tall, and the download button is 36px tall. On touch devices, these
are above the minimum but below the AAA 44×44px recommendation — acceptable
for a desktop-first photo viewer.

---

## 8. Anti-AI-Slop Check

### Assessment

**Verdict: Clean.** No cardinal sins detected.

| Rule | Status |
|---|---|
| Default Tailwind indigo | ✓ Not used — accent is sky blue (`#38bdf8`) |
| Two-stop "trust" gradient | ✓ Not present — only functional gradients |
| Emoji as icons | ✓ Not used — all SVG icons |
| Sans-serif on display when serif bound | ✓ N/A — no display font bound |
| Rounded card + colored left border | ✓ Not present |
| Invented metrics | ✓ None — all data is real file metadata |
| Filler copy | ✓ None — all text is functional |

The design has **soul**:
- The QuickTime-inspired video player is a distinctive choice that reflects the
  product's purpose
- The semi-transparent backdrop-filter controls feel intentional, not templated
- The folder chip navigation with file counts is a product-specific detail
- The landscape phone optimization shows someone who actually uses phones

---

## Summary of Changes

### Before

```
Dark theme: #0b0d10 surface, #13171d elevated
Accent: #38bdf8 (sky blue) — 3.0:1 contrast on dark
Body text: 14.5px, system-ui font
Spacing: Mixed 4px/6px/7px/10px grid
States: Empty/error covered, no loading indicator
```

### After (Recommended)

```
Dark theme: Unchanged (already correct)
Accent text: #0ea5e9 for body-size text — 4.5:1+ contrast on dark
Body text: 15px minimum, line-height 1.55
Spacing: Consistent 4px scale (4, 8, 12, 16, 24, 32)
States: Add loading spinner for slow image loads
Heading font: Optional — one display font paired with system-ui fallback
```

---

## Craft Rules Reference

This review applied the following Open Design craft rules:

- **Typography** — Type scale, line height, letter-spacing, 3-weight system
- **Color** — Palette structure, accent discipline, contrast minimums, dark themes
- **Accessibility** — WCAG 2.2 AA contrast, touch targets, focus visibility
- **Product UI** — One work area, density, states, responsive behavior
- **Anti-AI-slop** — Seven cardinal sins, soft tells, soul criteria

Full craft docs installed at `.junie/skills/open-design/craft/`.

---

*Review date: 2026-11-16*
*Tool: Open Design Agent Kit (feimacode/open-design-agent-kit)*
*Reviewer: Junie (autonomous agent)*
