import {a as api} from "./ui-B9B2iJ8w.js";

const timers = new WeakMap();
const snapshot = data => JSON.stringify([data.discussion.is_locked, data.comments]);

// Refresh open threads while preserving the user's unfinished comment.
export function watchDiscussion(root, id, initial, refresh) {
  clearInterval(timers.get(root));
  let previous = snapshot(initial);
  let busy = false;
  const timer = setInterval(async () => {
    if (document.hidden || busy || root.querySelector(".reply-box")) return;
    busy = true;
    try {
      const data = await api.get(`/api/discussions/${id}`);
      const next = snapshot(data);
      if (next === previous || root.querySelector(".reply-box")) return;
      previous = next;
      const draft = root.querySelector('[aria-label="New comment"]')?.value || "";
      await refresh();
      const composer = root.querySelector('[aria-label="New comment"]');
      if (composer) composer.value = draft;
    } catch {
      // A temporary connection failure can be retried on the next refresh.
    } finally {
      busy = false;
    }
  }, 10000);
  timers.set(root, timer);
  window.addEventListener("pagehide", () => clearInterval(timer), {once: true});
}
