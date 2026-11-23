// Tulkošana no gatavas latviešu lapas: teksts, atribūti un JSON vērtības tiek aizstāti ar tulkojumu no kataloga,
// relatīvās saites pārrēķinātas uz angļu lapas atrašanās vietu. Lapu struktūra paliek tieši tāda pati kā latviešu valodā.
// Katalogs: tools/i18n/en.json  { "latviešu teksts": "English text" }. Trūkstošs tulkojums = būvēšanas kļūda.
import path from "node:path";

// Bloki, kuru saturu tulko kā vienu vienību (kopā ar iekšējiem <strong>, <a> u.c.), lai tulkojumā var mainīt vārdu secību.
const UNIT = new Set(["p", "li", "h1", "h2", "h3", "h4", "h5", "h6", "dt", "dd", "figcaption", "td", "th", "label", "button", "a", "legend", "summary", "small", "blockquote", "strong", "span", "option", "title"]);
// Vienībā drīkst būt tikai vienkāršs formatējums bez atribūtiem (<strong>, <em>, <br> …); citādi to sadala sīkāk.
const SIMPLE = /^(?:strong|em|b|i|br|small|abbr|span)$/;
const splitNeeded = (inner) => [...inner.matchAll(/<([a-zA-Z0-9]+)([^>]*)>/g)].some(([, n, attrs]) => !SIMPLE.test(n.toLowerCase()) || /\S/.test(attrs.replace(/\/$/, "")));
const TRANSLATE_ATTRS = ["alt", "title", "aria-label", "placeholder", "content", "value", "data-label"];
const LV_LETTERS = /[āčēģīķļņšūžĀČĒĢĪĶĻŅŠŪŽ]/;

export const norm = (s) => s.replace(/\s+/g, " ").trim();
const hasLetters = (s) => /\p{L}/u.test(s);

export function createTranslator(dict) {
  const missing = new Set();
  const used = new Set();
  const tr = (raw, { required = true } = {}) => {
    const key = norm(raw);
    if (!key || !hasLetters(key)) return raw;
    if (Object.prototype.hasOwnProperty.call(dict, key) && dict[key] !== "") { used.add(key); return keepSpace(raw, dict[key]); }
    if (required) missing.add(key);
    return raw;
  };
  const keepSpace = (raw, out) => (raw.match(/^\s*/)[0] ? " " : "") + out + (raw.match(/\s*$/)[0] ? " " : "");
  return { tr, missing, used };
}

// Vienkāršs HTML tokenizators ģenerētām (korektām) lapām.
function tokenize(html) {
  const out = [];
  const re = /<!--[\s\S]*?-->|<![^>]*>|<(script|style)\b[^>]*>[\s\S]*?<\/\1\s*>|<\/?[a-zA-Z][^>]*>|[^<]+/g;
  let m;
  while ((m = re.exec(html))) out.push(m[0]);
  return out;
}
const tagName = (t) => (t.match(/^<\/?([a-zA-Z0-9]+)/) || [])[1]?.toLowerCase();
const VOID = new Set(["br", "img", "input", "meta", "link", "hr", "source", "path", "circle", "rect", "line", "polyline", "polygon", "use", "ellipse", "wbr"]);

function translateAttrs(tag, tr) {
  return tag.replace(/\s([a-zA-Z-:]+)="([^"]*)"/g, (m, name, val) => {
    const n = name.toLowerCase();
    if (!TRANSLATE_ATTRS.includes(n)) return m;
    if (n === "content" && !/name="description"|property="og:(title|description|image:alt|site_name)"/.test(tag)) return m;
    if (n === "value" && !/<(input|option)\b/i.test(tag)) return m;
    if (n === "value" && /type="(hidden|email|tel|text|file|checkbox)"/.test(tag) && !/type="radio"/.test(tag)) return m;
    const unesc = val.replace(/&quot;/g, '"').replace(/&amp;/g, "&");
    const t = tr(unesc);
    return ` ${name}="${t === unesc ? val : t.trim().replace(/&/g, "&amp;").replace(/"/g, "&quot;")}"`;
  });
}

