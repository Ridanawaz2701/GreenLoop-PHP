"use strict";

/* =========================================================
   GreenLoop – Assignment 2: Fetch + async/await client.
   The server (PHP + SQLite) owns the data and all the rules.
   The browser only renders, and remembers one non-sensitive preference.
   ========================================================= */

const $ = (id) => document.getElementById(id);
const PREF_KEY = "greenloop-prefs-v2";

let csrf = document.querySelector('meta[name="csrf-token"]')?.content || "";
let MATERIALS = {};        // code -> { label, rate }  (from api/meta.php)
let formSlots = [];        // slots for the zone chosen in the request form
let editingId = null;      // id of the request being edited, or null
let slotsToken = 0;        // ignore out-of-date slot responses
let formToken = 0;

/* ---------- Small helpers ---------- */
class ApiError extends Error {
  constructor(status, message, errors = {}) { super(message); this.status = status; this.errors = errors; }
}

// Builds DOM with textContent only, so user-controlled text can never become HTML.
function el(tag, props = {}, children = []) {
  const node = document.createElement(tag);
  Object.entries(props).forEach(([k, v]) => {
    if (k === "text") node.textContent = v;
    else if (k === "class") node.className = v;
    else node.setAttribute(k, v);
  });
  children.forEach((c) => node.append(c));
  return node;
}

function showState(box, kind, message, onRetry) {
  box.className = `state state-${kind}`;
  box.setAttribute("role", kind === "error" ? "alert" : "status");
  box.replaceChildren();
  if (kind === "loading") box.append(el("span", { class: "spinner", "aria-hidden": "true" }));
  box.append(el("span", { text: message }));
  if (onRetry) {
    const b = el("button", { type: "button", class: "btn btn-secondary btn-small", text: "Try again" });
    b.addEventListener("click", onRetry);
    box.append(b);
  }
  box.hidden = false;
}
function hideState(box) { box.hidden = true; box.replaceChildren(); }

/* ---------- Fetch wrapper ---------- */
async function api(path, { method = "GET", body, retry = true } = {}) {
  const headers = { Accept: "application/json" };
  if (method !== "GET") headers["X-CSRF-Token"] = csrf;
  if (body !== undefined) headers["Content-Type"] = "application/json";

  let res;
  try {
    res = await fetch(path, {
      method, headers, credentials: "same-origin",
      body: body !== undefined ? JSON.stringify(body) : undefined
    });
  } catch (e) {
    throw new ApiError(0, "Cannot reach the server. Check your connection and try again.");
  }

  let data = null;
  try { data = await res.json(); } catch (e) { /* not JSON */ }

  if (res.ok && data && data.ok) return data;

  // Token expired (e.g. session restarted): fetch a fresh one and try once more.
  if (res.status === 403 && data && data.code === "csrf" && retry) {
    const meta = await api("api/meta.php");
    csrf = meta.csrf;
    return api(path, { method, body, retry: false });
  }
  throw new ApiError(res.status, (data && data.message) || `Server error (${res.status}).`, (data && data.errors) || {});
}

/* ---------- Preference in localStorage (non-sensitive only) ---------- */
function loadPrefs() {
  try { return JSON.parse(localStorage.getItem(PREF_KEY)) || {}; } catch (e) { return {}; }
}
function savePrefs() {
  try {
    localStorage.setItem(PREF_KEY, JSON.stringify({ zone: $("f-zone").value, available: $("f-available").checked }));
  } catch (e) { /* storage blocked: ignore */ }
}

/* =========================================================
   Slots list (GET api/slots.php)
   ========================================================= */
async function loadSlots() {
  const mine = ++slotsToken;
  const list = $("slot-list");
  list.setAttribute("aria-busy", "true");
  showState($("slots-state"), "loading", "Loading pickup slots…");

  const p = new URLSearchParams();
  const add = (k, v) => { if (v) p.set(k, v); };
  add("q", $("f-search").value.trim());
  add("zone", $("f-zone").value);
  add("material", $("f-material").value);
  add("day", $("f-day").value);
  if ($("f-available").checked) p.set("available", "1");

  try {
    const data = await api("api/slots.php?" + p.toString());
    if (mine !== slotsToken) return;
    renderSlots(data.slots, data.total);
  } catch (e) {
    if (mine !== slotsToken) return;
    list.replaceChildren();
    $("results-count").textContent = "";
    showState($("slots-state"), "error", `Could not load slots. ${e.message}`, loadSlots);
  } finally {
    if (mine === slotsToken) list.setAttribute("aria-busy", "false");
  }
}

