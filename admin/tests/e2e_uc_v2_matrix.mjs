import { createRequire } from 'module';
import fs from 'fs';
import path from 'path';

const require = createRequire(import.meta.url);
const { chromium } = require('F:\\Proyectos\\FLUS\\flus-web-app-13a3\\node_modules\\playwright');

const BASE_URL = process.env.FLUS_ADMIN_E2E_URL || 'http://127.0.0.1:48251/admin';
const ADMIN_USER = process.env.FLUS_ADMIN_E2E_USER || 'admin_v2_qa';
const ADMIN_PASS = process.env.FLUS_ADMIN_E2E_PASS || 'V2QaSynth!2026';
const OUT_DIR = path.resolve(process.env.FLUS_E2E_OUT || 'F:\\Proyectos\\FLUS\\flus-admin-uc-v2\\docs\\update-center\\evidence-v2\\matrix-7vp');
const JSON_OUT = process.env.FLUS_E2E_JSON || 'F:\\Proyectos\\FLUS\\flus-admin-uc-v2\\docs\\update-center\\evidence-v2\\matrix_7vp_results.json';
fs.mkdirSync(OUT_DIR, { recursive: true });

const VIEWPORTS = [
  { name: '1920x1080', width: 1920, height: 1080 },
  { name: '1366x768', width: 1366, height: 768 },
  { name: '1280x720', width: 1280, height: 720 },
  { name: '1024x768', width: 1024, height: 768 },
  { name: '768x1024', width: 768, height: 1024 },
  { name: '390x844', width: 390, height: 844 },
  { name: '360x800', width: 360, height: 800 },
];

const results = {
  timestamp_utc: new Date().toISOString(),
  base_url: BASE_URL,
  ui_flows: {},
  viewports: {},
  console_errors: [],
  page_errors: [],
  failed_local_requests: [],
  dialogs_seen: [],
  php_error_hits: [],
  ok: false,
};

