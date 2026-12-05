# Tests

This directory contains direct PHP and TypeScript tests. Executable integration
and smoke-test entrypoints live in `scripts/test`.

`just check` runs strict static and application checks. `just test-dev-boot`
bootstraps a clean Podman stack twice and verifies WordPress, the local
administrator, the plugin, the theme, Timber, assets, and HTTP rendering.
`just test-artifact` verifies complete, byte-reproducible release archives.

Run the live-search regression from the repository root with Playwright CLI.
The browser serves the built theme bundle and a fixture without WordPress.

```sh
corepack yarn build:js
playwright-cli -s=recipe-search open --browser=chrome --mobile
playwright-cli -s=recipe-search run-code --filename tests/recipe-search.browser.js
playwright-cli -s=recipe-search close
```
