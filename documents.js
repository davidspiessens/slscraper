/**
 * Gedeelde opmaak voor de PDF-documenten van AFTER DARK (aankoopborderel,
 * leveringsbon), in de stijl van de facturen: logo, oranje hoek, gegevens
 * van AFTER DARK, titel met nummer en datum, en een blok voor de tegenpartij.
 * De PDF wordt gemaakt met Google Chrome (headless).
 */

const fs = require("fs");
const os = require("os");
const path = require("path");
const { execFileSync } = require("child_process");

const CHROME = "/Applications/Google Chrome.app/Contents/MacOS/Google Chrome";
const LOGO = path.join(__dirname, "assets", "after-dark-logo.png");
const TERMS_URL = "https://www.after-dark.be/algemene-voorwaarden/";

// Een optie die meer dan eens voorkomt (bv. --toestel A --toestel B) wordt een lijst.
function parseArgs(argv) {
  const args = {};
  for (let i = 0; i < argv.length; i++) {
    if (!argv[i].startsWith("--")) continue;
    const key = argv[i].slice(2);
    const value = argv[i + 1];
    args[key] = key in args ? [].concat(args[key], value) : value;
  }
  return args;
}

const esc = (s) =>
  String(s).replace(/[&<>"]/g, (c) => ({ "&": "&amp;", "<": "&lt;", ">": "&gt;", '"': "&quot;" })[c]);

const euro = (n) =>
  "€ " + Number(n).toLocaleString("nl-BE", { minimumFractionDigits: 2, maximumFractionDigits: 2 });

const dmy = (d) =>
  `${String(d.getDate()).padStart(2, "0")}-${String(d.getMonth() + 1).padStart(2, "0")}-${d.getFullYear()}`;

// Ingevulde waarde, of een stippellijn om met de hand in te vullen.
const field = (value, cls = "") =>
  value ? `<span class="val ${cls}">${esc(value)}</span>` : `<span class="blank ${cls}"></span>`;

const check = (on) => `<span class="box">${on ? "✕" : ""}</span>`;

const BASE_CSS = `
  @page { size: A4; margin: 0; }
  :root { --orange: #cc5500; --grey: #777; --line: #888; }
  * { box-sizing: border-box; }
  body { margin: 0; font-family: "PT Sans", Helvetica, Arial, sans-serif; font-size: 10.5pt; color: #111; }
  .page { position: relative; width: 210mm; height: 297mm; padding: 12mm 13mm 0 13mm; overflow: hidden; }
  .corner { position: absolute; top: 0; right: 0; width: 66mm; height: 45mm;
            background: var(--orange); clip-path: polygon(0 0, 100% 0, 100% 100%); }
  .logo { height: 7.5mm; display: block; }
  .company { font-weight: 700; font-size: 15pt; margin: 5mm 0 2mm; }
  .contact { color: var(--grey); line-height: 1.4; }
  .head { display: flex; justify-content: space-between; margin-top: 7mm; }
  h1 { color: var(--orange); font-weight: 400; font-size: 34pt; margin: 0; line-height: 1; }
  .nr { font-size: 17pt; margin: 4mm 0 2.5mm; }
  .meta td { padding: 0.6mm 0; } .meta td:first-child { width: 32mm; }
  .party { width: 84mm; }
  .party h2 { font-size: 15pt; margin: 0 0 3mm; }
  .party .row { display: flex; align-items: flex-end; margin-bottom: 2.3mm; }
  .party .lbl { width: 34mm; color: var(--grey); font-size: 9.5pt; flex: none; }
  .val { flex: 1; }
  .blank { flex: 1; display: inline-block; min-width: 30mm; border-bottom: 1px dotted var(--line); height: 4.5mm; }
  .box { display: inline-block; width: 3.6mm; height: 3.6mm; border: 1px solid #333; margin-right: 1.5mm;
         vertical-align: -0.5mm; font-size: 8pt; line-height: 3.4mm; text-align: center; }
  table.items { width: 100%; border-collapse: collapse; margin-top: 7mm; }
  .items th { text-align: left; padding: 0 0 2mm; border-bottom: 2px solid var(--line); }
  .items td { vertical-align: top; border-bottom: 1px solid #ccc; }
  .items .num { text-align: right; }
  .note { color: var(--grey); font-size: 9pt; }
  .sign { display: flex; justify-content: space-between; margin-top: 5mm; }
  .sign > div { width: 82mm; display: flex; flex-direction: column; }
  .sign .who { font-weight: 700; }
  .sign .hint { color: var(--grey); font-size: 9pt; min-height: 9mm; }
  .sign .space { height: 18mm; border-bottom: 1px solid var(--line); }
  .footer { position: absolute; left: 13mm; right: 13mm; bottom: 9mm; color: var(--grey); font-size: 8.5pt;
            border-top: 1px solid #ddd; padding-top: 2mm; }
`;

/**
 * Volledige HTML-pagina. `meta` is een lijst [label, waarde] onder het
 * nummer, `party` het blok rechts ({ title, rows: [[label, waarde]] }).
 */
function page({ title, nummer, meta = [], party, css = "", body, footer }) {
  const logo = "data:image/png;base64," + fs.readFileSync(LOGO).toString("base64");
  const metaRows = meta.map(([label, value]) => `<tr><td>${label}</td><td>${field(value)}</td></tr>`).join("");
  const partyRows = party.rows
    .map(([label, value]) => `<div class="row"><span class="lbl">${label}</span>${field(value)}</div>`)
    .join("\n      ");

  return `<!doctype html>
<html lang="nl"><head><meta charset="utf-8">
<title>${esc(title)} ${esc(nummer || "")}</title>
<link href="https://fonts.googleapis.com/css2?family=PT+Sans:wght@400;700&display=block" rel="stylesheet">
<style>${BASE_CSS}${css}</style></head>
<body><div class="page">
  <div class="corner"></div>
  <img class="logo" src="${logo}" alt="AFTER DARK">
  <div class="company">AFTER DARK</div>
  <div class="contact">David Spiessens<br>Marterdreef 4<br>2990 Wuustwezel<br>België<br>info@after-dark.be<br>0494915472<br>BE0806367136</div>

  <div class="head">
    <div>
      <h1>${esc(title)}</h1>
      <div class="nr"># ${nummer ? esc(nummer) : '<span class="blank" style="min-width:35mm"></span>'}</div>
      <table class="meta">${metaRows}</table>
    </div>
    <div class="party">
      <h2>${esc(party.title)}</h2>
      ${partyRows}
    </div>
  </div>
${body}
  <div class="footer">${footer}</div>
</div></body></html>`;
}

// Schrijft de HTML als PDF naar `out` en geeft het volledige pad terug.
function printPdf(html, out) {
  out = path.resolve(out);
  fs.mkdirSync(path.dirname(out), { recursive: true });
  const tmp = fs.mkdtempSync(path.join(os.tmpdir(), "afterdark-doc-"));
  const file = path.join(tmp, "document.html");
  fs.writeFileSync(file, html);
  try {
    execFileSync(CHROME, [
      "--headless",
      "--disable-gpu",
      "--no-pdf-header-footer",
      "--virtual-time-budget=5000",
      `--print-to-pdf=${out}`,
      "file://" + file,
    ], { stdio: "ignore" });
  } finally {
    fs.rmSync(tmp, { recursive: true, force: true });
  }
  return out;
}

module.exports = { TERMS_URL, parseArgs, esc, euro, dmy, field, check, page, printPdf };