async function main() {
  const candidates = [
    'C:\\Users\\Francisco\\AppData\\Local\\ms-playwright\\chromium_headless_shell-1260\\chrome-headless-shell-win64\\chrome-headless-shell.exe',
    'C:\\Users\\Francisco\\AppData\\Local\\ms-playwright\\chromium-1260\\chrome-win64\\chrome.exe',
  ];
  const executablePath = candidates.find((p) => fs.existsSync(p));
  const browser = await chromium.launch({ headless: true, ...(executablePath ? { executablePath } : {}) });
  const origin = new URL(BASE_URL).origin;

  try {
    const ctx = await browser.newContext({ viewport: { width: 1366, height: 768 } });
    const page = await ctx.newPage();
    page.on('dialog', async (d) => { results.dialogs_seen.push(d.type() + ':' + d.message()); await d.dismiss(); });
    page.on('console', (m) => { if (m.type() === 'error' && m.text().includes(origin)) results.console_errors.push(m.text()); });
    page.on('pageerror', (e) => results.page_errors.push(String(e)));
    page.on('response', (r) => { if (r.status() >= 400 && r.url().startsWith(origin)) results.failed_local_requests.push({ status: r.status(), url: r.url() }); });

    // 1. Login
    await page.goto(`${BASE_URL}/login.php`, { waitUntil: 'networkidle' });
    await page.fill('input[name="login"]', ADMIN_USER);
    await page.fill('input[name="password"]', ADMIN_PASS);
    await Promise.all([
      page.waitForURL((u) => !u.pathname.endsWith('/login.php'), { timeout: 15000 }),
      page.click('button[type="submit"]'),
    ]);
    await page.waitForLoadState('networkidle').catch(() => {});
    results.ui_flows.login_ok = true;

    // 2. Real UI mutations (create update job -> verify in Historial -> cancel via custom modal; withdraw -> republish)
    if (process.env.FLUS_SKIP_MUTATIONS !== '1') {
      await page.goto(`${BASE_URL}/updates.php?tab=instalaciones`, { waitUntil: 'networkidle' });
      const targetBtn = page.locator('[data-uc-open-update]:not([disabled])').first();
      const targetUid = await targetBtn.getAttribute('data-inst-uid');
      await targetBtn.click();
      await page.waitForTimeout(150);
      await page.locator('#ucUpdateModal button[type="submit"]').click();
      await page.waitForLoadState('networkidle').catch(() => {});
      const flashAfterCreate = await page.locator('.alert').first().innerText().catch(() => '');
      results.ui_flows.create_job_via_modal = { target_uid: targetUid, flash: flashAfterCreate.trim() };

      // Go to Historial & cancel it using custom confirmation modal (zero native confirm!)
      await page.goto(`${BASE_URL}/updates.php?tab=historial`, { waitUntil: 'networkidle' });
      const cancelBtn = page.locator('form:has(input[value="cancel_job"]) button[type="submit"]').first();
      const hasCancel = (await cancelBtn.count()) > 0;
      if (hasCancel) {
        await cancelBtn.click();
        await page.waitForTimeout(150);
        await page.click('#ucConfirmYes');
        await page.waitForLoadState('networkidle').catch(() => {});
        const flashAfterCancel = await page.locator('.alert').first().innerText().catch(() => '');
        results.ui_flows.cancel_job_via_confirm_modal = { ok: true, flash: flashAfterCancel.trim() };
      } else {
        results.ui_flows.cancel_job_via_confirm_modal = { ok: false };
      }

      // Withdraw & republish release via UI buttons
      await page.goto(`${BASE_URL}/updates.php?tab=versiones`, { waitUntil: 'networkidle' });
      const wdBtn = page.locator('form:has(input[value="withdraw_release"]) button[type="submit"]').first();
      if ((await wdBtn.count()) > 0) {
        await wdBtn.click();
        await page.waitForTimeout(150);
        await page.click('#ucConfirmYes');
        await page.waitForLoadState('networkidle').catch(() => {});
        await page.goto(`${BASE_URL}/updates.php?tab=versiones`, { waitUntil: 'networkidle' });
        const repBtn = page.locator('form:has(input[value="republish_release"]) button[type="submit"]').first();
        const sawRepublish = (await repBtn.count()) > 0;
        if (sawRepublish) {
          await repBtn.click();
          await page.waitForLoadState('networkidle').catch(() => {});
        }
        results.ui_flows.withdraw_and_republish = { ok: sawRepublish };
      }
    }

    // 3. 7-Viewport × 2-Theme Matrix on updates.php
    await page.goto(`${BASE_URL}/updates.php?tab=instalaciones`, { waitUntil: 'networkidle' });
    const bodyText = await page.evaluate(() => document.body.innerText);
    for (const pat of ['Fatal error', 'Parse error', 'Uncaught Error', 'Warning:', 'Deprecated:']) {
      if (bodyText.includes(pat)) results.php_error_hits.push(pat);
    }

    for (const vp of VIEWPORTS) {
      await page.setViewportSize({ width: vp.width, height: vp.height });
      await page.waitForTimeout(120);
      results.viewports[vp.name] = {};
      for (const theme of ['dark', 'light']) {
        await page.evaluate((t) => {
          document.documentElement.setAttribute('data-theme', t);
          try { localStorage.setItem('flus_admin_theme', t); } catch (_e) {}
        }, theme);
        await page.waitForTimeout(100);
        const info = await page.evaluate(() => ({
          scrollWidth: document.documentElement.scrollWidth,
          clientWidth: document.documentElement.clientWidth,
          overflowPx: Math.max(0, document.documentElement.scrollWidth - document.documentElement.clientWidth),
          theme: document.documentElement.getAttribute('data-theme'),
        }));
        results.viewports[vp.name][theme] = info;
        // Save key screenshots (avoid bloated 14-file spam, keep crisp coverage across desktop/tablet/mobile/themes)
        if (['1920x1080', '1366x768', '768x1024', '390x844', '360x800'].includes(vp.name)) {
          await page.screenshot({ path: path.join(OUT_DIR, `uc_${vp.name}_${theme}.png`), fullPage: true });
        }
      }
    }

    await ctx.close();
    const allVpOk = VIEWPORTS.every((vp) =>
      results.viewports[vp.name]?.dark?.overflowPx <= 2 &&
      results.viewports[vp.name]?.light?.overflowPx <= 2
    );
    results.ok = (
      results.console_errors.length === 0 &&
      results.page_errors.length === 0 &&
      results.failed_local_requests.length === 0 &&
      results.dialogs_seen.length === 0 &&
      results.php_error_hits.length === 0 &&
      allVpOk &&
      (process.env.FLUS_SKIP_MUTATIONS === '1' || (
        results.ui_flows.cancel_job_via_confirm_modal?.ok === true &&
        results.ui_flows.withdraw_and_republish?.ok === true
      ))
    );
  } finally {
    await browser.close();
  }

  fs.writeFileSync(JSON_OUT, JSON.stringify(results, null, 2));
  console.log(JSON.stringify(results, null, 2));
  process.exit(results.ok ? 0 : 1);
}

main().catch((e) => { console.error(e); process.exit(2); });
