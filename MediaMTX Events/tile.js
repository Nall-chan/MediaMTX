/* Ereignisse – Kachel.
   mini = Anzahl der Ereignisse heute, compact = Kamera, Zeitleiste und Liste (Player liegt darüber),
   wide/full = Zeitleiste über die ganze Breite, darunter Liste und Player.
   Antworten der Instanz gehen an alle geöffneten Kacheln, deshalb trägt jede Anfrage eine Kennung (token).
   Der Ausschnitt kommt über den signierten WebHook der Instanz in Stücken unter 1 MB. */
(function () {
  'use strict';
  if (!window.MX) return;
  const { T, esc, icon } = MX;
  const KEY = 'mx.events.' + MX.cfg.instance;
  // Freie Stelle in der Zeitleiste: so viele Sekunden werden geladen
  const FREE = 60;
  // So nah (Pixel) am Ereignis gilt ein Antippen als Auswahl des Ereignisses
  const NEAR = 8;
  // Sichtbare Stunden: Knöpfe, dazwischen stufenlos mit Mausrad oder zwei Fingern
  const ZOOM = [24, 6, 1];
  const ZOOM_MIN = 0.25;
  const STEPS = [1 / 30, 1 / 12, 1 / 6, 0.25, 0.5, 1, 2, 3, 6, 12];

  // Beim Maximieren lädt die Visu die Kachel neu, Auswahl und Position deshalb merken
  const state = Object.assign({ camera: '', day: '', search: '', zoom: 24, sel: null, time: 0, playing: false }, load());
  let day = null;      // letzte Antwort zu Kamera und Tag
  let clip = null;     // geladener Ausschnitt
  let busy = false;    // Ausschnitt wird geladen
  let dayToken = '';
  let clipToken = '';
  let seek = state.time;
  let autoplay = state.playing;
  let pinch = null;    // Geste mit zwei Fingern in der Zeitleiste
  let pinched = 0;     // Ende der letzten Geste

  const video = document.createElement('video');
  video.controls = true;
  video.playsInline = true;
  video.preload = 'auto';

  function load() {
    try { return JSON.parse(sessionStorage.getItem(KEY)) || {}; } catch (e) { return {}; }
  }
  function save() {
    try { sessionStorage.setItem(KEY, JSON.stringify(state)); } catch (e) { /* ohne Speicher */ }
  }
  const token = () => Math.random().toString(36).slice(2);

  // Uhrzeiten in der Zeitzone von Symcon, nicht in der des Browsers
  const formats = {};
  function clock(time, seconds) {
    const key = seconds ? 's' : 'm';
    if (!formats[key]) {
      const options = { hour: '2-digit', minute: '2-digit', hourCycle: 'h23' };
      if (seconds) options.second = '2-digit';
      if (MX.data.zone) options.timeZone = MX.data.zone;
      formats[key] = new Intl.DateTimeFormat('de-DE', options);
    }
    return formats[key].format(new Date(time * 1000));
  }
  const today = () => MX.data.today || '';
  const current = () => state.day || today();
  function shift(text, days) {
    const d = new Date(text + 'T00:00:00Z');
    d.setUTCDate(d.getUTCDate() + days);
    return d.toISOString().slice(0, 10);
  }
  const span = s => s < 60 ? Math.round(s) + ' s' : Math.floor(s / 60) + ':' + String(Math.round(s % 60)).padStart(2, '0') + ' min';
  const now = () => Date.now() / 1000;
  // Zusatzwerte eines Ereignisses, ohne die noch leeren
  const extra = e => (e.Values || []).filter(v => v.Text !== '').map(v => v.Name + ': ' + v.Text).join(' · ');

  // Suche in der Liste: Bezeichnung, Zusatzwerte und Uhrzeit. Leerzeichen und Bindestriche zählen nicht (Kennzeichen).
  const plain = text => String(text).toLowerCase().replace(/[\s-]/g, '');
  function found() {
    const field = document.querySelector('input[type=search]');
    // In der niedrigen Kachel ist das Feld ausgeblendet, dann gilt auch die Suche nicht
    const search = field && field.offsetParent ? plain(state.search) : '';
    if (!search) return day.events;
    return day.events.filter(e => [e.Name, clock(e.Start, true)].concat((e.Values || []).flatMap(v => [v.Text, v.Name + ':' + v.Text]))
      .some(text => plain(text).includes(search)));
  }

  // Anfragen
  function askDay() {
    if (!state.camera) return;
    dayToken = token();
    MX.act('TileDay', JSON.stringify({ token: dayToken, camera: state.camera, day: current() }));
  }
  // Der vorige Hinweis gilt nach einer neuen Auswahl nicht mehr
  function clearNotice() {
    const n = document.querySelector('.notice');
    if (n) n.remove();
  }
  function askClip(sel, position, play) {
    clearNotice();
    state.sel = sel;
    seek = position || 0;
    autoplay = play;
    clip = null;
    busy = true;
    clipToken = token();
    video.removeAttribute('src');
    video.load();
    save();
    MX.act('TileClip', JSON.stringify(Object.assign({ token: clipToken, camera: state.camera }, sel)));
    paint();
  }
  function reset() {
    clip = null;
    busy = false;
    clipToken = '';
    state.sel = null;
    state.time = 0;
    state.playing = false;
    video.removeAttribute('src');
    video.load();
  }

  // Zeitleiste
  function timeline() {
    if (!day) return '<div class="inner"><div class="track"></div></div>';
    const total = day.to - day.from;
    const pos = t => (100 * (Math.min(Math.max(t, day.from), day.to) - day.from) / total).toFixed(4);
    const bar = (cls, a, b, title, attr) => '<i class="' + cls + '" style="left:' + pos(a) + '%;width:' + (pos(b) - pos(a)).toFixed(4) + '%"' +
      (title ? ' title="' + esc(title) + '"' : '') + (attr || '') + '></i>';
    let html = '';
    day.recordings.forEach(r => { html += bar('rec', r.Start, r.End); });
    day.gaps.forEach(g => { html += bar('gap', g.Start, g.End, T('No recording') + ' ' + clock(g.Start, true) + ' – ' + clock(g.End, true)); });
    day.events.forEach(e => {
      html += bar('ev' + (state.sel && state.sel.event === e.ID ? ' on' : ''), e.Start, Math.max(e.Start, e.End), clock(e.Start, true) + ' ' + e.Name + (extra(e) ? ' · ' + extra(e) : ''));
    });
    html += '<i class="play" hidden></i>';
    const { width, step } = scale();
    return '<div class="inner" data-on="tap" style="width:' + width.toFixed(2) + '%"><div class="track">' + html + '</div><div class="ticks" data-step="' + step + '">' + ticks(step) + '</div></div>';
  }
  // Breite in Prozent und Abstand der Uhrzeiten (Stunden) für die aktuelle Vergrößerung
  function scale() {
    const hours = (day.to - day.from) / 3600;
    const width = Math.max(100, 100 * hours / state.zoom);
    const pixels = (document.getElementById('app').clientWidth - 24) * width / 100;
    return { width, step: STEPS.find(s => pixels / hours * s >= 58) || 12 };
  }
  function ticks(step) {
    const hours = (day.to - day.from) / 3600;
    const count = Math.round(hours / step);
    let html = '';
    for (let i = 0; i <= count; i++) {
      const h = Math.min(i * step, hours);
      html += '<span class="tick' + (i === 0 ? ' first' : i === count ? ' last' : '') + '" style="left:' + (100 * h / hours).toFixed(4) + '%">' + (i === count ? '24:00' : clock(day.from + h * 3600)) + '</span>';
    }
    return html;
  }
  // Zeitpunkt an einer Stelle des Bildschirms
  function timeAt(x) {
    const box = document.querySelector('.timeline .inner').getBoundingClientRect();
    return day.from + (x - box.left) * (day.to - day.from) / box.width;
  }
  // Stufenlos vergrößern: Der Zeitpunkt time liegt danach an der Stelle x
  function zoomTo(hours, x, time) {
    const line = document.querySelector('.timeline');
    const inner = line && line.querySelector('.inner');
    if (!inner || !day) return;
    state.zoom = Math.min(Math.max(hours, ZOOM_MIN), ZOOM[0]);
    // Die Balken liegen in Prozent, nur die Uhrzeiten hängen von der Breite ab
    const { width, step } = scale();
    inner.style.width = width.toFixed(2) + '%';
    const old = inner.querySelector('.ticks');
    if (old.dataset.step !== String(step)) {
      old.dataset.step = step;
      old.innerHTML = ticks(step);
    }
    line.scrollLeft = (time - day.from) / (day.to - day.from) * inner.getBoundingClientRect().width - (x - line.getBoundingClientRect().left);
    document.querySelectorAll('[data-on="zoom"]').forEach(b => b.classList.toggle('on', Number(b.dataset.hours) === state.zoom));
    save();
  }
  // Marke der Wiedergabe in der Zeitleiste
  function mark() {
    const el = document.querySelector('.timeline .play');
    if (!el || !day) return;
    const t = clip ? clip.start + video.currentTime : 0;
    el.hidden = !clip || t < day.from || t > day.to;
    el.style.left = (100 * (t - day.from) / (day.to - day.from)) + '%';
  }
  // Vergrößerte Zeitleiste auf einen Zeitpunkt ausrichten
  function center(time) {
    const el = document.querySelector('.timeline');
    if (el && day) el.scrollLeft = el.scrollWidth * (time - day.from) / (day.to - day.from) - el.clientWidth / 2;
  }
  const focus = () => {
    if (clip) return clip.start;
    const event = day && state.sel && day.events.find(e => e.ID === state.sel.event);
    if (event) return event.Start;
    return day && current() !== today() ? (day.from + day.to) / 2 : now();
  };

  // Liste
  function list() {
    if (!day) return '<div class="empty">' + esc(T('Loading …')) + '</div>';
    if (!day.events.length) return '<div class="empty">' + esc(T('No events on this day')) + '</div>';
    const all = found().slice().reverse();
    if (!all.length) return '<div class="empty">' + esc(T('No matching events')) + '</div>';
    return '<ul class="list">' + MX.slice('events', all, 50).map(e =>
      '<li class="row' + (state.sel && state.sel.event === e.ID ? ' sel' : '') + '" data-on="event" data-id="' + esc(e.ID) + '">' +
      '<span class="time">' + clock(e.Start, true) + '</span><span class="main"><span class="l1">' + esc(e.Name) + '</span>' +
      (extra(e) ? '<span class="l2" title="' + esc(extra(e)) + '">' + esc(extra(e)) + '</span>' : '') + '</span>' +
      '<span class="side">' + (e.End === 0 ? '<span class="badge event">' + esc(T('ongoing')) + '</span>' : e.End > e.Start ? span(e.End - e.Start) : '') + '</span></li>').join('') + '</ul>';
  }

  function info() {
    if (!state.sel) return '';
    const event = day && day.events.find(e => e.ID === state.sel.event);
    const text = (event ? event.Name + ' · ' + (extra(event) ? extra(event) + ' · ' : '') : '') + (clip ? clock(clip.start, true) + ' – ' + clock(clip.end, true) : busy ? T('Loading …') : '');
    return '<span class="what" title="' + esc(text) + '">' + esc(text) + '</span>' +
      (clip && !clip.complete ? '<span class="badge warning tint">' + esc(T('Partly recorded')) + '</span>' : '') +
      '<button class="btn" data-on="prev" title="' + esc(T('Previous event')) + '">' + icon('backward-step') + '</button>' +
      '<button class="btn" data-on="next" title="' + esc(T('Next event')) + '">' + icon('forward-step') + '</button>' +
      (clip ? '<button class="btn" data-on="more" title="' + esc(T('Continue after this clip')) + '">' + icon('forward') + '</button>' +
        '<button class="tool" data-on="download">' + esc(T('Download')) + '</button>' : '') +
      (MX.size === 'compact' ? '<button class="btn" data-on="close" title="' + esc(T('Close')) + '">' + icon('xmark') + '</button>' : '');
  }

  function bars(d) {
    return (d.cameras.length > 1 || MX.size !== 'compact' ? '<div class="seg">' + d.cameras.map(c =>
      '<button data-on="camera" data-name="' + esc(c.name) + '" class="' + (c.name === state.camera ? 'on' : '') + '">' +
      '<span class="dot ' + (c.online ? 'ok' : 'error') + '" title="' + esc(T(c.online ? 'Reachable' : 'Not reachable')) + '"></span>' + esc(c.name) + '</button>').join('') + '</div>' : '') +
      '<span class="days"><button class="btn" data-on="back" title="' + esc(T('Previous day')) + '">' + icon('chevron-left') + '</button>' +
      '<input type="date" value="' + esc(current()) + '" max="' + esc(today()) + '" aria-label="' + esc(T('Day')) + '">' +
      '<button class="btn" data-on="forward"' + (current() >= today() ? ' disabled' : '') + ' title="' + esc(T('Next day')) + '">' + icon('chevron-right') + '</button></span>' +
      '<div class="seg right">' + ZOOM.map(z => '<button data-on="zoom" data-hours="' + z + '" class="' + (z === state.zoom ? 'on' : '') + '">' + z + ' h</button>').join('') + '</div>';
  }

  // Zeichnet die Teile neu, die sich ändern. Der Player bleibt stehen, damit die Wiedergabe weiterläuft.
  function paint() {
    const part = (name, html) => {
      const el = document.querySelector('[data-part="' + name + '"]');
      if (el) el.innerHTML = html;
      return el;
    };
    part('bars', bars(MX.data));
    const line = document.querySelector('.timeline');
    const left = line ? line.scrollLeft : 0;
    // Während der Geste mit zwei Fingern nicht neu zeichnen, sonst bricht sie ab
    if (!pinch && part('timeline', timeline())) line.scrollLeft = left;
    const old = document.querySelector('[data-part="list"] .list');
    const top = old ? old.scrollTop : 0;
    if (part('list', list())) {
      const fresh = document.querySelector('[data-part="list"] .list');
      if (fresh) fresh.scrollTop = top;
    }
    part('limit', day ? MX.limitSelect('events', 50, found().length) : '');
    part('info', info());
    part('hint', state.sel ? (busy ? esc(T('Loading …')) : '') : esc(T('Tap an event or a point in the timeline.')));
    const player = document.querySelector('.player');
    if (player) player.classList.toggle('open', state.sel !== null);
    video.hidden = !clip;
    mark();
  }

  MX.render = (d, size) => {
    if (size === 'mini') {
      return '<div class="kpi"><div class="big">' + Number(d.count || 0) + '</div><div class="sub">' + esc(T('Events today')) + '</div></div>';
    }
    if (!d.cameras || !d.cameras.length) {
      return '<div class="empty">' + esc(d.error || T('No camera available')) + '</div>';
    }
    const events = '<div class="group grow"><div class="ghead"><span>' + esc(T('Events')) + '</span><input type="search" value="' + esc(state.search) + '" placeholder="' + esc(T('Search')) + '" aria-label="' + esc(T('Search')) + '"><span data-part="limit"></span></div><div data-part="list" class="scroll"></div></div>';
    const player = '<div class="player"><div class="screen"><div class="empty" data-part="hint"></div></div><div class="pbar" data-part="info"></div></div>';
    const legend = '<div class="legend"><span><span class="track"><i class="rec"></i></span>' + esc(T('Recording')) + '</span><span><span class="track"><i class="gap"></i></span>' +
      esc(T('No recording')) + '</span><span><span class="track"><i class="ev"></i></span>' + esc(T('Event')) + '</span></div>';
    return '<div class="bars" data-part="bars"></div><div class="timeline" data-part="timeline"></div>' +
      (size === 'compact' ? events + player : legend + '<div class="cols"><div class="col side">' + events + '</div><div class="col main">' + player + '</div></div>');
  };
  MX.afterRender = app => {
    const screen = app.querySelector('.screen');
    if (!screen) return;
    const play = clip && !video.paused;
    screen.appendChild(video);
    if (play) video.play().catch(() => {});
    paint();
    center(focus());
  };

  // Neue Grunddaten (Kameras, Tag)
  function sync() {
    const names = (MX.data.cameras || []).map(c => c.name);
    if (!names.includes(state.camera)) {
      state.camera = names[0] || '';
      reset();
    }
    if (state.day > today() || state.day === today()) state.day = '';
  }
  const hasCameras = () => (MX.data.cameras || []).length > 0;
  let drawn = false;
  MX.onState = () => {
    const known = drawn;
    sync();
    // Bei gleicher Auswahl nur die Teile neu zeichnen, sonst (erste Kamera, Kennzahl) alles
    if (known === hasCameras() && MX.size !== 'mini') paint(); else MX.draw();
    drawn = hasCameras();
  };
  const render = MX.render;
  let started = false;
  let asked = false;
  MX.render = (d, size) => {
    if (!started) {
      started = true;
      sync();
      drawn = hasCameras();
    }
    // Die Kennzahl braucht keine Aufnahmen; wird die Kachel größer, werden sie nachgeladen
    if (!asked && size !== 'mini') {
      asked = true;
      start();
    }
    return render(d, size);
  };
  function start() {
    setTimeout(() => {
      askDay();
      if (state.sel) askClip(state.sel, state.time, state.playing);
    }, 0);
  }

  MX.onMessage = msg => {
    if (msg.type === 'day' && msg.token === dayToken) {
      const first = !day;
      day = msg.day;
      if (msg.error) MX.notice(msg.error);
      // Mitternacht: Die Ansicht „heute“ wechselt auf den neuen Tag
      if (msg.today !== MX.data.today) {
        MX.data.today = msg.today;
        if (!state.day) askDay();
      }
      paint();
      if (first) center(focus());
    } else if (msg.type === 'clip' && msg.token === clipToken) {
      busy = false;
      if (msg.error) {
        reset();
        save();
        MX.notice(msg.error);
        paint();
        return;
      }
      clip = msg.clip;
      video.src = clip.url;
      paint();
      center(clip.start);
    } else if (msg.type === 'event') {
      MX.data.count = msg.count;
      if (MX.size === 'mini') MX.draw(); else if (msg.camera === state.camera && current() === today()) askDay();
    }
  };

  // Player
  video.addEventListener('loadedmetadata', () => {
    if (seek > 0 && seek < video.duration) video.currentTime = seek;
    seek = 0;
    if (autoplay) video.play().catch(() => {});
  });
  video.addEventListener('timeupdate', () => {
    state.time = video.currentTime;
    state.playing = !video.paused;
    save();
    mark();
  });
  video.addEventListener('pause', () => { state.playing = false; save(); });
  video.addEventListener('error', () => {
    if (!clip || !video.getAttribute('src')) return;
    // Adresse abgelaufen oder Datei nicht mehr vorhanden: einmal neu anfordern
    if (now() > clip.expires && state.sel) {
      askClip(state.sel, state.time, false);
      return;
    }
    MX.notice(T('The browser cannot play this video (H.265 is not supported everywhere). It can still be downloaded.'));
  });

  // Bedienung
  const pick = event => askClip({ event: event.ID }, 0, true);
  MX.handlers.event = el => {
    const event = day.events.find(e => e.ID === el.dataset.id);
    if (event) { pick(event); center(event.Start); }
  };
  MX.handlers.tap = (el, e) => {
    // Das Loslassen nach dem Vergrößern ist kein Antippen
    if (!day || pinch || Date.now() - pinched < 300) return;
    const box = el.getBoundingClientRect();
    const second = (day.to - day.from) / box.width;
    const time = day.from + (e.clientX - box.left) * second;
    // Nächstgelegenes Ereignis unter dem Finger
    let best = null;
    let distance = NEAR * second;
    day.events.forEach(ev => {
      const d = Math.max(ev.Start - time, time - Math.max(ev.Start, ev.End), 0);
      if (d < distance) { distance = d; best = ev; }
    });
    if (best) { pick(best); return; }
    if (time > now()) { MX.notice(T('This point is in the future.')); return; }
    if (day.recordings.some(r => time >= r.Start && time < r.End)) {
      askClip({ start: Math.floor(time), duration: FREE }, 0, true);
      return;
    }
    const gap = day.gaps.find(g => time >= g.Start && time <= g.End);
    MX.notice(gap ? T('Nothing was recorded between %1 and %2.').replace('%1', clock(gap.Start, true)).replace('%2', clock(gap.End, true)) : T('There is no recording at this point yet.'));
  };
  function step(direction) {
    const reference = clip ? clip.start : focus();
    const events = day ? found() : [];
    const index = state.sel && state.sel.event ? events.findIndex(e => e.ID === state.sel.event) : -1;
    let target;
    if (index >= 0) target = events[index + direction];
    else target = direction > 0 ? events.find(e => e.Start > reference) : events.filter(e => e.Start < reference).pop();
    if (target) pick(target); else MX.notice(T('No further event on this day.'));
  }
  MX.handlers.prev = () => step(-1);
  MX.handlers.next = () => step(1);
  MX.handlers.more = () => askClip({ start: Math.floor(clip.end), duration: FREE }, 0, true);
  MX.handlers.close = () => { reset(); save(); paint(); };
  function change(values) {
    clearNotice();
    Object.assign(state, values);
    reset();
    day = null;
    save();
    paint();
    askDay();
  }
  MX.handlers.camera = el => { if (el.dataset.name !== state.camera) change({ camera: el.dataset.name }); };
  const go = text => { if (text && text <= today()) change({ day: text === today() ? '' : text }); };
  MX.handlers.back = () => go(shift(current(), -1));
  MX.handlers.forward = () => go(shift(current(), 1));
  document.addEventListener('input', e => {
    if (e.target.type !== 'search') return;
    state.search = e.target.value;
    save();
    paint();
  });
  document.addEventListener('change', e => { if (e.target.type === 'date') go(e.target.value); });
  MX.handlers.zoom = el => {
    state.zoom = Number(el.dataset.hours);
    save();
    paint();
    center(focus());
  };
  // Mausrad vergrößert um den Zeitpunkt unter der Maus; seitliches Rollen und Umschalt + Mausrad verschieben
  document.addEventListener('wheel', e => {
    if (!day || !e.target.closest('.timeline') || e.shiftKey || Math.abs(e.deltaX) > Math.abs(e.deltaY)) return;
    e.preventDefault();
    const pixels = e.deltaY * [1, 33, 400][e.deltaMode];
    zoomTo(state.zoom * Math.exp(Math.min(Math.max(pixels, -200), 200) * 0.002), e.clientX, timeAt(e.clientX));
  }, { passive: false });
  // Zwei Finger: auseinander- oder zusammenziehen vergrößert, gemeinsames Ziehen verschiebt
  const fingers = e => {
    const [a, b] = e.touches;
    return { x: (a.clientX + b.clientX) / 2, distance: Math.max(20, Math.hypot(a.clientX - b.clientX, a.clientY - b.clientY)) };
  };
  document.addEventListener('touchstart', e => {
    if (e.touches.length !== 2 || !day || ![...e.touches].every(t => t.target.closest('.timeline'))) return;
    const f = fingers(e);
    pinch = { zoom: state.zoom, distance: f.distance, time: timeAt(f.x) };
  }, { passive: true });
  document.addEventListener('touchmove', e => {
    if (!pinch || e.touches.length !== 2) return;
    const f = fingers(e);
    zoomTo(pinch.zoom * pinch.distance / f.distance, f.x, pinch.time);
  }, { passive: true });
  ['touchend', 'touchcancel'].forEach(name => document.addEventListener(name, e => {
    if (!pinch || e.touches.length > 1) return;
    pinch = null;
    pinched = Date.now();
    paint();
  }));
  // Symcon gibt je Aufruf höchstens 1 MB aus, die Datei wird deshalb aus Stücken zusammengesetzt
  MX.handlers.download = async el => {
    const file = clip;
    const camera = state.camera;
    const caption = el.textContent;
    el.disabled = true;
    try {
      const parts = [];
      let size = 0;
      let total = 1;
      while (size < total) {
        const answer = await fetch(file.url, { headers: { Range: 'bytes=' + size + '-' }, cache: 'no-store' });
        const range = /\/(\d+)$/.exec(answer.headers.get('Content-Range') || '');
        if (!answer.ok) throw new Error(answer.status);
        const part = await answer.blob();
        if (!part.size) throw new Error('empty');
        parts.push(part);
        size += part.size;
        total = range ? Number(range[1]) : size;
        if (el.isConnected) el.textContent = Math.floor(100 * size / total) + ' %';
      }
      const link = document.createElement('a');
      link.href = URL.createObjectURL(new Blob(parts, { type: 'video/mp4' }));
      link.download = (camera + '_' + current() + '_' + clock(file.start, true)).replace(/[^\p{L}\p{N}_-]+/gu, '-') + '.mp4';
      document.body.appendChild(link);
      link.click();
      link.remove();
      setTimeout(() => URL.revokeObjectURL(link.href), 60000);
    } catch (e) {
      MX.notice(T('Download failed.'));
    }
    el.disabled = false;
    el.textContent = caption;
  };

  // Heute wächst die Aufnahme weiter
  setInterval(() => {
    if (!document.hidden && MX.size !== 'mini' && current() === today()) askDay();
  }, 60000);
})();
