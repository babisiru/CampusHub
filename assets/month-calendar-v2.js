export const eventKinds = [
  ["official_exam","Official exam"], ["assignment","Assignment"], ["deadline","Deadline"],
  ["seminar","Seminar"], ["workshop","Workshop"], ["competition","Competition"],
  ["meeting","Meeting"], ["reminder","Informal reminder"]
];
const extraKinds = [["event","Other event"],["academic","Academic dates"]];
const names = Object.fromEntries([...eventKinds,...extraKinds]);
const weekdays = ["Mon","Tue","Wed","Thu","Fri","Sat","Sun"];
export function kindForName(name) {
  const n = String(name || "").trim().toLowerCase();
  for (const [kind,label] of eventKinds) if (n === label.toLowerCase() || n === kind || n === kind.replaceAll("_"," ")) return kind;
  if (/exam|quiz/.test(n)) return "official_exam";
  if (/assignment/.test(n)) return "assignment";
  if (/deadline/.test(n)) return "deadline";
  if (/seminar/.test(n)) return "seminar";
  if (/workshop|lab/.test(n)) return "workshop";
  if (/competition|contest/.test(n)) return "competition";
  if (/meeting|council/.test(n)) return "meeting";
  if (/reminder|study group/.test(n)) return "reminder";
  return "event";
}
function el(tag, cls, text) {
  const n = document.createElement(tag);
  if (cls) n.className = cls;
  if (text != null) n.textContent = text;
  return n;
}
function style() {
  if (document.getElementById("month-calendar-css")) return;
  const link = el("link"); link.id = "month-calendar-css"; link.rel = "stylesheet";
  link.href = "/assets/month-calendar-v2.css"; document.head.append(link);
}
function dateKey(d) {
  return [d.getFullYear(),String(d.getMonth()+1).padStart(2,"0"),String(d.getDate()).padStart(2,"0")].join("-");
}
function button(text, action, title) {
  const n = el("button","month-nav",text); n.type = "button";
  if (title) n.setAttribute("aria-label",title);
  n.addEventListener("click",action); return n;
}
export function showCalendarItem(item, edit = null) {
  const dialog = el("dialog","month-dialog");
  dialog.append(el("h3","",item.title || "Calendar item"));
  const kind = item.display_kind || kindForName(item.category_name);
  dialog.append(el("p","muted",names[kind] || "Event"));
  const start = item.starts_at || item.starts_on;
  const end = item.ends_at || item.ends_on;
  if (start) dialog.append(el("p","",String(start).replace("T"," ") + (end && end !== start ? " → " + String(end).replace("T"," ") : "")));
  if (item.note || item.location || item.description) dialog.append(el("p","",item.note || item.location || item.description));
  if (item.status) dialog.append(el("p","muted","Status: " + item.status));
  const actions = el("div","modal-actions");
  if (edit) {
    const b = el("button","btn btn-secondary","Edit"); b.type = "button";
    b.onclick = () => { dialog.close(); edit(item); }; actions.append(b);
  }
  const close = el("button","btn","Close"); close.type = "button"; close.onclick = () => dialog.close();
  actions.append(close); dialog.append(actions); document.body.append(dialog);
  dialog.addEventListener("close", () => dialog.remove(), {once:true}); dialog.showModal();
}
/** Mount a navigable month. loadItems receives inclusive YYYY-MM-DD bounds. */
export function mountMonthCalendar(root, {loadItems, onSelect = showCalendarItem}) {
  style();
  let month = new Date(new Date().getFullYear(),new Date().getMonth(),1);
  let selected = "", request = 0, items = [];
  const enabled = new Set(eventKinds.map(([k])=>k).concat("event"));
  const shell = el("section","month-calendar");
  const toolbar = el("div","month-toolbar");
  const title = el("h2","month-title");
  const nav = el("div","month-nav-group");
  const grid = el("div","month-scroll");
  const legend = el("div","month-legend");
  const status = el("p","month-status muted small"); status.setAttribute("role","status");
  toolbar.append(title,nav); shell.append(toolbar,status,grid,legend); root.append(shell);
  function change(delta) {
    month = new Date(month.getFullYear(),month.getMonth()+delta,1); selected = ""; refresh();
  }
  nav.append(button("‹",()=>change(-1),"Previous month"),
    button("Today",()=>{const now=new Date();month=new Date(now.getFullYear(),now.getMonth(),1);selected=dateKey(now);refresh();}),
    button("›",()=>change(1),"Next month"));
  function draw() {
    title.textContent = new Intl.DateTimeFormat(undefined,{month:"long",year:"numeric"}).format(month);
    grid.replaceChildren();
    const table = el("table","month-table"), head = el("thead"), hr = el("tr"), body = el("tbody");
    for (const day of weekdays) { const th=el("th","",day); th.scope="col"; hr.append(th); }
    head.append(hr); table.append(head);
    const year=month.getFullYear(), m=month.getMonth(), first=(month.getDay()+6)%7;
    const count=new Date(year,m+1,0).getDate(), total=Math.ceil((first+count)/7)*7, today=dateKey(new Date());
    let tr;
    for (let cell=0;cell<total;cell++) {
      if (cell%7===0) { tr=el("tr"); body.append(tr); }
      const day=cell-first+1, td=el("td","month-day"); tr.append(td);
      if (day<1 || day>count) { td.classList.add("month-outside"); continue; }
      const key=dateKey(new Date(year,m,day));
      if (key===selected) td.classList.add("month-selected");
      const dayBtn=el("button","month-day-number",String(day)); dayBtn.type="button";
      dayBtn.setAttribute("aria-label",key);
      if (key===today) { dayBtn.classList.add("month-today"); dayBtn.setAttribute("aria-current","date"); }
      dayBtn.onclick=()=>{selected=key;draw();}; td.append(dayBtn);
      const events=items.filter(item=>{
        const start=String(item.starts_on || item.starts_at || "").slice(0,10);
        const end=String(item.ends_on || item.ends_at || start).slice(0,10);
        return start && start<=key && end>=key && enabled.has(item.display_kind || "event");
      });
      for (const item of events) {
        const kind=names[item.display_kind] ? item.display_kind : "event";
        const pill=el("button","month-pill month-kind-"+kind,item.title);
        pill.type="button"; pill.title=item.title + (item.status==="draft" ? " (draft)" : "");
        if (item.status==="draft") pill.classList.add("month-draft");
        pill.onclick=()=>onSelect(item); td.append(pill);
      }
    }
    table.append(body); grid.append(table);
    legend.replaceChildren();
    const kinds=[...eventKinds, ...extraKinds.filter(([kind])=>kind==="academic" || items.some(i=>i.display_kind===kind))];
    for (const [kind,label] of kinds) {
      const b=el("button","month-legend-item"); b.type="button"; b.setAttribute("aria-pressed",String(enabled.has(kind)));
      b.append(el("span","month-swatch month-kind-"+kind),el("span","",label));
      b.onclick=()=>{enabled.has(kind)?enabled.delete(kind):enabled.add(kind);draw();}; legend.append(b);
    }
  }
  async function refresh() {
    const token=++request;
    title.textContent=new Intl.DateTimeFormat(undefined,{month:"long",year:"numeric"}).format(month);
    status.textContent="Loading calendar…";
    const from=dateKey(month), to=dateKey(new Date(month.getFullYear(),month.getMonth()+1,0));
    try {
      const result=await loadItems(from,to);
      if (token!==request) return;
      items=result || []; status.textContent=""; draw();
    } catch (e) {
      if (token!==request) return;
      items=[]; draw(); status.textContent=e.message || "Could not load calendar.";
    }
  }
  refresh();
  return {refresh};
}
