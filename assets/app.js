(() => {
  'use strict';
  const $ = (selector, root = document) => root.querySelector(selector);
  const $$ = (selector, root = document) => [...root.querySelectorAll(selector)];
  const csrf = $('meta[name="csrf-token"]')?.content || '';
  const actionUrl = $('meta[name="action-endpoint"]')?.content || '/action';

  /* ---------- Messages flash ---------- */
  const dismissFlash = (flash) => { if (!flash || flash.classList.contains('is-closing')) return; flash.classList.add('is-closing'); setTimeout(() => flash.remove(), 220); };
  $$('.flash').forEach((flash) => { $('.flash-close', flash)?.addEventListener('click', () => dismissFlash(flash)); setTimeout(() => dismissFlash(flash), 5000); });
  const toast = (message) => {
    document.querySelectorAll('.flash-toast, body.is-board .main-content > .flash').forEach((old) => old.remove());
    const flash = document.createElement('div');
    flash.className = 'flash error flash-toast';
    flash.setAttribute('role', 'alert');
    flash.textContent = message;
    document.body.appendChild(flash);
    setTimeout(() => dismissFlash(flash), 4000);
  };

  /* ---------- Installation : champs MySQL ---------- */
  const databaseType = $('#databaseType');
  const remoteDatabaseFields = $('#remoteDatabaseFields');
  const updateDatabaseFields = () => { if (databaseType && remoteDatabaseFields) remoteDatabaseFields.hidden = databaseType.value === 'sqlite'; };
  databaseType?.addEventListener('change', updateDatabaseFields);
  updateDatabaseFields();

  /* ---------- Requêtes ---------- */
  const submitPost = (fields) => {
    const form = document.createElement('form');
    form.method = 'post';
    form.action = actionUrl;
    form.hidden = true;
    Object.entries({ _csrf: csrf, ...fields }).forEach(([name, value]) => {
      const input = document.createElement('input');
      input.type = 'hidden'; input.name = name; input.value = String(value);
      form.appendChild(input);
    });
    document.body.appendChild(form);
    form.submit();
  };
  // Appel AJAX : renvoie le JSON du serveur ou lève une erreur lisible.
  const api = async (fields) => {
    const body = new FormData();
    Object.entries({ _csrf: csrf, ...fields }).forEach(([name, value]) => body.append(name, String(value)));
    const response = await fetch(actionUrl, { method: 'POST', body, credentials: 'same-origin', headers: { 'X-Requested-With': 'fetch', Accept: 'application/json' } });
    let data = null;
    try { data = await response.json(); } catch (error) { data = null; }
    if (!response.ok || !data || data.ok !== true) throw new Error(data?.error || 'La modification n’a pas pu être enregistrée.');
    return data;
  };
  // En cas d’échec, on recharge pour revenir à l’état réel du serveur.
  const apiOrReload = (fields) => api(fields).catch((error) => { toast(error.message); setTimeout(() => location.reload(), 1500); throw error; });

  /* ---------- Menu latéral ---------- */
  const sidebarToggle = $('[data-sidebar-toggle]');
  const isMobile = () => window.matchMedia('(max-width: 760px)').matches;
  let collapsed = false;
  try { collapsed = localStorage.getItem('atlas_sidebar_collapsed') === '1'; } catch (error) { collapsed = false; }
  const applySidebar = () => {
    document.body.classList.toggle('sidebar-collapsed', !isMobile() && collapsed);
    sidebarToggle?.setAttribute('aria-expanded', String(isMobile() ? document.body.classList.contains('mobile-menu-open') : !collapsed));
  };
  applySidebar();
  sidebarToggle?.addEventListener('click', () => {
    if (isMobile()) { document.body.classList.toggle('mobile-menu-open'); applySidebar(); return; }
    collapsed = !collapsed;
    try { localStorage.setItem('atlas_sidebar_collapsed', collapsed ? '1' : '0'); } catch (error) { /* réglage limité à cette page */ }
    applySidebar();
  });
  window.addEventListener('resize', () => { if (!isMobile()) document.body.classList.remove('mobile-menu-open'); applySidebar(); });
  document.addEventListener('click', (event) => {
    if (document.body.classList.contains('mobile-menu-open') && !event.target.closest('.sidebar, [data-sidebar-toggle]')) { document.body.classList.remove('mobile-menu-open'); applySidebar(); }
  });

  /* ---------- Menus déroulants (details) : un seul ouvert, fermeture au clic extérieur ---------- */
  const closeMenus = (except = null) => $$('details.dropdown[open], details.user-menu[open]').forEach((menu) => { if (menu !== except) menu.open = false; });
  document.addEventListener('click', (event) => {
    $$('details.dropdown[open], details.user-menu[open]').forEach((menu) => { if (!menu.contains(event.target)) menu.open = false; });
  });
  const bindMenus = (root) => $$('details.dropdown, details.user-menu', root).forEach((menu) => menu.addEventListener('toggle', () => { if (menu.open) closeMenus(menu); }));
  bindMenus(document);

  /* ---------- Fenêtre de confirmation ---------- */
  const confirmBackdrop = document.createElement('div');
  confirmBackdrop.className = 'modal-backdrop';
  confirmBackdrop.hidden = true;
  confirmBackdrop.innerHTML = '<div class="modal modal-sm" role="alertdialog" aria-modal="true" aria-labelledby="siteConfirmTitle"><div class="modal-header"><div><h2 id="siteConfirmTitle">Confirmer l’action</h2></div></div><p class="modal-copy" data-confirm-message></p><div class="modal-actions"><button type="button" class="button secondary" data-confirm-cancel>Annuler</button><button type="button" class="button danger" data-confirm-ok>Confirmer</button></div></div>';
  document.body.appendChild(confirmBackdrop);
  let confirmCallback = null;
  const closeConfirmation = () => { confirmBackdrop.hidden = true; confirmCallback = null; };
  const openConfirmation = (message, callback) => {
    $('[data-confirm-message]', confirmBackdrop).textContent = message;
    confirmCallback = callback;
    confirmBackdrop.hidden = false;
    $('[data-confirm-cancel]', confirmBackdrop).focus();
  };
  $('[data-confirm-ok]', confirmBackdrop).addEventListener('click', () => { const callback = confirmCallback; closeConfirmation(); callback?.(); });
  $('[data-confirm-cancel]', confirmBackdrop).addEventListener('click', closeConfirmation);
  confirmBackdrop.addEventListener('mousedown', (event) => { if (event.target === confirmBackdrop) closeConfirmation(); });
  $$('form[data-confirm]').forEach((form) => form.addEventListener('submit', (event) => {
    if (form.dataset.confirmed === '1') { delete form.dataset.confirmed; return; }
    event.preventDefault();
    openConfirmation(form.dataset.confirm || 'Confirmer cette action ?', () => { form.dataset.confirmed = '1'; form.submit(); });
  }));
  $$('[data-auto-submit]').forEach((control) => control.addEventListener('change', () => control.form?.submit()));

  /* ---------- Fenêtres modales génériques ---------- */
  const openModal = (modal, focusSelector) => { if (!modal) return; closeMenus(); modal.hidden = false; (focusSelector ? $(focusSelector, modal) : null)?.focus(); };
  const bindModal = (id, openAttr, closeAttr, focusSelector) => {
    const modal = document.getElementById(id);
    if (!modal) return;
    $$(`[${openAttr}]`).forEach((button) => button.addEventListener('click', () => openModal(modal, focusSelector)));
    $$(`[${closeAttr}]`).forEach((button) => button.addEventListener('click', () => { modal.hidden = true; }));
    modal.addEventListener('mousedown', (event) => { if (event.target === modal) modal.hidden = true; });
  };
  bindModal('workspaceModal', 'data-open-workspace', 'data-close-workspace');
  bindModal('projectModal', 'data-open-project', 'data-close-project', 'input[name="name"]');
  bindModal('memberModal', 'data-open-members', 'data-close-members');
  bindModal('boardSettingsModal', 'data-open-board-settings', 'data-close-board-settings', 'input[name="name"]');
  $('[data-workspace-submit]')?.addEventListener('change', (event) => event.target.form?.submit());

  /* ---------- Rôle et permissions (panel admin) : changer de rôle remet ses droits de départ ---------- */
  $$('[data-permissions]').forEach((box) => $$('input[name="role"]', box).forEach((radio) => radio.addEventListener('change', () => {
    $$('[data-roles]', box).forEach((input) => { input.checked = radio.value === 'admin' || input.dataset.roles.split(' ').includes(radio.value); });
  })));

  document.addEventListener('keydown', (event) => {
    if (event.key !== 'Escape' || event.defaultPrevented) return;
    if (!confirmBackdrop.hidden) { closeConfirmation(); event.preventDefault(); return; }
    const open = $$('.modal-backdrop:not([hidden])').pop();
    if (open) { const closer = open.querySelector('[data-close-modal]'); if (closer) closer.click(); else open.hidden = true; event.preventDefault(); return; }
    closeMenus();
  });

  /* ---------- Thèmes ---------- */
  const themeNames = ['light', 'dark', 'midnight', 'graphite', 'ember', 'plum', 'ocean', 'forest', 'violet'];
  $$('[data-theme-choice]').forEach((button) => button.addEventListener('click', () => {
    const theme = button.dataset.themeChoice || '';
    if (!themeNames.includes(theme)) return;
    document.documentElement.dataset.theme = theme;
    document.cookie = `atlas_theme=${encodeURIComponent(theme)}; path=/; max-age=31536000; samesite=lax`;
  }));

  /* ---------- Sélecteurs de couleur ---------- */
  $$('[data-color-picker]').forEach((picker) => {
    const input = $('[data-color-input]', picker);
    const preview = $('[data-color-preview]', picker);
    const swatches = $$('[data-color]', picker);
    const radios = $$('input[type="radio"]', picker);
    const boardPreview = picker.closest('form')?.querySelector('[data-board-preview]');
    const setColor = (color) => {
      if (!/^#[0-9a-f]{6}$/i.test(color || '')) color = swatches[0]?.dataset.color || radios[0]?.value || '#0c66e4';
      if (input) input.value = color;
      const shown = swatches.find((swatch) => swatch.dataset.color?.toLowerCase() === color.toLowerCase())?.dataset.display || color;
      if (preview) preview.style.backgroundColor = shown;
      if (boardPreview) boardPreview.style.setProperty('--board-color', shown);
      swatches.forEach((swatch) => swatch.classList.toggle('selected', swatch.dataset.color?.toLowerCase() === color.toLowerCase()));
      radios.forEach((radio) => { radio.checked = radio.value.toLowerCase() === color.toLowerCase(); radio.closest('.color-choice')?.classList.toggle('selected', radio.checked); });
    };
    swatches.forEach((swatch) => swatch.addEventListener('click', () => setColor(swatch.dataset.color)));
    radios.forEach((radio) => radio.addEventListener('change', () => setColor(radio.value)));
    setColor($('input[type="radio"]:checked', picker)?.value || input?.value);
  });

  /* ---------- Recherche (Ctrl+K) ---------- */
  const search = $('#globalSearch');
  document.addEventListener('keydown', (event) => {
    if ((event.metaKey || event.ctrlKey) && event.key.toLowerCase() === 'k') { event.preventDefault(); search?.focus(); search?.select(); }
  });
  search?.addEventListener('input', () => {
    if (window.atlasFilter) { window.atlasFilter(); return; }
    const term = search.value.toLowerCase().trim();
    $$('[data-card], [data-search-item]').forEach((item) => { item.hidden = Boolean(term) && !item.textContent.toLowerCase().includes(term); });
  });

  document.addEventListener('keydown', (event) => {
    if (event.key === '/' && !event.ctrlKey && !event.metaKey && !/^(INPUT|TEXTAREA|SELECT)$/.test(document.activeElement?.tagName || '') && !document.activeElement?.isContentEditable) { event.preventDefault(); search?.focus(); }
  });
  bindModal('shortcutsModal', 'data-open-shortcuts', 'data-close-shortcuts');

  /* ---------- Filtres du panel admin ---------- */
  $$('[data-adm-filter]').forEach((input) => input.addEventListener('input', () => {
    const term = input.value.toLowerCase().trim();
    $$(`[data-adm-rows="${input.dataset.admFilter}"] [data-adm-row]`).forEach((row) => { row.hidden = Boolean(term) && !row.textContent.toLowerCase().includes(term); });
  }));

  /* ---------- Notifications ---------- */
  const notifBox = $('[data-notif]');
  if (notifBox) {
    const panel = $('[data-notif-panel]', notifBox);
    const toggle = $('[data-notif-toggle]', notifBox);
    const countBadge = $('[data-notif-count]', notifBox);
    const list = $('[data-notif-list]', notifBox);
    const render = (data) => {
      if (!data?.ok) return;
      countBadge.hidden = data.unread === 0;
      countBadge.textContent = data.unread > 99 ? '99+' : String(data.unread);
      toggle.setAttribute('aria-label', data.unread ? `Notifications (${data.unread} non lues)` : 'Notifications');
      if (!data.items.length) { const empty = document.createElement('p'); empty.className = 'notif-empty'; empty.textContent = 'Aucune notification pour l’instant.'; list.replaceChildren(empty); return; }
      list.replaceChildren(...data.items.map((item) => {
        const row = document.createElement('button');
        row.type = 'button';
        row.className = `notif-item notif-${item.type}${item.read ? '' : ' is-unread'}`;
        const avatar = document.createElement('span'); avatar.className = 'avatar avatar-sm'; avatar.textContent = item.type === 'due' ? '⏰' : item.initials;
        const body = document.createElement('span'); body.className = 'notif-body';
        const text = document.createElement('span'); text.textContent = item.text;
        const when = document.createElement('small'); when.textContent = item.when;
        body.append(text, when);
        row.append(avatar, body);
        row.addEventListener('click', async () => {
          if (!item.read) render(await api({ action: 'read_notifications', notification_id: item.id }).catch(() => null));
          if (item.url) {
            const target = new URL(item.url, location.href);
            if (target.pathname === location.pathname && target.search === location.search) { panel.hidden = true; location.hash = target.hash; window.dispatchEvent(new HashChangeEvent('hashchange')); }
            else location.assign(target.href);
          }
        });
        return row;
      }));
    };
    const refresh = () => api({ action: 'get_notifications' }).then(render).catch(() => {});
    toggle.addEventListener('click', (event) => {
      event.stopPropagation();
      panel.hidden = !panel.hidden;
      toggle.setAttribute('aria-expanded', String(!panel.hidden));
      if (!panel.hidden) refresh();
    });
    $('[data-notif-read-all]', notifBox).addEventListener('click', async () => render(await api({ action: 'read_notifications' }).catch(() => null)));
    document.addEventListener('click', (event) => { if (!panel.hidden && !notifBox.contains(event.target)) { panel.hidden = true; toggle.setAttribute('aria-expanded', 'false'); } });
    document.addEventListener('keydown', (event) => { if (event.key === 'Escape' && !panel.hidden) { panel.hidden = true; toggle.focus(); } });
    refresh();
    setInterval(() => { if (!document.hidden) refresh(); }, 60000);
  }

  /* ================================================================== */
  /* Tableau (listes, cartes, glisser-déposer)                          */
  /* ================================================================== */
  const board = $('[data-board]');
  if (!board) return;
  const projectId = board.dataset.project;
  const canvas = $('[data-board-canvas]', board);
  // Droits refusés à ce compte. Le serveur les vérifie ; ici on évite seulement de proposer l'action.
  const denied = (permission) => document.body.dataset.deny.split(' ').includes(permission);
  const cardModal = $('#cardModal');
  const boardData = JSON.parse($('#boardData')?.textContent || '{}');
  boardData.labels = boardData.labels || [];
  boardData.members = boardData.members || [];
  const labelColors = boardData.label_colors || {};
  let suppressClickUntil = 0;
  let labelsDirty = false;

  const el = (tag, attrs = {}, ...children) => {
    const node = document.createElement(tag);
    Object.entries(attrs).forEach(([key, value]) => {
      if (value === null || value === undefined || value === false) return;
      if (key === 'class') node.className = value;
      else if (key === 'text') node.textContent = value;
      else if (key.startsWith('on')) node.addEventListener(key.slice(2), value);
      else node.setAttribute(key, value === true ? '' : value);
    });
    children.flat().forEach((child) => { if (child !== null && child !== undefined && child !== false) node.append(child); });
    return node;
  };
  const fromHtml = (html) => { const template = document.createElement('template'); template.innerHTML = html.trim(); return template.content.firstElementChild; };
  const refreshCounts = () => $$('[data-list]', canvas).forEach((list) => {
    const count = $('[data-list-count]', list);
    if (count) count.textContent = String($$('[data-card]', list).length);
  });
  const listOptions = (listId) => $$(`#cardModal [data-cd-list] option[value="${listId}"]`);
  const memberById = (id) => boardData.members.find((member) => member.id === Number(id));
  const labelById = (id) => boardData.labels.find((label) => label.id === Number(id));

  /* ---------- Filtres ---------- */
  const filterPanel = $('.filter-panel', board);
  const filterLabels = $('[data-filter-labels]', board);
  const renderFilterLabels = () => {
    if (!filterLabels) return;
    filterLabels.replaceChildren(el('label', { class: 'check-row' }, el('input', { type: 'checkbox', 'data-filter-label': 'none' }), el('span', { class: 'label-swatch label-none' }), 'Aucune étiquette'),
      ...boardData.labels.map((label) => el('label', { class: 'check-row' }, el('input', { type: 'checkbox', 'data-filter-label': String(label.id) }), el('span', { class: `label-swatch lc-${label.color}`, text: label.name }))));
  };
  renderFilterLabels();
  const applyFilters = () => {
    const words = [$('#globalSearch')?.value || '', $('[data-filter-text]', board)?.value || ''].join(' ').toLowerCase().split(/\s+/).filter(Boolean);
    const checked = (attr) => $$(`[${attr}]:checked`, board).map((input) => input.getAttribute(attr));
    const members = checked('data-filter-member');
    const dues = checked('data-filter-due');
    const labels = checked('data-filter-label');
    const active = words.length + members.length + dues.length + labels.length;
    $$('[data-card]', canvas).forEach((card) => {
      const cardMembers = (card.dataset.members || '').split(' ').filter(Boolean);
      const cardLabels = (card.dataset.labels || '').split(' ').filter(Boolean);
      const text = card.textContent.toLowerCase();
      const ok = words.every((word) => text.includes(word))
        && (!members.length || members.some((id) => (id === 'none' ? !cardMembers.length : cardMembers.includes(id))))
        && (!labels.length || labels.some((id) => (id === 'none' ? !cardLabels.length : cardLabels.includes(id))))
        && (!dues.length || dues.includes(card.dataset.due));
      card.hidden = !ok;
    });
    const count = $('[data-filter-count]', board);
    if (count) { count.hidden = !active; count.textContent = String(active); }
    $('[data-filter-button]', board)?.classList.toggle('is-active', active > 0);
  };
  window.atlasFilter = applyFilters;
  filterPanel?.addEventListener('input', applyFilters);
  filterPanel?.addEventListener('change', applyFilters);
  $('[data-filter-clear]', board)?.addEventListener('click', () => {
    $$('input[type=checkbox]', filterPanel).forEach((input) => { input.checked = false; });
    const text = $('[data-filter-text]', board); if (text) text.value = '';
    applyFilters();
  });

  /* ---------- Favori ---------- */
  $('[data-toggle-star]', board)?.addEventListener('click', async (event) => {
    const button = event.currentTarget;
    try {
      const data = await api({ action: 'toggle_star', project_id: projectId });
      button.classList.toggle('is-starred', data.starred);
      button.textContent = data.starred ? '★' : '☆';
      button.setAttribute('aria-pressed', String(data.starred));
    } catch (error) { toast(error.message); }
  });

  bindModal('archivesModal', 'data-open-archives', 'data-close-archives');
  bindModal('labelsModal', 'data-open-labels', 'data-close-labels');

  /* ---------- Popover (menus de la fiche carte) ---------- */
  const popover = $('[data-popover]');
  const popoverBody = $('[data-popover-body]', popover);
  const closePopover = () => { popover.hidden = true; popoverBody.replaceChildren(); };
  const openPopover = (anchor, title, content) => {
    $('[data-popover-title]', popover).textContent = title;
    popoverBody.replaceChildren(content);
    popover.hidden = false;
    const rect = anchor.getBoundingClientRect();
    const width = popover.offsetWidth;
    const left = Math.max(8, Math.min(rect.left, window.innerWidth - width - 8));
    let top = rect.bottom + 6;
    if (top + popover.offsetHeight > window.innerHeight - 8) top = Math.max(8, window.innerHeight - popover.offsetHeight - 8);
    popover.style.left = `${left}px`;
    popover.style.top = `${top}px`;
    $('input:not([type=checkbox]), textarea', popover)?.focus();
  };
  $('[data-popover-close]', popover).addEventListener('click', closePopover);
  document.addEventListener('mousedown', (event) => { if (!popover.hidden && !popover.contains(event.target) && !event.target.closest('[data-pop]')) closePopover(); });
  document.addEventListener('keydown', (event) => { if (event.key === 'Escape' && !popover.hidden) { event.preventDefault(); event.stopPropagation(); closePopover(); } }, true);

  /* ---------- Éditeur d'étiquettes (popover et fenêtre du tableau) ---------- */
  const labelEditor = (label, done) => {
    let color = label?.color || 'green';
    const name = el('input', { value: label?.name || '', maxlength: '60', placeholder: 'Nom (facultatif)' });
    const preview = el('span', { class: `card-label lc-${color} label-preview`, text: label?.name || '' });
    name.addEventListener('input', () => { preview.textContent = name.value; });
    const grid = el('div', { class: 'label-color-grid' }, Object.entries(labelColors).map(([key, title]) => el('button', { type: 'button', class: `label-color lc-${key}${key === color ? ' selected' : ''}`, title, 'aria-label': title, onclick: (event) => {
      color = key; preview.className = `card-label lc-${key} label-preview`;
      $$('.label-color', grid).forEach((button) => button.classList.toggle('selected', button === event.currentTarget));
    } })));
    const save = async () => {
      try {
        const data = await api({ action: 'save_label', project_id: projectId, label_id: label?.id || 0, name: name.value.trim(), color });
        const existing = labelById(data.label.id);
        if (existing) Object.assign(existing, data.label); else boardData.labels.push(data.label);
        labelsDirty = true; renderFilterLabels(); done(data.label);
      } catch (error) { toast(error.message); }
    };
    name.addEventListener('keydown', (event) => { if (event.key === 'Enter') { event.preventDefault(); save(); } });
    return el('div', { class: 'label-editor' }, el('div', { class: 'label-preview-box' }, preview), el('span', { class: 'field-title', text: 'Titre' }), name, el('span', { class: 'field-title', text: 'Couleur' }), grid,
      el('div', { class: 'composer-actions' }, el('button', { type: 'button', class: 'button primary', text: label ? 'Enregistrer' : 'Créer', onclick: save }),
        label ? el('span', { class: 'spacer' }) : null,
        label ? el('button', { type: 'button', class: 'button danger', text: 'Supprimer', onclick: () => openConfirmation('Supprimer cette étiquette ? Elle sera retirée de toutes les cartes.', async () => {
          try { await api({ action: 'delete_label', project_id: projectId, label_id: label.id }); boardData.labels = boardData.labels.filter((item) => item.id !== label.id); labelsDirty = true; renderFilterLabels(); done(null); } catch (error) { toast(error.message); }
        }) }) : null));
  };
  const boardLabelsEditor = $('[data-board-labels-editor]');
  const renderBoardLabels = () => {
    if (!boardLabelsEditor) return;
    boardLabelsEditor.replaceChildren(el('div', { class: 'label-picker' }, boardData.labels.map((label) => el('div', { class: 'label-pick-row' },
      el('span', { class: `card-label lc-${label.color} label-wide`, text: label.name }),
      el('button', { type: 'button', class: 'icon-button', title: 'Modifier', text: '✎', onclick: () => boardLabelsEditor.replaceChildren(labelEditor(label, renderBoardLabels)) })))),
      el('button', { type: 'button', class: 'button secondary full', text: 'Créer une étiquette', onclick: () => boardLabelsEditor.replaceChildren(labelEditor(null, renderBoardLabels)) }));
  };
  renderBoardLabels();
  $('#labelsModal')?.addEventListener('mousedown', () => {});
  const reloadIfLabelsChanged = () => { if (labelsDirty) location.reload(); };
  $$('[data-close-labels]').forEach((button) => button.addEventListener('click', reloadIfLabelsChanged));

  /* ---------- Fiche détaillée d'une carte ---------- */
  let card = null;
  let showDetails = true;
  const autoGrow = (area) => { if (!area) return; area.style.height = 'auto'; area.style.height = `${area.scrollHeight}px`; };
  const cd = (name) => $(`[data-cd-${name}]`, cardModal);
  // Les éléments archivés sont rendus côté serveur : après un archivage en direct, on recharge pour les afficher.
  let archivesDirty = false;
  document.addEventListener('click', (event) => {
    if (!archivesDirty || !event.target.closest('[data-open-archives]')) return;
    event.preventDefault(); event.stopImmediatePropagation();
    location.replace(`${location.pathname}${location.search}#archives`); location.reload();
  }, true);
  if (location.hash === '#archives') { history.replaceState(null, '', location.pathname + location.search); const modal = document.getElementById('archivesModal'); if (modal) modal.hidden = false; }
  // Boutons de carte affichés sous chaque carte du tableau (même règles de visibilité que dans la fiche).
  const decorateCard = (front) => {
    $('.card-buttons', front)?.remove();
    const ids = (front.dataset.buttons || '').split(' ').filter(Boolean).map(Number);
    const hidden = (front.dataset.hiddenButtons || '').split(' ').filter(Boolean).map(Number);
    const isMember = (front.dataset.members || '').split(' ').map(Number).includes(Number(boardData.user_id));
    const buttons = (boardData.automations || []).filter((b) => b.kind === 'card_button' && b.enabled && !hidden.includes(b.id) && (!b.only_added || ids.includes(b.id)));
    if (!buttons.length) return;
    front.appendChild(el('div', { class: 'card-buttons' }, buttons.map((b) => {
      const locked = b.members_only && !isMember;
      return el('button', { type: 'button', class: 'card-run', 'data-card-run': String(b.id), disabled: locked, title: locked ? 'Réservé aux membres de la carte' : b.name, text: `${b.members_only ? '🔒' : '⚡'} ${b.name}` });
    })));
  };
  const decorateCards = () => { if (canvas) $$('[data-card]', canvas).forEach(decorateCard); };
  const applyCard = (data) => {
    if (data.deleted) { closeCard(); return; }
    const front = document.getElementById(`card-${data.card.id}`);
    const fresh = fromHtml(data.card_html);
    decorateCard(fresh);
    const oldListId = front?.closest('[data-list]')?.dataset.listId;
    if (data.card.archived) { front?.remove(); archivesDirty = true; }
    else if (front) front.replaceWith(fresh);
    else {
      const after = data.after_id ? document.getElementById(`card-${data.after_id}`) : null;
      const list = $(`[data-list][data-list-id="${data.card.list_id}"] [data-list-cards]`, canvas);
      if (after) after.after(fresh); else list?.appendChild(fresh);
    }
    if (!data.card.archived && front && oldListId !== String(data.card.list_id)) {
      $(`[data-list][data-list-id="${data.card.list_id}"] [data-list-cards]`, canvas)?.appendChild(document.getElementById(`card-${data.card.id}`));
    }
    refreshCounts();
    applyFilters();
    if (!cardModal.hidden && card && card.id === data.card.id) renderCard(data.card);
    return data;
  };
  const cardAction = (fields) => api({ task_id: card?.id, ...fields }).then((data) => { applyCard(data); return data; }).catch((error) => { toast(error.message); throw error; });

  const renderCard = (data) => {
    card = data;
    const title = cd('title');
    if (document.activeElement !== title) { title.value = data.title; autoGrow(title); }
    cd('list').value = String(data.list_id);
    const cover = cd('cover');
    const coverImg = cd('cover-img');
    const coverAttachment = data.attachments.find((item) => item.id === data.cover_attachment_id);
    cover.hidden = !data.cover && !coverAttachment;
    cover.className = `cd-cover${data.cover && !coverAttachment ? ` lc-${data.cover}` : ''}${coverAttachment ? ' has-image' : ''}`;
    coverImg.hidden = !coverAttachment;
    if (coverAttachment && coverImg.getAttribute('src') !== coverAttachment.url) coverImg.src = coverAttachment.url;
    cd('archived').hidden = !data.archived;
    const complete = cd('complete');
    complete.classList.toggle('is-done', data.completed);
    complete.textContent = data.completed ? '✓' : '';
    complete.setAttribute('aria-pressed', String(data.completed));
    complete.title = data.completed ? 'Marquer comme non terminée' : 'Marquer comme terminée';

    cd('attachments-block').hidden = !data.attachments.length;
    cd('attachments').replaceChildren(...data.attachments.map((item) => el('div', { class: 'attachment' },
      item.is_image ? el('a', { class: 'attachment-thumb', href: item.url, target: '_blank', rel: 'noopener' }, el('img', { src: item.url, alt: '', loading: 'lazy' })) : el('a', { class: 'attachment-thumb attachment-file', href: item.download_url, text: (item.filename.split('.').pop() || 'fichier').slice(0, 5).toUpperCase() }),
      el('div', { class: 'attachment-info' }, el('b', { text: item.filename }),
        el('small', { text: `Ajouté le ${item.when} · ${item.size > 1048576 ? `${(item.size / 1048576).toFixed(1)} Mo` : `${Math.max(1, Math.round(item.size / 1024))} Ko`}${item.id === data.cover_attachment_id ? ' · Image de couverture' : ''}` }),
        el('div', { class: 'attachment-actions' },
          el('a', { class: 'feed-link', href: item.download_url, text: 'Télécharger' }),
          item.is_image ? el('button', { type: 'button', class: 'feed-link', 'data-need': 'edit_cards', text: item.id === data.cover_attachment_id ? 'Retirer la couverture' : 'Définir comme couverture', onclick: () => cardAction({ action: 'set_cover_image', attachment_id: item.id === data.cover_attachment_id ? 0 : item.id }).catch(() => {}) }) : null,
          el('button', { type: 'button', class: 'feed-link', 'data-need': 'attach_files', text: 'Supprimer', onclick: () => openConfirmation(`Supprimer la pièce jointe « ${item.filename} » ?`, () => cardAction({ action: 'delete_attachment', attachment_id: item.id }).catch(() => {})) }))))));

    cd('members-block').hidden = !data.member_ids.length;
    cd('members').replaceChildren(...data.member_ids.map((id) => memberById(id)).filter(Boolean).map((member) => el('span', { class: 'avatar', title: member.name, text: member.initials })),
      el('button', { type: 'button', class: 'cd-add-chip', 'data-pop': 'members', 'aria-label': 'Ajouter un membre', text: '+' }));
    cd('labels-block').hidden = !data.label_ids.length;
    cd('labels').replaceChildren(...data.label_ids.map((id) => labelById(id)).filter(Boolean).map((label) => el('button', { type: 'button', class: `card-label lc-${label.color} cd-label-chip`, 'data-pop': 'labels', text: label.name })),
      el('button', { type: 'button', class: 'cd-add-chip', 'data-pop': 'labels', 'aria-label': 'Ajouter une étiquette', text: '+' }));
    cd('due-block').hidden = !data.due_date;
    if (data.due_date) {
      cd('due-done').checked = data.due_done;
      cd('due-text').textContent = new Date(`${data.due_date}T12:00:00`).toLocaleDateString('fr-FR', { day: 'numeric', month: 'short', year: 'numeric' });
      const states = { done: 'Terminé', overdue: 'En retard', soon: 'Bientôt' };
      const state = cd('due-state');
      state.textContent = states[data.due_state] || '';
      state.className = `cd-due-state badge-due ${data.due_state}`;
      state.hidden = !states[data.due_state];
    }

    const description = cd('description');
    if (cd('description-editor').hidden) {
      description.hidden = false;
      description.classList.toggle('is-empty', !data.description);
      description.textContent = data.description || (denied('edit_cards') ? 'Aucune description.' : 'Ajoutez une description plus détaillée…');
    }

    cd('checklists').replaceChildren(...data.checklists.map((checklist) => {
      const total = checklist.items.length;
      const doneCount = checklist.items.filter((item) => item.done).length;
      const percent = total ? Math.round((doneCount / total) * 100) : 0;
      const addForm = el('form', { class: 'check-add', hidden: true },
        el('textarea', { rows: '1', maxlength: '500', placeholder: 'Ajouter un élément', required: true }),
        el('div', { class: 'composer-actions' }, el('button', { type: 'submit', class: 'button primary', text: 'Ajouter' }), el('button', { type: 'button', class: 'button secondary', text: 'Annuler', onclick: () => { addForm.hidden = true; addButton.hidden = false; } })));
      const addButton = el('button', { type: 'button', class: 'button secondary check-add-button', text: 'Ajouter un élément', onclick: () => { addForm.hidden = false; addButton.hidden = true; $('textarea', addForm).focus(); } });
      const textarea = $('textarea', addForm);
      textarea.addEventListener('keydown', (event) => { if (event.key === 'Enter') { event.preventDefault(); addForm.requestSubmit(); } if (event.key === 'Escape') { event.preventDefault(); event.stopPropagation(); addForm.hidden = true; addButton.hidden = false; } });
      addForm.addEventListener('submit', async (event) => {
        event.preventDefault();
        const text = textarea.value.trim();
        if (!text) return;
        try { await cardAction({ action: 'add_check_item', checklist_id: checklist.id, text }); } catch (error) { return; }
        const again = $(`[data-checklist-id="${checklist.id}"]`, cardModal);
        if (again) { $('.check-add', again).hidden = false; $('.check-add-button', again).hidden = true; $('.check-add textarea', again).focus(); }
      });
      return el('section', { class: 'cd-section cd-checklist', 'data-checklist-id': String(checklist.id) },
        el('div', { class: 'cd-checklist-head' }, el('h3', { class: 'card-detail-section' }, el('span', { text: '☑' }), checklist.title),
          el('button', { type: 'button', class: 'button secondary', 'data-need': 'edit_cards', text: 'Supprimer', onclick: () => openConfirmation(`Supprimer la checklist « ${checklist.title} » ?`, () => cardAction({ action: 'delete_checklist', checklist_id: checklist.id }).catch(() => {})) })),
        el('div', { class: 'check-progress' }, el('span', { text: `${percent} %` }), el('div', { class: `check-bar${percent === 100 ? ' is-complete' : ''}` }, el('i', { style: `width:${percent}%` }))),
        el('div', { class: 'check-items' }, checklist.items.map((item) => el('div', { class: `check-item${item.done ? ' is-done' : ''}` },
          el('input', { type: 'checkbox', checked: item.done, 'aria-label': item.text, disabled: denied('edit_cards'), onchange: () => cardAction({ action: 'toggle_check_item', item_id: item.id }).catch(() => {}) }),
          el('span', { class: 'check-text', text: item.text }),
          el('button', { type: 'button', class: 'icon-button check-delete', title: 'Supprimer', 'aria-label': 'Supprimer l’élément', text: '×', onclick: () => cardAction({ action: 'delete_check_item', item_id: item.id }).catch(() => {}) })))),
        addButton, addForm);
    }));
    // Les barres de progression sont dimensionnées par le DOM (pas d'attribut style bloqué par la CSP).
    $$('.check-bar i', cardModal).forEach((bar) => { bar.style.width = bar.getAttribute('style')?.match(/width:(\d+)%/)?.[1] + '%'; });

    cd('feed').replaceChildren(...data.feed.filter((entry) => showDetails || entry.type === 'comment').map((entry) => (entry.type === 'comment'
      ? el('div', { class: 'feed-item feed-comment' }, el('span', { class: 'avatar avatar-sm', text: entry.initials }),
        el('div', { class: 'feed-body' }, el('div', { class: 'feed-meta' }, el('b', { text: entry.author }), el('small', { text: entry.when })), el('div', { class: 'feed-bubble', text: entry.text }),
          entry.can_delete ? el('button', { type: 'button', class: 'feed-link', text: 'Supprimer', onclick: () => openConfirmation('Supprimer ce commentaire ?', () => cardAction({ action: 'delete_comment', comment_id: entry.id }).catch(() => {})) }) : null))
      : el('div', { class: 'feed-item feed-event' }, el('span', { class: 'avatar avatar-sm', text: entry.initials }),
        el('div', { class: 'feed-body' }, el('p', {}, el('b', { text: entry.author }), ` ${entry.text}`), el('small', { text: entry.when }))))));
    renderCardButtons(data);
  };

  const openCard = async (front) => {
    if (!cardModal || !front) return;
    const id = Number(front.dataset.id);
    try {
      const data = await api({ action: 'get_card', task_id: id });
      cd('description-editor').hidden = true;
      card = null;
      renderCard(data.card);
      openModal(cardModal);
      autoGrow(cd('title'));
      history.replaceState(null, '', `#card-${id}`);
    } catch (error) { toast(error.message); }
  };
  const closeCard = () => {
    closePopover();
    cardModal.hidden = true;
    card = null;
    if (location.hash.startsWith('#card-')) history.replaceState(null, '', location.pathname + location.search);
    reloadIfLabelsChanged();
  };
  $$('[data-close-modal]', cardModal).forEach((button) => button.addEventListener('click', closeCard));
  cardModal.addEventListener('mousedown', (event) => { if (event.target === cardModal) closeCard(); });

  const titleArea = cd('title');
  if (denied('edit_cards')) { titleArea.readOnly = true; [cd('list'), cd('due-done'), cd('complete')].forEach((control) => { control.disabled = true; }); cd('description').removeAttribute('tabindex'); }
  if (denied('manage_lists')) $$('[data-list-rename]', canvas).forEach((input) => { input.readOnly = true; });
  titleArea.addEventListener('input', () => autoGrow(titleArea));
  titleArea.addEventListener('keydown', (event) => { if (event.key === 'Enter') { event.preventDefault(); titleArea.blur(); } });
  titleArea.addEventListener('blur', () => { const title = titleArea.value.trim(); if (card && title && title !== card.title) cardAction({ action: 'update_card', title }).catch(() => {}); else if (card) titleArea.value = card.title; });
  cd('list').addEventListener('change', (event) => cardAction({ action: 'update_card', list_id: event.target.value }).catch(() => {}));
  cd('due-done').addEventListener('change', (event) => cardAction({ action: 'update_card', due_done: event.target.checked ? 1 : 0 }).catch(() => {}));

  const descriptionEditor = cd('description-editor');
  const openDescription = () => { if (denied('edit_cards')) return; descriptionEditor.hidden = false; cd('description').hidden = true; const area = $('textarea', descriptionEditor); area.value = card?.description || ''; area.focus(); };
  const closeDescription = () => { descriptionEditor.hidden = true; if (card) renderCard(card); };
  cd('description').addEventListener('click', openDescription);
  cd('description').addEventListener('keydown', (event) => { if (event.key === 'Enter') { event.preventDefault(); openDescription(); } });
  cd('description-cancel').addEventListener('click', closeDescription);
  $('textarea', descriptionEditor).addEventListener('keydown', (event) => { if (event.key === 'Escape') { event.preventDefault(); event.stopPropagation(); closeDescription(); } });
  cd('description-save').addEventListener('click', async () => {
    try { await cardAction({ action: 'update_card', description: $('textarea', descriptionEditor).value }); closeDescription(); } catch (error) { /* message affiché */ }
  });

  const commentForm = cd('comment-form');
  const commentArea = $('textarea', commentForm);
  commentArea.addEventListener('focus', () => { $('button', commentForm).hidden = false; });
  commentArea.addEventListener('input', () => autoGrow(commentArea));
  commentArea.addEventListener('keydown', (event) => { if (event.key === 'Enter' && (event.ctrlKey || event.metaKey)) { event.preventDefault(); commentForm.requestSubmit(); } });
  commentForm.addEventListener('submit', async (event) => {
    event.preventDefault();
    const body = commentArea.value.trim();
    if (!body) return;
    try { await cardAction({ action: 'add_comment', body }); commentArea.value = ''; autoGrow(commentArea); $('button', commentForm).hidden = true; commentArea.blur(); } catch (error) { /* message affiché */ }
  });

  const archiveCard = () => cardAction({ action: 'archive_card' }).catch(() => {});
  const deleteCard = () => openConfirmation('Supprimer cette carte définitivement ? Cette action est irréversible.', async () => {
    try { await api({ action: 'delete_task', task_id: card.id }); document.getElementById(`card-${card.id}`)?.remove(); refreshCounts(); closeCard(); } catch (error) { toast(error.message); }
  });
  const cardLink = () => `${location.origin}${location.pathname}${location.search.replace(/#.*/, '')}#card-${card.id}`;
  const copyLink = async () => { try { await navigator.clipboard.writeText(cardLink()); toast2('Lien copié.'); } catch (error) { window.prompt('Copiez le lien de la carte :', cardLink()); } };
  cd('restore').addEventListener('click', () => cardAction({ action: 'restore_card' }).then(() => location.reload()).catch(() => {}));
  cd('complete').addEventListener('click', () => cardAction({ action: 'update_card', completed: card?.completed ? 0 : 1 }).catch(() => {}));
  const toggleDetails = cd('toggle-details');
  const updateDetailsLabel = () => { toggleDetails.textContent = showDetails ? 'Masquer les détails' : 'Afficher les détails'; };
  updateDetailsLabel();
  toggleDetails.addEventListener('click', () => { showDetails = !showDetails; updateDetailsLabel(); if (card) renderCard(card); });

  /* Pièces jointes : bouton, glisser-déposer de fichiers et collage d'image */
  const uploadFiles = async (files) => {
    if (!card) return;
    if (denied('attach_files')) { toast('Votre compte ne peut pas ajouter de pièces jointes.'); return; }
    for (const file of files) {
      if (file.size > 10 * 1024 * 1024) { toast(`« ${file.name} » dépasse 10 Mo.`); continue; }
      const body = new FormData();
      body.append('_csrf', csrf); body.append('action', 'upload_attachment'); body.append('task_id', String(card.id)); body.append('file', file, file.name || 'image.png');
      toast2(`Envoi de « ${file.name || 'image'} »…`);
      try {
        const response = await fetch(actionUrl, { method: 'POST', body, credentials: 'same-origin', headers: { 'X-Requested-With': 'fetch', Accept: 'application/json' } });
        let data = null; try { data = await response.json(); } catch (error) { data = null; }
        if (!response.ok || !data?.ok) throw new Error(data?.error || 'L’envoi du fichier a échoué (fichier trop lourd pour le serveur ?).');
        applyCard(data);
      } catch (error) { toast(error.message); }
    }
  };
  $$('[data-cd-file]', cardModal).forEach((input) => input.addEventListener('change', () => { uploadFiles([...input.files]); input.value = ''; closePopover(); }));
  const dropHint = cd('drop-hint');
  const modalBox = $('.modal-card', cardModal);
  modalBox.addEventListener('dragover', (event) => { if (card && event.dataTransfer?.types.includes('Files')) { event.preventDefault(); dropHint.hidden = false; } });
  modalBox.addEventListener('dragleave', (event) => { if (!modalBox.contains(event.relatedTarget)) dropHint.hidden = true; });
  modalBox.addEventListener('drop', (event) => { if (!event.dataTransfer?.files.length) return; event.preventDefault(); dropHint.hidden = true; uploadFiles([...event.dataTransfer.files]); });
  document.addEventListener('paste', (event) => {
    if (cardModal.hidden || !card) return;
    // Une image collée devient une pièce jointe, même si le curseur est dans un champ de texte.
    const files = [...(event.clipboardData?.files || [])].filter((file) => file.type.startsWith('image/') || !event.target.closest('input, textarea'));
    if (files.length) { event.preventDefault(); uploadFiles(files); }
  });

  /* Contenu des popovers */
  const popovers = {
    members: () => el('div', { class: 'pop-list' }, boardData.members.length ? boardData.members.map((member) => el('button', { type: 'button', class: 'pop-row', onclick: () => cardAction({ action: 'toggle_card_member', user_id: member.id }).then(() => showPopover('members')).catch(() => {}) },
      el('span', { class: 'avatar avatar-sm', text: member.initials }), el('span', { class: 'pop-row-text', text: member.name }), card.member_ids.includes(member.id) ? el('span', { class: 'pop-check', text: '✓' }) : null)) : el('p', { class: 'muted-block', text: 'Aucun membre sur ce tableau.' })),
    labels: () => {
      const wrap = el('div', { class: 'label-picker' });
      const list = () => wrap.replaceChildren(
        ...boardData.labels.map((label) => el('div', { class: 'label-pick-row' },
          el('input', { type: 'checkbox', checked: card.label_ids.includes(label.id), 'aria-label': label.name || labelColors[label.color], onchange: () => cardAction({ action: 'toggle_card_label', label_id: label.id }).catch(() => {}) }),
          el('button', { type: 'button', class: `card-label lc-${label.color} label-wide`, text: label.name, onclick: () => cardAction({ action: 'toggle_card_label', label_id: label.id }).then(list).catch(() => {}) }),
          el('button', { type: 'button', class: 'icon-button', title: 'Modifier', text: '✎', onclick: () => wrap.replaceChildren(labelEditor(label, () => { cardAction({ action: 'get_card' }).catch(() => {}); list(); })) }))),
        el('button', { type: 'button', class: 'button secondary full', text: 'Créer une étiquette', onclick: () => wrap.replaceChildren(labelEditor(null, (created) => { if (created) cardAction({ action: 'toggle_card_label', label_id: created.id }).then(list).catch(() => {}); else list(); })) }));
      list();
      return wrap;
    },
    checklist: () => {
      const input = el('input', { value: 'Checklist', maxlength: '160' });
      const add = () => cardAction({ action: 'add_checklist', title: input.value.trim() || 'Checklist' }).then((data) => { closePopover(); const section = $(`[data-checklist-id="${data.checklist_id}"]`, cardModal); $('.check-add-button', section)?.click(); }).catch(() => {});
      input.addEventListener('keydown', (event) => { if (event.key === 'Enter') { event.preventDefault(); add(); } });
      return el('div', { class: 'stack-form' }, el('span', { class: 'field-title', text: 'Titre' }), input, el('button', { type: 'button', class: 'button primary', text: 'Ajouter', onclick: add }));
    },
    dates: () => {
      const input = el('input', { type: 'date', value: card.due_date || '' });
      return el('div', { class: 'stack-form' }, el('span', { class: 'field-title', text: 'Date d’échéance' }), input,
        el('button', { type: 'button', class: 'button primary', text: 'Enregistrer', onclick: () => cardAction({ action: 'update_card', due_date: input.value }).then(closePopover).catch(() => {}) }),
        card.due_date ? el('button', { type: 'button', class: 'button secondary', text: 'Retirer', onclick: () => cardAction({ action: 'update_card', due_date: '' }).then(closePopover).catch(() => {}) }) : null);
    },
    add: () => el('div', { class: 'pop-list' }, [['labels', '🏷 Étiquettes'], ['dates', '◷ Dates'], ['checklist', '☑ Checklist'], ['members', '♙ Membres'], ['cover', '🖼 Couverture']].map(([name, text]) => el('button', { type: 'button', class: 'pop-row', text, onclick: () => showPopover(name) })),
      el('label', { class: 'pop-row' }, '📎 Pièce jointe', el('input', { type: 'file', multiple: true, hidden: true, onchange: (event) => { uploadFiles([...event.target.files]); closePopover(); } }))),
    more: () => el('div', { class: 'pop-list' },
      el('button', { type: 'button', class: 'pop-row', 'data-need': 'create_cards', text: '⧉ Copier la carte', onclick: () => showPopover('copy') }),
      el('button', { type: 'button', class: 'pop-row', text: '🔗 Copier le lien', onclick: () => { copyLink(); closePopover(); } }),
      card.archived ? el('button', { type: 'button', class: 'pop-row', 'data-need': 'edit_cards', text: '↺ Restaurer', onclick: () => cardAction({ action: 'restore_card' }).then(() => location.reload()).catch(() => {}) })
        : el('button', { type: 'button', class: 'pop-row', 'data-need': 'edit_cards', text: '▣ Archiver', onclick: () => { closePopover(); archiveCard(); } }),
      el('button', { type: 'button', class: 'pop-row cd-danger', 'data-need': 'delete_cards', text: '✕ Supprimer', onclick: () => { closePopover(); deleteCard(); } })),
    cover: () => el('div', { class: 'stack-form' },
      card.attachments.some((item) => item.is_image) ? el('span', { class: 'field-title', text: 'Images jointes' }) : null,
      card.attachments.some((item) => item.is_image) ? el('div', { class: 'cover-images' }, card.attachments.filter((item) => item.is_image).map((item) => el('button', { type: 'button', class: `cover-image${item.id === card.cover_attachment_id ? ' selected' : ''}`, title: item.filename, onclick: () => cardAction({ action: 'set_cover_image', attachment_id: item.id }).then(closePopover).catch(() => {}) }, el('img', { src: item.url, alt: item.filename })))) : null,
      el('label', { class: 'button secondary' }, 'Envoyer une image', el('input', { type: 'file', accept: 'image/*', hidden: true, onchange: (event) => { uploadFiles([...event.target.files]); closePopover(); } })),
      card.cover_attachment_id ? el('button', { type: 'button', class: 'button secondary', text: 'Retirer l’image de couverture', onclick: () => cardAction({ action: 'set_cover_image', attachment_id: 0 }).then(closePopover).catch(() => {}) }) : null,
      el('span', { class: 'field-title', text: 'Couleurs' }),
      el('div', { class: 'label-color-grid' }, Object.entries(labelColors).map(([key, title]) => el('button', { type: 'button', class: `label-color lc-${key}${card.cover === key ? ' selected' : ''}`, title, 'aria-label': title, onclick: () => cardAction({ action: 'update_card', cover: key }).then(closePopover).catch(() => {}) }))),
      card.cover ? el('button', { type: 'button', class: 'button secondary', text: 'Retirer la couverture', onclick: () => cardAction({ action: 'update_card', cover: '' }).then(closePopover).catch(() => {}) }) : null),
    copy: () => {
      const input = el('textarea', { rows: '2', maxlength: '160' });
      input.value = card.title;
      const copy = () => api({ action: 'copy_card', task_id: card.id, title: input.value.trim() || card.title }).then((data) => { closePopover(); applyCard(data); toast2('Carte copiée.'); }).catch((error) => toast(error.message));
      return el('div', { class: 'stack-form' }, el('span', { class: 'field-title', text: 'Titre' }), input, el('p', { class: 'muted-block', text: 'Les étiquettes, membres, checklists et la date sont copiés.' }), el('button', { type: 'button', class: 'button primary', text: 'Créer la carte', onclick: copy }));
    },
  };
  popovers.move = () => {
    const select = el('select', {}, $$('option', cd('list')).map((option) => el('option', { value: option.value, text: option.textContent, selected: option.value === String(card.list_id) })));
    return el('div', { class: 'stack-form' }, el('span', { class: 'field-title', text: 'Liste' }), select,
      el('button', { type: 'button', class: 'button primary', text: 'Déplacer', onclick: () => cardAction({ action: 'update_card', list_id: select.value }).then(closePopover).catch(() => {}) }));
  };
  const popoverTitles = { move: 'Déplacer la carte', add: 'Ajouter à la carte', more: 'Actions', members: 'Membres', labels: 'Étiquettes', checklist: 'Ajouter une checklist', dates: 'Dates', cover: 'Couverture', copy: 'Copier la carte' };
  let popoverAnchor = null;
  const showPopover = (name, anchor = popoverAnchor) => { if (!card || !anchor) return; popoverAnchor = anchor; openPopover(anchor, popoverTitles[name], popovers[name]()); };
  cardModal.addEventListener('click', (event) => {
    const trigger = event.target.closest('[data-pop]');
    if (!trigger) return;
    if (!popover.hidden && popoverAnchor === trigger) { closePopover(); return; }
    showPopover(trigger.dataset.pop, trigger);
  });
  const toast2 = (message) => { $$('.flash-toast, body.is-board .main-content > .flash').forEach((old) => old.remove()); const flash = el('div', { class: 'flash flash-toast', role: 'status', text: message }); document.body.appendChild(flash); setTimeout(() => dismissFlash(flash), 2500); };

  /* ---------- Menu rapide d'une carte (clic droit ou crayon) ---------- */
  let quick = null;
  const closeQuick = () => { quick?.remove(); quick = null; };
  const openFromQuick = async (front, popName) => {
    closeQuick();
    await openCard(front);
    if (popName && card) showPopover(popName, $(`.cd-actions [data-pop="${popName}"]`, cardModal) || $('[data-pop="more"]', cardModal));
  };
  const openQuickEdit = (front) => {
    closeQuick();
    const rect = front.getBoundingClientRect();
    const title = el('textarea', { class: 'quick-title', maxlength: '160' });
    title.value = $('.card-title', front)?.textContent.replace(/^✓/, '').trim() || '';
    const save = async () => {
      const value = title.value.trim();
      if (!value) return;
      try { const data = await api({ action: 'update_card', task_id: front.dataset.id, title: value }); applyCard(data); closeQuick(); } catch (error) { toast(error.message); }
    };
    title.addEventListener('keydown', (event) => { if (event.key === 'Enter') { event.preventDefault(); save(); } if (event.key === 'Escape') { event.preventDefault(); event.stopPropagation(); closeQuick(); } });
    const item = (icon, text, onclick) => el('button', { type: 'button', class: 'quick-item', onclick }, el('span', { class: 'quick-icon', text: icon }), text);
    const menu = el('div', { class: 'quick-menu' },
      item('▭', 'Ouvrir la carte', () => openFromQuick(front)),
      item('🏷', 'Modifier les étiquettes', () => openFromQuick(front, 'labels')),
      item('♙', 'Modifier les membres', () => openFromQuick(front, 'members')),
      item('🖼', 'Modifier la couverture', () => openFromQuick(front, 'cover')),
      item('◷', 'Modifier les dates', () => openFromQuick(front, 'dates')),
      item('→', 'Déplacer', () => openFromQuick(front, 'move')),
      item('⧉', 'Copier la carte', () => openFromQuick(front, 'copy')),
      item('🔗', 'Copier le lien', async () => { const link = `${location.origin}${location.pathname}${location.search}#card-${front.dataset.id}`; try { await navigator.clipboard.writeText(link); toast2('Lien copié.'); } catch (error) { window.prompt('Copiez le lien de la carte :', link); } closeQuick(); }),
      item('▣', 'Archiver', async () => { try { const data = await api({ action: 'archive_card', task_id: front.dataset.id }); applyCard(data); closeQuick(); toast2('Carte archivée.'); } catch (error) { toast(error.message); } }));
    const editor = el('div', { class: 'quick-editor' }, el('div', { class: 'quick-card' }, title), el('button', { type: 'button', class: 'button primary', text: 'Enregistrer', onclick: save }));
    quick = el('div', { class: 'quick-backdrop', onmousedown: (event) => { if (event.target === quick) closeQuick(); } }, editor, menu);
    document.body.appendChild(quick);
    const width = Math.max(rect.width, 240);
    editor.style.left = `${Math.min(rect.left, window.innerWidth - width - 8)}px`;
    editor.style.top = `${Math.min(rect.top, window.innerHeight - 160)}px`;
    editor.style.width = `${width}px`;
    const menuLeft = rect.left + width + 8 + 220 < window.innerWidth ? rect.left + width + 8 : Math.max(8, rect.left - 228);
    menu.style.left = `${menuLeft}px`;
    menu.style.top = `${Math.max(8, Math.min(rect.top, window.innerHeight - menu.offsetHeight - 8))}px`;
    title.focus(); title.select();
  };
  document.addEventListener('keydown', (event) => { if (event.key === 'Escape' && quick) { event.preventDefault(); event.stopPropagation(); closeQuick(); } }, true);
  canvas.addEventListener('contextmenu', (event) => {
    const front = event.target.closest('[data-card]');
    if (!front || drag?.touch || denied('edit_cards')) return;
    event.preventDefault();
    openQuickEdit(front);
  });

  canvas.addEventListener('keydown', (event) => { if (event.key === 'Enter' && event.target.matches('[data-card]')) openCard(event.target); });
  window.addEventListener('hashchange', () => {
    const match = location.hash.match(/^#card-(\d+)$/);
    const front = match ? document.getElementById(`card-${match[1]}`) : null;
    if (front) { front.scrollIntoView({ block: 'center', inline: 'center' }); openCard(front); }
  });
  const hashCard = location.hash.match(/^#card-(\d+)$/);
  if (hashCard) { const front = document.getElementById(`card-${hashCard[1]}`); if (front) { front.scrollIntoView({ block: 'center', inline: 'center' }); openCard(front); } }

  /* ---------- Automatisations (règles et boutons de carte) ---------- */
  const autoModal = document.getElementById('automationModal');
  const triggers = boardData.automation_triggers || {};
  const triggerTargets = boardData.automation_targets || {};
  const actionTypes = boardData.automation_actions || {};
  const listName = (id) => (boardData.lists.find((list) => list.id === Number(id)) || {}).name || '?';
  const labelText = (label) => label.name || labelColors[label.color] || label.color;
  const actionText = (action) => {
    let text = actionTypes[action.type] || action.type;
    if (action.list_id) text += ` « ${listName(action.list_id)} »`;
    if (action.label_id) { const label = labelById(action.label_id); text += ` « ${label ? labelText(label) : '?'} »`; }
    if (action.user_id) text += ` ${(boardData.members.find((m) => m.id === action.user_id) || {}).name || '?'}`;
    if (action.type === 'due_in') text = `Fixer l’échéance dans ${action.days} jour${action.days > 1 ? 's' : ''}`;
    if (action.text) text += ` « ${action.text} »`;
    if (action.button_id) text += ` « ${(boardData.automations.find((a) => a.id === action.button_id) || {}).name || '?'} »`;
    return text;
  };
  const memberName = (id) => (boardData.members.find((m) => m.id === Number(id)) || {}).name || 'une personne partie du tableau';
  const cardButtons = () => boardData.automations.filter((a) => a.kind === 'card_button');
  // Ce qu’une règle peut préciser selon son déclencheur : [choix par défaut, liste des choix].
  const targetChoices = {
    list: () => ['n’importe quelle liste', boardData.lists.map((l) => [l.id, l.name])],
    label: () => ['n’importe quelle étiquette', boardData.labels.map((l) => [l.id, labelText(l)])],
    member: () => ['n’importe quel membre', boardData.members.map((m) => [m.id, m.name])],
    button: () => ['n’importe quel bouton', cardButtons().map((b) => [b.id, `⚡ ${b.name}`])],
  };
  const ruleText = (rule) => {
    let text = triggers[rule.trigger_type] || '';
    const id = rule.trigger_list_id;
    const kind = id ? triggerTargets[rule.trigger_type] : '';
    if (kind === 'list') text += ` dans « ${listName(id)} »`;
    if (kind === 'label') text = text.replace('une étiquette', () => { const label = labelById(id); return `l’étiquette « ${label ? labelText(label) : '?'} »`; });
    if (kind === 'member') text = text.replace('un membre', () => memberName(id));
    if (kind === 'button') text = text.replace('un bouton', () => `le bouton « ${(cardButtons().find((b) => b.id === id) || {}).name || '?'} »`);
    return `Quand ${rule.trigger_user_id ? memberName(rule.trigger_user_id) : 'quelqu’un'} ${text}`;
  };
  let autoTab = 'rule';
  let autoEditing = null;
  const autoSave = (fields) => api({ project_id: projectId, ...fields }).then((data) => { boardData.automations = data.automations; renderAutomations(); return data; });
  const options = (items, selected) => items.map(([value, text]) => el('option', { value: String(value), text, selected: String(value) === String(selected) }));
  // Un choix supprimé depuis reste affiché : sinon la règle s’élargirait sans prévenir à « n’importe qui ».
  const choiceOptions = (anyLabel, items, selected) => options([[0, anyLabel], ...items, ...(!selected || items.some(([id]) => id === selected) ? [] : [[selected, '(n’existe plus)']])], selected || 0);
  const actionRow = (action, onRemove) => {
    const type = el('select', { 'aria-label': 'Action' }, options(Object.entries(actionTypes), action.type));
    const params = el('span', { class: 'auto-params' });
    const renderParams = () => {
      action.type = type.value;
      const fields = [];
      if (action.type === 'move_list') fields.push(el('select', { 'data-param': 'list_id', 'aria-label': 'Liste' }, options(boardData.lists.map((l) => [l.id, l.name]), action.list_id)));
      if (['add_label', 'remove_label'].includes(action.type)) fields.push(el('select', { 'data-param': 'label_id', 'aria-label': 'Étiquette' }, options(boardData.labels.map((l) => [l.id, labelText(l)]), action.label_id)));
      if (['add_member', 'remove_member'].includes(action.type)) fields.push(el('select', { 'data-param': 'user_id', 'aria-label': 'Membre' }, options(boardData.members.map((m) => [m.id, m.name]), action.user_id)));
      if (action.type === 'due_in') fields.push(el('input', { type: 'number', min: '0', max: '365', value: String(action.days ?? 3), 'data-param': 'days', 'aria-label': 'Nombre de jours' }), el('span', { text: 'jours' }));
      if (['add_checklist', 'comment'].includes(action.type)) fields.push(el('input', { value: action.text || '', maxlength: action.type === 'comment' ? '1000' : '160', placeholder: action.type === 'comment' ? 'Texte du commentaire' : 'Titre de la checklist', 'data-param': 'text', 'aria-label': 'Texte' }));
      if (['add_button', 'remove_button'].includes(action.type)) {
        const buttons = cardButtons();
        fields.push(buttons.length
          ? el('select', { 'data-param': 'button_id', 'aria-label': 'Bouton' }, options(buttons.map((b) => [b.id, `⚡ ${b.name}`]), action.button_id))
          : el('span', { class: 'auto-hint', text: 'Créez d’abord un bouton dans l’onglet « Boutons de carte ».' }));
      }
      params.replaceChildren(...fields);
    };
    type.addEventListener('change', renderParams);
    renderParams();
    const handle = el('span', { class: 'auto-step auto-drag', title: 'Glisser pour déplacer', 'aria-hidden': 'true', text: '⋮⋮' });
    const moveBy = (dir) => {
      const sibling = dir < 0 ? row.previousElementSibling : row.nextElementSibling;
      if (sibling) sibling.insertAdjacentElement(dir < 0 ? 'beforebegin' : 'afterend', row);
    };
    const row = el('div', { class: 'auto-action-row' }, handle, type, params,
      el('button', { type: 'button', class: 'icon-button auto-move', 'aria-label': 'Monter cette action', title: 'Monter', text: '↑', onclick: () => moveBy(-1) }),
      el('button', { type: 'button', class: 'icon-button auto-move', 'aria-label': 'Descendre cette action', title: 'Descendre', text: '↓', onclick: () => moveBy(1) }),
      el('button', { type: 'button', class: 'icon-button', 'aria-label': 'Retirer cette action', text: '×', onclick: () => { row.remove(); onRemove?.(); } }));
    // Only the handle starts a drag, so selects and inputs stay usable.
    handle.addEventListener('pointerdown', () => { row.draggable = true; });
    row.addEventListener('dragstart', (event) => { event.dataTransfer.effectAllowed = 'move'; event.dataTransfer.setData('text/plain', ''); row.classList.add('is-dragging'); });
    row.addEventListener('dragend', () => { row.draggable = false; row.classList.remove('is-dragging'); });
    handle.addEventListener('pointerup', () => { row.draggable = false; });
    row.read = () => {
      const result = { type: type.value };
      $$('[data-param]', params).forEach((field) => { result[field.dataset.param] = field.type === 'number' || field.tagName === 'SELECT' ? Number(field.value) : field.value.trim(); });
      return result;
    };
    return row;
  };
  const openAutoEditor = (automation) => {
    autoEditing = automation || { kind: autoTab, name: '', trigger_type: 'button_pressed', trigger_list_id: 0, trigger_user_id: 0, actions: [{ type: autoTab === 'rule' ? 'add_label' : 'move_list' }] };
    renderAutomations();
  };
  const renderAutoEditor = () => {
    const box = $('[data-auto-editor]', autoModal);
    if (!autoEditing) { box.replaceChildren(el('button', { type: 'button', class: 'button primary', text: autoTab === 'rule' ? '＋ Créer une règle' : '＋ Créer un bouton', onclick: () => openAutoEditor() })); return; }
    const isRule = autoEditing.kind === 'rule';
    const name = el('input', { value: autoEditing.name || '', maxlength: '100', placeholder: isRule ? 'Nom (facultatif)' : 'Nom du bouton, ex. « Prêt pour revue »' });
    const trigger = el('select', { 'aria-label': 'Déclencheur' }, options(Object.entries(triggers), autoEditing.trigger_type));
    const person = el('select', { 'aria-label': 'Personne' }, choiceOptions('n’importe qui', boardData.members.map((m) => [m.id, m.name]), autoEditing.trigger_user_id));
    const target = el('select', { 'aria-label': 'Précision' });
    const syncTrigger = () => {
      const kind = triggerTargets[trigger.value];
      target.hidden = !kind;
      const [anyLabel, items] = kind ? targetChoices[kind]() : ['', []];
      target.replaceChildren(...choiceOptions(anyLabel, items, trigger.value === autoEditing.trigger_type ? autoEditing.trigger_list_id : 0));
    };
    trigger.addEventListener('change', syncTrigger); syncTrigger();
    const onlyAdded = el('input', { type: 'checkbox', checked: !!autoEditing.only_added });
    const membersOnly = el('input', { type: 'checkbox', checked: !!autoEditing.members_only });
    const actionsBox = el('div', { class: 'auto-actions' }, autoEditing.actions.map((action) => actionRow({ ...action })));
    actionsBox.addEventListener('dragover', (event) => {
      const dragged = $('.auto-action-row.is-dragging', actionsBox);
      if (!dragged) return;
      event.preventDefault();
      const after = $$('.auto-action-row:not(.is-dragging)', actionsBox).find((r) => { const b = r.getBoundingClientRect(); return event.clientY < b.top + b.height / 2; });
      if (after) actionsBox.insertBefore(dragged, after); else actionsBox.appendChild(dragged);
    });
    actionsBox.addEventListener('drop', (event) => event.preventDefault());
    box.replaceChildren(el('form', { class: 'auto-editor', onsubmit: async (event) => {
      event.preventDefault();
      const actions = $$('.auto-action-row', actionsBox).map((row) => row.read());
      try {
        await autoSave({ action: 'save_automation', automation_id: autoEditing.id || 0, kind: autoEditing.kind, name: name.value.trim(), trigger_type: trigger.value, trigger_list_id: target.value, trigger_user_id: person.value, only_added: onlyAdded.checked ? 1 : 0, members_only: membersOnly.checked ? 1 : 0, actions: JSON.stringify(actions) });
        autoEditing = null; renderAutomations(); toast2('Automatisation enregistrée.');
      } catch (error) { toast(error.message); }
    } },
      el('h3', { text: autoEditing.id ? 'Modifier' : (isRule ? 'Nouvelle règle' : 'Nouveau bouton de carte') }),
      el('label', {}, isRule ? 'Nom' : 'Nom du bouton', name),
      isRule ? null : el('label', { class: 'auto-check' }, onlyAdded, 'Afficher seulement sur les cartes où une règle l’ajoute'),
      isRule ? null : el('label', { class: 'auto-check' }, membersOnly, 'Réservé aux membres de la carte (les autres le voient grisé)'),
      isRule ? el('div', { class: 'auto-block' }, el('span', { class: 'field-title', text: 'Déclencheur' }), el('div', { class: 'auto-trigger' }, el('span', { text: 'Quand' }), person, trigger, target)) : null,
      el('div', { class: 'auto-block' }, el('span', { class: 'field-title', text: 'Actions (exécutées dans l’ordre)' }), isRule ? null : el('span', { class: 'auto-hint', text: 'Facultatif : un bouton sans action peut lancer des règles différentes selon la personne qui appuie.' }), actionsBox,
        el('button', { type: 'button', class: 'button secondary', text: '＋ Ajouter une action', onclick: () => actionsBox.appendChild(actionRow({ type: 'add_label' })) })),
      el('div', { class: 'modal-actions' }, el('button', { type: 'button', class: 'button secondary', text: 'Annuler', onclick: () => { autoEditing = null; renderAutomations(); } }), el('button', { type: 'submit', class: 'button primary', text: 'Enregistrer' }))));
  };
  const renderAutomations = () => {
    decorateCards();
    if (!autoModal) return;
    $$('[data-auto-tab]', autoModal).forEach((tab) => { tab.classList.toggle('is-active', tab.dataset.autoTab === autoTab); tab.setAttribute('aria-selected', String(tab.dataset.autoTab === autoTab)); });
    $('[data-auto-intro]', autoModal).textContent = autoTab === 'rule'
      ? 'Une règle agit toute seule quand quelque chose se passe sur une carte. Vous pouvez la réserver à une personne. Exemple : quand Léa appuie sur le bouton « Je prends », ajouter l’étiquette « Léa ».'
      : 'Un bouton de carte apparaît dans chaque fiche de carte et lance plusieurs actions en un clic.';
    const items = boardData.automations.filter((item) => item.kind === autoTab);
    $('[data-auto-list]', autoModal).replaceChildren(...(items.length ? items.map((item) => el('div', { class: `auto-item${item.enabled ? '' : ' is-disabled'}` },
      el('div', { class: 'auto-item-text' }, el('b', { text: item.kind === 'rule' ? item.name || ruleText(item) : `⚡ ${item.name}${item.only_added ? ' (seulement sur les cartes où une règle l’ajoute)' : ''}${item.members_only ? ' 🔒 membres de la carte' : ''}` }),
        item.kind === 'rule' && item.name ? el('span', { class: 'auto-when', text: ruleText(item) }) : null,
        el('span', { text: item.actions.map(actionText).join(', puis ') || 'Aucune action propre : lance seulement les règles liées' })),
      el('div', { class: 'auto-item-actions' },
        el('label', { class: 'auto-switch', title: item.enabled ? 'Désactiver' : 'Activer' }, el('input', { type: 'checkbox', checked: item.enabled, onchange: () => autoSave({ action: 'toggle_automation', automation_id: item.id }).catch((e) => toast(e.message)) }), el('span', { class: 'sr-only', text: 'Activée' })),
        el('button', { type: 'button', class: 'mini-button', text: 'Modifier', onclick: () => openAutoEditor(JSON.parse(JSON.stringify(item))) }),
        el('button', { type: 'button', class: 'mini-button danger-mini', text: 'Supprimer', onclick: () => openConfirmation(`Supprimer « ${item.name || ruleText(item)} » ?`, () => autoSave({ action: 'delete_automation', automation_id: item.id }).catch((e) => toast(e.message))) }))))
      : [el('p', { class: 'muted-block', text: autoTab === 'rule' ? 'Aucune règle pour l’instant.' : 'Aucun bouton pour l’instant.' })]));
    renderAutoEditor();
    if (card) renderCardButtons(card);
  };
  if (autoModal) {
    bindModal('automationModal', 'data-open-automation', 'data-close-automation');
    $$('[data-auto-tab]', autoModal).forEach((tab) => tab.addEventListener('click', () => { autoTab = tab.dataset.autoTab; autoEditing = null; renderAutomations(); }));
    renderAutomations();
  }
  function renderCardButtons(data) {
    const box = cd('buttons');
    if (!box) return;
    const buttons = boardData.automations.filter((item) => item.kind === 'card_button' && item.enabled && !(data.hidden_buttons || []).includes(item.id) && (!item.only_added || (data.buttons || []).includes(item.id)));
    box.hidden = !buttons.length || data.archived;
    box.replaceChildren(el('span', { class: 'field-title', text: 'Boutons' }), el('div', { class: 'cd-chips' }, buttons.map((button) => el('button', { type: 'button', class: 'cd-chip-button cd-auto-button', disabled: button.members_only && !data.me_member, title: button.members_only && !data.me_member ? 'Réservé aux membres de la carte' : button.actions.map(actionText).join(', puis ') || button.name, text: `${button.members_only ? '🔒' : '⚡'} ${button.name}`, onclick: () => cardAction({ action: 'run_card_button', automation_id: button.id }).then(() => toast2(`« ${button.name} » exécuté.`)).catch(() => {}) }))));
  }

  /* ---------- Création rapide d'une carte ---------- */
  const closeComposer = (list) => {
    const form = $('[data-card-composer]', list);
    form.hidden = true;
    form.reset();
    $('.list-add-card', list).hidden = false;
  };
  const openComposer = (list) => {
    closeMenus();
    $$('[data-card-composer]:not([hidden])', canvas).forEach((form) => closeComposer(form.closest('[data-list]')));
    const form = $('[data-card-composer]', list);
    form.hidden = false;
    $('.list-add-card', list).hidden = true;
    const cards = $('[data-list-cards]', list);
    cards.scrollTop = cards.scrollHeight;
    $('textarea', form).focus();
  };
  const bindList = (list) => {
    $$('[data-open-composer]', list).forEach((button) => button.addEventListener('click', () => openComposer(list)));
    $('[data-close-composer]', list)?.addEventListener('click', () => closeComposer(list));
    const form = $('[data-card-composer]', list);
    const textarea = $('textarea', form);
    textarea.addEventListener('keydown', (event) => {
      if (event.key === 'Enter' && !event.shiftKey) { event.preventDefault(); form.requestSubmit(); }
      if (event.key === 'Escape') { event.preventDefault(); closeComposer(list); }
    });
    form.addEventListener('submit', async (event) => {
      event.preventDefault();
      const title = textarea.value.trim();
      if (!title || form.dataset.busy) return;
      form.dataset.busy = '1';
      try {
        const data = await apiOrReload({ action: 'create_task', list_id: list.dataset.listId, title });
        const cards = $('[data-list-cards]', list);
        cards.appendChild(fromHtml(data.card_html));
        applyCard(data);
        textarea.value = '';
        refreshCounts();
        applyFilters();
        cards.scrollTop = cards.scrollHeight;
        textarea.focus();
      } catch (error) { /* message déjà affiché */ } finally { delete form.dataset.busy; }
    });

    /* Renommer la liste */
    const titleInput = $('[data-list-rename]', list);
    titleInput.dataset.saved = titleInput.value;
    titleInput.addEventListener('keydown', (event) => {
      if (event.key === 'Enter') { event.preventDefault(); titleInput.blur(); }
      if (event.key === 'Escape') { event.preventDefault(); titleInput.value = titleInput.dataset.saved; titleInput.blur(); }
    });
    titleInput.addEventListener('blur', () => {
      const name = titleInput.value.trim();
      if (!name) { titleInput.value = titleInput.dataset.saved; return; }
      if (name === titleInput.dataset.saved) return;
      apiOrReload({ action: 'rename_list', list_id: list.dataset.listId, name }).then(() => {
        titleInput.dataset.saved = name;
        listOptions(list.dataset.listId).forEach((option) => { option.textContent = name; });
      }).catch(() => {});
    });

    /* Archiver / supprimer la liste */
    $('[data-archive-list]', list)?.addEventListener('click', () => {
      closeMenus();
      apiOrReload({ action: 'archive_list', list_id: list.dataset.listId }).then(() => {
        list.remove();
        listOptions(list.dataset.listId).forEach((option) => option.remove());
        toast2('Liste archivée. Retrouvez-la dans Menu du tableau, Éléments archivés.');
      }).catch(() => {});
    });
    $('[data-delete-list]', list)?.addEventListener('click', () => {
      closeMenus();
      const count = $$('[data-card]', list).length;
      openConfirmation(count ? `Supprimer la liste « ${titleInput.value} » et ses ${count} carte(s) ?` : `Supprimer la liste « ${titleInput.value} » ?`, () => {
        apiOrReload({ action: 'delete_list', list_id: list.dataset.listId }).then(() => {
          list.remove();
          listOptions(list.dataset.listId).forEach((option) => option.remove());
        }).catch(() => {});
      });
    });
  };
  $$('[data-list]', canvas).forEach(bindList);

  /* ---------- Ajout d'une liste ---------- */
  const listComposer = $('[data-list-composer]', canvas);
  const listAddButton = $('[data-open-list-composer]', canvas);
  const toggleListComposer = (open) => {
    listComposer.hidden = !open;
    listAddButton.hidden = open;
    if (open) $('input', listComposer).focus(); else listComposer.reset();
  };
  listAddButton.addEventListener('click', () => toggleListComposer(true));
  $('[data-close-list-composer]', canvas).addEventListener('click', () => toggleListComposer(false));
  $('input', listComposer).addEventListener('keydown', (event) => { if (event.key === 'Escape') { event.preventDefault(); toggleListComposer(false); } });
  listComposer.addEventListener('submit', async (event) => {
    event.preventDefault();
    const input = $('input', listComposer);
    const name = input.value.trim();
    if (!name || listComposer.dataset.busy) return;
    listComposer.dataset.busy = '1';
    try {
      const data = await apiOrReload({ action: 'create_list', project_id: projectId, name });
      const template = $('[data-list]', canvas);
      if (!template) { location.reload(); return; }
      const list = template.cloneNode(true);
      list.dataset.listId = data.list.id;
      $$('[data-card]', list).forEach((item) => item.remove());
      const title = $('[data-list-rename]', list);
      title.value = data.list.name;
      title.setAttribute('value', data.list.name);
      $('[data-card-composer]', list).hidden = true;
      $('.list-add-card', list).hidden = false;
      $$('details', list).forEach((menu) => { menu.open = false; });
      canvas.insertBefore(list, listComposer.closest('.list-new'));
      bindList(list);
      bindMenus(list);
      cd('list')?.appendChild(el('option', { value: String(data.list.id), text: data.list.name }));
      refreshCounts();
      input.value = '';
      input.focus();
      canvas.scrollLeft = canvas.scrollWidth;
    } catch (error) { /* message déjà affiché */ } finally { delete listComposer.dataset.busy; }
  });
  /* ---------- Glisser-déposer (souris, tactile, stylet) ---------- */
  const DRAG_THRESHOLD = 5;
  let drag = null;
  let autoScrollFrame = 0;

  const startDrag = (state, point) => {
    const rect = state.el.getBoundingClientRect();
    state.offsetX = point.clientX - rect.left;
    state.offsetY = point.clientY - rect.top;
    state.ghost = state.el.cloneNode(true);
    state.ghost.removeAttribute('id');
    state.ghost.classList.add('drag-ghost');
    state.ghost.style.width = `${rect.width}px`;
    state.ghost.style.height = `${rect.height}px`;
    document.body.appendChild(state.ghost);
    state.placeholder = document.createElement('div');
    state.placeholder.className = state.type === 'list' ? 'list list-placeholder' : 'card-placeholder';
    state.placeholder.style.height = `${rect.height}px`;
    state.el.after(state.placeholder);
    state.el.hidden = true;
    document.body.classList.add('is-dragging-active');
    state.started = true;
    closeMenus();
    moveGhost(point);
    autoScrollFrame = requestAnimationFrame(autoScroll);
  };
  const moveGhost = (point) => {
    drag.ghost.style.transform = `translate(${point.clientX - drag.offsetX}px, ${point.clientY - drag.offsetY}px) rotate(${drag.type === 'list' ? 2 : 4}deg)`;
  };
  // Point d'insertion : avant le premier élément dont le milieu est après le pointeur.
  const insertionPoint = (items, coord, axis) => items.find((item) => {
    const rect = item.getBoundingClientRect();
    return axis === 'y' ? coord < rect.top + rect.height / 2 : coord < rect.left + rect.width / 2;
  }) || null;
  const updatePlaceholder = (point) => {
    if (drag.type === 'card') {
      const lists = $$('[data-list]', canvas).filter((item) => !item.hidden);
      let list = lists.find((item) => { const rect = item.getBoundingClientRect(); return point.clientX >= rect.left && point.clientX <= rect.right; });
      if (!list) list = lists.reduce((best, item) => { const rect = item.getBoundingClientRect(); const distance = Math.abs(point.clientX - (rect.left + rect.width / 2)); return !best || distance < best.distance ? { item, distance } : best; }, null)?.item;
      if (!list) return;
      const container = $('[data-list-cards]', list);
      const before = insertionPoint($$('[data-card]', container).filter((item) => !item.hidden), point.clientY, 'y');
      if (before) { if (drag.placeholder.nextElementSibling !== before) container.insertBefore(drag.placeholder, before); }
      else if (drag.placeholder.parentElement !== container || drag.placeholder.nextElementSibling) container.appendChild(drag.placeholder);
      drag.overCards = container;
    } else {
      const before = insertionPoint($$(':scope > [data-list]', canvas).filter((item) => !item.hidden), point.clientX, 'x');
      const target = before || listComposer.closest('.list-new');
      if (drag.placeholder.nextElementSibling !== target) canvas.insertBefore(drag.placeholder, target);
    }
  };
  // Défilement automatique près des bords du tableau et des listes.
  const autoScroll = () => {
    if (!drag?.started) return;
    const { clientX: x, clientY: y } = drag.point;
    const edge = 70;
    const canvasRect = canvas.getBoundingClientRect();
    if (x < canvasRect.left + edge) canvas.scrollLeft -= Math.ceil((canvasRect.left + edge - x) / 5);
    else if (x > canvasRect.right - edge) canvas.scrollLeft += Math.ceil((x - canvasRect.right + edge) / 5);
    if (drag.type === 'card' && drag.overCards) {
      const rect = drag.overCards.getBoundingClientRect();
      if (y < rect.top + 40) drag.overCards.scrollTop -= 10;
      else if (y > rect.bottom - 40) drag.overCards.scrollTop += 10;
    }
    updatePlaceholder(drag.point);
    autoScrollFrame = requestAnimationFrame(autoScroll);
  };
  const removeDragListeners = () => {
    document.removeEventListener('pointermove', onPointerMove);
    document.removeEventListener('pointerup', onPointerUp);
    document.removeEventListener('pointercancel', onPointerCancel);
  };
  const finishDrag = (cancelled) => {
    cancelAnimationFrame(autoScrollFrame);
    const state = drag;
    drag = null;
    removeDragListeners();
    if (!state) return;
    clearTimeout(state.touchTimer);
    if (!state.started) return;
    suppressClickUntil = Date.now() + 250;
    state.ghost.remove();
    document.body.classList.remove('is-dragging-active');
    state.el.hidden = false;
    if (cancelled) { state.placeholder.remove(); return; }
    state.placeholder.replaceWith(state.el);
    if (state.type === 'card') {
      const list = state.el.closest('[data-list]');
      const position = $$('[data-card]', list).indexOf(state.el);
      if (list === state.originList && position === state.originIndex) return;
      refreshCounts();
      apiOrReload({ action: 'move_task', task_id: state.el.dataset.id, list_id: list.dataset.listId, position }).then((data) => { if (data.card_html) { applyCard(data); toast2('Automatisation exécutée.'); } }).catch(() => {});
    } else {
      const position = $$(':scope > [data-list]', canvas).indexOf(state.el);
      if (position === state.originIndex) return;
      apiOrReload({ action: 'move_list', list_id: state.el.dataset.listId, position }).catch(() => {});
    }
  };
  function onPointerMove(event) {
    if (!drag || event.pointerId !== drag.pointerId) return;
    drag.point = { clientX: event.clientX, clientY: event.clientY };
    if (!drag.started) {
      const moved = Math.hypot(event.clientX - drag.startX, event.clientY - drag.startY);
      if (drag.touch) { if (moved > 8) finishDrag(true); return; } // l'utilisateur fait défiler
      if (moved < DRAG_THRESHOLD) return;
      startDrag(drag, { clientX: drag.startX, clientY: drag.startY });
    }
    event.preventDefault();
    moveGhost(drag.point);
    updatePlaceholder(drag.point);
  }
  function onPointerUp(event) { if (drag && event.pointerId === drag.pointerId) finishDrag(false); }
  function onPointerCancel(event) { if (drag && event.pointerId === drag.pointerId) finishDrag(true); }
  document.addEventListener('keydown', (event) => { if (event.key === 'Escape' && drag?.started) { event.preventDefault(); finishDrag(true); } });

  canvas.addEventListener('pointerdown', (event) => {
    if (drag || (event.pointerType === 'mouse' && event.button !== 0)) return;
    const onTitle = event.target.matches('[data-list-rename]') && document.activeElement !== event.target;
    if (!onTitle && event.target.closest('input, textarea, select, button, a, summary, form, .dropdown-panel')) return;
    const card = event.target.closest('[data-card]');
    const handle = !card && event.target.closest('[data-list-handle]');
    const el = card || handle?.closest('[data-list]');
    if (!el || denied(card ? 'edit_cards' : 'manage_lists')) return;
    const container = card ? card.closest('[data-list]') : null;
    drag = {
      type: card ? 'card' : 'list', el, pointerId: event.pointerId, startX: event.clientX, startY: event.clientY, started: false,
      touch: event.pointerType === 'touch',
      point: { clientX: event.clientX, clientY: event.clientY },
      originList: container,
      originIndex: card ? $$('[data-card]', container).indexOf(card) : $$(':scope > [data-list]', canvas).indexOf(el),
    };
    // Sur écran tactile, un appui long démarre le glisser pour garder le défilement normal.
    if (drag.touch) {
      const state = drag;
      state.touchTimer = setTimeout(() => { if (drag === state && !state.started) { startDrag(state, state.point); navigator.vibrate?.(15); } }, 300);
    }
    document.addEventListener('pointermove', onPointerMove, { passive: false });
    document.addEventListener('pointerup', onPointerUp);
    document.addEventListener('pointercancel', onPointerCancel);
  });
  // Bloque le défilement tactile pendant un glisser.
  document.addEventListener('touchmove', (event) => { if (drag?.started) event.preventDefault(); }, { passive: false });
  canvas.addEventListener('contextmenu', (event) => { if (drag?.touch) event.preventDefault(); });
  // Le titre de liste prend le focus seulement après un clic sans glisser.
  canvas.addEventListener('mousedown', (event) => { if (event.target.matches('[data-list-rename]') && document.activeElement !== event.target) event.preventDefault(); });
  canvas.addEventListener('click', (event) => {
    if (Date.now() < suppressClickUntil) { event.preventDefault(); event.stopPropagation(); return; }
    const title = event.target.closest('[data-list-rename]');
    if (title && document.activeElement !== title) { title.focus(); title.select(); return; }
    const run = event.target.closest('[data-card-run]');
    if (run) {
      event.stopPropagation();
      const button = boardData.automations.find((b) => b.id === Number(run.dataset.cardRun));
      api({ action: 'run_card_button', task_id: run.closest('[data-card]').dataset.id, automation_id: run.dataset.cardRun })
        .then((data) => { applyCard(data); toast2(`« ${button?.name || 'Bouton'} » exécuté.`); }).catch((error) => toast(error.message));
      return;
    }
    const editButton = event.target.closest('[data-card-edit]');
    if (editButton) { event.stopPropagation(); openQuickEdit(editButton.closest('[data-card]')); return; }
    const front = event.target.closest('[data-card]');
    if (front) openCard(front);
  });
  // Glisser le fond du tableau pour défiler horizontalement.
  let pan = null;
  canvas.addEventListener('pointerdown', (event) => {
    if (event.pointerType !== 'mouse' || event.button !== 0 || (event.target !== canvas && !event.target.classList.contains('list-new'))) return;
    pan = { x: event.clientX, scroll: canvas.scrollLeft };
    canvas.classList.add('is-panning');
  });
  document.addEventListener('pointermove', (event) => { if (pan) canvas.scrollLeft = pan.scroll - (event.clientX - pan.x); });
  document.addEventListener('pointerup', () => { pan = null; canvas.classList.remove('is-panning'); });
})();
