import {a as api} from "./ui-B9B2iJ8w.js";

const dashboards = {
  admin: "/admin/dashboard.html",
  hod: "/hod/dashboard.html",
  instructor: "/instructor/dashboard.html",
  student: "/student/dashboard.html"
};

function renderAvatar(user, dashboard) {
  const nav = document.querySelector(".public-nav nav");
  if (!nav) return;
  nav.querySelector(".nav-user-avatar")?.remove();
  const loginIcon = nav.querySelector(".nav-auth-icon");
  const startBtn = nav.querySelector(".btn-nav-start");
  if (loginIcon) loginIcon.style.display = "none";
  if (startBtn) startBtn.style.display = "none";

  const av = document.createElement("a");
  av.className = "nav-user-avatar";
  av.href = dashboard;
  av.title = `${user.full_name || "Profile"} · Open dashboard`;
  av.setAttribute("aria-label", `${user.full_name || "Profile"} dashboard`);
  if (user.avatar_url) {
    const img = document.createElement("img");
    img.src = user.avatar_url;
    img.alt = user.full_name || "Profile";
    av.append(img);
  } else {
    av.textContent = ((user.full_name || user.login_id || "U").trim()[0] || "U").toUpperCase();
  }
  nav.append(av);
}

function restoreGuestButtons() {
  const nav = document.querySelector(".public-nav nav");
  if (!nav) return;
  nav.querySelector(".nav-user-avatar")?.remove();
  const loginIcon = nav.querySelector(".nav-auth-icon");
  const startBtn = nav.querySelector(".btn-nav-start");
  if (loginIcon) loginIcon.style.display = "";
  if (startBtn) startBtn.style.display = "";
}

async function updatePortalLinks() {
  const links = document.querySelectorAll('.hero a[href="/login.html"], .section a[href="/login.html"], a[data-portal-link]');
  for (const link of links) {
    link.dataset.portalLink = "true";
    if (link.dataset.wasSignIn === "true") link.textContent = "Sign in";
    link.setAttribute("href", "/login.html");
  }
  try {
    const session = await api.get("/api/auth/session");
    const dashboard = dashboards[session.user?.role];
    if (!session.authenticated || !dashboard) {
      restoreGuestButtons();
      return;
    }
    renderAvatar(session.user, dashboard);
    for (const link of links) {
      link.href = dashboard;
      if (link.textContent.trim() === "Sign in") {
        link.dataset.wasSignIn = "true";
        link.textContent = "My dashboard";
      }
    }
  } catch {
    restoreGuestButtons();
  }
}

updatePortalLinks();
window.addEventListener("pageshow", updatePortalLinks);
