(() => {
  'use strict';
  document.querySelectorAll('[data-did-wizard]').forEach(form => {
    const steps = [...form.querySelectorAll('[data-did-step]')];
    const field = name => form.elements.namedItem(name);
    const destination = field('destination');
    const hours = field('hours_mode');
    const external = form.querySelector('[data-did-external]');
    const outsideExternal = form.querySelector('[data-did-outside-external]');
    const office = form.querySelector('[data-did-office]');
    const schedule = form.querySelector('[data-did-schedule]');
    const review = form.querySelector('[data-did-review]');
    const schedulePanel = form.querySelector('[data-did-scheduled]');
    const scheduleRows = schedulePanel.querySelector('[data-did-scheduled-rows]');
    const scheduleTemplate = schedulePanel.querySelector('[data-did-scheduled-template]');
    const addSchedule = schedulePanel.querySelector('[data-did-scheduled-add]');
    const scheduledRows = () => [...scheduleRows.querySelectorAll('[data-did-scheduled-row]')];
    const rowField = (row, name) => row.querySelector(`[data-did-scheduled-field="${name}"]`);
    let step = 0;
    const selected = name => field(name)?.selectedOptions?.[0]?.textContent.trim() || '';
    const group = (element, visible) => {
      element.hidden = !visible;
      element.querySelectorAll('input,select').forEach(input => { input.disabled = !visible; });
    };
    const updateScheduled = () => {
      const rows = scheduledRows();
      addSchedule.disabled = rows.length >= Number(schedulePanel.dataset.limit);
      rows.forEach((row, index) => {
        row.querySelectorAll('[data-did-scheduled-field]').forEach(input => {
          input.name = `scheduled_routes[${index}][${input.dataset.didScheduledField}]`;
        });
        row.querySelector('[data-did-scheduled-remove]').hidden = false;
        const external = rowField(row, 'destination').value === 'External:';
        const number = rowField(row, 'external');
        row.querySelector('[data-did-scheduled-external]').hidden = !external;
        number.disabled = !external;
        number.required = external;
        const start = rowField(row, 'start_at');
        const end = rowField(row, 'end_at');
        end.setCustomValidity(start.value && end.value && end.value <= start.value ? 'Choose an end time after the start.' : '');
      });
      return rows;
    };
    const update = () => {
      const rows = updateScheduled();
      const callback = destination.value.startsWith('CallMeBack:');
      const setupCallback = destination.value === 'CallMeBack:setup';
      group(external, destination.value === 'External:');
      field('external').required = destination.value === 'External:';
      schedule.hidden = callback;
      form.querySelector('[data-did-callback]').hidden = !callback || setupCallback;
      form.querySelector('[data-did-callback-setup]').hidden = !setupCallback;
      const newCallbackSetup = setupCallback && form.dataset.newDid === 'true';
      if (newCallbackSetup) field('enabled').checked = false;
      field('enabled').disabled = newCallbackSetup;
      group(office, !callback && hours.value === 'office');
      group(outsideExternal, !callback && hours.value === 'office' && field('outside').value === 'External:');
      field('outside_external').required = !callback && hours.value === 'office' && field('outside').value === 'External:';
      const lines = [
        ['Number', field('number').value.trim() || 'Otherwise unassigned numbers'],
        ['Provider', selected('trunk_id')],
        ['Number format', selected('number_country')],
        ['Destination', setupCallback ? 'Set up Call Me Back next; existing destination stays until ready' : destination.value === 'External:' ? `External number · ${field('external').value.trim()}` : selected('destination')],
        ['Schedule', setupCallback ? 'Existing routing retained during setup' : callback ? 'Call Me Back · all day' : hours.value === 'office' ? `Office hours · ${selected('office_department')}` : 'All day'],
        ['Incoming calls', field('enabled').checked ? 'Enabled' : 'Off']
      ];
      for (const row of rows) {
        const target = rowField(row, 'destination');
        const label = target.value === 'External:' ? rowField(row, 'external').value : target.selectedOptions[0]?.textContent.trim() || '';
        const start = rowField(row, 'start_at').value.replace('T', ' ');
        const end = rowField(row, 'end_at').value.replace('T', ' ');
        lines.push(['Scheduled destination', `${start} to ${end} · ${label}`]);
      }
      const recording = form.querySelector('input[type="checkbox"][name="record_all_calls"]');
      if (recording) lines.push(['Record All Calls', recording.checked ? 'On' : 'Off']);
      if (!callback && hours.value === 'office') lines.push(['When closed', field('outside').value === 'External:' ? `External number · ${field('outside_external').value.trim()}` : selected('outside')]);
      if (form.querySelector('[data-did-holiday]')) lines.push(['Holidays', callback ? 'Saved for normal routing' : 'Existing holiday routing is retained']);
      const list = document.createElement('dl');
      lines.forEach(([label, value]) => {
        const row = document.createElement('div');
        const title = document.createElement('dt');
        const text = document.createElement('dd');
        title.textContent = label; text.textContent = value;
        row.append(title, text); list.append(row);
      });
      review.replaceChildren(list);
    };
    const valid = index => {
      const invalid = [...steps[index].querySelectorAll('input,select')].find(input => !input.disabled && !input.checkValidity());
      if (!invalid) return true;
      invalid.reportValidity(); invalid.focus(); return false;
    };
    const show = (index, focus = true) => {
      step = index;
      steps.forEach((panel, i) => { panel.hidden = i !== step; });
      form.querySelectorAll('[data-did-progress]').forEach((item, i) => {
        item.classList.toggle('is-current', i === step);
        if (i === step) item.setAttribute('aria-current', 'step'); else item.removeAttribute('aria-current');
      });
      update();
      if (focus) steps[step].querySelector('h3').focus();
    };
    form.querySelectorAll('[data-did-navigation],[data-did-back]').forEach(button => { button.hidden = false; });
    form.querySelectorAll('[data-did-next]').forEach(button => button.addEventListener('click', () => { update(); if (valid(step)) show(step + 1); }));
    form.querySelectorAll('[data-did-back]').forEach(button => button.addEventListener('click', () => show(Math.max(0, step - 1))));
    addSchedule.hidden = false;
    addSchedule.addEventListener('click', () => {
      if (addSchedule.disabled) return;
      scheduleRows.append(scheduleTemplate.content.cloneNode(true));
      update();
      rowField(scheduledRows().at(-1), 'start_at').focus();
    });
    scheduleRows.addEventListener('click', event => {
      if (!event.target.closest('[data-did-scheduled-remove]')) return;
      event.target.closest('[data-did-scheduled-row]').remove();
      update();
      addSchedule.focus();
    });
    form.addEventListener('input', update);
    form.addEventListener('change', update);
    // Validate the visible step ourselves so browser validation can focus errors.
    form.noValidate = true;
    form.addEventListener('submit', event => {
      update();
      for (let i = 0; i < 2; i++) {
        if ([...steps[i].querySelectorAll('input,select')].some(input => !input.disabled && !input.checkValidity())) {
          event.preventDefault(); show(i); valid(i); return;
        }
      }
      if (step < 2) { event.preventDefault(); show(step + 1); }
    });
    show(0, false);
  });
})();
