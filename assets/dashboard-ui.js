import {b as el} from "./ui-B9B2iJ8w.js";

// Shared presentation for role dashboards, using the Admin dashboard styles.
export function executiveHeader(eyebrow, title, description, actions = []) {
  return el("div", {class: "adm-header"}, [
    el("div", {}, [
      el("div", {class: "adm-eyebrow", text: eyebrow}),
      el("h1", {class: "adm-title", text: title}),
      el("p", {class: "adm-sub", text: description})
    ]),
    el("div", {class: "adm-header-actions"}, actions.map((a, i) =>
      el("a", {class: i === actions.length - 1 ? "btn" : "btn btn-secondary", href: a.href, text: a.label})))
  ]);
}

export function executiveKpis(items) {
  return el("div", {class: "adm-kpi-grid"}, items.map(k =>
    el("a", {class: `adm-kpi adm-kpi-${k.warn ? "amber" : k.accent || "blue"}`, href: k.href}, [
      el("div", {class: "adm-kpi-top"}, [
        el("span", {class: "adm-kpi-label", text: k.label}),
        el("span", {class: "adm-kpi-arrow", text: "→"})
      ]),
      el("div", {class: "adm-kpi-value", text: String(k.value ?? 0)}),
      el("div", {class: "adm-kpi-sub", text: k.sub})
    ])
  ));
}
