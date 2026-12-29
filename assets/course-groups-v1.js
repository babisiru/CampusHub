const element = (tag, text, cls) => {
  const e = document.createElement(tag);
  if (text != null) e.textContent = String(text);
  if (cls) e.className = cls;
  return e;
};
export function courseGroups(items, {byDepartment = false, action} = {}) {
  const root = element('div');
  if (!items.length) { root.append(element('p', 'No courses yet.', 'muted')); return root; }
  const departments = new Map();
  for (const c of items) {
    const dept = byDepartment ? (c.department_name || 'Department not set') : '';
    if (!departments.has(dept)) departments.set(dept, new Map());
    const years = departments.get(dept);
    const year = c.year_level == null || c.year_level === '' ? 99 : Number(c.year_level);
    if (!years.has(year)) years.set(year, []);
    years.get(year).push(c);
  }
  for (const [dept, years] of [...departments].sort(([a],[b]) => a.localeCompare(b))) {
    const section = element('section', null, 'academic-group');
    if (byDepartment) section.append(element('h2', dept));
    for (const [year, courses] of [...years].sort(([a],[b]) => a-b)) {
      const group = element('div', null, 'academic-subgroup');
      const heading = element(byDepartment ? 'h3' : 'h2', year === 99 ? 'Year not set' : 'Year ' + year);
      heading.append(element('span', courses.length + ' courses', 'academic-count'));
      const wrap = element('div', null, 'academic-table-wrap');
      const table = element('table', null, 'academic-table');
      const head = element('tr');
      for (const name of ['Code','Course','Credits','Status', ...(action ? ['Action'] : [])]) head.append(element('th', name));
      const thead = element('thead'); thead.append(head);
      const body = element('tbody');
      for (const c of courses.sort((a,b) => String(a.code).localeCompare(String(b.code)))) {
        const row = element('tr');
        for (const value of [c.code,c.title,c.credits,c.status]) row.append(element('td', value ?? '—'));
        if (action) { const cell = element('td'); cell.append(action(c)); row.append(cell); }
        body.append(row);
      }
      table.append(thead, body); wrap.append(table); group.append(heading, wrap); section.append(group);
    }
    root.append(section);
  }
  return root;
}
