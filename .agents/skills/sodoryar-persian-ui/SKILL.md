---
name: sodoryar-persian-ui
description: Change Sodoryar RTL financial forms, Jalali dates, Persian digits, Vazirmatn typography or A4/A5/thermal print presentation.
---

# Persian financial UI

- Locate the renderer and exact linked CSS/JS with `rg` before editing. Existing assets include `public/assets/persian-numerals.js` and `public/assets/print-engine.css`; server normalization is in `src/localization.php`.
- Keep RTL layout and logical alignment, readable LTR phone/tracking inputs and keyboard/focus behavior. Preserve Vazirmatn font paths in `src/fonts` and existing print embedding. Avoid a new font/CDN or main stylesheet rewrite for a narrow form change.
- Display Persian digits/Jalali dates while submitting values accepted by existing server normalizers. Do not parse formatted money as floats or use client-side date conversion as financial authority. Error messages must identify the field without discarding entered financial rows.
- Preserve A4, A5 and 80mm print geometry, page breaks, reference display and totals. Test long driver/service names, large amounts and mixed digits with the current template.
- Run `php scripts/test-invoice-flow` plus the relevant UI contracts, then `python scripts/browser-ui-print-smoke.py` after installing the documented Playwright version. A source contract alone does not establish visual print quality.
