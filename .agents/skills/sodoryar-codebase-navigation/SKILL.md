---
name: sodoryar-codebase-navigation
description: Locate Sodoryar PHP or JavaScript handlers, module dependencies and relevant tests before a focused change. Use for code discovery, not a financial policy review.
---

# Navigate Sodoryar

1. Run `git status --short --branch`; use `rg --files src public tests` to locate the feature. Search its route, function or request field with `rg -n` before reading bounded sections.
2. Start routes at `public/index.php`; handlers and some renderers are in `src/modules.php`. Auth/session/DB helpers are in `src/bootstrap.php`; shared normalization is in `src/localization.php`. Search include/require statements and every caller before modifying shared helpers.
3. Invoice payments, revisions, cashbox, branches and expenses have separate files in `src/`. Browser scripts are plain scripts in `public/assets`, not a bundled SPA. Resolve the matching asset through its PHP renderer.
4. Find tests with `rg --files tests` and `rg -n 'symbol|route' tests integration`. Tests are separate PHP processes; do not combine them with require because fixtures redefine helpers.
5. Read only the specialized skill needed for the task. Use `docs/DEVELOPMENT.md` for check commands and report paths; do not load all nine skills or full test logs.
