'use strict';

const assert = require('node:assert/strict');
const { join } = require('node:path');
const { chromium } = require('playwright-core');
const { startBrowserQA } = require('./browser-qa.cjs');

async function main() {
  const base = process.env.VIG_TEST_ORIGIN;
  const plugin = '/wp-admin/tools.php?page=variation-import-guard';
  const browser = await chromium.launch({ channel: 'chrome', args: ['--disable-background-networking'] });
  const page = await browser.newPage({ viewport: { width: 1440, height: 900 }, reducedMotion: 'reduce' });
  const qa = await startBrowserQA(page, base, join(process.env.RUNNER_TEMP, 'vig-browser-evidence'));
  let failed = true;
  async function inspect(name) {
    for (const width of [1440, 1024, 768, 390, 320]) {
      await page.setViewportSize({ width, height: 900 });
      await qa.inspect('.vig-wrap', name + '-' + width);
    }
  }
  try {
    await page.goto(base + '/wp-login.php?redirect_to=' + encodeURIComponent(base + plugin));
    await page.locator('#user_login').fill('demo-admin');
    await page.locator('#user_pass').fill(process.env.VIG_TEST_PASSWORD);
    await page.locator('#wp-submit').click();
    await page.waitForLoadState('networkidle');
    assert((await page.context().cookies(base)).some(cookie => cookie.name.startsWith('wordpress_logged_in_')));
    if (page.url() !== base + plugin) await page.goto(base + plugin);
    await page.getByRole('heading', { name: 'Choose a CSV file' }).waitFor();
    await inspect('upload');
    const input = page.getByLabel('CSV file (up to 8 MB)');
    await input.focus();
    assert.equal(await input.evaluate(el => el.matches(':focus')), true);
    await input.setInputFiles({
      name: 'fixture.csv', mimeType: 'text/csv',
      buffer: Buffer.from('Type,SKU,Parent,Regular price,Stock,Attribute 1 name,Attribute 1 value(s),Name\nvariation,QA-BLUE,QA-TEE,19.95,4,Color,Blue,Fixture child\nvariable,QA-TEE,,,,Color,"Blue, Red",Fixture parent\n')
    });
    await page.getByRole('button', { name: 'Continue to column mapping' }).click();
    await page.getByRole('heading', { name: 'Confirm the columns' }).waitFor();
    assert.equal(await page.locator('#vig-map-type').inputValue(), '0');
    assert.equal(await page.locator('#vig-map-sku').inputValue(), '1');
    assert.equal(await page.locator('#vig-map-parent').inputValue(), '2');
    await inspect('mapping');
    await page.getByRole('checkbox', { name: 'Compare SKUs and parent products with this store (read-only)' }).check();
    await page.getByRole('button', { name: 'Run preflight' }).click();
    await page.getByRole('heading', { name: 'Preflight results' }).waitFor();
    assert((await page.locator('.vig-wrap').innerText()).includes('parent_after_variation'));
    await inspect('result');
    // The actual attachment bytes and importer are independently checked by wordpress-smoke.py.
    // APIRequestContext avoids Chrome aborting a navigation intentionally converted to a download.
    for (const [name, expected] of [['Download corrected CSV', 'QA-TEE'], ['Download row report', 'parent_after_variation']]) {
      const href = await page.getByRole('link', { name }).getAttribute('href');
      const response = await page.request.get(href);
      assert.equal(response.status(), 200);
      assert.match(response.headers()['content-type'], /text\/csv/i);
      assert((await response.text()).includes(expected));
    }
    await page.goto(base + '/');
    await page.waitForLoadState('networkidle');
    assert.equal(await page.locator('#variation-import-guard-admin-css').count(), 0);
    // A deliberate invalid-nonce test uses a separate API channel so a correct 403 is not a browser regression.
    const badNonce = await page.request.post(base + '/wp-admin/admin-post.php', {
      form: { action: 'variation_import_guard_stage', variation_import_guard_nonce: 'invalid-fixture-nonce' }
    });
    assert.equal(badNonce.status(), 403);
    failed = false;
  } catch (error) {
    console.error('Browser workflow failed:', error);
    throw error;
  } finally {
    try { await qa.finish(failed); } finally { await browser.close(); }
  }
}
main().catch(error => { console.error(error); process.exitCode = 1; });
