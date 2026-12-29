import {a as api, g as confirmDialog, t as toast} from "./ui-B9B2iJ8w.js";

const days = ["monday","tuesday","wednesday","thursday","friday","saturday","sunday"];
const baseTimes = ["08:00","10:00","14:00","16:00"];
const state = {year:null, semester:null, level:"", section:""};
const label = value => value ? value[0].toUpperCase() + value.slice(1) : "";
function el(tag, cls, text) {
  const node = document.createElement(tag);
  if (cls) node.className = cls;
  if (text != null) node.textContent = text;
  return node;
}
function styles() {
  if (document.getElementById("weekly-timetable-css")) return;
  const link = el("link"); link.id = "weekly-timetable-css"; link.rel = "stylesheet";
  link.href = "/assets/weekly-timetable.css"; document.head.append(link);
}
function selectField(name, options, value, change) {
  const wrap = el("label", "week-filter");
  wrap.append(el("span", "", name));
  const select = el("select");
  for (const [key, text] of options) select.append(new Option(text, String(key)));
  select.value = String(value ?? "");
  select.addEventListener("change", () => change(select.value));
  wrap.append(select); return wrap;
}
function unique(rows, key, name) {
  return [...new Map(rows.map(r => [String(r[key]), r[name]])).entries()];
}
function time(value) { return String(value || "").slice(0,5); }
export function suggestedEnd(start) {
  const [h,m] = (start || "08:00").split(":").map(Number);
  const minutes = Math.min(23 * 60 + 59, h * 60 + m + 120);
  return String(Math.floor(minutes / 60)).padStart(2,"0") + ":" + String(minutes % 60).padStart(2,"0");
}
export function selectedTimetablePeriod() {
  return {study_year:state.level, section:state.section, academic_year_id:state.year, semester_id:state.semester};
}
export function selectScheduleOffering(offering) {
  if (!offering) return;
  state.year = String(offering.academic_year_id);
  state.semester = String(offering.semester_id);
  state.level = String(offering.year_level ?? ""); state.section = "";
}
export function bindScheduleSections(form, offerings, sections) {
  const offering = form.querySelector('[name="offering_id"]');
  const section = form.querySelector('[name="section_id"]');
  if (!offering || !section) return;
  const update = () => {
    const selected = offerings.find(o => String(o.id) === offering.value);
    const previous = section.value;
    const targets = selected?.target_section_ids ? String(selected.target_section_ids).split(",") : [];
    const matches = sections.filter(s => selected && (!targets.length || targets.includes(String(s.id))));
    section.replaceChildren(...matches.map(s => new Option(`${s.batch_label} · ${s.name}`, String(s.id))));
    if (matches.some(s => String(s.id) === previous)) section.value = previous;
    section.disabled = !matches.length;
  };
  offering.addEventListener("change", update); update();
}
function showDetails(row, refresh) {
  const dialog = el("dialog", "week-dialog");
  dialog.append(el("h3", "", row.code + " · " + row.title));
  for (const line of [
    `${label(row.day_of_week)} · ${time(row.start_time)}–${time(row.end_time)}`,
    `Year ${row.year_level ?? "—"} · Section ${row.section_name}`,
    `${row.room_code || row.room_name} · ${row.instructor_name || "Unassigned"}`,
    `${label(row.session_type || "lecture")} · ${row.academic_year_name} · ${row.semester_name}`,
    `Valid ${row.valid_from || "—"} to ${row.valid_to || "—"}`
  ]) dialog.append(el("p", "", line));
  const actions = el("div", "modal-actions");
  const close = el("button", "btn btn-secondary", "Close"); close.onclick = () => dialog.close();
  const cancel = el("button", "btn btn-danger", "Cancel class");
  cancel.onclick = async () => {
    dialog.close();
    if (!await confirmDialog("Cancel this scheduled class?", {confirmLabel:"Cancel class", danger:true})) return;
    try {
      await api.del(`/api/hod/class-schedules/${row.id}`);
      toast("Class cancelled.", "success"); refresh();
    } catch (e) { toast(e.message, "error"); }
  };
  actions.append(close, cancel); dialog.append(actions); document.body.append(dialog);
  dialog.addEventListener("close", () => dialog.remove(), {once:true}); dialog.showModal();
}

