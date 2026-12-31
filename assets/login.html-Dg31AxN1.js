import{a as r,u as l,o as g,r as m,q as u}from"./ui-B9B2iJ8w.js";
const o=document.getElementById("login-form"),

a=document.getElementById("alert"),
s=document.getElementById("submit-btn"),
d=new URLSearchParams(location.search);

function i(t,e="error"){
  a.textContent=t,
  a.className="alert show"+(e==="info"?" info":e==="warning"?" warning":"")}
d.get("expired")&&i("Your session has expired. Please sign in again.","warning");
d.get("out")&&i("You have been signed out.","info");

document.querySelectorAll("[data-toggle]").forEach(t=>{t.addEventListener("click",()=>{
  const e=document.getElementById(t.dataset.toggle),
  n=e.type==="text";
  e.type=n?"password":"text",
  t.textContent=n?"Show":"Hide"})});
(async()=>{try{const t=await r.get("/api/public/bootstrap");
  l(t.csrf),
  t.settings?.login_id_pattern_hint&&(document.getElementById("id-hint").textContent=t.settings.login_id_pattern_hint)}catch{}})();
  const h=g(async()=>{a.classList.remove("show");const t=m(o);
    if(t.ok){s.disabled=!0,
      s.innerHTML='<span class="spinner"></span> Signing in…';
      try{const n=(await r.post("/api/auth/login",
        {login_id:t.data.login_id.trim().toUpperCase(),
          password:t.data.password})).user?.role,
          c=n==="student"?"/student/dashboard.html":n==="instructor"?"/instructor/dashboard.html":n==="hod"?"/hod/dashboard.html":"/login.html";window.location.replace(c)}catch(e){u(o,e),
            i(e.message,e.code==="LOGIN_LOCKED"?"warning":"error"),
            s.disabled=!1,
            s.textContent="Sign in"}}});o.addEventListener("submit", t=>{t.preventDefault(), h()});
