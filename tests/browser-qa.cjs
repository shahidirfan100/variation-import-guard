'use strict';

const assert = require('node:assert/strict');
const { mkdirSync, writeFileSync } = require('node:fs');
const { join } = require('node:path');

const avatar = Buffer.from('R0lGODlhAQABAIAAAAAAAP///yH5BAEAAAAALAAAAAABAAEAAAIBRAA7', 'base64');

function safeUrl(value) {
  try {
    const url = new URL(value);
    return url.origin + url.pathname;
  } catch {
    return String(value || '').slice(0, 200);
  }
}

async function startBrowserQA(page, base, directory) {
  const origin = new URL(base);
  assert(['127.0.0.1', 'localhost', '[::1]'].includes(origin.hostname), 'Browser QA must use a disposable loopback site');
  mkdirSync(directory, { recursive: true });
  const report = { errors: [], warnings: [], failedRequests: [], httpErrors: [], externalFixtures: [], upstreamCompatibility: [], browserCanceledRequests: [], layouts: [], performance: [], accessibility: [] };
  const requests = new Map();
  const session = await page.context().newCDPSession(page);
  session.on('Network.requestWillBeSent', ({requestId, request}) => {
    requests.set(requestId, {
      url: safeUrl(request.url),
      heartbeat: request.method === 'POST' && new URLSearchParams(request.postData || '').get('action') === 'heartbeat'
    });
  });
  session.on('Network.loadingFailed', event => {
    const request = requests.get(event.requestId);
    const failure = { url: request?.url, error: event.errorText, canceled: !!event.canceled };
    // Chrome may cancel these two core-only background requests as the test leaves a page.
    // Keep their evidence, but never excuse failed plugin requests, an HTTP error or a non-canceled failure.
    if (event.canceled && event.errorText === 'net::ERR_ABORTED' &&
        (request?.url === origin.origin + '/favicon.ico' ||
         (request?.url === origin.origin + '/wp-admin/admin-ajax.php' && request.heartbeat))) {
      report.browserCanceledRequests.push(failure);
    } else {
      report.failedRequests.push(failure);
    }
    requests.delete(event.requestId);
  });
  session.on('Network.loadingFinished', event => requests.delete(event.requestId));
  session.on('Network.responseReceived', ({ response }) => {
    if (response.status >= 400) report.httpErrors.push({ url: safeUrl(response.url), status: response.status });
  });
  function consoleIssue(level, issue) {
    // WordPress 6.x core's bundled legacy unload listener triggers this precise Chrome 155+ violation.
    // It is not a plugin error; preserve it in the report with the upstream tracking link.
    if (issue.url === origin.origin + '/wp-admin/load-scripts.php' &&
        issue.text === 'Permissions policy violation: unload is not allowed in this document.') {
      report.upstreamCompatibility.push({ ...issue, reference: 'https://core.trac.wordpress.org/ticket/62924' });
    } else {
      report[level === 'error' ? 'errors' : 'warnings'].push(issue);
    }
  }
  session.on('Log.entryAdded', ({ entry }) => {
    if (entry.level === 'error' || entry.level === 'warning') {
      consoleIssue(entry.level, { source: 'devtools:' + entry.source, text: entry.text, url: safeUrl(entry.url) });
    }
  });
  page.on('pageerror', error => report.errors.push({ source: 'uncaught', text: error.message }));
  page.on('console', message => {
    if (message.type() === 'error' || message.type() === 'warning') {
      consoleIssue(message.type(), { source: 'console', text: message.text(), url: safeUrl(message.location().url) });
    }
  });
  // A WordPress core avatar or emoji may otherwise send fixture data outside localhost.
  // Substitute only these known, decorative image assets. Every other external request fails the gate.
  await page.route('**/*', async route => {
    const request = route.request();
    const url = new URL(request.url());
    if (url.origin === origin.origin) return route.continue();
    if (request.resourceType() === 'image' &&
        (/(^|\.)gravatar\.com$/.test(url.hostname) ||
         (url.hostname === 's.w.org' && url.pathname.startsWith('/images/core/emoji/')))) {
      report.externalFixtures.push(safeUrl(request.url()));
      return route.fulfill({ status: 200, contentType: 'image/gif', body: avatar });
    }
    report.errors.push({ source: 'unexpected-external-request', url: safeUrl(request.url()) });
    return route.abort('blockedbyclient');
  });
  await session.send('Network.enable');
  await session.send('Log.enable');
  await page.context().tracing.start({ screenshots: true, snapshots: true, sources: false });

  async function inspect(selector, label) {
    await page.waitForLoadState('networkidle');
    const panel = page.locator(selector);
    await panel.waitFor({ state: 'visible' });
    const layout = await panel.evaluate(el => {
      const box = el.getBoundingClientRect();
      return { viewport: window.innerWidth, left: box.left, right: box.right, scrollWidth: el.scrollWidth, clientWidth: el.clientWidth };
    });
    report.layouts.push({ label, ...layout });
    assert(layout.left >= -1 && layout.right <= layout.viewport + 1 && layout.scrollWidth <= layout.clientWidth + 1,
      label + ' horizontal overflow: ' + JSON.stringify(layout));
    const navigation = await page.evaluate(() => {
      const entry = performance.getEntriesByType('navigation')[0];
      return entry ? { durationMs: Math.round(entry.duration), ttfbMs: Math.round(entry.responseStart), resources: performance.getEntriesByType('resource').length } : null;
    });
    report.performance.push({ label, ...navigation });
    await page.addScriptTag({ path: require.resolve('axe-core/axe.min.js') });
    const result = await page.evaluate(async root => {
      const results = await window.axe.run(root, { runOnly: { type: 'tag', values: ['wcag2a', 'wcag2aa', 'wcag21a', 'wcag21aa'] } });
      return results.violations.map(item => ({ id: item.id, impact: item.impact, nodes: item.nodes.map(node => node.target) }));
    }, selector);
    report.accessibility.push({ label, violations: result });
    await panel.screenshot({ path: join(directory, label + '.png'), animations: 'disabled' });
    assert.deepEqual(result.filter(item => ['serious', 'critical'].includes(item.impact)), [], label + ' serious WCAG accessibility violations');
  }

  async function finish(failed = false) {
    const gateFailed = report.errors.length || report.failedRequests.length || report.httpErrors.length;
    if (failed || gateFailed) {
      await page.screenshot({ path: join(directory, 'failure.png'), fullPage: true }).catch(() => {});
    }
    await page.context().tracing.stop({ path: join(directory, 'trace.zip') });
    writeFileSync(join(directory, 'browser-qa.json'), JSON.stringify(report, null, 2));
    assert.deepEqual({ errors: report.errors, failedRequests: report.failedRequests, httpErrors: report.httpErrors },
      { errors: [], failedRequests: [], httpErrors: [] }, 'Browser console or network gate failed; see browser-qa.json');
    console.log('Browser QA checked %d layouts and recorded %d warnings, %d fixture substitutions, %d upstream compatibility notices and %d canceled core background requests.', report.layouts.length, report.warnings.length, report.externalFixtures.length, report.upstreamCompatibility.length, report.browserCanceledRequests.length);
  }

  return { inspect, finish };
}

module.exports = { startBrowserQA };
