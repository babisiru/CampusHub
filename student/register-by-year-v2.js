import {a as api, b as el, l as skeleton, h as empty, d as table, g as confirmDialog,
  t as toast, j as formatDate, s as badge, e as errorBox} from "../ui-B9B2iJ8w.js";
import {i as initShell, p as pageHeader} from "../shell-VG5Lo5fR.js?v=9";

function formatStudyYear(n) {
  const num = Number(n);
  if (!num) return "Study year unavailable";
  const mod100 = num % 100;
  const suffix = mod100 >= 11 && mod100 <= 13 ? "th"
    : num % 10 === 1 ? "st"
    : num % 10 === 2 ? "nd"
    : num % 10 === 3 ? "rd" : "th";
  return `${num}${suffix} Year`;
}

await initShell("student", "register", "Course Registration");
const root = document.getElementById("content");
async function load() {
  root.innerHTML = "";
  root.append(pageHeader("Course Registration", "Register for courses in your study year."), skeleton());
  try {
    const data = await api.get("/api/student/registration-catalog");
    root.innerHTML = "";
    root.append(pageHeader("Course Registration", "Register for courses in your study year."));
    const info = el("div", {class:"card", style:"margin-bottom:16px"}, [
      el("strong", {text: formatStudyYear(data.study_year_level)})
    ]);
    root.append(info);
    if (!data.study_year_level) {
      root.append(empty("Study year needed", "Ask your HOD to update your study year in the student roster."));
      return;
    }
    if (!data.placement_available) {
      root.append(empty("Placement needed", "Ask your HOD to place you in a section for the current academic year."));
      return;
    }
    const window = data.window;
    root.append(el("div", {class:`alert ${data.window_open ? "info" : "warning"} show`, role:"status", text:
      data.window_open && window ? `A registration window is open until ${formatDate(window.registration_closes_at, {withTime:true})} (${window.name}).` :
      "No registration window is currently open."}));
    if (!data.items.length) {
      root.append(empty("No matching courses", "No open offerings match your study year, department and section. Contact your HOD if courses are missing."));
      return;
    }
    root.append(table([
      {key:"code",label:"Code"}, {key:"title",label:"Course"}, {key:"credits",label:"Cr."},
      {key:"semester_name",label:"Semester"},
      {key:"capacity_left",label:"Seats",render:r => r.capacity_left === null ? "Open" : String(r.capacity_left)},
      {key:"state",label:"Your state",render:r => r.my_registration_id ? badge("active") :
        r.my_previous_status === "removed" ? "Removed by staff" : r.my_previous_status === "dropped" ? "Dropped before" : "—"},
      {key:"actions",label:"",render:r => {
        const button = el("button", {class:"btn btn-secondary btn-sm", type:"button",
          text:r.my_registration_id ? "Drop" : "Register",
          disabled:!r.registration_open || (!r.my_registration_id &&
            (r.my_previous_status === "removed" || r.capacity_left === 0))});
        button.addEventListener("click", async () => {
          const dropping = !!r.my_registration_id;
          if (!await confirmDialog(`${dropping ? "Drop" : "Register for"} ${r.code} — ${r.title}?`)) return;
          button.disabled = true;
          try {
            if (dropping) await api.post(`/api/student/registrations/${r.my_registration_id}/drop`, {});
            else await api.post("/api/student/registrations", {offering_id:r.id});
            toast(dropping ? "Course dropped." : "Course registered.", "success"); load();
          } catch (e) { toast(e.message, "error"); button.disabled = false; }
        });
        return button;
      }}
    ], data.items));
    root.append(el("p", {class:"muted small", text:"Registration also checks the window, capacity and timetable."}));
  } catch (e) { root.append(errorBox(e.message, load)); }
}
await load();
