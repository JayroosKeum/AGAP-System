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
  buttons.forEach(button => button.addEventListener('click', async () => {
    if (pending) return;
    clearErrors(); setBusy(true); message.hidden = true;
    const data = new FormData(form); data.set('action', button.dataset.qgAction);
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
