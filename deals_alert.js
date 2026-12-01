/**
 * Mailt nieuwe "Speciale deals": actieve listings waarvan de prijs per stuk
 * (laatste bstock_product_price.priceNow / bstock_product.quantity) onder de
 * dealprijs van het product zit (product.deal_price, excl. btw, in te geven op
 * php/product.php), of hoogstens DEAL_PRICE_TOLERANCE erboven. Zelfde logica
 * als de lijst "Speciale deals" bovenaan php/index.php: pas beide samen aan.
 *
 * Wat al gemeld is, staat in de tabel deal_alert (één rij per melding). Een
 * listing wordt opnieuw gemeld als de prijs per stuk lager is dan bij de
 * vorige melding; een gelijke of hogere prijs levert geen mail op.
 *
 * Uitvoeren:
 *     node deals_alert.js          # mail sturen en de deals markeren
 *     node deals_alert.js --dry    # enkel tonen wat gemeld zou worden
 *     node deals_alert.js --test   # testmail met álle huidige deals, ook al gemelde;
 *                                  # markeert niets (combineerbaar met --dry)
 *
 * .env: SMTP_HOST, SMTP_PORT (standaard 587; 465 = SSL), SMTP_USER, SMTP_PASS,
 * ALERT_TO (komma's voor meerdere adressen), optioneel ALERT_FROM.
 */

const pool = require("./db");
const { log } = require("./logger");

const DEAL_PRICE_TOLERANCE = 0.01; // zelfde als in php/index.php
const DRY = process.argv.includes("--dry");
const TEST = process.argv.includes("--test");
const VAT = 1.21;
// Particuliere verkopers (2dehands.be): de vraagprijs is zonder btw, er komt niets bij.
const NO_VAT_SUPPLIERS = new Set([26]);

const SPECIAL_DEALS_SQL = `
  SELECT p.id, p.title, p.url, p.quantity, p.product_id, pr.name AS product_name, pr.deal_price,
         b.name AS brand_name, sup.id AS supplier_id, sup.name AS supplier_name,
         lp.priceNow / GREATEST(p.quantity, 1) AS unit_price,
         lp.priceNow / GREATEST(p.quantity, 1) / pr.deal_price - 1 AS vs_deal_price
  FROM bstock_product p
  JOIN product pr ON pr.id = p.product_id
  JOIN (
      SELECT bpp.bstock_product_id, bpp.priceNow
      FROM bstock_product_price bpp
      INNER JOIN (
          SELECT bstock_product_id, MAX(id) AS max_id
          FROM bstock_product_price
          GROUP BY bstock_product_id
      ) m ON m.max_id = bpp.id
  ) lp ON lp.bstock_product_id = p.id
  LEFT JOIN brand b ON b.id = p.brand_id
  LEFT JOIN supplier sup ON sup.id = p.supplier_id
  WHERE pr.deal_price IS NOT NULL
    AND p.archived = 0 AND p.ignored = 0
    AND lp.priceNow > 0
    AND lp.priceNow / GREATEST(p.quantity, 1) <= pr.deal_price * ?
  ORDER BY vs_deal_price ASC
`;

const euro = (value) =>
  "€ " + Number(value).toLocaleString("nl-BE", { minimumFractionDigits: 2, maximumFractionDigits: 2 });
const percent = (value) =>
  (value > 0 ? "+" : "") + (value * 100).toLocaleString("nl-BE", { minimumFractionDigits: 1, maximumFractionDigits: 1 }) + "%";
