/**
 * Verhuurcatalogus van AFTER DARK (PDF): alle gepubliceerde huurproducten van
 * after-dark.be (categorie Verhuur), live opgehaald via de WooCommerce REST
 * API, per categorie, met foto, naam, korte beschrijving en dagprijs (excl. en
 * incl. btw). Verkoopproducten staan er niet in. Opgezet zoals de verhuurcatalogus van Des Animaux:
 * cover, inhoud, en per hoofdcategorie pagina's met subcategorieën.
 *
 * - Elk product staat één keer in de catalogus, onder zijn primaire categorie
 *   (Yoast), anders de diepste categorie.
 * - Producten die niet op voorraad zijn of verborgen in de catalogus, worden
 *   overgeslagen.
 * - Geluid, Licht en Kabels hebben op de site geen subcategorieën; de catalogus deelt
 *   ze op via GROUPS (regels op de productnaam). Nieuwe producten die geen
 *   regel matchen, komen onder "Overige".
 * - Variabele producten (bv. kabels per lengte) tonen de prijs per variatie.
 * - De regel "Af te halen in Wuustwezel …" uit de korte beschrijving staat
 *   één keer op de inhoudspagina in plaats van bij elk product. Punten over
 *   wat inbegrepen is ("Inclusief flightcase/kabels/hoes …") worden weggelaten.
 * - Elke productkaart linkt naar de productpagina.
 *
 * Nodig in .env: WC_URL, WC_KEY, WC_SECRET.
 *
 * Uitvoeren:
 *     node catalogus.js                  (→ catalogi/after-dark-verhuurcatalogus-<datum>.pdf)
 *     node catalogus.js --out pad.pdf
 *     node catalogus.js --html pad.html  (bewaart ook de HTML, om de opmaak te bekijken)
 */

require("dotenv").config({ quiet: true });
const fs = require("fs");
const os = require("os");
const path = require("path");
const { parseArgs, esc, printPdf } = require("./documents");

const BASE = process.env.WC_URL;
const AUTH = "Basic " + Buffer.from(`${process.env.WC_KEY}:${process.env.WC_SECRET}`).toString("base64");
const LOGO = path.join(__dirname, "assets", "after-dark-logo.png");
const VAT = 1.21;
const RENTAL_ROOT = 61; // Verhuur

// Volgorde van de hoofdstukken en subcategorieën (slug zonder -huren/-kopen).
// Nieuwe categorieën komen achteraan, alfabetisch.
const ORDER = [
  "dj-gear", "dj-mixer", "dj-speler", "standalone-dj-controller", "dj-controller", "dj-fx",
  "dj-toebehoren", "retro-old-school-dj-gear", "geluid", "licht", "podium-truss-statieven", "kabels",
];

// Hoofdstukken zonder subcategorieën op de site, in de catalogus toch opgedeeld
// op basis van de productnaam (eerste regel die past; anders "Overige").
const GROUPS = {
  geluid: [
    ["Pakketten", /pakket|presentatieset/i],
    ["Luidsprekers", /luidspreker(?!statief)|subwoofer|\bsub\b/i],
    ["Mengtafels", /mengtafel|mixer/i],
    ["Microfoons", /micro/i],
    ["Toebehoren", /\bDI\b|bluetooth|statief|ontvanger/i],
  ],
  licht: [
    ["Pakketten", /pakket/i],
    ["Ledpars en uplighters", /ledpar|uplighter|tuinspot|cob|bar\b|spot/i],
    ["Sfeerverlichting en effecten", /spiegelbol|guirlande|prikkabel|laser|effect/i],
    ["DMX-sturing", /dmx|ledcon|wolfmix|transceiver|controller/i],
  ],
  kabels: [
    ["Elektriciteit", /stroom|schuko|powercon|tinybright/i],
    ["XLR", /xlr|dmx/i],
  ],
};

// Hoofdstukken die al hun producten tonen, ook die met een primaire categorie
// elders (bv. het podiumelement uit DJ toebehoren en de statieven uit Geluid).
const ALSO_SHOW = ["podium-truss-statieven"];
// Producten met deze naam krijgen in een ander hoofdstuk een verwijzing naar
// het hoofdstuk waar de bijhorende onderdelen staan.
const REFER = [[/podiumelement/i, "podium-truss-statieven", "Poten apart te huren: zie"]];

