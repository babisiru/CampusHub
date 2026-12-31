import {a as api,b as el,c as escapeHtml,d as rawTable,f as field,r as formData,t as toast} from "../ui-B9B2iJ8w.js";
import {i as init,p as header} from "../shell-VG5Lo5fR.js?v=9";
await init("admin","departments","Departments");
const root=document.getElementById("content");
let colleges=[];
function table(columns, rows, options){
  return rawTable(columns.map(col=>({...col,render:row=>{
    const value=col.render?col.render(row):row[col.key];
    return value instanceof Node?value:escapeHtml(value);
  }})),rows,options);
}
function modal(title, body, submit) {
  const backdrop=el("div",{class:"modal-backdrop"}), box=el("div",{class:"modal"});
  const alert=el("p",{class:"alert",role:"alert"});
  const close=()=>backdrop.remove();
  const save=el("button",{class:"btn",text:"Save",onclick:async()=>{
    save.disabled=true;
    try { await submit(); close(); await load(); }
    catch(e){alert.textContent=e.message;alert.classList.add("show");}
    finally{save.disabled=false;}
  }});
  box.append(el("h3",{text:title}),body,alert,el("div",{class:"modal-actions"},[
    el("button",{class:"btn btn-secondary",text:"Cancel",onclick:close}),save]));
  backdrop.append(box); document.body.append(backdrop);
}
function departmentForm(existing=null) {
  if(!colleges.length){toast("Create a college first.","warning");return;}
  const body=el("div");
  body.append(field("College","college_id",{required:true,value:existing?.college_id||"",options:colleges.map(c=>({value:c.id,label:c.name}))}),
    field("Department name","name",{required:true,value:existing?.name||""}));
  const programs=el("div"), entries=[];
  function addProgram(){
    const row=el("div",{class:"card",style:"margin:10px 0;padding:12px"});
    const name=field("Program name","program_name",{required:true,placeholder:"e.g. BSc Computer Science"});
    const type=field("Program type","program_type",{options:["regular","extension","summer"].map(v=>({value:v,label:v}))});
    type.querySelector("select").value="regular";
    row.append(name,type);
    const entry={row,name,type}; entries.push(entry);
    row.append(el("button",{class:"btn btn-secondary btn-sm",text:"Remove",onclick:()=>{
      if(entries.length===1){toast("Keep at least one program.","warning");return;}
      entries.splice(entries.indexOf(entry),1);row.remove();
    }})); programs.append(row);
  }
  if(!existing){
    body.append(el("h4",{text:"Department programs"}),programs,
      el("button",{class:"btn btn-secondary",text:"＋ Add program",onclick:addProgram}));
    addProgram();
    body.append(field("Department code","code",{required:true,placeholder:"e.g. CSC"}));
  }
  modal(existing?"Edit department":"Create department and programs",body,async()=>{
    const data=formData(body); if(!data.ok) throw Error("Complete the required fields.");
    const payload={college_id:Number(data.data.college_id),name:data.data.name};
    if(existing) await api.patch("/api/admin/departments/"+existing.id,payload);
    else {
      payload.code=data.data.code;
      payload.programs=entries.map(e=>({name:e.name.querySelector("input").value,type:e.type.querySelector("select").value}));
      await api.post("/api/admin/departments",payload);
    }
    toast("Department saved.","success");
  });
}
function collegeForm(){
  const body=el("div");body.append(field("College name","name",{required:true}),field("Code","code",{required:true}));
  modal("Create college",body,async()=>{
    const d=formData(body);if(!d.ok)throw Error("Enter a college name.");
    await api.post("/api/admin/colleges",d.data);toast("College created.","success");
  });
}
async function assign(dept){
  try{
    const {items}=await api.get("/api/admin/staff",{query:{role:"instructor",status:"active",limit:100}});
    if(!items.length){toast("Create an instructor first.","warning");return;}
    const body=el("div");body.append(el("p",{text:"Assign an instructor to lead "+dept.name+". This replaces any current HOD."}),
      field("Instructor","user_id",{required:true,options:items.map(u=>({value:u.id,label:u.full_name+" ("+u.login_id+")"}))}));
    modal("Assign HOD",body,async()=>{
      const d=formData(body);if(!d.ok)throw Error("Select an instructor.");
      await api.post("/api/admin/hod-assignments",{department_id:dept.id,user_id:Number(d.data.user_id)});
      toast("HOD assigned.","success");
    });
  }catch(e){toast(e.message,"error");}
}
async function load(){
  try{
    const [d,c,p]=await Promise.all([api.get("/api/admin/departments"),api.get("/api/admin/colleges"),api.get("/api/admin/programs")]);
    colleges=c.items;
    root.replaceChildren(header("Colleges & Departments","Manage departments and their programs.",[
      el("button",{class:"btn btn-secondary",text:"＋ College",onclick:collegeForm}),
      el("button",{class:"btn",text:"＋ Department",onclick:()=>departmentForm()})]));
    const card=el("div",{class:"card"});card.append(el("h3",{text:"Departments"}));
    card.append(table([
      {key:"code",label:"Code"},{key:"name",label:"Department"},{key:"college_name",label:"College"},
      {key:"programs",label:"Programs",render:r=>p.items.filter(x=>String(x.department_id)===String(r.id)).map(x=>x.name).join(", ")||"—"},
      {key:"hod_name",label:"HOD",render:r=>r.hod_name||"Not assigned"},
      {key:"actions",label:"",render:r=>el("div",{class:"actions"},[
        el("button",{class:"btn btn-secondary btn-sm",text:"Edit",onclick:()=>departmentForm(r)}),
        el("button",{class:"btn btn-secondary btn-sm",text:"Assign HOD",onclick:()=>assign(r)})])}
    ],d.items,{emptyTitle:"No departments",emptySub:"Create a department with its programs."}));
    root.append(card);
    const collegeCard=el("div",{class:"card",style:"margin-top:16px"});collegeCard.append(el("h3",{text:"Colleges"}),
      table([{key:"code",label:"Code"},{key:"name",label:"College"}],colleges));root.append(collegeCard);
  }catch(e){root.replaceChildren(header("Departments","Manage departments."),el("p",{class:"alert show",text:e.message}));}
}
await load();
