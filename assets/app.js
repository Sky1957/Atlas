(() => {
  'use strict';
  const $ = (selector, root = document) => root.querySelector(selector);
  const $$ = (selector, root = document) => [...root.querySelectorAll(selector)];
  const csrf = $('meta[name="csrf-token"]')?.content || '';
  const actionUrl = $('meta[name="action-endpoint"]')?.content || '/action';

  /* ---------- Couleurs ---------- */
  // Texte lisible sur une couleur quelconque. Même règle que ink_on() dans app/theme.php.
  const luminance = (hex) => [1, 3, 5].map((i) => parseInt(hex.slice(i, i + 2), 16)).map((v) => (v <= 10 ? v / 255 / 12.92 : ((v / 255 + 0.055) / 1.055) ** 2.4)).reduce((sum, v, i) => sum + v * [0.2126, 0.7152, 0.0722][i], 0);
  const inkOn = (hex) => { const l = luminance(hex); if (1.05 / (l + 0.05) >= 4.5) return '#ffffff'; return (l + 0.05) / (luminance('#1d2330') + 0.05) >= 4.5 ? '#1d2330' : '#000000'; };
  const isHex = (color) => /^#[0-9a-f]{6}$/i.test(color || '');
  window.atlasInk = inkOn; // whiteboard.js
  // Si le navigateur ou un proxy a bloqué les attributs style, les mêmes couleurs passent par le script.
  const repairStyles = (root = document) => root.querySelectorAll('[style]').forEach((node) => { if (!node.style.cssText) node.style.cssText = node.getAttribute('style'); });
  repairStyles();
  const paintLabel = (node, color) => {
    [...node.classList].filter((name) => name.startsWith('lc-')).forEach((name) => node.classList.remove(name));
    ['--lc', '--lc-text'].forEach((name) => node.style.removeProperty(name));
    if (!color) return;
    node.classList.add(isHex(color) ? 'lc-free' : `lc-${color}`);
    if (isHex(color)) { node.style.setProperty('--lc', color); node.style.setProperty('--lc-text', inkOn(color)); }
  };

  // Une icône de assets/icons.svg.
  const iconsUrl = document.querySelector('meta[name="atlas-icons"]')?.content;
  const icon = (name) => {
    const svg = document.createElementNS('http://www.w3.org/2000/svg', 'svg');
    svg.setAttribute('class', 'ic'); svg.setAttribute('aria-hidden', 'true');
    svg.appendChild(document.createElementNS(svg.namespaceURI, 'use')).setAttribute('href', `${iconsUrl}#${name}`);
    return svg;
  };

  // Contenu d'une pastille : la photo de la personne, sinon ses initiales.
  const face = (person) => {
    if (!person.photo) return person.initials;
    const image = document.createElement('img');
    image.src = person.photo; image.alt = ''; image.draggable = false;
    return image;
  };

  /* ---------- Messages flash ---------- */
  const dismissFlash = (flash) => { if (!flash || flash.classList.contains('is-closing')) return; flash.classList.add('is-closing'); setTimeout(() => flash.remove(), 220); };
  $$('.flash').forEach((flash) => { $('.flash-close', flash)?.addEventListener('click', () => dismissFlash(flash)); if (!flash.closest('.auth-main')) setTimeout(() => dismissFlash(flash), 5000); });
  $$('[data-show-password]').forEach((button) => {
    const input = $('input', button.parentElement);
    const show = (visible) => { input.type = visible ? 'text' : 'password'; button.textContent = visible ? 'Masquer' : 'Afficher'; button.setAttribute('aria-label', visible ? 'Masquer le mot de passe' : 'Afficher le mot de passe'); };
    show(false);
    button.hidden = false;
    button.addEventListener('click', () => show(input.type === 'password'));
    input.form.addEventListener('submit', () => show(false)); // Sinon le navigateur garderait le mot de passe dans l'historique du champ.
  });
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
  // writes : une réponse demandée avant une modification locale est périmée, la mise à jour en direct l’ignore.
  const writes = { pending: 0, count: 0, done: () => {} };
  const trackWrite = (promise) => { writes.pending += 1; writes.count += 1; return promise.finally(() => { writes.pending -= 1; writes.done(); }); };
  const api = (fields) => (/^(get|read)_/.test(fields.action) ? send(fields) : trackWrite(send(fields)));
  const send = async (fields) => {
    const body = new FormData();
    Object.entries({ _csrf: csrf, ...fields }).forEach(([name, value]) => body.append(name, value instanceof Blob ? value : String(value)));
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
  // Onglets qui défilent sur téléphone : montrer celui qui est ouvert.
  const openTab = $('.adm-tab.is-active'); if (openTab) openTab.parentElement.scrollLeft = openTab.offsetLeft - openTab.parentElement.offsetLeft - 24;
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
  // Écouté sur le document : ces formulaires peuvent être remplacés par une mise à jour en direct.
  document.addEventListener('submit', (event) => {
    const form = event.target;
    if (form.matches('[data-confirm]')) {
      if (form.dataset.confirmed !== '1') {
        event.preventDefault();
        openConfirmation(form.dataset.confirm || 'Confirmer cette action ?', () => { form.dataset.confirmed = '1'; form.requestSubmit(); });
        return;
      }
      delete form.dataset.confirmed;
    }
    // Envoyé sans recharger ; la mise à jour en direct affiche ensuite le résultat.
    if (form.matches('[data-live-form]')) {
      event.preventDefault();
      api(Object.fromEntries(new FormData(form))).then(() => { if (form.closest('#boardSettingsModal')) form.closest('.modal-backdrop').hidden = true; }).catch((error) => toast(error.message));
    }
  });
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

  /* ---------- Créer son thème : la feuille du thème est rechargée avec les couleurs choisies ---------- */
  const themeEditor = $('[data-theme-editor]');
  if (themeEditor) {
    const link = $('[data-theme-link]');
    const saved = link.href;
    const inputs = $$('input[type="color"]', themeEditor);
    const start = $('[data-theme-start]', themeEditor);
    const initial = inputs.map((input) => input.value);
    let timer = null;
    // L'ancienne feuille reste jusqu'à l'arrivée de la nouvelle : pas de page sans couleurs.
    const use = (href) => {
      const old = $$('[data-theme-link]');
      const fresh = link.cloneNode();
      fresh.href = href;
      fresh.addEventListener('load', () => old.forEach((node) => node.remove()));
      old[old.length - 1].after(fresh);
    };
    const label = () => inputs.forEach((input) => { $('code', input.closest('label')).textContent = input.value; });
    const show = () => {
      label();
      clearTimeout(timer);
      timer = setTimeout(() => {
        const url = new URL(saved);
        url.searchParams.set('theme', inputs.map((input) => input.value.slice(1)).join('-'));
        use(url.href);
      }, 120);
    };
    inputs.forEach((input) => input.addEventListener('input', show));
    start.addEventListener('change', () => { if (!start.value) return; start.value.split('-').forEach((hex, i) => { inputs[i].value = `#${hex}`; }); show(); });
    $('[data-theme-cancel]', themeEditor).addEventListener('click', () => { clearTimeout(timer); inputs.forEach((input, i) => { input.value = initial[i]; }); start.value = ''; label(); use(saved); });
  }

  /* ---------- Sélecteur de couleur d'Atlas ---------- */
  // Remplace la fenêtre du système pour tout <input type="color">, qui garde la valeur et reçoit « input » puis « change » au moment du choix.
  // data-live-color : reçoit aussi « input » pendant le réglage, et retrouve sa couleur si on annule.
  const hsvToHex = (h, s, v) => `#${[5, 3, 1].map((n) => { const k = (n + h / 60) % 6; return Math.round(255 * v * (1 - s * Math.max(0, Math.min(k, 4 - k, 1)))).toString(16).padStart(2, '0'); }).join('')}`;
  const hexToHsv = (hex) => {
    const [r, g, b] = [1, 3, 5].map((i) => parseInt(hex.slice(i, i + 2), 16) / 255);
    const max = Math.max(r, g, b); const range = max - Math.min(r, g, b);
    const h = !range ? 0 : max === r ? ((g - b) / range + 6) % 6 : max === g ? (b - r) / range + 2 : (r - g) / range + 4;
    return [h * 60, max ? range / max : 0, max];
  };
  const PICKER_COLORS = ['#c8423a', '#f2994a', '#f2c94c', '#3fb68b', '#0d7a6f', '#4a90e2', '#3a5bd9', '#7a4fd0', '#f178b6', '#1d2330'];
  const openColorPicker = (input) => {
    const initial = input.value;
    const live = input.matches('[data-live-color]');
    let hex = initial; let [h, s, v] = hexToHsv(hex);
    const backdrop = document.createElement('div');
    backdrop.className = 'picker-backdrop';
    backdrop.innerHTML = `<div class="picker" role="dialog" aria-modal="true" aria-label="Choisir une couleur">
      <div class="picker-area" tabindex="0" role="slider" aria-label="Intensité et luminosité" aria-valuemin="0" aria-valuemax="100"><i></i></div>
      <input class="picker-hue" type="range" min="0" max="359" aria-label="Teinte">
      <div class="picker-presets">${PICKER_COLORS.map((color) => `<button type="button" data-preset="${color}" aria-label="Couleur ${color}"></button>`).join('')}</div>
      <div class="picker-code"><span class="picker-preview"></span><input type="text" maxlength="7" spellcheck="false" autocomplete="off" aria-label="Code de la couleur"></div>
      <div class="picker-actions"><button type="button" class="button secondary" data-picker-cancel>Annuler</button><button type="button" class="button primary" data-picker-ok>Choisir</button></div>
    </div>`;
    const panel = backdrop.firstElementChild;
    const area = $('.picker-area', panel); const hue = $('.picker-hue', panel); const code = $('.picker-code input', panel);
    $$('[data-preset]', panel).forEach((button) => { button.style.background = button.dataset.preset; button.addEventListener('click', () => setHex(button.dataset.preset)); });
    const paint = () => {
      area.style.backgroundColor = hsvToHex(h, 1, 1);
      area.firstElementChild.style.cssText = `left:${s * 100}%;top:${(1 - v) * 100}%;background:${hex}`;
      area.setAttribute('aria-valuenow', Math.round(s * 100));
      area.setAttribute('aria-valuetext', `Intensité ${Math.round(s * 100)} %, luminosité ${Math.round(v * 100)} %`);
      hue.value = h;
      $('.picker-preview', panel).style.background = hex;
      if (document.activeElement !== code) code.value = hex;
      code.removeAttribute('aria-invalid');
    };
    const emit = (...names) => names.forEach((name) => input.dispatchEvent(new Event(name, { bubbles: true })));
    const changed = () => { paint(); if (live) { input.value = hex; emit('input'); } };
    const setHex = (value) => { hex = value.toLowerCase(); const next = hexToHsv(hex); h = next[1] ? next[0] : h; [, s, v] = next; changed(); };
    const setHsv = (nextH, nextS, nextV) => { h = nextH; s = Math.min(1, Math.max(0, nextS)); v = Math.min(1, Math.max(0, nextV)); hex = hsvToHex(h, s, v); changed(); };
    const place = () => {
      const anchor = (input.closest('label') || input).getBoundingClientRect();
      const { offsetWidth: width, offsetHeight: height } = panel;
      const below = anchor.bottom + 8 + height <= window.innerHeight - 8;
      const top = below || anchor.top - 8 - height < 8 ? anchor.bottom + 8 : anchor.top - 8 - height;
      panel.style.left = `${Math.max(8, Math.min(anchor.left, window.innerWidth - width - 8))}px`;
      panel.style.top = `${Math.max(8, Math.min(top, window.innerHeight - height - 8))}px`;
    };
    const close = (keep) => {
      if (keep && code.getAttribute('aria-invalid')) { code.focus(); return; }
      window.removeEventListener('keydown', onEscape, true); window.removeEventListener('resize', place);
      backdrop.remove(); input.focus({ preventScroll: true });
      if (keep) { input.value = hex; emit('input', 'change'); } else if (live && input.value !== initial) { input.value = initial; emit('input'); }
    };
    // Avant les autres raccourcis de la page : Échap ferme seulement le sélecteur.
    const onEscape = (event) => { if (event.key === 'Escape') { event.preventDefault(); event.stopImmediatePropagation(); close(false); } };
    const drag = (event) => { const box = area.getBoundingClientRect(); setHsv(h, (event.clientX - box.left) / box.width, 1 - (event.clientY - box.top) / box.height); };
    area.addEventListener('pointerdown', (event) => { if (event.button) return; area.setPointerCapture(event.pointerId); drag(event); });
    area.addEventListener('pointermove', (event) => { if (area.hasPointerCapture(event.pointerId)) drag(event); });
    area.addEventListener('keydown', (event) => {
      const move = { ArrowLeft: [-1, 0], ArrowRight: [1, 0], ArrowUp: [0, 1], ArrowDown: [0, -1] }[event.key];
      if (!move) return;
      event.preventDefault();
      const step = event.shiftKey ? 0.1 : 0.01;
      setHsv(h, s + move[0] * step, v + move[1] * step);
    });
    hue.addEventListener('input', () => setHsv(Number(hue.value), s, v));
    code.addEventListener('input', () => {
      const value = `#${code.value.trim().replace(/^#/, '')}`;
      if (isHex(value)) setHex(value); else code.setAttribute('aria-invalid', 'true');
    });
    panel.addEventListener('keydown', (event) => {
      if (event.key === 'Enter' && !event.target.matches('button')) { event.preventDefault(); close(true); }
      if (event.key !== 'Tab') return;
      const stops = [area, hue, ...$$('[data-preset]', panel), code, ...$$('.picker-actions button', panel)];
      const edge = event.shiftKey ? stops[0] : stops[stops.length - 1];
      if (document.activeElement === edge) { event.preventDefault(); (event.shiftKey ? stops[stops.length - 1] : stops[0]).focus(); }
    });
    $('[data-picker-ok]', panel).addEventListener('click', () => close(true));
    $('[data-picker-cancel]', panel).addEventListener('click', () => close(false));
    // Les menus, fenêtres et raccourcis placés dessous ne doivent rien recevoir.
    ['mousedown', 'pointerdown', 'click', 'keydown'].forEach((name) => backdrop.addEventListener(name, (event) => event.stopPropagation()));
    backdrop.addEventListener('mousedown', (event) => { if (event.target === backdrop) { event.preventDefault(); close(false); } });
    window.addEventListener('keydown', onEscape, true); window.addEventListener('resize', place);
    document.body.appendChild(backdrop);
    paint(); place(); area.focus({ preventScroll: true });
  };
  document.addEventListener('click', (event) => {
    if (!event.target.matches?.('input[type="color"]')) return;
    event.preventDefault();
    if (!event.target.disabled && !$('.picker-backdrop')) openColorPicker(event.target);
  });

  /* ---------- Champs de couleur ---------- */
  // Case « ma couleur » : montre la couleur libre choisie, ou l'arc-en-ciel.
  const paintFree = (free, color) => {
    free.classList.toggle('selected', Boolean(color));
    free.style.background = color || '';
    free.style.color = color ? inkOn(color) : '';
    if (color) $('input', free).value = color;
  };
  $$('[data-color-picker]').forEach((picker) => {
    const input = $('[data-color-input]', picker);
    const free = $('[data-color-free]', picker);
    const swatches = $$('[data-color]', picker);
    const boardPreview = picker.closest('form')?.querySelector('[data-board-preview]');
    const setColor = (color) => {
      input.value = color;
      const known = swatches.find((swatch) => swatch.dataset.color === color.toLowerCase());
      swatches.forEach((swatch) => swatch.classList.toggle('selected', swatch === known));
      paintFree(free, known ? '' : color);
      boardPreview?.style.setProperty('--board-color', known?.dataset.display || color);
    };
    swatches.forEach((swatch) => swatch.addEventListener('click', () => setColor(swatch.dataset.color)));
    $('input', free).addEventListener('input', (event) => setColor(event.target.value));
    picker.addEventListener('atlas:color', (event) => setColor(event.detail));
    setColor(input.value);
  });
  $$('[data-submit-color]').forEach((input) => input.addEventListener('change', () => input.form.submit()));

  /* ---------- Recadrage d'une image ---------- */
  // Firefox peut brouiller les images lues dans la page (protection contre le pistage) : le recadrage est alors impossible.
  const canCrop = () => {
    const canvas = document.createElement('canvas'); canvas.width = canvas.height = 8;
    const context = canvas.getContext('2d');
    context.fillStyle = '#4080c0'; context.fillRect(0, 0, 8, 8);
    return context.getImageData(0, 0, 8, 8).data.every((value, i) => Math.abs(value - [64, 128, 192, 255][i % 4]) <= 4);
  };
  const readImage = async (file) => {
    const reader = new FileReader();
    await new Promise((resolve, reject) => { reader.onload = resolve; reader.onerror = reject; reader.readAsDataURL(file); });
    return reader.result;
  };
  const CROP_ZOOM = 5;
  // Renvoie l'image recadrée (Blob), null pour garder l'image entière, undefined si la personne annule.
  const cropImage = async (src, { ratio, width, title, round = false, whole = false }) => {
    const image = new Image();
    image.src = src;
    await image.decode();
    const { naturalWidth: fullWidth, naturalHeight: fullHeight } = image;
    if (!fullWidth || !fullHeight) throw new Error('Image sans dimensions.');
    const focused = document.activeElement;
    const backdrop = document.createElement('div');
    backdrop.className = 'picker-backdrop crop-backdrop';
    backdrop.innerHTML = `<div class="crop" role="dialog" aria-modal="true" aria-labelledby="cropTitle">
      <h2 id="cropTitle"></h2>
      <div class="crop-frame${round ? ' is-round' : ''}" tabindex="0" role="application" aria-label="Image à recadrer" aria-describedby="cropHelp"></div>
      <label class="crop-zoom">Zoom<input type="range" min="1" max="${CROP_ZOOM}" step="0.01" value="1"></label>
      <p id="cropHelp">Faites glisser l’image pour la placer. Au clavier : flèches pour déplacer, + et − pour zoomer.</p>
      <div class="picker-actions">${whole ? '<button type="button" class="button secondary" data-crop-whole>Image entière</button>' : ''}<button type="button" class="button secondary" data-crop-cancel>Annuler</button><button type="button" class="button primary" data-crop-ok>Valider</button></div>
    </div>`;
    $('h2', backdrop).textContent = title;
    const frame = $('.crop-frame', backdrop); const slider = $('input', backdrop);
    image.alt = ''; image.draggable = false; frame.style.aspectRatio = String(ratio); frame.append(image);
    // Partie gardée, en pixels de l'image : coin (x, y) et largeur cropWidth.
    const widest = Math.min(fullWidth, fullHeight * ratio);
    let zoom = 1; let cropWidth = widest; let x = (fullWidth - widest) / 2; let y = (fullHeight - widest / ratio) / 2;
    const place = () => {
      const cropHeight = cropWidth / ratio;
      x = Math.max(0, Math.min(x, fullWidth - cropWidth)); y = Math.max(0, Math.min(y, fullHeight - cropHeight));
      image.style.width = `${(fullWidth / cropWidth) * 100}%`; image.style.height = `${(fullHeight / cropHeight) * 100}%`;
      image.style.left = `${(-x / cropWidth) * 100}%`; image.style.top = `${(-y / cropHeight) * 100}%`;
      slider.value = zoom; slider.setAttribute('aria-valuetext', `${Math.round(zoom * 100)} %`);
    };
    // Le point visé (0 à 1 dans le cadre) reste sous le curseur ou entre les doigts.
    const zoomTo = (value, atX = 0.5, atY = 0.5) => {
      const before = cropWidth;
      zoom = Math.max(1, Math.min(CROP_ZOOM, value)); cropWidth = widest / zoom;
      x += (before - cropWidth) * atX; y += ((before - cropWidth) / ratio) * atY;
      place();
    };
    const pointers = new Map();
    const gesture = () => {
      const [a, b = a] = [...pointers.values()];
      return { x: (a.x + b.x) / 2, y: (a.y + b.y) / 2, gap: Math.hypot(a.x - b.x, a.y - b.y) };
    };
    frame.addEventListener('pointerdown', (event) => { if (event.button || pointers.size > 1) return; frame.setPointerCapture(event.pointerId); pointers.set(event.pointerId, { x: event.clientX, y: event.clientY }); });
    frame.addEventListener('pointermove', (event) => {
      if (!pointers.has(event.pointerId)) return;
      const from = gesture();
      pointers.set(event.pointerId, { x: event.clientX, y: event.clientY });
      const to = gesture(); const box = frame.getBoundingClientRect();
      x -= ((to.x - from.x) / box.width) * cropWidth; y -= ((to.y - from.y) / box.width) * cropWidth;
      if (from.gap && to.gap) zoomTo(zoom * (to.gap / from.gap), (to.x - box.left) / box.width, (to.y - box.top) / box.height); else place();
    });
    ['pointerup', 'pointercancel'].forEach((name) => frame.addEventListener(name, (event) => pointers.delete(event.pointerId)));
    frame.addEventListener('wheel', (event) => {
      event.preventDefault();
      const box = frame.getBoundingClientRect();
      zoomTo(zoom * (event.deltaY < 0 ? 1.1 : 1 / 1.1), (event.clientX - box.left) / box.width, (event.clientY - box.top) / box.height);
    }, { passive: false });
    frame.addEventListener('keydown', (event) => {
      const move = { ArrowLeft: [-1, 0], ArrowRight: [1, 0], ArrowUp: [0, -1], ArrowDown: [0, 1] }[event.key];
      if (move) { const step = cropWidth * (event.shiftKey ? 0.1 : 0.02); x += move[0] * step; y += move[1] * step; place(); }
      else if (['+', '='].includes(event.key)) zoomTo(zoom + 0.1);
      else if (event.key === '-') zoomTo(zoom - 0.1);
      else return;
      event.preventDefault();
    });
    slider.addEventListener('input', () => zoomTo(Number(slider.value)));
    place();
    return new Promise((resolve, reject) => {
      const close = () => { window.removeEventListener('keydown', onEscape, true); backdrop.remove(); focused?.focus?.({ preventScroll: true }); };
      const cancel = () => { close(); resolve(undefined); };
      const accept = () => {
        const canvas = document.createElement('canvas');
        canvas.width = Math.max(1, Math.round(Math.min(width, cropWidth))); canvas.height = Math.max(1, Math.round(canvas.width / ratio));
        const context = canvas.getContext('2d');
        context.imageSmoothingQuality = 'high';
        context.drawImage(image, x, y, cropWidth, cropWidth / ratio, 0, 0, canvas.width, canvas.height);
        canvas.toBlob((blob) => { close(); if (blob) resolve(blob); else reject(new Error('Image illisible.')); }, 'image/webp', 0.88);
      };
      // Avant les autres raccourcis de la page : Échap ferme seulement cette fenêtre.
      const onEscape = (event) => { if (event.key === 'Escape') { event.preventDefault(); event.stopImmediatePropagation(); cancel(); } };
      backdrop.addEventListener('keydown', (event) => {
        if (event.key === 'Enter' && !event.target.matches('button')) { event.preventDefault(); accept(); }
        if (event.key !== 'Tab') return;
        const stops = [frame, slider, ...$$('button', backdrop)];
        const edge = event.shiftKey ? stops[0] : stops[stops.length - 1];
        if (document.activeElement === edge) { event.preventDefault(); (event.shiftKey ? stops[stops.length - 1] : stops[0]).focus(); }
      });
      $('[data-crop-ok]', backdrop).addEventListener('click', accept);
      $('[data-crop-cancel]', backdrop).addEventListener('click', cancel);
      $('[data-crop-whole]', backdrop)?.addEventListener('click', () => { close(); resolve(null); });
      // Les menus, fenêtres et raccourcis placés dessous ne doivent rien recevoir.
      ['mousedown', 'pointerdown', 'click', 'keydown'].forEach((name) => backdrop.addEventListener(name, (event) => event.stopPropagation()));
      window.addEventListener('keydown', onEscape, true);
      document.body.append(backdrop);
      frame.focus({ preventScroll: true });
    });
  };

  /* ---------- Photo de profil ---------- */
  const avatarForm = $('[data-avatar-form]');
  if (avatarForm) {
    const input = $('input[type=file]', avatarForm);
    const button = $('[data-avatar-pick]', avatarForm);
    button.addEventListener('click', () => input.click());
    input.addEventListener('change', async () => {
      if (!input.files.length) return;
      button.disabled = true;
      try {
        if (canCrop()) {
          // Seul le carré de 256 pixels est envoyé : ni le poids ni les données GPS d'une photo de téléphone ne partent.
          const blob = await cropImage(await readImage(input.files[0]), { ratio: 1, width: 256, title: 'Recadrer la photo', round: true });
          if (!blob) { input.value = ''; button.disabled = false; button.focus(); return; }
          const files = new DataTransfer();
          files.items.add(new File([blob], 'photo', { type: blob.type }));
          input.files = files.files;
        } else $('[name=whole]', avatarForm).value = '1';
        avatarForm.submit();
      } catch {
        input.value = '';
        button.disabled = false;
        toast('Cette image ne peut pas être lue. Choisissez une image PNG, JPEG, GIF ou WebP.');
      }
    });
  }

  /* ---------- Recherche (Ctrl+K) ---------- */
  const search = $('#globalSearch');
  document.addEventListener('keydown', (event) => {
    if ((event.metaKey || event.ctrlKey) && event.key.toLowerCase() === 'k') { event.preventDefault(); search?.focus(); search?.select(); }
  });
  search?.addEventListener('input', () => {
    if (window.atlasFilter) { window.atlasFilter(); return; }
    const term = search.value.toLowerCase().trim();
    $$('[data-card], [data-search-item]').forEach((item) => { item.hidden = Boolean(term) && !(item.dataset.searchItem || item.textContent).toLowerCase().includes(term); });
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
        const avatar = document.createElement('span'); avatar.className = 'avatar avatar-sm'; avatar.append(item.type === 'due' ? icon('clock') : item.type === 'update' ? icon('update') : face(item));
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
  /* ---------- Accueil : mise à jour en direct et favoris ---------- */
  const home = $('[data-home]');
  if (home) {
    let homeTimer = 0;
    let homeCheck = 0;
    const checkHome = async () => {
      if (document.hidden || writes.pending) return;
      const check = ++homeCheck;
      const { count } = writes;
      try {
        const response = await fetch(`${location.pathname}?${new URLSearchParams({ home: 1, rev: home.dataset.rev })}`, { credentials: 'same-origin', redirect: 'manual', headers: { 'X-Requested-With': 'fetch' } });
        const page = response.status === 200 ? new DOMParser().parseFromString(await response.text(), 'text/html') : null;
        const fresh = page && $('[data-home]', page);
        if (check !== homeCheck || count !== writes.count) return;
        // Session expirée, droits ou espace changés : la page rechargée le montre, sans couper une saisie.
        if (response.type === 'opaqueredirect' || (fresh && (page.body.dataset.deny !== document.body.dataset.deny || fresh.dataset.workspace !== home.dataset.workspace))) { if ($$('.modal-backdrop').every((modal) => modal.hidden)) location.reload(); return; }
        if (!fresh) return;
        home.dataset.rev = fresh.dataset.rev;
        $$('[data-live]').forEach((region) => {
          const next = $(`[data-live="${region.dataset.live}"]`, page);
          if (!next || next.innerHTML === region.innerHTML) return;
          const active = region.contains(document.activeElement) ? document.activeElement : null;
          const same = active && (active.dataset.star ? `[data-star="${active.dataset.star}"]` : active.matches('a') ? `a[href="${CSS.escape(active.getAttribute('href'))}"]` : 'summary');
          const opened = Boolean($('details[open]', region));
          region.replaceChildren(...document.importNode(next, true).childNodes);
          const details = $('details', region);
          if (details) details.open = opened;
          if (same) $(same, region)?.focus({ preventScroll: true });
          repairStyles(region);
        });
        if (search?.value) search.dispatchEvent(new Event('input'));
      } catch (error) { /* hors ligne : nouvel essai au prochain passage */ }
    };
    const homeLoop = async () => { clearTimeout(homeTimer); await checkHome(); clearTimeout(homeTimer); homeTimer = setTimeout(homeLoop, 3000); };
    writes.done = homeLoop;
    document.addEventListener('visibilitychange', () => { if (!document.hidden) homeLoop(); });
    homeTimer = setTimeout(homeLoop, 3000);
    home.addEventListener('click', (event) => {
      const star = event.target.closest('[data-star]');
      if (star) api({ action: 'toggle_star', project_id: star.dataset.star }).catch((error) => toast(error.message));
    });
  }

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

  const el = (tag, attrs = {}, ...children) => {
    const node = document.createElement(tag);
    Object.entries(attrs).forEach(([key, value]) => {
      if (value === null || value === undefined || value === false || key === 'icon') return;
      if (key === 'class') node.className = value;
      else if (key === 'text') node.textContent = value;
      else if (key === 'lc') paintLabel(node, value);
      else if (key.startsWith('on')) node.addEventListener(key.slice(2), value);
      else node.setAttribute(key, value === true ? '' : value);
    });
    children.flat().forEach((child) => { if (child !== null && child !== undefined && child !== false) node.append(child); });
    if (attrs.icon) node.prepend(icon(attrs.icon), node.childNodes.length ? ' ' : '');
    return node;
  };
  const fromHtml = (html) => { const template = document.createElement('template'); template.innerHTML = html.trim(); return template.content.firstElementChild; };
  const paintList = (list, color) => { list.classList.toggle('has-color', Boolean(color)); if (color) list.style.setProperty('--list-color', color); else list.style.removeProperty('--list-color'); };
  // Code de couleur d'un nom de LABEL_COLORS, lu dans la feuille de style.
  const labelHex = (key) => { if (isHex(key)) return key; const probe = el('i', { class: `lc-${key}` }); document.body.append(probe); const hex = getComputedStyle(probe).getPropertyValue('--lc').trim(); probe.remove(); return hex; };
  const refreshCounts = () => $$('[data-list]', canvas).forEach((list) => {
    $$('[data-list-count]', list).forEach((count) => { count.textContent = String($$('[data-card]', list).length); });
  });
  const listOptions = (listId) => $$(`#cardModal [data-cd-list] option[value="${listId}"]`);
  const memberById = (id) => boardData.members.find((member) => member.id === Number(id));
  const labelById = (id) => boardData.labels.find((label) => label.id === Number(id));

  /* ---------- Diagramme de Gantt ---------- */
  const ganttBox = $('[data-gantt]', board);
  const ganttScroll = $('[data-gantt-scroll]', board);
  let ganttCards = JSON.parse($('#ganttData').textContent);
  const isGantt = () => board.classList.contains('is-gantt');
  const monthNames = ['janv.', 'févr.', 'mars', 'avr.', 'mai', 'juin', 'juil.', 'août', 'sept.', 'oct.', 'nov.', 'déc.'];
  const dateParts = (date) => date.split('-').map(Number);
  const monthIndex = (date) => { const [year, month] = dateParts(date); return year * 12 + month - 1; };
  const today = () => { const now = new Date(); return [now.getFullYear(), String(now.getMonth() + 1).padStart(2, '0'), String(now.getDate()).padStart(2, '0')].join('-'); };
  const shortDate = (date) => { const [year, month, day] = dateParts(date); return `${day} ${monthNames[month - 1]} ${year}`; };
  const quarterOf = (month) => Math.floor(month / 3) * 3;
  // Par défaut : le trimestre de la plus ancienne tâche en cours, sans remonter à plus de deux trimestres.
  const defaultMonth = () => {
    const now = quarterOf(monthIndex(today()));
    const open = ganttCards.filter((item) => !item.done && (item.start || item.due)).map((item) => quarterOf(monthIndex(item.start || item.due)));
    return Math.max(now - 6, Math.min(now, ...open));
  };
  let ganttMonth = null;
  // Les 12 mois ont la même largeur : position d’une date en pourcentage. atEnd : à la fin de ce jour-là.
  const ganttPercent = (date, atEnd) => {
    const [year, month, day] = dateParts(date);
    return ((monthIndex(date) - ganttMonth + (day - (atEnd ? 0 : 1)) / new Date(year, month, 0).getDate()) / 12) * 100;
  };
  const ganttStatus = (item) => {
    if (item.done) return ['done', 'Terminé'];
    if (!item.start && !item.due) return ['none', 'Sans date'];
    if (item.due && item.due < today()) return ['late', 'En retard'];
    if ((item.start || item.due) <= today()) return ['progress', 'En cours'];
    return ['planned', 'À venir'];
  };
  const ganttColors = $('[data-gantt-colors]', ganttBox);
  try { ganttColors.value = localStorage.getItem('atlas-gantt-colors') || 'status'; } catch { /* stockage bloqué */ }
  if (!ganttColors.value) ganttColors.value = 'status';
  const ganttColor = (card) => {
    if (ganttColors.value === 'list') return boardData.lists.find((list) => list.id === card.list_id)?.color;
    if (ganttColors.value === 'label') return boardData.labels.find((label) => card.label_ids.includes(label.id))?.color;
    return ganttColors.value === 'cover' ? card.cover : '';
  };
  const ganttRow = (item, key, isSub, number, color) => {
    const [state, stateText] = ganttStatus(item);
    const locked = denied('edit_cards');
    // Une automatisation peut fixer une échéance avant le début : la barre reste lisible.
    const [first, last] = [item.start || item.due, item.due || item.start].sort();
    const cell = (cls, ...children) => el('td', { class: cls }, ...children);
    const date = (field, value, label) => cell('gantt-date', el('input', { type: 'date', value, min: '2000-01-01', max: '2099-12-31', disabled: locked, 'data-gantt-field': field, 'aria-label': `${label} : ${item.title}` }));
    const open = (text) => el('button', { type: 'button', class: 'gantt-open', 'data-gantt-open': '', text });
    const line = cell('gantt-line');
    if (first) {
      const left = ganttPercent(first, false);
      const right = ganttPercent(last, true);
      if (right <= 0) line.append(el('span', { class: 'gantt-out', title: 'Avant cette période', icon: 'left' }));
      else if (left >= 100) line.append(el('span', { class: 'gantt-out is-after', title: 'Après cette période', icon: 'right' }));
      else {
        const bar = el('button', { type: 'button', class: `gantt-bar is-${state}`, tabindex: '-1', 'data-gantt-open': '', title: `${item.title} : ${first === last ? shortDate(first) : `${shortDate(first)} – ${shortDate(last)}`} (${stateText})`, 'aria-hidden': 'true' });
        if (color) bar.style.background = labelHex(color); // sans couleur choisie : celle du statut
        bar.style.left = `${Math.max(0, left).toFixed(2)}%`;
        bar.style.width = `${(Math.min(100, right) - Math.max(0, left)).toFixed(2)}%`;
        line.append(bar);
      }
    }
    const now = ganttPercent(today(), false);
    if (now >= 0 && now < 100) { const mark = el('i', { class: 'gantt-now' }); mark.style.left = `${now.toFixed(2)}%`; line.append(mark); }
    const people = isSub
      ? el('select', { 'data-gantt-field': 'user_id', disabled: locked, 'aria-label': `Personne : ${item.title}` }, el('option', { value: '0', text: '–' }), boardData.members.map((member) => el('option', { value: String(member.id), text: member.name, selected: member.id === item.user_id })))
      : el('button', { type: 'button', class: 'gantt-people', disabled: locked, 'data-gantt-people': '', 'aria-label': `Membres : ${item.title}`, title: 'Modifier les membres' }, item.member_ids.map(memberById).filter(Boolean).map((member) => el('span', { class: 'avatar avatar-xs', title: member.name }, face(member))), item.member_ids.some(memberById) ? null : '+');
    return el('tr', { class: isSub ? 'gantt-sub' : 'gantt-task', 'data-gantt-row': key },
      cell('gantt-id', number ? String(number) : ''),
      cell('gantt-name', isSub ? '' : open(item.title), isSub ? null : el('small', { text: listName(item.list_id) })),
      cell('gantt-name', isSub ? open(item.title) : ''),
      cell('gantt-person', people),
      date('start_date', item.start, 'Début'), date('due_date', item.due, 'Fin'),
      cell('gantt-days', item.start && item.due ? `${Math.round((Date.UTC(...dateArgs(last)) - Date.UTC(...dateArgs(first))) / 86400000) + 1} j` : '–'),
      line, cell('gantt-state', el('span', { class: `gantt-pill is-${state}`, text: stateText })));
  };
  const dateArgs = (date) => { const [year, month, day] = dateParts(date); return [year, month - 1, day]; };
  function renderGantt() {
    if (!isGantt()) return;
    ganttMonth ??= defaultMonth();
    const months = Array.from({ length: 12 }, (_, i) => ganttMonth + i);
    $('[data-gantt-period]', ganttBox).textContent = [months[0], months[11]].map((m) => `${monthNames[m % 12]} ${Math.floor(m / 12)}`).join(' – ');
    const withSubtasks = $('[data-gantt-subtasks]', ganttBox).checked;
    const rows = [];
    let number = 0;
    ganttCards.forEach((item) => {
      number += 1;
      if ($(`#card-${item.id}`, canvas)?.hidden) return; // filtres du tableau
      const color = ganttColor(item);
      rows.push(ganttRow(item, `card-${item.id}`, false, number, color));
      if (withSubtasks) item.subtasks.forEach((sub) => rows.push(ganttRow(sub, `item-${sub.id}`, true, 0, color)));
    });
    const quarters = el('div', { class: 'gantt-quarters' }, [0, 3, 6, 9].map((i) => el('span', { text: `T${(months[i] % 12) / 3 + 1} ${Math.floor(months[i] / 12)}` })));
    const names = el('div', { class: 'gantt-months' }, months.map((m) => el('span', { text: monthNames[m % 12] })));
    const head = el('thead', {}, el('tr', {}, ['N°', 'Tâche', 'Sous-tâche', 'Personne', 'Début', 'Fin', 'Durée'].map((text) => el('th', { scope: 'col', text })), el('th', { scope: 'col', class: 'gantt-scale' }, quarters, names), el('th', { scope: 'col', text: 'Statut' })));
    const table = $('table', ganttScroll);
    const old = $$('[data-gantt-row]', ganttScroll);
    // Mêmes lignes : seules les cases changées sont remplacées, sauf celle où la personne est en train de saisir.
    if (table && rows.length && old.length === rows.length && old.every((row, i) => row.dataset.ganttRow === rows[i].dataset.ganttRow)) {
      table.tHead.replaceWith(head);
      old.forEach((row, i) => [...row.cells].forEach((cell, j) => {
        const fresh = rows[i].cells[0]; // la case précédente vient d’être retirée ou écartée
        if (cell.outerHTML === fresh.outerHTML || cell.contains(document.activeElement)) fresh.remove(); else cell.replaceWith(fresh);
      }));
      return;
    }
    const focus = document.activeElement?.closest('[data-gantt-field]');
    const key = focus && ganttScroll.contains(focus) ? `[data-gantt-row="${focus.closest('tr').dataset.ganttRow}"] [data-gantt-field="${focus.dataset.ganttField}"]` : '';
    ganttScroll.replaceChildren(el('table', { class: 'gantt-table' }, head, el('tbody', {}, rows.length ? rows : el('tr', {}, el('td', { colspan: '9', class: 'gantt-empty', text: ganttCards.length ? 'Aucune carte ne correspond aux filtres.' : 'Ce tableau n’a pas encore de carte.' })))));
    if (key) $(key, ganttScroll)?.focus();
  }
  const saveGanttField = async (input) => {
    clearTimeout(input.saveTimer);
    if (!input.isConnected || !input.validity.valid || input.value === input.dataset.sent) return;
    const isSelect = input.tagName === 'SELECT';
    if (!isSelect && input.dataset.sent === undefined && input.value === input.getAttribute('value')) return;
    input.dataset.sent = input.value;
    const [kind, id] = input.closest('tr').dataset.ganttRow.split('-');
    const target = kind === 'card' ? { action: 'update_card', task_id: id } : { action: 'update_check_item', item_id: id };
    try { applyCard(await api({ ...target, [input.dataset.ganttField]: input.value })); } catch (error) {
      toast(error.message);
      delete input.dataset.sent;
      if (!isSelect) input.value = input.getAttribute('value');
    }
  };
  ganttScroll.addEventListener('change', (event) => {
    const input = event.target.closest('[data-gantt-field]');
    if (!input) return;
    clearTimeout(input.saveTimer);
    // Au clavier, une date est valide avant d’être complète (année 2002 puis 2027) : on attend la fin de la frappe.
    input.saveTimer = setTimeout(() => saveGanttField(input), input.tagName === 'SELECT' ? 0 : 900);
  });
  ganttScroll.addEventListener('focusout', (event) => {
    const input = event.target.closest('[data-gantt-field]');
    if (!input) return;
    if (input.type === 'date') { if (!input.validity.valid) input.value = input.getAttribute('value'); saveGanttField(input); }
    setTimeout(renderGantt, 0);
  });
  ganttScroll.addEventListener('click', (event) => {
    const people = event.target.closest('[data-gantt-people]');
    if (!people && !event.target.closest('[data-gantt-open]')) return;
    const key = event.target.closest('tr').dataset.ganttRow;
    const item = ganttCards.find((c) => key === `card-${c.id}` || c.subtasks.some((sub) => key === `item-${sub.id}`));
    const front = item && $(`#card-${item.id}`, canvas);
    if (front) openFromQuick(front, people ? 'members' : '');
  });
  $$('[data-gantt-move]', ganttBox).forEach((button) => button.addEventListener('click', () => { ganttMonth += Number(button.dataset.ganttMove); renderGantt(); }));
  ganttColors.addEventListener('change', () => { try { localStorage.setItem('atlas-gantt-colors', ganttColors.value); } catch { /* stockage bloqué */ } renderGantt(); });
  $('[data-gantt-today]', ganttBox).addEventListener('click', () => { ganttMonth = quarterOf(monthIndex(today())); renderGantt(); });
  $('[data-gantt-subtasks]', ganttBox).addEventListener('change', () => renderGantt());
  $('[data-toggle-gantt]', board).addEventListener('click', (event) => {
    const on = board.classList.toggle('is-gantt');
    event.currentTarget.setAttribute('aria-pressed', String(on));
    history.replaceState(null, '', `${location.pathname}?project=${projectId}${on ? '&view=gantt' : ''}`);
    renderGantt();
  });

  /* ---------- Filtres ---------- */
  const filterPanel = $('.filter-panel', board);
  const filterLabels = $('[data-filter-labels]', board);
  // Garde les cases cochées quand la liste des étiquettes ou des membres est redessinée.
  const filterKey = (input) => input.dataset.filterLabel ?? input.dataset.filterMember;
  const checkedFilters = (root) => $$('input:checked', root).map(filterKey);
  const restoreFilters = (root, keys) => $$('input', root).forEach((input) => { input.checked = keys.includes(filterKey(input)); });
  const renderFilterLabels = () => {
    if (!filterLabels) return;
    const kept = checkedFilters(filterLabels);
    filterLabels.replaceChildren(el('label', { class: 'check-row' }, el('input', { type: 'checkbox', 'data-filter-label': 'none' }), el('span', { class: 'label-swatch label-none' }), 'Aucune étiquette'),
      ...boardData.labels.map((label) => el('label', { class: 'check-row' }, el('input', { type: 'checkbox', 'data-filter-label': String(label.id) }), el('span', { class: 'label-swatch', lc: label.color, text: label.name }))));
    restoreFilters(filterLabels, kept);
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
    renderGantt();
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
      button.replaceChildren(icon(data.starred ? 'star-full' : 'star'));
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
  // Couleurs proposées, puis une couleur libre. onPick reçoit la couleur ; final : le sélecteur vient d'être refermé.
  const colorGrid = (current, onPick) => {
    const pick = (button, color, final) => {
      $$('.label-color', grid).forEach((item) => item.classList.toggle('selected', item === button));
      paintFree(free, button === free ? color : '');
      onPick(color, final);
    };
    const free = el('label', { class: 'label-color color-free', title: 'Choisir ma couleur', icon: 'plus' });
    free.append(el('input', { type: 'color', value: isHex(current) ? current : '#7a4fd0', 'aria-label': 'Choisir ma couleur', oninput: (event) => pick(free, event.target.value, false), onchange: (event) => pick(free, event.target.value, true) }));
    const grid = el('div', { class: 'label-color-grid' }, Object.entries(labelColors).map(([key, title]) => el('button', { type: 'button', class: `label-color${key === current ? ' selected' : ''}`, lc: key, title, 'aria-label': title, onclick: (event) => pick(event.currentTarget, key, true) })), free);
    if (isHex(current)) paintFree(free, current);
    return grid;
  };
  const labelEditor = (label, done) => {
    let color = label?.color || 'green';
    const name = el('input', { value: label?.name || '', maxlength: '60', placeholder: 'Nom (facultatif)' });
    const preview = el('span', { class: 'card-label label-preview', lc: color, text: label?.name || '' });
    name.addEventListener('input', () => { preview.textContent = name.value; });
    const grid = colorGrid(color, (picked) => { color = picked; paintLabel(preview, picked); });
    const save = async () => {
      try {
        const data = await api({ action: 'save_label', project_id: projectId, label_id: label?.id || 0, name: name.value.trim(), color });
        const existing = labelById(data.label.id);
        if (existing) Object.assign(existing, data.label); else boardData.labels.push(data.label);
        renderFilterLabels(); done(data.label);
      } catch (error) { toast(error.message); }
    };
    name.addEventListener('keydown', (event) => { if (event.key === 'Enter') { event.preventDefault(); save(); } });
    return el('div', { class: 'label-editor' }, el('div', { class: 'label-preview-box' }, preview), el('span', { class: 'field-title', text: 'Titre' }), name, el('span', { class: 'field-title', text: 'Couleur' }), grid,
      el('div', { class: 'composer-actions' }, el('button', { type: 'button', class: 'button primary', text: label ? 'Enregistrer' : 'Créer', onclick: save }),
        label ? el('span', { class: 'spacer' }) : null,
        label ? el('button', { type: 'button', class: 'button danger', text: 'Supprimer', onclick: () => openConfirmation('Supprimer cette étiquette ? Elle sera retirée de toutes les cartes.', async () => {
          try { await api({ action: 'delete_label', project_id: projectId, label_id: label.id }); boardData.labels = boardData.labels.filter((item) => item.id !== label.id); renderFilterLabels(); done(null); } catch (error) { toast(error.message); }
        }) }) : null));
  };
  const boardLabelsEditor = $('[data-board-labels-editor]');
  const renderBoardLabels = () => {
    if (!boardLabelsEditor) return;
    boardLabelsEditor.replaceChildren(el('div', { class: 'label-picker' }, boardData.labels.map((label) => el('div', { class: 'label-pick-row' },
      el('span', { class: 'card-label label-wide', lc: label.color, text: label.name }),
      el('button', { type: 'button', class: 'icon-button', title: 'Modifier', icon: 'pencil', onclick: () => boardLabelsEditor.replaceChildren(labelEditor(label, renderBoardLabels)) })))),
      el('button', { type: 'button', class: 'button secondary full', text: 'Créer une étiquette', onclick: () => boardLabelsEditor.replaceChildren(labelEditor(null, renderBoardLabels)) }));
  };
  renderBoardLabels();

  /* ---------- Fiche détaillée d'une carte ---------- */
  let card = null;
  let showDetails = true;
  const autoGrow = (area) => { if (!area) return; area.style.height = 'auto'; area.style.height = `${area.scrollHeight}px`; };
  const cd = (name) => $(`[data-cd-${name}]`, cardModal);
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
      return el('button', { type: 'button', class: 'card-run', 'data-card-run': String(b.id), disabled: locked, title: locked ? 'Réservé aux membres de la carte' : b.name, icon: b.members_only ? 'lock' : 'bolt', text: b.name });
    })));
  };
  const decorateCards = () => { if (canvas) $$('[data-card]', canvas).forEach(decorateCard); };
  const applyCard = (data) => {
    if (data.deleted) { closeCard(); return; }
    const front = $(`#card-${data.card.id}`, canvas); // la fenêtre des archives a aussi des cartes
    const fresh = fromHtml(data.card_html);
    decorateCard(fresh);
    const oldListId = front?.closest('[data-list]')?.dataset.listId;
    if (data.card.archived) front?.remove();
    else if (front) front.replaceWith(fresh);
    else {
      const after = data.after_id ? document.getElementById(`card-${data.after_id}`) : null;
      const list = $(`[data-list][data-list-id="${data.card.list_id}"] [data-list-cards]`, canvas);
      if (after) after.after(fresh); else list?.appendChild(fresh);
    }
    if (!data.card.archived && front && oldListId !== String(data.card.list_id)) {
      $(`[data-list][data-list-id="${data.card.list_id}"] [data-list-cards]`, canvas)?.appendChild(fresh);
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
    cover.className = `cd-cover${coverAttachment ? ' has-image' : ''}`;
    paintLabel(cover, coverAttachment ? '' : data.cover);
    coverImg.hidden = !coverAttachment;
    if (coverAttachment && coverImg.getAttribute('src') !== data.cover_url) coverImg.src = data.cover_url;
    cd('archived').hidden = !data.archived;
    const complete = cd('complete');
    complete.classList.toggle('is-done', data.completed);
    
    complete.setAttribute('aria-pressed', String(data.completed));
    complete.title = data.completed ? 'Marquer comme non terminée' : 'Marquer comme terminée';

    cd('attachments-block').hidden = !data.attachments.length;
    cd('attachments').replaceChildren(...data.attachments.map((item) => el('div', { class: 'attachment' },
      item.is_image ? el('a', { class: 'attachment-thumb', href: item.url, target: '_blank', rel: 'noopener' }, el('img', { src: item.url, alt: '', loading: 'lazy' })) : el('a', { class: 'attachment-thumb attachment-file', href: item.download_url, text: (item.filename.split('.').pop() || 'fichier').slice(0, 5).toUpperCase() }),
      el('div', { class: 'attachment-info' }, el('b', { text: item.filename }),
        el('small', { text: `Ajouté le ${item.when} · ${item.size > 1048576 ? `${(item.size / 1048576).toFixed(1)} Mo` : `${Math.max(1, Math.round(item.size / 1024))} Ko`}${item.id === data.cover_attachment_id ? ' · Image de couverture' : ''}` }),
        el('div', { class: 'attachment-actions' },
          el('a', { class: 'feed-link', href: item.download_url, text: 'Télécharger' }),
          item.is_image ? el('button', { type: 'button', class: 'feed-link', 'data-need': 'edit_cards', text: item.id === data.cover_attachment_id ? 'Retirer la couverture' : 'Définir comme couverture', onclick: () => (item.id === data.cover_attachment_id ? cardAction({ action: 'set_cover_image', attachment_id: 0 }).catch(() => {}) : chooseCover(item)) }) : null,
          item.id === data.cover_attachment_id ? el('button', { type: 'button', class: 'feed-link', 'data-need': 'edit_cards', text: 'Recadrer la couverture', onclick: () => chooseCover(item) }) : null,
          el('button', { type: 'button', class: 'feed-link', 'data-need': 'attach_files', text: 'Supprimer', onclick: () => openConfirmation(`Supprimer la pièce jointe « ${item.filename} » ?`, () => cardAction({ action: 'delete_attachment', attachment_id: item.id }).catch(() => {})) }))))));

    cd('members-block').hidden = !data.member_ids.length;
    cd('members').replaceChildren(...data.member_ids.map((id) => memberById(id)).filter(Boolean).map((member) => el('span', { class: 'avatar', title: member.name }, face(member))),
      el('button', { type: 'button', class: 'cd-add-chip', 'data-pop': 'members', 'aria-label': 'Ajouter un membre', text: '+' }));
    cd('labels-block').hidden = !data.label_ids.length;
    cd('labels').replaceChildren(...data.label_ids.map((id) => labelById(id)).filter(Boolean).map((label) => el('button', { type: 'button', class: 'card-label cd-label-chip', lc: label.color, 'data-pop': 'labels', text: label.name })),
      el('button', { type: 'button', class: 'cd-add-chip', 'data-pop': 'labels', 'aria-label': 'Ajouter une étiquette', text: '+' }));
    cd('due-block').hidden = !data.due_date && !data.start_date;
    cd('due-done').hidden = !data.due_date;
    cd('due-state').hidden = true;
    if (data.start_date && !data.due_date) cd('due-text').textContent = `Dès le ${shortDate(data.start_date)}`;
    if (data.due_date) {
      cd('due-done').checked = data.due_done;
      cd('due-text').textContent = `${data.start_date ? `${shortDate(data.start_date)} – ` : ''}${shortDate(data.due_date)}`;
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

    // Un élément de checklist en cours de saisie survit au nouvel affichage.
    const drafts = $$('.check-add:not([hidden])', cardModal).map((form) => { const area = $('textarea', form); return { id: form.closest('[data-checklist-id]').dataset.checklistId, text: area.value, focused: document.activeElement === area, start: area.selectionStart, end: area.selectionEnd }; });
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
        textarea.value = '';
        try { await cardAction({ action: 'add_check_item', checklist_id: checklist.id, text }); } catch (error) { textarea.value = text; return; }
        const again = $(`[data-checklist-id="${checklist.id}"]`, cardModal);
        if (again) { $('.check-add', again).hidden = false; $('.check-add-button', again).hidden = true; $('.check-add textarea', again).focus(); }
      });
      return el('section', { class: 'cd-section cd-checklist', 'data-checklist-id': String(checklist.id) },
        el('div', { class: 'cd-checklist-head' }, el('h3', { class: 'card-detail-section' }, el('span', { icon: 'checklist' }), checklist.title),
          el('button', { type: 'button', class: 'button secondary', 'data-need': 'edit_cards', text: 'Supprimer', onclick: () => openConfirmation(`Supprimer la checklist « ${checklist.title} » ?`, () => cardAction({ action: 'delete_checklist', checklist_id: checklist.id }).catch(() => {})) })),
        el('div', { class: 'check-progress' }, el('span', { text: `${percent} %` }), el('div', { class: `check-bar${percent === 100 ? ' is-complete' : ''}` }, el('i', { style: `width:${percent}%` }))),
        el('div', { class: 'check-items' }, checklist.items.map((item) => el('div', { class: `check-item${item.done ? ' is-done' : ''}` },
          el('input', { type: 'checkbox', checked: item.done, 'aria-label': item.text, disabled: denied('edit_cards'), onchange: () => cardAction({ action: 'toggle_check_item', item_id: item.id }).catch(() => {}) }),
          el('span', { class: 'check-text' }, item.text, item.start || item.due || memberById(item.user_id) ? el('small', { class: 'check-meta', text: [memberById(item.user_id)?.name, [...new Set([item.start, item.due])].filter(Boolean).map(shortDate).join(' – ')].filter(Boolean).join(' · ') }) : null),
          el('button', { type: 'button', class: 'icon-button check-delete', title: 'Supprimer', 'aria-label': 'Supprimer l’élément', icon: 'close', onclick: () => cardAction({ action: 'delete_check_item', item_id: item.id }).catch(() => {}) })))),
        addButton, addForm);
    }));
    drafts.forEach((draft) => {
      const section = $(`[data-checklist-id="${draft.id}"]`, cardModal);
      if (!section) return;
      const area = $('.check-add textarea', section);
      $('.check-add', section).hidden = false; $('.check-add-button', section).hidden = true;
      area.value = draft.text;
      if (draft.focused) { area.focus(); area.setSelectionRange(draft.start, draft.end); }
    });
    // Les barres de progression sont dimensionnées par le DOM (pas d'attribut style bloqué par la CSP).
    $$('.check-bar i', cardModal).forEach((bar) => { bar.style.width = bar.getAttribute('style')?.match(/width:(\d+)%/)?.[1] + '%'; });

    cd('feed').replaceChildren(...data.feed.filter((entry) => showDetails || entry.type === 'comment').map((entry) => (entry.type === 'comment'
      ? el('div', { class: 'feed-item feed-comment' }, el('span', { class: 'avatar avatar-sm' }, face(entry)),
        el('div', { class: 'feed-body' }, el('div', { class: 'feed-meta' }, el('b', { text: entry.author }), el('small', { text: entry.when })), el('div', { class: 'feed-bubble', text: entry.text }),
          entry.can_delete ? el('button', { type: 'button', class: 'feed-link', text: 'Supprimer', onclick: () => openConfirmation('Supprimer ce commentaire ?', () => cardAction({ action: 'delete_comment', comment_id: entry.id }).catch(() => {})) }) : null))
      : el('div', { class: 'feed-item feed-event' }, el('span', { class: 'avatar avatar-sm' }, face(entry)),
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
  };
  $$('[data-close-modal]', cardModal).forEach((button) => button.addEventListener('click', closeCard));
  cardModal.addEventListener('mousedown', (event) => { if (event.target === cardModal) closeCard(); });

  const titleArea = cd('title');
  if (denied('edit_cards')) { titleArea.readOnly = true; [cd('list'), cd('due-done'), cd('complete')].forEach((control) => { control.disabled = true; }); cd('description').removeAttribute('tabindex'); }
  titleArea.addEventListener('input', () => autoGrow(titleArea));
  titleArea.addEventListener('keydown', (event) => { if (event.key === 'Enter') { event.preventDefault(); titleArea.blur(); } });
  // Sans frappe, le titre reçu entre-temps d’une autre personne ne doit pas être écrasé par l’ancien.
  let titleBefore = '';
  titleArea.addEventListener('focus', () => { titleBefore = titleArea.value; });
  titleArea.addEventListener('blur', () => { const title = titleArea.value.trim(); if (card && title && titleArea.value !== titleBefore && title !== card.title) cardAction({ action: 'update_card', title }).catch(() => {}); else if (card) { titleArea.value = card.title; autoGrow(titleArea); } });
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
    try { await api({ action: 'delete_task', task_id: card.id }); $(`#card-${card.id}`, canvas)?.remove(); refreshCounts(); closeCard(); } catch (error) { toast(error.message); }
  });
  const cardLink = () => `${location.origin}${location.pathname}${location.search.replace(/#.*/, '')}#card-${card.id}`;
  const copyLink = async () => { try { await navigator.clipboard.writeText(cardLink()); toast2('Lien copié.'); } catch (error) { window.prompt('Copiez le lien de la carte :', cardLink()); } };
  cd('restore').addEventListener('click', () => cardAction({ action: 'restore_card' }).catch(() => {}));
  cd('complete').addEventListener('click', () => cardAction({ action: 'update_card', completed: card?.completed ? 0 : 1 }).catch(() => {}));
  const toggleDetails = cd('toggle-details');
  const updateDetailsLabel = () => { toggleDetails.textContent = showDetails ? 'Masquer les détails' : 'Afficher les détails'; };
  updateDetailsLabel();
  toggleDetails.addEventListener('click', () => { showDetails = !showDetails; updateDetailsLabel(); if (card) renderCard(card); });

  /* Pièces jointes : bouton, glisser-déposer de fichiers et collage d'image */
  // Demande le cadrage, puis met cette image jointe en couverture. L'original n'est pas modifié.
  const chooseCover = async (item) => {
    const taskId = card.id;
    closePopover();
    let crop = null;
    try {
      if (canCrop()) crop = await cropImage(item.url, { ratio: 16 / 9, width: 1200, title: 'Recadrer la couverture', whole: true });
      else toast2('La protection contre le pistage de votre navigateur empêche le recadrage : l’image entière est utilisée.');
    } catch { toast('Cette image ne peut pas être recadrée.'); return; }
    if (crop !== undefined) cardAction({ task_id: taskId, action: 'set_cover_image', attachment_id: item.id, ...(crop && { crop }) }).catch(() => {});
  };

  // Renvoie la carte à jour après le dernier fichier accepté.
  const uploadFiles = async (files) => {
    if (!card) return;
    if (denied('attach_files')) { toast('Votre compte ne peut pas ajouter de pièces jointes.'); return; }
    let sent = null;
    for (const file of files) {
      if (file.size > 10 * 1024 * 1024) { toast(`« ${file.name} » dépasse 10 Mo.`); continue; }
      const body = new FormData();
      body.append('_csrf', csrf); body.append('action', 'upload_attachment'); body.append('task_id', String(card.id)); body.append('file', file, file.name || 'image.png');
      toast2(`Envoi de « ${file.name || 'image'} »…`);
      try {
        const response = await trackWrite(fetch(actionUrl, { method: 'POST', body, credentials: 'same-origin', headers: { 'X-Requested-With': 'fetch', Accept: 'application/json' } }));
        let data = null; try { data = await response.json(); } catch (error) { data = null; }
        if (!response.ok || !data?.ok) throw new Error(data?.error || 'L’envoi du fichier a échoué (fichier trop lourd pour le serveur ?).');
        applyCard(data);
        sent = data.card;
      } catch (error) { toast(error.message); }
    }
    return sent;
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
      el('span', { class: 'avatar avatar-sm' }, face(member)), el('span', { class: 'pop-row-text', text: member.name }), card.member_ids.includes(member.id) ? el('span', { class: 'pop-check', icon: 'check' }) : null)) : el('p', { class: 'muted-block', text: 'Aucun membre sur ce tableau.' })),
    labels: () => {
      const wrap = el('div', { class: 'label-picker' });
      const list = () => wrap.replaceChildren(
        ...boardData.labels.map((label) => el('div', { class: 'label-pick-row' },
          el('input', { type: 'checkbox', checked: card.label_ids.includes(label.id), 'aria-label': label.name || labelColors[label.color], onchange: () => cardAction({ action: 'toggle_card_label', label_id: label.id }).catch(() => {}) }),
          el('button', { type: 'button', class: 'card-label label-wide', lc: label.color, text: label.name, onclick: () => cardAction({ action: 'toggle_card_label', label_id: label.id }).then(list).catch(() => {}) }),
          el('button', { type: 'button', class: 'icon-button', title: 'Modifier', icon: 'pencil', onclick: () => wrap.replaceChildren(labelEditor(label, () => { cardAction({ action: 'get_card' }).catch(() => {}); list(); })) }))),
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
      const start = el('input', { type: 'date', value: card.start_date || '' });
      const input = el('input', { type: 'date', value: card.due_date || '' });
      return el('div', { class: 'stack-form' }, el('label', {}, 'Début (facultatif)', start), el('label', {}, 'Échéance', input),
        el('button', { type: 'button', class: 'button primary', text: 'Enregistrer', onclick: () => cardAction({ action: 'update_card', start_date: start.value, due_date: input.value }).then(closePopover).catch(() => {}) }),
        card.due_date || card.start_date ? el('button', { type: 'button', class: 'button secondary', text: 'Retirer', onclick: () => cardAction({ action: 'update_card', start_date: '', due_date: '' }).then(closePopover).catch(() => {}) }) : null);
    },
    add: () => el('div', { class: 'pop-list' }, [['labels', 'label', 'Étiquettes'], ['dates', 'date', 'Dates'], ['checklist', 'checklist', 'Checklist'], ['members', 'person', 'Membres'], ['cover', 'image', 'Couverture']].map(([name, sign, text]) => el('button', { type: 'button', class: 'pop-row', icon: sign, text, onclick: () => showPopover(name) })),
      el('label', { class: 'pop-row', icon: 'clip' }, 'Pièce jointe', el('input', { type: 'file', multiple: true, hidden: true, onchange: (event) => { uploadFiles([...event.target.files]); closePopover(); } }))),
    more: () => el('div', { class: 'pop-list' },
      el('button', { type: 'button', class: 'pop-row', 'data-need': 'create_cards', icon: 'copy', text: 'Copier la carte', onclick: () => showPopover('copy') }),
      el('button', { type: 'button', class: 'pop-row', icon: 'link', text: 'Copier le lien', onclick: () => { copyLink(); closePopover(); } }),
      card.archived ? el('button', { type: 'button', class: 'pop-row', 'data-need': 'edit_cards', icon: 'restore', text: 'Restaurer', onclick: () => cardAction({ action: 'restore_card' }).then(closePopover).catch(() => {}) })
        : el('button', { type: 'button', class: 'pop-row', 'data-need': 'edit_cards', icon: 'archive', text: 'Archiver', onclick: () => { closePopover(); archiveCard(); } }),
      el('button', { type: 'button', class: 'pop-row cd-danger', 'data-need': 'delete_cards', icon: 'trash', text: 'Supprimer', onclick: () => { closePopover(); deleteCard(); } })),
    cover: () => el('div', { class: 'stack-form' },
      card.attachments.some((item) => item.is_image) ? el('span', { class: 'field-title', text: 'Images jointes' }) : null,
      card.attachments.some((item) => item.is_image) ? el('div', { class: 'cover-images' }, card.attachments.filter((item) => item.is_image).map((item) => el('button', { type: 'button', class: `cover-image${item.id === card.cover_attachment_id ? ' selected' : ''}`, title: item.filename, onclick: () => chooseCover(item) }, el('img', { src: item.url, alt: item.filename })))) : null,
      el('label', { class: 'button secondary' }, 'Envoyer une image', el('input', { type: 'file', accept: 'image/*', hidden: true, onchange: async (event) => {
        const files = [...event.target.files];
        closePopover();
        const sent = await uploadFiles(files);
        const image = sent?.attachments.filter((item) => item.is_image).sort((a, b) => b.id - a.id)[0];
        if (image && card?.id === sent.id && !denied('edit_cards')) chooseCover(image);
      } })),
      card.cover_attachment_id ? el('button', { type: 'button', class: 'button secondary', text: 'Recadrer la couverture', onclick: () => chooseCover(card.attachments.find((item) => item.id === card.cover_attachment_id)) }) : null,
      card.cover_attachment_id ? el('button', { type: 'button', class: 'button secondary', text: 'Retirer l’image de couverture', onclick: () => cardAction({ action: 'set_cover_image', attachment_id: 0 }).then(closePopover).catch(() => {}) }) : null,
      el('span', { class: 'field-title', text: 'Couleurs' }),
      colorGrid(card.cover, (color, final) => { if (final) cardAction({ action: 'update_card', cover: color }).then(closePopover).catch(() => {}); }),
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
  let popoverName = '';
  const showPopover = (name, anchor = popoverAnchor) => { if (!card || !anchor) return; popoverAnchor = anchor; popoverName = name; openPopover(anchor, popoverTitles[name], popovers[name]()); };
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
    title.value = $('.card-title', front)?.textContent.trim() || '';
    const save = async () => {
      const value = title.value.trim();
      if (!value) return;
      try { const data = await api({ action: 'update_card', task_id: front.dataset.id, title: value }); applyCard(data); closeQuick(); } catch (error) { toast(error.message); }
    };
    title.addEventListener('keydown', (event) => { if (event.key === 'Enter') { event.preventDefault(); save(); } if (event.key === 'Escape') { event.preventDefault(); event.stopPropagation(); closeQuick(); } });
    const item = (sign, text, onclick) => el('button', { type: 'button', class: 'quick-item', onclick }, el('span', { class: 'quick-icon', icon: sign }), text);
    const menu = el('div', { class: 'quick-menu' },
      item('card', 'Ouvrir la carte', () => openFromQuick(front)),
      item('label', 'Modifier les étiquettes', () => openFromQuick(front, 'labels')),
      item('person', 'Modifier les membres', () => openFromQuick(front, 'members')),
      item('image', 'Modifier la couverture', () => openFromQuick(front, 'cover')),
      item('date', 'Modifier les dates', () => openFromQuick(front, 'dates')),
      item('next', 'Déplacer', () => openFromQuick(front, 'move')),
      item('copy', 'Copier la carte', () => openFromQuick(front, 'copy')),
      item('link', 'Copier le lien', async () => { const link = `${location.origin}${location.pathname}${location.search}#card-${front.dataset.id}`; try { await navigator.clipboard.writeText(link); toast2('Lien copié.'); } catch (error) { window.prompt('Copiez le lien de la carte :', link); } closeQuick(); }),
      item('archive', 'Archiver', async () => { try { const data = await api({ action: 'archive_card', task_id: front.dataset.id }); applyCard(data); closeQuick(); toast2('Carte archivée.'); } catch (error) { toast(error.message); } }));
    const editor = el('div', { class: 'quick-editor' }, el('div', { class: 'quick-card' }, title), el('button', { type: 'button', class: 'button primary', text: 'Enregistrer', onclick: save }));
    quick = el('div', { class: 'quick-backdrop', onmousedown: (event) => { if (event.target === quick) closeQuick(); } }, editor, menu);
    document.body.appendChild(quick);
    const width = Math.max(rect.width, 240);
    editor.style.left = `${Math.min(rect.left, window.innerWidth - width - 8)}px`;
    editor.style.top = `${Math.min(rect.top, window.innerHeight - 160)}px`;
    editor.style.width = `${width}px`;
    const menuLeft = rect.left + width + 8 + 220 < window.innerWidth ? rect.left + width + 8 : Math.max(8, rect.left - 228);
    const narrow = window.innerWidth < width + 244;
    menu.style.left = `${narrow ? editor.offsetLeft : menuLeft}px`;
    // Pas de place à côté de la carte (téléphone) : le menu passe dessous.
    if (narrow) editor.style.top = `${Math.max(8, Math.min(rect.top, window.innerHeight - editor.offsetHeight - menu.offsetHeight - 16))}px`;
    menu.style.top = `${narrow ? editor.offsetTop + editor.offsetHeight + 8 : Math.max(8, Math.min(rect.top, window.innerHeight - menu.offsetHeight - 8))}px`;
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
    button: () => ['n’importe quel bouton', cardButtons().map((b) => [b.id, b.name])],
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
          ? el('select', { 'data-param': 'button_id', 'aria-label': 'Bouton' }, options(buttons.map((b) => [b.id, b.name]), action.button_id))
          : el('span', { class: 'auto-hint', text: 'Créez d’abord un bouton dans l’onglet « Boutons de carte ».' }));
      }
      params.replaceChildren(...fields);
    };
    type.addEventListener('change', renderParams);
    renderParams();
    const handle = el('span', { class: 'auto-step auto-drag', title: 'Glisser pour déplacer', 'aria-hidden': 'true', icon: 'grip' });
    const moveBy = (dir) => {
      const sibling = dir < 0 ? row.previousElementSibling : row.nextElementSibling;
      if (sibling) sibling.insertAdjacentElement(dir < 0 ? 'beforebegin' : 'afterend', row);
    };
    const row = el('div', { class: 'auto-action-row' }, handle, type, params,
      el('button', { type: 'button', class: 'icon-button auto-move', 'aria-label': 'Monter cette action', title: 'Monter', icon: 'up', onclick: () => moveBy(-1) }),
      el('button', { type: 'button', class: 'icon-button auto-move', 'aria-label': 'Descendre cette action', title: 'Descendre', icon: 'low', onclick: () => moveBy(1) }),
      el('button', { type: 'button', class: 'icon-button', 'aria-label': 'Retirer cette action', icon: 'close', onclick: () => { row.remove(); onRemove?.(); } }));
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
    if (!autoEditing) { box.replaceChildren(el('button', { type: 'button', class: 'button primary', icon: 'plus', text: autoTab === 'rule' ? 'Créer une règle' : 'Créer un bouton', onclick: () => openAutoEditor() })); return; }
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
        el('button', { type: 'button', class: 'button secondary', icon: 'plus', text: 'Ajouter une action', onclick: () => actionsBox.appendChild(actionRow({ type: 'add_label' })) })),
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
      el('div', { class: 'auto-item-text' }, el('b', { icon: item.kind === 'rule' ? null : item.members_only ? 'lock' : 'bolt', text: item.kind === 'rule' ? item.name || ruleText(item) : `${item.name}${item.only_added ? ' (seulement sur les cartes où une règle l’ajoute)' : ''}${item.members_only ? ' (membres de la carte)' : ''}` }),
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
    box.replaceChildren(el('span', { class: 'field-title', text: 'Boutons' }), el('div', { class: 'cd-chips' }, buttons.map((button) => el('button', { type: 'button', class: 'cd-chip-button cd-auto-button', disabled: button.members_only && !data.me_member, title: button.members_only && !data.me_member ? 'Réservé aux membres de la carte' : button.actions.map(actionText).join(', puis ') || button.name, icon: button.members_only ? 'lock' : 'bolt', text: button.name, onclick: () => cardAction({ action: 'run_card_button', automation_id: button.id }).then(() => toast2(`« ${button.name} » exécuté.`)).catch(() => {}) }))));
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
  /* ---------- Réglages personnels d'une liste : réduite, épinglée, suivie ---------- */
  // Une liste épinglée reste visible des deux côtés pendant le défilement. Sans assez de place (téléphone), les dernières défilent normalement.
  const layoutPins = () => {
    const pinned = $$(':scope > [data-list][data-pinned="1"]', canvas);
    let room = canvas.clientWidth * 0.6;
    const stuck = pinned.filter((list) => { room -= list.offsetWidth + 12; return room >= 0; });
    pinned.forEach((list) => list.classList.toggle('is-stuck', stuck.includes(list)));
    const width = (lists) => lists.reduce((sum, list) => sum + list.offsetWidth + 12, 0);
    stuck.forEach((list, index) => { list.style.setProperty('--pin-left', `${width(stuck.slice(0, index))}px`); list.style.setProperty('--pin-right', `${width(stuck.slice(index + 1))}px`); });
  };
  window.addEventListener('resize', layoutPins);
  const LIST_STATE = ['collapsed', 'pinned', 'watched', 'sort'];
  const setListPref = (list, pref, value) => {
    list.dataset[pref] = value ? '1' : '0';
    layoutPins();
    api({ action: 'set_list_pref', list_id: list.dataset.listId, pref, value: value ? 1 : 0 }).catch((error) => { list.dataset[pref] = value ? '0' : '1'; layoutPins(); toast(error.message); });
  };
  const sortNames = { day: 'Chaque jour', monday: 'Chaque lundi' };
  // Le menu est rempli à l'ouverture : ses textes dépendent de l'état de la liste.
  const fillListMenu = (list) => {
    const menu = $('.list-menu', list);
    $('[data-list-pref="pinned"]', menu).textContent = list.dataset.pinned === '1' ? 'Désépingler la liste' : 'Épingler la liste';
    $('[data-list-pref="watched"]', menu).textContent = list.dataset.watched === '1' ? 'Ne plus suivre' : 'Suivre';
    const [every, by] = list.dataset.sort.split(':');
    $$('[data-list-sort]', menu).forEach((button) => {
      const active = button.dataset.listSort === every;
      button.classList.toggle('is-active', active);
      button.textContent = active ? `${sortNames[every]} : tri par ${boardData.list_sorts[by]}` : `${sortNames[button.dataset.listSort]}, trier par…`;
    });
    const current = list.style.getPropertyValue('--list-color').trim();
    const save = (color) => {
      paintList(list, color);
      apiOrReload({ action: 'color_list', list_id: list.dataset.listId, color }).then(() => { const item = boardData.lists.find((entry) => String(entry.id) === list.dataset.listId); if (item) item.color = color; if (isGantt()) renderGantt(); }).catch(() => {});
    };
    $('[data-list-colors]', menu).replaceChildren(
      colorGrid(Object.keys(labelColors).find((key) => labelHex(key) === current) || current, (color, final) => { const hex = isHex(color) ? color : labelHex(color); if (final) save(hex); else paintList(list, hex); $('.list-uncolor', menu).disabled = false; }),
      el('button', { type: 'button', class: 'list-uncolor', disabled: !current, icon: 'close', text: 'Retirer la couleur', onclick: () => { save(''); closeMenus(); } }));
    placeListMenu(list);
  };
  // Placé par rapport à la fenêtre : le tableau défile et couperait un menu aussi long. Il suit sa liste, et se ferme quand elle sort de l'écran.
  const placeListMenu = (list) => {
    const panel = $('.list-menu .dropdown-panel', list);
    if (isMobile()) { panel.style.cssText = ''; return; }
    const rect = $('.list-menu summary', list).getBoundingClientRect();
    const area = canvas.getBoundingClientRect();
    if (rect.right < area.left || rect.left > area.right) { closeMenus(); return; }
    panel.style.cssText = `position:fixed;top:0;left:${Math.max(8, Math.min(rect.left, window.innerWidth - 300))}px;max-height:${window.innerHeight - 16}px`;
    panel.style.top = `${Math.max(8, Math.min(rect.bottom + 4, window.innerHeight - panel.offsetHeight - 8))}px`;
  };
  const followListMenu = () => { const list = $('.list-menu[open]', canvas)?.closest('[data-list]'); if (list) placeListMenu(list); };
  canvas.addEventListener('scroll', followListMenu);
  window.addEventListener('resize', followListMenu);
  const listAnchor = (list) => $('.list-menu-button[aria-label="Actions de la liste"]', list);
  const listForm = (button, submit, ...fields) => el('form', { class: 'stack-form', onsubmit: (event) => { event.preventDefault(); submit().then(closePopover).catch((error) => toast(error.message)); } }, ...fields, el('button', { type: 'submit', class: 'button primary', text: button }));
  const bindListMenu = (list) => {
    const on = (selector, handler) => $$(selector, list).forEach((button) => button.addEventListener('click', () => { closeMenus(); handler(button); }));
    const send = (action, fields = {}) => api({ action, list_id: list.dataset.listId, ...fields });
    const name = () => $('[data-list-rename]', list).value;
    // Ouvert et rempli dans le même temps : l'évènement toggle arrive trop tard, le menu s'afficherait vide un instant.
    $('.list-menu summary', list).addEventListener('click', (event) => { const menu = event.currentTarget.parentElement; if (menu.open) return; event.preventDefault(); menu.open = true; fillListMenu(list); });
    on('[data-list-pref]', (button) => {
      const pref = button.dataset.listPref;
      setListPref(list, pref, list.dataset[pref] !== '1');
      if (pref === 'collapsed') $(list.dataset.collapsed === '1' ? '.list-strip' : '.list-header [data-list-pref]', list).focus();
      if (pref === 'watched' && list.dataset.watched === '1') toast2('Vous recevrez un avis dans la cloche quand une carte de cette liste change.');
    });
    on('[data-copy-list]', () => {
      const title = el('input', { value: name(), maxlength: '120', required: true });
      openPopover(listAnchor(list), 'Copier la liste', listForm('Copier', () => send('copy_list', { name: title.value.trim() }), el('label', {}, 'Nom de la copie', title)));
      title.select();
    });
    on('[data-move-list]', () => {
      const lists = $$(':scope > [data-list]', canvas);
      const position = el('select', {}, lists.map((item, index) => el('option', { value: String(index), selected: item === list, text: `${index + 1}${item === list ? ' (actuelle)' : ''}` })));
      openPopover(listAnchor(list), 'Déplacer la liste', listForm('Déplacer', () => send('move_list', { position: position.value }), el('label', {}, 'Position', position)));
    });
    on('[data-move-all]', () => {
      const others = $$(':scope > [data-list]', canvas).filter((item) => item !== list);
      if (!$('[data-card]', list)) { toast2('Cette liste est vide.'); return; }
      const target = el('select', {}, others.map((item) => el('option', { value: item.dataset.listId, text: $('[data-list-rename]', item).value })));
      openPopover(listAnchor(list), 'Déplacer toutes les cartes', others.length ? listForm('Déplacer', () => send('move_all_cards', { to_list_id: target.value }), el('label', {}, 'Vers la liste', target)) : el('p', { class: 'muted-block', text: 'Ce tableau n’a pas d’autre liste.' }));
    });
    on('[data-archive-all]', () => {
      const count = $$('[data-card]', list).length;
      if (!count) { toast2('Cette liste est vide.'); return; }
      openConfirmation(`Archiver ${count > 1 ? `les ${count} cartes` : 'la carte'} de « ${name()} » ? Elles restent dans Menu du tableau, Éléments archivés.`, () => send('archive_all_cards').catch((error) => toast(error.message)));
    });
    on('[data-list-rule]', (button) => {
      autoTab = 'rule';
      openAutoEditor({ kind: 'rule', name: '', trigger_type: button.dataset.listRule || 'card_completed', trigger_list_id: button.dataset.listRule ? Number(list.dataset.listId) : 0, trigger_user_id: 0, actions: [{ type: 'add_label' }] });
      openModal(autoModal);
      $('.auto-editor', autoModal)?.scrollIntoView({ block: 'nearest' });
    });
    on('[data-list-sort]', (button) => {
      const every = button.dataset.listSort;
      const [current, by] = list.dataset.sort.split(':');
      const criterion = el('select', {}, Object.entries(boardData.list_sorts).map(([value, text]) => el('option', { value, text: text[0].toUpperCase() + text.slice(1), selected: value === by })));
      const save = (fields) => send('sort_list', fields).then(() => { list.dataset.sort = fields.every ? `${fields.every}:${fields.by}` : ''; });
      const form = listForm('Trier', () => save({ every, by: criterion.value }), el('label', {}, 'Critère', criterion), el('small', { text: `Trié maintenant, puis ${sortNames[every].toLowerCase()} à la première ouverture du tableau.` }));
      if (current === every) form.append(el('button', { type: 'button', class: 'button secondary', text: 'Arrêter ce tri', onclick: () => save({ every: '' }).then(closePopover).catch((error) => toast(error.message)) }));
      openPopover(listAnchor(list), `${sortNames[every]}, trier par`, form);
    });
  };
  const bindList = (list) => {
    bindListMenu(list);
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
    titleInput.readOnly = denied('manage_lists');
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
        $('[data-strip-name]', list).textContent = name;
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
  layoutPins();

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
      Object.assign(list.dataset, { collapsed: '0', pinned: '0', watched: '0', sort: '' });
      list.classList.remove('is-stuck');
      paintList(list, '');
      $('[data-strip-name]', list).textContent = data.list.name;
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
      // Les listes épinglées passent devant les autres : elles sont testées en premier.
      const lists = $$('[data-list]', canvas).filter((item) => !item.hidden).sort((a, b) => b.matches('.is-stuck') - a.matches('.is-stuck'));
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

  /* ---------- Mise à jour en direct ---------- */
  // Le serveur est interrogé souvent, mais répond vide (204) si rien n’a changé. Une connexion gardée ouverte
  // occuperait un processus PHP par personne : cinq personnes suffiraient à bloquer un serveur réglé par défaut.
  const LIVE_DELAY = 1500;
  let revision = board.dataset.rev;
  let waiting = null; // page reçue dont une partie attend que la personne ait fini de saisir
  let liveTimer = 0;
  let checking = false;

  const syncRegion = (region, page) => {
    const fresh = $(`[data-live="${region.dataset.live}"]`, page);
    if (!fresh || fresh.innerHTML === region.innerHTML) return true;
    if (region.contains(document.activeElement) && document.activeElement.matches('input, select, textarea')) return false;
    const kept = checkedFilters(region);
    region.replaceChildren(...document.importNode(fresh, true).childNodes);
    if (region.dataset.live === 'filter-members') restoreFilters(region, kept);
    return true;
  };
  // Une carte telle que le serveur l’a envoyée, sans ce que cette page y a ajouté.
  const serverHtml = (front) => { const copy = front.cloneNode(true); $('.card-buttons', copy)?.remove(); copy.removeAttribute('hidden'); return copy.outerHTML; };
  const placeAt = (parent, node, index) => { if (parent.children[index] !== node) parent.insertBefore(node, parent.children[index] || null); };

  const syncListColor = (list, fresh) => { const color = fresh.style.getPropertyValue('--list-color').trim(); if (list.style.getPropertyValue('--list-color').trim() !== color) paintList(list, color); };
  const syncLists = (page) => {
    let complete = true;
    const freshLists = $$('[data-list]', page);
    const ids = freshLists.map((list) => list.dataset.listId);
    const lists = freshLists.map((freshList) => {
      let list = $(`[data-list][data-list-id="${freshList.dataset.listId}"]`, canvas);
      if (!list) {
        list = document.importNode(freshList, true);
        $('[data-list-cards]', list).replaceChildren();
        bindList(list); bindMenus(list);
      }
      if (!$('.color-free input:focus', list)) syncListColor(list, freshList);
      LIST_STATE.forEach((key) => { list.dataset[key] = freshList.dataset[key]; });
      const input = $('[data-list-rename]', list);
      const name = $('[data-list-rename]', freshList).value;
      if (name !== input.dataset.saved) {
        if (document.activeElement === input) complete = false;
        else { input.value = name; input.dataset.saved = name; $('[data-strip-name]', list).textContent = name; }
      }
      return list;
    });
    lists.forEach((list, index) => placeAt(canvas, list, index));
    layoutPins();
    const kept = new Set();
    freshLists.forEach((freshList, index) => {
      const cards = $('[data-list-cards]', lists[index]);
      $$('[data-card]', freshList).forEach((freshCard, position) => {
        let front = $(`#${freshCard.id}`, canvas);
        if (!front || serverHtml(front) !== freshCard.outerHTML) {
          const fresh = document.importNode(freshCard, true);
          decorateCard(fresh);
          const focused = front && document.activeElement === front;
          front?.replaceWith(fresh);
          front = fresh;
          if (focused) front.focus();
        }
        placeAt(cards, front, position);
        kept.add(front);
      });
    });
    $$('[data-card]', canvas).forEach((front) => { if (!kept.has(front)) front.remove(); });
    $$('[data-list]', canvas).forEach((list) => { if (!ids.includes(list.dataset.listId)) list.remove(); });
    const select = cd('list');
    const freshOptions = $('[data-cd-list]', page);
    if ($$('option', select).map((o) => o.value + o.text).join('\n') !== $$('option', freshOptions).map((o) => o.value + o.text).join('\n')) {
      const value = select.value;
      select.replaceChildren(...document.importNode(freshOptions, true).childNodes);
      select.value = value;
    }
    return complete;
  };

  const syncBoardData = (page) => {
    const before = JSON.stringify(boardData);
    const fresh = JSON.parse($('#boardData', page).textContent);
    Object.assign(boardData, fresh);
    if (JSON.stringify(boardData) === before) return;
    renderFilterLabels();
    if (boardLabelsEditor && !$('.label-editor', boardLabelsEditor)) renderBoardLabels();
    // Une règle en cours de saisie n’est pas redessinée : elle le sera à l’enregistrement ou à l’annulation.
    if (autoEditing) decorateCards(); else renderAutomations();
    if (card) renderCard(card); // ses étiquettes et ses membres viennent du tableau
  };

  const syncSettings = (page) => {
    const modal = document.getElementById('boardSettingsModal');
    const fresh = $('#boardSettingsModal', page);
    if (!modal || !fresh) return true;
    if (!modal.hidden) return false;
    ['input[name="name"]', 'textarea[name="description"]'].forEach((selector) => { $(selector, modal).value = $(selector, fresh).value; });
    $('[data-color-picker]', modal).dispatchEvent(new CustomEvent('atlas:color', { detail: $('[data-color-input]', fresh).value }));
    return true;
  };

  const syncColor = (page) => {
    ['--board-color', '--board-ink'].forEach((name) => document.body.style.setProperty(name, page.body.style.getPropertyValue(name)));
    repairStyles();
    document.title = page.title;
  };

  // La fiche ouverte est relue à part : la page du tableau n’a pas les commentaires ni les checklists.
  const syncCard = async (page) => {
    if (cardModal.hidden || !card) return;
    const { id } = card;
    if (!$(`#card-${id}`, page)) { closeCard(); toast('Cette carte a été supprimée.'); return; }
    const count = writes.count;
    const data = await api({ action: 'get_card', task_id: id });
    if (!card || card.id !== id) return;
    if (count !== writes.count) { revision = ''; return; }
    if (JSON.stringify(data.card) === JSON.stringify(card)) return;
    if (!descriptionEditor.hidden && data.card.description !== card.description) toast('Une autre personne vient de modifier cette description. Enregistrer la vôtre remplacera la sienne.');
    renderCard(data.card);
    if (!popover.hidden && ['members', 'labels'].includes(popoverName) && !$('.label-editor', popover)) showPopover(popoverName);
  };

  const applyPage = (page) => {
    syncBoardData(page);
    ganttCards = JSON.parse($('#ganttData', page).textContent);
    const results = [syncLists(page), syncSettings(page), ...$$('[data-live]').map((region) => syncRegion(region, page))];
    syncColor(page);
    refreshCounts();
    applyFilters();
    waiting = results.includes(false) ? { page, count: writes.count } : null;
  };

  const isTyping = () => { const field = document.activeElement; return Boolean(field?.matches('input, textarea') && field.value) || !descriptionEditor.hidden; };
  const checkBoard = async () => {
    if (checking || document.hidden || drag || writes.pending || $('.picker-backdrop')) return;
    checking = true;
    try {
      const { count } = writes;
      const response = await fetch(`${location.pathname}?${new URLSearchParams({ project: projectId, rev: revision })}`, { credentials: 'same-origin', redirect: 'manual', headers: { 'X-Requested-With': 'fetch' } });
      // Session expirée, tableau supprimé ou accès retiré : la page rechargée dit pourquoi, sans couper une saisie.
      if (response.type === 'opaqueredirect' || response.headers.get('X-Atlas-Board') === 'closed') { if (!isTyping()) location.reload(); return; }
      const html = response.status === 200 ? await response.text() : '';
      if (drag || writes.pending || count !== writes.count || $('.picker-backdrop')) return;
      if (html) {
        const page = new DOMParser().parseFromString(html, 'text/html');
        const fresh = $('[data-board]', page);
        if (!fresh) return;
        // Droits changés : trop de boutons en dépendent, la page est rechargée.
        if (page.body.dataset.deny !== document.body.dataset.deny || Boolean($('#memberModal', page)) !== Boolean($('#memberModal'))) { if (!isTyping()) location.reload(); return; }
        revision = fresh.dataset.rev;
        applyPage(page);
        await syncCard(page);
      } else if (waiting) {
        if (waiting.count === writes.count) applyPage(waiting.page); else { waiting = null; revision = ''; }
      }
    } catch (error) { /* hors ligne : nouvel essai au prochain passage */ } finally { checking = false; }
  };
  renderGantt();
  const liveLoop = async () => { clearTimeout(liveTimer); await checkBoard(); clearTimeout(liveTimer); liveTimer = setTimeout(liveLoop, LIVE_DELAY); };
  // Après une action de cette page : affiche tout de suite ses autres effets (automatisations, archives, étiquettes…).
  writes.done = () => { clearTimeout(liveTimer); liveTimer = setTimeout(liveLoop, 50); };
  document.addEventListener('visibilitychange', () => { if (!document.hidden) liveLoop(); });
  liveTimer = setTimeout(liveLoop, LIVE_DELAY);
})();
