/**
 * Mail versturen vanuit de scripts, bv. deals_alert.js.
 *
 *     const { sendMail } = require("./mail");
 *     const to = await sendMail({ subject, text, html, to });   // html en to optioneel
 *
 * Standaard via after-dark.be: POST /wp-json/ad/v1/mail (child theme, inc/mail-api.php),
 * dat wp_mail gebruikt. De provider van de scraperserver (ds01) blokkeert uitgaande SMTP.
 * Nodig in .env: WC_URL, WP_USER, WP_APP_PASSWORD. De site stuurt enkel naar adressen op
 * after-dark.be; een ander of leeg adres wordt info@after-dark.be.
 *
 * Met MAIL_VIA=smtp gaat de mail rechtstreeks via SMTP (nodemailer; werkt niet op ds01):
 * SMTP_HOST, SMTP_PORT (standaard 587; 465 = SSL), SMTP_USER, SMTP_PASS, optioneel MAIL_FROM.
 *
 * Zonder `to`: MAIL_TO uit .env. Geeft het adres terug waar de mail naartoe ging.
 */

require("dotenv").config({ path: __dirname + "/.env", quiet: true });

const VIA_SMTP = (process.env.MAIL_VIA || "").toLowerCase() === "smtp";

async function sendMail({ subject, text, html, to }) {
  to = to || process.env.MAIL_TO || undefined;
  return VIA_SMTP ? sendMailSmtp({ subject, text, html, to }) : sendMailWordPress({ subject, text, html, to });
}

async function sendMailWordPress({ subject, text, html, to }) {
  const missing = ["WC_URL", "WP_USER", "WP_APP_PASSWORD"].filter((key) => !process.env[key]);
  if (missing.length) throw new Error(`Ontbrekend in .env: ${missing.join(", ")}`);

  const url = process.env.WC_URL.replace(/\/+$/, "") + "/wp-json/ad/v1/mail";
  console.log(`Mail versturen via ${url}…`);
  const res = await fetch(url, {
    method: "POST",
    headers: {
      Authorization: "Basic " + Buffer.from(`${process.env.WP_USER}:${process.env.WP_APP_PASSWORD}`).toString("base64"),
      "Content-Type": "application/json",
    },
    body: JSON.stringify({ subject, text, html, to }),
    signal: AbortSignal.timeout(30000),
  });
  const body = await res.json().catch(() => ({}));
  if (!res.ok || !body.sent) {
    throw new Error(`Site gaf ${res.status}: ${body.message || body.code || "geen geldig antwoord"}`);
  }
  return body.to;
}

async function sendMailSmtp({ subject, text, html, to }) {
  const missing = ["SMTP_HOST", "SMTP_USER", "SMTP_PASS"].filter((key) => !process.env[key]);
  if (!to) missing.push("MAIL_TO (of een ontvanger)");
  if (missing.length) throw new Error(`Ontbrekend in .env: ${missing.join(", ")}`);

  const nodemailer = require("nodemailer");
  const port = parseInt(process.env.SMTP_PORT || "587", 10);
  const transporter = nodemailer.createTransport({
    host: process.env.SMTP_HOST,
    port,
    secure: port === 465,
    auth: { user: process.env.SMTP_USER, pass: process.env.SMTP_PASS },
    // Niet eindeloos wachten als de SMTP-poort niet bereikbaar is.
    connectionTimeout: 15000,
    greetingTimeout: 15000,
    socketTimeout: 30000,
  });
  console.log(`Mail versturen via ${process.env.SMTP_HOST}:${port}…`);
  await transporter.sendMail({ from: process.env.MAIL_FROM || process.env.SMTP_USER, to, subject, text, html });
  return to;
}

module.exports = { sendMail };
