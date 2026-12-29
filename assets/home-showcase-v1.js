(() => {
  const toggle = document.getElementById('home-theme-toggle');
  function updateToggle() {
    const dark = document.documentElement.dataset.theme === 'dark';
    toggle.setAttribute('aria-label', dark ? 'Switch to light mode' : 'Switch to dark mode');
    toggle.title = dark ? 'Switch to light mode' : 'Switch to dark mode';
    toggle.setAttribute('aria-pressed', String(dark));
  }
  if (toggle) {
    updateToggle();
    toggle.addEventListener('click', () => {
      const theme = document.documentElement.dataset.theme === 'dark' ? 'light' : 'dark';
      document.documentElement.dataset.theme = theme;
      try { localStorage.setItem('ch_theme', theme); } catch (_) {}
      updateToggle();
    });
  }
  const list = document.getElementById('project-list');
  if (!list) return;
  const make = (tag, className, text) => {
    const el = document.createElement(tag);
    if (className) el.className = className;
    if (text != null) el.textContent = text;
    return el;
  };
  const dateLabel = value => {
    if (!value) return 'Date unavailable';
    const match = /^(\d{4})-(\d{2})-(\d{2})/.exec(value);
    if (!match) return 'Date unavailable';
    return new Intl.DateTimeFormat(undefined, {year:'numeric', month:'short', day:'numeric'})
      .format(new Date(Number(match[1]), Number(match[2])-1, Number(match[3])));
  };
  function placeholder() {
    const box = make('div', 'home-project-placeholder');
    box.setAttribute('role', 'img');
    box.setAttribute('aria-label', 'No project cover image');
    box.innerHTML = '<svg viewBox="0 0 48 48" fill="none" aria-hidden="true"><rect x="6" y="8" width="36" height="32" rx="5" stroke="currentColor" stroke-width="2.5"/><circle cx="17" cy="19" r="3" stroke="currentColor" stroke-width="2.5"/><path d="m8 35 11-10 7 6 7-9 8 10" stroke="currentColor" stroke-width="2.5" stroke-linejoin="round"/></svg>';
    return box;
  }
  function card(p) {
    const article = make('article', 'home-project-card');
    const media = make('div', 'home-project-media');
    if (p.cover_url) {
      const img = make('img');
      img.src = p.cover_url;
      img.alt = 'Cover for ' + p.title;
      img.loading = 'lazy';
      img.addEventListener('error', () => media.replaceChildren(placeholder()), {once:true});
      media.append(img);
    } else media.append(placeholder());
    const body = make('div', 'home-project-body');
    body.append(make('h3', '', p.title));
    for (const [label, value] of [
      ['Student', p.student_name || 'Name unavailable'],
      ['Department', p.department_name || 'Department unavailable'],
      ['Submitted', dateLabel(p.submitted_at)]
    ]) {
      const row = make('p', 'home-project-meta');
      row.append(make('span', 'home-project-label', label), make('span', '', value));
      body.append(row);
    }
    article.append(media, body);
    return article;
  }
  fetch('/api/public/projects?limit=12', {credentials:'same-origin'})
    .then(res => { if (!res.ok) throw Error('Unable to load projects'); return res.json(); })
    .then(response => {
      const data = response.data ?? response;
      list.replaceChildren();
      if (!data.items?.length) {
        list.append(make('p', 'home-project-message', 'No published projects yet.'));
        return;
      }
      data.items.forEach(p => list.append(card(p)));
    })
    .catch(() => {
      const message = make('div', 'home-project-message', 'Projects could not be loaded. ');
      const retry = make('button', 'btn btn-secondary btn-sm', 'Try again');
      retry.type = 'button';
      retry.addEventListener('click', () => location.reload());
      message.append(retry);
      list.replaceChildren(message);
    });
})();
