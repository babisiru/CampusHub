import {n as i,a as d,b as t,j as p,e as u} from "../ui-B9B2iJ8w.js";
import {i as b} from "../shell-VG5Lo5fR.js?v=9";
import {executiveHeader, executiveKpis} from "../dashboard-ui.js";
const {user:v} = await b("hod", "dashboard", "Dashboard");
const a = document.getElementById("content");
a.append(i(4));
try {
  const e = await d.get("/api/hod/overview");
  const s = e.stats || {};
  a.innerHTML = "";
  a.append(executiveHeader("Wachemo University · Department Console", `Welcome back, ${v?.full_name || "Head of Department"}`, "Monitor your department, academic operations and requests.", [
    {label:"Manage offerings",href:"/hod/courses.html"}, {label:"Build timetable",href:"/hod/schedules.html"}
  ]));
  a.append(executiveKpis([
    {label:"Students",value:s.students,sub:`${s.official_list ?? 0} on official list`,href:"/hod/students.html",accent:"blue"},
    {label:"Instructors",value:s.instructors,sub:"Teaching staff",href:"/hod/academics.html",accent:"navy"},
    {label:"Active offerings",value:s.offerings,sub:`${s.active_registrations ?? 0} registrations`,href:"/hod/courses.html",accent:"cerulean"},
    {label:"Schedule conflicts",value:s.schedule_conflicts,sub:"Overlapping schedules",href:"/hod/schedules.html",accent:"sky",warn:s.schedule_conflicts>0},
    {label:"Pending approvals",value:s.pending_approvals,sub:"Requests to review",href:"/hod/approvals.html",accent:"blue",warn:s.pending_approvals>0},
    {label:"Open reports",value:s.open_reports,sub:"Discussion reports in scope",href:"/hod/discussions.html",accent:"navy",warn:s.open_reports>0},
    {label:"Active clubs",value:s.active_clubs,sub:"In your department",href:"/hod/clubs.html",accent:"cerulean"},
    {label:"Published projects",value:s.published_projects,sub:"Student showcase",href:"/hod/projects.html",accent:"sky"}
  ]));
  const n=t("div",{class:"grid grid-2"}),l=t("div",{class:"card"},[t("h3",{text:"⚠️ Schedule conflicts"})]);e.conflicts.length?l.append(t("p",{class:"muted small",text:`${e.conflicts.length} overlapping schedule pairs detected. Open Schedules & Rooms to fix them.`}),t("a",{class:"btn btn-secondary btn-sm",href:"/hod/schedules.html",text:"Open schedules →"})):l.append(t("p",{class:"muted",text:"No conflicts — your timetable is clean ✅"})),n.append(l);const c=t("div",{class:"card"},[t("h3",{text:"🧾 Recent department activity"})]);if(e.recent_activity.length){const s=t("ul",{class:"list-plain"});for(const o of e.recent_activity)s.append(t("li",{class:"flex-between"},[t("span",{},[t("strong",{text:o.action}),t("span",{class:"muted small",text:` · ${o.entity}`})]),t("span",{class:"t-when",text:p(o.created_at,{short:!0})})]));c.append(s)}else c.append(t("p",{class:"muted",text:"No activity recorded yet."}));n.append(c),a.append(n),a.append(t("div",{class:"card",style:"margin-top:16px"},[t("h3",{text:"⚡ Quick actions"}),t("div",{class:"flex",style:"flex-wrap:wrap;gap:10px"},[t("a",{class:"btn btn-secondary",href:"/hod/students.html",text:"Import official list"}),t("a",{class:"btn btn-secondary",href:"/hod/academics.html",text:"Place students"}),t("a",{class:"btn btn-secondary",href:"/hod/courses.html",text:"Manage offerings"}),t("a",{class:"btn btn-secondary",href:"/hod/schedules.html",text:"Build timetable"}),t("a",{class:"btn btn-secondary",href:"/hod/announcements.html",text:"Post announcement"})])]))}catch(e){a.append(u(e.message,()=>window.location.reload()))}


