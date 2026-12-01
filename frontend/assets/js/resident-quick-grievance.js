(() => {
  'use strict';
  const form = document.getElementById('quickGrievanceForm');
  if (!form) return;
  const buttons = [...form.querySelectorAll('[data-qg-action]')];
  const message = document.getElementById('qgMessage');
  let pending = false;
  const setBusy = (busy) => { pending = busy; buttons.forEach(b => { b.disabled = busy; b.setAttribute('aria-busy', String(busy)); }); };
  const clearErrors = () => form.querySelectorAll('[data-error-for]').forEach(el => { el.textContent = ''; });
  const show = (text, type = 'error') => { message.hidden = false; message.className = `qg-message ${type}`; message.textContent = text; };
  const key = () => (crypto.randomUUID ? crypto.randomUUID() : `${Date.now()}-${Math.random()}`);
  const validateQuickGrievance = (action) => {
    const errors = {};
    const val = (name) => String(form.elements[name]?.value || '').trim();
    if (!val('respondent_first_name')) errors.respondent_first_name = 'Enter the respondent’s first name.';
    if (!val('respondent_last_name')) errors.respondent_last_name = 'Enter the respondent’s last name.';
    if (val('narrative').length < 10) errors.narrative = 'Describe what happened in at least 10 characters.';
    if (action === 'submit') {
      if (!val('respondent_address')) errors.respondent_address = 'Enter the respondent’s address.';
      if (!val('incident_location')) errors.incident_location = 'Enter the incident location.';
      const incDate = val('incident_date');
      const todayIso = new Date().toISOString().slice(0, 10);
      if (!incDate || incDate > todayIso) errors.incident_date = 'Enter a valid incident date that is not in the future.';
      if (!form.elements.incident_time_unknown?.checked && !val('incident_time')) errors.incident_time = 'Enter the incident time or mark it unknown.';
      if (!form.elements.privacy_ack?.checked) errors.privacy_ack = 'Confirm the privacy notice before submitting.';
    }
    return errors;
  };
  buttons.forEach(button => button.addEventListener('click', async () => {
    if (pending) return;
    const action = button.dataset.qgAction || 'draft';
    clearErrors();
    message.hidden = true;
    const clientErrors = validateQuickGrievance(action);
    if (Object.keys(clientErrors).length > 0) {
      let firstInvalid = null;
      Object.entries(clientErrors).forEach(([field, text]) => {
        const errEl = form.querySelector(`[data-error-for="${CSS.escape(field)}"]`);
        if (errEl) errEl.textContent = text;
        if (!firstInvalid && form.elements[field]) firstInvalid = form.elements[field];
      });
      show(action === 'submit'
        ? 'Complete all required grievance details before submitting for BPSO review.'
        : 'Add the respondent name and a short incident summary (at least 10 characters) before saving.');
      firstInvalid?.focus?.();
      return;
    }
    setBusy(true);
    const data = new FormData(form); data.set('action', action);
    try {
      const response = await fetch('../../../backend/api/complaints/quick-grievance.php', {
        method: 'POST', headers: {'Accept':'application/json','X-Requested-With':'XMLHttpRequest','X-CSRF-Token':data.get('csrf_token'),'X-AGAP-Idempotency-Key':key()}, body:data
      });
      const result = await response.json();
      if (!response.ok || !result.success) {
        Object.entries(result.errors || {}).forEach(([field, text]) => { const el=form.querySelector(`[data-error-for="${CSS.escape(field)}"]`); if(el) el.textContent=String(text); });
        throw new Error(result.message || 'Unable to save the grievance.');
      }
      show(result.message, 'success');
      window.location.assign(result.is_draft ? `quick-grievance.php?id=${encodeURIComponent(result.complaint_id)}&saved=1` : 'dashboard.php?quick=submitted');
    } catch (error) { show(error instanceof Error ? error.message : 'Unable to save the grievance.'); setBusy(false); }
  }));
  const unknown = form.elements.incident_time_unknown, time = form.elements.incident_time;
  const syncTime = () => { if (unknown?.checked) { time.value=''; time.disabled=true; } else if(time) time.disabled=false; };
  unknown?.addEventListener('change', syncTime); syncTime();
})();
