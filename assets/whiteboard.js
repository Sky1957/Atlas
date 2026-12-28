/* Atlas – tableau blanc infini (SVG, sans dépendance). */
(() => {
  'use strict';
  const root = document.querySelector('[data-whiteboard]');
  if (!root) return;
  const $ = (selector, scope = root) => scope.querySelector(selector);
  const $$ = (selector, scope = root) => [...scope.querySelectorAll(selector)];
  const NS = 'http://www.w3.org/2000/svg';
  const initial = JSON.parse(document.getElementById('whiteboardData').textContent);
  const csrf = document.querySelector('meta[name="csrf-token"]').content;
  const actionUrl = document.querySelector('meta[name="action-endpoint"]').content;
  const FONT = '-apple-system, "Segoe UI", Roboto, "Helvetica Neue", sans-serif';
  const NOTE_COLORS = ['#fff1a8', '#c8f2d9', '#cfe1ff', '#ffd6ec', '#e3dcff', '#ffe0c2', '#e9ebee'];
  const INK_COLORS = ['#1d2330', '#0d7a6f', '#3a5bd9', '#c8423a', '#d0612b', '#7a4fd0', '#b8487e'];
  const HEX = /^#[0-9a-f]{6}$/i;
  const noteInk = (color) => (window.atlasInk?.(color) === '#ffffff' ? '#ffffff' : '#172b4d');

  const stage = $('[data-wb-stage]');
  const svg = $('[data-wb-svg]');
  const world = $('[data-wb-world]');
  const layer = $('[data-wb-layer]');
  const overlay = $('[data-wb-overlay]');
  const editor = $('[data-wb-editor]');
  const statusEl = $('[data-wb-status]');
  const defs = $('defs', svg);

  let elements = sanitize(initial.data?.elements || []);
  let revision = initial.revision || 0;
  let view = { x: 0, y: 0, zoom: 1 };
  let tool = 'select';
  let colors = { note: NOTE_COLORS[0], ink: INK_COLORS[0] };
  let selectedId = null;
  let gesture = null;
  let spaceDown = false;
  let editingId = null;
  const undoStack = [];
  const redoStack = [];
  const dirtyIds = new Set();
  const deletedIds = new Set();
  let saveTimer = null;
  let saving = false;

  /* ---------- Données ---------- */
  function num(value, fallback = 0) { const n = Number(value); return Number.isFinite(n) ? Math.max(-1e7, Math.min(1e7, n)) : fallback; }
  function sanitize(list) {
    const out = [];
    for (const raw of Array.isArray(list) ? list : []) {
      if (!raw || typeof raw !== 'object' || typeof raw.id !== 'string') continue;
      const item = { id: raw.id.slice(0, 40), type: String(raw.type) };
      if (!['note', 'text', 'rect', 'ellipse', 'line', 'arrow', 'path', 'image'].includes(item.type)) continue;
      item.color = HEX.test(raw.color || '') ? raw.color : (item.type === 'note' ? NOTE_COLORS[0] : INK_COLORS[0]);
      if (['note', 'text', 'rect', 'ellipse'].includes(item.type)) {
        Object.assign(item, { x: num(raw.x), y: num(raw.y), w: Math.max(20, num(raw.w, 160)), h: Math.max(20, num(raw.h, 120)), text: String(raw.text || '').slice(0, 5000) });
        if (item.type === 'text') item.size = Math.max(10, Math.min(160, num(raw.size, 24)));
      }
      if (item.type === 'line' || item.type === 'arrow') Object.assign(item, { x1: num(raw.x1), y1: num(raw.y1), x2: num(raw.x2), y2: num(raw.y2) });
      if (item.type === 'image') { const imageId = Math.trunc(num(raw.image_id)); if (imageId <= 0) continue; Object.assign(item, { x: num(raw.x), y: num(raw.y), w: Math.max(20, num(raw.w, 200)), h: Math.max(20, num(raw.h, 150)), image_id: imageId }); }
      if (item.type === 'path') item.points = (Array.isArray(raw.points) ? raw.points : []).slice(0, 5000).map((p) => [num(p?.[0]), num(p?.[1])]);
      out.push(item);
    }
    return out;
  }
  const uid = () => `e${Date.now().toString(36)}${Math.random().toString(36).slice(2, 7)}`;
  const byId = (id) => elements.find((item) => item.id === id);
  const snapshot = () => JSON.stringify(elements);
  const pushUndo = () => { undoStack.push(snapshot()); if (undoStack.length > 100) undoStack.shift(); redoStack.length = 0; };
  const touched = (id) => { dirtyIds.add(id); deletedIds.delete(id); };
  const removed = (id) => { deletedIds.add(id); dirtyIds.delete(id); };
  function restore(json) {
    const before = new Map(elements.map((item) => [item.id, JSON.stringify(item)]));
    elements = JSON.parse(json);
    const after = new Map(elements.map((item) => [item.id, JSON.stringify(item)]));
    before.forEach((value, id) => { if (!after.has(id)) removed(id); else if (after.get(id) !== value) touched(id); });
    after.forEach((value, id) => { if (!before.has(id)) touched(id); });
    if (selectedId && !byId(selectedId)) selectedId = null;
    render(); scheduleSave();
  }

  /* ---------- Vue ---------- */
  const toWorld = (clientX, clientY) => { const rect = svg.getBoundingClientRect(); return { x: (clientX - rect.left - view.x) / view.zoom, y: (clientY - rect.top - view.y) / view.zoom }; };
  function applyView() {
    world.setAttribute('transform', `translate(${view.x} ${view.y}) scale(${view.zoom})`);
    const pattern = $('#wbDots', svg);
    const size = 24 * view.zoom;
    pattern.setAttribute('width', size); pattern.setAttribute('height', size);
    pattern.setAttribute('x', view.x % size); pattern.setAttribute('y', view.y % size);
    $('circle', pattern).setAttribute('r', Math.max(0.6, view.zoom));
    $('[data-wb-zoom-label]').textContent = `${Math.round(view.zoom * 100)} %`;
    positionEditor();
  }
  function zoomAt(factor, clientX, clientY) {
    const rect = svg.getBoundingClientRect();
    const cx = clientX ?? rect.left + rect.width / 2;
    const cy = clientY ?? rect.top + rect.height / 2;
    const before = toWorld(cx, cy);
    view.zoom = Math.max(0.1, Math.min(4, view.zoom * factor));
    view.x = cx - rect.left - before.x * view.zoom;
    view.y = cy - rect.top - before.y * view.zoom;
    applyView();
  }
  function bounds(item) {
    if (item.type === 'line' || item.type === 'arrow') return { x: Math.min(item.x1, item.x2), y: Math.min(item.y1, item.y2), w: Math.abs(item.x2 - item.x1), h: Math.abs(item.y2 - item.y1) };
    if (item.type === 'path') { const xs = item.points.map((p) => p[0]); const ys = item.points.map((p) => p[1]); const x = Math.min(...xs); const y = Math.min(...ys); return { x, y, w: Math.max(...xs) - x, h: Math.max(...ys) - y }; }
    return { x: item.x, y: item.y, w: item.w, h: item.h };
  }
  function fit() {
    const rect = svg.getBoundingClientRect();
    if (!elements.length) { view = { x: rect.width / 2, y: rect.height / 2, zoom: 1 }; applyView(); return; }
    const all = elements.map(bounds);
    const x1 = Math.min(...all.map((b) => b.x)); const y1 = Math.min(...all.map((b) => b.y));
    const x2 = Math.max(...all.map((b) => b.x + b.w)); const y2 = Math.max(...all.map((b) => b.y + b.h));
    const zoom = Math.max(0.1, Math.min(1.5, Math.min((rect.width - 120) / Math.max(1, x2 - x1), (rect.height - 160) / Math.max(1, y2 - y1))));
    view = { zoom, x: rect.width / 2 - ((x1 + x2) / 2) * zoom, y: rect.height / 2 - ((y1 + y2) / 2) * zoom };
    applyView();
  }

  /* ---------- Rendu ---------- */
  const node = (tag, attrs = {}) => { const n = document.createElementNS(NS, tag); Object.entries(attrs).forEach(([k, v]) => { if (v !== null && v !== undefined) n.setAttribute(k, String(v)); }); return n; };
  const measure = document.createElement('canvas').getContext('2d');
  function wrap(text, width, size) {
    measure.font = `${size}px ${FONT}`;
    const lines = [];
    for (const paragraph of String(text).split('\n')) {
      let line = '';
      for (const word of paragraph.split(/(\s+)/)) {
        const next = line + word;
        if (line && measure.measureText(next).width > width) { lines.push(line.trimEnd()); line = word.trimStart(); }
        else line = next;
        while (measure.measureText(line).width > width && line.length > 1) { let cut = line.length - 1; while (cut > 1 && measure.measureText(line.slice(0, cut)).width > width) cut--; lines.push(line.slice(0, cut)); line = line.slice(cut); }
      }
      lines.push(line);
    }
    return lines;
  }
  function textBlock(item, { size, color, padding, center }) {
    const lines = wrap(item.text, item.w - padding * 2, size);
    const lineHeight = size * 1.3;
    const max = Math.max(1, Math.floor((item.h - padding * 2) / lineHeight));
    const shown = item.type === 'text' ? lines : lines.slice(0, max);
    const top = center ? item.y + item.h / 2 - (shown.length * lineHeight) / 2 + size * 0.95 : item.y + padding + size * 0.95;
    const text = node('text', { 'font-family': FONT, 'font-size': size, fill: color, 'text-anchor': center ? 'middle' : 'start' });
    shown.forEach((line, i) => { const span = node('tspan', { x: center ? item.x + item.w / 2 : item.x + padding, y: top + i * lineHeight }); span.textContent = line || ' '; text.appendChild(span); });
    return { text, height: shown.length * lineHeight };
  }
  function arrowMarker(color) {
    const id = `wbArrow${color.slice(1)}`;
    if (!document.getElementById(id)) {
      const marker = node('marker', { id, viewBox: '0 0 10 10', refX: 9, refY: 5, markerWidth: 6, markerHeight: 6, orient: 'auto-start-reverse' });
      marker.appendChild(node('path', { d: 'M0,0 L10,5 L0,10 z', fill: color }));
      defs.appendChild(marker);
    }
    return `url(#${id})`;
  }
  function drawItem(item) {
    const g = node('g', { 'data-id': item.id, class: 'wb-item' });
    if (item.type === 'note') {
      g.appendChild(node('rect', { x: item.x + 2, y: item.y + 4, width: item.w, height: item.h, rx: 4, fill: '#091e42', opacity: 0.12 }));
      g.appendChild(node('rect', { x: item.x, y: item.y, width: item.w, height: item.h, rx: 4, fill: item.color }));
      if (editingId !== item.id) g.appendChild(textBlock(item, { size: 16, color: noteInk(item.color), padding: 14, center: false }).text);
    } else if (item.type === 'text') {
      g.appendChild(node('rect', { x: item.x, y: item.y, width: item.w, height: item.h, fill: 'transparent' }));
      if (editingId !== item.id) {
        const block = textBlock(item, { size: item.size, color: item.color, padding: 2, center: false });
        if (Math.abs(block.height + 4 - item.h) > 1) item.h = Math.max(item.size * 1.3 + 4, block.height + 4);
        g.firstChild.setAttribute('height', item.h);
        g.appendChild(block.text);
      }
    } else if (item.type === 'rect' || item.type === 'ellipse') {
      const shape = item.type === 'rect'
        ? node('rect', { x: item.x, y: item.y, width: item.w, height: item.h, rx: 8 })
        : node('ellipse', { cx: item.x + item.w / 2, cy: item.y + item.h / 2, rx: item.w / 2, ry: item.h / 2 });
      shape.setAttribute('fill', '#ffffff'); shape.setAttribute('fill-opacity', '0.01'); shape.setAttribute('stroke', item.color); shape.setAttribute('stroke-width', 2.5);
      g.appendChild(shape);
      if (item.text && editingId !== item.id) g.appendChild(textBlock(item, { size: 16, color: item.color, padding: 12, center: true }).text);
    } else if (item.type === 'line' || item.type === 'arrow') {
      g.appendChild(node('line', { x1: item.x1, y1: item.y1, x2: item.x2, y2: item.y2, stroke: 'transparent', 'stroke-width': 16 }));
      g.appendChild(node('line', { x1: item.x1, y1: item.y1, x2: item.x2, y2: item.y2, stroke: item.color, 'stroke-width': 2.5, 'stroke-linecap': 'round', 'marker-end': item.type === 'arrow' ? arrowMarker(item.color) : null }));
    } else if (item.type === 'image') {
      g.appendChild(node('rect', { x: item.x, y: item.y, width: item.w, height: item.h, fill: '#ffffff' }));
      const img = node('image', { x: item.x, y: item.y, width: item.w, height: item.h, preserveAspectRatio: 'none' });
      img.setAttribute('href', imageSources.get(item.image_id) || imageUrl(item.image_id));
      g.appendChild(img);
    } else if (item.type === 'path' && item.points.length) {
      const d = item.points.map((p, i) => `${i ? 'L' : 'M'}${p[0].toFixed(1)},${p[1].toFixed(1)}`).join(' ');
      g.appendChild(node('path', { d, fill: 'none', stroke: 'transparent', 'stroke-width': 14 }));
      g.appendChild(node('path', { d, fill: 'none', stroke: item.color, 'stroke-width': 3, 'stroke-linecap': 'round', 'stroke-linejoin': 'round' }));
    }
    return g;
  }
  function render() {
    layer.replaceChildren(...elements.map(drawItem));
    renderSelection();
    $('[data-wb-hint]').hidden = elements.length > 0;
    renderProps();
  }
  function renderSelection() {
    overlay.replaceChildren();
    const item = selectedId && byId(selectedId);
    if (!item) return;
    const handle = (x, y, name) => overlay.appendChild(node('rect', { x: x - 6 / view.zoom, y: y - 6 / view.zoom, width: 12 / view.zoom, height: 12 / view.zoom, rx: 3 / view.zoom, class: 'wb-handle', 'data-handle': name, 'stroke-width': 1.5 / view.zoom }));
    if (item.type === 'line' || item.type === 'arrow') { handle(item.x1, item.y1, 'p1'); handle(item.x2, item.y2, 'p2'); return; }
    const b = bounds(item);
    const pad = 4 / view.zoom;
    overlay.appendChild(node('rect', { x: b.x - pad, y: b.y - pad, width: b.w + pad * 2, height: b.h + pad * 2, class: 'wb-selection', 'stroke-width': 1.5 / view.zoom }));
    if (item.type !== 'path') handle(b.x + b.w, b.y + b.h, 'resize');
  }
  function renderProps() {
    const item = selectedId && byId(selectedId);
    const isNote = item ? item.type === 'note' : tool === 'note';
    const palette = isNote ? NOTE_COLORS : INK_COLORS;
    const current = item ? item.color : (isNote ? colors.note : colors.ink);
    const box = $('[data-wb-colors]');
    const pick = (color) => {
      if (isNote) colors.note = color; else colors.ink = color;
      if (item) { pushUndo(); item.color = color; touched(item.id); render(); scheduleSave(); }
      renderProps();
    };
    const free = document.createElement('label');
    const input = document.createElement('input');
    const isFree = !palette.includes(current);
    free.className = `wb-color color-free${isFree ? ' selected is-active' : ''}`; free.title = 'Choisir ma couleur';
    if (isFree) free.style.background = current;
    input.type = 'color'; input.value = current; input.setAttribute('aria-label', 'Choisir ma couleur');
    input.addEventListener('input', () => { free.style.background = input.value; });
    input.addEventListener('change', () => pick(input.value));
    free.append(input);
    box.replaceChildren(...palette.map((color) => {
      const button = document.createElement('button');
      button.type = 'button'; button.className = `wb-color${color === current ? ' is-active' : ''}`; button.title = color; button.setAttribute('aria-label', `Couleur ${color}`);
      button.style.background = color;
      button.addEventListener('click', () => pick(color));
      return button;
    }), free);
    const props = $('[data-wb-props]');
    props.classList.toggle('has-selection', Boolean(item));
    props.hidden = !item && !['note', 'text', 'rect', 'ellipse', 'arrow', 'line', 'pen'].includes(tool);
  }

  /* ---------- Outils ---------- */
  const readOnly = Boolean(initial.read_only);
  function setTool(name) {
    if (readOnly) name = 'hand';
    tool = name;
    $$('[data-tool]').forEach((button) => button.classList.toggle('is-active', button.dataset.tool === name));
    stage.dataset.tool = name;
    if (name !== 'select') { selectedId = null; renderSelection(); }
    renderProps();
  }
  $$('[data-tool]').forEach((button) => button.addEventListener('click', () => setTool(button.dataset.tool)));
  if (readOnly) setTool('hand');

  function hitId(target) { return target?.closest?.('[data-id]')?.dataset.id || null; }
  function create(item) { pushUndo(); elements.push(item); touched(item.id); selectedId = item.id; render(); scheduleSave(); return item; }

  let lastDown = null;
  let lastEditOpen = 0;
  stage.addEventListener('pointerdown', (event) => {
    if (editingId || event.target.closest('.wb-toolbar, .wb-props, .wb-zoom, .wb-editor')) return;
    stage.focus({ preventScroll: true });
    const p = toWorld(event.clientX, event.clientY);
    const start = { cx: event.clientX, cy: event.clientY, p };
    if (event.button === 1 || tool === 'hand' || spaceDown) { gesture = { kind: 'pan', start, view: { ...view } }; stage.setPointerCapture(event.pointerId); stage.classList.add('is-panning'); return; }
    if (event.button !== 0) return;
    const handleName = event.target.dataset?.handle;
    const id = hitId(event.target);
    if (tool === 'eraser') { if (id) { pushUndo(); elements = elements.filter((item) => item.id !== id); removed(id); render(); scheduleSave(); } gesture = { kind: 'erase', start, pushed: Boolean(id) }; stage.setPointerCapture(event.pointerId); return; }
    if (tool === 'select') {
      // Double-clic détecté ici : le re-rendu au premier clic empêche l'événement dblclick natif.
      const now = Date.now();
      const isDouble = id && lastDown && lastDown.id === id && now - lastDown.t < 450 && Math.hypot(event.clientX - lastDown.x, event.clientY - lastDown.y) < 8;
      lastDown = { id, t: now, x: event.clientX, y: event.clientY };
      const target = isDouble && byId(id);
      if (target && ['note', 'text', 'rect', 'ellipse'].includes(target.type)) { lastDown = null; selectedId = id; event.preventDefault(); openEditor(target); return; }
      if (handleName && selectedId) { pushUndo(); gesture = { kind: handleName, start, original: JSON.parse(JSON.stringify(byId(selectedId))) }; }
      else if (id) { selectedId = id; pushUndo(); gesture = { kind: 'move', start, original: JSON.parse(JSON.stringify(byId(id))), moved: false }; render(); }
      else { selectedId = null; gesture = { kind: 'pan', start, view: { ...view } }; stage.classList.add('is-panning'); render(); }
      stage.setPointerCapture(event.pointerId);
      return;
    }
    const hit = id && byId(id);
    if ((tool === 'note' || tool === 'text') && hit && ['note', 'text', 'rect', 'ellipse'].includes(hit.type)) { setTool('select'); selectedId = hit.id; event.preventDefault(); openEditor(hit); return; }
    if (tool === 'note') { const item = create({ id: uid(), type: 'note', x: p.x - 90, y: p.y - 70, w: 180, h: 140, color: colors.note, text: '' }); setTool('select'); selectedId = item.id; event.preventDefault(); openEditor(item); return; }
    if (tool === 'text') { const item = create({ id: uid(), type: 'text', x: p.x, y: p.y - 16, w: 260, h: 36, size: 24, color: colors.ink, text: '' }); setTool('select'); selectedId = item.id; event.preventDefault(); openEditor(item); return; }
    pushUndo();
    let item;
    if (tool === 'rect' || tool === 'ellipse') item = { id: uid(), type: tool, x: p.x, y: p.y, w: 1, h: 1, color: colors.ink, text: '' };
    if (tool === 'line' || tool === 'arrow') item = { id: uid(), type: tool, x1: p.x, y1: p.y, x2: p.x, y2: p.y, color: colors.ink };
    if (tool === 'pen') item = { id: uid(), type: 'path', points: [[p.x, p.y]], color: colors.ink };
    if (!item) return;
    elements.push(item); selectedId = null;
    gesture = { kind: 'draw', start, item };
    stage.setPointerCapture(event.pointerId);
    render();
  });
  stage.addEventListener('pointermove', (event) => {
    if (!gesture) return;
    const p = toWorld(event.clientX, event.clientY);
    const dx = p.x - gesture.start.p.x; const dy = p.y - gesture.start.p.y;
    if (gesture.kind === 'pan') { view.x = gesture.view.x + event.clientX - gesture.start.cx; view.y = gesture.view.y + event.clientY - gesture.start.cy; applyView(); return; }
    if (gesture.kind === 'erase') { const id = hitId(document.elementFromPoint(event.clientX, event.clientY)); if (id) { if (!gesture.pushed) { pushUndo(); gesture.pushed = true; } elements = elements.filter((item) => item.id !== id); removed(id); render(); scheduleSave(); } return; }
    const item = gesture.item || byId(selectedId);
    if (!item) return;
    const o = gesture.original;
    if (gesture.kind === 'move') {
      if (Math.abs(event.clientX - gesture.start.cx) + Math.abs(event.clientY - gesture.start.cy) > 2) gesture.moved = true;
      if (item.type === 'line' || item.type === 'arrow') Object.assign(item, { x1: o.x1 + dx, y1: o.y1 + dy, x2: o.x2 + dx, y2: o.y2 + dy });
      else if (item.type === 'path') item.points = o.points.map(([x, y]) => [x + dx, y + dy]);
      else Object.assign(item, { x: o.x + dx, y: o.y + dy });
    } else if (gesture.kind === 'resize') {
      item.w = Math.max(30, o.w + dx); item.h = Math.max(item.type === 'text' ? item.h : 30, o.h + dy);
      if (item.type === 'image') item.h = Math.max(20, item.w * (o.h / o.w));
      if (item.type === 'text') item.size = Math.max(10, Math.min(160, Math.round(o.size * (item.w / o.w))));
    } else if (gesture.kind === 'p1') Object.assign(item, { x1: o.x1 + dx, y1: o.y1 + dy });
    else if (gesture.kind === 'p2') Object.assign(item, { x2: o.x2 + dx, y2: o.y2 + dy });
    else if (gesture.kind === 'draw') {
      const s = gesture.start.p;
      if (item.type === 'rect' || item.type === 'ellipse') {
        let w = p.x - s.x; let h = p.y - s.y;
        if (event.shiftKey) { const m = Math.max(Math.abs(w), Math.abs(h)); w = Math.sign(w || 1) * m; h = Math.sign(h || 1) * m; }
        Object.assign(item, { x: Math.min(s.x, s.x + w), y: Math.min(s.y, s.y + h), w: Math.abs(w), h: Math.abs(h) });
      } else if (item.type === 'line' || item.type === 'arrow') Object.assign(item, { x2: p.x, y2: p.y });
      else if (item.type === 'path') { const last = item.points[item.points.length - 1]; if (Math.hypot(p.x - last[0], p.y - last[1]) > 1.5 / view.zoom) item.points.push([p.x, p.y]); }
    }
    const index = elements.indexOf(item);
    if (index >= 0) { const fresh = drawItem(item); layer.children[index]?.replaceWith(fresh); }
    renderSelection();
  });
  const endGesture = () => {
    if (!gesture) return;
    const g = gesture; gesture = null;
    stage.classList.remove('is-panning');
    if (g.kind === 'pan' || g.kind === 'erase') return;
    if (g.kind === 'move' && !g.moved) { undoStack.pop(); return; }
    const item = g.item || byId(selectedId);
    if (!item) return;
    if (g.kind === 'draw') {
      const tiny = (item.type === 'rect' || item.type === 'ellipse') ? item.w < 4 && item.h < 4 : (item.type === 'path' ? item.points.length < 2 : Math.hypot(item.x2 - item.x1, item.y2 - item.y1) < 4);
      if (tiny && item.type !== 'path') {
        if (item.type === 'rect' || item.type === 'ellipse') Object.assign(item, { x: item.x - 80, y: item.y - 50, w: 160, h: 100 });
        else Object.assign(item, { x2: item.x1 + 140 });
      } else if (tiny) { elements = elements.filter((e) => e !== item); undoStack.pop(); render(); return; }
      if (item.type !== 'path') { selectedId = item.id; setTool('select'); }
    }
    touched(item.id);
    render(); scheduleSave();
  };
  stage.addEventListener('pointerup', endGesture);
  stage.addEventListener('pointercancel', endGesture);

  stage.addEventListener('dblclick', (event) => {
    // Déjà ouvert par notre propre détection du double-clic : ne pas créer un nouveau texte.
    if (readOnly || editingId || Date.now() - lastEditOpen < 600 || event.target.closest('.wb-toolbar, .wb-props, .wb-zoom, .wb-editor')) return;
    // La capture du pointeur et le re-rendu changent event.target : on cherche l'élément sous la souris.
    const item = byId(hitId(document.elementFromPoint(event.clientX, event.clientY)) || hitId(event.target));
    if (item && ['note', 'text', 'rect', 'ellipse'].includes(item.type)) { selectedId = item.id; openEditor(item); return; }
    if (!item && tool === 'select') { const p = toWorld(event.clientX, event.clientY); const created = create({ id: uid(), type: 'text', x: p.x, y: p.y - 16, w: 260, h: 36, size: 24, color: colors.ink, text: '' }); openEditor(created); }
  });

  stage.addEventListener('wheel', (event) => {
    if (editingId) return;
    event.preventDefault();
    if (event.ctrlKey || event.metaKey) zoomAt(Math.exp(-event.deltaY * 0.0025), event.clientX, event.clientY);
    else { view.x -= event.deltaX; view.y -= event.deltaY; applyView(); }
  }, { passive: false });

  /* ---------- Édition du texte ---------- */
  function positionEditor() {
    const item = editingId && byId(editingId);
    if (!item) return;
    const size = item.type === 'text' ? item.size : 16;
    editor.style.left = `${item.x * view.zoom + view.x}px`;
    editor.style.top = `${item.y * view.zoom + view.y}px`;
    editor.style.width = `${item.w * view.zoom}px`;
    editor.style.height = `${Math.max(item.h, size * 1.6) * view.zoom}px`;
    editor.style.fontSize = `${size * view.zoom}px`;
    editor.style.padding = `${(item.type === 'note' ? 14 : item.type === 'text' ? 2 : 12) * view.zoom}px`;
    editor.style.color = item.type === 'note' ? noteInk(item.color) : item.color;
    editor.style.textAlign = item.type === 'rect' || item.type === 'ellipse' ? 'center' : 'left';
    editor.style.background = item.type === 'note' ? item.color : 'transparent';
  }
  function openEditor(item) {
    lastEditOpen = Date.now();
    editingId = item.id;
    editor.dataset.before = item.text;
    editor.value = item.text;
    editor.hidden = false;
    render(); positionEditor();
    editor.focus(); editor.select();
  }
  function closeEditor(save = true) {
    const item = editingId && byId(editingId);
    if (!item) { editingId = null; editor.hidden = true; return; }
    const value = editor.value.replace(/\s+$/, '');
    editingId = null; editor.hidden = true;
    if (save && value !== editor.dataset.before) {
      pushUndo(); item.text = value.slice(0, 5000); touched(item.id); scheduleSave();
    }
    if (item.type === 'text' && !item.text.trim()) { elements = elements.filter((e) => e !== item); removed(item.id); selectedId = null; scheduleSave(); }
    render();
    stage.focus({ preventScroll: true });
  }
  editor.addEventListener('blur', () => closeEditor(true));
  editor.addEventListener('keydown', (event) => {
    event.stopPropagation();
    if (event.key === 'Escape') { event.preventDefault(); closeEditor(true); }
    if (event.key === 'Enter' && (event.ctrlKey || event.metaKey)) { event.preventDefault(); closeEditor(true); }
  });
  editor.addEventListener('input', () => {
    const item = byId(editingId);
    if (item?.type === 'text') { const lines = wrap(editor.value, item.w - 4, item.size).length; item.h = Math.max(item.size * 1.3 + 4, lines * item.size * 1.3 + 4); positionEditor(); }
  });

  /* ---------- Clavier et actions ---------- */
  function deleteSelected() { if (!selectedId) return; pushUndo(); removed(selectedId); elements = elements.filter((item) => item.id !== selectedId); selectedId = null; render(); scheduleSave(); }
  function duplicateSelected() {
    const item = selectedId && byId(selectedId);
    if (!item) return;
    const copy = JSON.parse(JSON.stringify(item)); copy.id = uid();
    if ('x' in copy) { copy.x += 24; copy.y += 24; }
    if ('x1' in copy) { copy.x1 += 24; copy.y1 += 24; copy.x2 += 24; copy.y2 += 24; }
    if (copy.points) copy.points = copy.points.map(([x, y]) => [x + 24, y + 24]);
    create(copy);
  }
  function bringFront() { const item = selectedId && byId(selectedId); if (!item) return; pushUndo(); elements = elements.filter((e) => e !== item).concat(item); touched(item.id); render(); scheduleSave(); }
  const undo = () => { if (!undoStack.length) return; redoStack.push(snapshot()); restore(undoStack.pop()); };
  const redo = () => { if (!redoStack.length) return; undoStack.push(snapshot()); restore(redoStack.pop()); };
  $('[data-wb-undo]').addEventListener('click', undo);
  $('[data-wb-redo]').addEventListener('click', redo);
  $('[data-wb-delete]').addEventListener('click', deleteSelected);
  $('[data-wb-duplicate]').addEventListener('click', duplicateSelected);
  $('[data-wb-front]').addEventListener('click', bringFront);
  $('[data-wb-zoom-in]').addEventListener('click', () => zoomAt(1.2));
  $('[data-wb-zoom-out]').addEventListener('click', () => zoomAt(1 / 1.2));
  $('[data-wb-zoom-reset]').addEventListener('click', () => zoomAt(1 / view.zoom));
  $('[data-wb-fit]').addEventListener('click', fit);
  const shortcuts = { v: 'select', h: 'hand', n: 'note', t: 'text', r: 'rect', o: 'ellipse', a: 'arrow', l: 'line', p: 'pen', e: 'eraser' };
  document.addEventListener('keydown', (event) => {
    if (editingId || (/^(INPUT|TEXTAREA|SELECT)$/.test(document.activeElement?.tagName || '') && !document.activeElement.hidden) || document.querySelector('.modal-backdrop:not([hidden])')) return;
    // Lettre réellement tapée, ou touche physique pour les claviers non latins.
    const key = event.key.length === 1 && /[a-z ]/i.test(event.key) ? event.key.toLowerCase() : (event.code.startsWith('Key') && (event.ctrlKey || event.metaKey) ? event.code.slice(3).toLowerCase() : event.key.toLowerCase());
    if ((event.ctrlKey || event.metaKey) && key === 'z') { event.preventDefault(); if (event.shiftKey) redo(); else undo(); return; }
    if ((event.ctrlKey || event.metaKey) && key === 'y') { event.preventDefault(); redo(); return; }
    if ((event.ctrlKey || event.metaKey) && key === 'd') { event.preventDefault(); duplicateSelected(); return; }
    if (event.ctrlKey || event.metaKey || event.altKey) return;
    if (key === ' ') { if (!spaceDown) { spaceDown = true; stage.classList.add('is-space'); } event.preventDefault(); return; }
    if (key === 'delete' || key === 'backspace') { event.preventDefault(); deleteSelected(); return; }
    if (key === 'escape') { selectedId = null; setTool('select'); render(); return; }
    if (key === 'enter' && selectedId) { const item = byId(selectedId); if (item && ['note', 'text', 'rect', 'ellipse'].includes(item.type)) { event.preventDefault(); openEditor(item); } return; }
    if (shortcuts[key]) setTool(shortcuts[key]);
  });
  document.addEventListener('keyup', (event) => { if (event.key === ' ') { spaceDown = false; stage.classList.remove('is-space'); } });

  /* ---------- Enregistrement et synchronisation ---------- */
  const setStatus = (text, kind = '') => { statusEl.textContent = text; statusEl.dataset.kind = kind; };
  async function post(fields) {
    const body = new FormData();
    Object.entries({ _csrf: csrf, project_id: initial.project_id, ...fields }).forEach(([k, v]) => body.append(k, String(v)));
    const response = await fetch(actionUrl, { method: 'POST', body, credentials: 'same-origin', headers: { 'X-Requested-With': 'fetch', Accept: 'application/json' } });
    let data = null; try { data = await response.json(); } catch (error) { data = null; }
    if (!response.ok || !data?.ok) throw new Error(data?.error || 'Enregistrement impossible.');
    return data;
  }
  function scheduleSave() { setStatus('Modifications non enregistrées…', 'pending'); clearTimeout(saveTimer); saveTimer = setTimeout(save, 700); }
  function mergeRemote(remoteElements) {
    const local = new Map(elements.map((item) => [item.id, item]));
    const merged = sanitize(remoteElements).filter((item) => !deletedIds.has(item.id)).map((item) => (dirtyIds.has(item.id) && local.has(item.id) ? local.get(item.id) : item));
    dirtyIds.forEach((id) => { if (!merged.some((item) => item.id === id) && local.has(id)) merged.push(local.get(id)); });
    elements = merged;
    if (selectedId && !byId(selectedId)) selectedId = null;
  }
  async function save() {
    if (saving) { clearTimeout(saveTimer); saveTimer = setTimeout(save, 400); return; }
    if (editingId) { clearTimeout(saveTimer); saveTimer = setTimeout(save, 1000); return; }
    saving = true; setStatus('Enregistrement…', 'pending');
    const sentDirty = new Set(dirtyIds); const sentDeleted = new Set(deletedIds);
    try {
      const data = await post({ action: 'save_whiteboard', revision, data: JSON.stringify({ elements }) });
      if (data.conflict) {
        revision = data.revision; mergeRemote(data.data?.elements || []); render();
        saving = false; return save();
      }
      revision = data.revision;
      sentDirty.forEach((id) => dirtyIds.delete(id)); sentDeleted.forEach((id) => deletedIds.delete(id));
      setStatus(dirtyIds.size || deletedIds.size ? 'Modifications non enregistrées…' : 'Enregistré', dirtyIds.size || deletedIds.size ? 'pending' : 'ok');
    } catch (error) { setStatus(`${error.message}`, 'error'); clearTimeout(saveTimer); saveTimer = setTimeout(save, 5000); }
    saving = false;
  }
  const busy = () => document.hidden || saving || gesture || editingId || dirtyIds.size || deletedIds.size;
  async function poll() {
    if (busy()) return;
    try {
      const data = await post({ action: 'get_whiteboard', revision });
      // Un dessin commencé pendant la requête ne doit pas être effacé : l’enregistrement fusionnera les deux versions.
      if (data.revision > revision && !busy()) { revision = data.revision; elements = sanitize(data.data?.elements || []); if (selectedId && !byId(selectedId)) selectedId = null; render(); setStatus('Mis à jour par un autre membre', 'ok'); }
    } catch (error) { /* hors ligne : on réessaiera */ }
  }
  const pollLoop = () => poll().finally(() => setTimeout(pollLoop, 1500));
  pollLoop();
  document.addEventListener('visibilitychange', poll);
  window.addEventListener('beforeunload', (event) => { if (dirtyIds.size || deletedIds.size) { event.preventDefault(); event.returnValue = ''; } });

  /* ---------- Images : coller, glisser-déposer, importer ---------- */
  const imageSources = new Map();
  const imageBase = actionUrl.replace(/action\/?$/, 'attachment');
  function imageUrl(id) { return `${imageBase}?wb=${encodeURIComponent(id)}`; }
  let lastPointer = null;
  stage.addEventListener('pointermove', (event) => { lastPointer = { x: event.clientX, y: event.clientY }; });
  async function addImages(files, clientX, clientY) {
    if (readOnly) return;
    const rect = svg.getBoundingClientRect();
    let point = toWorld(clientX ?? lastPointer?.x ?? rect.left + rect.width / 2, clientY ?? lastPointer?.y ?? rect.top + rect.height / 2);
    for (const file of files) {
      if (!/^image\/(png|jpeg|gif|webp)$/.test(file.type)) { setStatus('Seules les images PNG, JPEG, GIF et WebP sont acceptées.', 'error'); continue; }
      if (file.size > 10 * 1024 * 1024) { setStatus('Image trop lourde (10 Mo maximum).', 'error'); continue; }
      setStatus('Envoi de l’image…', 'pending');
      const body = new FormData();
      body.append('_csrf', csrf); body.append('action', 'upload_whiteboard_image'); body.append('project_id', String(initial.project_id)); body.append('file', file, file.name || 'image.png');
      try {
        const response = await fetch(actionUrl, { method: 'POST', body, credentials: 'same-origin', headers: { 'X-Requested-With': 'fetch', Accept: 'application/json' } });
        let data = null; try { data = await response.json(); } catch (error) { data = null; }
        if (!response.ok || !data?.ok) throw new Error(data?.error || 'L’envoi de l’image a échoué (trop lourde pour le serveur ?).');
        // Taille affichée : au plus 480 px de large à l'écran au zoom courant.
        const ratio = data.height / Math.max(1, data.width);
        const w = Math.min(data.width, 480 / view.zoom);
        const item = create({ id: uid(), type: 'image', x: point.x - w / 2, y: point.y - (w * ratio) / 2, w, h: w * ratio, image_id: data.image_id, color: INK_COLORS[0] });
        setTool('select'); selectedId = item.id; render();
        point = { x: point.x + 32, y: point.y + 32 };
      } catch (error) { setStatus(`${error.message}`, 'error'); }
    }
  }
  document.addEventListener('paste', (event) => {
    if (readOnly || editingId || /^(INPUT|TEXTAREA|SELECT)$/.test(document.activeElement?.tagName || '')) return;
    const files = [...(event.clipboardData?.items || [])].filter((entry) => entry.kind === 'file').map((entry) => entry.getAsFile()).filter(Boolean);
    if (files.length) { event.preventDefault(); addImages(files); return; }
    const text = event.clipboardData?.getData('text/plain')?.trim();
    if (text) {
      event.preventDefault();
      const rect = svg.getBoundingClientRect();
      const p = toWorld(lastPointer?.x ?? rect.left + rect.width / 2, lastPointer?.y ?? rect.top + rect.height / 2);
      const item = create({ id: uid(), type: 'note', x: p.x - 90, y: p.y - 70, w: 180, h: 140, color: colors.note, text: text.slice(0, 5000) });
      selectedId = item.id; render();
    }
  });
  stage.addEventListener('dragover', (event) => { if (event.dataTransfer?.types.includes('Files')) { event.preventDefault(); stage.classList.add('is-dropping'); } });
  stage.addEventListener('dragleave', (event) => { if (!stage.contains(event.relatedTarget)) stage.classList.remove('is-dropping'); });
  stage.addEventListener('drop', (event) => {
    if (!event.dataTransfer?.files.length) return;
    event.preventDefault(); stage.classList.remove('is-dropping');
    addImages([...event.dataTransfer.files], event.clientX, event.clientY);
  });
  const picker = $('[data-wb-image-input]');
  picker?.addEventListener('change', () => { addImages([...picker.files]); picker.value = ''; });

  /* ---------- Export PNG ---------- */
  async function inlineImages() {
    for (const item of elements) {
      if (item.type !== 'image' || imageSources.has(item.image_id)) continue;
      try {
        const blob = await (await fetch(imageUrl(item.image_id), { credentials: 'same-origin' })).blob();
        imageSources.set(item.image_id, await new Promise((resolve, reject) => { const reader = new FileReader(); reader.onload = () => resolve(reader.result); reader.onerror = reject; reader.readAsDataURL(blob); }));
      } catch (error) { /* image manquante : ignorée à l'export */ }
    }
  }
  $('[data-wb-export]').addEventListener('click', async () => {
    if (!elements.length) return;
    await inlineImages();
    const all = elements.map(bounds);
    const pad = 40;
    const x1 = Math.min(...all.map((b) => b.x)) - pad; const y1 = Math.min(...all.map((b) => b.y)) - pad;
    const w = Math.max(...all.map((b) => b.x + b.w)) + pad - x1; const h = Math.max(...all.map((b) => b.y + b.h)) + pad - y1;
    const out = node('svg', { xmlns: NS, width: w, height: h, viewBox: `${x1} ${y1} ${w} ${h}` });
    out.appendChild(defs.cloneNode(true));
    out.appendChild(node('rect', { x: x1, y: y1, width: w, height: h, fill: '#ffffff' }));
    const savedSel = selectedId; selectedId = null;
    elements.forEach((item) => out.appendChild(drawItem(item)));
    selectedId = savedSel;
    const scale = Math.min(2, 8000 / Math.max(w, h));
    const image = new Image();
    image.onload = () => {
      const canvas = document.createElement('canvas'); canvas.width = Math.ceil(w * scale); canvas.height = Math.ceil(h * scale);
      const ctx = canvas.getContext('2d'); ctx.scale(scale, scale); ctx.drawImage(image, 0, 0);
      const link = document.createElement('a'); link.download = 'tableau-blanc.png'; link.href = canvas.toDataURL('image/png'); link.click();
    };
    image.src = `data:image/svg+xml;charset=utf-8,${encodeURIComponent(new XMLSerializer().serializeToString(out))}`;
  });

  /* ---------- Démarrage ---------- */
  window.addEventListener('resize', applyView);
  setTool('select');
  render();
  fit();
  setStatus(readOnly ? 'Lecture seule' : revision ? 'Enregistré' : 'Nouveau tableau blanc', 'ok');
})();
