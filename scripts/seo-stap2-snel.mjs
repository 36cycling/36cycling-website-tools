// SEO stap 2, aanvulling (28 dec 2026, idee en akkoord Jeroen): Snel wielershirt bedrukken (6501/6522)
// wordt de pagina voor "wielershirt bedrukken". H1 algemeen, nieuwe alinea met de twee routes,
// "vanaf 1 stuk" verhuist naar een nieuwe tussenkop (neemt het anker van de oude H1 over).
// Alleen core-blokken. Back-up in backups/, vertaalgeheugen bijgewerkt. Proef: --dry
import { readFile, writeFile } from "node:fs/promises";
import { loadConfig } from "../lib/wp.mjs";

const DRY = process.argv.includes("--dry");
const ANCHOR = "wielershirt-bedrukken-vanaf-1-stuk";
const T = {
  nl: {
    id: 6501,
    h1: ["Wielershirt bedrukken vanaf 1 stuk", "Wielershirt bedrukken"], h1Anchor: "wielershirt-bedrukken",
    intro: `Een wielershirt bedrukken kan bij 36 Cycling op twee manieren. Wil je een volledig eigen ontwerp in de kleuren van je team of club? Dan maken we het shirt helemaal op maat, vanaf 5 stuks en binnen 3 tot 5 weken: zie <a href="https://www.36cycling.com/nl/wielerkleding-bedrukken/" data-type="page" data-id="6280">wielerkleding bedrukken</a>. Heb je maar een paar shirts nodig, of moet het snel? Dan bedrukken we ons standaardshirt met je logo of tekst, al vanaf 1 stuk en binnen enkele dagen.`,
    h2: "Wielershirt bedrukken vanaf 1 stuk, binnen enkele dagen",
    yoast: { title: "Wielershirt bedrukken met je eigen logo | 36 Cycling", metadesc: "Wielershirt bedrukken met je logo of in een volledig eigen ontwerp. Snel nodig? Ons standaardshirt (€ 89) bedrukken we al vanaf 1 stuk, binnen enkele dagen.", focuskw: "wielershirt bedrukken" },
  },
  en: {
    id: 6522,
    h1: ["Custom cycling jersey from 1 piece", "Custom cycling jersey"], h1Anchor: "custom-cycling-jersey",
    intro: `At 36 Cycling there are two ways to get a custom cycling jersey. Want a fully custom design in the colours of your team or club? Then we make the jersey completely to order, from 5 pieces and within 3 to 5 weeks: see <a href="https://www.36cycling.com/en/custom-cycling-clothing/" data-type="page" data-id="6518">custom cycling clothing</a>. Only need a few jerseys, or need them fast? Then we print our standard jersey with your logo or text, from just 1 piece and within a few days.`,
    h2: "A custom cycling jersey from 1 piece, within a few days",
    yoast: { title: "Custom Cycling Jersey with Your Own Logo | 36 Cycling", metadesc: "A custom cycling jersey with your logo or in a fully custom design. Need it fast? We print our standard jersey (€ 89) from just 1 piece, within a few days.", focuskw: "custom cycling jersey" },
  },
};

const cfg = await loadConfig();
const H = { Authorization: "Basic " + Buffer.from(`${cfg.wp.username}:${cfg.wp.appPassword}`).toString("base64"), "Content-Type": "application/json" };
const W = cfg.wp.baseUrl + "/wp-json";
for (const [lang, t] of Object.entries(T)) {
  const cur = await (await fetch(`${W}/wp/v2/pages/${t.id}?context=edit&lang=${lang}&_fields=id,content,meta,modified`, { headers: H })).json();
  const c0 = cur.content.raw;
  const oldH1 = `<!-- wp:heading {"level":1,"fontSize":"x-large","anchor":"${ANCHOR}"} -->\n<h1 id="${ANCHOR}" class="wp-block-heading has-x-large-font-size">${t.h1[0]}</h1>\n<!-- /wp:heading -->`;
  if (c0.split(oldH1).length !== 2) { console.log(`${lang} #${t.id}: oude H1-blok niet precies 1× gevonden — overgeslagen`); continue; }
  const newBlocks = [
    `<!-- wp:heading {"level":1,"fontSize":"x-large","anchor":"${t.h1Anchor}"} -->\n<h1 id="${t.h1Anchor}" class="wp-block-heading has-x-large-font-size">${t.h1[1]}</h1>\n<!-- /wp:heading -->`,
    `<!-- wp:paragraph -->\n<p>${t.intro}</p>\n<!-- /wp:paragraph -->`,
    `<!-- wp:heading {"anchor":"${ANCHOR}"} -->\n<h2 id="${ANCHOR}" class="wp-block-heading">${t.h2}</h2>\n<!-- /wp:heading -->`,
  ].join("\n\n");
  const c = c0.replace(oldH1, newBlocks);
  const meta = Object.fromEntries(Object.entries(t.yoast).map(([k, v]) => [`_yoast_wpseo_${k}`, v]));
  console.log(`${lang} #${t.id}: H1-blok gevonden; lengte ${c0.length} → ${c.length}`);
  for (const [k, v] of Object.entries(meta)) console.log(`   ${k}: "${cur.meta?.[k]}" → "${v}"`);
  if (DRY) continue;
  await writeFile(new URL(`../backups/page-${t.id}-seo-stap2-snel-${Date.now()}.json`, import.meta.url), JSON.stringify(cur, null, 2));
  const r = await fetch(`${W}/wp/v2/pages/${t.id}?lang=${lang}`, { method: "POST", headers: H, body: JSON.stringify({ content: c, meta }) });
  console.log(`   → ${r.ok ? "opgeslagen" : "FOUT " + r.status + " " + (await r.text()).slice(0, 200)}`);
}

// Vertaalgeheugen page-6501: H1 bijwerken, nieuwe segmenten achteraan, EN-kopregels gelijk aan de site.
if (!DRY) {
  const f = (l) => new URL(`../translations/en/page-6501.${l}.txt`, import.meta.url);
  let nl = await readFile(f("nl"), "utf8"), en = await readFile(f("en"), "utf8");
  if (!nl.includes(T.nl.h2)) {
    nl = nl.replace(new RegExp(`^${T.nl.h1[0]}$`, "m"), T.nl.h1[1]);
    en = en.replace(new RegExp(`^${T.en.h1[0]}$`, "m"), T.en.h1[1]);
    const max = Math.max(...[...nl.matchAll(/^=== (\d+)/gm)].map((m) => +m[1]));
    nl = nl.replace(/\n*$/, "\n") + `=== ${max + 1}\n${T.nl.intro}\n=== ${max + 2}\n${T.nl.h2}\n`;
    en = en.replace(/\n*$/, "\n") + `=== ${max + 1}\n${T.en.intro}\n=== ${max + 2}\n${T.en.h2}\n`;
  }
  for (const [k, v] of Object.entries(T.nl.yoast)) nl = nl.replace(new RegExp(`^@yoast_${k}: .*$`, "m"), `@yoast_${k}: ${v}`);
  for (const [k, v] of Object.entries(T.en.yoast)) en = en.replace(new RegExp(`^@yoast_${k}: .*$`, "m"), `@yoast_${k}: ${v}`);
  await writeFile(f("nl"), nl); await writeFile(f("en"), en);
  console.log("vertaalgeheugen page-6501 bijgewerkt");
}
