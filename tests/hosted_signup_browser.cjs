// Run with PLAYWRIGHT_MODULE pointing to a Playwright installation with Chromium.
// Browser requests are fulfilled with synthetic fixtures. No tenant or payment is created.
const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const { chromium } = require(process.env.PLAYWRIGHT_MODULE || 'playwright');

const site = path.resolve(__dirname, '../website/public');
const origin = 'https://signup.example.invalid';
const openPage = pathname => `${origin}${pathname}`;
const tenant = '12345678-1234-4123-8123-123456789000';
const token = `owhs_${'a'.repeat(64)}`;
const mailCode = 'b'.repeat(64);
const password = 'BrowserFixture123';
const exampleEmail = 'owner@example.invalid';
const assignedNumber = '0123456789';
const expectedAdmin = 'https://sample-company.openwebpbx.com/admin';
const registration = (plan, payment_status, admin_url = null) => ({
  tenant_uuid: tenant, plan, payment_status, admin_url, dids: admin_url ? [assignedNumber] : []
});
const plans = [
  { code: 'free', name: 'Free', currency: 'ZAR', monthly_price_cents: 0, extensions: 1, did_numbers: 1, south_africa_minutes: 10 },
  { code: 'starter', name: 'Starter', currency: 'ZAR', monthly_price_cents: 39900, extensions: 2, did_numbers: 2, south_africa_minutes: 100 },
  { code: 'pro', name: 'Pro', currency: 'ZAR', monthly_price_cents: 89900, extensions: 5, did_numbers: 1, south_africa_minutes: 500 }
];
const csp = "default-src 'self'; style-src 'self'; img-src 'self' data:; connect-src 'self'; object-src 'none'; base-uri 'none'; form-action 'none'; frame-ancestors 'none'";

async function text(page, selector, expected) {
  await page.locator(selector).filter({ hasText: expected }).waitFor({ state: 'visible' });
}

