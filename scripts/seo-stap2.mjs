// SEO stap 2 (28 dec 2026, akkoord Jeroen): elke pagina een eigen rol.
// Homepage = merk + custom wielerkleding, 6280 = wielerkleding bedrukken, 6346 = ontwerpen.
// Gerichte vervangingen (Greenshift: JSON-attribuut én HTML), Yoast-titel/meta/focus, back-up in backups/,
// vertaalgeheugen bijgewerkt. Proef: node scripts/seo-stap2.mjs --dry
import { readFile, writeFile } from "node:fs/promises";
import { loadConfig } from "../lib/wp.mjs";

const DRY = process.argv.includes("--dry");
const bs = String.fromCharCode(92);
const BR = bs + "u003cbr" + bs + "u003e"; // <br> zoals Greenshift hem in JSON opslaat

const INTRO = {
  nl: "Bij 36 Cycling laat je wielerkleding bedrukken in de kleuren en met het logo van je team, club of bedrijf. Wij maken het ontwerp, jij geeft akkoord en wij produceren shirts, broeken en jacks in professionele kwaliteit, met een Nederlandse pasvorm.",
  en: "At 36 Cycling you get cycling clothing printed in the colours and with the logo of your team, club or company. We create the design, you approve it, and we produce jerseys, shorts and jackets in professional quality, with a Dutch fit.",
};
const USP = {
  nl: "Vanaf 5 stuks. Binnen 3 tot 5 weken geleverd. Je ziet het complete tenue in 3D voordat je akkoord geeft.",
  en: "From 5 pieces. Delivered within 3 to 5 weeks. You see the complete kit in 3D before you approve.",
};
const H1 = {
  nl: ["Wielerkleding bedrukken", "Custom wielerkleding voor teams, clubs en bedrijven"],
  en: ["Custom cycling clothing", "Custom cycling kit for teams, clubs and companies"],
};
const KOP2 = {
  nl: ["Tot in de puntjes doordacht", "Wielershirts, wielerbroeken en jacks om te bedrukken"],
  en: ["Thought through down to the last detail", "Cycling jerseys, bib shorts and jackets to customise"],
};
const LINK_NL = [
  `Zelf je <strong><a href="https://www.36cycling.com/nl/wielerkleding-ontwerpen/" data-type="page" data-id="6346">design</a> </strong>maken of aanleveren kan ook.`,
  `Zelf je <strong><a href="https://www.36cycling.com/nl/wielerkleding-ontwerpen/" data-type="page" data-id="6346">wielerkleding ontwerpen</a></strong> of een ontwerp aanleveren kan ook.`,
];

// [id, taal, vervangingen [van, naar, verwacht aantal], yoast, vertaalgeheugen-bestand]
const PAGES = [
  [2, "nl", [
    [`"headingContent":"${H1.nl[0]}"`, `"headingContent":"${H1.nl[1]}"`, 1],
    [`gsbp-cb8989f ">${H1.nl[0]}</h1>`, `gsbp-cb8989f ">${H1.nl[1]}</h1>`, 1],
  ], { title: "36 Cycling | Custom wielerkleding en teamkleding", metadesc: "Custom wielerkleding voor teams, clubs en bedrijven: eigen ontwerp in 3D, Nederlandse pasvorm en een eigen teamwebshop. Of shop direct in onze webshop.", focuskw: "custom wielerkleding" }],
  [6517, "en", [
    [`"headingContent":"${H1.en[0]}"`, `"headingContent":"${H1.en[1]}"`, 1],
    [`gsbp-cb8989f ">${H1.en[0]}</h1>`, `gsbp-cb8989f ">${H1.en[1]}</h1>`, 1],
  ], { title: "36 Cycling | Custom cycling kit and teamwear", metadesc: "Custom cycling kit for teams, clubs and companies: your own design in 3D, a Dutch fit and your own team web shop. Or shop directly in our web shop.", focuskw: "custom cycling kit" }],
  [6280, "nl", [
    [`"textContent":"${USP.nl}`, `"textContent":"${INTRO.nl}${BR}${BR}${USP.nl}`, 1],
    [`gsbp-993e3be ">${USP.nl}`, `gsbp-993e3be ">${INTRO.nl}<br><br>${USP.nl}`, 1],
    [`>Hoe het werkt</h2>`, `>Zo werkt wielerkleding bedrukken</h2>`, 1],
    [`"headingContent":"${KOP2.nl[0]}"`, `"headingContent":"${KOP2.nl[1]}"`, 1],
    [`gsbp-53f269c ">${KOP2.nl[0]}</h2>`, `gsbp-53f269c ">${KOP2.nl[1]}</h2>`, 1],
    [LINK_NL[0], LINK_NL[1], 1],
  ], { title: "Wielerkleding bedrukken voor je team of club | 36 Cycling", metadesc: "Wielerkleding laten bedrukken voor je team, club of bedrijf. Gratis 3D-ontwerp, Nederlandse pasvorm, vanaf 5 stuks, binnen 3 tot 5 weken geleverd." }],
  [6518, "en", [
    [`"textContent":"${USP.en}`, `"textContent":"${INTRO.en}${BR}${BR}${USP.en}`, 1],
    [`gsbp-993e3be ">${USP.en}`, `gsbp-993e3be ">${INTRO.en}<br><br>${USP.en}`, 1],
    [`>How it works</h2>`, `>How custom cycling clothing works</h2>`, 1],
    [`"headingContent":"${KOP2.en[0]}"`, `"headingContent":"${KOP2.en[1]}"`, 1],
    [`gsbp-53f269c ">${KOP2.en[0]}</h2>`, `gsbp-53f269c ">${KOP2.en[1]}</h2>`, 1],
  ], { title: "Custom Cycling Clothing for Your Team or Club | 36 Cycling", metadesc: "Custom cycling clothing for your team, club or company. Free 3D design, Dutch fit, from 5 pieces, delivered within 3 to 5 weeks. Request a quote." }],
  [6346, "nl", [], { title: "Wielerkleding en wielershirt ontwerpen in 3D | 36 Cycling" }],
  [6520, "en", [], { title: "Design Your Own Cycling Kit and Jersey in 3D | 36 Cycling" }],
];

