# PILI POS design system: "Ember & Night"

The visual language every screen follows. Tokens and utilities live in `resources/css/app.css`; shared Vue pieces live in `resources/js/components/ui/` and `resources/js/components/BaseModal.vue`. **Use them; never hard-code colours, radii or shadows in a screen.**

## 1. Where it comes from

The login page is the reference. Its visual DNA, used everywhere after sign-in:

| From the login page | In the application |
|---|---|
| A warm near-black panel (`night-900`) lit by two blurred ember glows | The `surface-night` utility: sidebar, phone top bar and dock, the Home hero, busy tables, the order ticket's header, "To pay", selected payment method, toasts |
| The ember `P` tile with a soft glow | The brand tile in the sidebar and phone bar (`shadow-(--shadow-ember)`) |
| A large, tightly tracked Geist headline | `page-title` (28 to 34 px, −0.025 em); the Home greeting (30 to 40 px) |
| Muted warm copy on night (`night-300`/`night-400`) | Secondary text on every night surface |
| Warm off-white space (`canvas #f5f3ef`) for the form | The work area: white surfaces on the canvas, separated by warm hairlines |
| One ember button for the decisive action | `btn-brand`: Send, take a payment, create, import, close the day |

**Where ember goes:** the decisive action of a screen, the current place (active navigation, selected category), and items already on the ticket. Never on every heading, icon or link. **Status colours never use the ember hue**, so a warning is never mistaken for the brand.

## 2. Tokens (`@theme` in `app.css`)

| Group | Tokens | Use |
|---|---|---|
| Brand | `brand-50…900` (`brand-600 #c8461d` = the login button) | Decisive actions, selection, price-rule tags |
| Night | `night-950 … night-300` | Navigation, hero, busy tables, ink buttons, toasts |
| Surfaces | `canvas`, `surface` (white), `surface-2` (`#faf8f5`) | Page, cards, secondary areas (table headers, panel footers) |
| Lines | `line` (`#e8e2d9`), `line-strong` (`#d7cfc3`) | Hairlines, dividers, control borders |
| Text | `stone-900` primary, `stone-700` strong secondary, `stone-600` secondary, `stone-500` hints on white only | — |
| Status | emerald = success, paid, free; amber = warning, to collect, change to give; red = error, destructive, voids; sky = information, bill printed; violet = waiting for confirmation | Badges, alerts, figures |
| Radius | `--radius-control` 12 px, `--radius-panel` 18 px | Controls / surfaces |
| Shadow | `--shadow-card`, `--shadow-raise`, `--shadow-float`, `--shadow-ember` | Resting, hover, floating layers, the ember glow |
| Motion | `animate-rise` (screens, 220 ms), `animate-sheet` (dialogs), `animate-pop` (tapped item), `animate-fade` | — |

## 3. Typography
- **Font:** Geist Variable, self-hosted so the app works offline.
- **Sizes:**

  | Role | Style |
  |---|---|
  | Page title | `page-title` |
  | Section title | `section-title` (17 px semibold) |
  | Body | 15 to 16 px |
  | Hints | `hint` (13 px) |
  | Labels | `label` (14 px medium) |
  | Eyebrows | `eyebrow` (11 px, 0.12 em, uppercase) |

- **Numbers:** every amount uses `num` (tabular figures). Key figures (net sales, total, to pay, change) use `display-num`.
- **Contrast:**
  - text is at least 4.5:1 against its real background (checked automatically during the Phase 10 review);
  - on night surfaces use `night-300`/`night-400`, never `night-500`, for text;
  - on the canvas use `stone-600` or darker for text.

## 4. Components (utilities and Vue)

| Need | Use |
|---|---|
| Button | `btn-primary` (ink), `btn-brand` (the decisive action, one per area), `btn-secondary`, `btn-ghost`, `btn-danger`, `btn-danger-soft`; sizes `btn-sm`, `btn-lg`, `btn-icon` |
| Input, select, textarea | `field` with `label`, `hint`, `error-text` |
| Checkbox | `check` |
| Surface | `card` (padded), `panel` + `panel-head` (lists, tables), `tile` (something to tap) |
| Night surface | `surface-night` |
| Status | `badge-ok`, `-warn`, `-bad`, `-info`, `-pending`, `-neutral`, `-brand` |
| Message | `alert-ok`, `-warn`, `-bad`, `-info`, `-neutral` (inline); `toast()` (after an action) |
| Choice | `chip` (filters, categories), `segmented` + `segment` (two or three views) |
| Table | `data-table`, wrapped in `overflow-x-auto`; numeric headers use `text-right!` |
| Page header | `PageHeader` (title, subtitle, back link, actions) |
| Key figure | `StatTile` |
| Settings group | `SettingsSection` (title and description on the left, fields on the right) |
| Nothing yet | `EmptyState` (icon, title, text, action) |
| Dialog | `BaseModal` (bottom sheet on phones); confirmation with `confirmAction()`, never `window.confirm` |
| Loading | `LoadingSpinner` |

**States:** every interactive utility has hover, active (a slight press, `scale 0.98`), `:focus-visible` (2 px ember outline, offset 2 px) and disabled (45 % opacity, no pointer). There is no hover-only function anywhere.

**Icons:** Lucide only (`lucide-vue-next`), 16 to 20 px in text, 20 to 24 px in navigation, `aria-hidden` when next to a label.

## 5. Layout and navigation
- **Two offices:**
  - **front office** (running the service) and **back office** (managing the business), listed in `resources/js/office.js`;
  - the navigation shows only the current office's screens;
  - the switch (`OfficeSwitch`) sits at the top right, or in the phone top bar, for people with `backoffice.access`;
  - signing in always opens the front office.
- **Navigation:**
  - **Tablet and desktop:** a night rail with permission-filtered groups (Service, Control, Set-up). On wide screens it shows labels; at tablet size it shows icons with titles. The active page has a lit ember edge.
  - **Phones:** a dark floating dock with the three most used places, plus **More**, which opens everything else.
  - **Why a rail:** it is the fastest and most learnable pattern for a POS. The change is in the execution, not the habit.
- **Page transitions:** a screen rises in over 220 ms; the old one leaves at once.
- **Work screens** (order, bill) have their own action bar on phones, in the dock's style.
- **Breakpoints:** check 1440, 1024, 768, 430 and 390 px. Grid children that hold tables get `min-w-0`, so tables scroll inside their panel instead of widening the page.
- **Touch targets:** at least 44 × 44 px (`min-h-11`, `size-11`).

## 6. Motion
- **Short and purposeful:** 150 to 220 ms, ease-out. Motion is used for screens arriving, dialogs and sheets, toasts, tapping an item, and pressing buttons.
- **Never:** bouncing, looping or background motion, or anything that delays an action.
- **Reduced motion:** `prefers-reduced-motion: reduce` turns every animation and transition off (`app.css`, base layer). The app works the same without them.

## 7. Printing
- **What prints:** reports print on A4. Navigation and buttons carry `print:hidden!`, and a `print:block` heading names the venue and period.
- **The `!`:** it is required, so `print:hidden!` beats `md:flex` and similar classes.

## 8. Checklist for a new screen
1. `PageHeader` (or a work-screen header), with English and French strings for everything.
2. Surfaces: `card`, `panel` or `tile`, with no ad-hoc borders or colours.
3. One `btn-brand` at most per area.
4. Every amount in `num`, and the key one in `display-num`.
5. Empty, loading and error states.
6. No horizontal overflow at the five widths, and nothing under 44 px to tap.
