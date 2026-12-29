import {a as api, t as toast} from "./ui-B9B2iJ8w.js";

export function editStudyYear(student, onSaved) {
  const dialog = document.createElement("dialog");
  dialog.className = "modal";
  const form = document.createElement("form");
  const title = document.createElement("h3");
  title.textContent = "Study year · " + student.full_name;
  const label = document.createElement("label");
  label.className = "field";
  const caption = document.createElement("span");
  caption.textContent = "Current study year";
  const select = document.createElement("select");
  const labels = ["1st Year","2nd Year","3rd Year","4th Year","5th Year","6th Year","7th Year"];
  select.append(new Option("Select a year", ""));
  labels.forEach((value, i) => select.append(new Option(value, String(i + 1))));
  const match = String(student.study_year || "").match(/[1-7]/);
  if (match) select.value = match[0];
  select.required = true;
  label.append(caption, select);
  const error = document.createElement("p");
  error.setAttribute("role", "alert");
  const actions = document.createElement("div"); actions.className = "modal-actions";
  const cancel = document.createElement("button"); cancel.type = "button";
  cancel.className = "btn btn-secondary"; cancel.textContent = "Cancel";
  const save = document.createElement("button"); save.type = "submit";
  save.className = "btn"; save.textContent = "Save year";
  actions.append(cancel, save); form.append(title, label, error, actions);
  dialog.append(form); document.body.append(dialog);
  cancel.onclick = () => dialog.close();
  dialog.addEventListener("close", () => dialog.remove(), {once:true});
  form.addEventListener("submit", async event => {
    event.preventDefault(); save.disabled = true;
    try {
      await api.post(`/api/hod/students/${student.id}/study-year`, {study_year_level:Number(select.value)});
      toast("Study year updated.", "success"); dialog.close(); onSaved?.();
    } catch (e) { error.textContent = e.message; save.disabled = false; }
  });
  dialog.showModal();
}
