import {a as api, n as skeleton, e as errorBox, t as toast, g as confirmDialog} from "../ui-B9B2iJ8w.js";
import {i as initShell, p as pageHeader} from "../shell-VG5Lo5fR.js?v=9";
import {openProjectSubmit, projectCard, projectStyles} from "../project-ui-v2.js";

await initShell("student", "my-projects", "My Projects");
projectStyles();
const root = document.getElementById("content");
let categories = [];
try { categories = (await api.get("/api/projects/categories")).categories; } catch {}

async function load() {
  root.innerHTML = "";
  const submit = document.createElement("button");
  submit.className = "btn btn-primary"; submit.textContent = "Submit project";
  submit.addEventListener("click", () => openProjectSubmit(categories, load));
  root.append(pageHeader("My projects", "Submit and manage your project portfolio.", [submit]));
  const list = document.createElement("div");
  list.className = "project-results";
  root.append(list);
  list.append(skeleton(4));
  try {
    const {projects} = await api.get("/api/student/projects");
    list.innerHTML = "";
    if (!projects.length) {
      const empty = document.createElement("p");
      empty.className = "muted"; empty.textContent = "You have no projects yet.";
      list.append(empty); return;
    }
    for (const project of projects) {
      const card = projectCard(project, "student");
      const body = card.querySelector(".project-result-body");
      const status = document.createElement("p");
      status.className = "muted small"; status.textContent = "Status: " + project.status;
      const actions = document.createElement("div");
      actions.className = "project-result-actions";
      if (["draft","rejected","published"].includes(project.status)) {
        const edit = document.createElement("button");
        edit.className = "btn btn-secondary btn-sm";
        edit.textContent = project.status === "published" ? "Edit" : "Complete submission";
        edit.addEventListener("click", () => openProjectSubmit(categories, load, project));
        actions.append(edit);
        const archive = document.createElement("button");
        archive.className = "btn btn-ghost btn-sm"; archive.textContent = "Archive";
        archive.addEventListener("click", async () => {
          if (!await confirmDialog("Archive this project? It will be hidden from the showcase.", {confirmLabel:"Archive"})) return;
          try { await api.post(`/api/student/projects/${project.id}/archive`, {}); toast("Project archived.", "success"); load(); }
          catch (e) { toast(e.message, "error"); }
        });
        actions.append(archive);
      }
      body.append(status, actions);
      list.append(card);
    }
  } catch (e) {
    list.innerHTML = ""; list.append(errorBox(e.message, load));
  }
}
await load();