// Staffel huurperiode, zoals de "Toeslag huurperiode" in functions.php van het theme:
// per begonnen week na de eerste dag +0,5 × de dagprijs.
const STAFFEL = [
  ["1 dag", 1],
  ["Weekend of tot 1 week", 1.5],
  ["Tot 2 weken", 2],
  ["Tot 3 weken", 2.5],
];

// Vaste maten (mm) voor de paginering; dezelfde waarden staan in de CSS.
const CONTENT_H = 238; // ruimte voor kaarten onder de paginakop
const INTRO_H = 9; // intro onder de titel op de eerste pagina van een hoofdstuk
const SUBHEAD_H = 12; // balk met subcategorie + marge
const ROW_H = 47; // kaart (44) + tussenruimte (3)
const PKG_ROW_H = 75; // pakket over de volle breedte (72) + tussenruimte (3)

// Pakketten krijgen een brede kaart met de inhoud ("Dit omvat:" uit de beschrijving).
const isPackage = (name) => /pakket|presentatieset/i.test(name);

async function api(url) {
  const res = await fetch(BASE + url, { headers: { Authorization: AUTH } });
  const body = await res.json().catch(() => null);
  if (!res.ok) throw new Error(`GET ${url}: ${res.status} ${body ? body.message || JSON.stringify(body) : ""}`);
  return body;
}

async function all(url) {
  const out = [];
  for (let page = 1; ; page++) {
    const batch = await api(`${url}${url.includes("?") ? "&" : "?"}per_page=100&page=${page}`);
    out.push(...batch);
    if (batch.length < 100) return out;
  }
}

