// Gebruik: node scripts/bol-orders.mjs
// Haalt open bol-bestellingen (FBR) op en toont per regel EAN, aantal, status. Geen klantgegevens.
import { readFileSync } from "node:fs";
const cfg = JSON.parse(readFileSync(new URL("../config.json", import.meta.url), "utf8"));
const auth = Buffer.from(`${cfg.bol.clientId}:${cfg.bol.clientSecret}`).toString("base64");
const tok = (await (await fetch("https://login.bol.com/token?grant_type=client_credentials", { method: "POST", headers: { Authorization: `Basic ${auth}`, Accept: "application/json" } })).json()).access_token;
const H = { Authorization: `Bearer ${tok}`, Accept: "application/vnd.retailer.v10+json" };
for (const status of ["OPEN", "ALL"]) {
  const r = await fetch(`https://api.bol.com/retailer/orders?fulfilment-method=FBR&status=${status}`, { headers: H });
  const j = await r.json();
  console.log(`== ${status} (${r.status}):`, (j.orders || []).length);
  for (const o of (j.orders || []).slice(0, 10)) {
    const d = await (await fetch(`https://api.bol.com/retailer/orders/${o.orderId}`, { headers: H })).json();
    for (const it of d.orderItems || []) console.log(o.orderId, o.orderPlacedDateTime, "| EAN", it.product?.ean, "|", it.product?.title, "| aantal", it.quantity, "| verzonden", it.quantityShipped, "| geannuleerd", it.quantityCancelled, "| ref", it.offer?.reference, "| uiterlijk", it.fulfilment?.latestDeliveryDate);
  }
}
