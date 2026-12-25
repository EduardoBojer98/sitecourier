# SiteCourier design system

Source of truth: `assets/admin.css` (all rules under `.sitecourier-wrap`), `assets/core.js` (DOM builder, API, toasts, dialogs and the components below) and `assets/admin.js` (router and views). No fonts, icons, libraries, CDNs or build step. Direction: refine, WordPress-native (see `docs/REDESIGN_PLAN.md`).

## Colors (CSS custom properties on `.sitecourier-wrap`)

| Token | Value | Use |
|---|---|---|
| `--sf-bg` | #f6f7f9 | Page tint, hover, track backgrounds |
| `--sf-surface` | #fff | Cards, inputs, nav |
| `--sf-border` | #dde1e7 | Card and table borders |
| `--sf-text` / `--sf-muted` | #1b2430 / #5b6676 | Body / secondary text |
| `--sf-accent`, `-hover`, `-soft` | #2459d6, #1b47ad, #e8eefc | The single accent: primary buttons, links, current step |
| `--sf-success`, `-soft` | #146c3b, #e3f4ea | Active, completed, verified |
| `--sf-warn`, `-soft` | #8a5a00, #fdf1d6 | Pending, paused, needs attention |
| `--sf-danger`, `-hover`, `-soft` | #b3261e, #8f1d17, #fce8e6 | Failed, revoked, destructive buttons |
| `--sf-info`, `-soft` | #1f5aa6, #e6f0fb | Running, informational notices |
| `--sf-input-border` | #7e8796 | Input borders (3.6:1 on white; the old #b9c0cc was 1.8:1) |

## Typography

- Font: system stack (`--sf-font`); monospace (`--sf-mono`) for hosts, keys, SQL samples, numbers in progress bars.
- Base 14px / 1.5. h1 24px, h2 18px (card titles), h3 15px, h4 14px. Help text 12px muted.
- Inputs are 16px at 782px width and below (prevents mobile zoom).

## Spacing and shape

- 8px scale: `--sf-s1` 8, `--sf-s2` 16, `--sf-s3` 24, `--sf-s4` 32. Component padding is 8, 12 or 16.
- Radius `--sf-radius` 6px (pills use 999px for badges and step chips).
- Layout: left nav 200px + fluid main, max 1280px. Under 782px the nav becomes one "Menu: <current screen>" button that opens the full list, grids collapse to one column and tables become stacked cards.

## Components

- **Top bar** `.sf-top`: product name, site name, Beginner/Advanced segmented control (`.sf-mode`, `aria-pressed`).
- **Navigation** `.sf-nav`: Dashboard, then the groups Move, Safety and Setup, with WordPress dashicons. `NAV` in `admin.js` lists routes that have no link of their own (`connect`, `history`) under the item that stays marked.
- **Choices** `.sf-choices`: the Dashboard's "What do you want to do?" list, one sentence per task.
- **Tabs** `.sf-tabs`: links between two routes (Activity: Jobs, Event log).
- **Card** `.sf-card`; **grid** `.sf-grid` (auto-fit, min 300px).
- **Button** `.sf-btn` (+ `--primary`, `--danger`, `--warn`), 36px min height. Disabled and `aria-busy` while a request runs. `--warn` is outlined with a warning sign: Restore and Roll back.
- **Badge** `.sf-badge` (+ `--success|warn|danger|info`): dot plus text label, never color alone. `--type` for environment types.
- **Field** `.sf-field` (label above control, optional `.sf-help`); checkbox `.sf-check`; radio card `.sf-radio`; fieldset `.sf-fieldset`; checklist `.sf-checklist` (scrolling table picker).
- **Table** `.sf-table` inside `.sf-tablewrap`. `table()` labels every cell with its column name (`data-label`); under 782px each row is a card with those labels. `paged()` adds `.sf-pager` (10 rows per page, Previous / Page x of y / Next) when there is more than one page. Key-value list `.sf-kv`.
- **Row menu** `.sf-menu` (`menu(label, items)`): a native `<details>` disclosure holding secondary row actions. Enter or Space opens it, Esc closes it and returns focus, focus leaving it or a choice closes it. Delete sits in here, in red text.
- **Route** `.sf-route` (`route(from, to)`, `sidesFor(env, direction)`): the source → destination picture. Each side shows name, host and environment type; the destination has a red border and says "Will be overwritten". Shown on every wizard step and on the migration job page. Under 600px the arrow turns downwards.
- **Plan** `.sf-plan`: the wizard's "What will happen" list, one plain sentence per effect.
- **Collapsed detail** `.sf-more`: a `<details>` for tuning options and technical data (tables, samples, logs, server details); closed in Beginner mode, open in Advanced. The job log also opens when the job failed.
- **Notice** `.sf-notice` (+ `--warn|danger`); **empty state** `.sf-empty` always with a next-action link.
- **Stepper** `.sf-steps`/`.sf-step` (`is-current|is-done|is-failed`): wizard steps and job stages.
- **Progress bar** `.sf-bar`: `role="progressbar"` with real values; only rendered when a total exists.
- **Modal** `.sf-modal` in `.sf-overlay`: `role="dialog"`, focus trap, Esc closes, focus restored. Typed-confirmation variant enables its action only on exact text match.
- **Toast** `.sf-toasts`: info and success toasts go into a `role="status"` region and fade after 4.5 s; errors go into a `role="alert"` region and stay until dismissed (× button, 24px target).
- **Screen reader status** `.sf-sr` (`announce(text)`): visually hidden; announces the wizard step.
- **Skip link** `.sf-skip`: first focusable element, jumps to the page heading.

## UI rules

1. Every destructive action (revoke, delete, reject, restore, roll back, cancel job, run migration) sits behind a typed confirmation. Delete, revoke, reject and cancel are red; Restore and Roll back are outlined `--warn`. Never two solid red buttons side by side: secondary row actions go into `.sf-menu`.
2. Overwrite targets are named in plain words ("Will be overwritten") on the wizard and in the confirm step; dry runs are labelled "Dry run - nothing was changed".
3. Status is always shown as text plus a dot; color is secondary.
4. Progress is real: percentages come only from `progress` totals; ETA appears only when measured speed is stable.
5. Keyboard: native controls only, `:focus-visible` outline 2px accent, dialogs trap focus. On every route change focus moves to the view's `h1` and `document.title` names the view. `tests/e2e/ui/keyboard.spec.mjs` covers the skip link, the backups menu, the restore dialog and the wizard at 375 and 1280 px.
6. Server data is rendered as text only (no `innerHTML`); links are internal `#/` hashes or validated http(s) URLs.
7. Warnings come before figures: on a finished check they sit above the buttons, and the next step is the primary button.
8. Beginner mode uses presets and plain wording; Advanced shows permission codes, denser tables, and options for tables, file subsets, exclusions, replacements and tuning options.
9. Empty, loading and error states exist for every view; buttons are disabled while their request is in flight.