function renderSlots(slots, total) {
  const list = $("slot-list");
  list.replaceChildren();

  slots.forEach((s) => {
    const full = s.space_left === 0;
    const pct = Math.min(100, Math.round((s.booked / s.capacity) * 100));

    const tags = el("ul", { class: "tags", "aria-label": "Accepted materials" },
      s.materials.map((m) => el("li", { class: "tag", text: MATERIALS[m] ? MATERIALS[m].label : m })));

    const fill = el("span");
    fill.style.width = pct + "%";
    const bar = el("div", { class: "bar" + (full ? " full" : ""), role: "presentation" }, [fill]);

    const capText = el("p", { class: "capacity" });
    capText.append(full ? el("span", { class: "badge-full", text: "Fully booked" })
                        : document.createTextNode(`${s.space_left} of ${s.capacity} places left`));

    const btn = el("button", { type: "button", class: "btn btn-small", "data-slot": s.id,
      text: full ? "Slot full" : "Request this slot" });
    if (full) btn.disabled = true;

    list.append(el("article", { class: "slot-card" }, [
      el("h3", { text: s.zone }),
      el("p", { class: "slot-meta", text: `${s.day}, ${s.time_range} · max ${s.max_kg} kg per request` }),
      tags, capText, bar, btn
    ]));
  });

  if (slots.length === 0) {
    showState($("slots-state"), "empty", "No slots match your filters. Try a different day or material, or reset the filters.");
    $("results-count").textContent = "0 slots found.";
  } else {
    hideState($("slots-state"));
    $("results-count").textContent = `Showing ${slots.length} of ${total} slots.`;
  }
}

function resetFilters() {
  $("filter-form").reset();
  savePrefs();
  loadSlots();
}

/* =========================================================
   Request form (POST / PUT api/requests.php)
   ========================================================= */
async function loadFormSlots(zone, selectedId = "") {
  const select = $("r-slot");
  const mine = ++formToken;
  formSlots = [];
  select.disabled = true;
  select.replaceChildren(new Option(zone ? "Loading slots…" : "Choose a zone first", ""));
  if (!zone) { updateSummary(); return; }

  try {
    const data = await api("api/slots.php?zone=" + encodeURIComponent(zone));
    if (mine !== formToken) return;
    formSlots = data.slots;
    select.replaceChildren(new Option("Choose a slot", ""));
    formSlots.forEach((s) => {
      const isOwn = String(s.id) === String(selectedId);   // your own place in this slot stays selectable
      const full = s.space_left === 0 && !isOwn;
      const opt = new Option(`${s.day} ${s.time_range}${full ? " (full)" : ""}`, String(s.id));
      opt.disabled = full;
      select.append(opt);
    });
    select.disabled = false;
    if (selectedId) select.value = String(selectedId);
  } catch (e) {
    if (mine !== formToken) return;
    select.replaceChildren(new Option("Could not load slots", ""));
    showFormErrors([`Could not load slots for that zone. ${e.message}`]);
  }
  updateSummary();
}

function getSelectedMaterials() {
  return [...document.querySelectorAll('input[name="materials"]:checked')].map((i) => i.value);
}

function calcCredit(codes, weight) {
  if (!codes.length || !(weight > 0)) return 0;
  const share = weight / codes.length;
  return Math.round(codes.reduce((sum, c) => sum + MATERIALS[c].rate * share, 0));
}

function updateSummary() {
  const slot = formSlots.find((s) => String(s.id) === $("r-slot").value);
  const mats = getSelectedMaterials();
  const weight = parseFloat($("r-weight").value);

  $("s-slot").textContent = slot ? `${slot.zone}, ${slot.day} ${slot.time_range}` : "Not selected";
  $("s-space").textContent = slot ? `${slot.space_left} of ${slot.capacity}` : "–";
  $("s-max").textContent = slot ? `${slot.max_kg} kg` : "–";
  $("s-materials").textContent = mats.length ? mats.map((m) => MATERIALS[m].label).join(", ") : "None selected";
  $("s-credit").textContent = "Rs " + calcCredit(mats, weight);

  document.querySelectorAll(".check").forEach((box) => {
    box.classList.toggle("unsupported", !!slot && !slot.materials.includes(box.dataset.material));
  });
}

function clearFormMessages() {
  $("form-success").hidden = true;
  $("form-errors").hidden = true;
  document.querySelectorAll(".field-error").forEach((n) => { n.hidden = true; n.textContent = ""; });
}

function showFormErrors(messages) {
  const box = $("form-errors");
  box.replaceChildren(el("strong", { text: "Please fix the following:" }),
    el("ul", {}, messages.map((m) => el("li", { text: m }))));
  box.hidden = false;
  box.focus();
}

