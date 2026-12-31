import{a as api,b as el,e as errBox,t as toast,l as skeleton}from"../ui-B9B2iJ8w.js";
import{i as initShell,p as pageHead}from"../shell-VG5Lo5fR.js?v=9";

await initShell("admin","home","Home Page Manager");
const root=document.getElementById("content");
let state=null,tab="hero",dirty=false,saving=false;

async function load(){
  root.innerHTML="";
  root.append(skeleton(4));
  try{
    state=await api.get("/api/admin/home-content");
    dirty=false;
    render();
  }catch(e){
    root.innerHTML="";
    root.append(errBox(e.message,load));
  }
}

function markDirty(){
  dirty=true;
  const b=document.getElementById("hm-dirty-badge");
  if(b) b.style.display="inline-flex";
}

async function save(){
  if(saving) return;
  saving=true;
  const btn=document.getElementById("hm-save-btn");
  if(btn){btn.disabled=true;btn.textContent="Saving…";}
  try{
    const res=await api.put("/api/admin/home-content",state);
    state=res.content||state;
    dirty=false;
    toast("Home page changes published.","success");
    render();
  }catch(e){
    toast(e.message,"error",5000);
    if(btn){btn.disabled=false;btn.textContent="Save changes";}
  }finally{
    saving=false;
  }
}

function fieldInput(label,value,onInput,{type="text",placeholder="",rows=3}={}){
  const inp=type==="textarea"
    ? el("textarea",{placeholder,rows})
    : el("input",{type,value:value??"",placeholder});
  if(type==="textarea") inp.value=value??"";
  inp.addEventListener("input",()=>{onInput(inp.value);markDirty();});
  return el("div",{class:"field",style:"margin-bottom:12px"},[el("label",{text:label}),inp]);
}

function render(){
  root.innerHTML="";

  const dirtyBadge=el("span",{
    id:"hm-dirty-badge",
    class:"badge badge-amber",
    text:"Unsaved changes",
    style:dirty?"display:inline-flex;align-items:center":"display:none"
  });
  const saveBtn=el("button",{id:"hm-save-btn",class:"btn",text:"Save changes",onclick:save});
  const previewBtn=el("a",{class:"btn btn-secondary",href:"/",target:"_blank",text:"Preview Home"});

  root.append(pageHead(
    "Home Page Manager",
    "Manage hero slides, images, text, section order, contact details, and footer copy.",
    [dirtyBadge,previewBtn,saveBtn]
  ));

  const tabs=el("div",{class:"tabs",style:"margin-bottom:20px"});
  for(const [k,lbl] of [
    ["hero",`Hero Slides (${(state.hero_slides||[]).length})`],
    ["sections",`Layout & Sections (${(state.sections||[]).length})`],
    ["page","About, Brand & Features"],
    ["contact","Contact & Footer"]
  ]){
    tabs.append(el("button",{
      class:"tab"+(tab===k?" active":""),
      text:lbl,
      onclick:()=>{tab=k;render();}
    }));
  }
  root.append(tabs);

  if(tab==="hero") renderHero();
  else if(tab==="sections") renderSections();
  else if(tab==="page") renderPageContent();
  else renderContact();
}

