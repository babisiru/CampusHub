import {a as api, p as modal, t as toast, g as confirmDialog, h as empty} from "./ui-B9B2iJ8w.js";
import {p as pageHeader} from "./shell-VG5Lo5fR.js?v=9";
import {mountMonthCalendar, showCalendarItem} from "./month-calendar-v2.js";

function el(tag, cls, text) {
  const n=document.createElement(tag); if(cls)n.className=cls; if(text!=null)n.textContent=text; return n;
}
export async function calendarPage(root, {role,manage=false}) {
  const endpoint=role==="admin" ? "/api/admin/calendar" : "/api/hod/calendar";
  const actions=[];
  if(manage) {
    const add=el("button","btn","Add entry"); add.onclick=()=>entryForm(); actions.push(add);
  }
  root.append(pageHeader("Academic Calendar","Browse exams, deadlines and campus events by month.",actions));
  const calendarRoot=el("div"); root.append(calendarRoot);
  const calendar=mountMonthCalendar(calendarRoot,{
    loadItems:async(from,to)=>(await api.get("/api/calendar",{query:{from,to}})).items,
    onSelect:item=>showCalendarItem(item)
  });
  let management;
  if(manage) {
    const toggle=el("button","btn btn-secondary","Manage calendar entries");
    management=el("div"); management.hidden=true;
    toggle.onclick=()=>{management.hidden=!management.hidden;toggle.textContent=management.hidden?"Manage calendar entries":"Hide entries";if(!management.hidden)loadEntries();};
    root.append(toggle,management);
  }
  async function loadEntries() {
    if(!management)return;
    management.replaceChildren(el("p","muted","Loading entries…"));
    try {
      const {items}=await api.get(endpoint); management.replaceChildren();
      if(!items.length){management.append(empty("No calendar entries","Add an entry to get started."));return;}
      for(const item of items) {
        const row=el("div","card",null);row.append(el("strong","",item.title),el("p","muted small",
          [item.event_type,item.starts_on,item.ends_on].filter(Boolean).join(" · ")));
        const del=el("button","btn btn-danger btn-sm","Delete");
        del.onclick=async()=>{
          if(!await confirmDialog("Delete this calendar entry?",{danger:true,confirmLabel:"Delete"}))return;
          try{await api.del(`${endpoint}/${item.id}`);toast("Entry deleted.","success");loadEntries();calendar.refresh();}
          catch(e){toast(e.message,"error");}
        };
        row.append(del);management.append(row);
      }
    }catch(e){management.replaceChildren(el("p","muted",e.message));}
  }
  async function entryForm() {
    let years=[],terms=[];
    try { const [a,b]=await Promise.all([api.get("/api/admin/academic-years"),api.get("/api/admin/semesters")]);years=a.items;terms=b.items; }
    catch(e){toast(e.message,"error");return;}
    const dialog=el("dialog","month-dialog"), form=el("form","month-form");
    form.append(el("h3","","Add calendar entry"));
    function field(label,name,type="text",options=null,required=false) {
      const wrap=el("label","month-field"), input=el(options?"select":"input");
      input.name=name;input.required=required;if(!options)input.type=type;
      else for(const [value,text] of options)input.append(new Option(text,String(value)));
      wrap.append(el("span","",label),input);form.append(wrap);return input;
    }
    field("Academic year","academic_year_id","",years.map(y=>[y.id,y.name]),true);
    field("Semester (optional)","semester_id","",[["","None"],...terms.map(t=>[t.id,[t.year_name,t.name].filter(Boolean).join(" · ")])]);
    field("Title","title","text",null,true);
    field("Type","event_type","",[["registration_window","Registration window"],["deadline","Deadline"],
      ["exam","Exam period"],["holiday","Holiday"],["event","Event"],["other","Other"]],true);
    field("Starts on","starts_on","date",null,true);field("Ends on (optional)","ends_on","date");
    field("Notes","notes");
    const error=el("p","month-error");error.setAttribute("role","alert");
    const controls=el("div","modal-actions"), close=el("button","btn btn-secondary","Cancel"), save=el("button","btn","Add entry");
    close.type="button";close.onclick=()=>dialog.close();save.type="submit";
    controls.append(close,save);form.append(error,controls);dialog.append(form);document.body.append(dialog);
    dialog.addEventListener("close",()=>dialog.remove(),{once:true});
    form.onsubmit=async e=>{
      e.preventDefault();save.disabled=true;
      const data=Object.fromEntries(new FormData(form));
      for(const key of ["semester_id","ends_on","notes"])if(!data[key])delete data[key];
      try{await api.post(endpoint,data);dialog.close();toast("Calendar entry added.","success");calendar.refresh();if(!management?.hidden)loadEntries();}
      catch(err){error.textContent=err.message;save.disabled=false;}
    };
    dialog.showModal();
  }
}
