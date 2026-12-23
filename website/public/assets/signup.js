(() => {
  'use strict';

  const query = selector => document.querySelector(selector);
  const forms = Object.fromEntries([...document.querySelectorAll('[data-signup-form]')].map(form => [form.dataset.signupForm, form]));
  const inputs = form => forms[form].elements;
  const nav = query('.signup-tabs');
  const error = query('[data-signup-error]');
  const notice = query('[data-signup-notice]');
  const planStatus = query('[data-signup-plan-status]');
  const planGrid = query('[data-signup-plans]');
  const planRetry = query('[data-signup-retry]');
  const registerFields = query('[data-signup-panel="register"] .signup-form-fields');
  const checkout = query('[data-signup-checkout]');
  const checkoutLink = query('[data-signup-checkout-link]');
  const paymentArea = query('[data-signup-billing]');
  const paymentOptions = query('[data-signup-payment-options]');
  const paymentProvider = query('[data-signup-provider]');
  const paymentComplete = query('[data-signup-complete]');
  const walletConsent = query('[data-signup-wallet-consent]');
  const cardStart = query('[data-signup-card-start]');
  const cardPanel = query('[data-signup-card]');
  const cardConsent = query('[data-signup-card-consent]');
  const cardPay = query('[data-signup-card-pay]');
  const topup = query('[data-signup-topup]');
  const removeMethod = query('[data-signup-remove]');
  const adminLink = query('[data-signup-admin]');
  const refresh = query('[data-signup-refresh]');
  const dids = query('[data-signup-dids]');
  const accountStatus = query('[data-signup-state]');
  const params = new URLSearchParams(window.location.search);
  const returned = ['checkout', 'paypal', 'paymento'].some(provider => params.get(provider) === 'returned');
  const cancelled = params.get('paypal') === 'cancelled';
  const cspNonce = document.currentScript.nonce;
  const prices = new Intl.NumberFormat('en-ZA', { style: 'currency', currency: 'ZAR', maximumFractionDigits: 2, minimumFractionDigits: 0 });
  const usd = new Intl.NumberFormat('en-ZA', { style: 'currency', currency: 'USD' });
  const providerNames = { paypal: 'PayPal', paymento: 'Paymento' };
  const requestedPlan = params.get('plan') || 'free';
  const statuses = {
    awaiting_inventory: 'Waiting for a phone number to be assigned to your PBX.',
    awaiting_payment: 'Payment pending. Complete checkout to start your service.',
    ready: 'Preparing your PBX and phone service.',
    active: 'Finishing your secure PBX address.',
    suspended: 'This subscription is suspended. Contact support for help.',
    expired: 'Your prepaid service has expired.'
  };
  const hostUrl = /^https:\/\/[a-z0-9][a-z0-9-]{1,38}[a-z0-9]\.openwebpbx\.com\/admin\/?$/;
  const uuid = /^[a-f0-9]{8}(?:-[a-f0-9]{4}){3}-[a-f0-9]{12}$/;
  let returnCheck = returned;
  let plans = new Map();
  let session = null;
  let billing = {};
  let pending = null;
  let paymentScriptLoaded = false;
  let cardFields = null;
  let cardCancelled = false;
  let saveCardOnSubmit = false;
  const checkoutRequests = new Map();
  let timer = null;
  let busy = false;
  let slugEdited = false;

  function message(element, text = '') {
    element.textContent = text;
    element.hidden = !text;
  }

  async function api(path, input, token) {
    const headers = { Accept: 'application/json' };
    const settings = { headers, credentials: 'omit', cache: 'no-store', redirect: 'error', referrerPolicy: 'no-referrer' };
    if (input !== undefined) {
      settings.method = 'POST';
      settings.body = JSON.stringify(input);
      headers['Content-Type'] = 'application/json';
    }
    if (token) headers.Authorization = `Bearer ${token}`;
    let response;
    let body;
    try {
      response = await fetch(`/api/v2${path}`, settings);
      body = await response.json();
    } catch {
      throw new Error('We could not reach the account service. Please try again.');
    }
    if (!response.ok || !body?.data) {
      const text = body?.error?.message;
      const failure = new Error(typeof text === 'string' && text.length <= 300 ? text : 'The account service could not complete this request. Please try again.');
      failure.status = response.status;
      throw failure;
    }
    return body.data;
  }

  function show(next, focus = true) {
    nav.hidden = next === 'account';
    document.querySelectorAll('[data-signup-panel]').forEach(section => {
      section.hidden = section.dataset.signupPanel !== next;
      if (focus && !section.hidden) section.querySelector('h2').focus();
    });
    nav.querySelectorAll('[data-signup-nav]').forEach(button => {
      button.setAttribute('aria-pressed', String(button.dataset.signupNav === next));
    });
  }

  function setControls(disabled) {
    nav.querySelectorAll('button').forEach(button => { button.disabled = disabled; });
    Object.values(forms).forEach(form => { form.querySelector('[type="submit"]').disabled = disabled; });
    [checkout, refresh, paymentProvider, paymentComplete, cardStart, cardPay, topup, removeMethod].forEach(control => { control.disabled = disabled; });
  }

  function clearSession() {
    session = null;
    pending = null;
    billing = {};
    window.clearTimeout(timer);
    adminLink.removeAttribute('href');
    checkoutLink.removeAttribute('href');
    adminLink.hidden = true;
    checkoutLink.hidden = true;
    discardCard();
    paymentArea.hidden = true;
    message(dids);
    accountStatus.textContent = '';
  }

  async function run(action, authenticated = false, quiet = false) {
    if (busy) return;
    busy = true;
    setControls(true);
    if (!quiet) {
      message(error);
      message(notice);
    }
    try {
      await action();
    } catch (failure) {
      if (authenticated && failure.status === 401 && session) {
        clearSession();
        if (paymentScriptLoaded) return window.location.replace('/signup?expired=1');
        show('login');
        message(notice, 'Your sign-in expired. Sign in again to continue.');
      } else if (!quiet) {
        message(error, failure.message);
      }
    } finally {
      busy = false;
      setControls(false);
    }
  }

  function choice(plan) {
    const label = document.createElement('label');
    label.className = 'signup-plan';
    const name = document.createElement('span');
    name.className = 'signup-plan-name';
    const input = document.createElement('input');
    input.type = 'radio';
    input.name = 'plan';
    input.value = plan.code;
    input.disabled = plan.available !== true;
    input.required = true;
    name.append(input, plan.name);
    label.append(name);
    const items = [
      plan.monthly_price_cents ? `${prices.format(plan.monthly_price_cents / 100)} / month` : prices.format(0),
      `${plan.extensions} ${plan.extensions === 1 ? 'extension' : 'extensions'} · ${plan.did_numbers} incoming ${plan.did_numbers === 1 ? 'number' : 'numbers'}`,
      plan.unlimited_south_africa_minutes ? 'Unlimited South African calls' : `${plan.south_africa_minutes} South African minutes${plan.monthly_price_cents ? '' : ' at signup'}`,
      `${plan.outbound_concurrent} ${plan.outbound_concurrent === 1 ? 'outgoing call' : 'outgoing calls'} at a time`
    ];
    if (input.disabled) items.push('Currently unavailable');
    items.forEach((text, index) => {
      const detail = document.createElement('span');
      if (index === 0) detail.className = 'signup-plan-price';
      detail.textContent = text;
      label.append(detail);
    });
    return label;
  }

  async function loadPlans() {
    message(planStatus, 'Checking plan availability…');
    planRetry.hidden = true;
    try {
      const data = await api('/commerce/plans');
      if (!Array.isArray(data.plans) || !data.plans.length) throw new Error();
      plans = new Map(data.plans.map(plan => [plan.code, plan]));
      const picker = query('[data-087-picker]');
      if (picker) {
        const numbers = Array.isArray(data.available_087) ? data.available_087.filter(n => /^\+2787[0-9]{7}$/.test(n)) : [];
        const field = picker.querySelector('select');
        field.replaceChildren(new Option('Choose one for me', ''), ...numbers.map(n => new Option('0' + n.slice(3), n)));
        picker.hidden = !numbers.length;
        field.disabled = picker.hidden;
      }
      planGrid.replaceChildren(...data.plans.map(choice));
      forms.register.hidden = false;
      const chosen = [...planGrid.querySelectorAll('input')].find(input => input.value === requestedPlan && !input.disabled);
      if (chosen) chosen.checked = true;
      registerFields.hidden = ![...plans.values()].some(plan => plan.available === true);
      if (registerFields.hidden) {
        message(planStatus, 'New hosted accounts are temporarily unavailable. Check again later or sign in to an existing account.');
        planRetry.hidden = false;
      } else if (plans.get(requestedPlan)?.available === false) {
        message(planStatus, `${plans.get(requestedPlan).name} is currently unavailable. Choose another plan or check again later.`);
      } else {
        message(planStatus);
      }
    } catch {
      forms.register.hidden = true;
      message(planStatus, 'Plan availability could not be checked. Try again in a moment.');
      planRetry.hidden = false;
    }
  }

  function providerUrl(value, provider, order) {
    if (typeof value !== 'string' || !value.startsWith('https://') || /[\s\\]/.test(value)) return '';
    try {
      const url = new URL(value);
      if (url.username || url.password || url.port || url.hash) return '';
      if (provider === 'paypal' && /^[a-zA-Z0-9-]{8,40}$/.test(order || '')
        && ['www.paypal.com', 'www.sandbox.paypal.com'].includes(url.hostname)
        && ['/checkoutnow', '/webapps/helios'].includes(url.pathname)) {
        const query = url.searchParams;
        if (query.get('token') === order || (query.get('cart_id') === order && query.get('action') === 'verify'
          && query.get('flow') === '3ds' && query.get('redirect_uri') === 'https://openwebpbx.com/signup?paypal=returned')) return url.href;
      }
      if (provider === 'paymento' && url.hostname === 'pay.paymento.io'
        && /^\/[A-Za-z0-9_-]{16,128}$/.test(url.pathname) && !url.search) return url.href;
    } catch {
      return '';
    }
    return '';
  }

  function amountLabel(method) {
    if (method?.currency !== 'USD' || !Number.isSafeInteger(method.amount_cents) || method.amount_cents <= 0) return '';
    return `${usd.format(method.amount_cents / 100)} USD`;
  }

  function methods() {
    return Array.isArray(billing.methods) ? billing.methods.filter(method => ['paypal', 'paymento'].includes(method?.id) && amountLabel(method)) : [];
  }

  function discardCard() {
    cardPanel.hidden = true;
    cardConsent.checked = false;
    cardConsent.disabled = false;
    cardFields = null;
    cardPanel.querySelectorAll('[role="group"] > div').forEach(field => field.replaceChildren());
  }

  function offerPending(value) {
    pending = value && uuid.test(value.checkout_uuid || '') && ['paypal', 'paymento'].includes(value.provider) ? value : null;
    const url = pending ? providerUrl(pending.checkout_url, pending.provider, pending.order_id) : '';
    checkoutLink.hidden = !url;
    if (url) {
      checkoutLink.href = url;
      checkoutLink.textContent = `Open ${providerNames[pending.provider]} checkout`;
    } else {
      checkoutLink.removeAttribute('href');
    }
    paymentComplete.hidden = pending?.provider !== 'paypal';
    message(query('[data-signup-pending-note]'), pending && !url ? 'A payment is awaiting confirmation.' : '');
  }

  function showProvider() {
    const method = methods().find(offer => offer.id === paymentProvider.value);
    const paypal = method?.id === 'paypal';
    const cardPending = pending?.mode === 'card';
    walletConsent.hidden = !(paypal && billing.paypal?.wallet_vault === true && !billing.saved_payment && !pending);
    if (walletConsent.hidden) walletConsent.querySelector('input').checked = false;
    cardStart.hidden = !(paypal && (!pending || cardPending) && /^[A-Za-z0-9_-]{12,256}$/.test(billing.paypal?.client_id || ''));
    if (cardStart.hidden) discardCard();
    cardConsent.closest('label').hidden = !!(billing.saved_payment && !cardPending);
    cardStart.textContent = cardPending ? 'Resume card payment' : 'Pay by card';
    checkout.textContent = method ? `Continue to ${providerNames[method.id]}` : 'Continue to payment';
    cardPay.textContent = method ? `Pay ${amountLabel(method)}` : 'Pay securely';
    checkout.hidden = !method || !!(pending && pending.mode !== 'hosted');
    query('[data-signup-amount]').textContent = method ? `${amountLabel(method)} for 30 days` : '';
  }

  function showBilling(value) {
    if (value?.paid_until && value.paid_until !== billing.paid_until && session) {
      const paidThrough = new Date(value.paid_until).getTime();
      for (const [key, request] of checkoutRequests) {
        if (key.startsWith(`${session.tenant}:`) && paidThrough > request.paidThrough) checkoutRequests.delete(key);
      }
    }
    billing = value || {};
    offerPending(billing.pending);
    const offers = methods();
    const selected = paymentProvider.value;
    const canPay = billing.can_pay === true;
    const selectable = pending ? offers.filter(method => method.id === pending.provider) : offers;
    paymentProvider.replaceChildren(...selectable.map(method => new Option(providerNames[method.id], method.id)));
    paymentProvider.value = selectable.some(method => method.id === selected) ? selected : selectable.some(method => method.id === 'paypal') ? 'paypal' : selectable[0]?.id || '';
    paymentOptions.hidden = !canPay || !offers.length || (pending !== null && !checkoutLink.hidden);
    if (paymentOptions.hidden) discardCard();
    showProvider();
    const paidUntil = typeof billing.paid_until === 'string' ? new Date(billing.paid_until) : null;
    const paidLabel = paidUntil && Number.isFinite(paidUntil.getTime()) ? `Paid through ${paidUntil.toLocaleDateString('en-ZA', {dateStyle:'medium',timeZone:'Africa/Johannesburg'})}` : '';
    message(query('[data-signup-paid-until]'), paidLabel);
    const saved = billing.saved_payment;
    const label = saved?.kind === 'paypal' ? 'Saved PayPal payment method' : saved?.kind === 'card' ? 'Saved card' : '';
    const description = label && /^[0-9]{4}$/.test(saved.last_digits || '') ? `${label} ending in ${saved.last_digits}` : label;
    query('[data-signup-saved]').hidden = !label;
    query('[data-signup-saved-label]').textContent = description;
    const savedAmount = amountLabel(offers.find(method => method.id === 'paypal'));
    const walletEligible = saved?.kind !== 'paypal' || /^[A-Za-z0-9_-]{1,32}$/.test(billing.paypal?.fraudnet_source || '');
    topup.hidden = !savedAmount || !canPay || !walletEligible || !!(pending && (pending.mode !== 'saved' || !checkoutLink.hidden));
    topup.textContent = savedAmount ? `Top up 30 days · ${savedAmount}` : 'Top up 30 days';
    paymentArea.hidden = !(paidLabel || pending || label || (canPay && offers.length));
  }

  function displayStatus(status) {
    const state = status.payment_status;
    const plan = plans.get(status.plan);
    const url = typeof status.admin_url === 'string' && hostUrl.test(status.admin_url) ? status.admin_url : '';
    const ready = state === 'active' && url !== '';
    accountStatus.textContent = `${plan ? `${plan.name} plan. ` : ''}${ready ? 'Your PBX is ready.' : statuses[state] || 'Your application is being processed.'}`;
    adminLink.hidden = !ready;
    if (ready) adminLink.href = url;
    else adminLink.removeAttribute('href');
    const numbers = ready && Array.isArray(status.dids) ? status.dids.filter(number => /^\+?[0-9]{3,20}$/.test(number)) : [];
    message(dids, numbers.length ? `Incoming ${numbers.length === 1 ? 'number' : 'numbers'}: ${numbers.join(', ')}` : '');
    const retry = query('[data-new-087]');
    if (retry) {
      retry.hidden = !Array.isArray(status.choose_another_087);
      if (!retry.hidden) {
        const select = retry.querySelector('select');
        const picked = select.value;
        const offers = status.choose_another_087.filter(n => /^\+2787[0-9]{7}$/.test(n));
        select.replaceChildren(new Option('Choose one for me', ''), ...offers.map(n => new Option('0' + n.slice(3), n)));
        if (offers.includes(picked)) select.value = picked;
      }
    }
    showBilling(status.billing);
    window.clearTimeout(timer);
    if (pending || (!ready && ['awaiting_inventory', 'awaiting_payment', 'ready', 'active'].includes(state))) timer = window.setTimeout(pollStatus, 15000);
  }

  async function pollStatus() {
    if (!session) return;
    if (busy || document.hidden) {
      timer = window.setTimeout(pollStatus, 15000);
      return;
    }
    await run(async () => {
      try {
        await readStatus();
      } catch (failure) {
        if (session && failure.status !== 401) timer = window.setTimeout(pollStatus, 30000);
        throw failure;
      }
    }, true, true);
  }

  async function readStatus() {
    const current = session;
    const status = await api(`/registrations/${current.tenant}`, undefined, current.token);
    if (session === current) displayStatus(status);
  }

  function openAccount(data) {
    const tenant = data.tenant?.tenant_uuid;
    if (!uuid.test(tenant || '')
      || !/^[a-zA-Z0-9_.~-]{30,256}$/.test(data.access_token || '') || !data.registration) {
      throw new Error('The account service returned an invalid response. Try signing in.');
    }
    session = { tenant, token: data.access_token };
    show('account');
    displayStatus(data.registration);
  }

  async function payment(path, input, current = session) {
    if (!current || current !== session) throw new Error('Sign in again to continue.');
    const result = await api(`/registrations/${current.tenant}/${path}`, input, current.token);
    if (current !== session) throw new Error('Sign in again to continue.');
    return result;
  }

  async function startPayment(provider, mode, savePayment, current = session) {
    if (!current || current !== session) throw new Error('Sign in again to continue.');
    const key = `${current.tenant}:${provider}:${mode}`;
    const resuming = pending?.provider === provider && pending?.mode === mode;
    if (!checkoutRequests.has(key)) checkoutRequests.set(key, {
      id: resuming ? pending.checkout_uuid : crypto.randomUUID(),
      savePayment: resuming ? pending.save_payment === true : savePayment,
      paidThrough: billing.paid_until ? new Date(billing.paid_until).getTime() : 0
    });
    const previous = checkoutRequests.get(key);
    const input = { provider, mode, request_uuid: previous.id, save_payment: previous.savePayment };
    if (mode === 'saved' && billing.saved_payment?.kind === 'paypal') {
      const cmid = previous.cmid || crypto.randomUUID().replaceAll('-', '');
      if (!previous.cmid) await collectFraudNet(cmid, billing.paypal);
      previous.cmid = cmid;
      input.client_metadata_id = cmid;
    }
    return payment('checkout', input, current);
  }

  async function paymentResult(result, details) {
    if (result.state === 'paid') {
      checkoutRequests.clear();
      discardCard();
      await readStatus();
      message(notice, 'Payment confirmed. Your next 30 days have been added.');
      return;
    }
    if (['expired', 'reversed'].includes(result.state)) {
      checkoutRequests.clear();
      await readStatus();
      message(notice, result.state === 'expired' ? 'This checkout expired. You can start a new payment.' : 'This payment was reversed. Review your billing status before continuing.');
      return;
    }
    const info = {...details, ...result};
    if (info.checkout_url && !providerUrl(info.checkout_url, info.provider, info.order_id))
      throw new Error('We could not verify the payment address. Please try again.');
    offerPending(info);
    if (!checkoutLink.hidden) {
      discardCard();
      paymentOptions.hidden = true;
      checkoutLink.focus();
      message(notice, 'Checkout opens in a new tab. Return here to check your payment.');
    } else {
      message(notice, 'We are waiting for your payment provider to confirm this payment.');
    }
    window.clearTimeout(timer);
    timer = window.setTimeout(pollStatus, 15000);
  }

  async function completePayment(details, current = session) {
    const result = await payment('checkout/complete', { checkout_uuid: details.checkout_uuid }, current);
    await paymentResult(result, details);
  }

  function collectFraudNet(cmid, options) {
    if (!/^[A-Za-z0-9_-]{1,32}$/.test(options?.fraudnet_source || ''))
      throw new Error('Saved PayPal top-up is unavailable. Choose another payment method.');
    return new Promise((resolve, reject) => {
      const parameters = document.createElement('script');
      parameters.type = 'application/json';
      parameters.setAttribute('fncls', 'fnparams-dede7cc5-15fd-4c75-a9f4-36c430ee3a99');
      parameters.textContent = JSON.stringify({ f: cmid, s: options.fraudnet_source, sandbox: options.sandbox === true });
      document.head.querySelector('[fncls]')?.remove();
      const script = document.createElement('script');
      script.src = 'https://c.paypal.com/da/r/fb.js';
      if (/^[a-f0-9]{32}$/.test(cspNonce)) {
        parameters.nonce = cspNonce;
        script.nonce = cspNonce;
      }
      const timeout = window.setTimeout(retry, 12000);
      function retry() {
        window.clearTimeout(timeout);
        script.remove();
        parameters.remove();
        reject(new Error('The PayPal security check could not load. Please retry or choose a different method.'));
      }
      script.addEventListener('load', () => {
        window.clearTimeout(timeout);
        script.remove();
        resolve();
      }, { once: true });
      script.addEventListener('error', retry, { once: true });
      paymentScriptLoaded = true;
      document.head.append(parameters, script);
    });
  }

  function loadCardSdk(clientId) {
    if (window.paypal?.CardFields) return Promise.resolve();
    return new Promise((resolve, reject) => {
      const url = new URL('https://www.paypal.com/sdk/js');
      url.search = new URLSearchParams({ 'client-id': clientId, currency: 'USD', components: 'card-fields', intent: 'capture' });
      const script = document.createElement('script');
      script.src = url.href;
      if (/^[a-f0-9]{32}$/.test(cspNonce)) {
        script.nonce = cspNonce;
        script.dataset.cspNonce = cspNonce;
      }
      script.addEventListener('load', resolve, { once: true });
      script.addEventListener('error', () => {
        script.remove();
        reject(new Error('The PayPal card form could not load. Try PayPal checkout or another payment method.'));
      }, { once: true });
      paymentScriptLoaded = true;
      document.head.append(script);
    });
  }

  async function openCards() {
    const current = session;
    const clientId = billing.paypal?.client_id;
    if (cardFields || !/^[A-Za-z0-9_-]{12,256}$/.test(clientId || '')) return;
    await loadCardSdk(clientId);
    if (session !== current) return;
    let order = null;
    const fields = window.paypal?.CardFields?.({
      createOrder: async () => {
        order = await startPayment('paypal', 'card', saveCardOnSubmit, current);
        if (!uuid.test(order.checkout_uuid || '') || !/^[a-zA-Z0-9-]{8,40}$/.test(order.order_id || ''))
          throw new Error('PayPal could not prepare a card payment.');
        return order.order_id;
      },
      onApprove: async ({orderID}) => {
        if (!order || order.order_id !== orderID) throw new Error('PayPal could not verify this order.');
        await completePayment(order, current);
      },
      onCancel: () => {
        cardCancelled = true;
        message(notice, 'Payment approval was cancelled. You can try again when ready.');
      }
    });
    if (!fields?.isEligible()) throw new Error('Card entry is unavailable here. Try PayPal checkout or another payment method.');
    cardPanel.hidden = false;
    if (pending?.mode === 'card') {
      cardConsent.checked = pending.save_payment === true;
      cardConsent.disabled = true;
    }
    try {
      await Promise.all([
        fields.NameField().render('#signup-card-name'), fields.NumberField().render('#signup-card-number'),
        fields.ExpiryField().render('#signup-card-expiry'), fields.CVVField().render('#signup-card-cvv')
      ]);
    } catch {
      discardCard();
      throw new Error('The PayPal card fields could not load. Try PayPal checkout or another payment method.');
    }
    if (session === current) cardFields = fields;
  }

  document.querySelectorAll('[data-signup-nav]').forEach(button => button.addEventListener('click', () => {
    if (busy) return;
    message(error);
    message(notice);
    show(button.dataset.signupNav);
  }));

  inputs('register').slug.addEventListener('input', () => { slugEdited = true; });
  forms.register.querySelector('#signup-name').addEventListener('input', event => {
    if (slugEdited) return;
    inputs('register').slug.value = event.target.value.toLowerCase().normalize('NFKD')
      .replace(/[\u0300-\u036f]/g, '').replace(/[^a-z0-9]+/g, '-').replace(/^-/, '').slice(0, 40).replace(/-$/, '');
  });
  forms.register.addEventListener('submit', event => {
    event.preventDefault();
    if (busy) return;
    const input = Object.fromEntries(new FormData(forms.register));
    if (!input.preferred_did) delete input.preferred_did;
    input.accept_terms = inputs('register').accept_terms.checked;
    if (plans.get(input.plan)?.available !== true) return message(error, 'Choose an available plan.');
    run(async () => {
      await api('/registrations', input);
      inputs('login').email.value = input.email;
      inputs('register').password.value = '';
      show('verify');
      message(notice, 'If your email and PBX address are available, a code will arrive shortly. Check your spam folder if needed.');
    });
  });
  forms.verify.addEventListener('submit', event => {
    event.preventDefault();
    run(async () => {
      const data = await api('/registrations/confirm', {
        token: inputs('verify').token.value.trim().toLowerCase(), password: inputs('verify').password.value
      });
      forms.verify.reset();
      openAccount(data);
    });
  });
  forms.login.addEventListener('submit', event => {
    event.preventDefault();
    run(async () => {
      const data = await api('/registrations/session', Object.fromEntries(new FormData(forms.login)));
      inputs('login').password.value = '';
      openAccount(data);
      if (returnCheck && pending?.provider === 'paypal') {
        returnCheck = false;
        try {
          await completePayment(pending);
        } catch (failure) {
          if (failure.status === 401) {
            clearSession();
            show('login');
            message(notice, 'Your sign-in expired. Sign in again to continue.');
          } else {
            message(notice, 'Payment confirmation is pending. Use Check PayPal payment to try again.');
          }
        }
      }
      returnCheck = false;
    });
  });
  checkout.addEventListener('click', () => run(async () => {
    const provider = paymentProvider.value;
    if (!methods().some(method => method.id === provider)) throw new Error('Choose an available payment method.');
    const result = await startPayment(provider, 'hosted', !walletConsent.hidden && walletConsent.querySelector('input').checked);
    await paymentResult(result, { provider });
  }, true));
  paymentProvider.addEventListener('change', () => {
    discardCard();
    showProvider();
  });
  paymentComplete.addEventListener('click', () => run(() => completePayment(pending), true));
  cardStart.addEventListener('click', () => run(openCards, true));
  cardPay.addEventListener('click', () => run(async () => {
    if (!cardFields) return;
    cardCancelled = false;
    saveCardOnSubmit = !cardConsent.closest('label').hidden && cardConsent.checked;
    try {
      await cardFields.submit();
    } catch (failure) {
      if (failure?.status === 401) throw failure;
      if (!cardCancelled) throw new Error('The card payment could not complete. Check your details or choose another payment method.');
    }
  }, true));
  topup.addEventListener('click', () => run(async () => {
    const result = await startPayment('paypal', 'saved', false);
    await paymentResult(result, { provider: 'paypal' });
  }, true));
  query('[data-new-087] button')?.addEventListener('click', () => run(async () => {
    const chosen = query('[data-new-087] select').value;
    await payment('number', { preferred_did: chosen || null });
    await readStatus();
  }));
  removeMethod.addEventListener('click', () => run(async () => {
    await payment('payment-method/remove', {});
    await readStatus();
    message(notice, 'The saved payment method was removed.');
  }, true));
  refresh.addEventListener('click', () => run(readStatus, true));
  query('[data-signup-signout]').addEventListener('click', () => {
    clearSession();
    if (paymentScriptLoaded) return window.location.replace('/signup?signed-out=1');
    message(error);
    message(notice, 'You are signed out.');
    show('login');
  });
  planRetry.addEventListener('click', loadPlans);

  setControls(false);
  if (returned || cancelled) {
    window.history.replaceState(null, '', '/signup');
    show('login', false);
    message(notice, cancelled ? 'Checkout was cancelled. Sign in to return to billing.' : 'Back from checkout? Sign in to check your payment and PBX setup.');
  } else if (params.has('expired') || params.has('signed-out')) {
    window.history.replaceState(null, '', '/signup');
    show('login', false);
    message(notice, params.has('expired') ? 'Your sign-in expired. Sign in again to continue.' : 'You are signed out.');
  } else {
    show('register', false);
  }
  loadPlans();
})();
