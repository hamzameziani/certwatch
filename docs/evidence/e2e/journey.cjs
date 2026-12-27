/* eslint-disable no-console */
// CertWatch real-browser journey (one-off manual evidence run, not part of CI).
// Requires: app served at http://127.0.0.1:8000, PostgreSQL, Redis, Mailpit SMTP/API,
// a running Redis queue worker, and outbound TCP 443 to example.com for a real TLS check.
const { chromium } = require('playwright');
const fs = require('fs');
const path = require('path');

const BASE = 'http://127.0.0.1:8000';
const MAILPIT = 'http://127.0.0.1:8025';
const OUT = process.argv[2];
if (!OUT) {
    console.error('Usage: node journey.js <output-dir>');
    process.exit(2);
}
fs.mkdirSync(OUT, { recursive: true });

const stamp = Date.now().toString(36);
const owner = { name: 'E2E Owner', email: `e2e-owner-${stamp}@example.test`, password: 'CertWatch-E2E-pass-123!' };
const second = { name: 'E2E Second', email: `e2e-second-${stamp}@example.test`, password: 'CertWatch-E2E-pass-123!' };
const results = { started_at: new Date().toISOString(), base_url: BASE, steps: [], screenshots: [], responsive: [], keyboard: {}, errors: [] };
let browser;

function log(step, detail) {
    results.steps.push({ step, detail, at: new Date().toISOString() });
    console.log(`[step] ${step}: ${typeof detail === 'string' ? detail : JSON.stringify(detail)}`);
}

async function shot(page, name, fullPage = true) {
    const file = path.join(OUT, name);
    await page.screenshot({ path: file, fullPage });
    results.screenshots.push(path.basename(file));
}

async function mailpitList(to) {
    const res = await fetch(`${MAILPIT}/api/v1/messages?limit=300`);
    const data = await res.json();
    return (data.messages || []).filter((m) => (m.To || []).some((t) => t.Address.toLowerCase() === to.toLowerCase()));
}

async function mailpitMessage(id) {
    return (await fetch(`${MAILPIT}/api/v1/message/${id}`)).json();
}

async function waitForMail(to, subjectPart, timeoutMs = 40000, excludeIds = []) {
    const start = Date.now();
    while (Date.now() - start < timeoutMs) {
        const messages = await mailpitList(to);
        const match = messages.find((m) => m.Subject.includes(subjectPart) && !excludeIds.includes(m.ID));
        if (match) {
            return { summary: match, detail: await mailpitMessage(match.ID) };
        }
        await new Promise((r) => setTimeout(r, 1000));
    }
    throw new Error(`Timed out waiting for mail to ${to} containing "${subjectPart}"`);
}

async function registerAndVerify(context, user) {
    const page = await context.newPage();
    page.setDefaultTimeout(20000);
    await page.goto(`${BASE}/register`, { waitUntil: 'domcontentloaded' });
    await page.fill('input[name="name"]', user.name);
    await page.fill('input[name="email"]', user.email);
    await page.fill('input[name="password"]', user.password);
    await page.fill('input[name="password_confirmation"]', user.password);
    await page.click('button[data-test="register-user-button"]');
    await page.waitForURL('**/email/verify', { timeout: 20000 });
    log('register', `${user.email} registered and redirected to email verification`);

    const mail = await waitForMail(user.email, 'Verify', 30000);
    const html = mail.detail.HTML || '';
    const text = mail.detail.Text || '';
    const hrefMatch = html.match(/href="([^"]*\/email\/verify\/[^"]+)"/) || html.match(/href='([^']*\/email\/verify\/[^']+)'/);
    let verifyUrl;
    if (hrefMatch) {
        verifyUrl = hrefMatch[1].replace(/&amp;/g, '&').replace(/&amp;/g, '&');
    } else {
        const plain = text.match(/https?:\/\/[^\s]+\/email\/verify\/[^\s]+/);
        if (!plain) throw new Error('No verification link found in email');
        verifyUrl = plain[0];
    }
    log('verification_email', { subject: mail.summary.Subject, to: mail.summary.To[0].Address, url_host: new URL(verifyUrl).host });
    await page.goto(verifyUrl, { waitUntil: 'domcontentloaded' });
    await page.waitForURL('**/dashboard', { timeout: 20000 });
    log('verify_email', 'email verified via Mailpit-captured link and redirected to dashboard');
    return page;
}

async function statusLabel(page) {
    return (await page.locator('h2.text-lg').first().innerText()).trim();
}