function renderHero(){
  const wrap=el("div");
  wrap.append(el("div",{class:"flex-between",style:"margin-bottom:16px"},[
    el("p",{class:"muted small",style:"margin:0",text:"Each slide transitions smoothly every 3 seconds with its background image and text."}),
    el("button",{class:"btn btn-secondary btn-sm",text:"+ Add slide",onclick:()=>{
      state.hero_slides.push({
        title:"New Slide",
        subtitle:"Describe this feature or announcement for visitors.",
        image:"/assets/hero-1.jpg",
        primary_label:"Sign in",
        primary_href:"/login.html",
        secondary_label:"",
        secondary_href:""
      });
      markDirty();
      render();
    }})
  ]));

  if(!state.hero_slides.length){
    wrap.append(el("div",{class:"card",style:"text-align:center;padding:36px"},[
      el("p",{class:"muted",text:"No hero slides yet. Click '+ Add slide' to create one."})
    ]));
    root.append(wrap);
    return;
  }

  state.hero_slides.forEach((s,idx)=>{
    const fileInp=el("input",{type:"file",accept:"image/jpeg,image/png,image/webp",class:"hm-file-input"});
    const previewImg=el("img",{
      src:s.image||"/assets/hero-1.jpg",
      alt:`Slide ${idx+1} preview`,
      class:"hm-slide-preview"
    });
    const urlWrap=fieldInput("Image URL",s.image,v=>{s.image=v;previewImg.src=v||"/assets/hero-1.jpg";},{placeholder:"/assets/hero-1.jpg"});

    fileInp.addEventListener("change",async()=>{
      const f=fileInp.files?.[0];
      if(!f) return;
      const fd=new FormData();
      fd.append("image",f);
      try{
        const res=await api.post("/api/admin/home-content/upload",fd);
        s.image=res.url;
        markDirty();
        toast("Image uploaded. Click Save changes to publish.","success");
        render();
      }catch(e){
        toast(e.message,"error",5000);
      }
    });

    const card=el("div",{class:"card hm-card"},[
      el("div",{class:"hm-card-head"},[
        el("div",{class:"flex",style:"gap:10px;align-items:center"},[
          el("span",{class:"hm-index",text:String(idx+1)}),
          el("h3",{text:s.title||`Slide ${idx+1}`,style:"margin:0"})
        ]),
        el("div",{class:"flex",style:"gap:6px"},[
          el("button",{class:"btn btn-secondary btn-sm",text:"Move up",disabled:idx===0,onclick:()=>{
            [state.hero_slides[idx-1],state.hero_slides[idx]]=[state.hero_slides[idx],state.hero_slides[idx-1]];
            markDirty();render();
          }}),
          el("button",{class:"btn btn-secondary btn-sm",text:"Move down",disabled:idx===state.hero_slides.length-1,onclick:()=>{
            [state.hero_slides[idx+1],state.hero_slides[idx]]=[state.hero_slides[idx],state.hero_slides[idx+1]];
            markDirty();render();
          }}),
          el("button",{class:"btn btn-danger btn-sm",text:"Remove",onclick:()=>{
            state.hero_slides.splice(idx,1);
            markDirty();render();
          }})
        ])
      ]),
      el("div",{class:"hm-grid-hero"},[
        el("div",{},[
          fieldInput("Headline",s.title,v=>{s.title=v;}),
          fieldInput("Subtitle",s.subtitle,v=>{s.subtitle=v;},{type:"textarea",rows:3}),
          el("div",{class:"grid grid-2",style:"gap:12px"},[
            fieldInput("Primary button text",s.primary_label,v=>{s.primary_label=v;}),
            fieldInput("Primary button link",s.primary_href,v=>{s.primary_href=v;}),
          ]),
          el("div",{class:"grid grid-2",style:"gap:12px"},[
            fieldInput("Secondary button text",s.secondary_label,v=>{s.secondary_label=v;}),
            fieldInput("Secondary button link",s.secondary_href,v=>{s.secondary_href=v;}),
          ]),
        ]),
        el("div",{class:"hm-media-col"},[
          el("div",{class:"hm-preview-frame"},[previewImg]),
          urlWrap,
          el("div",{class:"field",style:"margin-bottom:0"},[
            el("label",{text:"Upload background image (JPG, PNG, WEBP · max 7 MB)"}),
            fileInp
          ])
        ])
      ])
    ]);
    wrap.append(card);
  });
  root.append(wrap);
}

function renderSections(){
  const wrap=el("div");
  wrap.append(el("p",{class:"muted small",style:"margin:0 0 16px",text:"Reorder sections, toggle visibility on the Home page, and edit headings and subtitles."}));

  state.sections.forEach((sec,idx)=>{
    const chk=el("input",{type:"checkbox",class:"hm-check"});
    chk.checked=sec.visible!==false;
    chk.addEventListener("change",()=>{sec.visible=chk.checked;markDirty();render();});

    const card=el("div",{class:"card hm-card"+(sec.visible===false?" hm-hidden-sec":"")},[
      el("div",{class:"hm-card-head"},[
        el("label",{class:"flex",style:"gap:10px;align-items:center;cursor:pointer;margin:0"},[
          chk,
          el("span",{class:"hm-index",text:String(idx+1)}),
          el("h3",{text:sec.label||sec.id,style:"margin:0"}),
          el("span",{class:"badge "+(sec.visible===false?"":"badge-blue"),text:sec.visible===false?"Hidden":"Visible"})
        ]),
        el("div",{class:"flex",style:"gap:6px"},[
          el("button",{class:"btn btn-secondary btn-sm",text:"Move up",disabled:idx===0,onclick:()=>{
            [state.sections[idx-1],state.sections[idx]]=[state.sections[idx],state.sections[idx-1]];
            markDirty();render();
          }}),
          el("button",{class:"btn btn-secondary btn-sm",text:"Move down",disabled:idx===state.sections.length-1,onclick:()=>{
            [state.sections[idx+1],state.sections[idx]]=[state.sections[idx],state.sections[idx+1]];
            markDirty();render();
          }})
        ])
      ]),
      el("div",{class:"grid grid-2",style:"gap:14px"},[
        fieldInput("Section heading",sec.title,v=>{sec.title=v;}),
        fieldInput("Section subtitle",sec.subtitle,v=>{sec.subtitle=v;}),
      ])
    ]);
    wrap.append(card);
  });
  root.append(wrap);
}