const decode = (s) =>
  String(s)
    .replace(/&amp;/g, "&").replace(/&#8211;/g, "–").replace(/&#8217;/g, "’").replace(/&quot;/g, '"')
    .replace(/&#(\d+);/g, (_, n) => String.fromCodePoint(Number(n))).replace(/&nbsp;/g, " ").replace(/&lt;/g, "<").replace(/&gt;/g, ">");

const stripTags = (s) => decode(String(s).replace(/<[^>]+>/g, " ")).replace(/\s+/g, " ").trim();

// "Pioneer DJM-A9 huren" → "Pioneer DJM-A9"; "Feestpakket 1 huren - tot 100 personen" → "Feestpakket 1 - tot 100 personen".
const cleanName = (s) => decode(s).replace(/\s+(huren|kopen)(?=\s*(-|$|in\s))/i, "").trim();
const cleanCat = (s) => decode(s).replace(/\s+(huren|kopen)$/i, "");
const baseSlug = (s) => s.replace(/-(huren|kopen)$/, "");

// Korte beschrijving → punten, zonder de afhaal-/leveringsregel (staat op de inhoudspagina)
// en zonder wat inbegrepen is.
function bullets(html) {
  let items = [...String(html).matchAll(/<li[^>]*>([\s\S]*?)<\/li>/gi)].map((m) => stripTags(m[1]));
  if (!items.length) items = stripTags(html).split(/(?<=\.)\s+/);
  return items
    .map((t) => t.replace(/,?\s*af te halen in Wuustwezel.*$/i, "").replace(/^Getest door AFTER DARK$/i, "Getest door AFTER DARK"))
    // Wat inbegrepen is (flightcase, kabels, hoes …) staat niet in de catalogus;
    // andere "Inclusief …" (bv. het Concorde-element bij de Technics) wel, als "Met …".
    .map((t) => (/^(inclusief|incl\.)\s/i.test(t) && !/kabel|flightcase|hoes|klem|draagtas|tas\b|case\b/i.test(t) ? t.replace(/^(inclusief|incl\.)\s+/i, "Met ") : t))
    .filter((t) => t && !/^(af te halen|geleverd op|inclusief|incl\.|inbegrepen)/i.test(t));
}

// Lijst onder "Dit omvat:" in de beschrijving, zonder kabels en flightcases.
function contents(html) {
  const m = String(html).match(/Dit omvat:?\s*(?:<\/p>)?\s*<ul[^>]*>([\s\S]*?)<\/ul>/i);
  if (!m) return [];
  return [...m[1].matchAll(/<li[^>]*>([\s\S]*?)<\/li>/gi)]
    .map((x) => stripTags(x[1]).replace(/,?\s*(in|met|incl\.?|inclusief)\s+(flightcase|hoes)\b/i, ""))
    .filter((t) => t && !/kabel|flightcase|voeding/i.test(t.replace(/^\d+\s*x\s*/i, "").split(/\s/)[0]) && !/^alle\b/i.test(t));
}

// € 95 of € 114,95: hele bedragen zonder decimalen, zoals in de catalogus van Des Animaux.
const money = (n) => {
  const v = Math.round(n * 100) / 100;
  return "€ " + v.toLocaleString("nl-BE", { minimumFractionDigits: Number.isInteger(v) ? 0 : 2, maximumFractionDigits: 2 });
};

const imgUrl = (img) => {
  if (!img) return null;
  const m = (img.srcset || "").match(/(\S+-400x400\.\w+)\s/);
  return m ? m[1] : img.src;
};

async function download(url, dir, i) {
  if (!url) return null;
  const res = await fetch(url);
  if (!res.ok) return null;
  const file = path.join(dir, `img-${i}${path.extname(new URL(url).pathname) || ".jpg"}`);
  fs.writeFileSync(file, Buffer.from(await res.arrayBuffer()));
  return "file://" + file;
}

const rank = (slug) => {
  const i = ORDER.indexOf(baseSlug(slug));
  return i < 0 ? ORDER.length : i;
};
const byOrder = (a, b) => rank(a.slug) - rank(b.slug) || a.name.localeCompare(b.name, "nl");

/** Bouwt de structuur: deel (verhuur) → hoofdstuk → groep → producten. */
async function load(imgDir) {
  const [products, cats] = await Promise.all([all("/wp-json/wc/v3/products?status=publish"), all("/wp-json/wc/v3/products/categories")]);
  const catById = new Map(cats.map((c) => [c.id, c]));
  const depth = (c) => (c.parent ? 1 + depth(catById.get(c.parent)) : 0);
  const ancestorAt = (c, d) => (depth(c) <= d ? c : ancestorAt(catById.get(c.parent), d));

  const visible = products.filter((p) => p.stock_status !== "outofstock" && !["hidden", "search"].includes(p.catalog_visibility));

  // Prijzen per variatie.
  await Promise.all(
    visible.filter((p) => p.type === "variable").map(async (p) => {
      const vars = await all(`/wp-json/wc/v3/products/${p.id}/variations`);
      p._varLabel = vars[0] ? vars[0].attributes.map((a) => a.name).join(" / ") : "";
      p._variations = vars
        .filter((v) => v.status === "publish" && v.price !== "")
        .map((v) => ({ label: v.attributes.map((a) => a.option).join(" "), price: Number(v.price), order: v.menu_order }))
        .sort((a, b) => a.order - b.order || a.price - b.price);
    }),
  );

  const parts = [
    { id: RENTAL_ROOT, key: "verhuur", title: "Verhuur", chapters: new Map() },
  ];
  let i = 0;
  const jobs = [];
  const items = [];
  for (const p of visible) {
    const ids = p.categories.map((c) => c.id).filter((id) => catById.has(id));
    const primary = Number((p.meta_data.find((m) => m.key === "_yoast_wpseo_primary_product_cat") || {}).value);
    const catId = ids.includes(primary) ? primary : ids.sort((a, b) => depth(catById.get(b)) - depth(catById.get(a)))[0];
    if (!catId) continue;
    const cat = catById.get(catId);
    const part = parts.find((pt) => pt.id === ancestorAt(cat, 0).id);
    if (!part) continue;
    // Zet het product in het hoofdstuk en de (sub)groep van categorie c.
    const place = (c, item) => {
      const chapterCat = ancestorAt(c, 1);
      const groupCat = depth(c) >= 2 ? ancestorAt(c, 2) : null;
      if (!part.chapters.has(chapterCat.id)) part.chapters.set(chapterCat.id, { cat: chapterCat, groups: new Map() });
      const groups = part.chapters.get(chapterCat.id).groups;
      let group = { key: 0, title: null, order: -1 };
      if (groupCat) group = { key: groupCat.id, title: cleanCat(groupCat.name), order: rank(groupCat.slug) };
      else if (GROUPS[baseSlug(chapterCat.slug)]) {
        const rules = GROUPS[baseSlug(chapterCat.slug)];
        const k = rules.findIndex(([, re]) => re.test(item.name));
        group = k < 0 ? { key: "overige", title: "Overige", order: rules.length } : { key: rules[k][0], title: rules[k][0], order: k };
      }
      if (!groups.has(group.key)) groups.set(group.key, { ...group, products: [] });
      groups.get(group.key).products.push(item);
      return baseSlug(chapterCat.slug);
    };

    const item = {
      name: cleanName(p.name),
      url: p.permalink,
      bullets: bullets(p.short_description),
      price: Number(p.price),
      variations: p._variations || null,
      varLabel: p._varLabel || "Variant",
      rental: part.key === "verhuur",
      pkg: isPackage(cleanName(p.name)),
      contents: isPackage(cleanName(p.name)) ? contents(p.description) : [],
      img: null,
    };
    const n = i++;
    jobs.push(download(imgUrl(p.images[0]), imgDir, n).then((src) => (item.img = src)).catch(() => null));
    const home = place(cat, item);
    items.push(item);
    // Ook tonen in de hoofdstukken uit ALSO_SHOW waar het product in zit.
    const shownIn = new Set([home]);
    for (const id of ids) {
      const c = catById.get(id);
      const slug = baseSlug(ancestorAt(c, 1).slug);
      if (depth(c) < 1 || shownIn.has(slug) || !ALSO_SHOW.includes(slug) || ancestorAt(c, 0).id !== part.id) continue;
      shownIn.add(slug);
      place(c, Object.create(item, { ref: { value: null } }));
    }
    const ref = REFER.find(([re, slug]) => re.test(item.name) && shownIn.has(slug) && slug !== home);
    if (ref) item.ref = { slug: ref[1], text: ref[2] };
  }
  await Promise.all(jobs);

  // Pakketten: bij elk onderdeel de foto van het product (zelfde merk en model).
  const words = (s) => s.toLowerCase().split(/[\s,]+/).filter(Boolean);
  for (const item of items.filter((x) => x.pkg)) {
    item.contents = item.contents.map((line) => {
      const lw = words(line.replace(/^\d+\s*x\s*/i, ""));
      let best = null;
      let bestN = 1;
      for (const o of items) {
        if (o.pkg || !o.img) continue;
        const ow = words(o.name);
        let k = 0;
        while (k < ow.length && k < lw.length && ow[k] === lw[k]) k++;
        if (k > bestN) [best, bestN] = [o, k];
      }
      return { text: line, img: best ? best.img : null };
    });
  }

  return parts
    .map((part) => ({
      ...part,
      chapters: [...part.chapters.values()]
        .sort((a, b) => byOrder(a.cat, b.cat))
        .map((ch) => ({
          title: cleanCat(ch.cat.name),
          slug: baseSlug(ch.cat.slug),
          groups: [...ch.groups.values()]
            // Producten rechtstreeks in het hoofdstuk eerst, dan de subcategorieën.
            .sort((a, b) => a.order - b.order || String(a.title).localeCompare(String(b.title), "nl"))
            .map((g) => ({
              title: g.title,
              products: g.products.sort((a, b) => a.name.localeCompare(b.name, "nl")),
            })),
        })),
    }))
    .filter((part) => part.chapters.length);
}

/** Verdeelt een hoofdstuk over pagina's: blokken zijn subkoppen en rijen van twee kaarten. */
function paginate(chapter) {
  const pages = [];
  let page = null;
  let room = 0;
  const newPage = () => {
    page = { blocks: [] };
    pages.push(page);
    room = CONTENT_H - (pages.length === 1 ? INTRO_H : 0);
  };
  newPage();
  for (const g of chapter.groups) {
    // Pakketten staan elk op een eigen, brede rij; de rest per twee.
    const rows = g.products.filter((p) => p.pkg).map((p) => [p]);
    const rest = g.products.filter((p) => !p.pkg);
    for (let i = 0; i < rest.length; i += 2) rows.push(rest.slice(i, i + 2));
    rows.forEach((row, i) => {
      const needHead = g.title && (i === 0 || page.lastGroup !== g);
      const rowH = row[0].pkg ? PKG_ROW_H : ROW_H;
      const need = rowH + (needHead ? SUBHEAD_H : 0);
      if (need > room) newPage();
      if (i === 0) g.page = pages.length - 1;
      if (g.title && (i === 0 || page.lastGroup !== g)) {
        page.blocks.push({ head: g.title + (i > 0 ? " (vervolg)" : ""), group: i === 0 ? g : null });
        room -= SUBHEAD_H;
      }
      page.blocks.push({ row });
      page.lastGroup = g;
      room -= rowH;
    });
  }
  return pages;
}

function priceHtml(p) {
  const unit = p.rental ? " <small>/ dag</small>" : "";
  if (p.variations && p.variations.length) {
    // Staffel: één rij per variatie (bv. lengte) met de prijs excl. en incl. btw.
    const rows = p.variations
      .map((v) => `<tr><td>${esc(v.label)}</td><td class="ex">${money(v.price)}</td><td>${money(v.price * VAT)}</td></tr>`)
      .join("");
    return `<table class="vars"><tr><th>${esc(p.varLabel)}</th><th>${p.rental ? "per dag excl." : "excl. btw"}</th><th>incl. btw</th></tr>${rows}</table>`;
  }
  return `<div class="price">${money(p.price)}${unit}<span class="incl">excl. btw · ${money(p.price * VAT)} incl. btw</span></div>`;
}

function packageCard(p) {
  return `<a class="card pkg" href="${esc(p.url)}">
    <div class="photo">${p.img ? `<img src="${esc(p.img)}" alt="">` : ""}</div>
    <div class="info">
      <div class="name">${esc(p.name)}</div>
      <ul>${p.bullets.map((b) => `<li>${esc(b)}</li>`).join("")}</ul>
      ${priceHtml(p)}
    </div>
    <div class="contents">
      <div class="lbl">Dit pakket omvat</div>
      <div class="parts">${p.contents
        .map((c) => `<div class="part"><span class="thumb">${c.img ? `<img src="${esc(c.img)}" alt="">` : ""}</span><span>${esc(c.text)}</span></div>`)
        .join("")}</div>
    </div>
  </a>`;
}

// Hoofdstukken per slug (titel, eerste pagina), voor verwijzingen; gevuld in render().
const CHAPTERS = {};

function card(p) {
  if (p.pkg) return packageCard(p);
  const max = (p.variations ? 1 : 3) - (p.name.length > 28 ? 1 : 0);
  return `<a class="card" href="${esc(p.url)}">
    <div class="photo">${p.img ? `<img src="${esc(p.img)}" alt="">` : ""}</div>
    <div class="info">
      <div class="name">${esc(p.name)}</div>
      <ul>${p.bullets.slice(0, max).map((b) => `<li>${esc(b)}</li>`).join("")}</ul>
      ${priceHtml(p)}
      ${p.ref && CHAPTERS[p.ref.slug] ? `<div class="note">${esc(p.ref.text)} ${esc(CHAPTERS[p.ref.slug].title)}, p. ${CHAPTERS[p.ref.slug].start}</div>` : ""}
    </div>
  </a>`;
}

const CSS = `
  @page { size: A4; margin: 0; }
  :root { --orange: #ce5400; --grey: #777; --dark: #111; }
  * { box-sizing: border-box; }
  body { margin: 0; font-family: "Open Sans", Helvetica, Arial, sans-serif; font-size: 9pt; color: #222; }
  a { color: inherit; text-decoration: none; }
  .page { position: relative; width: 210mm; height: 297mm; padding: 12mm 13mm 0; overflow: hidden; page-break-after: always; }
  .corner { position: absolute; top: 0; right: 0; width: 46mm; height: 30mm; background: var(--orange);
            clip-path: polygon(0 0, 100% 0, 100% 100%); }
  .top { height: 26mm; }
  .kicker { color: var(--orange); font-weight: 700; letter-spacing: 0.18em; font-size: 8.5pt; text-transform: uppercase; }
  h2 { font-weight: 800; font-size: 24pt; text-transform: uppercase; margin: 1mm 0 0; line-height: 1.05; color: var(--dark); }
  .intro { height: ${INTRO_H}mm; color: var(--grey); margin-top: -1mm; }
  .subhead { height: 8mm; margin-bottom: ${SUBHEAD_H - 8}mm; background: var(--dark); color: #fff; font-weight: 700;
             font-size: 10pt; padding: 0 3mm; display: flex; align-items: center; border-left: 2mm solid var(--orange); }
  .row { display: flex; gap: 5mm; height: 44mm; margin-bottom: ${ROW_H - 44}mm; }
  .card { flex: 0 0 89.5mm; display: flex; gap: 3.5mm; border: 0.3mm solid #e2e2e2; border-radius: 1.5mm; padding: 3mm; background: #fff; }
  .row.wide { height: 72mm; margin-bottom: ${PKG_ROW_H - 72}mm; }
  .card.pkg { flex: 1 1 0; min-width: 0; gap: 5mm; padding: 4mm; border-color: #f0c9ad; }
  .card.pkg .photo { flex: 0 0 56mm; height: 64mm; }
  .card.pkg .info { height: 64mm; flex: 0 0 55mm; }
  .card.pkg .name { font-size: 12pt; }
  .card.pkg ul { font-size: 8pt; }
  .contents { flex: 1; border-left: 0.3mm solid #f0c9ad; padding-left: 4mm; height: 64mm; overflow: hidden; }
  .contents .lbl { font-weight: 700; color: var(--orange); text-transform: uppercase; letter-spacing: 0.08em; font-size: 7.5pt; margin-bottom: 1.5mm; }
  .contents { display: flex; flex-direction: column; min-width: 0; }
  .parts { flex: 1; overflow: hidden; }
  .part { display: flex; align-items: center; gap: 2.5mm; min-height: 8mm; margin-bottom: 0.4mm; font-size: 7.6pt; line-height: 1.2; }
  .part .thumb { flex: 0 0 8mm; height: 8mm; display: flex; align-items: center; justify-content: center; }
  .part .thumb img { max-width: 100%; max-height: 100%; }
  .note { font-size: 7.4pt; color: var(--orange); font-weight: 700; margin-top: 0.5mm; }
  .photo { flex: 0 0 36mm; height: 36mm; display: flex; align-items: center; justify-content: center; }
  .photo img { max-width: 100%; max-height: 100%; }
  .info { flex: 1; display: flex; flex-direction: column; min-width: 0; height: 38mm; }
  .name { font-weight: 700; font-size: 10pt; line-height: 1.2; color: var(--dark);
          display: -webkit-box; -webkit-line-clamp: 3; -webkit-box-orient: vertical; overflow: hidden; }
  ul { margin: 1.2mm 0 0; padding: 0 0 0 3.2mm; font-size: 7.6pt; line-height: 1.3; color: #444; flex: 1; overflow: hidden; margin-bottom: 1mm; }
  li { margin-bottom: 0.5mm; } li::marker { color: var(--orange); }
  .price { font-weight: 800; font-size: 12pt; color: var(--orange); line-height: 1.1; }
  .price small { font-size: 8pt; font-weight: 700; }
  .incl { display: block; font-weight: 400; font-size: 7pt; color: var(--grey); }
  table.vars { width: 100%; border-collapse: collapse; font-size: 7pt; line-height: 1.2; color: #444; }
  .vars th { text-align: left; font-weight: 700; color: var(--dark); border-bottom: 0.3mm solid var(--orange); padding: 0 1mm 0.5mm 0; }
  .vars td { padding: 0.35mm 1mm 0.35mm 0; border-bottom: 0.2mm solid #eee; }
  .vars th:not(:first-child), .vars td:not(:first-child) { text-align: right; white-space: nowrap; }
  .vars td.ex { font-weight: 700; color: var(--orange); }
  .footer { position: absolute; left: 13mm; right: 13mm; bottom: 8mm; display: flex; justify-content: space-between;
            color: var(--grey); font-size: 8pt; border-top: 0.3mm solid #ddd; padding-top: 2mm; }
  .footer b { color: var(--dark); }

  .cover { padding: 0; }
  .cover .corner { width: 125mm; height: 95mm; }
  .cover .logo { position: absolute; left: 18mm; top: 24mm; width: 92mm; }
  .cover .title { position: absolute; left: 18mm; top: 100mm; }
  .cover .title .kicker { font-size: 11pt; }
  .cover h1 { font-weight: 800; font-size: 46pt; line-height: 1; margin: 3mm 0 0; color: var(--dark); text-transform: uppercase; }
  .cover .sub { font-size: 13pt; color: var(--grey); margin-top: 4mm; }
  .cover .mosaic { position: absolute; left: 18mm; right: 18mm; top: 160mm; display: grid; grid-template-columns: repeat(4, 1fr); gap: 4mm; }
  .cover .mosaic div { height: 40mm; display: flex; align-items: center; justify-content: center; }
  .cover .mosaic img { max-width: 100%; max-height: 100%; }
  .cover .contact { position: absolute; left: 18mm; bottom: 14mm; line-height: 1.5; font-size: 9.5pt; }
  .cover .contact b { font-size: 11pt; }
  .cover .date { position: absolute; right: 18mm; bottom: 14mm; color: var(--grey); text-align: right; }

  .toc { margin-top: 0; }
  .toc h3 { display: none; font-size: 12pt; margin: 6mm 0 2mm; text-transform: uppercase; color: var(--orange); letter-spacing: 0.08em; }
  .toc a { display: flex; align-items: baseline; font-size: 10.5pt; padding: 1.2mm 0 0.6mm; }
  .toc a .dots { flex: 1; border-bottom: 0.3mm dotted #aaa; margin: 0 2mm; }
  .toc a.group { font-size: 9pt; padding: 0.15mm 0 0.15mm 6mm; color: #555; }
  .toc a .sub { color: var(--grey); font-size: 8.5pt; margin-left: 2mm; }
  .terms { margin-top: 7mm; display: grid; grid-template-columns: 1fr 1fr; gap: 6mm; }
  .terms div { background: #f4f4f4; border-left: 1.5mm solid var(--orange); padding: 3.5mm 5mm; line-height: 1.45; font-size: 9pt; }
  .terms h4 { margin: 0 0 1.5mm; font-size: 10.5pt; }
  table.staffel { width: 100%; border-collapse: collapse; margin: 2.5mm 0; background: #fff; font-size: 8.8pt; }
  .staffel th { text-align: left; background: var(--dark); color: #fff; padding: 1.2mm 3mm; font-weight: 700; }
  .staffel td { padding: 0.9mm 3mm; border-bottom: 0.3mm solid #e2e2e2; }
  .staffel td:nth-child(2) { font-weight: 700; color: var(--orange); }
  .staffel th:last-child, .staffel td:last-child { text-align: right; }
`;

const groupId = (ch, g) => `${ch.id}-${g.title.toLowerCase().replace(/[^a-z0-9]+/g, "-")}`;

function render(parts, date, logo) {
  const total = new Set(parts.flatMap((p) => p.chapters.flatMap((c) => c.groups.flatMap((g) => g.products.map((x) => x.url))))).size;
  const nl = date.toLocaleDateString("nl-BE", { day: "numeric", month: "long", year: "numeric" });
  const footer = (n) =>
    `<div class="footer"><span><b>www.after-dark.be</b></span><span>${n}</span><span><b>info@after-dark.be</b> · 0494 91 54 72</span></div>`;

  // Paginanummers: 1 = cover, 2 = inhoud.
  let pageNo = 2;
  for (const part of parts)
    for (const ch of part.chapters) {
      ch.pages = paginate(ch);
      ch.start = pageNo + 1;
      ch.id = `${part.key}-${ch.title.toLowerCase().replace(/[^a-z0-9]+/g, "-")}`;
      CHAPTERS[ch.slug] = ch;
      pageNo += ch.pages.length;
    }

    // Cover: per hoofdstuk om beurten het duurste product met foto.
  const pools = parts.flatMap((p) =>
    p.chapters.map((c) => c.groups.flatMap((g) => g.products).filter((x) => x.img && !x.variations).sort((a, b) => b.price - a.price)),
  );
  const mosaic = [];
  for (let r = 0; mosaic.length < 8 && pools.some((pl) => pl.length > r); r++)
    for (const pl of pools) if (pl[r] && mosaic.length < 8) mosaic.push(pl[r]);

  const cover = `<div class="page cover">
  <div class="corner"></div>
  <img class="logo" src="${logo}" alt="AFTER DARK">
  <div class="title">
    <div class="kicker">DJ-gear · geluid · licht huren</div>
    <h1>Verhuur&shy;catalogus</h1>
    <div class="sub">${total} producten, prijzen per ${esc(nl)}</div>
  </div>
  <div class="mosaic">${mosaic.map((p) => `<div><img src="${esc(p.img)}" alt=""></div>`).join("")}</div>
  <div class="contact"><b>AFTER DARK</b><br>Marterdreef 4, 2990 Wuustwezel<br>0494 91 54 72 · info@after-dark.be<br>www.after-dark.be · BE0806367136</div>
  <div class="date">Bijgewerkt op<br>${esc(nl)}</div>
</div>`;

  const tocPart = (part) => `<h3>${esc(part.title)}</h3>
    ${part.chapters
      .map((ch) => {
        const n = ch.groups.reduce((k, g) => k + g.products.length, 0);
        const subs = ch.groups
          .filter((g) => g.title)
          .map((g) => `<a class="group" href="#${groupId(ch, g)}"><span>${esc(g.title)}</span><span class="dots"></span><span>${ch.start + g.page}</span></a>`)
          .join("");
        return `<a href="#${ch.id}"><span>${esc(ch.title)}<span class="sub">${n} product${n === 1 ? "" : "en"}</span></span><span class="dots"></span><span>${ch.start}</span></a>${subs}`;
      })
      .join("")}`;

  const toc = `<div class="page">
  <div class="corner"></div>
  <div class="top"><div class="kicker">AFTER DARK</div><h2>Inhoud</h2></div>
  <div class="toc">${parts.map(tocPart).join("")}</div>
  <div class="terms" style="grid-template-columns:1fr">
    <div><h4>Huren</h4>Alle prijzen zijn dagprijzen, excl. btw (21%). Huur je langer, dan betaal je volgens deze staffel:
      <table class="staffel">
        <tr><th>Huurperiode</th><th>Prijs</th><th>Voorbeeld bij € 100 per dag</th></tr>
        ${STAFFEL.map(([label, f]) => `<tr><td>${label}</td><td>${String(f).replace(".", ",")} × de dagprijs</td><td>${money(100 * f)}</td></tr>`).join("")}
        <tr><td>Elke volgende begonnen week</td><td>+ 0,5 × de dagprijs</td><td>+ ${money(50)}</td></tr>
      </table>
      Af te halen in Wuustwezel na afspraak of geleverd op jouw event.</div>
  </div>
  <div class="terms" style="grid-template-columns:1fr; margin-top:4mm"><div>Het actuele aanbod, beschikbaarheid en een offerte op maat vind je op
    <b>www.after-dark.be</b>. Klik op een product in deze PDF om naar de productpagina te gaan.
    Algemene voorwaarden: www.after-dark.be/algemene-voorwaarden/</div></div>
  ${footer(2)}
</div>`;

  const intro = () =>
    "Prijzen per dag, excl. btw · langer huren: zie de staffel op p. 2 · afhalen in Wuustwezel of levering op jouw event";

  const body = parts
    .flatMap((part) =>
      part.chapters.flatMap((ch) =>
        ch.pages.map(
          (pg, i) => `<div class="page"${i === 0 ? ` id="${ch.id}"` : ""}>
  <div class="corner"></div>
  <div class="top"><div class="kicker">${esc(part.title)}</div><h2>${esc(ch.title)}${i > 0 ? ' <span style="color:#bbb;font-weight:400;font-size:14pt">vervolg</span>' : ""}</h2></div>
  ${i === 0 ? `<div class="intro">${intro(part)}</div>` : ""}
  ${pg.blocks.map((b) => (b.head ? `<div class="subhead"${b.group ? ` id="${groupId(ch, b.group)}"` : ""}>${esc(b.head)}</div>` : `<div class="row${b.row[0].pkg ? " wide" : ""}">${b.row.map(card).join("")}</div>`)).join("\n  ")}
  ${footer(ch.start + i)}
</div>`,
        ),
      ),
    )
    .join("\n");

  return `<!doctype html>
<html lang="nl"><head><meta charset="utf-8">
<title>AFTER DARK verhuurcatalogus ${esc(nl)}</title>
<link href="https://fonts.googleapis.com/css2?family=Open+Sans:wght@400;700;800&display=block" rel="stylesheet">
<style>${CSS}</style>
<script>
  // Punten die niet in de kaart passen, weglaten in plaats van ze half af te snijden.
  addEventListener("load", () => document.querySelectorAll(".card ul").forEach((ul) => {
    while (ul.children.length > 0 && ul.scrollHeight > ul.clientHeight + 1) ul.lastElementChild.remove();
  }));
</script></head>
<body>
${cover}
${toc}
${body}
</body></html>`;
}

async function run() {
  const args = parseArgs(process.argv.slice(2));
  const date = new Date();
  const iso = date.toISOString().slice(0, 10);
  const imgDir = fs.mkdtempSync(path.join(os.tmpdir(), "afterdark-catalogus-"));
  try {
    const parts = await load(imgDir);
    const logo = "data:image/png;base64," + fs.readFileSync(LOGO).toString("base64");
    const html = render(parts, date, logo);
    if (args.html) fs.writeFileSync(args.html, html);
    const out = printPdf(html, args.out || path.join(__dirname, "catalogi", `after-dark-verhuurcatalogus-${iso}.pdf`));
    for (const part of parts)
      for (const ch of part.chapters)
        console.log(`${part.title} · ${ch.title}: ${ch.groups.reduce((k, g) => k + g.products.length, 0)} producten, p. ${ch.start}`);
    console.log(out);
  } finally {
    fs.rmSync(imgDir, { recursive: true, force: true });
  }
}

run().catch((err) => {
  console.error(err.message);
  process.exit(1);
});