function translateJson(text, tr) {
  const walk = (v) => {
    if (typeof v === "string") return /^(https?:|mailto:|tel:|\/|#)/.test(v) || !hasLetters(v) ? v : tr(v, { required: LV_LETTERS.test(v) || /\s/.test(v) }).trim();
    if (Array.isArray(v)) return v.map(walk);
    if (v && typeof v === "object") return Object.fromEntries(Object.entries(v).map(([k, x]) => [k, k === "@type" || k === "@context" || k === "@id" ? x : walk(x)]));
    return v;
  };
  const indent = /\n\s/.test(text) ? 2 : 0;
  return JSON.stringify(walk(JSON.parse(text)), null, indent);
}

// Tulko string literāļus skriptos (tikai tos, kas ir katalogā vai satur latviešu burtus).
function translateScript(code, tr) {
  return code.replace(/"((?:[^"\\\n]|\\.)*)"/g, (m, s) => {
    if (!hasLetters(s) || !/\s|[āčēģīķļņšūž]/i.test(s) || /^[\w.#\[\]=:>\-\s,()*"']+$/.test(s) && !LV_LETTERS.test(s) && !/\s[a-zāčēģīķļņšūž]+\s/i.test(s)) return m;
    const val = JSON.parse(m);
    const t = tr(val, { required: LV_LETTERS.test(val) });
    return t === val ? m : JSON.stringify(t.trim());
  });
}

export function translateHtml(html, tr) {
  const toks = tokenize(html);
  const out = [];
  for (let i = 0; i < toks.length; i++) {
    const t = toks[i];
    if (t.startsWith("<!")) { out.push(t); continue; }
    if (/^<script\b/i.test(t)) {
      const open = t.match(/^<script\b[^>]*>/i)[0], body = t.slice(open.length, t.length - "</script>".length);
      if (/type="application\/(ld\+)?json"/.test(open)) out.push(open + translateJson(body, tr) + "</script>");
      else out.push(open + translateScript(body, tr) + "</script>");
      continue;
    }
    if (/^<style\b/i.test(t)) { out.push(t); continue; }
    if (t.startsWith("</")) { out.push(t); continue; }
    if (t.startsWith("<")) {
      const name = tagName(t);
      const tag = translateAttrs(t, tr);
      if (UNIT.has(name) && !t.endsWith("/>")) {
        // atrod atbilstošo aizvērošo tagu
        let depth = 0, j = i;
        for (; j < toks.length; j++) {
          const x = toks[j];
          if (x.startsWith("<!--") || /^<(script|style)\b/i.test(x)) continue;
          if (x.startsWith("</") && tagName(x) === name) { if (--depth === 0) break; }
          else if (x.startsWith("<") && !x.startsWith("</") && tagName(x) === name && !VOID.has(name)) depth++;
        }
        const inner = toks.slice(i + 1, j).join("");
        if (j < toks.length && !splitNeeded(inner) && hasLetters(inner.replace(/<[^>]+>/g, ""))) {
          // tulko visu vienību; iekšējo tagu atribūtus (piem. alt) arī
          const innerT = tr(inner);
          out.push(tag, innerT === inner ? translateHtml(inner, tr) : innerT, toks[j]);
          i = j;
          continue;
        }
      }
      out.push(tag);
      continue;
    }
    // teksta mezgls
    out.push(tr(t));
  }
  return out.join("");
}

// Pārrēķina relatīvās saites: no latviešu lapas vietas uz angļu lapas vietu; lapu adreses pārvērš pēc kartes.
export function relink(html, lvFile, enFile, mapPage) {
  const fromDir = path.posix.dirname(lvFile), toDir = path.posix.dirname(enFile);
  const fix = (url) => {
    if (!url || /^(?:[a-z]+:|\/\/|#|\/)/i.test(url)) return url;
    const [p, hash = ""] = url.split(/(?=#)/);
    const [pp, query = ""] = p.split(/(?=\?)/);
    if (!pp) return url;
    let target = path.posix.normalize(path.posix.join(fromDir, pp));
    target = mapPage(target) ?? target;
    let rel = path.posix.relative(toDir, target) || path.posix.basename(target);
    return rel + query + hash;
  };
  return html.replace(/(<(?:a|link|img|source|script|form|iframe|video|audio)\b[^>]*>)/gi, (tag) => {
    if (/data-lang-link/.test(tag)) return tag;
    return tag
      .replace(/\s(href|src|action|poster)="([^"]*)"/gi, (m, a, v) => ` ${a}="${fix(v)}"`)
      .replace(/\s(srcset)="([^"]*)"/gi, (m, a, v) => ` ${a}="${v.split(",").map((s) => { const [u, d] = s.trim().split(/\s+/); return fix(u) + (d ? " " + d : ""); }).join(", ")}"`);
  });
}
