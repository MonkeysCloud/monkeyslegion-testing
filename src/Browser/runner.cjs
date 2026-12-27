'use strict';

const { readFileSync } = require('node:fs');
const { createRequire } = require('node:module');
const { resolve } = require('node:path');

async function run() {
  const { baseUrl, timeout, steps } = JSON.parse(readFileSync(0, 'utf8'));
  const origin = new URL(baseUrl).origin;
  let chromium;
  try {
    ({ chromium } = createRequire(resolve(process.cwd(), 'package.json'))('playwright'));
  } catch {
    return 'dependency';
  }

  let browser;
  let context;
  let index = -1;
  try {
    browser = await chromium.launch({ timeout });
    context = await browser.newContext();
    const page = await context.newPage();
    page.setDefaultTimeout(timeout);
    page.setDefaultNavigationTimeout(timeout);
    for (const [action, argument, value] of steps) {
      index++;
      switch (action) {
        case 'visit': {
          const url = new URL(argument, origin);
          if (url.origin !== origin) throw new Error();
          const response = await page.goto(url.href, { waitUntil: 'domcontentloaded' });
          // Same-document fragment navigation succeeds without an HTTP response.
          if (response !== null && !response.ok()) throw new Error();
          break;
        }
        case 'click': await page.locator(argument).click(); break;
        case 'fill': await page.locator(argument).fill(value); break;
        case 'see': await page.getByText(argument, { exact: true }).filter({ visible: true }).first().waitFor(); break;
        case 'visible': await page.locator(argument).waitFor({ state: 'visible' }); break;
        default: throw new Error();
      }
    }
    return 'ok';
  } catch {
    return index < 0 ? 'launch' : `step:${index}`;
  } finally {
    try {
      // Closing the browser also tears down its isolated context and pages.
      await browser?.close();
    } catch {
      // Do not print Playwright errors: they may contain selectors and test data.
    }
  }
}

run().then(result => process.stdout.write(`${result}\n`), () => {
  process.stdout.write('invalid\n');
});
// Use Playwright's process signal handlers to reap Chromium on cancellation.
process.once('SIGTERM', () => { process.exitCode = 1; });
