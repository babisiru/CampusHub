import{n as skeleton,a as api,b as el,j as fmtDate,e as errBox}from"../ui-B9B2iJ8w.js";
import{i as initShell}from"../shell-VG5Lo5fR.js?v=9";

const{user}=await initShell("admin","dashboard","Administration");
const root=document.getElementById("content");
root.append(skeleton(4));

try{
  const s=await api.get("/api/admin/overview");
  const st=s.stats||{};
  root.innerHTML="";

  /* --- Executive Header --- */
  const hero=el("div",{class:"adm-header"},[
    el("div",{},[
      el("div",{class:"adm-eyebrow",text:"Wachemo University · CampusHub Console"}),
      el("h1",{class:"adm-title",text:`Welcome back, ${user?.full_name||"Administrator"}`}),
      el("p",{class:"adm-sub",text:"Manage institutional structure, staff accounts, public portal content, and system operations."})
    ]),
    el("div",{class:"adm-header-actions"},[
      el("a",{class:"btn btn-secondary",href:"/admin/home.html",text:"Edit Home Page"}),
      el("a",{class:"btn btn-secondary",href:"/admin/users.html",text:"Manage Staff"}),
      el("a",{class:"btn",href:"/admin/backup.html",text:"Backups"})
    ])
  ]);
  root.append(hero);

  /* --- Primary Clickable KPI Row --- */
  const kpis=[
    {
      label:"Total Accounts",
      value:st.users_total??0,
      sub:`${st.students??0} students · ${st.instructors??0} staff`,
      href:"/admin/users.html",
      accent:"blue"
    },
    {
      label:"Colleges & Departments",
      value:st.colleges??0,
      sub:`${st.departments??0} departments · ${st.courses??0} courses`,
      href:"/admin/departments.html",
      accent:"navy"
    },
    {
      label:"Published Projects",
      value:st.published_projects??0,
      sub:`${st.offerings??0} active course offerings`,
      href:"/admin/reports.html",
      accent:"cerulean"
    },
    {
      label:"Security Alerts (24h)",
      value:st.failed_logins_24h??0,
      sub:`${st.locked_accounts??0} locked account${st.locked_accounts===1?"":"s"}`,
      href:"/admin/security.html",
      accent:(st.failed_logins_24h>0||st.locked_accounts>0)?"amber":"sky"
    }
  ];

  const kpiGrid=el("div",{class:"adm-kpi-grid"});
  for(const k of kpis){
    kpiGrid.append(el("a",{class:`adm-kpi adm-kpi-${k.accent}`,href:k.href},[
      el("div",{class:"adm-kpi-top"},[
        el("span",{class:"adm-kpi-label",text:k.label}),
        el("span",{class:"adm-kpi-arrow",text:"→"})
      ]),
      el("div",{class:"adm-kpi-value",text:String(k.value)}),
      el("div",{class:"adm-kpi-sub",text:k.sub})
    ]));
  }
  root.append(kpiGrid);

  /* --- Management Hub (Task Cards) --- */
  root.append(el("div",{class:"adm-section-head"},[
    el("h2",{text:"Quick Management"}),
    el("span",{class:"muted small",text:"Jump straight to common administrative tasks"})
  ]));

  const hubItems=[
    {ico:"🏛️",title:"Colleges & Departments",desc:"Create colleges, add departments, and review structure.",href:"/admin/departments.html"},
    {ico:"📆",title:"Academic Years & Semesters",desc:"Set current year, semesters, programs, and registration windows.",href:"/admin/academics.html"},
    {ico:"👤",title:"Staff Accounts",desc:"Create instructor accounts, reset passwords, or manage access.",href:"/admin/users.html"},
    {ico:"🎓",title:"HOD Assignments",desc:"Appoint or end Heads of Department across departments.",href:"/admin/hod.html"},
    {ico:"🖼️",title:"Home Page Manager",desc:"Edit hero slides, upload images, reorder sections, and update footer.",href:"/admin/home.html"},
    {ico:"🎫",title:"Support Desk",desc:"Review incoming support tickets and manage categories.",href:"/admin/support.html"},
  ];

  const hubGrid=el("div",{class:"adm-hub-grid"});
  for(const h of hubItems){
    hubGrid.append(el("a",{class:"adm-hub-card",href:h.href},[
      el("div",{class:"adm-hub-ico",text:h.ico}),
      el("div",{class:"adm-hub-body"},[
        el("div",{class:"adm-hub-title",text:h.title}),
        el("div",{class:"adm-hub-desc",text:h.desc})
      ]),
      el("span",{class:"adm-hub-go",text:"›"})
    ]));
  }
  root.append(hubGrid);

  /* --- Operational Split: Audit & System Snapshot --- */
  const split=el("div",{class:"adm-split"});

  // Recent Audit Activity
  const auditCard=el("div",{class:"card adm-panel"},[
    el("div",{class:"adm-panel-head"},[
      el("h3",{text:"Recent Audit Activity",style:"margin:0"}),
      el("a",{class:"small",href:"/admin/audit.html",text:"View all logs →"})
    ])
  ]);
  if(s.recent_audit&&s.recent_audit.length){
    const list=el("div",{class:"adm-audit-list"});
    for(const l of s.recent_audit.slice(0,8)){
      list.append(el("div",{class:"adm-audit-row"},[
        el("div",{class:"adm-audit-main"},[
          el("span",{class:"adm-audit-dot"}),
          el("span",{class:"adm-audit-action",text:l.action}),
          el("span",{class:"adm-audit-entity muted small",text:l.entity})
        ]),
        el("span",{class:"adm-audit-time",text:fmtDate(l.created_at,{short:!0})})
      ]));
    }
    auditCard.append(list);
  }else{
    auditCard.append(el("p",{class:"muted small",text:"No audit entries recorded yet."}));
  }
  split.append(auditCard);

  // System & Security Snapshot
  const sysCard=el("div",{class:"card adm-panel"},[
    el("div",{class:"adm-panel-head"},[
      el("h3",{text:"System Status",style:"margin:0"}),
      el("a",{class:"small",href:"/admin/settings.html",text:"Settings →"})
    ]),
    el("div",{class:"adm-status-list"},[
      el("div",{class:"adm-status-row"},[
        el("span",{text:"App Encryption Key"}),
        el("span",{class:"badge badge-blue",text:"Configured"})
      ]),
      el("div",{class:"adm-status-row"},[
        el("span",{text:"Admin Session Timeout"}),
        el("span",{class:"muted small",text:"15 min idle"})
      ]),
      el("div",{class:"adm-status-row"},[
        el("span",{text:"Login Lockout Policy"}),
        el("span",{class:"muted small",text:"5 failures → 24h"})
      ]),
      el("div",{class:"adm-status-row"},[
        el("span",{text:"Completed Backups"}),
        el("span",{class:"muted small",text:`${st.backups??0} stored`})
      ]),
      el("div",{class:"adm-status-row"},[
        el("span",{text:"Audit Log Records"}),
        el("span",{class:"muted small",text:`${st.audit_entries??0} entries`})
      ]),
      el("div",{class:"adm-status-row"},[
        el("span",{text:"Suspended Accounts"}),
        el("span",{class:"muted small",text:String(st.accounts_suspended??0)})
      ])
    ]),
    el("div",{class:"adm-panel-foot"},[
      el("a",{class:"btn btn-secondary btn-sm",href:"/admin/security.html",text:"Security Monitor"}),
      el("a",{class:"btn btn-secondary btn-sm",href:"/admin/backup.html",text:"Backup & Restore"})
    ])
  ]);
  split.append(sysCard);

  root.append(split);
}catch(s){
  root.innerHTML="";
  root.append(errBox(s.message,()=>window.location.reload()));
}