function renderPageContent(){
  const br=state.brand||(state.brand={title:"CampusHub",subtitle:"Wachemo University"});
  const about=Array.isArray(state.about_cards)?state.about_cards:(state.about_cards=[]);
  const feat=state.features||(state.features={group1_cards:[],group2_cards:[]});
  const g1=Array.isArray(feat.group1_cards)?feat.group1_cards:(feat.group1_cards=[]);
  const g2=Array.isArray(feat.group2_cards)?feat.group2_cards:(feat.group2_cards=[]);

  root.append(
    el("div",{class:"card hm-card"},[
      el("div",{class:"hm-card-head"},[el("h3",{text:"Header Brand",style:"margin:0"})]),
      el("div",{class:"grid grid-2",style:"gap:14px"},[
        fieldInput("Brand title",br.title,v=>{br.title=v;}),
        fieldInput("Brand subtitle",br.subtitle,v=>{br.subtitle=v;}),
      ])
    ]),
    el("div",{class:"card hm-card"},[
      el("div",{class:"hm-card-head"},[el("h3",{text:"About Cards",style:"margin:0"})]),
      el("div",{class:"grid grid-3",style:"gap:14px"},about.map((c,i)=>el("div",{},[
        fieldInput(`Card ${i+1} heading`,c.title,v=>{c.title=v;}),
        fieldInput(`Card ${i+1} text`,c.text,v=>{c.text=v;},{type:"textarea",rows:4}),
      ])))
    ]),
    el("div",{class:"card hm-card"},[
      el("div",{class:"hm-card-head"},[el("h3",{text:"Features — Group 1",style:"margin:0"})]),
      fieldInput("Group 1 heading",feat.group1_title,v=>{feat.group1_title=v;}),
      fieldInput("Group 1 subtitle",feat.group1_subtitle,v=>{feat.group1_subtitle=v;},{type:"textarea",rows:3}),
      el("div",{class:"grid grid-3",style:"gap:14px"},g1.map((c,i)=>el("div",{},[
        fieldInput(`Card ${i+1} heading`,c.title,v=>{c.title=v;}),
        fieldInput(`Card ${i+1} text`,c.text,v=>{c.text=v;},{type:"textarea",rows:3}),
      ])))
    ]),
    el("div",{class:"card hm-card"},[
      el("div",{class:"hm-card-head"},[el("h3",{text:"Features — Group 2",style:"margin:0"})]),
      fieldInput("Group 2 heading",feat.group2_title,v=>{feat.group2_title=v;}),
      fieldInput("Group 2 subtitle",feat.group2_subtitle,v=>{feat.group2_subtitle=v;},{type:"textarea",rows:3}),
      el("div",{class:"grid grid-3",style:"gap:14px"},g2.map((c,i)=>el("div",{},[
        fieldInput(`Card ${i+1} heading`,c.title,v=>{c.title=v;}),
        fieldInput(`Card ${i+1} text`,c.text,v=>{c.text=v;},{type:"textarea",rows:3}),
      ])))
    ])
  );
}

function renderContact(){
  const c=state.contact||(state.contact={});
  const f=state.footer||(state.footer={});
  root.append(
    el("div",{class:"card hm-card"},[
      el("div",{class:"hm-card-head"},[el("h3",{text:"Contact Cards",style:"margin:0"})]),
      el("div",{class:"grid grid-3",style:"gap:16px"},[
        el("div",{},[
          fieldInput("Office heading",c.office_title,v=>{c.office_title=v;}),
          fieldInput("Office address",c.office_text,v=>{c.office_text=v;},{type:"textarea",rows:3}),
        ]),
        el("div",{},[
          fieldInput("Email heading",c.email_title,v=>{c.email_title=v;}),
          fieldInput("Emails (one per line)",c.email_text,v=>{c.email_text=v;},{type:"textarea",rows:3}),
        ]),
        el("div",{},[
          fieldInput("Support heading",c.support_title,v=>{c.support_title=v;}),
          fieldInput("Support description",c.support_text,v=>{c.support_text=v;},{type:"textarea",rows:3}),
        ]),
      ])
    ]),
    el("div",{class:"card hm-card"},[
      el("div",{class:"hm-card-head"},[el("h3",{text:"Footer",style:"margin:0"})]),
      el("div",{class:"grid grid-2",style:"gap:16px"},[
        fieldInput("Footer heading",f.heading,v=>{f.heading=v;}),
        fieldInput("Copyright text",f.copyright,v=>{f.copyright=v;}),
      ]),
      fieldInput("Footer description",f.description,v=>{f.description=v;},{type:"textarea",rows:2}),
    ])
  );
}

load();