const cfg = await loadConfig();
const H = { Authorization: "Basic " + Buffer.from(`${cfg.wp.username}:${cfg.wp.appPassword}`).toString("base64"), "Content-Type": "application/json" };
const W = cfg.wp.baseUrl + "/wp-json";
let ok = true;
for (const [id, lang, reps, yoast] of PAGES) {
  const cur = await (await fetch(`${W}/wp/v2/pages/${id}?context=edit&lang=${lang}&_fields=id,content,meta,modified`, { headers: H })).json();
  let c = cur.content.raw;
  const counts = reps.map(([from]) => c.split(from).length - 1);
  const bad = reps.filter((r, i) => counts[i] !== r[2]);
  console.log(`${lang} #${id}: gevonden ${counts.join("/")}${bad.length ? "  ← AFWIJKING, pagina overgeslagen" : ""}`);
  if (bad.length) { ok = false; continue; }
  for (const [from, to] of reps) c = c.split(from).join(to);
  const meta = Object.fromEntries(Object.entries(yoast).map(([k, v]) => [`_yoast_wpseo_${k}`, v]));
  for (const [k, v] of Object.entries(meta)) console.log(`   ${k}: "${cur.meta?.[k]}" → "${v}"`);
  if (DRY) continue;
  await writeFile(new URL(`../backups/page-${id}-seo-stap2-${Date.now()}.json`, import.meta.url), JSON.stringify(cur, null, 2));
  const r = await fetch(`${W}/wp/v2/pages/${id}?lang=${lang}`, { method: "POST", headers: H, body: JSON.stringify({ ...(reps.length ? { content: c } : {}), meta }) });
  console.log(`   → ${r.ok ? "opgeslagen" : "FOUT " + r.status + " " + (await r.text()).slice(0, 200)}`);
  if (!r.ok) ok = false;
}

// Vertaalgeheugen (NL-id = bestandsnaam): teksten en EN-kopregels gelijk trekken, zodat een latere "apply" niets terugzet.
const TM = {
  2: { nl: [[H1.nl[0] + "\n", H1.nl[1] + "\n"]], en: [[H1.en[0] + "\n", H1.en[1] + "\n"]], head: PAGES[1][3] },
  6280: {
    nl: [[USP.nl, `${INTRO.nl}<br><br>${USP.nl}`], ["Hoe het werkt\n", "Zo werkt wielerkleding bedrukken\n"], [KOP2.nl[0], KOP2.nl[1]], [`>design</a> </strong>maken of aanleveren kan ook.`, `>wielerkleding ontwerpen</a></strong> of een ontwerp aanleveren kan ook.`]],
    en: [[USP.en, `${INTRO.en}<br><br>${USP.en}`], ["How it works\n", "How custom cycling clothing works\n"], [KOP2.en[0], KOP2.en[1]]],
    head: PAGES[3][3],
  },
  6346: { nl: [], en: [], head: PAGES[5][3] },
};
if (!DRY) for (const [nlId, t] of Object.entries(TM)) {
  for (const lang of ["nl", "en"]) {
    const p = new URL(`../translations/en/page-${nlId}.${lang}.txt`, import.meta.url);
    let s = await readFile(p, "utf8").catch(() => null); if (s == null) continue;
    const n0 = s;
    if (nlId === "2" && lang === "nl") s = s.replace(/^Wielerkleding bedrukken$/m, H1.nl[1]);
    else if (nlId === "2" && lang === "en") s = s.replace(/^Custom cycling clothing$/m, H1.en[1]);
    else for (const [a, b] of t[lang]) s = s.split(a).join(b);
    if (lang === "en") for (const [k, v] of Object.entries(t.head)) s = s.replace(new RegExp(`^@yoast_${k}: .*$`, "m"), `@yoast_${k}: ${v}`);
    if (s !== n0) { await writeFile(p, s); console.log(`vertaalgeheugen page-${nlId}.${lang}.txt bijgewerkt`); }
  }
}
console.log(ok ? (DRY ? "Proef klaar, niets opgeslagen." : "Klaar.") : "Niet alles is gelukt, zie hierboven.");
