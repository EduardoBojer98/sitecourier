# SiteFerry design system

Source of truth: `assets/admin.css` (all rules under `.siteferry-wrap`) and `assets/admin.js`. No fonts, icons, libraries or CDNs.

## Colors (CSS custom properties on `.siteferry-wrap`)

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

## Typography

- Font: system stack (`--sf-font`); monospace (`--sf-mono`) for hosts, keys, SQL samples, numbers in progress bars.
- Base 14px / 1.5. h1 24px, h2 18px (card titles), h3 15px, h4 14px. Help text 12px muted.
- Inputs are 16px at 782px width and below (prevents mobile zoom).

## Spacing and shape

- 8px scale: `--sf-s1` 8, `--sf-s2` 16, `--sf-s3` 24, `--sf-s4` 32. Component padding is 8, 12 or 16.
- Radius `--sf-radius` 6px (pills use 999px for badges and step chips).
- Layout: left nav 200px + fluid main, max 1280px. Under 782px the nav becomes a horizontal scroller and grids collapse to one column.

## Components

- **Top bar** `.sf-top`: product name, site name, environment type badge, Beginner/Advanced segmented control (`.sf-mode`, `aria-pressed`).
- **Card** `.sf-card`; **grid** `.sf-grid` (auto-fit, min 300px).
- **Button** `.sf-btn` (+ `--primary`, `--danger`), 36px min height. Disabled and `aria-busy` while a request runs.
- **Badge** `.sf-badge` (+ `--success|warn|danger|info`): dot plus text label, never color alone. `--type` for environment types.
- **Field** `.sf-field` (label above control, optional `.sf-help`); checkbox `.sf-check`; radio card `.sf-radio`; fieldset `.sf-fieldset`; checklist `.sf-checklist` (scrolling table picker).
- **Table** `.sf-table` inside `.sf-tablewrap` (horizontal scroll on narrow screens). Key-value list `.sf-kv`.
- **Notice** `.sf-notice` (+ `--warn|danger`); **empty state** `.sf-empty` always with a next-action link.
- **Stepper** `.sf-steps`/`.sf-step` (`is-current|is-done|is-failed`): wizard steps and job stages.
- **Progress bar** `.sf-bar`: `role="progressbar"` with real values; only rendered when a total exists.
- **Modal** `.sf-modal` in `.sf-overlay`: `role="dialog"`, focus trap, Esc closes, focus restored. Typed-confirmation variant enables its action only on exact text match.
- **Toast** `.sf-toasts` (`role="status"`, `aria-live="polite"`).

## UI rules

1. Every destructive action (revoke, delete, reject, restore, roll back, cancel job, run migration) sits behind a typed confirmation; the button is red.
2. Overwrite targets are named in plain words ("Will be overwritten") on the wizard and in the confirm step; dry runs are labelled "Dry run - nothing was changed".
3. Status is always shown as text plus a dot; color is secondary.
4. Progress is real: percentages come only from `progress` totals; ETA appears only when measured speed is stable.
5. Keyboard: native controls only, `:focus-visible` outline 2px accent, dialogs trap focus.
6. Server data is rendered as text only (no `innerHTML`); links are internal `#/` hashes or validated http(s) URLs.
7. Beginner mode uses presets and plain wording; Advanced exposes tables, file subsets, exclusions, replacements and tuning options.
8. Empty, loading and error states exist for every view; buttons are disabled while their request is in flight.
