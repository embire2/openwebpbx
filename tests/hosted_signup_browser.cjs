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
const csp = "default-src 'self'; script-src 'self' https://*.paypal.com; style-src 'self' 'unsafe-inline'; img-src 'self' data:; connect-src 'self'; object-src 'none'; base-uri 'none'; form-action 'none'; frame-ancestors 'none'";
const paypalUrl = 'https://www.paypal.com/checkoutnow?token=PAYPALFIXTURE17';
const paymentoUrl = 'https://pay.paymento.io/syntheticPaymentoKey';
const checkoutUuid = '22345678-1234-4123-8123-123456789000';
const offers = [{ id: 'paymento', currency: 'USD', amount_cents: 2040 }, { id: 'paypal', currency: 'USD', amount_cents: 2050 }];
const buyer = (options = {}) => ({ methods: offers, can_pay: true, paid_until: null, saved_payment: null, paypal: null, pending: null, ...options });
const checkout = (provider, mode = 'hosted', details = {}) => ({
  checkout_uuid: checkoutUuid, provider, mode, currency: 'USD', amount_cents: 2050, order_id: 'PAYPALFIXTURE17',
  checkout_url: provider === 'paypal' ? paypalUrl : paymentoUrl, state: 'open', ...details
});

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
    let failSaved = true;
    let paypalScripts = 0;
    let fraudnetScripts = 0;
    let account = registration('free', 'ready');

    await page.route('**/*', async route => {
      const request = route.request();
      const url = new URL(request.url());
      if (url.href === 'https://c.paypal.com/da/r/fb.js') {
        fraudnetScripts++;
        return route.fulfill({ contentType: 'text/javascript', body: 'window.testFraudNet = JSON.parse(document.querySelector("[fncls]").textContent);' });
      }
      if (url.origin === 'https://www.paypal.com' && url.pathname === '/sdk/js') {
        paypalScripts++;
        assert.equal(url.searchParams.get('components'), 'card-fields');
        assert.equal(url.searchParams.get('currency'), 'USD');
        return route.fulfill({ contentType: 'text/javascript', body: `window.paypal={CardFields(options){
          const field=()=>({render(selector){document.querySelector(selector).append(document.createElement('iframe'));}});
          return {isEligible:()=>true, NameField:field, NumberField:field, ExpiryField:field, CVVField:field,
            async submit(){const id=await options.createOrder();await options.onApprove({orderID:id});}};
        }};` });
      }
      assert.equal(url.origin, origin);
      assert(!request.url().includes(password) && !request.url().includes(mailCode) && !request.url().includes(token));
      if (url.pathname.startsWith('/api/v2/')) {
        const headers = request.headers();
        assert.equal(headers.cookie, undefined);
        assert.equal(headers.referer, undefined);
        const data = payload => route.fulfill({ json: { data: payload } });
        const failure = (status, message) => route.fulfill({ status, json: { error: { message } } });
        if (request.method() === 'POST') writes.push({ path: url.pathname, body: request.postDataJSON() });
        if (url.pathname === '/api/v2/commerce/plans') return data({ available_087: available ? ['+27870000123'] : [], plans: plans.map(plan => ({
          ...plan, available: available && plan.code !== 'pro', unlimited_south_africa_minutes: false, outbound_concurrent: 1
        })) });
        if (url.pathname === '/api/v2/registrations') return data({ accepted: true });
        if (url.pathname === '/api/v2/registrations/confirm' || url.pathname === '/api/v2/registrations/session')
          return data({ tenant: { tenant_uuid: tenant }, access_token: token, registration: account });
        assert.equal(headers.authorization, `Bearer ${token}`);
        if (url.pathname === `/api/v2/registrations/${tenant}/checkout`) {
          const input = request.postDataJSON();
          assert.match(input.request_uuid, /^[a-f0-9]{8}(?:-[a-f0-9]{4}){3}-[a-f0-9]{12}$/);
          assert(Object.keys(input).every(key => ['provider', 'mode', 'save_payment', 'request_uuid', 'client_metadata_id'].includes(key)));
          if (input.mode === 'saved') {
            if (account.billing.saved_payment?.kind === 'card') {
              assert.equal(input.client_metadata_id, undefined);
              account.billing.paid_until = '2027-03-16T14:00:00Z';
              return data(checkout('paypal', 'saved', { state: 'paid', checkout_url: null }));
            }
            assert.match(input.client_metadata_id, /^[a-f0-9]{32}$/);
            if (failSaved) {
              failSaved = false;
              return route.abort();
            }
            account.billing.paid_until = '2027-02-14T14:00:00Z';
            return data(checkout('paypal', 'saved', { state: 'paid', checkout_url: null }));
          }
          if (input.mode === 'card') return data(checkout('paypal', 'card', { checkout_url: null }));
          if (input.provider === 'paymento') return data(checkout('paymento'));
          return data(checkout('paypal', 'hosted', { checkout_url: badCheckout ? 'https://www.paypal.com.example.invalid/checkoutnow?token=PAYPALFIXTURE17' : paypalUrl }));
        }
        if (url.pathname === `/api/v2/registrations/${tenant}/checkout/complete`) {
          assert.deepEqual(request.postDataJSON(), { checkout_uuid: checkoutUuid });
          account.billing.pending = null;
          account.billing.paid_until = '2027-01-15T14:00:00Z';
          return data({ state: 'paid' });
        }
        if (url.pathname === `/api/v2/registrations/${tenant}/payment-method/remove`) {
          account.billing.saved_payment = null;
          return data({ removed: true });
        }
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
    await register.getByLabel('Choose your 087 number').selectOption('+27870000123');
    await register.getByLabel('Company name').fill('Sample Company');
    assert.equal(await register.getByLabel('Choose your PBX address').inputValue(), 'sample-company');
    await register.getByLabel('Work email').fill(exampleEmail);
    await register.getByLabel('Password').fill(password);
    await register.getByRole('checkbox').check();
    await register.getByRole('button', { name: 'Send verification email' }).click();
    await text(page, '[data-signup-notice]', 'a code will arrive shortly');
    assert.deepEqual(writes[0], { path: '/api/v2/registrations', body: {
      tenant_name: 'Sample Company', slug: 'sample-company', email: exampleEmail, password, accept_terms: true, plan: 'free', preferred_did: '+27870000123'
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

    account = { ...registration('starter', 'awaiting_payment'), billing: buyer() };
    await page.goto(openPage('/signup?paypal=cancelled'));
    await text(page, '[data-signup-notice]', 'Checkout was cancelled');
    const login = page.locator('[data-signup-form="login"]');
    const signIn = async () => {
      await login.getByLabel('Work email').fill(exampleEmail);
      await login.getByLabel('Password').fill(password);
      await login.getByRole('button', { name: 'Sign in' }).click();
    };
    await signIn();
    const paymentMethod = page.getByLabel('Payment method', { exact: true });
    await paymentMethod.waitFor();
    assert.equal(await paymentMethod.inputValue(), 'paypal');
    assert(await page.getByRole('button', { name: 'Pay by card' }).isHidden());
    assert(await page.getByLabel('Save my PayPal payment method for future top-ups.').isHidden());
    await text(page, '[data-signup-amount]', 'USD for 30 days');
    const button = page.getByRole('button', { name: 'Continue to PayPal' });
    await button.click();
    await text(page, '[data-signup-error]', 'could not verify');
    badCheckout = false;
    await button.click();
    const paymentLink = page.getByRole('link', { name: 'Open PayPal checkout' });
    await paymentLink.waitFor();
    assert.equal(await paymentLink.getAttribute('href'), paypalUrl);
    assert.equal(await paymentLink.getAttribute('rel'), 'noopener noreferrer');
    assert.equal(writes.at(-2).body.request_uuid, writes.at(-1).body.request_uuid);
    assert.equal(writes.at(-1).body.save_payment, false);
    account.billing.pending = checkout('paypal');
    await page.goto(openPage('/signup?paypal=returned&token=UNTRUSTED'));
    await text(page, '[data-signup-notice]', 'Back from checkout?');
    assert(!page.url().includes('UNTRUSTED'));
    await signIn();
    await text(page, '[data-signup-notice]', 'Payment confirmed');
    await paymentMethod.selectOption('paymento');
    await page.getByRole('button', { name: 'Continue to Paymento' }).click();
    assert.equal(await page.getByRole('link', { name: 'Open Paymento checkout' }).getAttribute('href'), paymentoUrl);

    account = { ...registration('starter', 'active', expectedAdmin), billing: buyer({ paypal: {
      client_id: 'FACARDCLIENTFIXTURE', wallet_vault: true, fraudnet_source: 'FIXTURE_checkout-page', sandbox: true
    } }) };
    const threeDS = new URL('https://www.paypal.com/webapps/helios');
    threeDS.search = new URLSearchParams({ action: 'verify', flow: '3ds', cart_id: 'PAYPALFIXTURE17', redirect_uri: 'https://openwebpbx.com/signup?paypal=returned' });
    account.billing.pending = checkout('paypal', 'saved', { checkout_url: threeDS.href });
    await page.getByRole('button', { name: 'Refresh status' }).click();
    await paymentLink.waitFor();
    assert.equal(await paymentLink.getAttribute('href'), threeDS.href);
    account.billing.pending = null;
    await page.goto(openPage('/signup?paypal=cancelled'));
    await signIn();
    await page.getByLabel('Save my PayPal payment method for future top-ups.').waitFor();
    assert.equal(paypalScripts, 0);
    assert.equal(fraudnetScripts, 0);
    await page.getByRole('button', { name: 'Pay by card' }).click();
    await page.locator('#signup-card-number iframe').waitFor({ state: 'attached' });
    assert(await page.evaluate(() => document.documentElement.scrollWidth <= window.innerWidth));
    const cardConsent = page.getByLabel('Allow PayPal to save this card for future top-ups.');
    assert.equal(await cardConsent.isChecked(), false);
    await cardConsent.check();
    await page.getByRole('button', { name: /^Pay .*USD$/ }).click();
    await text(page, '[data-signup-notice]', 'Payment confirmed');
    assert.equal(writes.at(-2).body.mode, 'card');
    assert.equal(writes.at(-2).body.save_payment, true);

    account.billing.pending = checkout('paypal', 'card', { checkout_url: null, save_payment: true });
    await page.goto(openPage('/signup?paypal=cancelled'));
    await signIn();
    await page.getByRole('button', { name: 'Resume card payment' }).click();
    await cardConsent.waitFor();
    assert(await cardConsent.isChecked());
    assert(await cardConsent.isDisabled());
    await page.getByRole('button', { name: /^Pay .*USD$/ }).click();
    await text(page, '[data-signup-notice]', 'Payment confirmed');
    assert.equal(writes.at(-2).body.request_uuid, checkoutUuid);
    assert.equal(writes.at(-2).body.save_payment, true);

    account.billing.saved_payment = { kind: 'paypal' };
    await page.getByRole('button', { name: 'Refresh status' }).click();
    const topup = page.getByRole('button', { name: /^Top up 30 days/ });
    await topup.click();
    await text(page, '[data-signup-error]', 'We could not reach');
    await topup.click();
    await text(page, '[data-signup-notice]', 'Payment confirmed');
    assert.equal(fraudnetScripts, 1);
    assert.equal(writes.at(-2).body.request_uuid, writes.at(-1).body.request_uuid);
    assert.equal(writes.at(-2).body.client_metadata_id, writes.at(-1).body.client_metadata_id);
    assert.equal((await page.evaluate(() => window.testFraudNet)).f, writes.at(-1).body.client_metadata_id);
    account.billing.saved_payment = { kind: 'card', brand: 'Visa', last_digits: '1234' };
    await page.getByRole('button', { name: 'Refresh status' }).click();
    await text(page, '[data-signup-saved-label]', 'ending in 1234');
    await topup.click();
    await text(page, '[data-signup-notice]', 'Payment confirmed');
    assert.equal(fraudnetScripts, 1);
    await page.getByRole('button', { name: 'Remove saved payment method' }).click();
    await text(page, '[data-signup-notice]', 'saved payment method was removed');
    assert(await topup.isHidden());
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
    console.log('PASS: Hosted signup, provider checkout and return, CardFields consent, FraudNet saved-payment retry, method removal, session expiry and inventory denial');
  } finally {
    await browser.close();
  }
})().catch(error => {
  console.error(error);
  process.exitCode = 1;
});
