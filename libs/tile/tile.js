/* MediaMTX – gemeinsame Bausteine der Instanz-Kacheln (HTML-SDK).
   Das Skript des Moduls setzt MX.render(data, size) und liefert damit das HTML der Kachel; die Kachel wird bei neuen Daten
   und beim Wechsel der Größenstufe neu gezeichnet. Bedient wird über Attribute im HTML:
   data-act="Ident" data-value="JSON"  -> requestAction(Ident, Wert), optional mit data-confirm="Text" (Sicherheitsabfrage)
   data-on="Name"                      -> MX.handlers[Name](Element, Ereignis) des Modulskripts
   select[data-limit="Liste"]          -> Anzahl der angezeigten Einträge einer Liste (im Browser gemerkt) */
(function () {
  'use strict';
  // Workaround Kachel-Visu: Beim Maximieren setzt die Visu die Adresse des vorhandenen iframes neu (anderes margintop).
  // Das erzeugt einen Eintrag im Browserverlauf; „Zurück“ lädt dann nur den alten iframe-Inhalt (Titel überlagert die
  // Kachel) statt den Dialog zu schließen. Ist dieser Inhalt per Zurück geladen und passt nicht mehr zur Adresse des
  // iframes, gleich einen Schritt weiter zurück.
  try {
    const nav = performance.getEntriesByType('navigation')[0];
    const frame = window.frameElement;
    if (nav && nav.type === 'back_forward' && frame && frame.src && new URL(frame.src, location.href).search !== location.search) {
      history.back();
      return;
    }
  } catch (e) { /* ohne Zugriff auf das iframe: nichts tun */ }
  const cfg = window.MX_CONFIG || { data: {}, texts: {} };
  const app = document.getElementById('app');
  const MX = window.MX = {
    cfg: cfg,
    data: cfg.data || {},
    size: 'compact',
    handlers: {},
    render: () => '',
    afterRender: null,
    onMessage: null,
    onState: null
  };

  // Übersetzung in der Sprache des Browsers über translate() der Visu (locale.json des Moduls).
  // Die Texte der Instanz gelten nur ohne Visu (z.B. Vorschau).
  MX.T = key => {
    if (typeof window.translate === 'function') {
      try {
        const text = window.translate(key);
        if (typeof text === 'string' && text !== '') {
          return text;
        }
      } catch (e) { /* ohne Visu */ }
    }
    return (cfg.texts || {})[key] || key;
  };
  // Formatierter Wert einer Variable, übersetzt wie beim ersten Laden (translateHTML der Visu wirkt nur dort,
  // neue Daten per UpdateVisualizationValue übersetzt die Kachel selbst; Werte mit Darstellung sind schon übersetzt)
  MX.vtext = v => v ? MX.T(String(v.text)) : '';
  MX.esc = s => String(s === null || s === undefined ? '' : s).replace(/[&<>"']/g, c => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c]));
  // Font-Awesome-Symbol (icons.js der Visu), Stil Light
  MX.icon = name => name ? '<i class="fa-light fa-' + MX.esc(name) + '" aria-hidden="true"></i>' : '';
  MX.act = (ident, value) => {
    try { requestAction(ident, value); } catch (e) { /* außerhalb von Symcon */ }
  };
  // Farbe einer Darstellung (RGB als Zahl, -1 = keine) als CSS-Farbe
  MX.color = c => (typeof c === 'number' && c >= 0) ? '#' + c.toString(16).padStart(6, '0') : '';
  // Schrift auf einer Fläche in der Farbe c: hell -> --on-light-card-color, dunkel -> --on-dark-card-color
  MX.textOn = c => {
    if (typeof c !== 'number' || c < 0) return '';
    const r = (c >> 16) & 255, g = (c >> 8) & 255, b = c & 255;
    return (0.299 * r + 0.587 * g + 0.114 * b) > 150 ? 'var(--on-light)' : 'var(--on-dark)';
  };
  // Wert als Attribut data-value
  MX.val = v => MX.esc(JSON.stringify(v));

  // Schalter für eine Statusvariable (Beschreibung aus TileVariable der Instanz). Ohne Variable kein Schalter.
  MX.toggle = (v, label) => {
    if (!v) return '';
    const on = !!v.value;
    const color = on ? MX.color(v.color) : '';
    return '<button class="toggle' + (on ? ' on' : '') + '"' + (v.action ? '' : ' disabled') +
      ' data-act="' + MX.esc(v.ident) + '" data-value="' + MX.val(!on) + '"' + (color ? ' style="--sw:' + color + '"' : '') +
      ' title="' + MX.esc(v.name) + ': ' + MX.esc(MX.vtext(v)) + '"><span class="knob"></span>' + (v.icon ? MX.icon(v.icon) : '') +
      '<span>' + MX.esc(label === undefined ? v.name : label) + '</span></button>';
  };
  // Kennzeichen mit dem formatierten Wert einer Statusvariable, Farbe laut Darstellung
  MX.badge = (v, cls) => {
    if (!v) return '';
    const color = MX.color(v.color);
    return '<span class="badge ' + (cls || '') + '"' + (color ? ' style="background:' + color + ';color:' + MX.textOn(v.color) + '"' : '') +
      ' title="' + MX.esc(v.name) + '">' + (v.icon ? MX.icon(v.icon) : '') + MX.esc(MX.vtext(v)) + '</span>';
  };

  // Anzahl der angezeigten Einträge je Liste, im Browser gemerkt (je Instanz)
  const limitKey = list => 'mx.' + cfg.instance + '.' + list;
  MX.limit = (list, def) => {
    try {
      const v = localStorage.getItem(limitKey(list));
      if (v !== null) return Number(v);
    } catch (e) { /* ohne Speicher */ }
    return def;
  };
  MX.limitSelect = (list, def, total) => {
    const cur = MX.limit(list, def);
    const opts = [5, 10, 25, 50, 100, 0].filter(n => n === 0 || n < total || n === cur);
    if (total <= 5 && cur !== 0 && cur >= total) return '';
    return '<label class="limit muted">' + MX.esc(MX.T('Entries')) + ' <select data-limit="' + MX.esc(list) + '">' +
      opts.map(n => '<option value="' + n + '"' + (n === cur ? ' selected' : '') + '>' + (n === 0 ? MX.esc(MX.T('All')) : n) + '</option>').join('') +
      '</select></label>';
  };
  MX.slice = (list, items, def) => {
    const n = MX.limit(list, def);
    return n > 0 ? items.slice(0, n) : items;
  };

  // Sicherheitsabfrage in der Kachel
  MX.confirm = (text, onOk) => {
    const d = document.createElement('div');
    d.className = 'dialog';
    d.innerHTML = '<div><div>' + MX.esc(text) + '</div><div class="btns"><button class="tool" data-x="0">' + MX.esc(MX.T('Cancel')) +
      '</button><button class="tool danger" data-x="1">' + MX.esc(MX.T('OK')) + '</button></div></div>';
    d.addEventListener('click', e => {
      const b = e.target.closest('[data-x]');
      if (!b && e.target !== d) return;
      d.remove();
      if (b && b.dataset.x === '1') onOk();
    });
    app.appendChild(d);
  };
  // Hinweis in der Kachel (fehlende Voraussetzung)
  let noticeTimer = 0;
  MX.notice = text => {
    let n = app.querySelector('.notice');
    if (!n) {
      n = document.createElement('div');
      n.className = 'notice';
      app.appendChild(n);
    }
    n.textContent = text;
    clearTimeout(noticeTimer);
    noticeTimer = setTimeout(() => n.remove(), 6000);
  };
  // Text (Link) in die Zwischenablage: data-on="copy" data-url="…"; im iframe der Visu ggf. nicht erlaubt, dann über ein Textfeld
  MX.handlers.copy = el => {
    const url = el.dataset.url;
    const done = () => MX.notice(MX.T('Link copied'));
    const fallback = () => {
      const t = document.createElement('textarea');
      t.value = url;
      document.body.appendChild(t);
      t.select();
      try { document.execCommand('copy'); done(); } catch (e) { /* nicht möglich */ }
      t.remove();
    };
    if (navigator.clipboard && navigator.clipboard.writeText) navigator.clipboard.writeText(url).then(done, fallback); else fallback();
  };
  // Objekt in der Visu öffnen (z.B. Diagramm einer geloggten Variable), ab Symcon 8.2
  MX.open = id => {
    try { openObject(id); } catch (e) { /* ältere Visu */ }
  };

  // Überschrift der Kachel: Die Visu übergibt margintop (mit Titel > 15) und legt den Titel über die Kachel
  try {
    const top = Number(new URLSearchParams(location.search).get('margintop'));
    if (top > 15) {
      document.documentElement.style.setProperty('--title-space', (top - 15) + 'px');
      document.documentElement.style.setProperty('--corner', '0px');
    }
  } catch (e) { /* ohne Angabe: kein Titel */ }

  MX.draw = () => {
    app.className = 'app size-' + MX.size;
    // Dialog und Hinweis bleiben beim Neuzeichnen erhalten
    const keep = Array.from(app.querySelectorAll('.dialog, .notice'));
    // Scrollposition der Listen merken, sonst springt die Kachel bei jeder Bedienung (neue Daten) nach oben
    const SCROLLERS = '.list, .scroll, .switches, .col';
    const scroll = Array.from(app.querySelectorAll(SCROLLERS)).map(el => [el.scrollTop, el.scrollLeft]);
    let html = '';
    try {
      html = MX.render(MX.data, MX.size);
    } catch (e) {
      html = '<div class="empty">' + MX.esc(e.message) + '</div>';
    }
    app.innerHTML = html;
    // Gleiche Reihenfolge der Bereiche wie vorher (gleiche Ansicht), sonst nicht wiederherstellen
    const scrollers = app.querySelectorAll(SCROLLERS);
    if (scrollers.length === scroll.length) {
      scrollers.forEach((el, i) => {
        el.scrollTop = scroll[i][0];
        el.scrollLeft = scroll[i][1];
      });
    }
    keep.forEach(k => app.appendChild(k));
    applyFlash();
    if (MX.afterRender) MX.afterRender(app);
  };
  // Optisches Feedback: ein bedientes Element (data-act) leuchtet kurz auf, auch wenn die Kachel inzwischen neu gezeichnet hat
  let flashKey = null;
  const actKey = el => el.dataset.act + '|' + (el.dataset.value || '');
  function applyFlash() {
    app.querySelectorAll('[data-act]').forEach(el => el.classList.toggle('busy', flashKey !== null && actKey(el) === flashKey));
  }
  function flash(el) {
    const key = actKey(el);
    flashKey = key;
    applyFlash();
    setTimeout(() => {
      if (flashKey === key) {
        flashKey = null;
        applyFlash();
      }
    }, 700);
  }

  // Größenstufe nach der Größe der Kachel; neu gezeichnet wird nur beim Wechsel der Stufe
  // Unter MX.miniWidth/MX.miniHeight nur die Kennzahl; das Modulskript kann die Schwelle erhöhen (z.B. Listen mit Filterleiste)
  const stage = (w, h) => (w < (MX.miniWidth || 250) || h < (MX.miniHeight || 160)) ? 'mini' : (w >= 880 && h >= 520) ? 'full' : (w >= 560 && h >= 300) ? 'wide' : 'compact';
  // Erst gezeichnet wird mit den ersten Daten (siehe unten); bis dahin nur die Größenstufe merken
  let ready = false;
  new ResizeObserver(() => {
    const s = stage(window.innerWidth, window.innerHeight);
    if (s !== MX.size) {
      MX.size = s;
      if (ready) MX.draw();
    }
  }).observe(document.documentElement);

  // Symcon-App (Android): Zoom mit zwei Fingern abfangen und dem verschobenen Ausschnitt folgen
  ['touchstart', 'touchmove'].forEach(name => document.addEventListener(name, e => {
    if (e.touches.length > 1) e.preventDefault();
  }, { passive: false, capture: true }));
  if (window.visualViewport) {
    const follow = () => {
      const v = window.visualViewport;
      document.body.style.transform = v.offsetLeft || v.offsetTop ? 'translate(' + v.offsetLeft + 'px,' + v.offsetTop + 'px)' : '';
    };
    window.visualViewport.addEventListener('scroll', follow);
    window.visualViewport.addEventListener('resize', follow);
  }

  app.addEventListener('click', e => {
    const a = e.target.closest('[data-act]');
    if (a && !a.disabled) {
      const run = () => {
        flash(a);
        MX.act(a.dataset.act, a.dataset.value === undefined ? true : JSON.parse(a.dataset.value));
      };
      if (a.dataset.confirm) MX.confirm(a.dataset.confirm, run); else run();
      return;
    }
    const h = e.target.closest('[data-on]');
    if (h && !h.disabled && MX.handlers[h.dataset.on]) {
      MX.handlers[h.dataset.on](h, e);
    }
  });
  app.addEventListener('change', e => {
    const s = e.target.closest('select[data-limit]');
    if (!s) return;
    try { localStorage.setItem(limitKey(s.dataset.limit), s.value); } catch (x) { /* ohne Speicher */ }
    MX.draw();
  });

  // Nachrichten der Instanz (UpdateVisualizationValue): state = neue Daten, notice = Hinweis
  window.handleMessage = raw => {
    let msg;
    try { msg = typeof raw === 'string' ? JSON.parse(raw) : raw; } catch (e) { return; }
    if (!msg) return;
    if (msg.type === 'state') {
      MX.data = msg.data || {};
      // Neue Daten dürfen eine laufende Wiedergabe nicht unterbrechen, das Modulskript zeichnet dann nur Teile neu
      if (!ready) firstDraw(); else if (MX.onState) MX.onState(); else MX.draw();
    } else if (msg.type === 'notice') {
      MX.notice(msg.text);
    } else if (MX.onMessage) {
      MX.onMessage(msg);
    }
  };
  // Erstes Zeichnen: Die Visu übersetzt beim ersten Laden einmal das ganze Dokument (translateHTML), also auch Daten,
  // die zufällig einem Schlüssel der locale.json entsprechen; Daten per UpdateVisualizationValue übersetzt sie nicht.
  // In der Visu daher erst zeichnen, wenn die Daten nachgeschoben sind (TileReload -> PushTile), damit jede Anzeige
  // auf demselben Weg entsteht. Ohne Visu (z.B. Vorschau) bzw. ohne Antwort aus den eingebetteten Daten.
  function firstDraw() {
    if (ready) return;
    ready = true;
    MX.size = stage(window.innerWidth, window.innerHeight);
    MX.draw();
  }
  setTimeout(() => {
    if (typeof window.requestAction !== 'function') {
      firstDraw();
      return;
    }
    MX.act('TileReload', true);
    setTimeout(firstDraw, 2000);
  }, 0);
})();