function showFieldErrors(errors) {
  Object.entries(errors).forEach(([field, msg]) => {
    const n = $("e-" + field);
    if (n) { n.textContent = msg; n.hidden = false; }
  });
  showFormErrors(Object.values(errors));
}

function readForm() {
  const slotVal = $("r-slot").value;
  const weightVal = $("r-weight").value;
  return {
    name: $("r-name").value.trim(),
    phone: $("r-phone").value.trim(),
    address: $("r-address").value.trim(),
    slot_id: slotVal ? Number(slotVal) : null,
    materials: getSelectedMaterials(),
    weight: weightVal === "" ? null : Number(weightVal),
    notes: $("r-notes").value.trim()
  };
}

async function handleSubmit(event) {
  event.preventDefault();
  clearFormMessages();

  const btn = $("submit-btn");
  const wasEditing = editingId !== null;
  btn.disabled = true;
  btn.textContent = "Saving…";

  try {
    const body = readForm();
    const data = wasEditing
      ? await api(`api/requests.php?id=${editingId}`, { method: "PUT", body })
      : await api("api/requests.php", { method: "POST", body });
    const r = data.request;

    endEdit(true);
    $("form-success").textContent = wasEditing
      ? `Request updated: ${r.zone}, ${r.day} ${r.time_range}. Estimated credit: Rs ${r.credit}.`
      : `Request confirmed for ${r.zone}, ${r.day} ${r.time_range}. Estimated credit: Rs ${r.credit}.`;
    $("form-success").hidden = false;
    loadRequests();
    loadSlots();
  } catch (e) {
    if (e.status === 422 && Object.keys(e.errors).length) showFieldErrors(e.errors);
    else showFormErrors([e.message]);
    if (e.status === 404) { endEdit(false); loadRequests(); }
  } finally {
    btn.disabled = false;
    btn.textContent = editingId !== null ? "Save changes" : "Submit pickup request";
  }
}

/* ---------- Edit mode ---------- */
async function startEdit(r) {
  clearFormMessages();
  editingId = r.id;
  $("r-name").value = r.name;
  $("r-phone").value = r.phone;
  $("r-address").value = r.address;
  $("r-weight").value = r.weight;
  $("r-notes").value = r.notes;
  document.querySelectorAll('input[name="materials"]').forEach((i) => { i.checked = r.materials.includes(i.value); });
  $("r-zone").value = r.zone;

  $("request-title").textContent = "Edit pickup request";
  $("submit-btn").textContent = "Save changes";
  $("cancel-edit").hidden = false;
  $("edit-banner").textContent = `Editing your request for ${r.zone}, ${r.day} ${r.time_range}.`;
  $("edit-banner").hidden = false;
  $("request").scrollIntoView();
  $("r-name").focus();
  await loadFormSlots(r.zone, r.slot_id);
}

function endEdit(resetForm) {
  editingId = null;
  $("request-title").textContent = "Request a pickup";
  $("submit-btn").textContent = "Submit pickup request";
  $("cancel-edit").hidden = true;
  $("edit-banner").hidden = true;
  if (resetForm) {
    $("request-form").reset();
    loadFormSlots("");
    updateSummary();
  }
}

/* =========================================================
   My requests (GET / DELETE api/requests.php)
   ========================================================= */
async function loadRequests() {
  const list = $("request-list");
  list.setAttribute("aria-busy", "true");
  showState($("requests-state"), "loading", "Loading your requests…");
  try {
    const data = await api("api/requests.php");
    renderRequests(data.requests);
  } catch (e) {
    list.replaceChildren();
    showState($("requests-state"), "error", `Could not load your requests. ${e.message}`, loadRequests);
  } finally {
    list.setAttribute("aria-busy", "false");
  }
}

function renderRequests(requests) {
  const list = $("request-list");
  list.replaceChildren();

  if (requests.length === 0) {
    showState($("requests-state"), "empty", "You haven't made any requests yet.");
    return;
  }
  hideState($("requests-state"));

  requests.forEach((r) => {
    const info = el("div", {}, [
      el("p", {}, [el("strong", { text: `${r.zone} · ${r.day} ${r.time_range}` })]),
      el("p", { text: `${r.name} · ${r.phone} · ${r.weight} kg` }),
      el("p", { class: "slot-meta",
        text: r.materials.map((m) => (MATERIALS[m] ? MATERIALS[m].label : m)).join(", ") + ` · est. Rs ${r.credit}` })
    ]);
    const edit = el("button", { type: "button", class: "btn btn-secondary btn-small", "data-edit": r.id,
      "aria-label": `Edit request for ${r.zone} on ${r.day}`, text: "Edit" });
    const cancel = el("button", { type: "button", class: "btn btn-danger btn-small", "data-cancel": r.id,
      "aria-label": `Cancel request for ${r.zone} on ${r.day}`, text: "Cancel" });
    const li = el("li", { class: "request-item" }, [info, el("div", { class: "item-actions" }, [edit, cancel])]);
    li.requestData = r;
    list.append(li);
  });
}

