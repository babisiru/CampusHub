import {a as api} from "./ui-B9B2iJ8w.js";

const dashboards = {
  admin: "/admin/dashboard.html",
  hod: "/hod/dashboard.html",
  instructor: "/instructor/dashboard.html",
  student: "/student/dashboard.html"
};

async function updatePortalLinks() {
  const links = document.querySelectorAll('a[href="/login.html"], a[data-portal-link]');
  for (const link of links) {
    link.dataset.portalLink = "true";
    if (link.dataset.wasSignIn === "true") link.textContent = "Sign in";
    link.setAttribute("href", "/login.html");
  }
  try {
    const session = await api.get("/api/auth/session");
    const dashboard = dashboards[session.user?.role];
    if (!session.authenticated || !dashboard) return;
    for (const link of links) {
      link.href = dashboard;
      if (link.textContent.trim() === "Sign in") {
        link.dataset.wasSignIn = "true";
        link.textContent = "My dashboard";
      }
    }
  } catch {
    // Leave the sign-in links available if the session cannot be checked.
  }
}

updatePortalLinks();
window.addEventListener("pageshow", updatePortalLinks);
