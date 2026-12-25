# UI tests

Run in Chromium at desktop and 375px width:
- `smoke`: opens every admin page (every link in `nav.sf-nav`), the first job and the "Copy a site" wizard. Starts no job and saves nothing.
- `keyboard`: skip link, menus, dialogs and the wizard without a mouse.
- `live-store`: the "Live store" preset, the order and folder warnings, the replacement preview and the step from a finished check to the confirm step. It starts dry runs on Site B.

`node screenshots.mjs <job-id>` retakes the wordpress.org screenshots; the ID is a finished migration on Site B.

Needs the dev sites running (Site B on http://localhost:8082, admin/admin, see `dev/`).

```
cd tests/e2e/ui && npm install && npx playwright install chromium   # once
npx playwright test                                                 # every run
```

Failures leave a screenshot and trace in `test-results/`.
