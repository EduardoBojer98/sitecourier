# UI smoke test

Opens every SiteCourier admin page (every link in `nav.sf-nav`), the first job detail and the Migrate wizard in Chromium, at desktop and 375px width. Starts no job and saves nothing.

Needs the dev sites running (Site B on http://localhost:8082, admin/admin, see `dev/`).

```
cd tests/e2e/ui && npm install && npx playwright install chromium   # once
npx playwright test                                                 # every run
```

Failures leave a screenshot and trace in `test-results/`.
