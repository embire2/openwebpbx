(() => {
  'use strict';
  const form = document.querySelector('[data-user-wizard]');
  if (!form) return;
  const fields = form.elements;
  const steps = [...form.querySelectorAll('[data-user-step]')];
  const progress = form.closest('.user-wizard').querySelectorAll('.setup-steps li');
  const back = form.querySelector('[data-user-back]');
  const next = form.querySelector('[data-user-next]');
  const addEmail = form.querySelector('[data-user-email]');
  const submit = form.querySelector('[type="submit"]');
  let current = 0;

  function syncFields() {
    if (fields.preferred_did) {
      const choose = fields.did_mode.value === 'select';
      fields.preferred_did.closest('label').hidden = !choose;
      fields.preferred_did.disabled = !choose;
      fields.preferred_did.required = choose;
    }
    fields.voicemail_email.disabled = !fields.voicemail_enabled.checked;
    const minuteAlerts = fields.combined_minutes?.valueAsNumber > 0;
    fields.email.required = fields.send_welcome.checked || minuteAlerts;
    const message = minuteAlerts ? 'Enter an email address for calling minute alerts.' :
      'Enter an email address for the welcome email.';
    fields.email.setCustomValidity(fields.email.validity.valueMissing ? message : '');
    const needsEmail = fields.voicemail_enabled.checked && fields.voicemail_email.value !== 'None' && !fields.email.value;
    fields.voicemail_email.setCustomValidity(needsEmail ?
      'Add an email address or choose Do not send email.' : '');
    addEmail.hidden = !needsEmail;
  }

  function review() {
    const selected = field => field.selectedOptions[0]?.textContent || '';
    const values = {
      name: fields.name.value.trim(),
      number: fields.number.value || 'Automatic',
      department: selected(fields.department),
      mobile: fields.mobile.value || 'None',
      email: fields.email.value || 'None',
      send_welcome: fields.send_welcome.checked ? 'Send' : 'Do not send',
      did_mode: fields.did_mode.value === 'select' ? fields.preferred_did.value : selected(fields.did_mode),
      outgoing: 'Default outbound rules',
      combined_minutes: fields.combined_minutes?.value || 'Unlimited',
      timeout: fields.timeout.value + ' seconds',
      voicemail_email: fields.voicemail_enabled.checked ? 'On · ' + selected(fields.voicemail_email) : 'Off'
    };
    form.querySelectorAll('[data-user-review]').forEach(item => {
      item.textContent = values[item.dataset.userReview];
    });
    form.querySelector('.setup-review').hidden = false;
  }

  function show(index, focus = true) {
    current = index;
    const last = index === steps.length - 1;
    if (last) review();
    steps.forEach((step, i) => { step.hidden = i !== index; });
    progress.forEach((item, i) => {
      item.classList.toggle('active', i === index);
      item.classList.toggle('complete', i < index);
      if (i === index) item.setAttribute('aria-current', 'step');
      else item.removeAttribute('aria-current');
    });
    back.hidden = index === 0;
    next.hidden = last;
    submit.hidden = !last;
    if (focus) steps[index].querySelector('h3').focus();
  }

  function valid() {
    syncFields();
    for (let i = 0; i <= current; i++) {
      const invalid = steps[i].querySelector('input:invalid, select:invalid');
      if (!invalid) continue;
      if (i !== current) show(i);
      invalid.reportValidity();
      return false;
    }
    return true;
  }

  form.addEventListener('input', syncFields);
  form.addEventListener('change', syncFields);
  addEmail.addEventListener('click', () => { show(0, false); fields.email.focus(); });
  back.addEventListener('click', () => show(current - 1));
  next.addEventListener('click', () => { if (valid()) show(current + 1); });
  form.addEventListener('submit', event => {
    if (current !== steps.length - 1) {
      event.preventDefault();
      next.click();
    } else if (!valid() || submit.disabled) {
      event.preventDefault();
    } else {
      submit.disabled = true;
    }
  });
  window.addEventListener('pageshow', () => { submit.disabled = false; syncFields(); });
  syncFields();
  show(0, false);
  form.noValidate = true;
})();