async function checkNowAndWait(page, expectedLabels, timeoutMs = 60000) {
    await page.click('button:has-text("Check now")');
    await page.waitForSelector('text=Check queued', { timeout: 15000 }).catch(() => {});
    const feedback = await page.locator('[aria-live="polite"]').innerText().catch(() => '');
    const start = Date.now();
    while (Date.now() - start < timeoutMs) {
        await page.waitForTimeout(1500);
        await page.reload({ waitUntil: 'domcontentloaded' });
        const label = await statusLabel(page);
        const activeRun = await page.locator('text=A check is running, text=A check is queued').count().catch(() => 0);
        if (expectedLabels.includes(label) && activeRun === 0) {
            return { label, feedback, waited_ms: Date.now() - start };
        }
    }
    throw new Error(`Check did not complete with one of ${expectedLabels.join(', ')} within ${timeoutMs}ms (last label: ${await statusLabel(page)})`);
}

(async () => {
    browser = await chromium.launch({ headless: true });

    try {
        // ---------- Owner journey ----------
        const ownerCtx = await browser.newContext({ viewport: { width: 1280, height: 900 } });
        const page = await registerAndVerify(ownerCtx, owner);
        await shot(page, '01-dashboard-empty-1280.png');
        const emptyDash = await page.locator('body').innerText();
        log('dashboard_empty_state', emptyDash.includes('Add your first endpoint'));

        // Create endpoint
        await page.click('a:has-text("Add your first endpoint")');
        await page.waitForURL('**/endpoints/create');
        await page.fill('#label', 'Example site');
        await page.fill('#hostname', 'example.com');
        await page.selectOption('#port', '443');
        await shot(page, '02-endpoint-create-1280.png');
        await page.click('button:has-text("Add endpoint")');
        await page.waitForURL(/\/endpoints\/\d+$/, { timeout: 20000 });
        const endpointUrl = page.url();
        const endpointId = endpointUrl.split('/').pop();
        log('endpoint_created', { endpointId, url: endpointUrl });
        await shot(page, '03-endpoint-pending-1280.png');

        // First real check
        const first = await checkNowAndWait(page, ['Healthy', 'Expiring soon']);
        log('first_check_completed', first);
        await page.waitForTimeout(500);
        const historyRows = await page.locator('section[aria-labelledby="history-heading"] tbody tr').count();
        log('history_rows_after_first_check', historyRows);
        await shot(page, '04-endpoint-healthy-1280.png');
        // no alert expected yet (62 days remaining vs default thresholds 30/14/7/1)
        const alertsBefore = await mailpitList(owner.email);
        log('alert_emails_before_pref_change', alertsBefore.length);

        // Alert preferences: thresholds 90, 60, 30
        await page.goto(`${BASE}/alerts`, { waitUntil: 'domcontentloaded' });
        await page.fill('#thresholds', '90, 60, 30');
        const incidentChecked = await page.isChecked('#incident_alerts_enabled');
        const recoveryChecked = await page.isChecked('#recovery_alerts_enabled');
        log('default_alert_toggles', { incidentChecked, recoveryChecked });
        await page.click('button:has-text("Save preferences")');
        await page.waitForSelector('text=Alert preferences saved', { timeout: 15000 });
        log('alert_preferences_saved', 'thresholds=90, 60, 30');
        await shot(page, '05-alerts-no-deliveries-1280.png');

        // Second check -> should become Expiring soon and trigger one threshold alert email
        await page.goto(endpointUrl, { waitUntil: 'domcontentloaded' });
        const secondCheck = await checkNowAndWait(page, ['Expiring soon']);
        log('second_check_completed', secondCheck);
        await page.waitForTimeout(500);
        await shot(page, '06-endpoint-expiring-1280.png');

        const alertMail = await waitForMail(owner.email, 'expires within 90 days', 45000, alertsBefore.map((m) => m.ID));
        log('alert_email_captured', { subject: alertMail.summary.Subject, to: alertMail.summary.To[0].Address, snippet: (alertMail.detail.Text || '').replace(/\s+/g, ' ').slice(0, 220) });

        // Delivery history should show transport-accepted delivery
        await page.goto(`${BASE}/alerts`, { waitUntil: 'domcontentloaded' });
        await page.reload({ waitUntil: 'domcontentloaded' });
        const alertsText = await page.locator('body').innerText();
        const hasSentToTransport = /Sent to transport|sent to transport/i.test(alertsText);
        const hasSubjectRow = alertsText.includes('expires within 90 days') || alertsText.includes('Threshold');
        log('delivery_history', { hasSentToTransport, hasSubjectRow });
        await shot(page, '07-alerts-delivery-sent-1280.png');

        // Persisted preferences + recovery toggle off
        await page.uncheck('#recovery_alerts_enabled');
        await page.click('button:has-text("Save preferences")');
        await page.waitForSelector('text=Alert preferences saved', { timeout: 15000 });
        await page.reload({ waitUntil: 'domcontentloaded' });
        const recoveryAfter = await page.isChecked('#recovery_alerts_enabled');
        const thresholdsAfter = await page.inputValue('#thresholds');
        log('preferences_persisted', { recoveryAfter, thresholdsAfter });
        await page.check('#recovery_alerts_enabled');
        await page.click('button:has-text("Save preferences")');
        await page.waitForSelector('text=Alert preferences saved', { timeout: 15000 });

        // Operations page owner-scoped
        await page.goto(`${BASE}/operations`, { waitUntil: 'domcontentloaded' });
        const opsText = await page.locator('body').innerText();
        log('operations_page', { hasConfigValid: /valid/i.test(opsText), mentionsOwnerEmail: opsText.includes(owner.email) });
        await shot(page, '08-operations-1280.png');

        // Dashboard with data
        await page.goto(`${BASE}/dashboard`, { waitUntil: 'domcontentloaded' });
        await shot(page, '09-dashboard-with-data-1280.png');
        const dashText = await page.locator('body').innerText();
        log('dashboard_with_data', { mentionsExampleSite: dashText.includes('Example site') });

        // Edit page (target immutable, editable label)
        await page.goto(`${endpointUrl}/edit`, { waitUntil: 'domcontentloaded' });
        const editText = await page.locator('body').innerText();
        log('edit_page', { explainsImmutableTarget: /fixed after creation/i.test(editText) });
        await shot(page, '10-endpoint-edit-1280.png');

        // Responsive screenshots and overflow checks
        const widths = [320, 375, 768, 1280];
        const pagesToCheck = [
            ['dashboard', `${BASE}/dashboard`],
            ['endpoints', `${BASE}/endpoints`],
            ['endpoint-show', endpointUrl],
            ['alerts', `${BASE}/alerts`],
            ['operations', `${BASE}/operations`],
        ];
        for (const width of widths) {
            await page.setViewportSize({ width, height: 900 });
            for (const [name, url] of pagesToCheck) {
                await page.goto(url, { waitUntil: 'domcontentloaded' });
                await page.waitForTimeout(250);
                const metrics = await page.evaluate(() => ({
                    innerWidth: window.innerWidth,
                    scrollWidth: document.documentElement.scrollWidth,
                    bodyScrollWidth: document.body.scrollWidth,
                }));
                results.responsive.push({ width, page: name, ...metrics, overflow: metrics.scrollWidth > metrics.innerWidth + 1 });
                if (['dashboard', 'endpoint-show', 'alerts'].includes(name)) {
                    await shot(page, `responsive-${name}-${width}.png`);
                }
            }
        }
        log('responsive_overflow_summary', results.responsive.filter((r) => r.overflow));

        // Mobile drawer navigation at 375
        await page.setViewportSize({ width: 375, height: 800 });
        await page.goto(`${BASE}/dashboard`, { waitUntil: 'domcontentloaded' });
        const menuButton = page.locator('button[aria-controls="mobile-navigation"]');
        const drawer = page.locator('#mobile-navigation');
        const drawerBefore = await drawer.isVisible();
        await menuButton.click();
        await page.waitForTimeout(300);
        const drawerOpen = await drawer.isVisible();
        const expanded = await menuButton.getAttribute('aria-expanded');
        await shot(page, 'mobile-nav-open-375.png', false);
        await drawer.locator('a:has-text("Endpoints")').first().click();
        await page.waitForURL('**/endpoints', { timeout: 15000 });
        await page.waitForTimeout(400);
        const drawerAfter = await drawer.isVisible();
        log('mobile_navigation', { drawerBefore, drawerOpen, ariaExpanded: expanded, drawerAfterNavigate: drawerAfter });
        await shot(page, 'mobile-endpoints-375.png');

        // ---------- Second user isolation ----------
        const secondCtx = await browser.newContext({ viewport: { width: 1280, height: 900 } });
        const page2 = await registerAndVerify(secondCtx, second);
        const secondDash = await page2.locator('body').innerText();
        log('second_user_dashboard', { emptyState: secondDash.includes('Add your first endpoint'), leaksOwnerData: secondDash.includes('Example site') });
        const resp = await page2.goto(endpointUrl, { waitUntil: 'domcontentloaded' });
        log('second_user_owner_endpoint_status', resp.status());
        results.second_user_owner_endpoint_status = resp.status();
        await page2.goto(`${BASE}/endpoints/${endpointId}/edit`, { waitUntil: 'domcontentloaded' });
        const editStatus = page2.url().includes('/edit') ? await page2.evaluate(() => document.title) : 'redirected';
        log('second_user_owner_edit_page', { url: page2.url(), title: editStatus });
        await page2.goto(`${BASE}/endpoints`, { waitUntil: 'domcontentloaded' });
        const secondEndpoints = await page2.locator('body').innerText();
        log('second_user_endpoints_list', { leaksOwnerEndpoint: secondEndpoints.includes('Example site') });
        await page2.goto(`${BASE}/alerts`, { waitUntil: 'domcontentloaded' });
        const secondAlerts = await page2.locator('body').innerText();
        log('second_user_alerts', { leaksOwnerDelivery: secondAlerts.includes('expires within 90 days') || secondAlerts.includes('Example site') });
        await shot(page2, '11-second-user-dashboard-1280.png');
        await secondCtx.close();

        // ---------- Owner deletes endpoint ----------
        await page.setViewportSize({ width: 1280, height: 900 });
        await page.goto(`${endpointUrl}/edit`, { waitUntil: 'domcontentloaded' });
        page.once('dialog', (dialog) => {
            log('delete_confirm_dialog', dialog.message());
            dialog.accept();
        });
        await page.click('button:has-text("Delete endpoint")');
        await page.waitForURL('**/endpoints', { timeout: 20000 });
        const flash = await page.locator('body').innerText();
        log('endpoint_deleted', { flashShown: flash.includes('Endpoint deleted') });
        await page.goto(endpointUrl, { waitUntil: 'domcontentloaded' });
        log('deleted_endpoint_returns_404', (await page.locator('body').innerText()).length > 0 ? await page.title() : 'empty');

        await ownerCtx.close();

        // ---------- Keyboard focus visibility on login page ----------
        const kbCtx = await browser.newContext({ viewport: { width: 1280, height: 900 } });
        const kbPage = await kbCtx.newPage();
        await kbPage.goto(`${BASE}/login`, { waitUntil: 'domcontentloaded' });
        const tabOrder = [];
        for (let i = 0; i < 9; i++) {
            await kbPage.keyboard.press('Tab');
            const info = await kbPage.evaluate(() => {
                const el = document.activeElement;
                if (!el) return null;
                const style = window.getComputedStyle(el);
                return {
                    tag: el.tagName.toLowerCase(),
                    type: el.getAttribute('type'),
                    name: el.getAttribute('name'),
                    text: (el.innerText || '').trim().slice(0, 40),
                    outlineStyle: style.outlineStyle,
                    outlineWidth: style.outlineWidth,
                    boxShadow: style.boxShadow,
                    focusVisible: el.matches(':focus-visible'),
                };
            });
            tabOrder.push(info);
        }
        results.keyboard.login_tab_order = tabOrder;
        log('keyboard_login_tab_order', tabOrder.map((t) => `${t.tag}${t.type ? `[${t.type}]` : ''}${t.name ? `(${t.name})` : ''}${t.text ? ` "${t.text}"` : ''} focusVisible=${t.focusVisible} outline=${t.outlineWidth} ${t.outlineStyle}`));
        await kbCtx.close();
    } catch (error) {
        results.errors.push({ message: error.message, stack: (error.stack || '').split('\n').slice(0, 6).join('\n') });
        console.error('[error]', error.message);
        try {
            if (browser) {
                const ctxs = browser.contexts();
                if (ctxs.length) {
                    const p = ctxs[0].pages()[0];
                    if (p) await p.screenshot({ path: path.join(OUT, 'error-state.png'), fullPage: true });
                }
            }
        } catch (_) { /* ignore */ }
    } finally {
        if (browser) await browser.close();
    }

    results.finished_at = new Date().toISOString();
    fs.writeFileSync(path.join(OUT, 'results.json'), JSON.stringify(results, null, 2));
    console.log(`[done] errors=${results.errors.length} screenshots=${results.screenshots.length}`);
    process.exit(results.errors.length ? 1 : 0);
})();
