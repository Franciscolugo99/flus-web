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

  // Metadata de releases y compatibilidad embebida por Admin
  let ucMeta = { releases: {}, compat: {}, stages: [] };
  const metaEl = document.getElementById('ucMetaData');
  if (metaEl) {
    try { ucMeta = JSON.parse(metaEl.textContent || '{}'); } catch (_e) {}
  }

  // Modal de actualización individual (con radios, compatibilidad y garantías)
  const modal = document.getElementById('ucUpdateModal');
  const relSelect = document.getElementById('ucModalRelease');
  const schedWrap = document.getElementById('ucScheduleWrap');
  const schedInput = document.getElementById('ucModalScheduledFor');
  const preserveChk = document.getElementById('ucModalPreserveCash');
  const preserveLbl = document.getElementById('ucOpenCashLabel');
  const preserveNote = document.getElementById('ucModalOpenCashNote');

  function syncScheduleUI() {
    const mode = modal?.querySelector('input[name="schedule_mode"]:checked')?.value || 'after_cash_close';
    if (schedWrap) schedWrap.style.display = mode === 'scheduled' ? '' : 'none';
    if (schedInput) schedInput.required = mode === 'scheduled';
  }
  modal?.querySelectorAll('input[name="schedule_mode"]').forEach((r) => r.addEventListener('change', syncScheduleUI));

  function syncReleasePreview() {
    if (!modal || !relSelect) return;
    const instUid = document.getElementById('ucModalInstUid')?.value || '';
    const relId = relSelect.value || '';
    const rMeta = (ucMeta.releases && ucMeta.releases[relId]) || null;
    const cMeta = (ucMeta.compat && ucMeta.compat[instUid] && ucMeta.compat[instUid][relId]) || null;

    if (rMeta) {
      document.getElementById('ucPrevMaint').textContent = rMeta.requires_maintenance ? 'Sí (breve pausa)' : 'No';
      document.getElementById('ucPrevDowntime').textContent = rMeta.estimated_downtime_label || '—';
      document.getElementById('ucPrevCounts').textContent = `${rMeta.files_count || 0} archivo(s) · ${rMeta.migrations_count || 0} migración(es)`;
      document.getElementById('ucPrevReqs').textContent = `PHP ≥ ${rMeta.php_min || '8.2'} · MariaDB ≥ ${rMeta.mariadb_min || '10.4'}`;
      document.getElementById('ucPrevNotes').textContent = rMeta.release_notes ? `Cambios: ${rMeta.release_notes}` : 'Sin notas de cambios.';
    }
    if (preserveChk && preserveNote && preserveLbl) {
      const supported = !!(cMeta && cMeta.open_cash_supported);
      preserveChk.disabled = !supported;
      if (!supported) preserveChk.checked = false;
      preserveLbl.classList.toggle('is-disabled', !supported);
      preserveNote.textContent = supported
        ? 'Compatible con este paquete y el agente instalado.'
        : ((cMeta && cMeta.open_cash_reason) || 'El paquete o el agente aún no soporta conservar turnos abiertos.');
    }
  }
  relSelect?.addEventListener('change', syncReleasePreview);

  document.querySelectorAll('[data-uc-open-update]').forEach((btn) => {
    btn.addEventListener('click', () => {
      if (!modal) return;
      const uid = btn.dataset.instUid || '';
      document.getElementById('ucModalInstUid').value = uid;
      document.getElementById('ucModalUidText').textContent = uid;
      document.getElementById('ucModalLabel').textContent = btn.dataset.label || '';
      document.getElementById('ucModalCurrent').textContent = btn.dataset.current || '—';
      document.getElementById('ucModalAvailable').textContent = btn.dataset.available || '—';
      document.getElementById('ucModalLastSeen').textContent = btn.dataset.lastSeen || '—';
      document.getElementById('ucModalStatus').textContent = btn.dataset.statusLabel || 'Actualización disponible';
      const cashN = Number(btn.dataset.openCash || 0);
      document.getElementById('ucModalCashCount').textContent = cashN > 0 ? `${cashN} abierta(s)` : 'Cerradas';
      const defaultRadio = modal.querySelector('input[name="schedule_mode"][value="after_cash_close"]');
      if (defaultRadio) defaultRadio.checked = true;
      // Seleccionar primera release compatible de upgrade si existe
      if (relSelect && ucMeta.compat && ucMeta.compat[uid]) {
        const opt = Array.from(relSelect.options).find((o) => {
          const cm = ucMeta.compat[uid][o.value];
          return cm && cm.compatible && cm.is_upgrade;
        });
        if (opt) relSelect.value = opt.value;
      }
      syncScheduleUI();
      syncReleasePreview();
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

  // Modal timeline de 12 etapas + eventos
  const tlModal = document.getElementById('ucTimelineModal');
  const tlList = document.getElementById('ucTimelineList');
  const tlSub = document.getElementById('ucTimelineSub');
  const tlDur = document.getElementById('ucTimelineDur');
  const tlGrid = document.getElementById('ucStagesGrid');
  const stateNames = {
    pending: 'Programada',
    authorized: 'Autorizada',
    checking_compatibility: 'Esperando condiciones',
    waiting_schedule: 'Programada',
    waiting_cash_close: 'Esperando cierre de caja',
    downloading: 'Descargando',
    verifying: 'Verificando',
    preparing: 'Verificando',
    backing_up: 'Creando respaldo',
    maintenance: 'En mantenimiento',
    migrating: 'Aplicando migraciones',
    reconciling: 'Aplicando migraciones',
    activating: 'Actualizando',
    verifying_health: 'Comprobando funcionamiento',
    completed: 'Completada',
    failed: 'Requiere intervención',
    cancelled: 'Cancelada',
    recovering: 'Recuperando versión anterior',
    recovery_completed: 'Recuperada correctamente',
    intervention_required: 'Requiere intervención',
  };
  document.querySelectorAll('[data-uc-open-timeline]').forEach((btn) => {
    btn.addEventListener('click', () => {
      if (!tlModal || !tlList) return;
      if (tlSub) tlSub.textContent = btn.dataset.jobTitle || '';
      if (tlDur) tlDur.textContent = btn.dataset.jobDuration ? `Duración: ${btn.dataset.jobDuration}` : '';
      const curState = btn.dataset.jobState || '';
      let events = [];
      try { events = JSON.parse(btn.dataset.events || '[]'); } catch (_e) { events = []; }
      const seenStates = new Set(events.map((ev) => ev.state));
      if (curState) seenStates.add(curState);

      if (tlGrid && Array.isArray(ucMeta.stages)) {
        tlGrid.innerHTML = '';
        ucMeta.stages.forEach((st, idx) => {
          const div = document.createElement('div');
          div.className = 'uc-stage';
          const isActive = st.states.includes(curState);
          const wasSeen = st.states.some((s) => seenStates.has(s));
          if (isActive && ['failed', 'intervention_required', 'cancelled'].includes(curState)) {
            div.classList.add('is-err');
          } else if (isActive) {
            div.classList.add('is-active');
          } else if (wasSeen) {
            div.classList.add('is-done');
          }
          div.textContent = `${idx + 1}. ${st.label}`;
          tlGrid.appendChild(div);
        });
      }

      tlList.innerHTML = '';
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

  // Selección rápida en distribución masiva
  document.querySelectorAll('[data-uc-bulk-select]').forEach((btn) => {
    btn.addEventListener('click', () => {
      const mode = btn.dataset.ucBulkSelect || '';
      const targetCh = (btn.dataset.channel || '').toLowerCase();
      document.querySelectorAll('.uc-bulk-item').forEach((lbl) => {
        const cb = lbl.querySelector('input[type="checkbox"]');
        if (!cb || cb.disabled) return;
        if (mode === 'outdated') cb.checked = lbl.dataset.bulkOutdated === '1';
        else if (mode === 'channel') cb.checked = (lbl.dataset.bulkChannel || '').toLowerCase() === targetCh;
        else if (mode === 'none') cb.checked = false;
      });
    });
  });

  // Guard anti doble envío en formularios de Update Center (sin alert/confirm nativo)
  document.querySelectorAll('.uc-wrap form, .uc-modal form').forEach((form) => {
    form.addEventListener('submit', () => {
      const btn = form.querySelector('button[type="submit"]');
      if (!btn || btn.dataset.ucSubmitting === '1') return;
      btn.dataset.ucSubmitting = '1';
      btn.dataset.ucOrigText = btn.textContent || '';
      btn.disabled = true;
      btn.textContent = 'Procesando...';
    });
  });
  window.addEventListener('pageshow', () => {
    document.querySelectorAll('button[data-uc-submitting="1"]').forEach((btn) => {
      btn.dataset.ucSubmitting = '0';
      btn.disabled = false;
      if (btn.dataset.ucOrigText) btn.textContent = btn.dataset.ucOrigText;
    });
  });

  // Filtrado en vivo de historial
  const hqInput = document.getElementById('ucHistQ');
  const hstSel = document.getElementById('ucHistState');
  function applyHistFilters() {
    const q = (hqInput?.value || '').toLowerCase().trim();
    const st = (hstSel?.value || '').toLowerCase();
    document.querySelectorAll('[data-uc-hist-row]').forEach((row) => {
      const matchQ = !q || (row.dataset.search || '').toLowerCase().includes(q);
      const matchS = !st || (row.dataset.stateCat || '').toLowerCase() === st;
      row.style.display = (matchQ && matchS) ? '' : 'none';
    });
  }
  [hqInput, hstSel].forEach((el) => el && el.addEventListener('input', applyHistFilters));
})();