(async () => {
  const browser = await chromium.launch();
  try {
    const page = await browser.newPage({ viewport: { width: 320, height: 800 } });
    const errors = [];
    page.on('pageerror', e => errors.push(e.message));
    const writes = [];
    let available = true;
    let expireStatus = false;
    let badCheckout = true;
    let account = registration('free', 'ready');

    await page.route('**/*', async route => {
      const request = route.request();
      const url = new URL(request.url());
      assert.equal(url.origin, origin);
      assert(!request.url().includes(password) && !request.url().includes(mailCode) && !request.url().includes(token));
      if (url.pathname.startsWith('/api/v2/')) {
        const headers = request.headers();
        assert.equal(headers.cookie, undefined);
        assert.equal(headers.referer, undefined);
        const data = payload => route.fulfill({ json: { data: payload } });
        const failure = (status, message) => route.fulfill({ status, json: { error: { message } } });
        if (request.method() === 'POST') writes.push({ path: url.pathname, body: request.postDataJSON() });
        if (url.pathname === '/api/v2/commerce/plans') return data({ plans: plans.map(plan => ({
          ...plan, available: available && plan.code !== 'pro', unlimited_south_africa_minutes: false, outbound_concurrent: 1
        })) });
        if (url.pathname === '/api/v2/registrations') return data({ accepted: true });
        if (url.pathname === '/api/v2/registrations/confirm' || url.pathname === '/api/v2/registrations/session')
          return data({ tenant: { tenant_uuid: tenant }, access_token: token, registration: account });
        assert.equal(headers.authorization, `Bearer ${token}`);
        if (url.pathname === `/api/v2/registrations/${tenant}/checkout`)
          return data({ checkout_url: badCheckout ? 'https://whop.com.example.invalid/checkout/ch_Sample1/' : 'https://whop.com/checkout/ch_Sample1/' });
        if (url.pathname === `/api/v2/registrations/${tenant}`)
          return expireStatus ? failure(401, 'Invalid sign-in') : data(account);
        assert.fail(`Unexpected API path ${url.pathname}`);
      }
      const files = {
        '/': 'index.html', '/signup': 'signup.html', '/assets/signup.js': 'assets/signup.js',
        '/assets/signup.css': 'assets/signup.css', '/assets/site.css': 'assets/site.css', '/assets/wizard.css': 'assets/wizard.css',
        '/assets/privacy.css': 'assets/privacy.css', '/assets/privacy.js': 'assets/privacy.js', '/assets/site.js': 'assets/site.js',
        '/assets/mark.svg': 'assets/mark.svg', '/assets/openwebpbx-logo.png': 'assets/openwebpbx-logo.png', '/assets/wallpaper.svg': 'assets/wallpaper.svg'
      };
      const file = files[url.pathname];
      if (!file) return route.fulfill({ status: 404, body: '' });
      return route.fulfill({ path: path.join(site, file), headers: { 'content-security-policy': csp, 'referrer-policy': 'no-referrer' } });
    });

    await page.goto(openPage('/'));
    assert.equal(await page.locator('#hosted-plans tbody tr').count(), 7);
    assert.equal(await page.locator('#hosted-plans a[href="/signup?plan=free"]').textContent(), 'Free');
    await page.goto(openPage('/signup?plan=free'));
    const privacy = page.locator('#privacy-banner').getByRole('button', { name: 'Reject optional' });
    if (await privacy.count()) await privacy.click();
    await page.getByRole('radio', { name: /^Free/ }).waitFor();
    assert(await page.getByRole('radio', { name: /^Free/ }).isChecked());
    assert(await page.getByRole('radio', { name: /^Pro/ }).isDisabled());
    assert(await page.evaluate(() => document.documentElement.scrollWidth <= window.innerWidth));
    const register = page.locator('[data-signup-form="register"]');
    await register.getByLabel('Company name').fill('Sample Company');
    assert.equal(await register.getByLabel('Choose your PBX address').inputValue(), 'sample-company');
    await register.getByLabel('Work email').fill(exampleEmail);
    await register.getByLabel('Password').fill(password);
    await register.getByRole('checkbox').check();
    await register.getByRole('button', { name: 'Send verification email' }).click();
    await text(page, '[data-signup-notice]', 'a code will arrive shortly');
    assert.deepEqual(writes[0], { path: '/api/v2/registrations', body: {
      tenant_name: 'Sample Company', slug: 'sample-company', email: exampleEmail, password, accept_terms: true, plan: 'free'
    } });
    assert.equal(await register.getByLabel('Password').inputValue(), '');

    const verify = page.locator('[data-signup-form="verify"]');
    await verify.getByLabel('Verification code').fill(mailCode);
    await verify.getByLabel('Password').fill(password);
    await verify.getByRole('button', { name: 'Confirm email' }).click();
    await text(page, '[data-signup-state]', 'Preparing your PBX');
    assert.deepEqual(writes[1], { path: '/api/v2/registrations/confirm', body: { token: mailCode, password } });
    assert(await page.locator('[data-signup-checkout]').isHidden());
    account = registration('free', 'active', expectedAdmin);
    await page.getByRole('button', { name: 'Refresh status' }).click();
    await text(page, '[data-signup-dids]', assignedNumber);
    assert.equal(await page.getByRole('link', { name: 'Open PBX Admin' }).getAttribute('href'), expectedAdmin);
    await page.getByRole('button', { name: 'Sign out' }).click();
    assert(await page.getByRole('link', { name: 'Open PBX Admin' }).isHidden());
    let stored = await page.evaluate(() => JSON.stringify([Object.entries(localStorage), Object.entries(sessionStorage), document.cookie]));
    [password, mailCode, token, exampleEmail, assignedNumber].forEach(secret => assert(!stored.includes(secret)));

    account = registration('starter', 'awaiting_payment');
    await page.goto(openPage('/signup?checkout=returned'));
    await text(page, '[data-signup-notice]', 'Back from checkout?');
    const login = page.locator('[data-signup-form="login"]');
    await login.getByLabel('Work email').fill(exampleEmail);
    await login.getByLabel('Password').fill(password);
    await login.getByRole('button', { name: 'Sign in' }).click();
    const button = page.getByRole('button', { name: 'Prepare secure checkout' });
    await button.click();
    await text(page, '[data-signup-error]', 'could not verify');
    badCheckout = false;
    await button.click();
    const paymentLink = page.getByRole('link', { name: 'Open Whop checkout' });
    await paymentLink.waitFor();
    assert.equal(await paymentLink.getAttribute('href'), 'https://whop.com/checkout/ch_Sample1/');
    assert.equal(await paymentLink.getAttribute('rel'), 'noopener noreferrer');
    expireStatus = true;
    await page.getByRole('button', { name: 'Refresh status' }).click();
    await text(page, '[data-signup-notice]', 'Your sign-in expired');
    assert(await paymentLink.isHidden());

    available = false;
    await page.goto(openPage('/signup?plan=starter'));
    await text(page, '[data-signup-plan-status]', 'New hosted accounts are temporarily unavailable');
    assert.equal(await page.locator('input[name="plan"]:enabled').count(), 0);
    assert(await page.getByRole('button', { name: 'Send verification email' }).isHidden());
    assert(await page.getByRole('button', { name: 'Retry availability check' }).isVisible());
    assert.deepEqual(errors, []);
    console.log('PASS: Chromium plan table, viewport, free signup, verification, scoped session, paid checkout, expiry, stock denial and memory-only credentials');
  } finally {
    await browser.close();
  }
})().catch(error => {
  console.error(error);
  process.exitCode = 1;
});
