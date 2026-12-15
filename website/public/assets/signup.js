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
  const adminLink = query('[data-signup-admin]');
  const refresh = query('[data-signup-refresh]');
  const dids = query('[data-signup-dids]');
  const accountStatus = query('[data-signup-state]');
  const params = new URLSearchParams(window.location.search);
  const prices = new Intl.NumberFormat('en-ZA', { style: 'currency', currency: 'ZAR', maximumFractionDigits: 2, minimumFractionDigits: 0 });
  const requestedPlan = params.get('plan') || 'free';
  const statuses = {
    awaiting_inventory: 'Waiting for a phone number to be assigned to your PBX.',
    awaiting_payment: 'Payment pending. You can complete payment through Whop.',
    ready: 'Preparing your PBX and phone service.',
    active: 'Finishing your secure PBX address.',
    suspended: 'This subscription is suspended. Contact support for help.',
    expired: 'This subscription has expired. Contact support for help.'
  };
  const hostUrl = /^https:\/\/[a-z0-9][a-z0-9-]{1,38}[a-z0-9]\.openwebpbx\.com\/admin\/?$/;
  const checkoutUrl = /^https:\/\/whop\.com\/checkout\/ch_[a-zA-Z0-9]{5,60}\/?$/;
  let panel = 'register';
  let plans = new Map();
  let session = null;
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
    panel = next;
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
    [checkout, refresh].forEach(button => { button.disabled = disabled; });
  }

  function clearSession() {
    session = null;
    window.clearTimeout(timer);
    adminLink.removeAttribute('href');
    checkoutLink.removeAttribute('href');
    adminLink.hidden = true;
    checkoutLink.hidden = true;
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

  function displayStatus(status) {
    const state = status.payment_status;
    const plan = plans.get(status.plan);
    const url = typeof status.admin_url === 'string' && hostUrl.test(status.admin_url) ? status.admin_url : '';
    const ready = state === 'active' && url !== '';
    const pay = status.plan !== 'free' && ['awaiting_inventory', 'awaiting_payment'].includes(state);
    accountStatus.textContent = `${plan ? `${plan.name} plan. ` : ''}${ready ? 'Your PBX is ready.' : statuses[state] || 'Your application is being processed.'}`;
    adminLink.hidden = !ready;
    if (ready) adminLink.href = url;
    else adminLink.removeAttribute('href');
    const numbers = ready && Array.isArray(status.dids) ? status.dids.filter(number => /^\+?[0-9]{3,20}$/.test(number)) : [];
    message(dids, numbers.length ? `Incoming ${numbers.length === 1 ? 'number' : 'numbers'}: ${numbers.join(', ')}` : '');
    if (!pay) checkoutLink.removeAttribute('href');
    checkoutLink.hidden = !pay || !checkoutLink.hasAttribute('href');
    checkout.hidden = !pay || !checkoutLink.hidden;
    window.clearTimeout(timer);
    if (!ready && ['awaiting_inventory', 'awaiting_payment', 'ready', 'active'].includes(state)) timer = window.setTimeout(pollStatus, 15000);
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
    if (!/^[a-f0-9]{8}(?:-[a-f0-9]{4}){3}-[a-f0-9]{12}$/.test(tenant || '')
      || !/^[a-zA-Z0-9_.~-]{30,256}$/.test(data.access_token || '') || !data.registration) {
      throw new Error('The account service returned an invalid response. Try signing in.');
    }
    session = { tenant, token: data.access_token };
    show('account');
    displayStatus(data.registration);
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
    });
  });
  checkout.addEventListener('click', () => run(async () => {
    const current = session;
    const result = await api(`/registrations/${current.tenant}/checkout`, {}, current.token);
    if (session !== current) return;
    if (!checkoutUrl.test(result.checkout_url || '')) throw new Error('We could not verify the Whop checkout address. Please try again.');
    checkoutLink.href = result.checkout_url;
    checkoutLink.hidden = false;
    checkout.hidden = true;
    checkoutLink.focus();
    message(notice, 'Checkout opens in a new tab. After you pay, return here to check the status of your PBX.');
  }, true));
  refresh.addEventListener('click', () => run(readStatus, true));
  query('[data-signup-signout]').addEventListener('click', () => {
    clearSession();
    message(error);
    message(notice, 'You are signed out.');
    show('login');
  });
  planRetry.addEventListener('click', loadPlans);

  setControls(false);
  if (params.get('checkout') === 'returned') {
    show('login', false);
    message(notice, 'Back from checkout? Sign in to check your payment and PBX setup.');
  } else {
    show('register', false);
  }
  loadPlans();
})();
