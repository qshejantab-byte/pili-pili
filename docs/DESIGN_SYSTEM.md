# PILI POS design system

The visual language and the conventions every screen follows. Tokens and components live in `resources/css/app.css`; shared Vue pieces live in `resources/js/components/ui/`.

## Direction

A calm, warm, professional tool for busy service:

- **warm stone neutrals** for surfaces;
- a deep **night** (warm near-black) for navigation;
- one brand accent, **ember** (`brand-500 #e25a2c`), after the pili pili chili.

Ember is kept for the **decisive action of a screen** (Send, take a payment, close the day, save a rule) and for selection highlights. Status colours never use the brand hue, so "brand" is never mistaken for "danger". Borders do most of the separating; shadows are reserved for floating things (dialogs, toasts, sticky action bars).

**Avoided on purpose:** gradients on controls, oversized rounding everywhere, decorative animation, and generic dashboard cards stacked for their own sake.

## Tokens

| Token | Value | Use |
|---|---|---|
| `canvas` | `#f5f3ef` | page background |
| white | — | panels, cards, inputs |
| `stone-*` | Tailwind stone | text (900/700/600/500), borders (200/300) |
| `night-900` / `night-800` / `night-500` / `night-300` | `#1a1713` … | navigation, receipts' "to pay" bar, toasts |
| `brand-50…900` | ember scale | decisive actions, selection, price-rule tags |
| emerald | — | success, paid, free, exact drawer |
| amber | — | warnings, open tables, change to give |
| red | — | errors, destructive actions, voids, reversals |
| blue | — | information, bill printed |
| violet | — | pending (waiting for confirmation), corrections |
| `--radius-control` | 10 px | buttons, inputs |
| `--radius-panel` | 14 px | panels, cards |
| `--shadow-raise` / `--shadow-float` | — | small lift / floating layers |

## Typography

- **Font:** Geist Variable, self-hosted (`@fontsource-variable/geist`), so the PWA works offline. The fallback is the system UI font.
- **Sizes:** page titles 24–28 px semibold with tight tracking; section titles 16 px semibold; body 15–16 px; hints 13 px; eyebrows 12 px uppercase with wide tracking.
- **Numbers:** every amount uses the `num` utility (tabular figures), so columns of money line up.

## Spacing and layout

- **Spacing:** a 4 px base; panel padding 16 px on phones and 20 px from `sm`; 20–24 px between sections.
- **Breakpoints and shell** (`layouts/AppLayout.vue`):

| Width | Shell |
|---|---|
| < 768 px (phones) | top bar; bottom tab bar (Home, Tables, Shift or Confirm payments, More); a "More" sheet with every destination, the account, language and log-out |
| 768–1279 px (tablets, counter terminals) | an 84 px icon rail, so ordering and billing get the full width |
| ≥ 1280 px (desktops) | a 256 px sidebar grouped into *Service*, *Control* and *Set-up* |

- **Work screens:** the order and bill screens hide the phone tab bar and use their own bottom action bar (Send / view ticket).
- **Width checks:** every screen is checked for horizontal overflow at 1440, 1024, 768, 430 and 390 px.

## Components (`app.css` utilities)

| Utility | Use |
|---|---|
| `btn-brand` | the one decisive action of a screen |
| `btn-primary` | other primary actions (ink) |
| `btn-secondary`, `btn-ghost` | secondary and tertiary actions |
| `btn-danger`, `btn-danger-soft` | destructive actions |
| `btn-sm`, `btn-lg`, `btn-icon` | sizes |
| `field`, `label`, `hint`, `error-text`, `check` | forms |
| `panel`, `panel-head`, `card`, `section-title`, `eyebrow` | surfaces |
| `badge-ok`, `-warn`, `-bad`, `-info`, `-pending`, `-brand`, `-neutral` | statuses |
| `alert-ok`, `-warn`, `-bad`, `-info`, `-neutral` | persistent inline messages |
| `chip` (with `aria-pressed`) | filters, categories, areas |
| `segmented` / `segment` | two- or three-way choices |
| `data-table` | tabular data |
| `kv` | key–value rows in totals |
| `scroll-row` | horizontally scrolling chip rows |

**Minimum touch targets:** 44 px for normal controls; 48–56 px for POS actions (menu tiles, payment methods, Send, Pay).

## Shared Vue components

| Component | What it does |
|---|---|
| `BaseModal` | bottom sheet on phones, centred dialog from `sm`; focus trap, Escape, scroll lock, `#footer` slot for actions |
| `ui/ConfirmHost` + `confirmAction()` | the only way to ask before a consequential action; the body states the consequence (window.confirm is no longer used) |
| `ui/ToastHost` + `toast()` | short confirmation of a completed action |
| `ui/PageHeader` | title, context line, back button, actions |
| `ui/EmptyState` | empty lists |
| `ui/StatTile` | dashboard figures |
| `ui/LoadingSpinner` | loading indicator |
| `ui/AuthShell` | the login and first-setup frame |

**Icons:** `lucide-vue-next`, imported per icon (tree-shaken), 16–20 px in controls, always `aria-hidden` next to text.

## States and feedback

- **Loading:** a spinner with text.
- **Empty:** `EmptyState`, with the next step when the user can take it.
- **Errors:** `alert-bad` near the action, plus field errors under fields.
- **Success:** a toast.
- **Offline:** an amber banner across the app and a badge in the phone top bar. Any failed request marks the server unreachable, any answer marks it reachable, and a toast says when the connection is back.
- **Printing problems:** a red banner on every screen for those who can act.
- **No double submissions:** buttons are disabled while busy, and money actions keep their `client_uuid` until the server gives a definite answer (unchanged).

## Accessibility

- Visible focus rings (ember, 2 px).
- `aria-pressed` on toggle chips and segments; `role=dialog`, `aria-modal` and labels on dialogs.
- Live regions for toasts and statuses.
- Colour is never the only signal: badges carry text.
- `prefers-reduced-motion` turns animations off.
- English and French layouts are checked at phone width.

## Design references

- **Inspected:** none of the visual references could be inspected from this environment.
  - KASORA (Intrasol): no such shot or product could be found by search.
  - Korean POS (Orenji Studio): Dribbble answers automated requests with a bot challenge.
  - Snackpass Register: the pages returned 404.
  - Oracle Simphony Essentials: the page returned 403; the documentation reached covers only sign-in and shifts.
  - Square for Restaurants: the page body did not load.
- **What the design is based on instead:** the layout patterns are common to modern restaurant POS products: a category rail, a product grid and a persistent ticket; status-coded tables; and the bill shown as a receipt next to the payment panel. The visual identity is original to PILI POS.
