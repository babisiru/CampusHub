import {editStudyYear} from "../study-year-editor.js";
﻿import{e as x,a as b,b as t,d as k,c as u,s as f,p as I,j as L,o as g,g as C,m as D,t as v,f as T,r as $}from"../ui-B9B2iJ8w.js";import{i as U,p as R}from"../shell-VG5Lo5fR.js?v=9";const{user:V}=await U("hod","students","Students"),o=document.getElementById("content");let m="students",p="",d=1;async function i(){try{m==="students"?await A():await E()}catch(n){o.innerHTML="",o.append(y()),o.append(x(n.message,i))}}function y(){const n=t("div",{class:"tabs",style:"margin-top:14px"});for(const[e,s]of[["students","Students"],["official","Official list"]])n.append(t("button",{class:"tab"+(m===e?" active":""),text:s,onclick:()=>{m=e,d=1,i()}}));return t("div",{},[R("Students","Your department roster, official list and placement.",m==="official"?[t("button",{class:"btn",text:"⬆ Import CSV",onclick:q}),t("button",{class:"btn btn-secondary",text:"Template",onclick:O})]:[]),n])}
async function A() {
  const first = await b.get('/api/hod/students', {query:{q:p, page:1, limit:100}});
  const pages = Math.ceil(first.pagination.total / 100);
  const items = [...first.items];
  for (let start = 2; start <= pages; start += 5) {
    const batch = await Promise.all(Array.from({length:Math.min(5, pages-start+1)}, (_,i) =>
      b.get('/api/hod/students', {query:{q:p, page:start+i, limit:100}})));
    for (const result of batch) items.push(...result.items);
  }
  o.replaceChildren(y());
  const toolbar = t('div', {class:'toolbar'});
  const search = t('input', {type:'search', placeholder:'Search name or ID…', value:p, class:'grow'});
  const run = () => { p = search.value.trim(); d = 1; i(); };
  search.addEventListener('keydown', e => { if (e.key === 'Enter') run(); });
  toolbar.append(search, t('button', {class:'btn btn-secondary', text:'Search', onclick:run}));
  o.append(toolbar);
  if (!items.length) { o.append(t('p', {class:'muted', text:'No students found.'})); return; }
  const years = new Map();
  for (const student of items) {
    const year = student.study_year || 'Year not set';
    const section = student.section_name || 'Unplaced';
    if (!years.has(year)) years.set(year, new Map());
    const sections = years.get(year);
    if (!sections.has(section)) sections.set(section, []);
    sections.get(section).push(student);
  }
  const sort = (a,b) => a.localeCompare(b, undefined, {numeric:true});
  for (const [year, sections] of [...years].sort(([a],[b]) => a === 'Year not set' ? 1 : b === 'Year not set' ? -1 : sort(a,b))) {
    const section = t('section', {class:'academic-group'});
    const total = [...sections.values()].reduce((n, rows) => n + rows.length, 0);
    section.append(t('h2', {text:year + ' · ' + total + ' students'}));
    for (const [name, rows] of [...sections].sort(([a],[b]) => sort(a,b))) {
      const group = t('div', {class:'academic-subgroup'});
      group.append(t('h3', {text:'Section ' + name + ' · ' + rows.length + ' students'}));
      group.append(k([
        {key:'login_id', label:'Student ID', render:a=>'<span class="mono">' + u(a.login_id) + '</span>'},
        {key:'full_name', label:'Name'}, {key:'placement_status', label:'Placement', render:a=>a.placement_status ? f(a.placement_status) : '—'},
        {key:'status', label:'Account', render:a=>f(a.status)}, {key:'phone', label:'Phone'},
        {key:'actions', label:'', render:a=>t('div', {class:'actions'}, [
          t('button', {class:'btn btn-secondary btn-sm', text:'Study year', onclick:()=>editStudyYear(a,i)}),
          t('button', {class:'btn btn-secondary btn-sm', text:'Reset password', onclick:()=>_(a)})
        ])}
      ], rows));
      section.append(group);
    }
    o.append(section);
  }
}
async function E(){const n=await b.get("/api/hod/official-list");o.innerHTML="",o.append(y()),o.append(t("p",{class:"muted small",text:"Students can only register with an ID that appears here, in the matching department."})),o.append(k([{key:"student_id",label:"Student ID",render:e=>`<span class="mono">${u(e.student_id)}</span>`},{key:"full_name",label:"Full name"},{key:"year",label:"Year",render:e=>u(e.year||"—")},{key:"section",label:"Section",render:e=>u(e.section||"—")},{key:"account",label:"Account",render:e=>e.account_id?f(e.account_status):'<span class="badge">not registered yet</span>'},{key:"uploaded_at",label:"List updated",render:e=>L(e.uploaded_at,{short:!0})},{key:"actions",label:"",render:e=>e.account_id?t("button",{class:"btn btn-secondary btn-sm",text:"Reset to owner",title:"Issue a temporary password so the real owner can take over (audited)",onclick:()=>_(e)}):null}],n.items,{emptyTitle:"Official list is empty",emptySub:"Import a CSV of Student ID, Full name, Year, Section to get started."}))}const _=g(async n=>{const e=n.student_id||n.login_id;if(await C(`Reset the account ${e} to its real owner? A temporary password will be issued and the action is audited.`,{confirmLabel:"Reset & issue temp password"}))try{const a=await b.post("/api/hod/official-list/reset-owner",{student_id:e});await D({title:"Temporary password issued",body:t("div",{},[t("p",{text:"Give this temporary password to the account owner. They must change it at next login."}),t("div",{class:"code-block",text:`Login ID: ${a.login_id}
Temporary password: ${a.temporary_password}`})]),actions:[{label:"I have copied it",value:!0,variant:"btn"}]}),i()}catch(a){v(a.message,"error",5200)}});function O(){const n=`student_id,full_name,year,section
WCU26A001,Example Student,1st Year,A
`,e=new Blob([n],{type:"text/csv"}),s=document.createElement("a");s.href=URL.createObjectURL(e),s.download="official_list_template.csv",s.click(),URL.revokeObjectURL(s.href)}function q(){const n=t("div");n.append(t("p",{class:"muted small",text:"Upload a CSV (Student ID, Full name, Year, Section) or paste rows — one per line: WCU26A001, Jane Doe, 1st Year, A"}),t("div",{class:"field"},[t("label",{text:"CSV file"}),t("input",{type:"file",name:"file",accept:".csv,.txt"})]),T("…or paste rows","content",{type:"textarea",placeholder:`WCU26A001, Jane Doe, 1st Year, A
WCU26A002, John Smith, 1st Year, B`}),t("div",{class:"alert",id:"import-alert"}));const e=t("div",{class:"modal-backdrop"}),s=t("div",{class:"modal"});e.append(s);const a=()=>e.remove();e.addEventListener("click",r=>{r.target===e&&a()});const S=g(async()=>{const r=$(n),c=new FormData,h=n.querySelector('input[name="file"]');if(h?.files?.[0]&&c.append("file",h.files[0]),r.data.content?.trim()&&c.append("content",r.data.content),!c.get("file")&&!c.get("content")){const l=n.querySelector("#import-alert");l.textContent="Choose a file or paste rows first.",l.classList.add("show");return}try{const l=await b.post("/api/hod/official-list/import",c);v(`Imported ${l.imported} rows${l.skipped?` · ${l.skipped} skipped`:""}`,"success"),a(),i()}catch(l){const w=n.querySelector("#import-alert");w.textContent=l.message,w.classList.add("show")}});s.append(t("h3",{text:"Import official student list"}),n,t("div",{class:"modal-actions"},[t("button",{class:"btn btn-secondary",text:"Cancel",onclick:a}),t("button",{class:"btn",text:"Import",onclick:S})])),document.body.append(e)}i();

