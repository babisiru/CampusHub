import {a as api, t as toast} from "./ui-B9B2iJ8w.js";

export function projectStyles() {
  if (document.getElementById("project-showcase-styles")) return;
  const link = document.createElement("link");
  link.id = "project-showcase-styles";
  link.rel = "stylesheet";
  link.href = "/assets/project-showcase-v2.css";
  document.head.append(link);
}

function node(tag, cls, text) {
  const el = document.createElement(tag);
  if (cls) el.className = cls;
  if (text != null) el.textContent = text;
  return el;
}

function dateLabel(value) {
  if (!value) return "Not recorded";
  const date = new Date(String(value).replace(" ", "T"));
  return Number.isNaN(date.getTime()) ? String(value) :
    new Intl.DateTimeFormat(undefined, {year:"numeric", month:"short", day:"numeric"}).format(date);
}

export function projectCard(project, role) {
  projectStyles();
  const card = node("article", "project-result");
  if (project.cover_file_id) {
    const image = node("img", "project-result-image");
    image.src = `/api/files/project/${project.cover_file_id}`;
    image.alt = "";
    image.loading = "lazy";
    card.append(image);
  } else {
    card.append(node("div", "project-result-placeholder", "Project"));
  }
  const body = node("div", "project-result-body");
  const heading = node("h3");
  const link = node("a", "", project.title);
  link.href = `/${role}/projects.html?id=${encodeURIComponent(project.id)}`;
  heading.append(link);
  body.append(heading);
  if (project.category_name) body.append(node("p", "project-result-category", project.category_name));
  const meta = node("dl", "project-result-meta");
  for (const [label, value] of [
    ["Student", project.student_name], ["Department", project.department_name],
    ["Year", project.year_name], ["Section", project.section_name],
    ["Submitted", dateLabel(project.submitted_at)]
  ]) {
    const row = node("div");
    row.append(node("dt", "", label), node("dd", "", value || "Not recorded"));
    meta.append(row);
  }
  body.append(meta);
  card.append(body);
  return card;
}

export function openProjectSubmit(categories, onComplete, existing = null) {
  projectStyles();
  const dialog = node("dialog", "project-submit-dialog");
  const form = node("form", "project-submit-form");
  const title = node("h2", "", existing ? "Edit project" : "Submit a project");
  title.id = "project-submit-title";
  dialog.setAttribute("aria-labelledby", title.id);
  form.append(title, node("p", "muted", "Add project details and attachments here."));
  function field(label, input) {
    const wrap = node("label", "project-submit-field");
    wrap.append(node("span", "", label), input);
    form.append(wrap);
    return input;
  }
  function input(name, value = "", type = "text") {
    const el = node("input");
    el.name = name;
    el.type = type;
    if (type !== "file") el.value = value ?? "";
    return el;
  }
  const name = field("Project title", input("title", existing?.title));
  name.required = true; name.minLength = 3; name.maxLength = 200;
  const description = node("textarea");
  description.name = "description"; description.rows = 4; description.maxLength = 10000;
  description.value = existing?.description || "";
  field("Description", description);
  const category = node("select"); category.name = "category_id";
  category.append(new Option("Select a category", ""));
  for (const item of categories || []) category.append(new Option(item.name, item.id));
  category.value = existing?.category_id ?? "";
  field("Category", category);
  field("Technologies (comma separated)", input("technologies", (existing?.technologies || []).join(", ")));
  field("Demo URL", input("demo_url", existing?.demo_url, "url"));
  field("Repository URL", input("repo_url", existing?.repo_url, "url"));
  const privacy = node("select"); privacy.name = "privacy";
  privacy.append(new Option("My department only", "department"), new Option("Public — show on Home page", "public"));
  privacy.value = existing?.privacy || "public";
  field("Visibility", privacy);
  const file = field("Project file (optional)", input("project_file", "", "file"));
  const cover = field("Project image (optional, JPG or PNG)", input("cover_image", "", "file"));
  cover.accept = "image/jpeg,image/png,.jpg,.jpeg,.png";
  const error = node("p", "project-submit-error"); error.setAttribute("role", "alert");
  const actions = node("div", "modal-actions");
  const cancel = node("button", "btn btn-secondary", "Cancel"); cancel.type = "button";
  const submit = node("button", "btn btn-primary", existing?.status === "published" ? "Save changes" : "Submit project");
  submit.type = "submit";
  actions.append(cancel, submit); form.append(error, actions); dialog.append(form); document.body.append(dialog);
  cancel.addEventListener("click", () => dialog.close());
  dialog.addEventListener("close", () => dialog.remove(), {once:true});
  form.addEventListener("submit", async event => {
    event.preventDefault();
    if (submit.disabled) return;
    if (cover.files[0] && !["image/jpeg", "image/png"].includes(cover.files[0].type)) {
      error.textContent = "Choose a JPG or PNG image."; return;
    }
    submit.disabled = true; error.textContent = "";
    const data = new FormData(form);
    const tech = String(data.get("technologies") || "").split(",").map(s => s.trim()).filter(Boolean);
    try {
      let id;
      if (!existing) {
        data.delete("technologies");
        for (const item of tech) data.append("technologies[]", item);
        const result = await api.post("/api/student/projects/submit", data);
        id = result.id;
      } else {
        id = existing.id;
        const details = Object.fromEntries(["title","description","category_id","demo_url","repo_url","privacy"].map(k => [k, data.get(k)]));
        details.category_id = details.category_id ? Number(details.category_id) : null;
        details.technologies = tech;
        await api.patch(`/api/student/projects/${id}`, details);
        for (const [control, kind] of [[file,"file"], [cover,"cover"]]) {
          if (!control.files[0]) continue;
          const upload = new FormData();
          upload.append("kind", kind); upload.append("file", control.files[0]);
          await api.post(`/api/student/projects/${id}/files`, upload);
          control.value = "";
        }
        if (["draft","rejected"].includes(existing.status)) await api.post(`/api/student/projects/${id}/submit`, {});
      }
      toast(existing?.status === "published" ? "Project saved." : "Project submitted.", "success");
      dialog.close(); onComplete?.(id);
    } catch (err) {
      error.textContent = err.message || "Could not submit the project.";
      submit.disabled = false;
    }
  });
  dialog.showModal();
  name.focus();
  return dialog;
}
