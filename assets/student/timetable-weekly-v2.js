import {a as api, l as loading, h as empty, e as errorBox} from "../ui-B9B2iJ8w.js";
import {i as initShell, p as pageHeader} from "../shell-VG5Lo5fR.js?v=9";
import {renderReadOnlyTimetable} from "../weekly-timetable.js";

await initShell("student", "timetable", "Timetable");
const root = document.getElementById("content");
let selected = null;
async function load() {
  root.replaceChildren(pageHeader("Timetable", "Weekly class schedule for your section."), loading());
  try {
    const {items} = await api.get("/api/student/timetable");
    root.replaceChildren(pageHeader("Timetable", "Weekly class schedule for your section."));
    if (!items.length) {
      root.append(empty("No classes scheduled", "Your timetable appears when the HOD schedules your registered classes."));
      return;
    }
    const terms = [...new Map(items.map(r => [String(r.semester_id), r])).values()]
      .sort((a,b) => Number(a.term_order) - Number(b.term_order));
    const now = new Date();
    const today = [now.getFullYear(), String(now.getMonth()+1).padStart(2,"0"),
      String(now.getDate()).padStart(2,"0")].join("-");
    if (!terms.some(t => String(t.semester_id) === selected)) {
      const current = terms.find(t => t.semester_start <= today && t.semester_end >= today) || terms[0];
      selected = String(current.semester_id);
    }
    function draw() {
      root.replaceChildren(pageHeader("Timetable", "Weekly class schedule for your section."));
      const label = document.createElement("label"); label.className = "week-filter";
      const caption = document.createElement("span"); caption.textContent = "Semester";
      const select = document.createElement("select");
      for (const term of terms) select.append(new Option(term.semester_name, String(term.semester_id)));
      select.value = selected;
      select.addEventListener("change", () => { selected = select.value; draw(); });
      label.append(caption, select); root.append(label);
      renderReadOnlyTimetable(root, items.filter(r => String(r.semester_id) === selected));
    }
    draw();
  } catch (e) { root.append(errorBox(e.message, load)); }
}
await load();