export async function renderWeeklyTimetable(root, header, refresh, addClass) {
  styles();
  const [data, catalog, sectionData] = await Promise.all([api.get("/api/hod/class-schedules"), api.get("/api/hod/offerings"), api.get("/api/hod/sections")]);
  const rows = data.items || [];
  const options = [...rows, ...(catalog.items || []).map(r => ({...r, academic_year_name:r.year_name}))];
  root.replaceChildren(header);
  const years = unique(options, "academic_year_id", "academic_year_name");
  if (state.year === null || !years.some(([id]) => id === state.year)) {
    const preferred = options.find(r => Number(r.is_current) === 1) || options[0];
    state.year = preferred ? String(preferred.academic_year_id) : "";
    state.semester = null; state.level = ""; state.section = "";
  }
  const yearRows = options.filter(r => String(r.academic_year_id) === state.year);
  const semesters = unique(yearRows, "semester_id", "semester_name");
  if (state.semester === null || !semesters.some(([id]) => id === state.semester)) {
    const now = new Date();
    const today = [now.getFullYear(), String(now.getMonth()+1).padStart(2,"0"),
      String(now.getDate()).padStart(2,"0")].join("-");
    const current = yearRows.find(r => r.semester_start <= today && r.semester_end >= today) ||
      [...yearRows].sort((a,b) => Number(a.term_order) - Number(b.term_order))[0];
    state.semester = current ? String(current.semester_id) : "";
  }
  const termRows = yearRows.filter(r => String(r.semester_id) === state.semester);
  const levels = [...new Set(termRows.map(r => r.year_level).filter(v => v != null).map(String))].sort((a,b)=>Number(a)-Number(b));
  if (!levels.includes(state.level)) { state.level = levels[0] || ""; state.section = ""; }
  const scheduledSections = rows.filter(r => String(r.academic_year_id) === state.year && String(r.semester_id) === state.semester && String(r.year_level) === state.level);
  const offerings = (catalog.items || []).filter(r => String(r.academic_year_id) === state.year && String(r.semester_id) === state.semester && String(r.year_level) === state.level);
  const targets = new Set(offerings.flatMap(o => String(o.target_section_ids || "").split(",").filter(Boolean)));
  const sections = (sectionData.items || []).filter(s =>
    String(s.academic_year_id) === state.year &&
    (scheduledSections.some(r => String(r.section_id) === String(s.id)) ||
     targets.has(String(s.id)) ||
     (!targets.size && (!s.study_years || String(s.study_years).split(",").some(y => parseInt(y,10) === Number(state.level)))))
  ).map(s => [String(s.id), s.batch_label + " · " + s.name]);
  if (!sections.some(([id]) => id === state.section)) state.section = sections[0]?.[0] || "";
  const redraw = () => renderWeeklyTimetable(root, header, refresh, addClass).catch(e => toast(e.message, "error"));
  const filters = el("div", "week-filters");
  if (years.length) filters.append(selectField("Academic year", years, state.year, v => {
    state.year=v; state.semester=null; state.level=""; state.section=""; redraw();
  }));
  if (semesters.length) filters.append(selectField("Semester", semesters, state.semester, v => {
    state.semester=v; state.level=""; state.section=""; redraw();
  }));
  if (levels.length) filters.append(selectField("Study year", levels.map(v=>[v,"Year "+v]), state.level, v => {
    state.level=v; state.section=""; redraw();
  }));
  if (sections.length) filters.append(selectField("Section", sections, state.section, v => {
    state.section=v; redraw();
  }));
  if (filters.childElementCount) root.append(filters);
  const visible = scheduledSections.filter(r => String(r.section_id) === state.section);
  root.append(el("h2", "week-heading", state.level ? "Year " + state.level + " · " + (sections.find(([id]) => id === state.section)?.[1] || "No section") + " weekly timetable" : "Weekly timetable"));
  if (state.level && state.section) root.append(buildWeekGrid(visible, refresh, (day, start_time) => addClass(day, start_time, {year:state.level, section:state.section, academic_year_id:state.year, semester_id:state.semester}), false));
  else root.append(el("p", "muted", "Create a course offering and section for this study year first."));
  root.append(el("p", "muted small", "Select a class for details or cancellation. Select an empty cell to schedule a class."));
  if (!data.supports_session_types) root.append(el("p", "muted small",
    "Run backend/scripts/migrate-timetable.php to enable Lab and Tutorial types. Existing classes are shown as Lecture."));
  return data;
}

function buildWeekGrid(visible, refresh, addClass, readOnly) {
  const shownDays = days.slice(0, visible.some(r => r.day_of_week === "sunday") ? 7 :
    visible.some(r => r.day_of_week === "saturday") ? 6 : 5);
  const times = [...new Set([...baseTimes, ...visible.map(r => time(r.start_time))])].filter(Boolean).sort();
  const scroll = el("div", "week-scroll");
  const table = el("table", "week-table");
  const head = el("thead"), headings = el("tr");
  const corner = el("th", "", "Time"); corner.scope = "col"; headings.append(corner);
  for (const day of shownDays) { const th = el("th", "", label(day)); th.scope="col"; headings.append(th); }
  head.append(headings); table.append(head);
  const body = el("tbody");
  for (const slot of times) {
    const tr = el("tr"); const th = el("th", "week-time", slot); th.scope = "row"; tr.append(th);
    for (const day of shownDays) {
      const td = el("td", "week-cell");
      const entries = visible.filter(r => r.day_of_week === day && time(r.start_time) === slot);
      for (const row of entries) {
        const card = el(readOnly ? "div" : "button", "week-class");
        if (!readOnly) card.type = "button";
        card.title = `${row.title} · ${slot}–${time(row.end_time)}`;
        card.append(el("strong", "", row.code),
          el("span", "", `Year ${row.year_level ?? "—"} Sec ${row.section_name}`),
          el("span", "", `${row.room_code || row.room_name} · ${row.instructor_name || "Unassigned"}`),
          el("span", "", label(row.session_type || "lecture")));
        if (!readOnly) card.addEventListener("click", () => showDetails(row, refresh));
        td.append(card);
      }
      if (!readOnly) {
        const add = el("button", entries.length ? "week-add-inline" : "week-add-empty", entries.length ? "+ Add" : "+");
        add.type = "button"; add.setAttribute("aria-label", `Schedule class on ${label(day)} at ${slot}`);
        add.addEventListener("click", () => addClass(day, slot)); td.append(add);
      }
      tr.append(td);
    }
    body.append(tr);
  }
  table.append(body); scroll.append(table); return scroll;
}

export function renderReadOnlyTimetable(root, rows) {
  styles();
  root.append(buildWeekGrid(rows, null, null, true));
}

