import {a as api, t as toast, g as confirmDialog} from "./ui-B9B2iJ8w.js";
import {p as pageHeader} from "./shell-VG5Lo5fR.js?v=9";
import {eventKinds,kindForName,mountMonthCalendar,showCalendarItem} from "./month-calendar-v2.js";

function el(tag,cls,text) {
  const n=document.createElement(tag);if(cls)n.className=cls;if(text!=null)n.textContent=text;return n;
}
function localTime(value) {return value?String(value).slice(0,16).replace(" ","T"):"";}
export async function eventsPage(root,{role,manage=false}) {
  const endpoint=manage?`/api/${role}/events`:"/api/events";
  let categories=[],departments=[],mode="calendar",query="",kind="",status="";
  try{categories=(await api.get("/api/events/categories")).items;}catch{}
  if(role==="admin")try{departments=(await api.get("/api/admin/departments")).items;}catch{}
  const add=el("button","btn","New event");add.onclick=()=>editForm();
  root.append(pageHeader("Events","Browse campus events by date and type.",manage?[add]:[]));
  const controls=el("div","week-filters"), search=el("input");
  search.type="search";search.placeholder="Search events";search.setAttribute("aria-label","Search events");
  const type=el("select");type.setAttribute("aria-label","Filter event type");
  type.append(new Option("All types",""),...eventKinds.map(([k,l])=>new Option(l,k)),new Option("Other event","event"));
  const toggle=el("button","btn btn-secondary","List view");
  controls.append(search,type);
  const state=el("select");state.setAttribute("aria-label","Filter status");
  if(manage){state.append(new Option("All statuses",""),...["draft","published","cancelled","archived"].map(s=>new Option(s,s)));controls.append(state);}
  controls.append(toggle);root.append(controls);
  const calendarRoot=el("div"),list=el("div","month-event-list");list.hidden=true;root.append(calendarRoot,list);
  const shape=r=>({...r,starts_on:String(r.starts_at).slice(0,10),ends_on:String(r.ends_at).slice(0,10),
    display_kind:kindForName(r.category_name)});
  const filter=rows=>rows.map(shape).filter(r=>(!kind||r.display_kind===kind)&&(!status||r.status===status)&&
    (!query||[r.title,r.description,r.location,r.category_name].join(" ").toLowerCase().includes(query)));
  const calendar=mountMonthCalendar(calendarRoot,{
    loadItems:async(from,to)=>{
      const data=await api.get(endpoint,{query:{from:from+" 00:00:00",to:to+" 23:59:59"}});
      return filter(data.items||[]);
    },
    onSelect:item=>showCalendarItem(item,manage?editForm:null)
  });
  async function loadList() {
    list.replaceChildren(el("p","muted","Loading events…"));
    try {
      const data=await api.get(endpoint),rows=filter(data.items||[]);list.replaceChildren();
      if(!rows.length){list.append(el("p","muted","No matching events."));return;}
      for(const item of rows) {
        const card=el("article","card");
        card.append(el("h3","",item.title),el("p","muted small",
          [item.category_name||"Other event",item.starts_at,item.location,item.status].filter(Boolean).join(" · ")));
        if(item.description)card.append(el("p","",item.description));
        const actions=el("div","modal-actions");
        const view=el("button","btn btn-secondary btn-sm","Details");view.onclick=()=>showCalendarItem(item,manage?editForm:null);actions.append(view);
        if(manage){
          const edit=el("button","btn btn-secondary btn-sm","Edit");edit.onclick=()=>editForm(item);actions.append(edit);
          const transitions=item.status==="draft"?[["published","Publish"]]:
            item.status==="published"?[["cancelled","Cancel"],["archived","Archive"]]:[["published","Re-publish"]];
          for(const [to,label] of transitions){
            const b=el("button","btn btn-secondary btn-sm",label);
            b.onclick=async()=>{
              if(!await confirmDialog(`${label} this event?`))return;
              try{await api.patch(`${endpoint}/${item.id}`,{status:to});toast("Event updated.","success");refresh();}
              catch(e){toast(e.message,"error");}
            };actions.append(b);
          }
        }
        card.append(actions);list.append(card);
      }
    }catch(e){list.replaceChildren(el("p","muted",e.message));}
  }
  function refresh(){calendar.refresh();if(mode==="list")loadList();}
  toggle.onclick=()=>{
    mode=mode==="calendar"?"list":"calendar";calendarRoot.hidden=mode!=="calendar";list.hidden=mode!=="list";
    toggle.textContent=mode==="calendar"?"List view":"Calendar view";refresh();
  };
  search.oninput=()=>{query=search.value.trim().toLowerCase();refresh();};
  type.onchange=()=>{kind=type.value;refresh();};
  state.onchange=()=>{status=state.value;refresh();};

  function editForm(item=null) {
    const dialog=el("dialog","month-dialog"),form=el("form","month-form");
    form.append(el("h3","",item?"Edit event":"New event"));
    function field(label,name,type,value,options=null,required=false) {
      const wrap=el("label","month-field"),input=el(options?"select":type==="textarea"?"textarea":"input");
      input.name=name;input.required=required;
      if(options)for(const [k,v] of options)input.append(new Option(v,String(k)));
      else if(type!=="textarea")input.type=type;
      input.value=value??"";wrap.append(el("span","",label),input);form.append(wrap);return input;
    }
    field("Title","title","text",item?.title,null,true);
    field("Description","description","textarea",item?.description);
    const canonical=Object.fromEntries(eventKinds.map(([k,l])=>[l.toLowerCase(),k]));
    const custom=categories.filter(c=>!canonical[String(c.name).toLowerCase()]);
    const exact=item&&eventKinds.find(([k,l])=>l.toLowerCase()===String(item.category_name).toLowerCase());
    const kindValue=exact?`kind:${exact[0]}`:item?.category_id?`category:${item.category_id}`:"";
    field("Event type","type_choice","",kindValue,[["","Select type"],...eventKinds.map(([k,l])=>[`kind:${k}`,l]),
      ...custom.map(c=>[`category:${c.id}`,c.name])],true);
    field("Location","location","text",item?.location);
    field("Starts","starts_at","datetime-local",localTime(item?.starts_at),null,true);
    field("Ends","ends_at","datetime-local",localTime(item?.ends_at),null,true);
    if(!item&&role==="admin"){
      const audience=field("Audience","audience","", "university",[["university","University-wide"],["department","Department"],["public","Public"]]);
      const dept=field("Department","department_id","", "",[["","Select department"],...departments.map(d=>[d.id,d.name])]);
      const update=()=>{dept.parentElement.hidden=audience.value!=="department";dept.required=audience.value==="department";};
      audience.onchange=update;update();
    }
    if(!item&&role==="hod")field("Audience","audience","","department",[["department","My department"],["public","Public — show on Home page"]]);
    field("Status","status","",item?.status||"published",["published","draft","cancelled","archived"].map(s=>[s,s]));
    const error=el("p","month-error");error.setAttribute("role","alert");
    const actions=el("div","modal-actions"),cancel=el("button","btn btn-secondary","Cancel"),save=el("button","btn",item?"Save":"Create event");
    cancel.type="button";cancel.onclick=()=>dialog.close();save.type="submit";actions.append(cancel,save);
    form.append(error,actions);dialog.append(form);document.body.append(dialog);
    dialog.addEventListener("close",()=>dialog.remove(),{once:true});
    form.onsubmit=async e=>{
      e.preventDefault();save.disabled=true;
      const data=Object.fromEntries(new FormData(form)),choice=data.type_choice;delete data.type_choice;
      if(choice.startsWith("kind:"))data.event_kind=choice.slice(5);
      else if(choice.startsWith("category:"))data.category_id=Number(choice.slice(9));
      if(data.audience!=="department")delete data.department_id;
      for(const key of ["starts_at","ends_at"])data[key]=data[key].replace("T"," ");
      try{if(item)await api.patch(`${endpoint}/${item.id}`,data);else await api.post(endpoint,data);
        dialog.close();toast(item?"Event updated.":"Event created.","success");refresh();}
      catch(err){error.textContent=err.message;save.disabled=false;}
    };
    dialog.showModal();
  }
}
