(function () {
  'use strict';

  // Tema claro/oscuro persistente (por defecto oscuro de FLUS Admin)
  const themeBtn = document.getElementById('ucThemeToggle');
  function applyTheme(t) {
    if (t === 'light') {
      document.documentElement.setAttribute('data-theme', 'light');
      if (themeBtn) themeBtn.textContent = 'Modo oscuro';
    } else {
      document.documentElement.setAttribute('data-theme', 'dark');
      if (themeBtn) themeBtn.textContent = 'Modo claro';
    }
    try { localStorage.setItem('flus_admin_theme', t); } catch (_e) {}
  }
  let savedTheme = 'dark';
  try { savedTheme = localStorage.getItem('flus_admin_theme') || 'dark'; } catch (_e) {}
  applyTheme(savedTheme);
  if (themeBtn) {
    themeBtn.addEventListener('click', () => {
      const cur = document.documentElement.getAttribute('data-theme') === 'light' ? 'light' : 'dark';
      applyTheme(cur === 'light' ? 'dark' : 'light');
    });
  }

  // Pestañas
  const tabs = Array.from(document.querySelectorAll('[data-uc-tab]'));
  const panels = Array.from(document.querySelectorAll('[data-uc-panel]'));
  function activate(id) {
    tabs.forEach((t) => {
      const active = t.dataset.ucTab === id;
      t.classList.toggle('is-active', active);
      t.setAttribute('aria-selected', active ? 'true' : 'false');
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

  // Cerrar modales
  document.querySelectorAll('[data-uc-close-modal]').forEach((btn) => {
    btn.addEventListener('click', () => {
      const target = btn.closest('.uc-modal');
      if (target) target.classList.remove('is-open');
    });
  });

  // Modal de actualización individual
  const modal = document.getElementById('ucUpdateModal');
  document.querySelectorAll('[data-uc-open-update]').forEach((btn) => {
    btn.addEventListener('click', () => {
      if (!modal) return;
      document.getElementById('ucModalInstUid').value = btn.dataset.instUid || '';
      document.getElementById('ucModalLabel').textContent = btn.dataset.label || '';
      document.getElementById('ucModalCurrent').textContent = btn.dataset.current || '—';
      document.getElementById('ucModalCash').textContent = Number(btn.dataset.openCash || 0) > 0
        ? `Atención: hay ${btn.dataset.openCash} caja(s) abierta(s). Con «cuando cierre la última caja» no se interrumpen las ventas.`
        : 'Sin turnos abiertos.';
      modal.classList.add('is-open');
    });
  });

  // Modal de registrar comercio
  const provModal = document.getElementById('ucProvisionModal');
  document.querySelectorAll('[data-uc-open-provision]').forEach((btn) => {
    btn.addEventListener('click', () => {
      if (provModal) provModal.classList.add('is-open');
    });
  });

  // Modal configurar instalación
  const editModal = document.getElementById('ucEditInstModal');
  document.querySelectorAll('[data-uc-open-edit-inst]').forEach((btn) => {
    btn.addEventListener('click', () => {
      if (!editModal) return;
      document.getElementById('ucEditInstUid').value = btn.dataset.instUid || '';
      document.getElementById('ucRotateInstUid').value = btn.dataset.instUid || '';
      document.getElementById('ucEditInstLabel').value = btn.dataset.label || '';
      document.getElementById('ucEditInstChannel').value = btn.dataset.channel || 'lab';
      document.getElementById('ucEditInstPilot').checked = btn.dataset.pilot === '1';
      document.getElementById('ucEditInstPaused').checked = btn.dataset.paused === '1';
      const cli = document.getElementById('ucEditInstClient');
      if (cli) cli.value = btn.dataset.clientId || '0';
      editModal.classList.add('is-open');
    });
  });

  // Modal timeline de pasos
  const tlModal = document.getElementById('ucTimelineModal');
  const tlList = document.getElementById('ucTimelineList');
  const tlSub = document.getElementById('ucTimelineSub');
  const stateNames = {
    pending: 'Pendiente',
    authorized: 'Autorizada',
    checking_compatibility: 'Comprobando',
    waiting_schedule: 'Programada',
    waiting_cash_close: 'Esperando cierre de caja',
    downloading: 'Descargando',
    verifying: 'Verificando firma e integridad',
    preparing: 'Preparando archivos',
    backing_up: 'Creando respaldo',
    maintenance: 'Modo mantenimiento',
    migrating: 'Actualizando datos',
    reconciling: 'Conciliando',
    activating: 'Activando nueva versión',
    verifying_health: 'Verificando funcionamiento',
    completed: 'Completada',
    failed: 'Fallida',
    cancelled: 'Cancelada',
    recovering: 'Recuperando',
    recovery_completed: 'Recuperada correctamente',
    intervention_required: 'Requiere atención manual',
  };
  document.querySelectorAll('[data-uc-open-timeline]').forEach((btn) => {
    btn.addEventListener('click', () => {
      if (!tlModal || !tlList) return;
      if (tlSub) tlSub.textContent = btn.dataset.jobTitle || '';
      tlList.innerHTML = '';
      let events = [];
      try { events = JSON.parse(btn.dataset.events || '[]'); } catch (_e) { events = []; }
      if (!Array.isArray(events) || events.length === 0) {
        const li = document.createElement('li');
        li.textContent = 'Todavía no hay eventos registrados para este trabajo.';
        tlList.appendChild(li);
      } else {
        events.forEach((ev) => {
          const li = document.createElement('li');
          const strong = document.createElement('strong');
          strong.textContent = stateNames[ev.state] || ev.state || 'Evento';
          const meta = document.createElement('div');
          meta.className = 'uc-muted';
          meta.textContent = [ev.created_at || '', ev.detail || ''].filter(Boolean).join(' · ');
          li.append(strong, meta);
          tlList.appendChild(li);
        });
      }
      tlModal.classList.add('is-open');
    });
  });

  // Botón copiar secreto una sola vez
  function enableCopy(buttonId, fieldId, message) {
    const btn = document.getElementById(buttonId);
    const field = document.getElementById(fieldId);
    const status = document.getElementById('ucCopyStatus');
    if (!btn || !field || !status) return;
    btn.addEventListener('click', async () => {
      let copied = false;
      try {
        await navigator.clipboard.writeText(field.value);
        copied = true;
      } catch (_) {
        field.focus();
        field.select();
        try { copied = document.execCommand('copy'); } catch (_) {}
      }
      status.textContent = copied ? message : 'Seleccionamos el texto. Copialo manualmente.';
    });
  }
  enableCopy('ucCopyKeyBtn', 'ucSecretValue', 'Clave copiada.');
  enableCopy('ucCopySecretBtn', 'ucSecretTextarea', 'Plantilla copiada. Completá los datos antes de usarla.');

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
