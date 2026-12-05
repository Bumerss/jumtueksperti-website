// Vienkāršs lokālais serveris priekšskatījumam: node tools/serve.cjs <mape> <ports>
// HTML netiek kešots (vienmēr jaunākā versija); fonti, attēli, CSS un JS tiek kešoti kā GitHub Pages,
// lai pārejas starp lapām izskatītos tāpat kā publiskajā vietnē (fonts nav jālejupielādē katrā lapā).
// CSS/JS failiem ir ?v=... versija, tāpēc pēc izmaiņām jāpalielina versija tools/build-lv.mjs.
const http = require("http");
const fs = require("fs");
const path = require("path");

const root = path.resolve(process.argv[2] || ".");
const port = Number(process.argv[3] || 4321);
const types = {
  ".html": "text/html; charset=utf-8", ".css": "text/css; charset=utf-8", ".js": "text/javascript; charset=utf-8",
  ".json": "application/json", ".png": "image/png", ".jpg": "image/jpeg", ".jpeg": "image/jpeg",
  ".svg": "image/svg+xml", ".webp": "image/webp", ".ico": "image/x-icon", ".xml": "application/xml", ".txt": "text/plain",
  ".woff2": "font/woff2", ".woff": "font/woff", ".pdf": "application/pdf",
};

// Adrešu meklēšanas tests: VZD_PROXY=http://127.0.0.1:8089 pārsūta /vzd-api.php uz PHP serveri (SSH tunelis uz
// bum-server). Bez VZD_PROXY /vzd-api.php atbild 404, tā var pārbaudīt formu, kad meklēšana nedarbojas.
const vzdProxy = process.env.VZD_PROXY;

http.createServer((req, res) => {
  if (vzdProxy && req.url.startsWith("/vzd-api.php")) {
    const up = http.get(vzdProxy + req.url, (r) => { res.writeHead(r.statusCode, r.headers); r.pipe(res); });
    up.on("error", () => { res.writeHead(502, { "Content-Type": "application/json" }); res.end('{"error":"proxy"}'); });
    return;
  }
  let rel;
  try { rel = decodeURIComponent(new URL(req.url, "http://x").pathname); } catch { res.writeHead(400); return res.end(); }
  let file = path.join(root, rel);
  if (!file.startsWith(root)) { res.writeHead(403); return res.end(); }
  if (fs.existsSync(file) && fs.statSync(file).isDirectory()) file = path.join(file, "index.html");
  fs.readFile(file, (err, buf) => {
    if (err) { res.writeHead(404, { "Content-Type": "text/plain" }); return res.end("404"); }
    const ext = path.extname(file).toLowerCase();
    const cache = ext === ".html" ? "no-cache" : "max-age=86400";
    res.writeHead(200, { "Content-Type": types[ext] || "application/octet-stream", "Cache-Control": cache });
    res.end(buf);
  });
}).listen(port, () => console.log(`Serving ${root} on http://localhost:${port}`));