const escapeHtml = (text) =>
  String(text ?? "").replace(/[&<>"']/g, (c) => ({ "&": "&amp;", "<": "&lt;", ">": "&gt;", '"': "&quot;", "'": "&#39;" })[c]);
const incl = (value) => value * VAT;
// "€ 617,36 excl. btw (€ 747,01 incl.)"; bij particulieren enkel de prijs zonder btw.
const listingPrice = (deal, value) =>
  NO_VAT_SUPPLIERS.has(deal.supplier_id)
    ? `${euro(value)} (particulier, geen btw)`
    : `${euro(value)} excl. btw (${euro(incl(value))} incl.)`;
const bothPrices = (value) => `${euro(value)} excl. btw (${euro(incl(value))} incl.)`;
const dealName = (deal) => [deal.brand_name, deal.product_name].filter(Boolean).join(" ");

async function ensureTable() {
  await pool.query(`
    CREATE TABLE IF NOT EXISTS deal_alert (
      id INT AUTO_INCREMENT PRIMARY KEY,
      bstock_product_id INT NOT NULL,
      unit_price DECIMAL(10,2) NOT NULL,
      deal_price DECIMAL(10,2) NOT NULL,
      created DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
      KEY idx_deal_alert_listing (bstock_product_id, created)
    )
  `);
}

async function findNewDeals() {
  const [deals] = await pool.query(SPECIAL_DEALS_SQL, [1 + DEAL_PRICE_TOLERANCE]);
  if (!deals.length) return [];

  // Prijs van de laatste melding per listing.
  const [alerts] = await pool.query(
    `SELECT a.bstock_product_id, a.unit_price
     FROM deal_alert a
     JOIN (SELECT bstock_product_id, MAX(id) AS max_id FROM deal_alert GROUP BY bstock_product_id) m
       ON m.max_id = a.id
     WHERE a.bstock_product_id IN (?)`,
    [deals.map((d) => d.id)]
  );
  const lastAlerted = new Map(alerts.map((a) => [a.bstock_product_id, Number(a.unit_price)]));

  return deals
    .map((deal) => ({
      ...deal,
      unit_price: Number(deal.unit_price),
      deal_price: Number(deal.deal_price),
      vs_deal_price: Number(deal.vs_deal_price),
      previous_price: lastAlerted.get(deal.id) ?? null,
    }))
    // Afronden op centen zoals in deal_alert.unit_price bewaard.
    .filter((deal) => TEST || deal.previous_price === null || Math.round(deal.unit_price * 100) < Math.round(deal.previous_price * 100));
}

function buildMail(deals) {
  const subject =
    (TEST ? "[test] " : "") +
    (deals.length === 1
      ? `Nieuwe deal: ${dealName(deals[0])} aan ${euro(deals[0].unit_price)}`
      : `${deals.length} nieuwe deals onder je dealprijs`);

  const lines = deals.map((d) => {
    const stuk = d.quantity > 1 ? ` per stuk (lot van ${d.quantity})` : "";
    const vorige = d.previous_price !== null ? `, eerder gemeld aan ${euro(d.previous_price)} excl. btw` : "";
    return [
      `${dealName(d)} - ${d.supplier_name || "onbekende leverancier"}`,
      `  Prijs${stuk}: ${listingPrice(d, d.unit_price)}`,
      `  Dealprijs: ${bothPrices(d.deal_price)} (${percent(d.vs_deal_price)})${vorige}`,
      `  ${d.title}`,
      `  ${d.url}`,
    ].join("\n");
  });
  const text = `Nieuwe listings onder of tot ${Math.round(DEAL_PRICE_TOLERANCE * 100)}% boven je dealprijs:\n\n${lines.join("\n\n")}\n`;

  const rows = deals
    .map((d) => {
      const stuk = d.quantity > 1 ? `<br><small>per stuk (lot van ${d.quantity})</small>` : "";
      const vorige = d.previous_price !== null ? `<br><small>eerder ${euro(d.previous_price)} excl.</small>` : "";
      const kleur = d.vs_deal_price > 0 ? "#b35c00" : "#1a7f37";
      return `<tr>
        <td style="padding:6px 10px;border-bottom:1px solid #ddd;"><strong>${escapeHtml(dealName(d))}</strong><br>
          <a href="${escapeHtml(d.url)}">${escapeHtml(d.title)}</a></td>
        <td style="padding:6px 10px;border-bottom:1px solid #ddd;">${escapeHtml(d.supplier_name || "-")}</td>
        <td style="padding:6px 10px;border-bottom:1px solid #ddd;text-align:right;">${euro(d.unit_price)} excl.<br>${NO_VAT_SUPPLIERS.has(d.supplier_id) ? "<small>particulier, geen btw</small>" : euro(incl(d.unit_price)) + " incl."}${stuk}${vorige}</td>
        <td style="padding:6px 10px;border-bottom:1px solid #ddd;text-align:right;">${euro(d.deal_price)} excl.<br>${euro(incl(d.deal_price))} incl.</td>
        <td style="padding:6px 10px;border-bottom:1px solid #ddd;text-align:right;color:${kleur};"><strong>${percent(d.vs_deal_price)}</strong></td>
      </tr>`;
    })
    .join("\n");
  const html = `<p>Nieuwe listings onder of tot ${Math.round(DEAL_PRICE_TOLERANCE * 100)}% boven je dealprijs:</p>
<table style="border-collapse:collapse;font-family:sans-serif;font-size:14px;">
  <thead><tr>
    <th style="padding:6px 10px;text-align:left;">Product</th>
    <th style="padding:6px 10px;text-align:left;">Leverancier</th>
    <th style="padding:6px 10px;text-align:right;">Prijs per stuk</th>
    <th style="padding:6px 10px;text-align:right;">Dealprijs</th>
    <th style="padding:6px 10px;text-align:right;">T.o.v. dealprijs</th>
  </tr></thead>
  <tbody>${rows}</tbody>
</table>`;

  return { subject, text, html };
}

async function sendMail({ subject, text, html }) {
  const missing = ["SMTP_HOST", "SMTP_USER", "SMTP_PASS", "ALERT_TO"].filter((key) => !process.env[key]);
  if (missing.length) throw new Error(`Ontbrekend in .env: ${missing.join(", ")}`);

  const nodemailer = require("nodemailer");
  const port = parseInt(process.env.SMTP_PORT || "587", 10);
  const transporter = nodemailer.createTransport({
    host: process.env.SMTP_HOST,
    port,
    secure: port === 465,
    auth: { user: process.env.SMTP_USER, pass: process.env.SMTP_PASS },
    // Niet eindeloos wachten als de server de SMTP-poort niet kan bereiken.
    connectionTimeout: 15000,
    greetingTimeout: 15000,
    socketTimeout: 30000,
  });
  console.log(`Mail versturen via ${process.env.SMTP_HOST}:${port}…`);
  await transporter.sendMail({
    from: process.env.ALERT_FROM || process.env.SMTP_USER,
    to: process.env.ALERT_TO,
    subject,
    text,
    html,
  });
}

async function main() {
  console.log("Database: deals opzoeken…");
  await ensureTable();
  const deals = await findNewDeals();
  console.log(`${deals.length} deal(s) te melden.`);

  if (!deals.length) {
    console.log(TEST ? "Geen actieve deals." : "Geen nieuwe deals.");
    return;
  }

  const mail = buildMail(deals);
  if (DRY) {
    console.log(`[dry] ${deals.length} deal(s) zouden gemeld worden.\nOnderwerp: ${mail.subject}\n\n${mail.text}`);
    return;
  }

  await sendMail(mail);
  if (TEST) {
    console.log(`Testmail verstuurd naar ${process.env.ALERT_TO} met ${deals.length} deal(s); niets gemarkeerd.`);
    return;
  }
  await pool.query("INSERT INTO deal_alert (bstock_product_id, unit_price, deal_price) VALUES ?", [
    deals.map((d) => [d.id, d.unit_price.toFixed(2), d.deal_price.toFixed(2)]),
  ]);
  console.log(`Mail verstuurd naar ${process.env.ALERT_TO} met ${deals.length} deal(s).`);
  await log(null, `${deals.length} nieuwe deal(s) gemeld`, "success");
}

main()
  .catch(async (error) => {
    console.error(error.message || error);
    if (!DRY) await log(null, `Deals-mail mislukt: ${error.message || error}`, "error");
    process.exitCode = 1;
  })
  .finally(() => pool.end());
