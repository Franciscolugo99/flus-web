import { createRequire } from 'module';
import fs from 'fs';
import path from 'path';

const require = createRequire(import.meta.url);
const { chromium } = require('F:\\Proyectos\\FLUS\\flus-web-app-13a3\\node_modules\\playwright');

const BASE_URL = process.env.FLUS_ADMIN_E2E_URL || 'http://127.0.0.1:48250/admin';
const ADMIN_USER = process.env.FLUS_ADMIN_E2E_USER || 'admin_v2_qa';
const ADMIN_PASS = process.env.FLUS_ADMIN_E2E_PASS || 'V2QaSynth!2026';
const OUT_DIR = path.resolve('F:\\Proyectos\\FLUS\\flus-admin-uc-v2\\docs\\update-center\\evidence-v2\\screenshots');
fs.mkdirSync(OUT_DIR, { recursive: true });

const results = {
  timestamp_utc: new Date().toISOString(),
  pages: {},
  updates_checks: {},
  mobile_checks: {},
  theme_checks: {},
  dialogs_seen: [],
  console_errors: [],
  page_errors: [],
  failed_local_requests: [],
  external_warnings: [],
  php_error_hits: [],
  ok: false,
};

function checkPhpErrors(name, text) {
  for (const pat of ['Fatal error', 'Parse error', 'Uncaught Error', 'Uncaught Exception', 'Warning:', 'Deprecated:', 'Notice:']) {
    if (text.includes(pat)) results.php_error_hits.push({ page: name, pattern: pat });
  }
}

async function overflowInfo(page) {
  return page.evaluate(() => ({
    scrollWidth: document.documentElement.scrollWidth,
    clientWidth: document.documentElement.clientWidth,
    overflowPx: Math.max(0, document.documentElement.scrollWidth - document.documentElement.clientWidth),
    bodyBg: getComputedStyle(document.body).backgroundColor,
    bodyColor: getComputedStyle(document.body).color,
    theme: document.documentElement.getAttribute('data-theme') || 'dark',
  }));
}

