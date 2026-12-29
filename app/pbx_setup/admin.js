(() => {
  'use strict';
  const extension = document.querySelector('[data-extension-number]');
  const automatic = document.querySelector('[data-auto-extension]');
  extension?.addEventListener('input', () => { if (automatic) automatic.checked = extension.value.trim() === ''; });
  automatic?.addEventListener('change', () => {
    if (automatic.checked) extension.value = automatic.form.elements.suggested_number.value;
  });
  document.querySelectorAll('[data-panel]').forEach(panel => { panel.hidden = panel.dataset.panel !== 'general'; });
  document.querySelectorAll('[data-tab]').forEach(button => button.addEventListener('click', () => {
    const form = button.closest('form');
    form.querySelectorAll('[data-panel]').forEach(panel => { panel.hidden = panel.dataset.panel !== button.dataset.tab; });
    form.querySelectorAll('[data-edit-only]').forEach(control => { control.hidden = button.dataset.tab === 'call-log'; });
    form.querySelectorAll('[data-tab]').forEach(tab => { tab.classList.toggle('selected', tab === button); tab.setAttribute('aria-selected', String(tab === button)); });
  }));
  if (location.hash === '#call-log') document.querySelector('[data-tab="call-log"]')?.click();
  if (location.hash === '#provisioning') document.querySelector('[data-tab="provisioning"]')?.click();
  const pools = document.querySelectorAll('[data-minute-mode]');
  const shared = document.querySelector('[data-minute-pool="combined"] [data-minute-mode]');
  const refreshLimits = () => {
    let needsEmail = false;
    pools.forEach(mode => {
      const section = mode.closest('[data-minute-pool]');
      const field = section.querySelector('input');
      const inactive = mode !== shared && shared?.value === 'limited';
      section.hidden = inactive;
      mode.disabled = inactive;
      field.disabled = inactive || mode.value !== 'limited';
      const limited = !field.disabled;
      const usage = section.querySelector('[data-minute-usage]');
      if (usage) usage.hidden = !limited;
      field.required = limited;
      field.closest('label').hidden = !limited;
      if (limited && field.valueAsNumber > 0) needsEmail = true;
    });
    const email = pools[0]?.form.elements.email;
    if (email) email.required = needsEmail;
  };
  pools.forEach(mode => {
    mode.addEventListener('change', refreshLimits);
    mode.closest('[data-minute-pool]').querySelector('input').addEventListener('input', refreshLimits);
  });
  if (pools.length) {
    refreshLimits();
    const form = pools[0].form;
    form.addEventListener('invalid', event => {
      const panel = form.querySelector(':invalid:not(fieldset)')?.closest('[data-panel]');
      if (panel?.hidden) form.querySelector('[data-tab="' + panel.dataset.panel + '"]')?.click();
    }, true);
    if (location.hash === '#minutes') form.querySelector('[data-tab="minutes"]')?.click();
  }
  document.querySelectorAll('[data-destination]').forEach(select => {
    const update = () => { const field = select.closest('label').nextElementSibling; if (field?.dataset.external !== undefined) field.hidden = select.value !== 'External:'; };
    select.addEventListener('change', update); update();
  });
  document.querySelectorAll('[data-search]').forEach(input => input.addEventListener('input', () => {
    const term = input.value.toLocaleLowerCase();
    document.querySelectorAll('[data-search-row]').forEach(row => { row.hidden = !row.textContent.toLocaleLowerCase().includes(term); });
  }));
  document.querySelectorAll('[data-authentication]').forEach(select => {
    const update = () => select.closest('form').querySelectorAll('[data-password-auth]').forEach(field => { field.hidden = select.value !== 'password'; });
    select.addEventListener('change', update); update();
  });
  document.querySelectorAll('[data-group-hours-action],[data-hours-action]').forEach(select => {
    const group = select.hasAttribute('data-group-hours-action');
    const fields = select.closest('form').querySelector(group ? '[data-group-hours-fields]' : '[data-hours-fields]');
    if (!fields) return;
    const update = () => {
      const editing = select.value === 'save';
      fields.hidden = !editing;
      fields.querySelectorAll('input,select,textarea,button').forEach(input => { input.disabled = !editing; });
    };
    select.addEventListener('change', update); update();
  });
  document.querySelectorAll('form').forEach(form => form.addEventListener('submit', event => {
    const hours = form.querySelector('[data-group-hours-action],[data-hours-action]');
    if (hours?.value === 'delete' && !window.confirm('Delete this company’s office hours, breaks, holidays and temporary opening override? The group will remain open at all times.')) { event.preventDefault(); return; }
  }));
})();
