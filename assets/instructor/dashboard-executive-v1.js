import {n as c,a as p,b as e,j as o,i as u,e as m} from "../ui-B9B2iJ8w.js";
import {i as g} from "../shell-VG5Lo5fR.js?v=9";
import {executiveHeader, executiveKpis} from "../dashboard-ui.js";
const {user:v} = await g("instructor", "dashboard", "Dashboard");
const n = document.getElementById("content");
n.append(c(4));
try {
  const s = await p.get("/api/instructor/overview");
  n.innerHTML = "";
  n.append(executiveHeader("Wachemo University · Teaching Console", `Welcome back, ${v?.full_name || "Instructor"}`, "Track your teaching, learning materials and student reviews.", [
    {label:"My offerings",href:"/instructor/offerings.html"}, {label:"Create assignment",href:"/instructor/assignments.html"}
  ]));
  n.append(executiveKpis([
    {label:"Offerings",value:s.stats?.offerings,sub:"Courses you teach",href:"/instructor/offerings.html",accent:"blue"},
    {label:"Students",value:s.stats?.students,sub:"Enrolled across offerings",href:"/instructor/offerings.html",accent:"navy"},
    {label:"Materials",value:s.stats?.materials,sub:"Published files",href:"/instructor/materials.html",accent:"cerulean"},
    {label:"Pending reviews",value:s.stats?.pending_reviews,sub:"Submissions to check",href:"/instructor/assignments.html",accent:"sky",warn:s.stats?.pending_reviews>0}
  ]));
  const l=e("div",{class:"grid grid-2"}),i=e("div",{class:"card"},[e("h3",{text:"⏰ Upcoming deadlines"})]);if(s.upcoming_deadlines.length){const t=e("ul",{class:"list-plain"});for(const a of s.upcoming_deadlines){const subAt=a.published_at||a.created_at;t.append(e("li",{class:"flex-between",style:"align-items:flex-start;gap:12px"},[e("span",{},[e("strong",{text:a.title}),e("span",{class:"muted small",text:` · ${a.code}`}),subAt?e("div",{class:"muted small",text:`Submitted: ${o(subAt,{withTime:!0})}`}):null]),e("span",{class:"small",style:"text-align:right;white-space:nowrap",text:`Due: ${o(a.deadline_at,{withTime:!0})}`})]))}i.append(t)}else i.append(e("p",{class:"muted",text:"No upcoming deadlines."}));l.append(i);const r=e("div",{class:"card"},[e("h3",{text:"✅ Recent reviews"})]);if(s.recent_reviews.length){const t=e("ul",{class:"list-plain"});for(const a of s.recent_reviews)t.append(e("li",{class:"flex-between"},[e("span",{},[e("strong",{text:a.full_name}),` · ${a.title}`]),e("span",{},[u(a.status),e("span",{class:"small muted",text:" "+o(a.updated_at,{short:!0})})])]));r.append(t)}else r.append(e("p",{class:"muted",text:"No reviews yet."}));l.append(r),n.append(l),n.append(e("div",{class:"card",style:"margin-top:16px"},[e("h3",{text:"⚡ Quick actions"}),e("div",{class:"flex",style:"flex-wrap:wrap;gap:10px"},[e("a",{class:"btn btn-secondary",href:"/instructor/materials.html",text:"Upload material"}),e("a",{class:"btn btn-secondary",href:"/instructor/assignments.html",text:"Create assignment"}),e("a",{class:"btn btn-secondary",href:"/instructor/offerings.html",text:"View my offerings"})])]))}catch(s){n.append(m(s.message,()=>window.location.reload()))}