async function main() {
  const candidates = [
    'C:\\Users\\Francisco\\AppData\\Local\\ms-playwright\\chromium_headless_shell-1260\\chrome-headless-shell-win64\\chrome-headless-shell.exe',
    'C:\\Users\\Francisco\\AppData\\Local\\ms-playwright\\chromium-1260\\chrome-win64\\chrome.exe',
  ];
  const executablePath = candidates.find((p) => fs.existsSync(p));
  const browser = await chromium.launch({ headless: true, ...(executablePath ? { executablePath } : {}) });

  try {
    const ctx = await browser.newContext({ viewport: { width: 1366, height: 900 } });
    const page = await ctx.newPage();
    page.on('dialog', async (d) => {
      results.dialogs_seen.push({ type: d.type(), message: d.message() });
      await d.dismiss();
    });
    page.on('console', (m) => {
      if (m.type() === 'error') {
        const t = m.text();
        if (t.includes('127.0.0.1:48250')) results.console_errors.push(t);
        else results.external_warnings.push(t);
      }
    });
    page.on('pageerror', (e) => results.page_errors.push(String(e)));
    page.on('response', (r) => {
      if (r.status() >= 400) {
        if (r.url().startsWith('http://127.0.0.1:48250')) {
          results.failed_local_requests.push({ status: r.status(), url: r.url() });
        } else {
          results.external_warnings.push(`HTTP ${r.status()} ${r.url()}`);
        }
      }
    });

    // Login
    const rLogin = await page.goto(`${BASE_URL}/login.php`, { waitUntil: 'networkidle' });
    results.pages.login = { http: rLogin?.status(), overflow: await overflowInfo(page) };
    await page.screenshot({ path: path.join(OUT_DIR, '01_login_desktop.png'), fullPage: true });
    await page.fill('input[name="login"]', ADMIN_USER);
    await page.fill('input[name="password"]', ADMIN_PASS);
    await Promise.all([
      page.waitForURL((u) => !u.pathname.endsWith('/login.php'), { timeout: 15000 }),
      page.click('button[type="submit"]'),
    ]);
    await page.waitForLoadState('networkidle').catch(() => {});

    // Standard Admin pages
    for (const p of [
      { k: 'dashboard', u: '/index.php', shot: '02_dashboard_desktop.png' },
      { k: 'clients', u: '/clients.php', shot: '03_clients_desktop.png' },
      { k: 'licenses', u: '/licenses.php', shot: '04_licenses_desktop.png' },
      { k: 'cloud_sync', u: '/cloud-sync.php', shot: '05_cloud_sync_desktop.png' },
      { k: 'web_instances', u: '/web-instances.php' },
    ]) {
      const r = await page.goto(`${BASE_URL}${p.u}`, { waitUntil: 'networkidle', timeout: 15000 }).catch(() => null);
      checkPhpErrors(p.k, await page.evaluate(() => document.body.innerText));
      results.pages[p.k] = {
        http: r?.status() ?? null,
        overflow: await overflowInfo(page),
        has_updates_nav: (await page.locator('a[href*="updates.php"]').count()) > 0,
        has_cloud_nav: (await page.locator('a[href*="cloud-sync.php"]').count()) > 0,
      };
      if (p.shot) await page.screenshot({ path: path.join(OUT_DIR, p.shot), fullPage: true });
    }

    // Update Center (all 5 tabs)
    const rU = await page.goto(`${BASE_URL}/updates.php`, { waitUntil: 'networkidle', timeout: 15000 });
    checkPhpErrors('updates', await page.evaluate(() => document.body.innerText));
    results.updates_checks.http = rU?.status() ?? null;
    results.updates_checks.resumen_overflow = await overflowInfo(page);
    await page.screenshot({ path: path.join(OUT_DIR, '06_updates_resumen_dark.png'), fullPage: true });

    // Tab: instalaciones
    await page.click('[data-uc-tab="instalaciones"]');
    await page.waitForTimeout(200);
    const instTxt = await page.locator('[data-uc-panel="instalaciones"]').innerText();
    results.updates_checks.has_nrkiosco_uid = instTxt.includes('nrkiosco_web_01');
    results.updates_checks.has_rc2 = instTxt.includes('1.4.0-rc.2');
    results.updates_checks.has_141 = instTxt.includes('1.4.1');
    results.updates_checks.instalaciones_overflow = await overflowInfo(page);
    await page.screenshot({ path: path.join(OUT_DIR, '07_updates_instalaciones_dark.png'), fullPage: true });

    // Redesigned Update Modal on nrkiosco_web_01 (legacy agent -> preserve_open_cash disabled!)
    await page.locator('[data-uc-open-update][data-inst-uid="nrkiosco_web_01"]').click();
    await page.waitForTimeout(200);
    results.updates_checks.modal_legacy = {
      open: (await page.locator('#ucUpdateModal.is-open').count()) === 1,
      preserve_disabled: await page.locator('#ucModalPreserveCash').isDisabled(),
      schedule_hidden_by_default: !(await page.locator('#ucScheduleWrap').isVisible()),
    };
    await page.screenshot({ path: path.join(OUT_DIR, '08_modal_update_nrkiosco_dark.png'), fullPage: false });
    // Choose "Programar actualización" -> datetime-local appears
    await page.click('input[name="schedule_mode"][value="scheduled"]');
    await page.waitForTimeout(100);
    results.updates_checks.modal_schedule_revealed = await page.locator('#ucScheduleWrap').isVisible();
    await page.locator('#ucUpdateModal [data-uc-close-modal]').first().click();
    await page.waitForTimeout(150);

    // Light theme check on instalaciones + modal
    await page.click('#ucThemeToggle');
    await page.waitForTimeout(200);
    results.theme_checks.light = await overflowInfo(page);
    await page.screenshot({ path: path.join(OUT_DIR, '09_updates_instalaciones_light.png'), fullPage: true });
    await page.click('#ucThemeToggle');
    await page.waitForTimeout(150);

    // Tab: versiones
    await page.click('[data-uc-tab="versiones"]');
    await page.waitForTimeout(200);
    const verTxt = await page.locator('[data-uc-panel="versiones"]').innerText();
    results.updates_checks.versiones_has_withdraw = verTxt.includes('Retirar');
    results.updates_checks.versiones_overflow = await overflowInfo(page);
    await page.screenshot({ path: path.join(OUT_DIR, '10_updates_versiones_dark.png'), fullPage: true });

    // Tab: masivas + quick select outdated
    await page.click('[data-uc-tab="masivas"]');
    await page.waitForTimeout(200);
    await page.click('[data-uc-bulk-select="outdated"]');
    await page.waitForTimeout(100);
    results.updates_checks.bulk_outdated_checked = await page.locator('.uc-bulk-item input[type="checkbox"]:checked').count();
    results.updates_checks.masivas_overflow = await overflowInfo(page);
    await page.screenshot({ path: path.join(OUT_DIR, '11_updates_masivas_dark.png'), fullPage: true });

    // Tab: historial + 12-stage timeline modal
    await page.click('[data-uc-tab="historial"]');
    await page.waitForTimeout(200);
    results.updates_checks.historial_overflow = await overflowInfo(page);
    await page.locator('[data-uc-open-timeline]').first().click();
    await page.waitForTimeout(200);
    results.updates_checks.timeline_stages_count = await page.locator('#ucStagesGrid .uc-stage').count();
    await page.screenshot({ path: path.join(OUT_DIR, '12_updates_timeline_12stages_dark.png'), fullPage: false });
    await page.locator('#ucTimelineModal [data-uc-close-modal]').first().click();
    await page.waitForTimeout(150);

    // Mobile 390x844
    await page.setViewportSize({ width: 390, height: 844 });
    await page.click('[data-uc-tab="instalaciones"]');
    await page.waitForTimeout(250);
    results.mobile_checks.updates_dark = await overflowInfo(page);
    await page.screenshot({ path: path.join(OUT_DIR, '13_updates_mobile_dark.png'), fullPage: true });

    await page.click('#ucThemeToggle');
    await page.waitForTimeout(200);
    results.mobile_checks.updates_light = await overflowInfo(page);
    await page.screenshot({ path: path.join(OUT_DIR, '14_updates_mobile_light.png'), fullPage: true });

    await page.click('.mobile-nav-toggle');
    await page.waitForTimeout(250);
    results.mobile_checks.drawer = {
      updates_visible: await page.locator('#adminSidebar a[href*="updates.php"]').isVisible(),
      cloud_visible: await page.locator('#adminSidebar a[href*="cloud-sync.php"]').isVisible(),
    };
    await page.screenshot({ path: path.join(OUT_DIR, '15_mobile_drawer.png'), fullPage: false });

    await ctx.close();

    const noOv = (o) => o && o.overflowPx <= 2;
    results.ok = (
      results.failed_local_requests.length === 0 &&
      results.console_errors.length === 0 &&
      results.page_errors.length === 0 &&
      results.php_error_hits.length === 0 &&
      results.dialogs_seen.length === 0 &&
      results.updates_checks.has_nrkiosco_uid === true &&
      results.updates_checks.modal_legacy?.open === true &&
      results.updates_checks.modal_legacy?.preserve_disabled === true &&
      results.updates_checks.modal_schedule_revealed === true &&
      results.updates_checks.versiones_has_withdraw === true &&
      results.updates_checks.bulk_outdated_checked >= 1 &&
      results.updates_checks.timeline_stages_count === 12 &&
      results.mobile_checks.drawer?.updates_visible === true &&
      results.mobile_checks.drawer?.cloud_visible === true &&
      noOv(results.updates_checks.resumen_overflow) &&
      noOv(results.updates_checks.instalaciones_overflow) &&
      noOv(results.updates_checks.versiones_overflow) &&
      noOv(results.updates_checks.masivas_overflow) &&
      noOv(results.updates_checks.historial_overflow) &&
      noOv(results.mobile_checks.updates_dark) &&
      noOv(results.mobile_checks.updates_light)
    );
  } finally {
    await browser.close();
  }

  fs.writeFileSync('F:\\Proyectos\\FLUS\\flus-admin-uc-v2\\docs\\update-center\\evidence-v2\\playwright_v2_results.json', JSON.stringify(results, null, 2));
  console.log(JSON.stringify(results, null, 2));
  process.exit(results.ok ? 0 : 1);
}

main().catch((e) => { console.error(e); process.exit(2); });
