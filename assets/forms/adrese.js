/*
  Adreses meklēšana pieteikuma formā (3. solis): mūsu pašu VZD saraksts (data-lookup → vzd-api.php).
  - Rakstot (≥3 burti, 250 ms pauze) rāda līdz 8 adresēm; vecie pieprasījumi tiek atcelti.
  - Izvēlēta adrese → kartīte no valsts kadastra (ēkas veids, gads, stāvi) → [Viss pareizi] paslēpj "Ēkas veids".
  - Jebkura kļūme (nav servera, 4xx/5xx, lēni > 1,5 s) → adrese paliek kā parasts teksts, jautājumi redzami.
    Iesniegšana nekad netiek bloķēta.
  - Teksti: request-form-config → "addr".
*/
(function () {
  "use strict";

  const form = document.querySelector("[data-request-form]");
  const root = form && form.querySelector("[data-addr]");
  const api = form && (form.dataset.lookup || "").trim();
  if (!root || !api) return;

  let config;
  try {
    config = JSON.parse(document.getElementById(form.dataset.config).textContent);
  } catch (error) {
    return;
  }
  const t = config.addr;
  if (!t) return;

  const $ = (selector) => root.querySelector(selector);
  const input = $("[data-addr-input]");
  const list = $("[data-addr-list]");
  const hint = $("[data-addr-hint]");
  const card = $("[data-addr-card]");
  const cardAddress = $("[data-addr-card-address]");
  const kicker = $("[data-addr-kicker]");
  const facts = $("[data-addr-facts]");
  const pick = $("[data-addr-pick]");
  const pickList = $("[data-addr-pick-list]");
  const pickTitle = $("[data-addr-pick-title]");
  const pickHint = $("[data-addr-pick-hint]");
  const fixButton = $("[data-addr-fix]");
  const refix = $("[data-addr-refix]");
  let editFrom = "ask";
  let editSnapshot = null;
  const typeSelect = $("[data-addr-edit-type]");
  const typeRadios = () => Array.from(typeSet.querySelectorAll("input[type='radio']"));
  const snapshotType = (radio) => editSnapshot && (editSnapshot.type = radio ? radio.value : "");
  const editBox = $("[data-addr-edit]");
  const editFields = Array.from(root.querySelectorAll("[data-addr-edit-field]"));
  const ask = $("[data-addr-ask]");
  const change = $("[data-addr-change]");
  const typeSet = form.querySelector("[data-building-type]");
  const out = (name) => root.querySelector(`[data-addr-out="${name}"]`);
  const kickerText = kicker.textContent;
  const hintText = hint.textContent;
  const status = $("[data-addr-status]");
  const say = (text) => {
    status.textContent = "";
    window.setTimeout(() => (status.textContent = text), 50);   // ekrāna lasītājs nolasa izmaiņu
  };

  // API atbildes pārlūks kešo (meklēšana 1 h, kartīte 1 d): mainot atbildes formu, palieliniet API_V.
  const API_V = "2";
  const SEARCH_MS = 3000;
  const CARD_MS = 1500;
  const cache = new Map();
  let dead = false;         // API down or limited: stop asking for this page view
  let timer = 0;
  let searchCtl = null;
  let cardCtl = null;
  let items = [];
  let active = -1;
  let buildings = [];
  let autoType = null;      // radio we checked from VZD data (cleared again if the address changes)

  input.setAttribute("role", "combobox");
  input.setAttribute("aria-autocomplete", "list");
  input.setAttribute("aria-expanded", "false");
  input.setAttribute("aria-controls", list.id);

  async function getJson(url, ms, ctl) {
    const stop = window.setTimeout(() => ctl.abort(), ms);
    try {
      const response = await fetch(url, { signal: ctl.signal, headers: { Accept: "application/json" } });
      const data = await response.json().catch(() => null);
      return { status: response.status, data };
    } finally {
      window.clearTimeout(stop);
    }
  }

  function giveUp() {
    dead = true;
    closeList();
  }

  // --- list --------------------------------------------------------------------------------------------------------
  function closeList() {
    list.hidden = true;
    list.textContent = "";
    items = [];
    active = -1;
    input.setAttribute("aria-expanded", "false");
    input.removeAttribute("aria-activedescendant");
  }

  function setActive(index) {
    active = index;
    Array.from(list.children).forEach((li, i) => li.setAttribute("aria-selected", String(i === index)));
    if (index < 0) {
      input.removeAttribute("aria-activedescendant");
      return;
    }
    const li = list.children[index];
    input.setAttribute("aria-activedescendant", li.id);
    li.scrollIntoView({ block: "nearest" });
  }

  function showList(found) {
    closeList();
    if (!found.length || document.activeElement !== input) return;
    items = found;
    found.forEach((item, i) => {
      const li = document.createElement("li");
      li.id = "request-addr-opt-" + i;
      li.setAttribute("role", "option");
      li.setAttribute("aria-selected", "false");
      const main = document.createElement("span");
      main.textContent = item.address;
      li.append(main);
      if (item.post) {
        const post = document.createElement("small");
        post.textContent = item.post;
        li.append(" ", post);
      }
      list.append(li);
    });
    list.hidden = false;
    input.setAttribute("aria-expanded", "true");
    say(t.results.replace("{n}", found.length));
    // Uz telefona tastatūra aizsedz sarakstu: pabīda lauku uz augšu, ja saraksts neietilpst.
    const view = window.visualViewport ? window.visualViewport.height : window.innerHeight;
    if (list.getBoundingClientRect().bottom > view) input.scrollIntoView({ block: "start", behavior: "smooth" });
  }

  async function search(query) {
    if (searchCtl) searchCtl.abort();
    if (cache.has(query)) {
      showList(cache.get(query));
      return;
    }
    const ctl = (searchCtl = new AbortController());
    try {
      const { status, data } = await getJson(api + "?v=" + API_V + "&q=" + encodeURIComponent(query), SEARCH_MS, ctl);
      if (ctl !== searchCtl) return;
      if (status === 400 || status === 429) return closeList();   // 429: šo izlaiž, nākamais var izdoties
      if (status !== 200 || !data || !Array.isArray(data.items)) return giveUp();
      cache.set(query, data.items);
      showList(data.items);
    } catch (error) {
      if (ctl === searchCtl) giveUp();   // tīkla kļūda vai > 3 s (pārtrauktos pieprasījumus neskaita)
    }
  }

  // --- card --------------------------------------------------------------------------------------------------------
  const typeValue = (use) => t.useTypes[use] || t.otherType;
  const typeLabel = (use) => t.useLabels[use] || (t.useTypes[use] ? t.useTypes[use] : t.otherBuilding);

  // "Daudzdzīvokļu nams · 3 stāvi · 640 m² · celta 1915. g."; trūkstošās daļas izlaiž; withType=false rindām;
  // changed = klienta izlabotās vērtības (floors/area/year), tām pieliek "(labots)".
  function factsOf(b, withType = true, changed = []) {
    const floors = b.floors ? b.floors + " " + (b.floors % 10 === 1 && b.floors % 100 !== 11 ? t.floorOne : t.floorMany) : "";
    const values = {
      type: withType ? b.typeText || typeLabel(b.use) : "",   // typeText = klienta izvēlētais veids
      floors,
      area: b.area ? Math.round(b.area).toLocaleString(document.documentElement.lang || "lv") : "",
      year: b.year || "",
    };
    return t.facts
      .split(" · ")
      .filter((part) => !Object.keys(values).some((key) => part.includes("{" + key + "}") && !values[key]))
      .map((part) => part.replace(/\{(\w+)\}/g, (m, key) => values[key]) +
        (changed.some((key) => part.includes("{" + key + "}")) ? " " + t.corrected : ""))
      .join(" · ")
      .replace(/\. g\./, ".\u00a0g.");   // "1910. g." vienā rindā
  }

  function setOut(values) {
    ["buildingCad", "vzd", "vzdUse", "vzdYear", "vzdFloors", "vzdConfirmed"].forEach((name) => {
      out(name).value = values[name] == null ? "" : String(values[name]);
    });
  }

  // null = "Nezinu / vairākas ēkas" (paliek tikai zemes vienības apzīmējums addressCad)
  function chosen() {
    const radio = pickList.querySelector("input:checked");
    if (radio && radio.value === "all") return null;
    return buildings[radio ? Number(radio.value) : 0];   // viena ēka: bez izvēles rindām
  }

  const factsOrUnknown = (b) => (b ? factsOf(b) : t.unknownBuilding);

  function fillFromBuilding() {
    const b = chosen();
    facts.textContent = factsOrUnknown(b);
    setOut(b ? { buildingCad: b.cad, vzd: factsOf(b), vzdUse: b.use, vzdYear: b.year, vzdFloors: b.floors }
             : { vzd: t.unknownBuilding });
  }

  function option(value, title, detail, checked) {
    const label = document.createElement("label");
    label.className = "addr-opt";
    const radio = document.createElement("input");
    radio.type = "radio";
    radio.name = "addrPick";
    radio.setAttribute("form", "addr-pick-none");   // nav formas ar šādu id: izvēle netiek nosūtīta
    radio.value = value;
    radio.checked = checked;
    const body = document.createElement("span");
    body.className = "addr-opt-body";
    const strong = document.createElement("strong");
    strong.className = "addr-opt-type";
    strong.textContent = title;
    const small = document.createElement("span");
    small.className = "addr-opt-facts";
    small.textContent = detail;
    body.append(strong, small);
    label.append(radio, body);
    return label;
  }

  function setType(use) {
    const radio = Array.from(typeSet.querySelectorAll("input[type='radio']")).find((r) => r.value === typeValue(use));
    const current = typeSet.querySelector("input:checked");
    if (!radio || (current && current !== autoType)) return;   // klienta paša izvēli nemaina
    radio.checked = true;
    radio.dispatchEvent(new Event("change", { bubbles: true }));
    autoType = radio;
  }

  function resetCard() {
    if (cardCtl) cardCtl.abort();
    cardCtl = null;
    card.hidden = true;
    card.classList.remove("is-confirmed", "is-editing");
    editBox.hidden = true;
    editFields.forEach((field) => {
      field.value = "";
      field.dataset.vzd = "";
    });
    input.closest(".addr-label").hidden = false;
    hint.hidden = false;
    hint.textContent = hintText;
    typeSet.hidden = false;
    buildings = [];
    pickList.textContent = "";
    out("addressCad").value = "";
    setOut({});
    if (autoType) autoType.checked = false;
    autoType = null;
  }

  function fallback(message) {
    card.hidden = true;
    typeSet.hidden = false;
    if (message) {
      hint.textContent = message;
      say(message);
    }
  }

  async function choose(item) {
    window.clearTimeout(timer);
    if (searchCtl) searchCtl.abort();
    searchCtl = null;
    closeList();
    resetCard();
    input.value = item.address + (item.post ? ", " + item.post : "");
    out("addressCad").value = item.cad;
    if (dead) return;
    const ctl = (cardCtl = new AbortController());
    try {
      const { status, data } = await getJson(api + "?v=" + API_V + "&cad=" + encodeURIComponent(item.cad), CARD_MS, ctl);
      if (ctl !== cardCtl) return;
      if (status === 404 || (status === 200 && data && Array.isArray(data.buildings) && !data.buildings.length)) {
        return fallback(t.noBuilding);
      }
      if (status === 429) return fallback();   // limits: šo kartīti izlaiž, meklēšana paliek
      if (status !== 200 || !data || !Array.isArray(data.buildings)) {
        giveUp();
        return fallback();
      }
      showCard(item, data.buildings);
    } catch (error) {
      if (ctl !== cardCtl) return;
      giveUp();
      fallback();
    }
  }

  // Kartītes stāvokļi: "ask" (izvēlas / apstiprina), "edit" (labo 3 skaitļus), "done" (apstiprināts).
  function setState(state) {
    const many = buildings.length > 1;
    const picked = !many || Boolean(pickList.querySelector("input:checked"));
    const b = picked ? chosen() : null;
    if (state === "ask" && b) setType(b.use);   // "Ēkas veids" paslēpts, bet obligāts: aizpilda jau tagad
    card.classList.toggle("is-editing", state === "edit");
    card.classList.toggle("is-confirmed", state === "done");
    kicker.textContent = state === "edit" ? t.editTitle : state === "done" ? t.confirmed : kickerText;
    pick.hidden = !many || state === "done";
    pickTitle.hidden = state === "edit";
    pickHint.hidden = state === "edit";
    // Labojot redzama tikai izvēlētā ēka, lai skaidrs, kuru ēku labo.
    Array.from(pickList.children).forEach((label) => {
      label.hidden = state === "edit" && !label.querySelector("input").checked;
    });
    facts.hidden = state !== "done" && many;
    ask.hidden = state !== "ask" || !picked;
    fixButton.hidden = picked && !b;   // "Nezinu" — nav ko labot
    editBox.hidden = state !== "edit";
    change.hidden = state !== "done";
    refix.hidden = state !== "done" || !b;
    input.closest(".addr-label").hidden = state === "done";
    // Ar konkrētu ēku veidu jautā tikai labošanas lodziņā; čipi redzami tikai "Nezinu" gadījumā.
    typeSet.hidden = state === "ask" || Boolean(b);
  }

  function showCard(item, found) {
    buildings = found;
    cardAddress.textContent = input.value;
    pickList.textContent = "";
    if (found.length > 1) {
      pickTitle.textContent = t.pickTitle.replace("{n}", found.length);
      // Nekas nav iepriekš atzīmēts: klients pats izvēlas savu ēku (galvenā ēka saraksta augšā).
      found.forEach((b, i) => pickList.append(option(String(i), typeLabel(b.use), factsOf(b, false), false)));
      pickList.append(option("all", t.unknownBuilding, t.unknownHint, false));
      setOut({});
    } else {
      fillFromBuilding();
    }
    hint.hidden = true;
    setState("ask");
    card.hidden = false;
    say(kickerText + ": " + input.value);
    card.focus({ preventScroll: true });
    card.scrollIntoView({ block: "nearest", behavior: "smooth" });
  }

  function confirm() {
    const b = chosen();
    fillFromBuilding();
    if (b) setType(b.use);
    out("vzdConfirmed").value = "1";
    out("vzd").value = factsOrUnknown(b) + " — " + t.confirmed;
    setState("done");
    card.focus({ preventScroll: true });
  }

  // Izlabot datus: tikai tas, ko kartīte rāda (stāvi, platība, gads); pārējās rindas klients neredz, tās pārbauda eksperts.
  // Atver no kartītes ("Izlabot datus") vai no apstiprinātās kartītes ("Labot" blakus datiem).
  function fix() {
    const b = chosen();
    if (!b) return;
    editFrom = card.classList.contains("is-confirmed") ? "done" : "ask";
    editSnapshot = { facts: facts.textContent, kicker: kicker.textContent, confirmed: out("vzdConfirmed").value,
                     vzd: out("vzd").value, values: editFields.map((field) => field.value) };
    setType(b.use);
    const current = typeSet.querySelector("input:checked");
    snapshotType(current);
    if (!typeSelect.options.length) {
      typeRadios().forEach((r) => typeSelect.add(new Option(r.nextElementSibling.textContent, r.value)));
    }
    typeSelect.dataset.vzd = typeValue(b.use);
    typeSelect.value = current ? current.value : typeSelect.dataset.vzd;
    editFields.forEach((field) => {
      const value = b[field.dataset.addrEditField];
      let text = value == null ? "" : String(field.dataset.addrEditField === "area" ? Math.round(value) : value);
      if (text && (Number(text) < Number(field.min) || Number(text) > Number(field.max))) text = "";   // ārpus robežām
      field.dataset.vzd = text;
      if (field.value === "") field.value = field.dataset.vzd;   // iepriekšējie labojumi paliek
    });
    setState("edit");
    editFields[0].focus();
  }

  function finishEdit() {
    const b = chosen();
    const bad = editFields.find((field) => !field.checkValidity());
    if (bad) {
      bad.reportValidity();
      return;
    }
    const changed = editFields.filter((field) => field.value.trim() !== field.dataset.vzd).map((f) => f.dataset.addrEditField);
    const radio = typeRadios().find((r) => r.value === typeSelect.value);
    if (radio && !radio.checked) {
      radio.checked = true;
      radio.dispatchEvent(new Event("change", { bubbles: true }));
    }
    // Klienta izvēlēts veids nav "automātisks": adreses maiņa to nedrīkst noņemt.
    if (typeSelect.value !== typeSelect.dataset.vzd) autoType = null;
    const shown = Object.assign({}, b);
    if (typeSelect.value !== typeSelect.dataset.vzd) {
      changed.push("type");
      shown.typeText = typeSelect.selectedOptions[0].textContent;
    }
    editFields.forEach((field) => {
      shown[field.dataset.addrEditField] = field.value.trim() === "" ? null : Number(field.value);
    });
    out("vzdConfirmed").value = changed.length ? "0" : "1";
    out("vzd").value = factsOf(b) + " — " + (changed.length ? t.edited : t.confirmed);
    facts.textContent = factsOf(shown, true, changed);
    setState("done");
    if (changed.length) kicker.textContent = t.confirmedEdited;
    card.focus({ preventScroll: true });
  }

  function cancelEdit() {
    const snap = editSnapshot;
    editFields.forEach((field, i) => (field.value = snap ? snap.values[i] : ""));
    const before = snap && typeRadios().find((r) => r.value === snap.type);
    if (before) before.checked = true;
    setState(editFrom);
    if (editFrom === "done" && snap) {
      facts.textContent = snap.facts;
      kicker.textContent = snap.kicker;
      out("vzdConfirmed").value = snap.confirmed;
      out("vzd").value = snap.vzd;
    }
    card.focus({ preventScroll: true });
  }

  // --- events ------------------------------------------------------------------------------------------------------
  // Ja klients spiež "Tālāk", neizvēloties ēku, paslēptais obligātais "Ēkas veids" kļūst redzams (citādi kļūda būtu
  // neredzama un solis iestrēgtu).
  function revealType() {
    if (typeSet.hidden && !typeSet.querySelector("input:checked") && root.offsetParent) typeSet.hidden = false;
  }
  form.addEventListener("click", (event) => {
    if (event.target.closest("[data-next]")) revealType();
  }, true);
  form.addEventListener("keydown", (event) => {
    if (event.key === "Enter") revealType();
  }, true);
  // Nosūta tikai tos labojumus, kas atšķiras no VZD (capture: pirms pieteikums.js nolasa FormData).
  form.addEventListener("submit", () => {
    const same = editFields.filter((field) => !field.disabled && field.value.trim() === (field.dataset.vzd || ""));
    same.forEach((field) => (field.disabled = true));
    window.setTimeout(() => same.forEach((field) => (field.disabled = false)), 0);
  }, true);
  input.addEventListener("input", () => {
    window.clearTimeout(timer);
    if (out("addressCad").value) resetCard();
    const query = input.value.trim();
    if (dead || query.replace(/[^\p{L}\p{N}]/gu, "").length < 3) {
      if (searchCtl) searchCtl.abort();
      return closeList();
    }
    timer = window.setTimeout(() => search(query), 250);
  });

  input.addEventListener("keydown", (event) => {
    if (list.hidden) return;
    if (event.key === "ArrowDown" || event.key === "ArrowUp") {
      event.preventDefault();
      let next = active + (event.key === "ArrowDown" ? 1 : -1);   // -1 = atpakaļ laukā
      if (next >= items.length) next = -1;
      if (next < -1) next = items.length - 1;
      setActive(next);
    } else if (event.key === "Enter" && active >= 0) {
      event.preventDefault();
      event.stopPropagation();   // neļauj formai pāriet uz nākamo soli
      choose(items[active]);
    } else if (event.key === "Escape") {
      event.preventDefault();
      event.stopPropagation();
      closeList();
    }
  });

  input.addEventListener("blur", () => window.setTimeout(closeList, 150));
  list.addEventListener("mousedown", (event) => event.preventDefault());   // fokuss paliek laukā
  list.addEventListener("click", (event) => {
    const li = event.target.closest("[role='option']");
    if (li) choose(items[Array.from(list.children).indexOf(li)]);
  });
  pickList.addEventListener("change", () => {
    fillFromBuilding();
    setState("ask");
  });
  $("[data-addr-ok]").addEventListener("click", confirm);
  fixButton.addEventListener("click", fix);
  refix.addEventListener("click", fix);
  $("[data-addr-done]").addEventListener("click", finishEdit);
  $("[data-addr-cancel]").addEventListener("click", cancelEdit);
  change.addEventListener("click", () => {
    resetCard();
    input.value = "";
    input.focus();
  });
  typeSet.addEventListener("change", (event) => {
    if (event.isTrusted) autoType = null;   // klients pats izvēlējās veidu
  });
})();
