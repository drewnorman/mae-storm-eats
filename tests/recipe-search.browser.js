// Playwright CLI evaluates this file as a function expression without a semicolon.
// prettier-ignore
async (page) => {
  const origin = "https://recipe-search.test";
  const html = `<!doctype html>
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Recipes – Mae Storm Eats</title>
    <form action="/" data-recipe-filters data-recipe-ajax-endpoint="${origin}/api">
      <label for="recipe-search">Search recipes</label>
      <input id="recipe-search" type="search" name="s">
      <button type="submit">Search</button>
    </form>
    <div data-recipe-results data-recipe-page="1" data-recipe-pages="1"></div>
    <nav data-recipe-pagination hidden><a data-recipe-next-page href="/?paged=2">More</a></nav>
    <p data-recipe-loading-status></p>
    <button data-recipe-loading-retry hidden>Retry</button>
    <script src="/app.js"></script>`;
  let releaseFirstResponse;
  const firstResponse = new Promise((resolve) => {
    releaseFirstResponse = resolve;
  });
  const isRecipeRequest = (request) =>
    new URL(request.url()).pathname === "/api";
  const check = (condition, message) => {
    if (!condition) throw new Error(message);
  };

  await page.route(`${origin}/`, (route) =>
    route.fulfill({ contentType: "text/html; charset=utf-8", body: html }),
  );
  await page.route(`${origin}/app.js`, (route) =>
    route.fulfill({
      contentType: "text/javascript",
      path: "themes/mae-storm-eats/assets/dist/app.js",
    }),
  );
  await page.route(`${origin}/api?*`, async (route) => {
    if (new URL(route.request().url()).searchParams.get("s") === "chicken") {
      await firstResponse;
    }
    await route.fulfill({
      json: {
        html: '<article class="recipe-card">Fixture result</article>',
        page: 1,
        pages: 1,
        total: 1,
      },
    });
  });

  try {
    await page.clock.install({ time: new Date("2026-01-01T00:00:00Z") });
    await page.clock.pauseAt(new Date("2026-01-01T01:00:00Z"));
    await page.goto(`${origin}/`);
    await page.evaluate(() => {
      // Observe requests and cancellation before network routing can introduce a delay.
      const fetch = window.fetch.bind(window);
      window.recipeSearchSignals = [];
      window.fetch = (url, options) => {
        window.recipeSearchSignals.push(options?.signal);
        return fetch(url, options);
      };
    });
    const search = page.getByRole("searchbox", { name: "Search recipes" });
    const advanceDebounce = () => page.clock.runFor(350);

    await search.pressSequentially("chicken ");
    const [firstRequest] = await Promise.all([
      page.waitForRequest(isRecipeRequest),
      advanceDebounce(),
    ]);
    const caret = await search.evaluate((input) => input.selectionStart);
    check(
      (await search.inputValue()) === "chicken " && caret === 8,
      "Debounce removed the space or moved the caret",
    );

    await search.press("Space");
    await advanceDebounce();
    const activeRequest = await page.evaluate(() => {
      const signals = window.recipeSearchSignals;
      return signals.length === 1 && signals[0]?.aborted === false;
    });
    check(
      new URL(firstRequest.url()).searchParams.get("s") === "chicken" &&
        activeRequest,
      "Whitespace canceled or restarted the active search",
    );

    await search.press("Backspace");
    await search.pressSequentially("soup");
    const [nextRequest] = await Promise.all([
      page.waitForRequest(isRecipeRequest),
      advanceDebounce(),
    ]);
    check(
      new URL(nextRequest.url()).searchParams.get("s") === "chicken soup",
      "The REST query lost the space between words",
    );

    return "Recipe search browser checks passed";
  } finally {
    releaseFirstResponse();
    await page.unrouteAll({ behavior: "wait" });
  }
}