async function cancelRequest(id, button) {
  if (!window.confirm("Cancel this pickup request?")) return;
  button.disabled = true;
  button.textContent = "Cancelling…";
  try {
    await api(`api/requests.php?id=${id}`, { method: "DELETE" });
    if (editingId === id) endEdit(true);
    await Promise.all([loadRequests(), loadSlots()]);
  } catch (e) {
    button.disabled = false;
    button.textContent = "Cancel";
    showState($("requests-state"), "error", `Could not cancel the request. ${e.message}`);
  }
}

/* =========================================================
   Start-up
   ========================================================= */
function populateStaticControls(meta) {
  MATERIALS = meta.materials;
  csrf = meta.csrf;

  [$("f-zone"), $("r-zone")].forEach((sel) => {
    while (sel.options.length > 1) sel.remove(1);
    meta.zones.forEach((z) => sel.append(new Option(z, z)));
  });
  while ($("f-material").options.length > 1) $("f-material").remove(1);
  $("material-options").replaceChildren();

  Object.entries(MATERIALS).forEach(([code, m]) => {
    $("f-material").append(new Option(m.label, code));
    const id = "m-" + code;
    const input = el("input", { type: "checkbox", id, name: "materials", value: code });
    const label = el("label", { for: id, text: `${m.label} (Rs ${m.rate}/kg)` });
    $("material-options").append(el("div", { class: "check", "data-material": code }, [input, label]));
  });
}

function applyPrefs() {
  const prefs = loadPrefs();
  if (typeof prefs.zone === "string" && [...$("f-zone").options].some((o) => o.value === prefs.zone)) {
    $("f-zone").value = prefs.zone;
  }
  $("f-available").checked = prefs.available === true;
}

async function start() {
  showState($("slots-state"), "loading", "Loading pickup slots…");
  showState($("requests-state"), "loading", "Loading your requests…");
  try {
    populateStaticControls(await api("api/meta.php"));
  } catch (e) {
    showState($("slots-state"), "error", `Could not start the app. ${e.message}`, start);
    hideState($("requests-state"));
    return;
  }
  applyPrefs();
  loadSlots();
  loadRequests();
}

function wireEvents() {
  let timer;
  $("f-search").addEventListener("input", () => { clearTimeout(timer); timer = setTimeout(loadSlots, 300); });
  ["f-zone", "f-material", "f-day", "f-available"].forEach((id) =>
    $(id).addEventListener("change", () => { savePrefs(); loadSlots(); }));
  $("filter-form").addEventListener("submit", (e) => e.preventDefault());
  $("f-reset").addEventListener("click", resetFilters);

  $("slot-list").addEventListener("click", async (e) => {
    const btn = e.target.closest("button[data-slot]");
    if (!btn) return;
    const id = btn.dataset.slot;
    const card = btn.closest(".slot-card");
    const zone = card.querySelector("h3").textContent;
    $("r-zone").value = zone;
    await loadFormSlots(zone, id);
    $("request").scrollIntoView();
    $("r-name").focus();
  });

  $("r-zone").addEventListener("change", () => loadFormSlots($("r-zone").value));
  $("r-slot").addEventListener("change", updateSummary);
  $("r-weight").addEventListener("input", updateSummary);
  $("material-options").addEventListener("change", updateSummary);
  $("request-form").addEventListener("submit", handleSubmit);
  $("cancel-edit").addEventListener("click", () => { clearFormMessages(); endEdit(true); });

  $("request-list").addEventListener("click", (e) => {
    const cancel = e.target.closest("button[data-cancel]");
    if (cancel) { cancelRequest(Number(cancel.dataset.cancel), cancel); return; }
    const edit = e.target.closest("button[data-edit]");
    if (edit) startEdit(edit.closest("li").requestData);
  });
}

document.addEventListener("DOMContentLoaded", () => {
  try { localStorage.removeItem("greenloop-requests-v1"); } catch (e) { /* Assignment 1 data: no longer used */ }
  wireEvents();
  start();
});
