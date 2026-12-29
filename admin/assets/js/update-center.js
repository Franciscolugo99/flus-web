(function () {
  'use strict';

  const tabs = Array.from(document.querySelectorAll('[data-uc-tab]'));
  const panels = Array.from(document.querySelectorAll('[data-uc-panel]'));
  function activate(id) {
    tabs.forEach((t) => {
      if (t.dataset.ucTab === id) {
        t.classList.add('is-active');
        t.setAttribute('aria-selected', 'true');
      } else {
        t.classList.remove('is-active');
        t.setAttribute('aria-selected', 'false');
      }
    });
    panels.forEach((p) => {
      p.classList.toggle('is-active', p.dataset.ucPanel === id);
    });
    try { localStorage.setItem('flus_uc_tab', id); } catch (_e) {}
  }
  tabs.forEach((t) => t.addEventListener('click', () => activate(t.dataset.ucTab)));
  const urlTab = new URLSearchParams(location.search).get('tab');
  let saved = '';
  try { saved = localStorage.getItem('flus_uc_tab') || ''; } catch (_e) {}
  if (urlTab && panels.some((p) => p.dataset.ucPanel === urlTab)) activate(urlTab);
  else if (saved && panels.some((p) => p.dataset.ucPanel === saved)) activate(saved);

  // Modal de actualización individual
  const modal = document.getElementById('ucUpdateModal');
  document.querySelectorAll('[data-uc-open-update]').forEach((btn) => {
    btn.addEventListener('click', () => {
      if (!modal) return;
      document.getElementById('ucModalInstUid').value = btn.dataset.instUid || '';
      document.getElementById('ucModalLabel').textContent = btn.dataset.label || '';
      document.getElementById('ucModalCurrent').textContent = btn.dataset.current || '—';
      document.getElementById('ucModalCash').textContent = Number(btn.dataset.openCash || 0) > 0
        ? `Atención: hay ${btn.dataset.openCash} caja(s) abierta(s).`
        : 'Sin turnos abiertos.';
      modal.classList.add('is-open');
    });
  });
  document.querySelectorAll('[data-uc-close-modal]').forEach((btn) => {
    btn.addEventListener('click', () => {
      const target = btn.closest('.uc-modal');
      if (target) target.classList.remove('is-open');
    });
  });

  // Modal de confirmación sin alert/confirm nativo
  const confirmModal = document.getElementById('ucConfirmModal');
  document.querySelectorAll('[data-uc-confirm]').forEach((btn) => {
    btn.addEventListener('click', (e) => {
      if (!confirmModal) return;
      e.preventDefault();
      document.getElementById('ucConfirmText').textContent = btn.dataset.ucConfirm || '¿Confirmás esta acción?';
      const form = btn.closest('form');
      const okBtn = document.getElementById('ucConfirmYes');
      okBtn.onclick = () => {
        confirmModal.classList.remove('is-open');
        if (form) form.submit();
      };
      confirmModal.classList.add('is-open');
    });
  });

  // Filtrado en vivo de instalaciones
  const qInput = document.getElementById('ucFilterQ');
  const modSel = document.getElementById('ucFilterModality');
  const chSel = document.getElementById('ucFilterChannel');
  const stSel = document.getElementById('ucFilterStatus');
  function applyFilters() {
    const q = (qInput?.value || '').toLowerCase().trim();
    const mod = (modSel?.value || '').toLowerCase();
    const ch = (chSel?.value || '').toLowerCase();
    const st = (stSel?.value || '').toLowerCase();
    document.querySelectorAll('[data-uc-inst-row]').forEach((row) => {
      const matchQ = !q || (row.dataset.search || '').toLowerCase().includes(q);
      const matchM = !mod || (row.dataset.modality || '').toLowerCase() === mod;
      const matchC = !ch || (row.dataset.channel || '').toLowerCase() === ch;
      const matchS = !st || (row.dataset.status || '').toLowerCase() === st;
      row.style.display = (matchQ && matchM && matchC && matchS) ? '' : 'none';
    });
  }
  [qInput, modSel, chSel, stSel].forEach((el) => el && el.addEventListener('input', applyFilters));
})();
