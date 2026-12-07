/*
  Pakāpeniskā pieteikuma forma (kontakti/#konsultacijas).
  - Teksti un apakšpakalpojumi: <script type="application/json" id="request-form-config"> lapā.
  - Iesniegšana: formas atribūts data-endpoint (/php/pieteikums.php): izveidot pieteikumu → augšupielādēt katru failu
    atsevišķi → pabeigt. Ja data-endpoint ir tukšs, forma atver e-pasta programmu ar sagatavotu vēstuli uz data-mailto adresi.
  - Turnstile: data-turnstile-key; ja tukšs, skripts netiek ielādēts.
  - Pakalpojumu var iepriekš izvēlēties ar saiti: kontakti/index.html?pakalpojums=apsekosana#konsultacijas
*/
(function () {
  "use strict";

  const form = document.querySelector("[data-request-form]");
  if (!form) return;

  let config;
  try {
    config = JSON.parse(document.getElementById(form.dataset.config).textContent);
  } catch (error) {
    return;
  }

  const t = config.text;
  const find = (selector) => form.querySelector(selector);
  const steps = Array.from(form.querySelectorAll("[data-step]"));
  const last = steps.length - 1;
  const status = find("[data-request-status]");
  const progress = find("[data-progress]");
  const progressLabel = find("[data-progress-label]");
  const progressBar = find("[data-progress-bar]");
  const backButton = find("[data-back]");
  const nextButton = find("[data-next]");
  const submitButton = find("[data-submit]");
  const subGrid = find("[data-subservices]");
  const subTitle = find("[data-subservice-title]");
  const step3Title = find("[data-step3-title]");
  const summary = find("[data-summary]");
  const fileInput = find("[data-file-input]");
  const fileSummary = find("[data-file-summary]");
  const field = (name) => form.elements.namedItem(name);
  const done = document.querySelector("[data-request-done]");
  const reduceMotion = window.matchMedia("(prefers-reduced-motion: reduce)").matches;
  const maxFileBytes = 10 * 1024 * 1024;
  const maxFiles = 20;
  const keyName = "jebRequestKey";
  const allowedExtensions = ["pdf", "jpg", "jpeg", "png", "heic"];
  const pricing = config.pricing || { show: false, tierDays: { steidzamiMax: 1, ekspressMax: 5 } };

  let current = 0;
  let renderedFor = "";
  let pointerChoice = false;
  let advanceTimer = 0;
  let serverWaiver = false;   // server asked for the waiver: keep the box until "when"/date changes (device-date fallback can disagree with Riga)

  const selectedService = () => find("input[name='service']:checked");
  const selectedType = () => find("input[name='serviceType']:checked");
  const isTraining = () => selectedService()?.dataset.key === "apmacibas";

  // "Kad?": datumi pēc Rīgas laika; dienu starpība UTC dienās (bez vasaras laika kļūdas). Formāti: GGGG-MM-DD vai DD.MM.GGGG.
  const rigaToday = () => {
    const local = new Date();
    const fallback = `${local.getFullYear()}-${String(local.getMonth() + 1).padStart(2, "0")}-${String(local.getDate()).padStart(2, "0")}`;
    try {
      const p = Object.fromEntries(
        new Intl.DateTimeFormat("en", { timeZone: "Europe/Riga", year: "numeric", month: "2-digit", day: "2-digit" })
          .formatToParts(local).map((x) => [x.type, x.value])
      );
      const text = `${p.year}-${p.month}-${p.day}`;
      return /^\d{4}-\d{2}-\d{2}$/.test(text) ? text : fallback;
    } catch (error) {
      return fallback;   // vecs pārlūks bez Intl laika joslām: vietējais datums
    }
  };
  const dayNumber = (iso) => Date.UTC(+iso.slice(0, 4), +iso.slice(5, 7) - 1, +iso.slice(8, 10)) / 86400000;
  const addDays = (iso, n) => new Date((dayNumber(iso) + n) * 86400000).toISOString().slice(0, 10);
  function parseDate(value) {
    const text = String(value || "").trim();
    const m = /^(\d{4})-(\d{2})-(\d{2})$/.exec(text) || /^(\d{2})\.(\d{2})\.(\d{4})$/.exec(text);
    if (!m) return "";
    const [y, mo, d] = text.includes("-") ? [m[1], m[2], m[3]] : [m[3], m[2], m[1]];
    const date = new Date(Date.UTC(+y, +mo - 1, +d));
    const ok = date.getUTCFullYear() === +y && date.getUTCMonth() === +mo - 1 && date.getUTCDate() === +d;
    return ok ? `${y}-${mo}-${d}` : "";
  }
  const tierKey = (lead) =>
    lead <= pricing.tierDays.steidzamiMax ? "Steidzami" : lead <= pricing.tierDays.ekspressMax ? "Ekspress" : "Standarta";

  function setStatus(message, type) {
    status.textContent = message || "";
    status.classList.remove("error", "success");
    if (type) status.classList.add(type);
  }

  function renderSubservices() {
    const service = selectedService();
    if (!service) return;
    subTitle.textContent = service.value;
    if (renderedFor === service.dataset.key) return;
    renderedFor = service.dataset.key;
    const options = (config.subs[renderedFor] || []).slice();
    if (renderedFor !== "cits") options.push(t.unsure);
    subGrid.textContent = "";
    options.forEach((text) => {
      const label = document.createElement("label");
      label.className = "choice-tile choice-tile--compact";
      const input = document.createElement("input");
      input.type = "radio";
      input.name = "serviceType";
      input.value = text;
      input.required = true;
      const body = document.createElement("span");
      body.className = "choice-body";
      const check = document.createElement("span");
      check.className = "choice-check";
      check.setAttribute("aria-hidden", "true");
      const title = document.createElement("span");
      title.className = "choice-title";
      title.textContent = text;
      body.append(check, title);
      label.append(input, body);
      subGrid.append(label);
    });
  }

  // 3. solis: apmācībām jautā par dalībniekiem, pārējiem pakalpojumiem par objektu.
  function applyVariant() {
    const variant = isTraining() ? "training" : "object";
    form.querySelectorAll("[data-variant]").forEach((block) => {
      const active = block.dataset.variant === variant;
      block.hidden = !active;
      block.querySelectorAll("input, select, textarea").forEach((input) => {
        input.disabled = !active;
      });
    });
    step3Title.textContent = isTraining() ? t.step3Training : t.step3Object;
    applyConditional();
  }

  // "Pircējs" only for pre-purchase inspection (compared by data-key, never by the translated value);
  // the renovation year only after "Jā". Hidden choices are disabled, so they are neither validated nor posted.
  function applyConditional() {
    const object = !isTraining();
    const buyer = find("[data-role-buyer] input");
    const buyerOk = object && selectedService()?.dataset.key === "pirms-iegades";
    buyer.closest("label").hidden = !buyerOk;
    buyer.disabled = !buyerOk;
    if (!buyerOk) buyer.checked = false;
    const yearBox = find("[data-renov-year]");
    const year = yearBox.querySelector("input");
    const yes = object && find("input[name='renovated']:checked")?.dataset.key === "yes";
    yearBox.hidden = !yes;
    year.disabled = !yes;
    if (!yes) year.value = "";

    // "Kad?": datuma lauks tikai pie "Konkrētā datumā"; atteikuma atzīme, ja apmeklējums var notikt 14 dienu laikā.
    const when = object ? find("input[name='when']:checked")?.value : "";
    const dateBox = find("[data-when-date]");
    const dateInput = dateBox.querySelector("input");
    const isDate = when === "date";
    dateBox.hidden = !isDate;
    dateInput.disabled = !isDate;
    if (!isDate) dateInput.value = "";
    const today = rigaToday();
    dateInput.min = today;
    dateInput.max = addDays(today, 90);
    const iso = isDate ? parseDate(dateInput.value) : "";
    const lead = iso ? dayNumber(iso) - dayNumber(today) : null;
    const waiverBox = find("[data-waiver]");
    const waiver = waiverBox.querySelector("input");
    const needWaiver = object && (serverWaiver || when === "asap" || when === "flex" || (isDate && (lead === null || lead <= 14)));
    waiverBox.hidden = !needWaiver;
    waiver.disabled = !needWaiver;
    if (!needWaiver) { waiver.checked = false; clearError(waiver); }
    if (!isDate) clearError(dateInput);
    const key = when === "asap" ? "Steidzami" : when === "flex" ? "Elastigs" : lead !== null && lead >= 0 && lead <= 90 ? tierKey(lead) : "";
    const hint = find("[data-when-hint]");
    const price = key && pricing.show && pricing.prices ? pricing.prices[key.toLowerCase()] : null;
    hint.textContent = key ? t["tier" + key] + (price ? " · " + price + " €" : "") : "";
  }

  function stepName(index) {
    return index === 2 && isTraining() ? t.trainingStepName : t.stepNames[index];
  }

  function goTo(index, moveFocus) {
    window.clearTimeout(advanceTimer);
    current = index;
    steps.forEach((step, i) => {
      step.hidden = i !== index;
    });
    backButton.hidden = index === 0;
    nextButton.hidden = index === last;
    submitButton.hidden = index !== last;
    progressLabel.textContent =
      t.stepOf.replace("{n}", index + 1).replace("{total}", steps.length) + " · " + stepName(index);
    progressBar.style.width = ((index + 1) / steps.length) * 100 + "%";
    if (index === last) {
      loadTurnstile();
      summary.textContent = [selectedService()?.value, selectedType()?.value].filter(Boolean).join(" · ");
    }
    setStatus("");
    clearAllErrors();
    if (moveFocus) {
      const top = progress.getBoundingClientRect().top;
      if (top < 90 || top > window.innerHeight * 0.5) {
        progress.scrollIntoView({ block: "start", behavior: reduceMotion ? "auto" : "smooth" });
      }
      steps[index].querySelector("h3").focus({ preventScroll: true });
    }
  }

  function checkFiles() {
    const files = Array.from(fileInput.files || []);
    const invalid = files.filter(
      (file) => !allowedExtensions.includes((file.name.split(".").pop() || "").toLowerCase())
    );
    if (invalid.length) return t.invalidType + " " + invalid.map((file) => file.name).join(", ");
    if (files.length > maxFiles) return t.errors.too_many_files;
    return "";
  }

  // Kļūdas teksts parādās tieši zem attiecīgā lauka vai izvēļu grupas.
  function relatedInputs(input) {
    if (input.type === "radio") return Array.from(form.querySelectorAll(`input[name="${input.name}"]`));
    if (input.name === "phone" || input.name === "email") return [field("phone"), field("email")];
    return [input];
  }

  function errorHostFor(input) {
    if (input.type === "radio") return input.closest(".request-fieldset") || input.closest("[role='radiogroup']");
    if (input.name === "phone" || input.name === "email") return input.closest(".request-contact-grid");
    return input.closest("label") || input;
  }

  function clearError(input) {
    relatedInputs(input).forEach((el) => el.removeAttribute("aria-invalid"));
    const note = errorHostFor(input)?.nextElementSibling;
    if (note && note.hasAttribute("data-field-error")) note.remove();
  }

  function clearAllErrors() {
    form.querySelectorAll("[data-field-error]").forEach((note) => note.remove());
    form.querySelectorAll("[aria-invalid]").forEach((el) => el.removeAttribute("aria-invalid"));
  }

  function fail(input, message) {
    if (!input) {
      setStatus(message, "error");
      return false;
    }
    clearError(input);
    relatedInputs(input).forEach((el) => el.setAttribute("aria-invalid", "true"));
    const note = document.createElement("p");
    note.className = "field-error";
    note.setAttribute("data-field-error", "");
    note.setAttribute("role", "alert");
    note.textContent = message;
    errorHostFor(input).insertAdjacentElement("afterend", note);
    input.focus();
    return false;
  }

  function validateStep(index) {
    clearAllErrors();
    const inputs = Array.from(steps[index].querySelectorAll("input, select, textarea")).filter(
      (input) => !input.disabled && input.type !== "hidden" && input.type !== "file"
    );
    for (const input of inputs) {
      if (input.type === "checkbox" || input.name === "preferredDate" || input.checkValidity()) continue;
      if (input.name === "when") return fail(input, t.whenRequired);
      if (input.type === "radio") return fail(input, t.chooseOne);
      if (input.type === "email") return fail(input, t.invalidEmail);
      return fail(input, t.required);
    }
    if (index === 2 && !isTraining()) {
      applyConditional();   // min/max un atzīme pēc šodienas datuma
      const date = field("preferredDate");
      if (!date.disabled) {
        const iso = parseDate(date.value);
        const lead = iso ? dayNumber(iso) - dayNumber(rigaToday()) : -1;
        if (!(lead >= 0 && lead <= 90)) return fail(date, t.dateInvalid);   // arī NaN
      }
      const waiver = field("waiver");
      if (!waiver.disabled && !waiver.checked) return fail(waiver, t.waiverRequired);
    }
    if (index === last) {
      const phone = field("phone");
      const email = field("email");
      if (!phone.value.trim() && !email.value.trim()) return fail(phone, t.contactRequired);
      if (phone.value.trim() && phone.value.replace(/\D/g, "").length < 6) return fail(phone, t.invalidPhone);
      const fileError = checkFiles();
      if (fileError) return fail(null, fileError);
    }
    return true;
  }

  function next() {
    window.clearTimeout(advanceTimer);
    if (!validateStep(current)) return;
    if (current === 0) {
      renderSubservices();
      applyVariant();
    }
    if (current < last) goTo(current + 1, true);
  }

  function buildSubject() {
    const type = selectedType()?.value;
    return [
      t.subjectPrefix + ": " + (selectedService()?.value || ""),
      type && type !== t.unsure ? type : "",
      field("name").value.trim(),
    ]
      .filter(Boolean)
      .join(" · ");
  }

  function describe(data) {
    return Object.keys(config.labels)
      .map((key) => {
        let value = data.get(key);
        if (key === "when" && value) value = find("input[name='when']:checked")?.nextElementSibling?.textContent;
        return typeof value === "string" && value.trim() ? config.labels[key] + ": " + value.trim() : "";
      })
      .filter(Boolean)
      .join("\n");
  }

  function showDone() {
    form.hidden = true;
    done.hidden = false;
    done.scrollIntoView({ block: "center", behavior: reduceMotion ? "auto" : "smooth" });
    done.focus({ preventScroll: true });
  }

  nextButton.addEventListener("click", next);
  backButton.addEventListener("click", () => goTo(Math.max(0, current - 1), true));
  find("[data-edit]").addEventListener("click", () => goTo(0, true));

  // Ar peli vai pirkstu izvēlēta kartīte uzreiz ved uz nākamo soli.
  // Ar klaviatūru (bultiņas) izvēle tikai atzīmē variantu; tālāk ar pogu vai Enter.
  form.addEventListener("pointerdown", (event) => {
    pointerChoice = Boolean(event.target.closest(".choice-tile"));
  });
  form.addEventListener("keydown", (event) => {
    pointerChoice = false;
    if (event.key === "Enter" && current < last && event.target.tagName === "INPUT") {
      event.preventDefault();
      next();
    }
  });
  form.addEventListener("click", (event) => {
    const input = event.target;
    if (!(input instanceof HTMLInputElement) || input.type !== "radio" || !pointerChoice) return;
    if (input.name !== "service" && input.name !== "serviceType") return;
    pointerChoice = false;
    window.clearTimeout(advanceTimer);
    advanceTimer = window.setTimeout(next, 220);
  });

  form.addEventListener("change", (event) => {
    const input = event.target;
    if (input.type === "radio" || input.type === "checkbox") clearError(input);
    if (input.name === "service") applyVariant();
    if (input.name === "when" || input.name === "preferredDate") serverWaiver = false;
    if (input.name === "renovated" || input.name === "when" || input.name === "preferredDate") applyConditional();
    if (input === fileInput) {
      const files = Array.from(fileInput.files || []);
      const error = checkFiles();
      const count = files.length;
      const word = count % 10 === 1 && count % 100 !== 11 ? t.fileOne : t.fileMany;
      const totalMb = (files.reduce((sum, file) => sum + file.size, 0) / 1024 / 1024).toFixed(1);
      fileSummary.textContent = error || (count ? `${count} ${word}, ${totalMb} MB ${t.total}.` : "");
      fileSummary.className = "file-summary" + (error ? " error" : "");
    }
    if (status.classList.contains("error")) setStatus("");
  });
  form.addEventListener("input", (event) => {
    const input = event.target;
    if (input.type !== "radio" && input.type !== "checkbox" && input.hasAttribute("aria-invalid")) clearError(input);
    if (input.name === "preferredDate") applyConditional();
  });

  // ---- Turnstile: logrīks tiek ielādēts un izpildīts tikai pēdējā solī
  let tsWidget = null;
  let tsToken = "";
  let tsWaiters = [];
  const tsFlush = (value) => tsWaiters.splice(0).forEach((resolve) => resolve(value));
  function renewTurnstile() {
    tsToken = "";
    if (window.turnstile && typeof tsWidget === "string") {
      window.turnstile.reset(tsWidget);
      window.turnstile.execute(tsWidget);
    }
  }
  function loadTurnstile() {
    const siteKey = form.dataset.turnstileKey;
    if (!siteKey || tsWidget !== null) return;
    tsWidget = "";
    const start = () => {
      tsWidget = window.turnstile.render(find("[data-turnstile]"), {
        sitekey: siteKey,
        action: "request",
        execution: "execute",
        appearance: "interaction-only",
        callback: (token) => { tsToken = token; tsFlush(token); },
        "error-callback": () => tsFlush(""),
        "expired-callback": renewTurnstile,
      });
      window.turnstile.execute(tsWidget);
    };
    if (window.turnstile) return start();
    const script = document.createElement("script");
    script.src = "https://challenges.cloudflare.com/turnstile/v0/api.js?render=explicit";
    script.async = true;
    script.onload = start;
    script.onerror = () => tsFlush("");
    document.head.append(script);
  }
  // Atslēgas nav vai pārbaude kavējas: serveris pieņem pieteikumu kā "nepārbaudītu".
  function turnstileToken() {
    if (!form.dataset.turnstileKey || tsToken) return Promise.resolve(tsToken);
    loadTurnstile();
    return new Promise((resolve) => {
      tsWaiters.push(resolve);
      window.setTimeout(() => tsFlush(tsToken), 8000);
    });
  }

  // ---- Iesniegšana: izveidot → augšupielādēt failus pa vienam → pabeigt
  const sleep = (ms) => new Promise((resolve) => window.setTimeout(resolve, ms));
  const randomKey = () => Array.from(crypto.getRandomValues(new Uint8Array(16)), (b) => b.toString(16).padStart(2, "0")).join("");
  // Atslēga piesaistīta pieteikuma saturam: mainīti dati → jauna atslēga (citādi serveris paturētu vecos datus).
  let memoryKey = null;
  function signature(fields) {
    const text = JSON.stringify(Object.keys(fields).filter((k) => k !== "turnstile").sort().map((k) => [k, fields[k]]));
    let h = 0x811c9dc5;
    for (let i = 0; i < text.length; i++) h = Math.imul(h ^ text.charCodeAt(i), 0x01000193) >>> 0;
    return h.toString(16);
  }
  function submissionKey(fields) {
    const sig = signature(fields);
    let saved = memoryKey;
    try { saved = JSON.parse(sessionStorage.getItem(keyName) || "null"); } catch (error) { /* tālāk: atmiņa */ }
    if (saved && saved.sig === sig && saved.key) return saved.key;
    memoryKey = { key: randomKey(), sig };
    try { sessionStorage.setItem(keyName, JSON.stringify(memoryKey)); } catch (error) { /* tikai atmiņā */ }
    return memoryKey.key;
  }
  function forgetKey() {
    memoryKey = null;
    try { sessionStorage.removeItem(keyName); } catch (error) { /* nav svarīgi */ }
  }

  async function api(action, fields, token, file) {
    const body = new FormData();
    body.set("action", action);
    Object.keys(fields).forEach((key) => body.set(key, fields[key]));
    if (file) body.set("file", file, "foto");
    try {
      const response = await fetch(endpoint(), {
        method: "POST",
        body,
        headers: Object.assign({ Accept: "application/json" }, token ? { "X-Upload-Token": token } : {}),
      });
      let json = null;
      try { json = await response.json(); } catch (error) { /* nav JSON */ }
      const ok = response.ok && Boolean(json && json.ok);
      return { ok, status: response.status, error: ok ? "" : (json && json.error) || (response.status === 413 ? "too_large" : "server"), body: json || {} };
    } catch (error) {
      return { ok: false, status: 0, error: "network", body: {} };
    }
  }
  const endpoint = () => (form.dataset.endpoint || "").trim();

  function showError(code, id) {
    const text = (t.errors[code] || t.errors.server) + (id ? " " + t.requestId.replace("{id}", id) : "");
    const target = { name_required: "name", contact_required: "phone", invalid_phone: "phone", invalid_email: "email" }[code];
    if (target) return fail(field(target), text);
    const whenTarget = { when_required: "when", date_invalid: "preferredDate", waiver_required: "waiver" }[code];
    if (whenTarget) {
      goTo(2, false);
      if (code === "waiver_required") {   // serveris prasa atzīmi vienmēr: parādām un ieslēdzam
        serverWaiver = true;
        const box = find("[data-waiver]");
        box.hidden = false;
        box.querySelector("input").disabled = false;
      }
      return fail(find(`input[name='${whenTarget}']`), text);
    }
    setStatus(text, "error");
    status.setAttribute("role", "alert");
    status.tabIndex = -1;
    status.focus();
    if (["server", "network", "no_space", "busy", "captcha"].includes(code) && !id) {
      const link = document.createElement("a");
      link.href = "mailto:" + form.dataset.mailto + "?subject=" + encodeURIComponent(buildSubject()) + "&body=" + encodeURIComponent(describe(new FormData(form)));
      link.textContent = " " + t.mailtoLink;
      status.append(link);
    }
    return false;
  }

  // Jautājums ar pogām (piem., "sūtīt bez šī foto"); atgriež izvēlētās pogas indeksu.
  function choose(message, labels) {
    return new Promise((resolve) => {
      setStatus(message, "error");
      status.setAttribute("role", "alert");
      labels.forEach((label, index) => {
        const button = document.createElement("button");
        button.type = "button";
        button.className = "button secondary";
        button.textContent = label;
        button.addEventListener("click", () => { setStatus(""); resolve(index); });
        status.append(" ", button);
      });
      status.tabIndex = -1;
      status.focus();
    });
  }

  // Foto samazina pārlūkā (~2000 px JPEG); HEIC un PDF – oriģināls. Neizdodas (piem., iOS) → oriģināls, ja ≤ 10 MB.
  async function prepare(file) {
    const isImage = /^image\/(jpeg|png)$/.test(file.type) || /\.(jpe?g|png)$/i.test(file.name);
    if (isImage) {
      try {
        const url = URL.createObjectURL(file);
        const image = new Image();
        image.src = url;
        await image.decode();
        const scale = Math.min(1, 2000 / Math.max(image.naturalWidth, image.naturalHeight));
        const canvas = document.createElement("canvas");
        canvas.width = Math.max(1, Math.round(image.naturalWidth * scale));
        canvas.height = Math.max(1, Math.round(image.naturalHeight * scale));
        const context = canvas.getContext("2d");
        context.fillStyle = "#fff";
        context.fillRect(0, 0, canvas.width, canvas.height);
        context.drawImage(image, 0, 0, canvas.width, canvas.height);
        URL.revokeObjectURL(url);
        const blob = await new Promise((resolve) => canvas.toBlob(resolve, "image/jpeg", 0.78));
        if (blob && blob.size > 0 && (blob.size < file.size || file.type !== "image/jpeg")) return blob;
      } catch (error) { /* tālāk: oriģināls */ }
    }
    return file.size <= maxFileBytes ? file : null;
  }

  // Izveido pieteikumu (vai ar to pašu atslēgu atjauno marķieri); atbilde: { ok, body: { id, token, status } }.
  function createRequest(fields) {
    return api("create", Object.assign({ key: submissionKey(fields) }, fields));
  }

  async function uploadFile(ctx, blob, n, fields) {
    for (let attempt = 0; attempt < 3; attempt++) {
      if (attempt) await sleep(800 * 2 ** (attempt - 1));
      let result = await api("upload", { id: ctx.id, n }, ctx.token, blob);
      if (result.status === 401) {   // marķieris nomainīts: tā pati atslēga → jauns marķieris
        const again = await createRequest(fields);
        if (again.ok && again.body.status === "received") return "received";   // jau saglabāts (nepilns)
        if (again.ok && again.body.token) {
          ctx.token = again.body.token;
          result = await api("upload", { id: ctx.id, n }, ctx.token, blob);
        }
      }
      if (result.ok) return "";
      if (["bad_type", "file_too_large", "total_too_large", "too_many_files", "closed", "no_space", "too_large"].includes(result.error)) return result.error;
    }
    return "failed";
  }

  async function sendRequest(data) {
    const fields = {};
    data.forEach((value, key) => {
      if (typeof value === "string" && value.trim() && key !== "files[]" && key !== "website") fields[key] = value;
    });
    fields.turnstile = await turnstileToken();
    const created = await createRequest(fields);
    if (!created.ok) {
      renewTurnstile();   // marķieris ir vienreizējs
      return showError(created.error);
    }
    delete fields.turnstile;
    const ctx = { id: created.body.id, token: created.body.token };
    let skipped = 0;
    if (created.body.status === "received") return finish(ctx.id);
    const files = Array.from(fileInput.files || []);
    for (let i = 0; i < files.length; i++) {
      setStatus(t.uploading.replace("{i}", i + 1).replace("{n}", files.length).replace("{name}", files[i].name));
      const blob = await prepare(files[i]);
      let problem = blob ? await uploadFile(ctx, blob, i + 1, fields) : "file_too_large";
      if (problem === "closed" || problem === "received") return finish(ctx.id);   // pieteikums jau saglabāts
      if (problem) {
        const message = t.fileFailed.replace("{name}", files[i].name).replace("{id}", ctx.id) + " " + (t.errors[problem] || "");
        await choose(message, [t.skipFile]);
        skipped++;
      }
    }
    setStatus(t.finishing);
    let last = null;
    for (let attempt = 0; attempt < 3; attempt++) {
      if (attempt) await sleep(800 * 2 ** (attempt - 1));
      last = await api("finalize", { id: ctx.id, skipped }, ctx.token);
      if (last.status === 401) {
        const again = await createRequest(fields);
        if (again.ok && again.body.status === "received") return finish(ctx.id);
        if (again.ok && again.body.token) { ctx.token = again.body.token; continue; }
      }
      if (last.ok || ["closed", "unauthorized"].includes(last.error)) break;
    }
    return last.ok || last.error === "closed" ? finish(ctx.id) : showError(last.error, ctx.id);
  }

  function finish(id) {
    forgetKey();
    const idBox = done.querySelector("[data-done-id]");
    if (idBox) {
      idBox.hidden = false;
      idBox.querySelector("strong").textContent = id;
    }
    showDone();
    return true;
  }

  let sending = false;
  form.addEventListener("submit", async (event) => {
    event.preventDefault();
    if (current !== last) {
      next();
      return;
    }
    if (sending) return;
    if (!isTraining() && !validateStep(2)) {   // šodiena varēja mainīties kopš 3. soļa
      goTo(2, true);
      validateStep(2);
      return;
    }
    if (!validateStep(last)) return;
    if (field("website").value) {
      showDone();
      return;
    }

    const data = new FormData(form);
    Array.from(data.keys()).forEach((key) => {
      if (data.getAll(key).every((value) => typeof value === "string" && !value.trim())) data.delete(key);
    });

    if (!endpoint()) {
      window.location.href =
        "mailto:" + form.dataset.mailto +
        "?subject=" + encodeURIComponent(buildSubject()) +
        "&body=" + encodeURIComponent(describe(data));
      setStatus(t.mailtoOpened + ((fileInput.files || []).length ? " " + t.mailtoFiles : ""), "success");
      return;
    }

    sending = true;
    submitButton.disabled = true;
    setStatus(t.sending);
    status.removeAttribute("role");
    try {
      await sendRequest(data);
    } catch (error) {
      showError("server");
    } finally {
      sending = false;
      submitButton.disabled = false;
    }
  });

  const preset = new URLSearchParams(window.location.search).get("pakalpojums");
  const presetInput = Array.from(form.querySelectorAll("input[name='service']")).find(
    (input) => input.dataset.key === preset
  );
  if (presetInput) {
    presetInput.checked = true;
    renderSubservices();
    applyVariant();
    goTo(1, false);
  } else {
    applyVariant();
    goTo(0, false);
  }
})();
