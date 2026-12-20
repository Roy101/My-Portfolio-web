// Build-time SEO / GEO generator. Runs after `vite build` and `prerender.mjs`.
//
// Reads src/content/*.json (the same files the CMS sync writes) and writes into dist/:
//   - the homepage JSON-LD @graph (WebSite, ProfilePage, Person) at <!--SEO-GRAPH-->
//   - /publications/<slug>/index.html  (Highwire citation_* tags, ScholarlyArticle JSON-LD,
//     visible abstract + BibTeX), /publications/<slug>.md, /publications/<slug>/cite.bib
//   - /publications/index.html + /publications.md
//   - /faq/index.html + /faq.md (from faq.json)
//   - /about/index.html, /photos/index.html (from gallery.json; ImageGallery JSON-LD)
//   - /blog/index.html only when prerender.mjs did not produce one (static fallback with
//     the empty state); prerendered blog pages get the WebSite + Person graph
//   - /maintenance.html (default page served with 503 by .htaccess while /.maintenance exists;
//     the admin rewrites only the text between the MAINT-MESSAGE / MAINT-UNTIL markers)
//   - /llms.txt, /llms-full.txt, /sitemap.xml (with image entries), /404.html
//
// Env overrides: DIST (default dist), CONTENT_DIR (default src/content), SEO_YEAR (copyright year;
// default: the current UTC year).
//
// Live mode: cpanel-backend/api/seo/ (PHP) renders the same files from the database at request
// time, so admin edits show without a rebuild. This script stays the build-time producer of the
// static copies (the fallback) and writes dist/_seo/ for the PHP renderer: the literals below
// (shared.json), the pristine homepage/blog shells, the bundled content and manifest.json.
// palash-portfolio/scripts/seo-parity.mjs checks that both renderers give identical bytes, so a
// change here needs the same change in cpanel-backend/api/seo/lib/gen.php.
// `node scripts/generate-seo.mjs --check` validates the content only (no dist needed) and
// exits non-zero on errors, so the build can fail fast before vite runs.
import { readFileSync, writeFileSync, mkdirSync, existsSync, rmSync, readdirSync, statSync, copyFileSync } from "fs";
import path from "path";
import { createHash } from "crypto";
import { VARIANT_WIDTHS, variantPath } from "./image-variants-lib.mjs";

const ROOT = path.resolve(path.dirname(new URL(import.meta.url).pathname), "..");
const DIST = path.resolve(process.env.DIST || path.join(ROOT, "dist"));
const CONTENT = path.resolve(process.env.CONTENT_DIR || path.join(ROOT, "src/content"));
const CHECK_ONLY = process.argv.includes("--check");

const SITE = "https://palashroy.me";
const PERSON_ID = `${SITE}/#person`;
const WEBSITE_ID = `${SITE}/#website`;
// Built-in identity: the defaults for the admin's Identity panel (identity.json). The values the
// pages use (NAME, ORCID, EMAIL, IDS, ...) are resolved from the content below.
const DEFAULT_NAME = "Palash Ranjan Roy";
const DEFAULT_ORCID = "0000-0001-9470-4233";
const DEFAULT_EMAIL = "palash.roy@usask.ca";
const IMAGE = `${SITE}/images/palash_roy_headshot.jpg`;
// Real content dates only (never the build date): see lastmodFor() and the sitemap.
// Only a real calendar day (no 2026-02-31) between 1900 and 2099 reaches lastmod / datePublished.
const isoDay = (d) => { const m = /^(\d{4})-(\d{2})-(\d{2})/.exec(String(d || "")); if (!m || +m[1] < 1900 || +m[1] > 2099) return ""; const t = new Date(Date.UTC(+m[1], +m[2] - 1, +m[3])); return t.getUTCMonth() === +m[2] - 1 && t.getUTCDate() === +m[3] ? m[0] : ""; };
// Google reads schema dates as date-times: "2026-12-19" becomes "2026-12-19T00:00:00Z" (same in gen.php).
const isoStamp = (d) => (isoDay(d) ? `${isoDay(d)}T00:00:00Z` : "");
const newest = (...ds) => ds.flat().map(isoDay).filter(Boolean).sort().pop() || "";

// Stable identity facts (verified against ORCID / dblp / OpenAlex / Semantic Scholar / Wikidata).
// The ORCID row follows identity.orcid; the whole list is identity.identifiers when set.
const defaultIds = (orcid) => [
  { propertyID: "ORCID", value: orcid, url: `https://orcid.org/${orcid}` },
  { propertyID: "dblp", value: "355/4465", url: "https://dblp.org/pid/355/4465.html" },
  { propertyID: "OpenAlex", value: "A5058812722", url: "https://openalex.org/A5058812722" },
  { propertyID: "Semantic Scholar", value: "2051272535", url: "https://www.semanticscholar.org/author/2051272535" },
  { propertyID: "Wikidata", value: "Q130853775", url: "https://www.wikidata.org/wiki/Q130853775" },
  { propertyID: "Google Scholar", value: "Vy_sw5UAAAAJ", url: "https://scholar.google.com/citations?user=Vy_sw5UAAAAJ" },
];
const IDS_DEFAULT = defaultIds(DEFAULT_ORCID);
// Used only when socials.json has no profile links at all; otherwise sameAs comes from the
// admin-editable, non-hidden socials.json entries plus the fixed scholarly IDs above.
const EXTRA_SAMEAS = [
  "https://github.com/Roy101",
  "https://www.linkedin.com/in/palashranjanroy/",
  "https://www.researchgate.net/profile/Palash_Roy",
];
const ALT_NAMES_DEFAULT = ["Palash Roy", "Palash R. Roy", "Palash R Roy", "P. R. Roy", "পলাশ রঞ্জন রায়"];
const ORGS = {
  // Wikidata QIDs checked with wbsearchentities on 2026-11-20: Q1514848 "University of
  // Saskatchewan, public university in Saskatoon", Q4836325 "BRAC University, private university in Bangladesh".
  usask: { "@type": "CollegeOrUniversity", "@id": `${SITE}/#usask`, name: "University of Saskatchewan", url: "https://www.usask.ca/", sameAs: "https://www.wikidata.org/wiki/Q1514848" },
  brac: { "@type": "CollegeOrUniversity", "@id": `${SITE}/#brac`, name: "BRAC University", url: "https://www.bracu.ac.bd/", sameAs: "https://www.wikidata.org/wiki/Q4836325" },
  srlab: { "@type": "ResearchOrganization", name: "Software Research Lab (SRLab)", url: "https://srlab.usask.ca/", parentOrganization: { "@id": `${SITE}/#usask` } },
  ise: { "@type": "ResearchOrganization", name: "Interactive Software Engineering and Analytics (iSE) Lab", url: "https://ise.usask.ca/", parentOrganization: { "@id": `${SITE}/#usask` } },
};
const KNOWS_ABOUT = [
  "Code clones", "Code clone detection", "Cross-language clone detection", "Clone refactoring",
  "Large language models for software engineering", "Model compression", "Green AI",
  "Model merging", "Software maintenance", "Software engineering",
];
const SUMMARY =
  "PhD researcher in Computer Science at the University of Saskatchewan working on code clones " +
  "(detection, benchmarks and refactoring), large language models for software engineering, " +
  "compression of code language models, and model merging.";

// Research themes. The owner's list lives in research.json `themes` ({id, title, papers:[slugs]})
// and is shared with the homepage. When it is missing (an older database copy), a paper belongs
// to every built-in theme whose pattern matches its title (falling back to keywords).
const FALLBACK_THEMES = [
  { id: "clone-benchmarks", name: "Code clone benchmarks and LLM-generated clones", re: /benchmark|generat\w* semantic|clone generation/i },
  { id: "clone-detection", name: "Clone detection in the LLM era", re: /clone detect/i },
  { id: "model-merging", name: "Model merging for software engineering", re: /merg/i },
  { id: "green-llms", name: "Efficient and sustainable language models for code", re: /compress|carbon|green|sustainab/i },
  { id: "clone-refactoring", name: "Clone refactoring", re: /refactor/i },
  { id: "llms-programming", name: "LLMs and programming platforms", re: /programming platform|competitive programming/i },
  { id: "scholarly-metrics", name: "Scholarly metrics", re: /ranking|bibliometric/i },
];

// ---------------------------------------------------------------- helpers
const readJson = (name, fallback) => {
  try { return JSON.parse(readFileSync(path.join(CONTENT, name + ".json"), "utf8")); } catch { return fallback; }
};
const items = (d) => (Array.isArray(d) ? d : Array.isArray(d?.items) ? d.items : []);
const str = (v) => (v === null || v === undefined ? "" : String(v)).trim();
const esc = (s) => str(s).replace(/&/g, "&amp;").replace(/</g, "&lt;").replace(/>/g, "&gt;").replace(/"/g, "&quot;");
const slugify = (s) => str(s).toLowerCase().replace(/[^a-z0-9]+/g, "-").replace(/^-+|-+$/g, "");
const stripEmoji = (s) => str(s)
  .replace(/[\u{1F1E6}-\u{1F1FF}]/gu, "")
  .replace(/\p{Extended_Pictographic}(\uFE0F|\u200D\p{Extended_Pictographic})*/gu, (c) => (/^[\u00A9\u00AE\u2122]/.test(c) ? c[0] : ""))
  .replace(/\uFE0F/g, "").replace(/\s{2,}/g, " ").trim();
const ldScript = (obj) => `<script type="application/ld+json">${JSON.stringify(obj).replace(/</g, "\\u003c")}</script>`;
// BreadcrumbList for a subpage: [[name, url], ...] from Home to the page itself.
const breadcrumbLd = (trail) => ({ "@type": "BreadcrumbList", "@id": `${trail[trail.length - 1][1]}#breadcrumb`, itemListElement: trail.map(([name, item], i) => ({ "@type": "ListItem", position: i + 1, name, item })) });
// Meta descriptions stay within 160 characters (search results cut longer ones).
const metaDesc = (s) => clip(s, 158);
const safeDecode = (u) => { try { return decodeURI(u); } catch { return u; } };
// Site path ("/images/a b.jpg") -> encoded URL path, so file names with spaces/accents are valid in HTML and XML.
const encPath = (u) => (/^https?:\/\//i.test(u) ? u : encodeURI(safeDecode(u)));
const abs = (u) => (/^https?:\/\//.test(u) ? u : SITE + (u.startsWith("/") ? u : "/" + u));
const normDoi = (d) => str(d).replace(/^https?:\/\/(dx\.)?doi\.org\//i, "").replace(/^doi:\s*/i, "").trim();
const clip = (s, n) => { s = str(s).replace(/\s+/g, " "); return s.length <= n ? s : s.slice(0, s.lastIndexOf(" ", n - 1)).replace(/[,;:.]$/, "") + "…"; };
const firstSentence = (s) => (str(s).match(/^.*?[.!?](\s|$)/) || [str(s)])[0].trim();
const WRITTEN = [];
const write = (rel, content) => {
  if (!WRITTEN.includes(rel)) WRITTEN.push(rel);
  const file = path.join(DIST, rel);
  mkdirSync(path.dirname(file), { recursive: true });
  writeFileSync(file, content);
};
// Minimal markdown for CMS strings: [text](url), **bold**, paragraphs.
const inlineMd = (s, absolute = false) =>
  esc(s)
    .replace(/\*\*(.+?)\*\*/g, "<strong>$1</strong>")
    // A link is kept only for web, mail, same-site ("/x", never "//x" or "/\\x") and "#" targets: no javascript: etc.
    .replace(/\[([^\]]+)\]\(([^)\s]+)\)/g, (_, t, u) => (absolute || /^(https?:|mailto:|\/(?![/\\])|#)/i.test(u) ? `<a href="${absolute ? esc(abs(u.replace(/&amp;/g, "&"))) : u}">${t}</a>` : t));
const mdParas = (s, absolute = false) => str(s).split(/\n{2,}/).map((p) => `<p>${inlineMd(p.trim(), absolute)}</p>`).join("\n");
const mdAbsLinks = (s) => str(s).replace(/\]\((\/[^)\s]*)\)/g, (_, u) => `](${SITE}${u})`);
const plainFromMd = (s) => str(s).replace(/\[([^\]]+)\]\([^)]+\)/g, "$1").replace(/\*\*(.+?)\*\*/g, "$1");
// Markdown kept as markdown (llms-full.txt): [text](url) stays a link only for web, mail, same-site
// (made absolute) and "#" targets; any other target (javascript: etc.) becomes its plain text.
const mdSafeLinks = (s) => mdAbsLinks(str(s).replace(/\[([^\]]+)\]\(([^)\s]+)\)/g, (m, t, u) => (/^(https?:|mailto:|\/(?![/\\])|#)/i.test(u) ? m : t)));
// Sub-roles / bullet points of an Experience row (about.experience[].highlights): non-empty strings.
const expBullets = (e) => (Array.isArray(e && e.highlights) ? e.highlights : []).filter((h) => typeof h === "string").map(stripEmoji).filter(Boolean);

const OWNER_RE = /^(palash( ranjan| r)? roy|p r roy|p roy|roy,? p(alash)?( r(anjan)?)?)$/;
// Extra spellings of the owner (identity.name and identity.alternateNames), normalized like isOwner.
const OWNER_SET = new Set();
const ownerKey = (n) => str(n).toLowerCase().replace(/\./g, " ").replace(/\s+/g, " ").replace(/ ,/g, ",").trim();
const isOwner = (n) => OWNER_RE.test(ownerKey(n)) || OWNER_SET.has(ownerKey(n));

// ---------------------------------------------------------------- content
const pubsRaw = items(readJson("publications", { items: [] }));
const faqItems = items(readJson("faq", { items: [] })).filter((f) => str(f?.q) && str(f?.a));
const about = readJson("about", {});
const socialsJson = readJson("socials", {});
const socials = Array.isArray(socialsJson?.links) ? socialsJson.links : [];
// The IWSC 2023 awards were once stored as one combined item; the owner split them in two
// (SPEC-round3 §15). An older database copy is split the same way here, so no page shows the
// combined title before the admin migration has run.
const LEGACY_IWSC = /^People's Choice Best Paper Award and Student Encouragement Award/i;
const highlights = items(readJson("highlights", { items: [] })).flatMap((h) => (h && LEGACY_IWSC.test(str(h.title)) ? [
  { ...h, title: "People's Choice Best Paper Award (IWSC 2023)", description: "Awarded by attendee vote to the IWSC 2023 paper on generating semantic and cross-language clones with large language models.", paper_slug: "llm-clone-generation-iwsc" },
  { ...h, title: "Student Encouragement Award (IWSC 2023)", description: "Awarded to Palash Ranjan Roy at IWSC 2023." },
] : [h]));
// Two posts with the same address: the first one in the list wins everywhere (drafts included, as
// React's find() and the live renderer do), so the second never shows up in lists, the sitemap or feeds.
const blogSeen = new Set();
const blogPosts = items(readJson("blog", { items: [] })).filter((p) => p && (p.slug || p.title)).filter((p) => {
  const s = str(p.slug) || slugify(p.title);
  if (blogSeen.has(s)) return false;
  blogSeen.add(s);
  return true;
}).filter((p) => {
  const d = str(p?.draft).toLowerCase();
  return !(p.draft === true || d === "yes" || d === "true" || d === "1");
}).filter((p) => { const s = str(p.slug) || slugify(p.title); return /^[^/\\?#\x00-\x1f\x7f]+$/.test(s) && s !== "." && s !== ".."; })
  .sort((a, b) => str(b.date).localeCompare(str(a.date)));
const footer = readJson("footer", {});
const research = readJson("research", {});
const metricsJson = readJson("metrics", {});
const settings = readJson("settings", {});
const headings = readJson("headings", {});
const hero = readJson("hero", {});
const leadership = items(readJson("leadership", { items: [] })).filter((l) => l && str(l.role));
const galleryItems = items(readJson("gallery", { items: [] })).filter((g) => g && str(g.image));
const safeUrl = (u) => (/^(https?:\/\/|\/(?![/\\]))/i.test(str(u)) ? str(u) : "");
// Tools & Benchmarks (SPEC-round3 §8): only items that are themselves the subject of a published
// paper. The paper_slug must name a publication; the slug check happens once pubs are known.
// A tool of its own (no paper: no paper_slug, kind tool, with a website) is listed too.
const isStandaloneTool = (s) => !str(s.paper_slug) && /^tool$/i.test(str(s.publication_kind || s.kind)) && !!safeUrl(s.url);
const softwareRaw = items(readJson("software", { items: [] }))
  .filter((s) => s && str(s.name) && (str(s.paper_slug) || isStandaloneTool(s)) && (safeUrl(s.url) || safeUrl(s.code_url) || safeUrl(s.dataset_url) || safeUrl(s.artifact_url)));
const serviceItems = items(readJson("service", { items: [] })).filter((s) => s && str(s.role));
const newsItems = items(readJson("news", { items: [] })).filter((n) => n && str(n.title));

// ---------------------------------------------------------------- identity and SEO texts
// identity.json (admin: Identity) and settings.seo (admin: Site Settings -> Search & sharing).
// Every field falls back to the built-in value, so content without them gives the same pages.
// cpanel-backend/api/seo/lib/gen.php resolveIdentity() mirrors this block.
const isObj = (v) => v !== null && typeof v === "object" && !Array.isArray(v);
const idStr = (v) => (typeof v === "string" ? stripEmoji(v) : "");
const extUrl = (v) => (/^https?:\/\/[^\s"<>]+$/i.test(idStr(v)) ? idStr(v) : "");
const identity = isObj(readJson("identity", {})) ? readJson("identity", {}) : {};
const idText = (k, d) => idStr(identity[k]) || d;
const idList = (k, d) => { const v = Array.isArray(identity[k]) ? identity[k].map(idStr).filter(Boolean) : []; return v.length ? v : d; };
const consultation = readJson("consultation", {});
const validEmail = (e) => (/^[^\s@<>"'&]+@[^\s@<>"'&]+\.[^\s@<>"'&]+$/.test(e) ? e : "");
const NAME = idText("name", DEFAULT_NAME);
const ORCID = /^\d{4}-\d{4}-\d{4}-\d{3}[\dX]$/.test(idStr(identity.orcid)) ? idStr(identity.orcid) : DEFAULT_ORCID;
const EMAIL = validEmail(idStr(identity.email)) || validEmail(idStr(footer.email)) || validEmail(idStr(consultation.email)) || DEFAULT_EMAIL;
const ALT_NAMES = idList("alternateNames", ALT_NAMES_DEFAULT);
const GIVEN = idText("givenName", "Palash"), ADDITIONAL = idText("additionalName", "Ranjan"), FAMILY = idText("familyName", "Roy");
// "Palash Roy / Palash R. Roy" (hero, paper pages, /about/, /publications/); empty when hidden.
const PUBLISHED_AS = identity.showPublishedAs === false ? "" : idText("publishedAs", "Palash Roy / Palash R. Roy");
// llms intro: the Latin-script name variants, without one that differs only by its dots.
const LLMS_AS = ((list) => (list.length > 1 ? `${list.slice(0, -1).join(", ")} and ${list[list.length - 1]}` : list.join("")))(
  ALT_NAMES.filter((n, i, a) => /^[\p{Script=Latin} .,'-]+$/u.test(n) && !a.slice(0, i).some((m) => m.replace(/\./g, "") === n.replace(/\./g, ""))));
const JOB_TITLE = idText("jobTitle", "PhD Researcher in Computer Science");
const SUMMARY_TEXT = idText("summary", SUMMARY);
const LABS_LINE = idText("labsLine", "He works in the Software Research Lab (SRLab) and the Interactive Software Engineering and Analytics (iSE) Lab at the University of Saskatchewan, Canada, supervised by Dr. Kevin Schneider.");
const DISAMBIGUATION = idText("disambiguation", `Disambiguation: he is identified by ORCID ${ORCID}, dblp 355/4465, OpenAlex A5058812722 and Semantic Scholar 2051272535. Other researchers named Palash Roy are different people.`);
const PRON = { he: ["He", "his", "is"], she: ["She", "her", "is"], they: ["They", "their", "are"] }[str(identity.pronoun).toLowerCase()] || ["He", "his", "is"];
const IDS = ((v) => (v.length ? v : defaultIds(ORCID)))((Array.isArray(identity.identifiers) ? identity.identifiers : []).filter(isObj)
  .map((i) => ({ propertyID: idStr(i.propertyID), value: idStr(i.value), url: extUrl(i.url) })).filter((i) => i.propertyID && i.value)
  .map((i) => (i.url ? i : { propertyID: i.propertyID, value: i.value })));
// Organisations: identity.affiliation / memberOf / alumniOf ({name, url, sameAs, type, id}). An
// alumniOf entry with the name of an affiliation points at that node; memberOf groups (labs) sit
// under the first affiliation.
const orgList = (k) => (Array.isArray(identity[k]) ? identity[k] : []).filter(isObj)
  .map((o) => ({ id: slugify(idStr(o.id)), type: idStr(o.type), name: idStr(o.name), url: extUrl(o.url), sameAs: extUrl(o.sameAs) })).filter((o) => o.name);
const orgNode = (o, type) => ({ "@type": o.type || type, "@id": `${SITE}/#${o.id || slugify(o.name)}`, name: o.name, ...(o.url ? { url: o.url } : {}), ...(o.sameAs ? { sameAs: o.sameAs } : {}) });
const AFFILIATION = ((v) => (v.length ? v.map((o) => orgNode(o, "CollegeOrUniversity")) : [ORGS.usask]))(orgList("affiliation"));
const MEMBER_OF = ((v) => (v.length ? v.map((o) => ({ "@type": o.type || "ResearchOrganization", name: o.name, ...(o.url ? { url: o.url } : {}), ...(AFFILIATION.length ? { parentOrganization: { "@id": AFFILIATION[0]["@id"] } } : {}) })) : [ORGS.srlab, ORGS.ise]))(orgList("memberOf"));
const ALUMNI_OF = ((v) => (v.length ? v.map((o) => { const a = AFFILIATION.find((x) => x.name.toLowerCase() === o.name.toLowerCase()); return a ? { "@id": a["@id"] } : orgNode(o, "CollegeOrUniversity"); }) : [ORGS.brac, { "@id": `${SITE}/#usask` }]))(orgList("alumniOf"));
// The node a thesis names as its institution (an affiliation or alma mater with that name).
const orgFor = (inst) => {
  if (!orgList("affiliation").length && !orgList("alumniOf").length) return /saskatchewan/i.test(inst) ? ORGS.usask : null;
  const all = [...AFFILIATION, ...ALUMNI_OF.filter((o) => o.name)];
  return all.find((o) => o.name && inst.toLowerCase().includes(o.name.toLowerCase())) || null;
};
for (const n of [NAME, ...ALT_NAMES]) OWNER_SET.add(ownerKey(n));
// UTC, so the build machine's time zone never matters (the PHP renderer uses the UTC year too).
const YEAR = /^\d{4}$/.test(str(process.env.SEO_YEAR)) ? str(process.env.SEO_YEAR) : String(new Date().getUTCFullYear());
const SEO = isObj(settings.seo) ? settings.seo : {};
const seoPage = (pg, f) => (isObj(SEO.pages) && isObj(SEO.pages[pg]) ? idStr(SEO.pages[pg][f]) : "");
const KNOWS_SEED = ((v) => (v.length ? v : KNOWS_ABOUT))((Array.isArray(SEO.knowsAbout) ? SEO.knowsAbout : str(SEO.knowsAbout).split(/[;\n]/)).map((x) => idStr(typeof x === "string" ? x : "")).filter(Boolean));
// Profile photo (admin: Home / Hero -> Upload new profile photo): hero.photo is the JPEG and
// hero.photoSet {jpg, w, h, type, srcset: [{w, url}]} the resized copies made on upload. A set that
// no longer matches hero.photo (the owner pasted another URL) is ignored.
const PHOTO_SET = (() => {
  const p = isObj(hero.photoSet) ? hero.photoSet : {};
  const jpg = safeUrl(p.jpg);
  if (!jpg || safeUrl(hero.photo) !== jpg) return {};
  const set = (Array.isArray(p.srcset) ? p.srcset : []).filter((x) => isObj(x) && safeUrl(x.url) && Number.isInteger(x.w) && x.w > 0).map((x) => `${encodeURI(safeDecode(safeUrl(x.url)))} ${x.w}w`);
  return { jpg, srcset: set.join(", "), type: p.type === "image/jpeg" ? "image/jpeg" : "image/webp" };
})();
const PHOTO_ALT = idStr(hero.photoAlt) || NAME;
// og:image / twitter:image of every page: Search & sharing image, else the profile photo.
const OG_IMAGE = ((u) => (u ? abs(encPath(u)) : IMAGE))(safeUrl(SEO.image) || safeUrl(hero.photo) || safeUrl(about.photo));
const OG_ALT = idStr(SEO.imageAlt) || `Photograph of ${NAME}`;
// The file behind OG_IMAGE (its size and type go into og:image:width/height/type on the static pages).
const OG_SRC = safeUrl(SEO.image) || safeUrl(hero.photo) || safeUrl(about.photo) || "/images/palash_roy_headshot.jpg";
const OG_TYPE = ((m) => (m ? { jpg: "image/jpeg", jpeg: "image/jpeg", png: "image/png", webp: "image/webp", gif: "image/gif" }[m[1].toLowerCase()] : ""))(OG_SRC.match(/\.([a-z]+)(?:[?#]|$)/i));
// Text fields with {name}, {orcid}, {publishedAs}, {year}, {email} placeholders (headings.*, footer copyright).
// {email} never becomes the plain address: it becomes EM_MARK, which emFill() turns into the scrambled
// email link (emLink, data-em) once the HTML is written. These texts are only used in page HTML.
const EM_MARK = "\uE000";
const fillTokens = (t) => str(t).replace(/\{(name|orcid|publishedAs|year|email)\}/g, (_, k) => ({ name: NAME, orcid: ORCID, publishedAs: PUBLISHED_AS, email: EMAIL ? EM_MARK : "", year: YEAR })[k]);

// Research-area tags (settings.tagVocabulary, admin-editable). Used when the setting is missing.
const DEFAULT_TAGS = [
  ["Software Maintenance & Evolution"], ["Program Comprehension"], ["Code Clones"], ["Refactoring"],
  ["Empirical SE", "Empirical Software Engineering"], ["AI4SE", "AI for Software Engineering"], ["SE4AI", "Software Engineering for AI"],
  ["Green & Sustainable SE"], ["Model Merging"], ["OOD Generalization", "Out-of-Distribution Generalization"], ["Benchmark"], ["Tool"], ["Scientometrics"],
].map(([tag, label]) => ({ tag, label: label || "" }));
const UMBRELLA_TAGS = ["AI4SE", "SE4AI"];
const TAG_VOCAB = (() => {
  const v = Array.isArray(settings.tagVocabulary) ? settings.tagVocabulary : [];
  const list = v.map((t) => (typeof t === "string" ? { tag: stripEmoji(t), label: "" } : { tag: stripEmoji(t?.tag), label: stripEmoji(t?.label) }))
    .filter((t) => t.tag);
  const out = list.length ? list : DEFAULT_TAGS;
  // The two umbrella areas always have their long names (needed for abbr titles and knowsAbout).
  for (const d of DEFAULT_TAGS.filter((x) => UMBRELLA_TAGS.includes(x.tag))) {
    const hit = out.find((t) => t.tag.toLowerCase() === d.tag.toLowerCase());
    if (hit && !hit.label) hit.label = d.label;
  }
  return out;
})();
const vocabFor = (tag) => TAG_VOCAB.find((t) => t.tag.toLowerCase() === str(tag).toLowerCase());
const tagLabel = (tag) => { const v = vocabFor(tag); return v && v.label && v.label !== v.tag ? v.label : ""; };
// "AI for Software Engineering (AI4SE)" for abbreviations, the tag itself otherwise.
const tagLong = (tag) => (tagLabel(tag) ? `${tagLabel(tag)} (${vocabFor(tag).tag})` : vocabFor(tag)?.tag || str(tag));
const tagId = (tag) => `tag-${slugify(tag)}`;
// AI/ML topics (SPEC-round3 §21): second facet, settings.mlTopicVocabulary ({tag, label}).
const ML_VOCAB = (Array.isArray(settings.mlTopicVocabulary) ? settings.mlTopicVocabulary : [])
  .map((t) => (typeof t === "string" ? { tag: stripEmoji(t), label: "" } : { tag: stripEmoji(t?.tag), label: stripEmoji(t?.label) })).filter((t) => t.tag);
const mlVocabFor = (t) => ML_VOCAB.find((v) => v.tag.toLowerCase() === str(t).toLowerCase());
const mlLabel = (t) => { const v = mlVocabFor(t); return v && v.label && v.label !== v.tag ? v.label : ""; };
const mlLong = (t) => mlLabel(t) || mlVocabFor(t)?.tag || str(t);
const mlId = (t) => `ml-${slugify(t)}`;
// Rows of the homepage Research section; the same broad areas head llms.txt and knowsAbout.
const strList = (v) => (Array.isArray(v) ? v : str(v).split(/[,;\n]/)).map((x) => stripEmoji(String(x ?? ""))).filter(Boolean);
const AREA_TAGS = (() => { const v = strList(settings.areaTags); return v.length ? v : ["Software Maintenance & Evolution", "Program Comprehension", "Code Clones", "Refactoring", "Empirical SE", "AI4SE", "SE4AI", "Green & Sustainable SE"]; })();
const ML_AREA_TAGS = (() => { const v = strList(settings.mlAreaTags); return v.length ? v : ["Model Merging", "Model Compression", "Out-of-Distribution Generalization", "Code Language Models", "LLM-Generated Code", "Efficient & Green LLMs"]; })();

// Expected PhD completion (about.education PhD row `expected`, e.g. "Aug 2028").
const MONTHS_LONG = ["January", "February", "March", "April", "May", "June", "July", "August", "September", "October", "November", "December"];
const EDU = (about.education || []).filter((e) => e && e.degree);
const PHD_ROW = EDU.find((e) => /ph\.?\s*d/i.test(str(e.degree)));
const EXPECTED = (() => {
  const raw = stripEmoji(PHD_ROW?.expected || about.expected || hero.expected);
  const iso = raw.match(/^(\d{4})-(\d{2})/);
  if (iso) return ["Jan", "Feb", "Mar", "Apr", "May", "Jun", "Jul", "Aug", "Sep", "Oct", "Nov", "Dec"][+iso[2] - 1] + " " + iso[1];
  return raw;
})();
// "Aug 2028" -> "August 2028" for prose.
const EXPECTED_LONG = EXPECTED.replace(/^([A-Za-z]{3})[a-z]*\.?(?=\s)/, (m, a) => MONTHS_LONG.find((x) => x.startsWith(a)) || m);

// Documents (CV, statements). Only entries with a URL are shown; settings.resumeUrl still
// works as the CV, but only when documents.json has no CV row at all (a hidden or empty CV row
// means the owner chose to show no CV).
const DOC_LABELS = { cv: "CV", resume: "Résumé", research_statement: "Research Statement", teaching_statement: "Teaching Statement", diversity_statement: "Diversity Statement", edi_statement: "EDI Statement", publication_list: "Publication List", teaching_portfolio: "Teaching Portfolio", cover_letter: "Cover Letter" };
// In the admin's order; a hidden document (admin: Documents -> Hide) is left out everywhere.
const DOC_ROWS = items(readJson("documents", { items: [] }));
const documents = DOC_ROWS
  .filter((d) => d && safeUrl(d.url) && !(d.hidden === true || /^(true|yes|1)$/i.test(str(d.hidden))))
  .map((d) => ({ kind: str(d.kind) || "other", url: safeUrl(d.url), label: stripEmoji(d.label) || DOC_LABELS[str(d.kind)] || "Document" }));
if (safeUrl(settings.resumeUrl) && !DOC_ROWS.some((d) => d && str(d.kind) === "cv")) documents.unshift({ kind: "cv", url: safeUrl(settings.resumeUrl), label: "CV" });
const cvDoc = documents.find((d) => d.kind === "cv") || documents.find((d) => d.kind === "resume");

// Navigation labels come from the same headings.json the React site uses.
const hnav = (k, d) => stripEmoji(headings?.[k]?.nav) || d;
// Page titles and intro lines for /faq/, /photos/ and /about/ (admin: Sections & Headings).
const htitle = (k, d) => stripEmoji(headings?.[k]?.title) || d;
const hsub = (k) => stripEmoji(headings?.[k]?.subtitle);
const BLOG_SHOWN = !(headings?.blog?.hidden === true || settings.blogInNav === false);
const BLOG_FEED_TITLE = `${stripEmoji(headings?.blog?.title) || "Blog"} | ${NAME}`;
// Privacy page: the date of the built-in text, and the text itself (same in api/seo/lib/gen.php).
const PRIVACY_DATE = "2026-12-20";
// The owner's save date only when the owner's own text is used; else the built-in text's date.
const PRIVACY_UPDATED = (str(settings.privacyText) && isoDay(settings.privacyUpdated)) || PRIVACY_DATE;
const PRIVACY_DEFAULT = [
  "This page explains what this website collects when you visit, and why. It never sells your information. The only outside companies that receive data are Google (Google Analytics and YouTube videos) and Microsoft (Clarity), as explained below.",
  "## Visit counts",
  "The site counts visits by country and by province or state, to see roughly where readers come from. The country comes from the time zone your browser reports. The province or state comes from your network address, looked up on this website's own server in the free DB-IP Lite list ([IP geolocation by DB-IP](https://db-ip.com)); the address is not sent anywhere for this. This counter sets no cookies and keeps no IP addresses in its statistics. To count each network only once a day, it keeps a scrambled (hashed) short form of the network address for that day only, then deletes it. If your browser sends Do Not Track or Global Privacy Control, you are not counted.",
  "## Google Analytics",
  "Every page also uses Google Analytics, which shows which pages people read. Google Analytics sets cookies and sends Google your IP address and browser details. Google signals and advertising features are turned off. If your browser sends Do Not Track or Global Privacy Control, Google Analytics does not load at all.",
  "## Microsoft Clarity",
  "Every page also uses Microsoft Clarity, which shows how visitors use the page, for example where they click and how far they scroll, and can replay a visit. What you type into the contact form is hidden from it. Clarity sets cookies and sends Microsoft your IP address and browser details. Like Google Analytics, it does not load if your browser sends Do Not Track or Global Privacy Control.",
  "## Contact form",
  "If you send a message with the contact form, your name, email address and message are emailed to me so I can reply. The website does not store them. To stop repeated messages, the server also keeps a scrambled (hashed) form of your network address for two minutes. It is deleted the next time the form is used after that.",
  "## Server logs",
  "Like almost every website, the hosting company keeps standard server logs (IP address, page, browser and time) to keep the site safe and running.",
  "## Other things on the page",
  "- Fonts and images load from this website, not from other companies.\n- Videos use YouTube's privacy-enhanced mode. When a video is shown, your browser loads it from YouTube (Google), which sees your IP address.\n- Your light or dark theme choice is saved in your own browser only.\n- The small visitor map in the footer uses map shapes from [svg-maps](https://github.com/VictorCazanave/svg-maps) by Victor Cazanave (CC BY 4.0).",
  "## Questions",
  "To ask what is known about you, or to have a message you sent deleted, get in touch through the [Contact section](/#contact).",
].join("\n\n");
// Title line under the name (admin: Home / Hero -> Title line); any text is used as entered.
const NAME_LINE = ((l) => (EXPECTED && !/expected/i.test(l) ? `${l} · expected ${EXPECTED}` : l))(
  idStr(hero.title) || idStr(hero.titleLine) || idStr(hero.line2) || "PhD Researcher in Computer Science · University of Saskatchewan");
// The title line as HTML: each " · " part kept on one line (a part over 40 characters may still wrap).
// The title line as parts (.np) with separate dots (.sp). CSS: "expected ..." (.ex) on its own line and
// its dot hidden; on phones every part on its own line with no dots, so no line starts or ends with "·".
const nameLineHtml = () => NAME_LINE.split(" · ").map((x, i) => { const ex = i > 0 && /^expected\b/i.test(x); return (i ? `<span class="sp${ex ? " sx" : ""}"> · </span>` : "") + `<span class="${x.length <= 40 ? "nw " : ""}np${ex ? " ex" : ""}">${esc(x)}</span>`; }).join("");
const asSlugs = (v) => (Array.isArray(v) ? v : str(v).split(/[,;\n]/)).map((x) => slugify(x)).filter(Boolean);
const THEMES = Array.isArray(research?.themes) && research.themes.some((t) => t && (t.title || t.label))
  ? research.themes
    .map((t) => ({ id: slugify(t.id || t.title || t.label), name: stripEmoji(t.title || t.label), papers: asSlugs(t.paper_slugs && asSlugs(t.paper_slugs).length ? t.paper_slugs : t.papers),
      summary: stripEmoji(t.summary || t.description), keyResult: stripEmoji(t.key_result), keywords: (Array.isArray(t.keywords) ? t.keywords : str(t.keywords).split(/[,;\n]/)).map(stripEmoji).filter(Boolean) }))
    .filter((t) => t.id && t.name)
    // research.also (slugs; shown on the homepage as the "Also" line) becomes a last theme,
    // so those papers are not left out of /publications/ "By theme" and llms.txt.
    .concat(Array.isArray(research?.also) && research.also.length ? [{ id: "other-work", name: "Other work", papers: asSlugs(research.also) }] : [])
  : FALLBACK_THEMES;

function parseAuthors(p) {
  if (Array.isArray(p.authors_full) && p.authors_full.length) return p.authors_full.map(str).filter(Boolean);
  return str(p.authors).split(/\s*,\s*|\s+and\s+/).map((s) => s.trim()).filter((s) => s && !/^et\.? al\.?$/i.test(s));
}

function normalize(p, i) {
  const doi = normDoi(p.doi);
  const preprint = str(p.preprint);
  let arxiv = str(p.arxiv).replace(/^arxiv:/i, "");
  const am = preprint.match(/arxiv\.org\/(?:abs|pdf)\/(\d{4}\.\d{4,5})/i);
  if (!arxiv && am) arxiv = am[1];
  let pdf = str(p.pdf) || (preprint.startsWith("/") && /\.pdf$/i.test(preprint) ? preprint : "");
  const pdfExists = pdf && (CHECK_ONLY || existsSync(path.join(DIST, safeDecode(pdf))));
  if (pdf && !pdfExists) { console.warn(`  [seo] warn: ${pdf} not found in dist; PDF link omitted`); pdf = ""; }
  const pages = str(p.pages).replace(/^pp?\.\s*/i, "");
  const [fp, lp] = pages.split(/\s*[-–]+\s*/);
  const authors = parseAuthors(p);
  const vt = `${str(p.venue)} ${str(p.track)}`;
  const type = str(p.type).toLowerCase().replace(/[\s-]+/g, "_") || (/thesis|dissertation/i.test(vt) ? "thesis" : /doctoral symposium/i.test(vt) ? "doctoral_symposium" : /journal|proceedings of the acm on|transactions/i.test(p.venue) ? "journal" : /poster/i.test(p.venue) ? "poster" : /workshop/i.test(p.venue) ? "workshop" : "conference");
  const title = str(p.title);
  // Thesis: the repository handle is its persistent identifier (in place of a DOI).
  const hRaw = str(p.handle).replace(/^hdl:\s*/i, "");
  const handle = /^https?:\/\//i.test(hRaw) ? hRaw.replace(/^http:/i, "https:") : hRaw ? `https://hdl.handle.net/${hRaw}` : "";
  const degreeText = [p.dissertation_name, p.in_support_of, p.degree, p.venue].map(str).join(" ");
  const level = /m\.?\s?sc|master/i.test(degreeText) ? "msc" : /ph\.?\s?d|doctor/i.test(degreeText) ? "phd" : "";
  const eduDegree = level && EDU.map((e) => stripEmoji(e.degree)).find((d) => (level === "msc" ? /m\.?\s?sc|master/i : /ph\.?\s?d|doctor/i).test(d));
  const institution = str(p.institution) || str(p.publisher)
    || (str(p.venue).match(/University of [A-Z][A-Za-z]+(?: [A-Z][A-Za-z]+)*|[A-Z][A-Za-z]+(?: [A-Z][A-Za-z]+)* University/) || [""])[0] || str(p.venue);
  // A placeholder ("", " ", "-", "none", "#") is not a link: Slides/Video show only for real URLs.
  const media = (u) => (/^\s*(-+|#|none|null|n\/?a|tbd|todo)?\s*$/i.test(str(u)) ? "" : safeUrl(u));
  const tags = [...new Set((Array.isArray(p.tags) ? p.tags : str(p.tags).split(/[,;\n]/)).map((t) => stripEmoji(String(t ?? ""))).filter(Boolean)
    .map((t) => vocabFor(t)?.tag || t))];
  const ml = [...new Set((Array.isArray(p.ml_topics) ? p.ml_topics : str(p.ml_topics).split(/[;\n]/)).map((t) => stripEmoji(String(t ?? ""))).filter(Boolean)
    .map((t) => mlVocabFor(t)?.tag || t))];
  const equal = (Array.isArray(p.equal_contribution) ? p.equal_contribution : str(p.equal_contribution).split(/[,;\n]/)).map(str).filter(Boolean);
  const slug = str(p.slug) || slugify(title);
  const haystack = [title, ...(p.keywords || [])].join(" ");
  const themes = THEMES.filter((t) => (t.papers ? t.papers.includes(slug) : t.re.test(title))).map((t) => t.id);
  if (!themes.length) THEMES.filter((t) => t.re && t.re.test(haystack)).forEach((t) => themes.push(t.id));
  return {
    raw: p, index: i, title, slug, type, doi, arxiv, pdf,
    // published_date counts only as a real day (2026-07-15); anything else falls back to the year (a warning says so).
    year: str(p.year), date: isoDay(p.published_date) || str(p.year),
    venue: str(p.venue), venueFull: str(p.venue_full) || str(p.venue), venueShort: str(p.venue_short) || venueShortOf(str(p.venue), str(p.year)),
    publisher: str(p.publisher), volume: str(p.volume), issue: str(p.issue), issn: str(p.issn),
    firstPage: str(p.first_page) || (fp && /^\d+$/.test(fp) ? fp : ""), lastPage: str(p.last_page) || (lp && /^\d+$/.test(lp) ? lp : ""),
    pages, pagesText: pages.replace(/\s*[-–]+\s*/, "–"), authors, award: stripEmoji(p.award), abstract: str(p.abstract), description: stripEmoji(p.description),
    problem: str(p.problem), relevant: (p.relevant_to || []).map(str).filter(Boolean), keywords: (p.keywords || []).map(str).filter(Boolean),
    code: safeUrl(p.code_url), tool: safeUrl(p.tool_url), toolName: stripEmoji(p.tool_name), seoTitle: stripEmoji(p.seo_title), artifact: safeUrl(p.artifact_url), dataset: safeUrl(p.dataset_url),
    video: media(p.video), slides: media(p.slides_url), handle, institution,
    dissertationName: stripEmoji(p.dissertation_name) || (level === "msc" ? "M.Sc. thesis" : level === "phd" ? "Ph.D. thesis" : "Thesis"),
    inSupportOf: stripEmoji(p.in_support_of) || stripEmoji(p.degree) || eduDegree || "",
    tags, ml, equal, bibtex: str(p.bibtex), track: str(p.track), themes,
    myRole: stripEmoji(p.my_role), venueRank: stripEmoji(p.venue_rank),
    // status "accepted": not yet in the proceedings ("Accepted, to appear in ..."); seo_description: the owner's meta description.
    accepted: str(p.status).toLowerCase() === "accepted", seoDesc: stripEmoji(p.seo_description),
    displayKeywords: (Array.isArray(p.display_keywords) ? p.display_keywords : str(p.display_keywords).split(/[,;\n]/)).map((t) => stripEmoji(String(t ?? ""))).filter(Boolean),
    url: `${SITE}/publications/${str(p.slug) || slugify(title)}/`,
  };
}

// ---------------------------------------------------------------- validation
const KNOWN_TYPES = ["conference", "journal", "workshop", "poster", "doctoral_symposium", "thesis"];
const TYPE_LABEL = { doctoral_symposium: "Doctoral Symposium", thesis: "Thesis", poster: "Poster", workshop: "Workshop", journal: "Journal", conference: "Conference" };
// Same person in two spellings: "Ajmain Inqiad Alam" / "A. I. Alam" / "Alam, A. I.".
const nameParts = (n) => {
  let s = str(n).toLowerCase().replace(/[.]/g, " ").replace(/\s+/g, " ").trim();
  if (s.includes(",")) { const [l, f] = s.split(",").map((x) => x.trim()); s = `${f} ${l}`; }
  const w = s.split(" ").filter(Boolean);
  return { last: w[w.length - 1] || "", first: (w[0] || "")[0] || "", full: w.join(" ") };
};
function sameAuthor(a, b) {
  if (isOwner(a) && isOwner(b)) return true;
  const x = nameParts(a), y = nameParts(b);
  return x.full === y.full || (x.last === y.last && x.first === y.first);
}
// No short name: "ICSME 2026" from "… (ICSME)", else the venue name with its year.
function venueShortOf(venue, year) {
  const acr = venue.match(/\(([A-Z][A-Za-z-]+)\)/)?.[1];
  if (acr) return [acr, year].filter(Boolean).join(" ");
  return [venue, year && !venue.includes(year) ? year : ""].filter(Boolean).join(" ");
}
const isEqual = (p, a) => p.equal.length > 1 && p.equal.some((n) => sameAuthor(a, n));
const errors = [];
const pubs = pubsRaw.map(normalize);
const seen = new Map();
for (const p of pubs) {
  const label = `publication #${p.index + 1} "${clip(p.title, 60) || "(untitled)"}"`;
  if (!p.title) errors.push(`${label}: missing title`);
  if (!/^\d{4}$/.test(p.year)) errors.push(`${label}: missing or invalid year`);
  if (!p.venue) errors.push(`${label}: missing venue`);
  if (!p.doi && !p.arxiv && !(p.type === "thesis" && p.handle)) console.warn(`  [seo] warn: ${label} has no DOI or arXiv id${p.type === "thesis" ? " (or, for a thesis, a handle)" : ""} yet: its page has no DOI link, citation_doi or identifier until one is added`);
  if (p.handle && !/^https:\/\/hdl\.handle\.net\/\d+(\.\d+)*\/\S+$/.test(p.handle)) errors.push(`${label}: handle "${str(p.raw.handle)}" is not a handle (expected https://hdl.handle.net/<prefix>/<id>)`);
  if (!KNOWN_TYPES.includes(p.type)) console.warn(`  [seo] warn: ${label} has unknown type "${p.type}" (known: ${KNOWN_TYPES.join(", ")})`);
  for (const t of p.tags) if (!vocabFor(t)) console.warn(`  [seo] warn: ${label} tag "${t}" is not in settings.tagVocabulary`);
  for (const t of p.ml) if (ML_VOCAB.length && !mlVocabFor(t)) console.warn(`  [seo] warn: ${label} ML topic "${t}" is not in settings.mlTopicVocabulary`);
  for (const n of p.equal) if (!p.authors.some((a) => sameAuthor(a, n))) console.warn(`  [seo] warn: ${label} equal_contribution name "${n}" is not one of its authors`);
  if (p.doi && !/^10\.\d{4,9}\/\S+$/.test(p.doi)) errors.push(`${label}: DOI "${p.doi}" is not a bare DOI (expected 10.xxxx/...)`);
  if (p.arxiv && !/^\d{4}\.\d{4,5}(v\d+)?$/.test(p.arxiv)) errors.push(`${label}: arXiv id "${p.arxiv}" is malformed`);
  if (p.slug.length > 120) errors.push(`${label}: slug "${p.slug.slice(0, 40)}…" is longer than 120 characters`);
  if (!/^[a-z0-9]+(-[a-z0-9]+)*$/.test(p.slug)) errors.push(`${label}: slug "${p.slug}" must be lowercase kebab-case`);
  if (seen.has(p.slug)) errors.push(`${label}: duplicate slug "${p.slug}" (also used by #${seen.get(p.slug) + 1})`);
  seen.set(p.slug, p.index);
  if (!p.authors.length) errors.push(`${label}: no authors`);
  if (!Array.isArray(p.raw.authors_full) || !p.raw.authors_full.length) console.warn(`  [seo] warn: ${label} has no authors_full; using the abbreviated author string`);
  if (!p.abstract) console.warn(`  [seo] warn: ${label} has no abstract (Google Scholar needs a visible abstract)`);
  if (str(p.raw.published_date) && !isoDay(p.raw.published_date)) console.warn(`  [seo] warn: ${label} published_date "${str(p.raw.published_date)}" is not a date like 2026-07-15, so the year is used`);
}
const slugs = new Set(pubs.map((p) => p.slug));
for (const f of faqItems) {
  for (const m of str(f.a).matchAll(/\/publications\/([a-z0-9-]+)\//g)) {
    if (!slugs.has(m[1])) console.warn(`  [seo] warn: FAQ "${clip(f.q, 50)}" links to unknown paper /publications/${m[1]}/`);
  }
}
if (errors.length) {
  console.error("\n  SEO content validation failed:\n" + errors.map((e) => "   - " + e).join("\n") + "\n");
  console.error("  Fix these in the admin (Publications) or src/content/publications.json.");
  process.exit(1);
}
if (CHECK_ONLY) {
  console.log(`  [seo] content OK: ${pubs.length} publications, ${faqItems.length} FAQ items`);
  process.exit(0);
}
if (!existsSync(path.join(DIST, "index.html"))) {
  console.error(`  [seo] ${DIST}/index.html not found; run vite build first`);
  process.exit(1);
}
// Visitor-country beacon for the static pages (/visit.js, from scripts/visit-beacon.js; same
// rules as the homepage's useVisitBeacon). Only when the backend that answers it
// (cpanel-backend/api/visit.php) is in the repo, because these pages cannot ask content.php
// first; the backend's api/ folder must be uploaded together with the site.
const BACKEND_API = path.resolve(process.env.BACKEND_API_DIR || path.join(ROOT, "..", "cpanel-backend", "api"));
const VISIT_ON = existsSync(path.join(BACKEND_API, "visit.php"));
const VISIT_SRC = VISIT_ON ? readFileSync(path.join(ROOT, "scripts", "visit-beacon.js")) : null;
// Pages ask for /visit.js?v=<content hash>: .htaccess caches that URL for a year (immutable),
// and a changed script gets a new URL. Plain /visit.js stays short-lived (1 day).
const VISIT_URL = VISIT_ON ? `/visit.js?v=${createHash("sha256").update(VISIT_SRC).digest("hex").slice(0, 10)}` : "";
if (VISIT_ON) writeFileSync(path.join(DIST, "visit.js"), VISIT_SRC);
else if (existsSync(path.join(DIST, "visit.js"))) rmSync(path.join(DIST, "visit.js"));
console.log(`  [seo] visitor beacon on static pages: ${VISIT_ON ? "on (/visit.js)" : "off (no cpanel-backend/api/visit.php)"}`);

pubs.sort((a, b) => b.date.localeCompare(a.date) || a.index - b.index);
// lastmod: an explicit `updated` date on a paper, else its publication date. The homepage and the
// list pages take the newest date of what they show. Pages without a known date get no lastmod.
const paperLastmod = (p) => newest(p.raw.updated, p.date);
const PUBS_LASTMOD = newest(pubs.map(paperLastmod));
const blogLastmod = (b) => newest(b.updated, b.date);
// Dated news/awards/roles (YYYY-MM-DD `date`, SPEC-round3 §13) also change the homepage.
const HOME_LASTMOD = newest(PUBS_LASTMOD, metricsJson.updated, blogPosts.map(blogLastmod),
  [...newsItems, ...highlights, ...serviceItems, ...leadership].map((x) => x && x.date));
const softwareItems = softwareRaw.filter((s) => {
  const ok = slugs.has(slugify(s.paper_slug)) || isStandaloneTool(s);
  if (!ok) console.warn(`  [seo] warn: Tools & Benchmarks item "${s.name}" names paper_slug "${s.paper_slug}", which is not a publication; left out`);
  return ok;
});

// ---------------------------------------------------------------- images
// Pixel size from the file header (JPEG incl. EXIF rotation, PNG, GIF, WebP), so pages can
// carry width/height (no layout shift) and JSON-LD can state the real dimensions.
function imageSize(buf) {
  if (!buf || buf.length < 30) return null;
  if (buf.readUInt32BE(0) === 0x89504e47) return { w: buf.readUInt32BE(16), h: buf.readUInt32BE(20) };
  if (buf.toString("ascii", 0, 3) === "GIF") return { w: buf.readUInt16LE(6), h: buf.readUInt16LE(8) };
  if (buf.toString("ascii", 0, 4) === "RIFF" && buf.toString("ascii", 8, 12) === "WEBP") {
    const t = buf.toString("ascii", 12, 16);
    if (t === "VP8 ") return { w: buf.readUInt16LE(26) & 0x3fff, h: buf.readUInt16LE(28) & 0x3fff };
    if (t === "VP8L") { const b = buf.readUInt32LE(21); return { w: (b & 0x3fff) + 1, h: ((b >>> 14) & 0x3fff) + 1 }; }
    if (t === "VP8X") return { w: 1 + buf.readUIntLE(24, 3), h: 1 + buf.readUIntLE(27, 3) };
    return null;
  }
  if (buf[0] !== 0xff || buf[1] !== 0xd8) return null;
  let i = 2, rotated = false;
  while (i + 9 < buf.length) {
    if (buf[i] !== 0xff) { i++; continue; }
    const m = buf[i + 1];
    if (m === 0xff) { i++; continue; }
    if (m === 0xd8 || m === 0x01 || (m >= 0xd0 && m <= 0xd7)) { i += 2; continue; }
    const len = buf.readUInt16BE(i + 2);
    if (m === 0xe1 && buf.toString("ascii", i + 4, i + 10) === "Exif\0\0") {
      try { // EXIF orientation 5-8 means the browser shows the image rotated by 90 degrees.
        const t = i + 10, le = buf.toString("ascii", t, t + 2) === "II";
        const u16 = (o) => (le ? buf.readUInt16LE(o) : buf.readUInt16BE(o));
        const u32 = (o) => (le ? buf.readUInt32LE(o) : buf.readUInt32BE(o));
        const ifd = t + u32(t + 4);
        for (let k = 0, n = u16(ifd); k < n; k++) {
          const e = ifd + 2 + k * 12;
          if (u16(e) === 0x0112) { rotated = u16(e + 8) >= 5 && u16(e + 8) <= 8; break; }
        }
      } catch { /* malformed EXIF: ignore */ }
    }
    if (m >= 0xc0 && m <= 0xcf && m !== 0xc4 && m !== 0xc8 && m !== 0xcc) {
      const h = buf.readUInt16BE(i + 5), w = buf.readUInt16BE(i + 7);
      return rotated ? { w: h, h: w } : { w, h };
    }
    i += 2 + len;
  }
  return null;
}
const sizeCache = new Map();
function localImageSize(u) {
  u = str(u);
  if (!u.startsWith("/") || u.startsWith("//")) return null;
  if (sizeCache.has(u)) return sizeCache.get(u);
  const rel = safeDecode(u.split(/[?#]/)[0]);
  let size = null;
  for (const base of [DIST, path.join(ROOT, "public")]) {
    const f = path.join(base, rel);
    if (!f.startsWith(base) || !existsSync(f)) continue;
    try { size = imageSize(readFileSync(f)); } catch { size = null; }
    if (size) break;
  }
  sizeCache.set(u, size);
  return size;
}
// Photos of the owner for Person.image: the hero photo set in the admin, then the bundled portraits.
// Once the owner has set a photo, only that one (the bundled portraits are older photos).
const headshotList = (us) => [...new Set(us.filter(Boolean))].map((u) => ({ u, size: localImageSize(u) })).filter((h) => h.size || /^https?:\/\//.test(h.u));
const OWN_HEADSHOTS = headshotList([safeUrl(PHOTO_SET.jpg), safeUrl(hero.photo), safeUrl(about.photo)]);
// Without one, only the main headshot: one face for Person.image on every page (the older portraits
// are a different look and would weaken the match with the photo on the owner's other profiles).
const HEADSHOTS = OWN_HEADSHOTS.length ? OWN_HEADSHOTS : headshotList(["/images/palash_roy_headshot.jpg"]);
const imageObject = (u, size, extra = {}) => ({ "@type": "ImageObject", contentUrl: abs(encPath(u)), url: abs(encPath(u)), ...(size ? { width: size.w, height: size.h } : {}), ...extra });
// A portrait's photo credit comes from the gallery entry for the same file (admin: Gallery → photo
// credit), so Google's image-licence fields are filled only with what the owner entered.
const galleryCredit = (u) => { const g = galleryItems.find((x) => safeDecode(str(x.image)) === safeDecode(u)); return g ? stripEmoji(g.creditText || g.credit) : ""; };
// Owner and reuse terms for the owner's photos (Google image metadata). The terms are on /privacy/#photos.
const photoRights = (credit) => ({ creditText: credit || NAME, copyrightNotice: `© ${NAME}. All rights reserved.`, license: `${SITE}/privacy/#photos`, acquireLicensePage: `${SITE}/privacy/#photos` });
const PERSON_IMAGES = HEADSHOTS.map((h) => imageObject(h.u, h.size, { caption: NAME, ...photoRights(galleryCredit(h.u)) }));

// ---------------------------------------------------------------- identity graph
function isHiddenSocial(s) { return s.hidden === true || /^(true|yes|1)$/i.test(str(s.hidden)); }
// X/Twitter handle from the (non-hidden) socials.json entry, for twitter:creator.
function xHandle() {
  const x = socials.find((s) => s && !isHiddenSocial(s) && (/^(x|twitter)$/i.test(str(s.platform)) || /\/\/(www\.)?(twitter|x)\.com\//i.test(str(s.url))));
  const m = x && str(x.url).match(/\/\/(?:www\.)?(?:twitter|x)\.com\/([A-Za-z0-9_]{1,15})(?:[/?#]|$)/i);
  return m ? `@${m[1]}` : "";
}
function sameAsList() {
  const out = [];
  const key = (u) => u.toLowerCase().replace(/^https?:\/\/(www\.)?/, "").replace(/\/+$/, "");
  const add = (u) => {
    const url = str(u).replace(/[?&]hl=[a-z-]+$/i, "");
    if (!url || /usask\.ca|doi\.org|arxiv\.org|palashroy\.me/i.test(url)) return; // only pages about him
    if (!out.some((x) => key(x) === key(url))) out.push(url);
  };
  IDS.forEach((i) => add(i.url));
  const shown = socials.filter((s) => s && !isHiddenSocial(s) && /^https?:\/\//.test(str(s.url)));
  if (!socials.some((s) => s && /^https?:\/\//.test(str(s.url)))) EXTRA_SAMEAS.forEach(add);
  shown.forEach((s) => add(s.url));
  return out;
}
// A nomination is not an award: admin `kind: "nomination"`, or the word in its title.
function isNom(h) { return str(h?.kind).toLowerCase() === "nomination" || /nominat|nominee/i.test(stripEmoji(h?.title)); }
// "Title (2024)" + organization -> "Title, Organization (2024)", so each award names who gave it.
const awards = highlights
  .filter((h) => h && stripEmoji(h.title) && !isNom(h))
  .map((h) => {
    const t = stripEmoji(h.title), org = stripEmoji(h.organization);
    const m = t.match(/^(.*?)\s*(\((?:19|20)\d{2}[^)]*\))$/);
    // "Award (IWSC 2023)" with organization "... (IWSC 2023), ...": the venue is named once.
    const mv = !m && t.match(/^(.*?)\s*\(([^()]*?)\s*((?:19|20)\d{2})\)$/);
    const [name, year] = m ? [m[1], m[2]] : mv && mv[2] && org.toLowerCase().includes(mv[2].toLowerCase()) ? [mv[1], `(${mv[3]})`] : [t, ""];
    const orgShort = org && !name.toLowerCase().includes(org.toLowerCase()) ? org : "";
    // Every award ends in its year, "(2026)", even when the organisation already names it.
    const y = year || (/^(19|20)\d{2}$/.test(str(h.year)) ? `(${str(h.year)})` : "");
    return [name, orgShort].filter(Boolean).join(", ") + (y ? " " + y : "");
  });

// knowsAbout: the fixed topics plus the long names of the research areas used on papers
// (always both umbrella areas, AI4SE and SE4AI).
// Two topics are the same when they differ only in capitals or in "&" / "and" ("Model merging" and
// "Model Merging"); the first one listed is kept. Other near-duplicates stay (the owner's own terms
// are never dropped for being merely similar).
const knowsKey = (k) => k.toLowerCase().replace(/&/g, " and ").replace(/\s+/g, " ").trim();
const KNOWS = (() => {
  const out = [];
  const usedTags = new Set(pubs.flatMap((p) => p.tags).map((t) => t.toLowerCase()));
  const usedMl = new Set(pubs.flatMap((p) => p.ml).map((t) => t.toLowerCase()));
  const push = (k) => { if (k && !out.some((x) => knowsKey(x) === knowsKey(k))) out.push(k); };
  for (const k of KNOWS_SEED) push(k);
  for (const v of TAG_VOCAB) {
    if (!v.label || v.label === v.tag) continue;
    if (!UMBRELLA_TAGS.includes(v.tag) && !usedTags.has(v.tag.toLowerCase())) continue;
    push(v.label);
  }
  // The broad SE areas and the AI/ML topics of the Research section (SPEC-round3 §20-21).
  for (const t of AREA_TAGS) if (usedTags.has(t.toLowerCase())) push(tagLabel(t) || t);
  for (const t of ML_AREA_TAGS) if (usedMl.has(t.toLowerCase())) push(mlLong(t));
  return out;
})();
// "In the news" (about.json inTheNews, admin: Biography): third-party pages about him. Articles
// (kind "article") become NewsArticle items in Person.subjectOf (never sameAs: they are not his
// profiles); lab profile pages (kind "profile") are listed on /about/ only.
// A web address needs a real host name: a broken one ("https://", a space in the host) is left out
// with a warning, so it cannot stop the build (same rule as newsOrigin in api/seo/lib/gen.php).
const NEWS_URL_RE = /^https?:\/\/([a-z0-9_-]+\.)*[a-z][a-z0-9_-]*(:\d{1,5})?([/?#].*)?$/i;
const newsUrlOk = (u) => { if (!NEWS_URL_RE.test(u)) return false; try { new URL(u); return true; } catch { return false; } };
const IN_THE_NEWS = (Array.isArray(about.inTheNews) ? about.inTheNews : [])
  .map((n) => ({ title: stripEmoji(n?.title), url: /^https?:\/\//i.test(str(n?.url)) ? str(n.url) : "", publisher: stripEmoji(n?.publisher), date: isoDay(n?.date), kind: str(n?.kind).toLowerCase() === "profile" ? "profile" : "article" }))
  .filter((n) => {
    if (!n.title || !n.url) return false;
    if (newsUrlOk(n.url)) return true;
    console.warn(`  [seo] warn: In the news "${clip(n.title, 60)}": the address "${n.url}" is not a valid web address, so it is left out`);
    return false;
  });
const NEWS_ARTICLES = IN_THE_NEWS.filter((n) => n.kind === "article" && n.date).sort((a, b) => b.date.localeCompare(a.date)).map((n) => ({
  "@type": "NewsArticle", headline: clip(n.title, 110), url: n.url, datePublished: n.date,
  ...(n.publisher ? { publisher: { "@type": "Organization", name: n.publisher, url: new URL(n.url).origin + "/" } } : {}),
}));
const PERSON_DESC = SUMMARY_TEXT + (EXPECTED_LONG ? ` PhD expected ${EXPECTED_LONG}.` : "");
// "At a glance" facts written by the owner (about.json glance: strings or {icon, text}), on /about/
// and in llms.txt "Key facts".
const GLANCE = (Array.isArray(about.glance) ? about.glance : []).map((g) => stripEmoji(typeof g === "string" ? g : isObj(g) ? g.text : "")).filter(Boolean);
// Where he works, only when the content itself names the city (no birthplace or nationality).
const WORK_LOCATION = [...GLANCE, ...(Array.isArray(about.paragraphs) ? about.paragraphs : [])].some((t) => /saskatoon/i.test(str(t)))
  ? { "@type": "Place", name: "Saskatoon, Saskatchewan, Canada" } : null;
const IMAGE_FALLBACK = { "@type": "ImageObject", url: IMAGE, contentUrl: IMAGE, caption: NAME, ...photoRights("") };
// full: the whole profile (homepage, /about/, blog). Otherwise a medium node for the paper, list and
// FAQ pages: enough on each page by itself to tie the papers to his name, photo and profiles (search
// engines do not reliably follow the @id to the homepage), without the long lists.
function personNode(full = true) {
  const base = { "@type": "Person", "@id": PERSON_ID, name: NAME, url: `${SITE}/` };
  if (!full) {
    return {
      ...base, alternateName: ALT_NAMES, image: PERSON_IMAGES[0] || IMAGE_FALLBACK, jobTitle: JOB_TITLE, affiliation: AFFILIATION,
      identifier: IDS.map((i) => ({ "@type": "PropertyValue", ...i })), sameAs: sameAsList(),
    };
  }
  return {
    ...base,
    givenName: GIVEN, additionalName: ADDITIONAL, familyName: FAMILY,
    alternateName: ALT_NAMES,
    description: PERSON_DESC,
    jobTitle: JOB_TITLE,
    image: PERSON_IMAGES.length ? PERSON_IMAGES : [IMAGE_FALLBACK],
    affiliation: AFFILIATION,
    memberOf: MEMBER_OF,
    alumniOf: ALUMNI_OF,
    ...(WORK_LOCATION ? { workLocation: WORK_LOCATION } : {}),
    ...(NEWS_ARTICLES.length ? { subjectOf: NEWS_ARTICLES } : {}),
    award: awards,
    knowsAbout: KNOWS,
    identifier: IDS.map((i) => ({ "@type": "PropertyValue", ...i })),
    sameAs: sameAsList(),
    mainEntityOfPage: { "@id": `${SITE}/#profilepage` },
  };
}
const websiteNode = {
  "@type": "WebSite", "@id": WEBSITE_ID, url: `${SITE}/`, name: NAME, inLanguage: "en",
  description: idStr(SEO.websiteDescription) || `Research website of ${NAME}: publications, software and contact.`, publisher: { "@id": PERSON_ID }, about: { "@id": PERSON_ID },
};
const homeGraph = {
  "@context": "https://schema.org",
  "@graph": [
    websiteNode,
    {
      "@type": "ProfilePage", "@id": `${SITE}/#profilepage`, url: `${SITE}/`,
      name: idStr(SEO.ogTitle) || `${NAME} | ${JOB_TITLE} | ${AFFILIATION[0] ? AFFILIATION[0].name : "University of Saskatchewan"}`,
      isPartOf: { "@id": WEBSITE_ID }, mainEntity: { "@id": PERSON_ID }, about: { "@id": PERSON_ID },
      ...(HOME_LASTMOD ? { dateModified: isoStamp(HOME_LASTMOD) } : {}), inLanguage: "en",
      hasPart: pubs.map((p) => ({ "@type": p.type === "thesis" ? "Thesis" : "ScholarlyArticle", "@id": p.url + "#article", url: p.url, name: p.title })),
    },
    personNode(true),
  ],
};

// Pristine shells (dist/_seo/shells/): the prerendered homepage and blog pages before any of the
// edits below, for the PHP renderer, which applies the same edits from live data. A file that
// still has its <!--SEO-GRAPH--> placeholder is pristine and is copied there; one that has already
// been through this script (a second run on a built dist, e.g. the parity harness) is first put
// back from its pristine copy, so running this script twice gives the same output.
const SEO_DIR = path.join(DIST, "_seo");
const SHELL_DIR = path.join(SEO_DIR, "shells");
const SHELLS = [];
function shell(rel) {
  const file = path.join(DIST, rel), keep = path.join(SHELL_DIR, rel);
  if (!existsSync(file)) return;
  if (readFileSync(file, "utf8").includes("<!--SEO-GRAPH-->")) { mkdirSync(path.dirname(keep), { recursive: true }); copyFileSync(file, keep); }
  else if (existsSync(keep)) copyFileSync(keep, file);
  if (existsSync(keep)) SHELLS.push(rel);
}
shell("index.html");
(function walkShells(dir) {
  if (!existsSync(dir)) return;
  for (const f of readdirSync(dir).sort()) {
    const p = path.join(dir, f);
    if (statSync(p).isDirectory()) walkShells(p);
    else if (f === "index.html") shell(path.relative(DIST, p));
  }
})(path.join(DIST, "blog"));
function injectGraph(file, graph) {
  if (!existsSync(file)) return false;
  let html = readFileSync(file, "utf8");
  const tag = ldScript(graph);
  // Function replacements: a "$'" or "$&" in the content must not be read as a pattern.
  if (html.includes("<!--SEO-GRAPH-->")) html = html.replace("<!--SEO-GRAPH-->", () => tag);
  else { console.warn(`  [seo] warn: no <!--SEO-GRAPH--> placeholder in ${path.relative(DIST, file)}; inserting before </head>`); html = html.replace("</head>", () => tag + "\n</head>"); }
  writeFileSync(file, html);
  return true;
}
injectGraph(path.join(DIST, "index.html"), homeGraph);
// twitter:creator follows the admin-editable X entry in socials.json (removed when none).
function fixCreator(file) {
  if (!existsSync(file)) return;
  const html = readFileSync(file, "utf8"), h = xHandle();
  const out = html.replace(/[ \t]*<meta name="twitter:creator" content="[^"]*"\s*\/?>\n?/, h ? `  <meta name="twitter:creator" content="${esc(h)}" />\n` : "");
  if (out !== html) writeFileSync(file, out);
}
// Sharing image of the homepage and blog shells (og:image / twitter:image): Search & sharing image,
// else the profile photo (the 1200px JPEG of an upload); a post's cover replaces it (postHead).
function shareImage(html) {
  const setMeta = (attr, key, val) => {
    const re = new RegExp(`(<meta ${attr}="${key.replace(/[.*+?^${}()|[\]\\]/g, "\\$&")}" content=")[^"]*(")`);
    html = html.replace(re, (_, a, b) => a + esc(val) + b);
  };
  const img = safeUrl(SEO.image) || safeUrl(hero.photo) || safeUrl(about.photo);
  if (img) {
    const u = abs(encPath(img));
    setMeta("property", "og:image", u);
    setMeta("name", "twitter:image", u);
    const size = localImageSize(img);
    if (size) { setMeta("property", "og:image:width", String(size.w)); setMeta("property", "og:image:height", String(size.h)); }
    else html = html.replace(/[ \t]*<meta property="og:image:(?:width|height)" content="[^"]*"\s*\/?>\n?/g, "");
  }
  setMeta("property", "og:image:alt", OG_ALT); setMeta("name", "twitter:image:alt", OG_ALT);
  return html;
}
fixCreator(path.join(DIST, "index.html"));
// Homepage head from settings.seo (admin: Site Settings -> Search & sharing; empty fields keep the
// built-in text) and the hero photo: with hero.photo / about.photo set, the LCP preload points at
// that photo (it used to keep preloading the bundled headshot) and the hero shows it. The PHP
// renderer applies the same function (homePatch in cpanel-backend/api/seo/lib/shells.php).
function homeHead(html) {
  const v = (k) => stripEmoji(SEO[k]);
  const setMeta = (attr, key, val) => {
    const re = new RegExp(`(<meta ${attr}="${key.replace(/[.*+?^${}()|[\]\\]/g, "\\$&")}" content=")[^"]*(")`);
    html = html.replace(re, (_, a, b) => a + esc(val) + b);
  };
  // The owner's name or email changed since the build (admin: Identity): the shell's head, wordmark,
  // hero heading and <noscript> line still carry the build's. Author lists keep the published names.
  const builtName = (html.match(/<meta name="author" content="([^"]*)"/) || [])[1] || "";
  if (builtName && builtName !== esc(NAME)) {
    const cut = html.indexOf(`<script type="application/ld+json">`), end = cut < 0 ? html.indexOf("</head>") : cut;
    if (end > 0) html = html.slice(0, end).split(builtName).join(esc(NAME)) + html.slice(end);
    html = html.replace(/(<a [^>]*class="wordmark[^"]*"[^>]*>)([^<]*)(<\/a>)/, (m, a, t, b) => (t === builtName ? a + esc(NAME) + b : m))
      .replace(/(<h1 class="hero-name" id="hero-name">)([^<]*)(<\/h1>)/, (m, a, t, b) => (t === builtName ? a + esc(NAME) + b : m));
  }
  html = html.replace(/<noscript>[\s\S]*?<\/noscript>/, (m) => {
    const e = (m.match(/mailto:([^"]+)"/) || [])[1];
    let out = builtName && builtName !== esc(NAME) ? m.split(builtName).join(esc(NAME)) : m;
    if (e && e !== EMAIL) out = out.split(e).join(EMAIL);
    return out;
  });
  setMeta("property", "profile:first_name", GIVEN);
  setMeta("property", "profile:last_name", FAMILY);
  if (v("title")) html = html.replace(/<title>[^<]*<\/title>/, () => `<title>${esc(v("title"))}</title>`);
  if (v("description")) setMeta("name", "description", v("description"));
  if (v("ogTitle")) setMeta("property", "og:title", v("ogTitle"));
  if (v("ogDescription")) setMeta("property", "og:description", v("ogDescription"));
  if (v("twitterTitle")) setMeta("name", "twitter:title", v("twitterTitle"));
  if (v("twitterDescription")) setMeta("name", "twitter:description", v("twitterDescription"));
  html = shareImage(html);
  const photo = hero.photo || about.photo;
  const SIZES = "(min-width: 768px) 200px, 96px";
  if (photo && typeof photo === "string") {
    const ph = esc(photo);
    const pre = PHOTO_SET.srcset ? `<link rel="preload" as="image" type="${PHOTO_SET.type}" fetchpriority="high" imagesrcset="${esc(PHOTO_SET.srcset)}" imagesizes="${SIZES}">` : `<link rel="preload" as="image" href="${ph}" fetchpriority="high">`;
    const im = `<img src="${ph}" alt="${esc(PHOTO_ALT)}" class="hero-photo" width="200" height="200" decoding="async" fetchpriority="high">`;
    html = html.replace(/<link rel="preload" as="image"[^>]*imagesrcset="[^"]*headshot[^"]*"[^>]*>/, () => pre)
      .replace(/(<div class="hero-photo-wrap">)(?:<picture>[\s\S]*?<\/picture>|<img [^>]*>)(<\/div>)/, (_, a, b) => a + (PHOTO_SET.srcset ? `<picture><source srcset="${esc(PHOTO_SET.srcset)}" sizes="${SIZES}" type="${PHOTO_SET.type}">${im}</picture>` : im) + b);
  } else {
    html = html.replace(/(<div class="hero-photo-wrap">(?:<picture>[\s\S]*?)?<img [^>]*?alt=")([^"]*)(")/, (_, a, t, b) => a + esc(PHOTO_ALT) + b);
  }
  return html;
}
{
  const f = path.join(DIST, "index.html");
  const html = readFileSync(f, "utf8"), out = homeHead(html);
  if (out !== html) writeFileSync(f, out);
}
// Prerendered blog pages share the homepage shell: /blog/ gets WebSite + Person; each
// published post also gets a BlogPosting node and an article head (og:type article, its
// cover as og:image, no profile:* or publications.md alternate).
const blogGraph = { "@context": "https://schema.org", "@graph": [websiteNode, { ...personNode(true), mainEntityOfPage: undefined }, breadcrumbLd([["Home", `${SITE}/`], ["Blog", `${SITE}/blog/`]])] };
const absUrl = (u) => (/^https?:\/\//i.test(str(u)) ? str(u) : /^\//.test(str(u)) ? SITE + str(u) : "");
function postGraph(b, slug) {
  const url = `${SITE}/blog/${encodeURIComponent(slug)}/`;
  const cover = absUrl(b.cover);
  const tags = (Array.isArray(b.tags) ? b.tags : str(b.tags).split(",")).map((t) => stripEmoji(String(t)).trim()).filter(Boolean);
  return { "@context": "https://schema.org", "@graph": [websiteNode, { ...personNode(true), mainEntityOfPage: undefined }, {
    "@type": "BlogPosting", "@id": `${url}#post`, headline: stripEmoji(b.title), url, mainEntityOfPage: url,
    ...(str(b.summary) ? { description: stripEmoji(b.summary) } : {}),
    ...(isoDay(b.date) ? { datePublished: isoStamp(b.date), dateModified: isoStamp(b.updated) || isoStamp(b.date) } : {}),
    author: { "@id": PERSON_ID }, publisher: { "@id": PERSON_ID },
    ...(cover ? { image: cover } : {}), ...(tags.length ? { keywords: tags } : {}),
    isPartOf: { "@id": WEBSITE_ID }, inLanguage: "en",
  }, breadcrumbLd([["Home", `${SITE}/`], ["Blog", `${SITE}/blog/`], [stripEmoji(b.title), url]])] };
}
function postHead(file, b) {
  let html = readFileSync(file, "utf8");
  const cover = absUrl(b.cover);
  html = html.replace(/<meta property="og:type" content="[^"]*"\s*\/?>/, `<meta property="og:type" content="article" />`
    + (isoDay(b.date) ? `\n  <meta property="article:published_time" content="${isoDay(b.date)}" />` : "")
    + `\n  <meta property="article:author" content="${SITE}/" />`);
  html = html.replace(/[ \t]*<meta property="profile:[a-z_]+" content="[^"]*"\s*\/?>\n?/g, "");
  html = html.replace(/[ \t]*<link rel="alternate" type="text\/markdown" href="\/publications\.md"[^>]*>\n?/g, "");
  if (cover) {
    html = html.replace(/(<meta (?:property|name)="(?:og:image|twitter:image)" content=")[^"]*(")/g, `$1${esc(cover)}$2`)
      .replace(/[ \t]*<meta property="og:image:(?:width|height)" content="[^"]*"\s*\/?>\n?/g, "")
      .replace(/(<meta (?:property|name)="(?:og:image:alt|twitter:image:alt)" content=")[^"]*(")/g, `$1${esc(`Cover image: ${stripEmoji(b.title)}`)}$2`);
  }
  writeFileSync(file, html);
}
const postBySlug = new Map(blogPosts.map((b) => [str(b.slug) || slugify(b.title), b]));
(function walk(dir) {
  if (!existsSync(dir)) return;
  for (const f of readdirSync(dir)) {
    const p = path.join(dir, f);
    if (statSync(p).isDirectory()) walk(p);
    else if (f === "index.html") {
      const rel = path.relative(path.join(DIST, "blog"), path.dirname(p));
      const post = rel && !rel.includes(path.sep) ? postBySlug.get(rel) : undefined;
      injectGraph(p, post ? postGraph(post, rel) : blogGraph);
      { const h = readFileSync(p, "utf8"), o = shareImage(h); if (o !== h) writeFileSync(p, o); }
      if (post) postHead(p, post);
      fixCreator(p);
    }
  }
})(path.join(DIST, "blog"));

// ---------------------------------------------------------------- page shell
const CSS = `@font-face{font-family:"Source Serif 4";font-weight:600;font-style:normal;font-display:swap;src:url(/fonts/source-serif-4-latin-600-normal.woff2) format("woff2")}
@font-face{font-family:Inter;font-weight:400;font-style:normal;font-display:swap;src:url(/fonts/inter-latin-400-normal.woff2) format("woff2")}
@font-face{font-family:Inter;font-weight:500;font-style:normal;font-display:swap;src:url(/fonts/inter-latin-500-normal.woff2) format("woff2")}
@font-face{font-family:Inter;font-weight:600;font-style:normal;font-display:swap;src:url(/fonts/inter-latin-600-normal.woff2) format("woff2")}
:root{--bg:#FAFAF7;--surface:#FFFFFF;--chip:#F1F0EB;--text:#1A1A1A;--muted:#555B65;--border:#E4E2DC;--field-border:#8A8F98;--accent:#1F4E79;--accent-hover:#163A5C;--award:#8A5A00;color-scheme:light}
@media (prefers-color-scheme:dark){:root:not([data-theme=light]){--bg:#121417;--surface:#1A1D21;--chip:#22262B;--text:#E8E6E1;--muted:#A0A4AB;--border:#2A2E34;--field-border:#6B7380;--accent:#8DB4DC;--accent-hover:#A9C7E6;--award:#E0B867;color-scheme:dark}}
:root[data-theme=dark]{--bg:#121417;--surface:#1A1D21;--chip:#22262B;--text:#E8E6E1;--muted:#A0A4AB;--border:#2A2E34;--field-border:#6B7380;--accent:#8DB4DC;--accent-hover:#A9C7E6;--award:#E0B867;color-scheme:dark}
*{box-sizing:border-box}
html{-webkit-text-size-adjust:100%}
body{margin:0;background:var(--bg);color:var(--text);font:17px/1.6 Inter,system-ui,-apple-system,"Segoe UI",Roboto,sans-serif}
a{color:var(--accent);text-decoration:underline;text-decoration-thickness:1px;text-underline-offset:2px;transition:color .15s}
a:hover{color:var(--accent-hover)}
:focus-visible{outline:2px solid var(--accent);outline-offset:2px;border-radius:2px}
.skip{position:absolute;left:-999px;top:0;background:var(--surface);padding:8px 12px;z-index:10}
.skip:focus{left:16px;top:8px}
.wrap{max-width:960px;margin:0 auto;padding-left:20px;padding-right:20px}
@media (min-width:640px){.wrap{padding-left:32px;padding-right:32px}}
header.site{position:relative;border-bottom:1px solid var(--border);background:var(--bg)}
header.site .wrap{display:flex;flex-wrap:nowrap;align-items:center;justify-content:space-between;gap:16px;min-height:60px}
.wordmark{display:inline-flex;align-items:center;min-height:40px;font-family:"Source Serif 4",Georgia,serif;font-weight:600;font-size:19px;letter-spacing:-.005em;color:var(--text);text-decoration:none;white-space:nowrap}
.wordmark:hover{color:var(--accent)}
nav.site{display:flex;gap:24px;font-size:15px;font-weight:500}
nav.site a{color:var(--muted);text-decoration:none;display:inline-flex;align-items:center;min-height:44px;padding:0 2px}
nav.site a:hover{color:var(--text)}
.hdr-r{display:flex;align-items:center;gap:8px}
.tt{display:inline-flex;align-items:center;justify-content:center;width:44px;height:44px;padding:0;border:1px solid transparent;border-radius:4px;background:transparent;color:var(--muted);cursor:pointer;transition:color .15s,border-color .15s}
.tt:hover{color:var(--text);border-color:var(--border)}
.tt .i-sun{display:none}
:root[data-theme=dark] .tt .i-sun{display:block}:root[data-theme=dark] .tt .i-moon{display:none}
@media (prefers-color-scheme:dark){:root:not([data-theme=light]) .tt .i-sun{display:block}:root:not([data-theme=light]) .tt .i-moon{display:none}}
details.menu{display:none}
details.menu>summary{list-style:none;display:inline-flex;align-items:center;gap:6px;min-height:44px;padding:0 12px;border:1px solid var(--field-border);border-radius:4px;font-size:15px;font-weight:500;color:var(--text);cursor:pointer}
details.menu>summary:hover{border-color:var(--accent);color:var(--accent)}
details.menu>summary::-webkit-details-marker{display:none}
details.menu>nav{position:absolute;left:0;right:0;top:100%;z-index:20;background:var(--bg);border-bottom:1px solid var(--border);padding:4px 20px 12px}
details.menu>nav a{display:flex;align-items:center;min-height:44px;border-bottom:1px solid var(--border);color:var(--text);text-decoration:none;font-weight:500}
details.menu>nav a:last-child{border-bottom:0}
details.menu .grp{display:block;padding:14px 0 2px;font-size:13px;font-weight:600;color:var(--muted)}
nav.site a[aria-current],details.menu>nav a[aria-current]{color:var(--text);text-decoration:underline;text-decoration-thickness:2px;text-underline-offset:6px}
.btn{display:inline-flex;align-items:center;min-height:40px;padding:0 14px;border-radius:4px;background:var(--accent);color:var(--bg);text-decoration:none;font-size:15px;font-weight:600;white-space:nowrap;transition:background-color .15s}
.btn:hover{background:var(--accent-hover);color:var(--bg)}
@media (max-width:767px){nav.site{display:none}details.menu{display:block}}
@media (max-width:1023px){nav.site{gap:14px}}
@media (max-width:479px){.hdr-r .btn{display:none}}
@media (max-width:379px){.wordmark{font-size:17px}details.menu .menu-ic{display:none}}
@media (min-width:480px){details.menu .m-cv{display:none}}
main.wrap{padding-top:40px;padding-bottom:64px}
main>*{max-width:720px}
main{overflow-wrap:anywhere}
h1,h2{font-family:"Source Serif 4",Georgia,serif;font-weight:600;line-height:1.25}
h1{font-size:33px;line-height:1.15;margin:0 0 16px;text-wrap:balance}
@media (max-width:719px){article>h1{font-size:clamp(26px,4.5vw + 12px,33px);line-height:1.25}}
h2{font-size:24px;margin:48px 0 12px}
h3{font-size:17px;font-weight:600;margin:24px 0 6px;line-height:1.4}
main h2 a{color:inherit;text-decoration-thickness:1px;text-decoration-color:var(--border);text-underline-offset:5px}
main h2 a:hover{color:var(--accent);text-decoration-color:currentColor}
main>p,.faq section p,article p,.glance ul,ul.plain,details.abs>p{max-width:36em}
@media (min-width:720px){h1{font-size:41px}h2{font-size:26px}}
p{margin:0 0 14px}
.crumbs{font-size:15px;color:var(--muted);margin-bottom:20px}
.crumbs a{color:var(--muted)}
.crumbs a,main>p.small>a,article>p.small>a{display:inline-block;padding:4px 0;min-height:24px;line-height:16px}
.meta{color:var(--muted);margin:0 0 6px}
.authors{margin:0 0 6px}
.award{color:var(--award);font-weight:600;margin:8px 0}
.links{display:flex;flex-wrap:wrap;gap:8px;margin:20px 0 8px;padding:0;list-style:none}
.links a{display:inline-block;padding:8px 14px;border:1px solid var(--border);border-radius:6px;text-decoration:none;font-size:15px;font-weight:500;background:var(--surface)}
.links a:hover{border-color:var(--accent)}
.small{font-size:15px;color:var(--muted)}
ul.plain{padding-left:20px}
ul.plain li{margin-bottom:6px}
pre{background:var(--surface);border:1px solid var(--border);border-radius:6px;padding:14px;overflow-x:auto;font:13px/1.5 ui-monospace,SFMono-Regular,Menlo,Consolas,monospace;white-space:pre;overflow-wrap:normal}
pre[aria-label=BibTeX]{white-space:pre-wrap;overflow-wrap:anywhere}
.entry{margin:0 0 32px}
.sr{position:absolute;width:1px;height:1px;padding:0;margin:-1px;overflow:hidden;clip:rect(0,0,0,0);white-space:nowrap;border:0}
ul.tags{display:flex;flex-wrap:wrap;gap:6px;list-style:none;padding:0;margin:6px 0}
ul.tags li{font-size:13px;line-height:1.5;padding:1px 8px;background:var(--chip);border-radius:3px;color:var(--muted);cursor:default}
ul.tags abbr[title]{text-decoration:none}
.topics abbr[title]{text-decoration:none}
.entry>.topics{line-height:1.5;margin:2px 0}
.card .topics{color:var(--muted);font-size:14px}
.role{color:var(--muted);margin:4px 0 0}
.rank{color:var(--muted)}
.cards{display:block;list-style:none;padding:0;margin:12px 0}
.card{background:none;border:0;border-top:1px solid var(--border);border-radius:0;padding:16px 0;min-width:0}
.card:first-child{border-top:0}
.card h3{margin:0;font-size:17px;font-weight:600;line-height:1.35}
.card p{margin:6px 0 0;font-size:15px}
.card .res{color:var(--muted);font-size:14px}
.card .pp{font-size:14px;color:var(--muted);margin-top:10px}

abbr[title]{text-decoration:underline dotted;text-underline-offset:2px;cursor:help}
.eq{margin:2px 0 6px}
.tagf{display:flex;flex-wrap:wrap;align-items:center;gap:6px;margin:4px 0 6px}
.tagf[hidden],.tagf-w[hidden]{display:none}
.tagf-w{margin:4px 0 6px}
.tagf-d summary{display:list-item;padding:11px 0;line-height:22px;cursor:pointer;font-size:15px;font-weight:500;width:max-content;max-width:100%}
.tagf-d summary .n{font-weight:400;color:var(--muted);margin-left:4px}
.tagf-d .tagf{margin:2px 0 10px}
.tagf-l{font-size:15px;color:var(--muted);margin-right:2px}
.tagf button{min-height:44px;padding:0 12px;border:1px solid var(--field-border);border-radius:4px;background:transparent;color:var(--text);font:inherit;font-size:14px;font-weight:500;cursor:pointer;transition:background-color .15s,color .15s,border-color .15s}
.tagf button:hover{border-color:var(--accent);color:var(--accent)}
.tagf button[aria-pressed=true]{background:var(--chip);border-color:var(--text);color:var(--text);box-shadow:inset 0 0 0 1px var(--text)}
.tagf button[data-tag=""][aria-pressed=true]{background:none;border-color:transparent;box-shadow:none;color:var(--muted);font-weight:400}
.tagf button .n{font-weight:400;margin-left:5px}
.tagf button abbr{text-decoration:none}
#tagf-s:empty{display:none}
section.yr[hidden],.entry[hidden]{display:none}
.entry .t{font-weight:600}
.entry h4.t{font:inherit;font-weight:600;margin:0}
.entry .t a{color:var(--text);text-decoration:none}
.entry .t a:hover{color:var(--accent);text-decoration:underline;text-underline-offset:3px}
.entry>.lr{display:flex;flex-wrap:wrap;column-gap:16px;font-size:15px;line-height:1.5}
.entry>.lr>a{text-decoration:none;display:inline-flex;align-items:center;min-height:32px}
.entry>.lr>a:hover{text-decoration:underline}
section.yr>h3{font-family:"Source Serif 4",Georgia,serif;font-size:22px;font-weight:600;margin:48px 0 14px;padding-top:12px;border-top:1px solid var(--border)}
.entry .v{font-style:italic}
.faq h2{font-family:"Source Serif 4",Georgia,serif;font-size:21px;font-weight:600;line-height:1.3;margin:40px 0 8px}
.faq section{scroll-margin-top:16px}
ul.faq-toc li{margin-bottom:4px}
.bio-photo{display:block;width:112px;height:112px;object-fit:cover;object-position:50% 30%;border-radius:6px;border:1px solid var(--border);margin:0 0 16px}
@media (min-width:768px){.bio-photo{float:right;width:160px;height:160px;margin:4px 0 16px 24px}}
.glance{background:none;border:0;padding:0;margin:32px 0 0}
.glance h2{font-family:"Source Serif 4",Georgia,serif;font-size:26px;color:var(--text);margin:0 0 8px}
.glance ul{margin:0}
details.abs{margin-top:4px;font-size:15px}
details.idx{margin:40px 0 8px;border-top:1px solid var(--border);padding-top:8px}
details.idx>summary{cursor:pointer;display:list-item;padding:11px 0;font-weight:500;width:max-content;max-width:100%}
details.idx h4{font-size:15px;font-weight:600;margin:16px 0 4px}
details.abs>summary{cursor:pointer;color:var(--muted);padding:6px 0;width:max-content;list-style:none}
details.abs>summary::-webkit-details-marker{display:none}
details.abs>summary::before{content:"+ "}
details.abs[open]>summary::before{content:"\\2212 "}
details.abs>p{margin:6px 0 0;max-width:68ch}
ul.roles{list-style:none;padding:0;margin:0}
ul.roles li{display:grid;grid-template-columns:9.5em 1fr;gap:4px 16px;padding:8px 0;border-bottom:1px solid var(--border)}
ul.roles li:last-child{border-bottom:0}
ul.roles .d{color:var(--muted);font-size:15px;font-variant-numeric:tabular-nums}
ul.roles .small{display:inline-block;margin-top:2px;line-height:1.5}
ul.roles li ul{margin:4px 0 0;padding-left:1.2em;font-size:15px;line-height:1.5}
ul.roles li ul li{display:list-item;padding:2px 0;border:0}
@media (max-width:519px){ul.roles li{grid-template-columns:1fr;gap:0}}
.gallery{columns:3 260px;column-gap:20px;margin-top:28px}
.gallery figure{break-inside:avoid;margin:0 0 24px}
.gallery a.ph{display:block;border-radius:6px;overflow:hidden;background:var(--surface);border:1px solid var(--border)}
.gallery picture,.gallery img{display:block;width:100%;height:auto}
.gallery img.noar{aspect-ratio:4/3;object-fit:cover}
.gallery figcaption{margin-top:8px;font-size:15px;line-height:1.5}
.gallery figcaption strong{display:block;font-weight:600}
.gallery figcaption .small{display:block;margin-top:2px}
.post{margin:0 0 28px;padding-bottom:24px;border-bottom:1px solid var(--border)}
.post:last-child{border-bottom:0}
.post h2{font-family:"Source Serif 4",Georgia,serif;font-size:21px;margin:4px 0}
.empty{padding:28px 20px;border:1px dashed var(--border);border-radius:6px;color:var(--muted)}
footer.site{border-top:1px solid var(--border);margin-top:16px;padding:40px 0;font-size:15px;color:var(--muted)}
footer.site a{color:var(--accent);text-decoration:none;display:inline-flex;align-items:center;gap:6px;min-height:44px}
footer.site a:hover{color:var(--accent-hover);text-decoration:underline;text-underline-offset:3px}
footer.site .row{display:flex;flex-wrap:wrap;align-items:center;gap:0 20px}
footer.site nav.pages{margin-top:12px;padding-top:12px;border-top:1px solid var(--border)}
footer.site .onhome{gap:0 16px;font-size:13px}
footer.site .copy{margin-top:16px;font-size:13px}
footer.site .f-name{font-family:"Source Serif 4",Georgia,serif;font-weight:600;font-size:17px;color:var(--text);margin-right:4px}
footer.site ul.prof{column-gap:20px;row-gap:4px;margin:0}
footer.site ul.prof a{color:var(--muted);gap:8px}
footer.site ul.prof a:hover{color:var(--accent);text-decoration:none}
footer.site ul.prof a:hover span{text-decoration:underline;text-underline-offset:3px}
ul.docs{display:flex;flex-wrap:wrap;gap:8px;margin:10px 0 6px;padding:0;list-style:none}
ul.docs a,footer.site ul.docs a{padding:0 12px;border:1px solid var(--border);border-radius:4px;background:var(--surface);color:var(--text);text-decoration:none;font-weight:500}
ul.docs a:hover,footer.site ul.docs a:hover{border-color:var(--accent);color:var(--accent)}
ul.prof{display:flex;flex-wrap:wrap;gap:0 18px;margin:4px 0 0;padding:0;list-style:none}
.ic{flex:none}
.nw{white-space:nowrap}
.nl .ex{display:block}.nl .sx{display:none}@media (max-width:639px){.nl .sp{display:none}.nl .np{display:block;white-space:normal}}
@media (max-width:639px){.pp a,span.small>a{display:inline-block;padding:4px 0;min-height:24px;line-height:16px}}
.tp{position:fixed;right:16px;bottom:16px;z-index:30;display:flex;align-items:center;gap:12px;max-width:calc(100% - 32px);padding:10px 8px 10px 16px;background:var(--surface);color:var(--text);border:1px solid var(--field-border);border-radius:6px;font-size:15px}
.tp-m{display:flex;flex-wrap:nowrap;align-items:center;gap:12px;min-width:0}
#tp-l{font-weight:600}
.tp-b{display:flex;flex-wrap:wrap;gap:6px}
.tp button{min-height:44px;min-width:44px;padding:0 14px;border:1px solid var(--field-border);border-radius:4px;background:transparent;color:var(--text);font:inherit;font-size:15px;font-weight:500;cursor:pointer;transition:background-color .15s,color .15s,border-color .15s}
.tp button:hover{border-color:var(--accent);color:var(--accent)}
.tp button[aria-pressed=true]{background:var(--accent);color:var(--bg);border-color:var(--accent)}
.tp .tp-x{display:inline-flex;align-items:center;justify-content:center;padding:0;border-color:transparent;background:transparent;color:var(--muted)}
@media (max-width:639px){.tp{left:0;right:0;bottom:0;max-width:none;border-radius:0;border-width:1px 0 0;padding:8px 8px 8px 16px;gap:8px}#tp-l{font-size:14px}.tp-m{flex:1 1 auto;gap:8px}.tp-b{flex:1 1 auto;flex-wrap:nowrap;gap:4px}.tp-b button{flex:1 1 auto;padding:0 8px;font-size:14px;white-space:nowrap}.tp .tp-x{margin-left:auto}}
@media print{header.site nav,header.site .hdr-r,.links,.skip,.tp,.tagf,ul.docs,ul.prof{display:none}body{background:#fff;color:#000}a{color:#000}main a[href^="http"]::after{content:" (" attr(href) ")";font-size:12px}}
@media (prefers-reduced-motion:reduce){*{transition:none!important}}`;
// Google Analytics + Microsoft Clarity loader, taken from index.html (one copy): every generated page
// gets the same script, so visitors who land on a paper page are counted too. It loads after the first
// interaction or 3 s, and never for Do Not Track / Global Privacy Control (see /privacy/), automated
// browsers, the admin's hidden homepage frame, other hosts or the admin pages.
const ANALYTICS_JS = (() => {
  const m = readFileSync(path.join(ROOT, "index.html"), "utf8").match(/<!-- Google Analytics and Microsoft Clarity[^>]*-->\s*<script>([\s\S]*?)<\/script>/);
  if (!m) throw new Error("index.html: the analytics loader was not found");
  return m[1].replace(/^\n+|\s+$/g, "");
})();
// Email links without the address in the page code (spam robots read the HTML): a link "Email" to the
// contact form carries the address scrambled (data-em: base64 of the reversed address), and EM_JS turns
// it into the real mailto link in the visitor's browser. Same as EmailLink in src/App.tsx and emLink()
// in api/seo/lib/gen.php.
const emEnc = (e) => Buffer.from(str(e).split("").reverse().join(""), "latin1").toString("base64");
const emLink = (label, inner = "") => `<a href="/#contact" data-em="${emEnc(EMAIL)}">${inner}${inner ? `<span>${esc(label)}</span>` : esc(label)}</a>`;
// A link the owner wrote around {email} ("[mail](mailto:{email})") becomes the email link itself.
const emFill = (html) => { const l = emLink("Email"); return html.replace(/<a href="[^"]*\uE000[^"]*"[^>]*>[\s\S]*?<\/a>/g, () => l).replace(/<a\b[^>]*>(?:(?!<\/a>)[\s\S])*?\uE000[\s\S]*?<\/a>/g, () => l).split(EM_MARK).join(l); }; // a link around the token (in its address or its text) becomes the email link itself, never a link inside a link
const EM_JS = `(function(){var a=document.querySelectorAll("a[data-em]");for(var i=0;i<a.length;i++){try{var e=atob(a[i].getAttribute("data-em")).split("").reverse().join("");a[i].href="mailto:"+e;var s=a[i].querySelector("span");if(s)s.textContent=e;else a[i].textContent=e;a[i].removeAttribute("data-em");}catch(x){}}})();`;
const THEME_JS = `(function(){try{var t=localStorage.getItem("theme");if(t==="light"||t==="dark")document.documentElement.dataset.theme=t;}catch(e){}})();`;
// Theme toggle: same storage key ("theme") and data-theme attribute as the React site.
const TOGGLE_JS = `(function(){var b=document.getElementById("tt");if(!b)return;var r=document.documentElement;function dark(){return r.dataset.theme?r.dataset.theme==="dark":!!(window.matchMedia&&matchMedia("(prefers-color-scheme: dark)").matches)}function lab(){var l=dark()?"Switch to light theme":"Switch to dark theme";b.setAttribute("aria-label",l);b.title=l}lab();b.addEventListener("themechange",lab);b.addEventListener("click",function(){var n=dark()?"light":"dark";r.dataset.theme=n;try{localStorage.setItem("theme",n)}catch(e){}lab();var p=document.getElementById("tp");if(p){p.remove();r.style.scrollPaddingBottom=""}})})();`;
// First-visit display prompt (SPEC-round2 §8): non-blocking, shown ~1.5s after load only when no
// theme was ever stored; any choice or closing stores "light", "dark" or "system" so it never returns.
// Not shown to automated browsers (prerender) and hidden in print. The admin turns it off with
// settings.themePrompt = false.
const PROMPT_JS = `(function(){try{if(localStorage.getItem("theme")!==null)return}catch(e){return}if(navigator.webdriver)return;setTimeout(function(){var r=document.documentElement,d=document.createElement("div");d.className="tp";d.id="tp";d.setAttribute("role","dialog");d.setAttribute("aria-modal","false");d.setAttribute("aria-labelledby","tp-l");d.innerHTML='<div class="tp-m"><span id="tp-l">Display</span><div class="tp-b" role="group" aria-labelledby="tp-l"><button type="button" data-v="light">Light</button><button type="button" data-v="dark">Dark</button><button type="button" data-v="system">Match system</button></div></div><button type="button" class="tp-x" aria-label="Close display options"><svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" aria-hidden="true"><path d="M6 6l12 12M18 6 6 18"/></svg></button>';function store(v){try{localStorage.setItem("theme",v)}catch(e){}}function close(){var t=document.getElementById("tt");if(t&&d.contains(document.activeElement))t.focus();d.remove();r.style.scrollPaddingBottom="";document.removeEventListener("keydown",key)}function key(e){if(e.key!=="Escape"||e.defaultPrevented||document.querySelector('[aria-modal="true"]')||document.querySelector("details.menu[open]"))return;store(r.dataset.theme==="light"||r.dataset.theme==="dark"?r.dataset.theme:"system");close()}var cur=r.dataset.theme||"system";d.querySelectorAll("[data-v]").forEach(function(b){b.setAttribute("aria-pressed",String(b.getAttribute("data-v")===cur));b.addEventListener("click",function(){var v=b.getAttribute("data-v");if(v==="system")delete r.dataset.theme;else r.dataset.theme=v;store(v);close();var t=document.getElementById("tt");if(t)t.dispatchEvent(new Event("themechange"))})});d.querySelector(".tp-x").addEventListener("click",function(){store("system");close()});document.addEventListener("keydown",key);var sk=document.querySelector(".skip");if(sk&&sk.parentNode===document.body)document.body.insertBefore(d,sk.nextSibling);else document.body.insertBefore(d,document.body.firstChild);r.style.scrollPaddingBottom=(d.offsetHeight+16)+"px"},1500)})();`;
const SHOW_PROMPT = settings.themePrompt !== false && !/^(true|yes|1)$/i.test(str(settings.themePromptOff));

// Navigation: the same five items and order as the React site (IA-decision.md). On these
// pages Publications points at /publications/; the homepage-only sections are listed under
// "On the homepage" in the mobile menu and the footer.
const hn = (keys, d, ignore) => { for (const k of keys) { const v = hnav(k, ""); if (v && !(ignore && ignore.test(v))) return v; } return d; };
// Hidden homepage sections (admin: Show or hide sections) get no link here, as on the homepage. A
// section is hidden when its own key is in sectionsHidden or all the content rows it is made from are
// (SOURCES in src/App.tsx).
const SECTIONS_HIDDEN = (() => { const v = readJson("sectionsHidden", null); return Array.isArray(v) ? v.map(String) : ["pictures", "references"]; })();
const homeHidden = (k, sources) => SECTIONS_HIDDEN.includes(k) || sources.every((x) => SECTIONS_HIDDEN.includes(x));
const RESEARCH_LABEL = hn(["research", "about"], "Research", /^(about|about me|bio|biography|home)$/i);
const PUBS_LABEL = hn(["publications", "portfolio"], "Publications", /^portfolio$/i);
const HIDE_RESEARCH = homeHidden("research", ["about"]);
const HIDE_EXPERIENCE = homeHidden("experience", ["about", "leadership", "service"]);
const HIDE_CONTACT = homeHidden("contact", ["consultation", "contact"]);
// Publications always links to /publications/ (its own page), so it stays even when the homepage hides it.
// About links to /about/ (its own page) and is always there (owner decision 2026-12-19).
const NAV_ITEMS = [
  ...(HIDE_RESEARCH ? [] : [["research", RESEARCH_LABEL, "/#research"]]),
  ["about", hnav("aboutPage", "About"), "/about/"],
  ["publications", PUBS_LABEL, "/publications/"],
  ...(HIDE_EXPERIENCE ? [] : [["experience", hn(["experience"], "Experience"), "/#experience"]]),
  ...(BLOG_SHOWN ? [["blog", hn(["blog"], "Blog"), "/blog/"]] : []),
  ...(HIDE_CONTACT ? [] : [["contact", hn(["contact"], "Contact", /^collaborate$/i), "/#contact"]]),
];
// Shown only when the homepage has that section (same conditions as the React site, roughly).
// Tools & Benchmarks lists only software.json items whose paper exists (SPEC-round3 §8); an older
// "Software ..." nav label from the database is replaced by the new name.
const TOOLS_LABEL = hn(["software"], "Tools and benchmarks", /^software\b/i);
const ON_HOME = [
  ...(items(readJson("news", { items: [] })).length && !homeHidden("news", ["news"]) ? [["News", hn(["news"], "News"), "/#news"]] : []),
  ...(EDU.length && !homeHidden("education", ["about"]) ? [["Education", hn(["education"], "Education"), "/#education"]] : []),
  ...(softwareItems.length && !homeHidden("tools", ["software"]) ? [["Software", TOOLS_LABEL, "/#software"]] : []),
  ...(highlights.some((h) => h && stripEmoji(h.title) && !isNom(h)) && !homeHidden("awards", ["highlights"]) ? [["Awards", hn(["awards", "highlights"], "Awards"), "/#awards"]] : []),
];
// The footer lists every homepage section that is shown (same as the React footer); the mobile menu
// adds only the ones that are not in the main navigation.
const FOOTER_ON_HOME = [
  ...ON_HOME.filter(([k]) => k === "News" || k === "Education"),
  ...(HIDE_RESEARCH ? [] : [["research", RESEARCH_LABEL, "/#research"]]),
  ...(homeHidden("publications", ["portfolio"]) ? [] : [["publications", PUBS_LABEL, "/#publications"]]),
  ...ON_HOME.filter(([k]) => k === "Software"),
  ...(HIDE_EXPERIENCE ? [] : [["experience", hn(["experience"], "Experience"), "/#experience"]]),
  ...ON_HOME.filter(([k]) => k === "Awards"),
  ...(HIDE_CONTACT ? [] : [["contact", hn(["contact"], "Contact", /^collaborate$/i), "/#contact"]]),
];
const navLinks = (active) => NAV_ITEMS.map(([id, l, u]) => `<a href="${u}"${id === active ? ` aria-current="page"` : ""}>${esc(l)}</a>`).join("");
const MENU_ICON = `<svg class="menu-ic" width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" aria-hidden="true"><path d="M4 7h16M4 12h16M4 17h16"/></svg>`;
const SUN = `<svg class="i-sun" width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.6" stroke-linecap="round" aria-hidden="true"><circle cx="12" cy="12" r="4"/><path d="M12 2.5v2M12 19.5v2M4.6 4.6l1.4 1.4M18 18l1.4 1.4M2.5 12h2M19.5 12h2M4.6 19.4 6 18M18 6l1.4-1.4"/></svg>`;
const MOON = `<svg class="i-moon" width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.6" stroke-linejoin="round" aria-hidden="true"><path d="M20 14.5A8 8 0 0 1 9.5 4a8 8 0 1 0 10.5 10.5Z"/></svg>`;

// Monochrome profile logos (inline SVG, inherit the text colour; no brand colours, no icon CDN).
// Same glyphs, labels and order as ProfileIcon / PLATFORM_ORDER in src/App.tsx.
const ICON_PATHS = {
  linkedin: "M0 1.146C0 .513.526 0 1.175 0h13.65C15.474 0 16 .513 16 1.146v13.708c0 .633-.526 1.146-1.175 1.146H1.175C.526 16 0 15.487 0 14.854V1.146zm4.943 12.248V6.169H2.542v7.225h2.401zm-1.2-8.212c.837 0 1.358-.554 1.358-1.248-.015-.709-.52-1.248-1.342-1.248-.822 0-1.359.54-1.359 1.248 0 .694.521 1.248 1.327 1.248h.016zm4.908 8.212V9.359c0-.216.016-.432.08-.586.173-.431.568-.878 1.232-.878.869 0 1.216.662 1.216 1.634v3.865h2.401V9.25c0-2.22-1.184-3.252-2.764-3.252-1.274 0-1.845.7-2.165 1.193v.025h-.016a5.54 5.54 0 0 1 .016-.025V6.169h-2.4c.03.678 0 7.225 0 7.225h2.4z",
  github: "M8 0C3.58 0 0 3.58 0 8c0 3.54 2.29 6.53 5.47 7.59.4.07.55-.17.55-.38 0-.19-.01-.82-.01-1.49-2.01.37-2.53-.49-2.69-.94-.09-.23-.48-.94-.82-1.130-.28-.15-.68-.52-.01-.53.63-.01 1.08.58 1.23.82.72 1.21 1.87.87 2.33.66.07-.52.28-.87.51-1.07-1.78-.2-3.64-.89-3.64-3.95 0-.87.31-1.59.82-2.15-.08-.2-.36-1.020.08-2.12 0 0 .67-.21 2.2.82.64-.18 1.32-.27 2-.27.68 0 1.36.09 2 .27 1.53-1.04 2.2-.82 2.2-.82.44 1.1.16 1.92.08 2.12.51.56.82 1.27.82 2.15 0 3.07-1.87 3.75-3.65 3.95.29.25.54.73.54 1.48 0 1.07-.01 1.93-.01 2.2 0 .21.15.46.55.38A8.012 8.012 0 0 0 16 8c0-4.42-3.58-8-8-8z",
  facebook: "M16 8.049c0-4.446-3.582-8.05-8-8.05C3.58 0-.002 3.603-.002 8.05c0 4.017 2.926 7.347 6.75 7.951v-5.625h-2.03V8.05H6.75V6.275c0-2.017 1.195-3.131 3.022-3.131.876 0 1.791.157 1.791.157v1.98h-1.009c-.993 0-1.303.621-1.303 1.258v1.51h2.218l-.354 2.326H9.25V16c3.824-.604 6.75-3.934 6.75-7.951z",
  instagram: "M8 0C5.829 0 5.556.01 4.703.048 3.85.088 3.269.222 2.76.42a3.917 3.917 0 0 0-1.417.923A3.927 3.927 0 0 0 .42 2.76C.222 3.268.087 3.85.048 4.7.01 5.555 0 5.827 0 8.001c0 2.172.01 2.444.048 3.297.04.852.174 1.433.372 1.942.205.526.478.972.923 1.417.444.445.89.719 1.416.923.51.198 1.09.333 1.942.372C5.555 15.990 5.827 16 8 16s2.444-.01 3.298-.048c.78-.035 1.204-.166 1.486-.275.373-.145.64-.319.92-.599.28-.28.453-.546.598-.92.11-.281.24-.705.276-1.485.038-.843.047-1.096.047-3.232s-.009-2.39-.047-3.233c-.036-.78-.166-1.203-.276-1.485a2.478 2.478 0 0 0-.598-.92 2.48 2.48 0 0 0-.92-.598c-.282-.11-.705-.24-1.486-.276C10.445.01 10.173 0 8 0zm0 1.442c2.136 0 2.389.008 3.232.046.78.036 1.204.166 1.486.276.373.145.64.319.92.599.28.28.453.546.598.92.11.282.24.705.276 1.486.038.843.046 1.096.046 3.232s-.008 2.389-.046 3.232c-.036.78-.166 1.204-.276 1.486a2.5 2.5 0 0 1-.598.92c-.28.28-.546.453-.92.598-.282.11-.705.24-1.486.276-.843.038-1.096.046-3.232.046s-2.389-.008-3.232-.046c-.78-.036-1.204-.166-1.486-.276a2.5 2.5 0 0 1-.92-.598 2.5 2.5 0 0 1-.598-.92c-.11-.282-.24-.705-.276-1.486-.038-.843-.046-1.096-.046-3.232s.008-2.389.046-3.232c.036-.78.166-1.204.276-1.486.145-.373.319-.64.599-.92.28-.28.546-.453.92-.598.282-.11.705-.24 1.486-.276C5.611 1.450 5.864 1.442 8 1.442zm0 2.452a4.108 4.108 0 1 0 0 8.215 4.108 4.108 0 0 0 0-8.215zm0 6.775a2.667 2.667 0 1 1 0-5.334 2.667 2.667 0 0 1 0 5.334zm5.23-6.937a.96.96 0 1 1-1.92 0 .96.96 0 0 1 1.92 0z",
  x: "M12.6.75h2.454l-5.36 6.142L16 15.25h-4.937l-3.867-5.07-4.425 5.07H.316l5.733-6.57L0 .75h5.063l3.495 4.633L12.601.75Zm-.86 13.028h1.36L4.323 2.145H2.865z",
  youtube: "M8.051 1.999h.089c.822.003 4.987.033 6.110.335a2.01 2.01 0 0 1 1.415 1.42c.101.38.172.883.22 1.402l.01.104.022.26.008.104c.065.914.073 1.77.074 1.957v.075c-.001.194-.01 1.108-.082 2.06l-.008.105-.009.104c-.05.572-.124 1.14-.235 1.558a2.01 2.01 0 0 1-1.415 1.42c-1.16.312-5.569.334-6.18.335h-.142c-.309 0-1.587-.006-2.927-.052l-.17-.006-.087-.004-.171-.007-.171-.007c-1.11-.049-2.167-.128-2.654-.26a2.01 2.01 0 0 1-1.415-1.419c-.111-.417-.185-.986-.235-1.558L.09 9.820l-.008-.104A31 31 0 0 1 0 7.680v-.123c.002-.215.01-.958.064-1.778l.007-.103.003-.052.008-.104.022-.26.01-.104c.048-.519.119-1.023.22-1.402a2.01 2.01 0 0 1 1.415-1.42c.487-.13 1.544-.21 2.654-.26l.17-.007.172-.006.086-.004.171-.006A100 100 0 0 1 7.858 2h.193zM6.4 5.209v4.818l4.157-2.408z",
  email: "M0 4a2 2 0 0 1 2-2h12a2 2 0 0 1 2 2v8a2 2 0 0 1-2 2H2a2 2 0 0 1-2-2zm2-1a1 1 0 0 0-1 1v.217l7 4.2 7-4.2V4a1 1 0 0 0-1-1zm13 2.383-4.708 2.825L15 11.105zm-.034 6.876-5.64-3.471L8 9.583l-1.326-.795-5.64 3.470A1 1 0 0 0 2 13h12a1 1 0 0 0 .966-.741M1 11.105l4.708-2.897L1 5.383z",
};
const PLATFORM_LABEL = {
  scholar: "Google Scholar", orcid: "ORCID", dblp: "dblp", github: "GitHub", linkedin: "LinkedIn",
  researchgate: "ResearchGate", semanticscholar: "Semantic Scholar", openalex: "OpenAlex", website: "Website",
  twitter: "X", x: "X", youtube: "YouTube", facebook: "Facebook", instagram: "Instagram", email: "Email",
};
const PLATFORM_ORDER = ["scholar", "orcid", "dblp", "github", "linkedin", "researchgate", "semanticscholar", "openalex", "x", "twitter", "facebook", "instagram", "youtube", "website"];
// Glyphs drawn with strokes: [attributes of the <svg>, inner markup]; "globe" is the fallback.
const ICON_SPECIAL = {
  orcid: [`fill="none" stroke="currentColor"`, `<circle cx="8" cy="8" r="7.2" stroke-width="1.3"/><path d="M5.3 6.6v5" stroke-width="1.4"/><circle cx="5.3" cy="4.6" r=".85" fill="currentColor" stroke="none"/><path d="M7.6 6.6h1.5a2.5 2.5 0 0 1 0 5H7.6z" stroke-width="1.3"/>`],
  scholar: [`fill="currentColor"`, `<path d="M8 1 0 6.4h16z"/><circle cx="8" cy="10.6" r="4"/>`],
  researchgate: [`fill="none" stroke="currentColor"`, `<rect x=".8" y=".8" width="14.4" height="14.4" rx="2" stroke-width="1.3"/><path d="M3.9 11.4V4.6h2a1.75 1.75 0 0 1 0 3.5h-2m2 0 1.8 3.3M12.9 5.4a2.4 2.9 0 1 0 .5 4V8.3H11.9" stroke-width="1.15" stroke-linecap="round" stroke-linejoin="round"/>`],
  dblp: [`fill="none" stroke="currentColor" stroke-width="1.3"`, `<ellipse cx="8" cy="3.4" rx="5.6" ry="2"/><path d="M2.4 3.4v9.2c0 1.1 2.5 2 5.6 2s5.6-.9 5.6-2V3.4"/><path d="M2.4 8c0 1.1 2.5 2 5.6 2s5.6-.9 5.6-2"/>`],
  globe: [`fill="none" stroke="currentColor" stroke-width="1.3"`, `<circle cx="8" cy="8" r="7"/><path d="M1 8h14M8 1c2 2 2.8 4.4 2.8 7S10 13 8 15C6 13 5.2 10.6 5.2 8S6 3 8 1z"/>`],
};
function icon(platform) {
  const p = platform === "twitter" ? "x" : platform;
  const open = (attrs) => `<svg class="ic" width="16" height="16" viewBox="0 0 16 16" aria-hidden="true" focusable="false" ${attrs}>`;
  if (ICON_PATHS[p]) return `${open(`fill="currentColor"`)}<path d="${ICON_PATHS[p]}"/></svg>`;
  const [a, inner] = ICON_SPECIAL[p] || ICON_SPECIAL.globe;
  return `${open(a)}${inner}</svg>`;
}
// The platform field is what the admin sets; older rows without it are recognised by label/URL.
function platformOf(s) {
  const given = str(s.platform).toLowerCase();
  if (given) return given;
  const p = str(s.label).toLowerCase().replace(/[^a-z]/g, ""), u = str(s.url).toLowerCase();
  const has = (re) => re.test(p) || re.test(u);
  for (const k of ["orcid", "dblp", "github", "linkedin", "researchgate", "facebook", "instagram", "youtube", "openalex"]) if (has(new RegExp(k))) return k;
  if (has(/semanticscholar/)) return "semanticscholar";
  if (has(/scholar/)) return "scholar";
  if (p === "x" || /twitter/.test(p) || /\/\/(www\.)?(twitter|x)\.com\//.test(u)) return "x";
  return "website";
}
// Profiles from socials.json, skipping hidden ones (admin-editable), in the React site's order.
const rank = (k) => { const i = PLATFORM_ORDER.indexOf(k); return i < 0 ? 99 : i; };
let profileLinks = socials
  .filter((s) => s && !(s.hidden === true || /^(true|yes|1)$/i.test(str(s.hidden))) && /^https?:\/\//i.test(str(s.url)))
  .map((s) => { const k = platformOf(s); return { k, label: stripEmoji(s.label) || PLATFORM_LABEL[k] || "Link", url: str(s.url).replace(/[?&]hl=[a-z-]+$/i, "") }; })
  .filter((s) => s.k !== "email");
// socials.manualOrder: the owner's order (set when they move a link in the admin); else the platform order.
if (socialsJson?.manualOrder !== true) profileLinks.sort((a, b) => rank(a.k) - rank(b.k));
if (!profileLinks.length) {
  profileLinks = [
    ["scholar", "https://scholar.google.com/citations?user=Vy_sw5UAAAAJ"], ["orcid", `https://orcid.org/${ORCID}`],
    ["dblp", "https://dblp.org/pid/355/4465.html"], ["github", "https://github.com/Roy101"], ["linkedin", "https://www.linkedin.com/in/palashranjanroy/"],
  ].map(([k, url]) => ({ k, label: PLATFORM_LABEL[k], url }));
}
const profileLink = (p) => `<a href="${esc(p.url)}"${/^https?:/i.test(p.url) ? ` rel="me"` : ""} aria-label="${esc(p.k === "email" ? "Send an email" : `${p.label} profile`)}">${icon(p.k)}<span>${esc(p.label)}</span></a>`;
const profileByKind = (k) => profileLinks.find((p) => p.k === k);
const FOOTER_PAGES = [
  [PUBS_LABEL, "/publications/"],
  ...(galleryItems.length ? [[hnav("photos", "Photos"), "/photos/"]] : []),
  ...(faqItems.length ? [[hnav("faq", "Research FAQ"), "/faq/"]] : []),
  [hnav("aboutPage", "About"), "/about/"],
  // /leadership/ exists only when there is a leadership role (the same rule as the link on /about/).
  ...(mergeRoles(leadership).length ? [[hnav("leadershipPage", "Leadership"), "/leadership/"]] : []),
  ...(BLOG_SHOWN || blogPosts.length ? [[hn(["blog"], "Blog"), "/blog/"]] : []),
  [hnav("privacy", "Privacy"), "/privacy/"],
];
// footer.copyright may use {year} (always the current year) and {name}.
// Land acknowledgement line above the copyright (admin: Footer). Missing = the built-in line; an
// empty saved line hides it. Same text in api/seo/lib/gen.php and src/App.tsx.
const LAND_DEFAULT = "I live and work on Treaty 6 Territory and the Homeland of the Métis.";
const LAND = typeof footer.landAck === "string" ? stripEmoji(footer.landAck).trim() : LAND_DEFAULT;
const COPYRIGHT = emFill(esc(fillTokens(stripEmoji(footer.copyright)) || `© ${YEAR} ${NAME}`));
// CV links (admin: Footer -> CV link labels). "(PDF)" is added only when the file is a PDF.
const CV_IS_PDF = !!cvDoc && /\.pdf([?#]|$)/i.test(cvDoc.url);
const CV_NAV = idStr(footer.cvNavLabel) || "CV";
const CV_FOOT = idStr(footer.cvLabel) || (CV_IS_PDF || !cvDoc ? "CV (PDF)" : "CV");
// Same layout and link styles as SiteFooter in src/App.tsx: name · email · CV, profile logos,
// a divider, the site pages, then "On the homepage" and the copyright in small text.
const footerHtml = () => `<footer class="site"><div class="wrap">
<div class="row"><span class="f-name">${esc(stripEmoji(footer.name) || NAME)}</span>${emLink("Email")}${cvDoc ? `<a href="${esc(cvDoc.url)}"${CV_IS_PDF ? ` type="application/pdf"` : ""}>${esc(CV_FOOT)}</a>` : ""}</div>
${footer.showSocials !== false && profileLinks.length ? `<ul class="prof" aria-label="Profiles">${profileLinks.map((p) => `<li>${profileLink(p)}</li>`).join("")}</ul>` : ""}
<nav class="row pages" aria-label="Site pages">${FOOTER_PAGES.map(([l, u]) => `<a href="${u}">${esc(l)}</a>`).join("")}</nav>
<nav class="row onhome" aria-labelledby="f-onhome"><span id="f-onhome">On the homepage:</span>${FOOTER_ON_HOME.map(([, l, u]) => `<a href="${u}">${esc(l)}</a>`).join("")}</nav>
${LAND ? `<div class="copy land">${esc(LAND)}</div>\n` : ""}<div class="copy">${COPYRIGHT}</div>
</div></footer>`;

// <title> is kept short (≤ 60 characters where the content allows); og:title / twitter:title may
// carry the full name of the page (e.g. the complete paper title) via ogTitle.
// fonts: the extra Inter weights the page uses (all pages: 500 in the header; content pages also
// 600). Preloaded so they are fetched with the HTML instead of after the first layout.
function page({ title, ogTitle = "", description, canonical, head = "", body, jsonld, ogType = "website", crumbs = "", active = "", wide = false, robots = "", beacon = true, fonts = [500, 600] }) {
  const nav = navLinks(active);
  const ogSize = localImageSize(OG_SRC), creator = xHandle();
  return `<!doctype html>
<html lang="en">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title>${esc(title)}</title>
<meta name="description" content="${esc(description)}">
${canonical ? `<link rel="canonical" href="${esc(canonical)}">\n<meta name="robots" content="${robots || "index, follow, max-image-preview:large"}">` : `<meta name="robots" content="noindex">`}
<meta name="author" content="${esc(NAME)}">
<meta property="og:type" content="${ogType}">
<meta property="og:site_name" content="${esc(NAME)}">
<meta property="og:title" content="${esc(ogTitle || title)}">
<meta property="og:description" content="${esc(description)}">
${canonical ? `<meta property="og:url" content="${esc(canonical)}">\n` : ""}<meta property="og:image" content="${esc(OG_IMAGE)}">
${ogSize ? `<meta property="og:image:width" content="${ogSize.w}">\n<meta property="og:image:height" content="${ogSize.h}">\n` : ""}${OG_TYPE ? `<meta property="og:image:type" content="${OG_TYPE}">\n` : ""}<meta property="og:image:alt" content="${esc(OG_ALT)}">
${ogType === "profile" ? `<meta property="profile:first_name" content="${esc(GIVEN)}">\n<meta property="profile:last_name" content="${esc(FAMILY)}">\n` : ""}<meta name="twitter:card" content="summary">
<meta name="twitter:title" content="${esc(ogTitle || title)}">
<meta name="twitter:description" content="${esc(description)}">
<meta name="twitter:image" content="${esc(OG_IMAGE)}">
${creator ? `<meta name="twitter:creator" content="${esc(creator)}">\n` : ""}<link rel="icon" href="/favicon.svg" type="image/svg+xml">
<link rel="icon" href="/favicon.ico" sizes="32x32">
<link rel="apple-touch-icon" href="/apple-touch-icon.png">
<link rel="alternate" type="application/atom+xml" title="Blog feed" href="/blog/feed.xml">
<link rel="preload" href="/fonts/source-serif-4-latin-600-normal.woff2" as="font" type="font/woff2" crossorigin>
<link rel="preload" href="/fonts/inter-latin-400-normal.woff2" as="font" type="font/woff2" crossorigin>
${fonts.map((w) => `<link rel="preload" href="/fonts/inter-latin-${w}-normal.woff2" as="font" type="font/woff2" crossorigin>\n`).join("")}${head}${beacon && VISIT_ON ? `<script src="${VISIT_URL}" defer></script>\n` : ""}<script>${THEME_JS}</script>\n${beacon ? `<script>${ANALYTICS_JS}</script>\n` : ""}<style>${CSS}${wide ? "\nmain>.wide{max-width:none}" : ""}</style>
${jsonld ? ldScript(jsonld) + "\n" : ""}</head>
<body>
<a class="skip" href="#main">Skip to content</a>
<header class="site"><div class="wrap">
<a class="wordmark" href="/">${esc(NAME)}</a>
<nav class="site" aria-label="Primary">${nav}</nav>
<div class="hdr-r">
${cvDoc ? `<a class="btn" href="${esc(cvDoc.url)}">${esc(CV_NAV)}</a>\n` : ""}<button type="button" class="tt" id="tt" aria-label="Switch to dark theme" title="Switch to dark theme">${MOON}${SUN}</button>
<details class="menu"><summary>${MENU_ICON}<span>Menu</span></summary><nav aria-label="Site menu">${nav}${cvDoc ? `<a class="m-cv" href="${esc(cvDoc.url)}">${esc(CV_NAV)}</a>` : ""}${ON_HOME.length ? `<span class="grp">On the homepage</span>` : ""}${ON_HOME.map(([, l, u]) => `<a href="${u}">${esc(l)}</a>`).join("")}</nav></details>
</div>
</div></header>
<main id="main" class="wrap">
${crumbs}${body}
</main>
${footerHtml()}
<script>${TOGGLE_JS}${EM_JS}${SHOW_PROMPT ? PROMPT_JS : ""}</script>
</body>
</html>
`;
}
// ---------------------------------------------------------------- per-paper output
// Visible author lines keep the published order; co-first authors get an asterisk and a note.
// (citation_author, JSON-LD author and BibTeX use p.authors as published, without marks.)
const EQ_NOTE = "* Equal contribution (co-first authors)";
const authorsHtml = (p) => p.authors.map((a) => {
  const n = esc(a) + (isEqual(p, a) ? `<sup aria-hidden="true">*</sup><span class="sr"> (equal contribution)</span>` : "");
  return isOwner(a) ? `<strong>${n}</strong>` : n;
}).join(", ");
const eqNoteHtml = (p) => (p.authors.some((a) => isEqual(p, a)) ? `<p class="small eq">${esc(EQ_NOTE)}</p>` : "");
const authorsMd = (p) => p.authors.map((a) => { const n = a + (isEqual(p, a) ? "\\*" : ""); return isOwner(a) ? `**${n}**` : n; }).join(", ");
const eqMd = (p) => (p.authors.some((a) => isEqual(p, a)) ? EQ_NOTE.replace("*", "\\*") + "." : "");
// Plain sentence for llms.txt: "co-first author (equal contribution with Ajmain Inqiad Alam)".
const eqSentence = (p) => {
  const eq = p.authors.filter((a) => isEqual(p, a));
  if (eq.length < 2) return "";
  if (!eq.some(isOwner)) return `${eq.join(" and ")} contributed equally (co-first authors).`;
  const others = eq.filter((a) => !isOwner(a));
  return `${NAME} is co-first author (equal contribution with ${others.join(" and ")})${isOwner(p.authors[0]) ? " and the first-listed author" : ""}.`;
};
// One merged keyword row per paper (SPEC-round3 §22; the same rules as pubKeywords in App.tsx):
// narrow SE tags and specific ML topics (alternating) → kind tags (Tool, Benchmark) → broad SE
// areas → AI4SE/SE4AI → generic model terms (only when fewer than 4 others). A term with a more
// specific synonym present is dropped; terms with the same long label appear once.
// display_keywords, when set, is used verbatim. Lists show at most 4; paper pages show all.
// (The data, JSON-LD, llms files and the /publications/ filter keep tags and ml_topics apart.)
const KW_BROAD = new Set(["software maintenance & evolution", "program comprehension", "empirical se"]);
const KW_UMBRELLA = new Set(["ai4se", "se4ai"]);
const KW_KIND = new Set(["tool", "benchmark"]);
const KW_GENERIC = new Set(["code language models", "large language models"]);
const KW_SPECIFIC = { "model merging": ["task arithmetic (ties, dare)"], prompting: ["prompting (few-shot)"], benchmark: ["benchmarks & datasets"] };
const kwLabel = (t) => tagLabel(t) || mlLabel(t);
const kwKey = (t) => (kwLabel(t) || t).toLowerCase();
function keywordsOf(p, max = 0) {
  if (p.displayKeywords.length) return max ? p.displayKeywords.slice(0, max) : p.displayKeywords;
  const lc = (t) => t.toLowerCase();
  const narrow = p.tags.filter((t) => ![KW_BROAD, KW_UMBRELLA, KW_KIND, KW_GENERIC].some((set) => set.has(lc(t))));
  const specific = p.ml.filter((t) => !KW_GENERIC.has(lc(t)));
  const alt = [];
  for (let i = 0; i < Math.max(narrow.length, specific.length); i++) { if (narrow[i]) alt.push(narrow[i]); if (specific[i]) alt.push(specific[i]); }
  const all = [...alt, ...p.tags.filter((t) => KW_KIND.has(lc(t))), ...p.tags.filter((t) => KW_BROAD.has(lc(t))), ...p.tags.filter((t) => KW_UMBRELLA.has(lc(t))),
    ...[...p.tags, ...p.ml].filter((t) => KW_GENERIC.has(lc(t)))];
  const present = new Set(all.map(lc));
  const seen = new Set(), out = [];
  for (const t of all) {
    const k = kwKey(t);
    if (seen.has(k) || (KW_SPECIFIC[lc(t)] || []).some((x) => present.has(x))) continue;
    if (KW_GENERIC.has(lc(t)) && out.length >= 4) continue;
    seen.add(k); out.push(t);
  }
  return max ? out.slice(0, max) : out;
}
const tagLi = (t, label) => `<li>${label ? `<abbr title="${esc(label)}">${esc(t)}</abbr>` : esc(t)}</li>`;
const chipsHtml = (list) => (list.length ? `<ul class="tags" aria-label="Keywords">${list.map((t) => tagLi(t, kwLabel(t))).join("")}</ul>\n` : "");
const tagsHtml = (p, max = 4) => chipsHtml(keywordsOf(p, max));
// List views (the /publications/ entries, the research theme cards) name the topics in one quiet line
// instead of chips: "Topics: a, b, c", at most 3, in chip order (taste T8; chips stay on a paper's own page).
const kwText = (t) => (kwLabel(t) ? `<abbr title="${esc(kwLabel(t))}">${esc(t)}</abbr>` : esc(t));
const topicsText = (list) => (list.length ? `Topics: ${list.slice(0, 3).map(kwText).join(", ")}` : "");
const areasText = (p) => p.tags.map(tagLong).join(", ");
const mlText = (p) => p.ml.map(mlLong).join(", ");
const ACCEPTED = "Accepted, to appear in ";
const acceptedPrefix = (p) => (p.accepted && p.type !== "thesis" ? ACCEPTED : "");
const venueLine = (p) => acceptedPrefix(p) + (p.type === "thesis" ? [p.dissertationName, p.institution, p.year] : [p.venueFull, (p.track || p.type === "doctoral_symposium") && !p.venueFull.toLowerCase().includes((p.track || "Doctoral Symposium").toLowerCase()) && (p.track || "Doctoral Symposium"), p.volume && `vol. ${p.volume}${p.issue ? ` (${p.issue})` : ""}`, p.pages && `pp. ${p.pagesText}`, p.year]).filter(Boolean).join(", ");
const hwDate = (p) => (/^\d{4}-\d{2}-\d{2}$/.test(p.date) ? p.date.replace(/-/g, "/") : p.year);

// The same links in the same order for every paper (here, in api/seo/lib/gen.php and paperLinks in
// src/App.tsx): read it (PDF, arXiv; a thesis: its full text), the talk (Slides, Video), the
// publisher (DOI), then one Replication package. Code, live tools and datasets are listed under
// Tools & Benchmarks, not on papers. A URL is listed once.
const shortTitle = (p) => { const c = p.title.split(/[:?]/)[0].trim(); return c.length <= 60 ? c : clip(p.title, 60); };
// A paper's own PDF on this site (under /papers/ or /uploads/) is announced under the paper's
// address, /publications/<slug>/<file name> (Google Scholar wants the PDF next to the paper page):
// api/seo/serve.php streams that one file there, or, without the live pages, .htaccess serves it
// from /papers/. A file name outside [A-Za-z0-9._-] (spaces, %, +) or a path with "." / ".."
// segments keeps its real address, as do PDFs on other sites. Same as pdfUrl() in api/seo/lib/gen.php.
const localPdfName = (u) => { const m = str(u).match(/^\/(?:papers|uploads)\/(?:[^/?#]+\/)*([A-Za-z0-9._-]+\.pdf)$/i); return m && !/\/\.\.?(?=\/|$)/.test(u) ? m[1] : ""; };
const pdfUrl = (p) => { const n = /^[a-z0-9]+(?:-[a-z0-9]+)*$/.test(p.slug) ? localPdfName(p.pdf) : ""; return n ? `/publications/${p.slug}/${n}` : p.pdf; };
// "FSE 2026 (PACMSE)" -> "FSE 2026, PACMSE" where the venue is itself shown in parentheses.
const venueInline = (v) => str(v).replace(/\s*\(([^()]+)\)/g, ", $1");
// " <span class=\"small\">(ICSME 2025, Doctoral Symposium)</span>" after a paper link; nothing when the venue is empty.
const venueParen = (v) => (venueInline(v) ? ` <span class="small">(${esc(venueInline(v))})</span>` : "");
const companionOf = (p) => slugify(p.raw?.companion_of || p.raw?.poster_of || "");
// Related papers on a paper page: its companion (poster, tool paper; companion_of either way) first,
// then papers that share a research theme, newest first; at most 3.
function relatedPapers(p) {
  const out = [];
  const add = (q) => { if (q.slug !== p.slug && !out.includes(q) && out.length < 3) out.push(q); };
  pubs.filter((q) => companionOf(q) === p.slug || (companionOf(p) && companionOf(p) === q.slug)).forEach(add);
  const th = p.themes.filter((t) => t !== "other-work");
  pubs.filter((q) => q.themes.some((t) => th.includes(t))).forEach(add);
  return out;
}
// Meta description of a paper page, so that it always says what the paper is about. In order:
// (1) what it is, where and by whom, then the first whole sentence that fits (the problem it
// addresses, else its summary, else its abstract) within 160 characters; a sentence that only
// repeats the paper's award is skipped. (2) Else the first sentence of the problem or the abstract
// alone, when it is 70 to 160 characters. (3) Else the lead and the first sentence cut before
// ", and" / ", but" / ", so" / ", or" / ", yet" / ";". (4) Else the first sentence cut at a word
// boundary with "…". The owner's own text (seo_description) wins.
// Same as paperDesc() in api/seo/lib/gen.php.
const DESC_MAX = 160;
const endStop = (t) => (/[.!?]$/.test(t) ? t : `${t.replace(/[,;:]$/, "")}.`);
function wordCut(t, n) { if (t.length <= n) return t; const i = t.lastIndexOf(" ", n - 1); return endStop(t.slice(0, i > 0 ? i : n - 1).replace(/[\s,;:.]+$/, "")); }
function sentencesOf(t) {
  const out = [];
  let rest = str(t).replace(/\s+/g, " ").trim();
  while (rest) { const s = firstSentence(rest); rest = rest.slice(s.length).trim(); out.push(s); }
  return out;
}
function paperDesc(p) {
  if (p.seoDesc) return metaDesc(p.seoDesc);
  const own = p.authors.some(isOwner);
  const by = `${own ? NAME : p.authors[0] || NAME}${p.authors.length > 1 ? " and co-authors" : ""}`;
  const pre = p.title.split(/[:?]/)[0].trim();
  const thesis = p.type === "thesis";
  const venue = venueInline(p.venueShort);
  // A thesis: "M.Sc. thesis by <name> (University, 2025): <its title>."
  const lead = thesis ? `${p.dissertationName} by ${by}${p.institution || p.year ? ` (${[p.institution, p.year].filter(Boolean).join(", ")})` : ""}`
    : `${p.seoTitle || (pre.length <= 60 ? pre : p.title)}${venue ? ` (${venue})` : ""} by ${by}`;
  const fits = (t) => `${lead}: ${endStop(t)}`.length <= DESC_MAX;
  const award = p.award.toLowerCase().replace(/[.\s]+$/, "");
  const about = (t) => sentencesOf(t).filter((x) => !(award && x.toLowerCase().includes(award)));
  // A thesis: its full title when it fits, else the short seo_title.
  const srcs = thesis ? [[p.title, p.seoTitle].find((t) => t && fits(t)) || "", p.problem, p.abstract] : [p.problem, p.description, p.abstract];
  for (const src of srcs) {
    const ss = about(src);
    if (!ss.length || !fits(ss[0])) continue;
    let body = ss[0];
    for (const x of ss.slice(1)) { if (`${lead}: ${body}`.length >= 120 || !fits(`${body} ${x}`)) break; body = `${body} ${x}`; }
    return wordCut(`${lead}: ${endStop(body)}`, DESC_MAX);
  }
  for (const src of [p.problem, p.abstract]) {
    const one = endStop(about(src)[0] || "");
    if (one.length >= 70 && one.length <= DESC_MAX) return one;
  }
  const first = about(p.problem || p.description || p.abstract)[0] || "";
  const part = first.split(/,\s(?=(?:and|but|so|or|yet)\s)|;\s/)[0];
  if (part !== first && part.length >= 25 && fits(part)) return wordCut(`${lead}: ${endStop(part)}`, DESC_MAX);
  return first ? metaDesc(first) : wordCut(endStop(lead), DESC_MAX);
}
function linkList(p) {
  const l = [];
  const add = (label, u, aria) => { if (u && !l.some((x) => x[1] === u)) l.push([label, u, aria]); };
  add("PDF", p.pdf && pdfUrl(p));
  add("arXiv", p.arxiv && `https://arxiv.org/abs/${p.arxiv}`);
  // A thesis's full text is in its university repository (USask HARVEST for handle prefix 10388).
  if (p.handle) {
    const repo = /hdl\.handle\.net\/10388\//i.test(p.handle) ? "USask HARVEST" : "";
    add(repo ? `Full text (${repo})` : "Full text", p.handle, `Full text of ${p.type === "thesis" ? `the ${p.dissertationName}` : shortTitle(p)}${repo ? ` on ${repo}` : ""}`);
  }
  add("Slides", p.slides, `Slides for ${shortTitle(p)}`);
  add("Video", p.video, `Video for ${shortTitle(p)}`);
  add("DOI", p.doi && `https://doi.org/${p.doi}`);
  add("Replication package", replicationUrl(p));
  return l;
}
// The paper's archived package; else its code repository; else a GitHub tool repository; else its dataset.
const replicationUrl = (p) => p.artifact || p.code || (/^https?:\/\/github\.com\//i.test(str(p.tool)) ? p.tool : "") || p.dataset;

const absParas = (t) => str(t).split(/\n\s*\n/).map((x) => x.trim()).filter(Boolean).map((x) => `<p>${esc(x)}</p>`).join("\n");
// "IEEE ICSME 2025, Doctoral Symposium, pp. 1–5, 2025 · IEEE"; a thesis: "M.Sc. thesis, University of Saskatchewan, 2025".
const trackOf = (p) => p.track || (p.type === "doctoral_symposium" ? TYPE_LABEL.doctoral_symposium : "");
function metaLine(p) {
  if (p.type === "thesis") return `<span class="v"><em>${esc(p.dissertationName)}</em></span>, ${esc(p.institution)}, ${esc(p.year)}`;
  const tr = trackOf(p);
  return `${acceptedPrefix(p)}<span class="v"><em>${esc(p.venueFull)}</em></span>${tr && !p.venueFull.toLowerCase().includes(tr.toLowerCase()) ? `, ${esc(tr)}` : ""}${p.volume ? `, vol. ${esc(p.volume)}${p.issue ? ` (${esc(p.issue)})` : ""}` : ""}${p.pages ? `, <span class="nw">pp. ${esc(p.pagesText)}</span>` : ""}, ${esc(p.year)}${p.publisher ? ` · ${esc(p.publisher)}` : ""}${p.venueRank ? ` · <span class="rank">${esc(p.venueRank)}</span>` : ""}`;
}

function bibtexFor(p) {
  if (p.bibtex) return p.bibtex;
  const last = (n) => (n.includes(",") ? n.split(",")[0] : n.split(/\s+/).pop()).replace(/[^A-Za-z]/g, "");
  const key = `${last(p.authors[0] || "anon").toLowerCase()}${p.year}${(p.title.match(/[A-Za-z]{4,}/) || ["paper"])[0].toLowerCase()}`;
  const bibName = (n) => (n.includes(",") ? n : `${n.split(/\s+/).pop()}, ${n.split(/\s+/).slice(0, -1).join(" ")}`);
  const journal = p.type === "journal";
  if (p.type === "thesis") {
    const phd = /ph\.?\s?d|doctor/i.test(p.dissertationName);
    const tf = [["title", `{${p.title}}`], ["author", p.authors.map(bibName).join(" and ")], ["school", p.institution], ["year", p.year],
      p.handle && ["url", p.handle], p.doi && ["doi", p.doi]].filter(Boolean);
    return `@${phd ? "phdthesis" : "mastersthesis"}{${key},\n${tf.map(([k, v]) => `  ${k} = {${v}}`).join(",\n")}\n}`;
  }
  const f = [
    ["title", `{${p.title}}`], ["author", p.authors.map(bibName).join(" and ")],
    [journal ? "journal" : "booktitle", p.venueFull], ["year", p.year],
    p.volume && ["volume", p.volume], p.issue && ["number", p.issue],
    p.pages && ["pages", p.pages.replace(/\s*[-–]+\s*/, "--")], p.publisher && ["publisher", p.publisher],
    p.doi && ["doi", p.doi], p.arxiv && ["eprint", p.arxiv], p.arxiv && ["archivePrefix", "arXiv"],
  ].filter(Boolean);
  return `@${journal ? "article" : "inproceedings"}{${key},\n${f.map(([k, v]) => `  ${k} = {${v}}`).join(",\n")}\n}`;
}

function highwire(p) {
  const m = (n, c) => (c ? `<meta name="${n}" content="${esc(c)}">\n` : "");
  let h = m("citation_title", p.title);
  for (const a of p.authors) h += m("citation_author", a);
  h += m("citation_publication_date", hwDate(p));
  if (p.type === "thesis") h += m("citation_dissertation_institution", p.institution) + m("citation_dissertation_name", p.dissertationName);
  else if (p.type === "journal") h += m("citation_journal_title", p.venueFull) + m("citation_issn", p.issn) + m("citation_volume", p.volume) + m("citation_issue", p.issue);
  else h += m("citation_conference_title", p.venueFull);
  h += m("citation_firstpage", p.firstPage) + m("citation_lastpage", p.lastPage) + (p.type === "thesis" ? "" : m("citation_publisher", p.publisher));
  h += m("citation_doi", p.doi);
  if (p.type === "thesis") h += m("citation_public_url", p.handle);
  if (p.pdf) h += m("citation_pdf_url", abs(pdfUrl(p)));
  h += m("citation_abstract_html_url", p.url);
  h += m("citation_language", "en");
  return h;
}

// Short <title> for a paper page (≤ 60 characters where possible), most informative first:
// full title + venue + name, full title + venue, full title, then the part before the colon
// ("MergeSE", "GPTCloneBench") + venue. A paper title that is itself longer than 60 characters is
// kept whole rather than cut (the full title is what people search for).
// <title> of a paper page, at most 60 characters (search engines cut longer ones). The owner's short
// title (seo_title) comes first; else the full title, then the part before ":" or "?", each with the
// venue and the name while they fit; else the title cut at a word. og:title keeps the full title.
// The short name (the first Latin-script alternate name, "Palash Roy") is tried before the venue-only
// form, so more titles carry a name. Same as paperTitle() in api/seo/lib/gen.php.
const SHORT_NAME = ALT_NAMES.find((n) => /^[\p{Script=Latin} .,'-]+$/u.test(n) && n !== NAME) || "";
function paperTitle(p) {
  const pre = (p.title.match(/^(.+?\?)\s/) || p.title.match(/^(.+?):\s/) || [])[1]?.trim() || "";
  const forms = (t) => [`${t} · ${p.venueShort} | ${NAME}`, ...(SHORT_NAME ? [`${t} · ${p.venueShort} | ${SHORT_NAME}`] : []), `${t} · ${p.venueShort}`, `${t} | ${NAME}`, t];
  const c = [...(p.seoTitle ? forms(p.seoTitle) : []), ...forms(p.title), ...(pre && pre.length >= 6 ? forms(pre) : [])];
  return c.find((t) => t.length <= 60) || clip(p.seoTitle || p.title, 60);
}
function articleNode(p) {
  const container = p.type === "journal"
    ? { "@type": "Periodical", name: p.venueFull, ...(p.issn ? { issn: p.issn } : {}) }
    : { "@type": "Book", name: p.venueFull };
  const sameAs = [p.doi && `https://doi.org/${p.doi}`, p.arxiv && `https://arxiv.org/abs/${p.arxiv}`, p.handle].filter(Boolean);
  const thesis = p.type === "thesis";
  const node = {
    "@type": thesis ? "Thesis" : "ScholarlyArticle",
    "@id": p.url + "#article", url: p.url, mainEntityOfPage: p.url,
    headline: clip(p.title, 110), name: p.title, datePublished: p.date, inLanguage: "en",
    author: p.authors.map((a) => (isOwner(a) ? { "@id": PERSON_ID } : { "@type": "Person", name: a })),
    ...(thesis ? {} : { isPartOf: container }),
  };
  if (thesis) {
    if (p.inSupportOf) node.inSupportOf = p.inSupportOf;
    if (p.institution) node.sourceOrganization = orgFor(p.institution) || { "@type": "CollegeOrUniversity", name: p.institution };
    if (p.institution) node.publisher = /saskatchewan/i.test(p.institution) ? { "@id": `${SITE}/#usask` } : { "@type": "CollegeOrUniversity", name: p.institution };
    if (p.handle) (node.identifier ||= []).push({ "@type": "PropertyValue", propertyID: "Handle", value: p.handle.replace(/^https:\/\/hdl\.handle\.net\//, ""), url: p.handle });
  } else if (p.type !== "journal") node.publication = { "@type": "PublicationEvent", name: p.venueShort };
  if (p.type === "doctoral_symposium" || p.track) node.genre = p.track || TYPE_LABEL[p.type];
  // Volume and issue belong to PublicationVolume / PublicationIssue, not to the article.
  if (!thesis && (p.volume || p.issue)) {
    let part = container;
    if (p.volume) part = { "@type": "PublicationVolume", volumeNumber: String(p.volume), isPartOf: part };
    if (p.issue) part = { "@type": "PublicationIssue", issueNumber: String(p.issue), isPartOf: part };
    node.isPartOf = part;
  }
  if (p.firstPage) { node.pageStart = p.firstPage; if (p.lastPage) node.pageEnd = p.lastPage; }
  if (p.publisher && !thesis) node.publisher = { "@type": "Organization", name: p.publisher };
  if (p.doi) (node.identifier ||= []).unshift({ "@type": "PropertyValue", propertyID: "DOI", value: p.doi, url: `https://doi.org/${p.doi}` });
  if (p.arxiv) (node.identifier ||= []).push({ "@type": "PropertyValue", propertyID: "arXiv", value: p.arxiv, url: `https://arxiv.org/abs/${p.arxiv}` });
  if (sameAs.length) node.sameAs = sameAs;
  if (p.abstract) node.abstract = p.abstract;
  else if (p.description) node.description = p.description;
  // Research-area tags: their long names join the keywords and become DefinedTerms in `about`.
  const kw = [...p.keywords.filter((k) => !isOwner(k)), ...p.tags.map((t) => tagLabel(t) || t), ...p.ml.map(mlLong)];
  const kwUniq = kw.filter((k, i) => kw.findIndex((x) => x.toLowerCase() === k.toLowerCase()) === i);
  if (kwUniq.length) node.keywords = kwUniq;
  const about = [
    ...p.tags.map((t) => ({ "@type": "DefinedTerm", name: tagLabel(t) || t, termCode: vocabFor(t)?.tag || t, inDefinedTermSet: `${SITE}/publications/#areas` })),
    ...p.ml.filter((t) => !p.tags.some((x) => (tagLabel(x) || x).toLowerCase() === mlLong(t).toLowerCase()))
      .map((t) => ({ "@type": "DefinedTerm", name: mlLong(t), termCode: t, inDefinedTermSet: `${SITE}/publications/#ml-topics` })),
    ...p.relevant.map((r) => ({ "@type": "Thing", name: r })),
  ];
  if (about.length) node.about = about;
  const eq = p.authors.filter((a) => isEqual(p, a));
  if (eq.length > 1) node.creditText = `${eq.join(" and ")} contributed equally (co-first authors).`;
  // Slides: a plain related document. (No VideoObject: Google requires a thumbnail and upload
  // date for it, which the content does not have.)
  if (p.slides) node.subjectOf = { "@type": "PresentationDigitalDocument", name: `Slides: ${p.title}`, url: abs(p.slides) };
  if (p.award) node.award = p.award;
  if (p.pdf) node.encoding = { "@type": "MediaObject", contentUrl: abs(pdfUrl(p)), encodingFormat: "application/pdf" };
  if (acceptedPrefix(p)) node.creativeWorkStatus = "Accepted";
  return node;
}

for (const p of pubs) {
  const links = linkList(p);
  const bib = bibtexFor(p);
  const desc = paperDesc(p);
  const related = relatedPapers(p);
  const body = `<article>
<h1>${esc(p.title)}</h1>
<p class="authors">${authorsHtml(p)}</p>
${eqNoteHtml(p)}<p class="meta">${metaLine(p)}</p>
${p.award ? `<p class="award">${esc(p.award)}</p>\n` : ""}${p.myRole ? `<p class="small role">Role: ${esc(p.myRole)}</p>\n` : ""}${tagsHtml(p, 0)}<ul class="links">${links.map(([l, u, aria]) => `<li><a href="${esc(u)}"${aria ? ` aria-label="${esc(aria)}"` : ""}>${esc(l)}</a></li>`).join("")}<li><a href="#cite">Cite (BibTeX)</a></li></ul>
${p.abstract ? `<h2>Abstract</h2>\n${absParas(p.abstract)}` : p.description ? `<h2>Summary</h2>\n<p>${esc(p.description)}</p>` : ""}
${p.problem ? `<h2>Problem addressed</h2>\n<p>${esc(p.problem)}</p>` : ""}
${related.length ? `<h2>Related papers</h2>\n<ul class="plain">${related.map((q) => `<li><a href="/publications/${q.slug}/">${esc(q.title)}</a>${venueParen(q.venueShort)}</li>`).join("")}</ul>` : ""}
<h2 id="cite">Cite</h2>
<pre tabindex="0" aria-label="BibTeX">${esc(bib)}</pre>
<p class="small"><a href="/publications/${p.slug}/cite.bib" download>Download BibTeX</a></p>
</article>`;
  const crumbs = `<p class="crumbs"><a href="/">Home</a> / <a href="/publications/">Publications</a> / ${esc(p.venueShort)}</p>\n`;
  const graph = {
    "@context": "https://schema.org",
    "@graph": [
      articleNode(p),
      personNode(false),
      breadcrumbLd([["Home", `${SITE}/`], ["Publications", `${SITE}/publications/`], [p.title, p.url]]),
    ],
  };
  write(`publications/${p.slug}/index.html`, page({
    title: paperTitle(p), ogTitle: `${p.title} · ${p.venueShort} | ${NAME}`, description: desc, canonical: p.url, ogType: "article", crumbs, body, jsonld: graph, active: "publications",
    head: highwire(p) + `<link rel="alternate" type="text/markdown" href="/publications/${p.slug}.md">\n`,
  }));
  write(`publications/${p.slug}/cite.bib`, bib + "\n");
  write(`publications/${p.slug}.md`, paperMd(p, bib, 1));
}

function paperMd(p, bib, level) {
  const H = "#".repeat(level);
  const links = linkList(p).map(([l, u]) => `- ${l}: ${abs(u)}`).join("\n");
  return `${H} ${p.title}

${authorsMd(p)}. *${venueLine(p)}*.${p.venueRank ? ` Venue ranking: ${p.venueRank}.` : ""}${eqMd(p) ? `\n\n${eqMd(p)}${eqSentence(p) ? " " + eqSentence(p) : ""}` : ""}${p.award ? `\n\nAward: ${p.award}.` : ""}${p.myRole ? `\n\nRole of ${NAME}: ${p.myRole}` : ""}${p.tags.length ? `\n\nAreas: ${areasText(p)}.` : ""}${p.ml.length ? `\n\nML topics: ${mlText(p)}.` : ""}

Page: ${p.url}
${links ? "\n" + links + "\n" : ""}
${p.abstract ? `${H}# Abstract\n\n${p.abstract}\n` : p.description ? `${H}# Summary\n\n${p.description}\n` : ""}${p.problem ? `\n${H}# Problem addressed\n\n${p.problem}\n` : ""}${p.relevant.length ? `\n${H}# Relevant to research on\n\n${p.relevant.map((r) => `- ${r}`).join("\n")}\n` : ""}${((rel) => (rel.length ? `\n${H}# Related papers\n\n${rel.map((q) => `- [${q.title}](${q.url})`).join("\n")}\n` : ""))(relatedPapers(p))}
${H}# BibTeX

\`\`\`bibtex
${bib}
\`\`\`
`;
}

// ---------------------------------------------------------------- publications index
const byYear = [...new Set(pubs.map((p) => p.year))].sort((a, b) => b.localeCompare(a));
// Papers of one year in list order, except that a poster or companion entry comes right after
// its main paper (companion_of), and other posters after the full papers.
function yearPubs(y) {
  const list = pubs.filter((p) => p.year === y);
  const minor = (p) => p.type === "poster" || !!companionOf(p);
  const out = list.filter((p) => !minor(p));
  list.filter(minor).forEach((c) => {
    const at = out.findIndex((p) => p.slug === companionOf(c));
    if (at >= 0) { let j = at + 1; while (j < out.length && companionOf(out[j]) === companionOf(c)) j++; out.splice(j, 0, c); } else out.push(c);
  });
  return out;
}
// A theme's papers in the order of its paper_slugs (as on the homepage), each poster or
// companion right after its main paper.
const themePapers = (t) => {
  const order = (p) => { const i = (t.papers || []).indexOf(p.slug); return i < 0 ? 999 : i; };
  const all = pubs.filter((p) => p.themes.includes(t.id));
  const main = all.filter((p) => !(companionOf(p) && all.some((q) => q.slug === companionOf(p)))).sort((a, b) => order(a) - order(b));
  return main.flatMap((p) => [p, ...all.filter((c) => companionOf(c) === p.slug)]);
};
const themesUsed = THEMES.map((t) => ({ ...t, papers: themePapers(t) })).filter((t) => t.papers.length);
// Theme cards (SPEC-round3 §22), as on the homepage: title, one-sentence summary, key result,
// keyword chips and short venue links ("ICSME '25", "MergeSE (ASE '26 Tool)").
const shortVenue = (p) => {
  let v = str(p.venueShort || p.year).replace(/\s*\([^()]*\)/g, "").replace(/\bDoctoral Symposium\b/i, "DS").replace(/\bTool Track\b/i, "Tool")
    .replace(/\bResearch Track\b/i, "").replace(/\b(?:19|20)(\d{2})\b/g, "'$1").replace(/\s{2,}/g, " ").trim();
  if (/distinguished paper/i.test(p.award)) v += " · Distinguished Paper";
  const sw = softwareRaw.find((x) => slugify(x.paper_slug) === p.slug);
  const n = sw && stripEmoji(sw.name);
  return n && n.split(/\s+/).length <= 2 ? `${n} (${v})` : v;
};
function themeCardsHtml() {
  const cards = themesUsed.filter((t) => t.id !== "other-work");
  if (!cards.length) return "";
  const other = themesUsed.find((t) => t.id === "other-work");
  const ref = (p) => {
    const lead = p.type === "poster" ? "Poster" : shortVenue(p);
    const tool = p.tool && p.toolName && !softwareRaw.some((x) => slugify(x.paper_slug) === p.slug) ? ` · <a href="${esc(p.tool)}">${esc(p.toolName)}</a>` : "";
    return `<a href="/publications/${p.slug}/" aria-label="${esc(`${lead}: ${p.title}`)}">${esc(lead)}</a>${tool}`;
  };
  return `<ul class="cards">${cards.map((t) => {
    // Built-in themes (FALLBACK_THEMES, an older database copy) have no keywords: use the first paper's.
    const chips = (t.keywords?.length ? t.keywords : keywordsOf(t.papers[0], 3)).slice(0, 3);
    return `<li class="card"><h3>${esc(t.name)}</h3>${t.summary ? `<p>${esc(t.summary)}</p>` : ""}${t.keyResult ? `<p class="res">${esc(t.keyResult)}</p>` : ""}<p class="pp">${t.papers.map(ref).join(" · ")}</p>${chips.length ? `<p class="topics">${topicsText(chips)}</p>` : ""}</li>`;
  }).join("")}</ul>${other ? `\n<p class="small">Also: ${other.papers.map(ref).join(" · ")}</p>` : ""}`;
}
const entryHtml = (p) => `<div class="entry"${p.tags.length ? ` data-tags="${esc(p.tags.join("|"))}"` : ""}${p.ml.length ? ` data-ml="${esc(p.ml.join("|"))}"` : ""}><h4 class="t"><a href="/publications/${p.slug}/">${esc(p.title)}</a></h4>
<div>${authorsHtml(p)}</div>
${eqNoteHtml(p)}<div class="meta">${acceptedPrefix(p)}<span class="v">${esc(p.venueShort)}</span>${p.type === "doctoral_symposium" && !/doctoral/i.test(p.venueShort) ? ` · ${TYPE_LABEL.doctoral_symposium}` : ""}${p.venueRank ? ` · <span class="rank">${esc(p.venueRank)}</span>` : ""}${p.award ? ` · <span class="award">${esc(p.award)}</span>` : ""}</div>
${p.myRole ? `<div class="small role">Role: ${esc(p.myRole)}</div>\n` : ""}${((t) => (t ? `<div class="small topics">${t}</div>\n` : ""))(topicsText(keywordsOf(p, 3)))}<div class="small lr">${[[`Summary`, `/publications/${p.slug}/`], ...linkList(p), ["BibTeX", `/publications/${p.slug}/cite.bib`]].map(([l, u, aria]) => `<a href="${esc(u)}" aria-label="${esc(aria || `${l}: ${p.title}`)}">${esc(l)}</a>`).join("")}</div>
${p.abstract ? `<details class="abs"><summary>Abstract</summary>${absParas(p.abstract)}</details>` : ""}</div>`;
// Research areas in use, vocabulary order first (SPEC-round3 §17).
const areasUsed = (() => {
  const used = [...new Set(pubs.flatMap((p) => p.tags))];
  const order = (t) => { const i = TAG_VOCAB.findIndex((v) => v.tag.toLowerCase() === t.toLowerCase()); return i < 0 ? 999 : i; };
  return used.sort((x, y) => order(x) - order(y)).map((tag) => ({ tag, papers: pubs.filter((p) => p.tags.includes(tag)) }));
})();
const mlUsed = (() => {
  const used = [...new Set(pubs.flatMap((p) => p.ml))];
  const order = (t) => { const i = ML_VOCAB.findIndex((v) => v.tag.toLowerCase() === t.toLowerCase()); return i < 0 ? 999 : i; };
  return used.sort((x, y) => order(x) - order(y)).map((tag) => ({ tag, papers: pubs.filter((p) => p.ml.includes(tag)) }));
})();
const mlName = (t) => (mlLabel(t) ? `<abbr title="${esc(mlLabel(t))}">${esc(t)}</abbr>` : esc(t));
const tagName = (t) => (tagLabel(t) ? `<abbr title="${esc(tagLabel(t))}">${esc(t)}</abbr>` : esc(t));
// Tag filter for /publications/: plain buttons with aria-pressed. The group is hidden until this
// script runs, so without JavaScript the page simply lists everything (and the "By research
// area" index below works as plain links). ?tag=AI4SE preselects an area.
const FILTER_JS = `(function(){var g=document.getElementById("tagf");if(!g)return;var bs=g.querySelectorAll("button"),es=document.querySelectorAll("#by-year .entry"),ys=document.querySelectorAll("#by-year section.yr"),st=document.getElementById("tagf-s"),total=es.length;function apply(f,t,push){var n=0;bs.forEach(function(b){b.setAttribute("aria-pressed",String(t?(b.getAttribute("data-f")===f&&b.getAttribute("data-tag")===t):b.getAttribute("data-tag")===""))});es.forEach(function(e){var on=!t||(e.getAttribute(f==="ml"?"data-ml":"data-tags")||"").split("|").indexOf(t)>=0;e.hidden=!on;if(on)n++});ys.forEach(function(y){y.hidden=!y.querySelector(".entry:not([hidden])")});var b=null;bs.forEach(function(x){if(x.getAttribute("data-f")===f&&x.getAttribute("data-tag")===t)b=x});if(b&&b.closest("details"))b.closest("details").open=true;st.textContent=t?"Showing "+n+" of "+total+" publications: "+(b?b.getAttribute("data-name"):t)+".":"";if(push&&history.replaceState){var u=new URL(location.href);u.searchParams.delete("tag");u.searchParams.delete("ml");if(t)u.searchParams.set(f,t);history.replaceState(null,"",u.pathname+u.search+u.hash)}}bs.forEach(function(b){b.addEventListener("click",function(){apply(b.getAttribute("data-f")||"tag",b.getAttribute("data-tag"),true)})});g.hidden=false;var sp=null;try{sp=new URLSearchParams(location.search)}catch(e){}if(sp){["tag","ml"].forEach(function(f){var q=sp.get(f);if(!q)return;var m=null;bs.forEach(function(b){if(b.getAttribute("data-f")===f&&b.getAttribute("data-tag").toLowerCase()===q.toLowerCase())m=b.getAttribute("data-tag")});if(m)apply(f,m,false)})}})();`;
{
  // Two groups (SPEC-round3 §21): Software Engineering areas and AI/ML topics; "All" resets both.
  const filterHtml = areasUsed.length || mlUsed.length ? `<div id="tagf" class="tagf-w" role="group" aria-label="Filter publications by topic" hidden>
<span class="tagf-l">Filter by topic:</span>
<div class="tagf"><button type="button" data-f="" data-tag="" data-name="All" aria-pressed="true">All</button></div>
${areasUsed.length ? `<details class="tagf-d"><summary>Software engineering areas <span class="n">(${areasUsed.length})</span></summary><div class="tagf" role="group" aria-label="Software engineering areas">${areasUsed.map((a) => `<button type="button" data-f="tag" data-tag="${esc(a.tag)}" data-name="${esc(tagLong(a.tag))}" aria-pressed="false">${tagName(a.tag)}<span class="n"><span class="sr">, </span>${a.papers.length}<span class="sr"> publication${a.papers.length === 1 ? "" : "s"}</span></span></button>`).join("")}</div></details>\n` : ""}${mlUsed.length ? `<details class="tagf-d"><summary>AI/ML topics <span class="n">(${mlUsed.length})</span></summary><div class="tagf" role="group" aria-label="AI/ML topics">${mlUsed.map((a) => `<button type="button" data-f="ml" data-tag="${esc(a.tag)}" data-name="${esc(mlLong(a.tag))}" aria-pressed="false">${mlName(a.tag)}<span class="n"><span class="sr">, </span>${a.papers.length}<span class="sr"> publication${a.papers.length === 1 ? "" : "s"}</span></span></button>`).join("")}</div></details>\n` : ""}</div>
<p id="tagf-s" class="small" role="status"></p>\n` : "";
  const PUBS_T = ((t) => (/^portfolio$/i.test(t) ? "Publications" : t))(htitle("portfolio", "Publications"));
  const intro = stripEmoji(headings?.portfolio?.pageIntro);
  const body = `<h1>${esc(PUBS_T)}</h1>
<p>${intro ? emFill(inlineMd(fillTokens(intro))) : `All peer-reviewed papers and posters by ${esc(NAME)} (${PUBLISHED_AS ? `published as ${esc(PUBLISHED_AS)}, ` : ""}<a href="https://orcid.org/${ORCID}">ORCID ${ORCID}</a>)${pubs.some((p) => p.type === "thesis") ? `, and ${PRON[1]} thesis` : ""}.`}</p>
${themesUsed.length ? `<p class="small">Jump to: <a href="#by-year">By year</a> · <a href="#by-theme">By theme</a></p>` : ""}
<div id="by-year">
<h2 id="by-year-h">All publications by year</h2>
${filterHtml}${byYear.map((y) => `<section class="yr" aria-labelledby="y${y}"><h3 id="y${y}">${y}</h3>\n${yearPubs(y).map(entryHtml).join("\n")}</section>`).join("\n")}
</div>
<h2 id="by-theme">By theme</h2>
${themesUsed.map((t) => `<h3 id="${t.id}">${esc(t.name)}</h3>\n<ul class="plain">${t.papers.map((p) => `<li><a href="/publications/${p.slug}/">${esc(p.title)}</a>${venueParen(p.venueShort)}</li>`).join("")}</ul>`).join("\n")}
${areasUsed.length || mlUsed.length ? `<details class="idx" id="topic-index"><summary>Index by research area and AI/ML topic</summary>
${areasUsed.length ? `<h3 id="areas">Research areas</h3>
${areasUsed.map((a) => `<h4 id="${tagId(a.tag)}">${tagLabel(a.tag) ? `${esc(tagLabel(a.tag))} (${esc(a.tag)})` : esc(a.tag)}</h4>\n<ul class="plain">${a.papers.map((p) => `<li><a href="/publications/${p.slug}/">${esc(p.title)}</a>${venueParen(p.venueShort)}</li>`).join("")}</ul>`).join("\n")}` : ""}
${mlUsed.length ? `<h3 id="ml-topics">AI/ML topics</h3>
${mlUsed.map((a) => `<h4 id="${mlId(a.tag)}">${mlLabel(a.tag) ? `${esc(mlLabel(a.tag))} (${esc(a.tag)})` : esc(a.tag)}</h4>\n<ul class="plain">${a.papers.map((p) => `<li><a href="/publications/${p.slug}/">${esc(p.title)}</a>${venueParen(p.venueShort)}</li>`).join("")}</ul>`).join("\n")}` : ""}
</details>` : ""}
<p class="small"><a href="/publications.md">Markdown version</a></p>
${areasUsed.length || mlUsed.length ? `<script>${FILTER_JS}</script>` : ""}`;
  write("publications/index.html", page({
    title: seoPage("publications", "title") || `${PUBS_T} | ${NAME}`, canonical: `${SITE}/publications/`, ogTitle: seoPage("publications", "ogTitle"),
    description: metaDesc(seoPage("publications", "description") || `Publications by ${NAME} on code clones, clone detection, LLMs for software engineering, model compression and model merging, with BibTeX.`),
    crumbs: `<p class="crumbs"><a href="/">Home</a> / ${esc(PUBS_T)}</p>\n`, body, active: "publications",
    head: `<link rel="alternate" type="text/markdown" href="/publications.md">\n`,
    jsonld: {
      "@context": "https://schema.org",
      "@graph": [
        { "@type": "CollectionPage", "@id": `${SITE}/publications/#page`, url: `${SITE}/publications/`, name: `Publications of ${NAME}`, isPartOf: { "@id": WEBSITE_ID }, about: { "@id": PERSON_ID },
          mainEntity: { "@type": "ItemList", itemListElement: pubs.map((p, i) => ({ "@type": "ListItem", position: i + 1, url: p.url, name: p.title })) } },
        websiteNode, personNode(false), breadcrumbLd([["Home", `${SITE}/`], ["Publications", `${SITE}/publications/`]]),
      ],
    },
  }));
  write("publications.md", `# Publications of ${NAME}

${NAME} (${PUBLISHED_AS ? `published as ${PUBLISHED_AS}; ` : ""}ORCID ${ORCID}). Newest first.

${byYear.map((y) => `## ${y}\n\n${yearPubs(y).map((p) => `- [${p.title}](${SITE}/publications/${p.slug}.md). ${authorsMd(p)}. *${acceptedPrefix(p)}${p.venueShort}*.${eqMd(p) ? ` ${eqMd(p)}` : ""}${p.award ? ` ${p.award}.` : ""}${p.tags.length ? ` Areas: ${p.tags.join(", ")}.` : ""}${p.ml.length ? ` ML topics: ${p.ml.join(", ")}.` : ""}${p.doi ? ` DOI: ${p.doi}.` : ""}${p.arxiv ? ` arXiv: ${p.arxiv}.` : ""}${p.handle ? ` Handle: ${p.handle}.` : ""}${p.slides ? ` Slides: ${abs(p.slides)}.` : ""}${p.video ? ` Video: ${abs(p.video)}.` : ""}`).join("\n")}`).join("\n\n")}
`);
}

// ---------------------------------------------------------------- FAQ
if (faqItems.length) {
  const FAQ_T = htitle("faq", "Research FAQ");
  // Each question is a section with its own heading: a readable anchor from the question (#what-is-...)
  // and the old numbered one (#q1) on the section, so links shared earlier still work.
  const seen = new Set(["main", "tt", "tp", "tp-l", "f-onhome"]);
  const ids = faqItems.map((f, i) => {
    // At most 60 characters, cut at the last word break (a "-" at or before character 60).
    let id = ((q) => (q.length <= 60 ? q : q.slice(0, q.lastIndexOf("-", 60) > 0 ? q.lastIndexOf("-", 60) : 60)))(slugify(f.q)).replace(/-+$/, "");
    if (!id || seen.has(id) || /^q\d+$/.test(id)) id = `${id || "question"}-${i + 1}`;
    seen.add(id);
    return id;
  });
  const body = `<h1>${esc(FAQ_T)}</h1>
<p>${hsub("faq") ? inlineMd(hsub("faq")) : `Short, factual answers to questions this research addresses, with pointers to related work by other researchers. Written by ${NAME}.`}</p>
<nav aria-label="Questions on this page"><ul class="plain faq-toc">${faqItems.map((f, i) => `<li><a href="#${ids[i]}">${esc(f.q)}</a></li>`).join("")}</ul></nav>
<div class="faq">
${faqItems.map((f, i) => `<section id="q${i + 1}" aria-labelledby="${ids[i]}"><h2 id="${ids[i]}">${esc(f.q)}</h2>\n${mdParas(f.a)}</section>`).join("\n")}
</div>
<p class="small"><a href="/faq.md">Markdown version</a></p>`;
  write("faq/index.html", page({
    title: seoPage("faq", "title") || `${FAQ_T === "Research FAQ" ? "Research FAQ: Code Clones and LLMs" : FAQ_T} | ${NAME}`, canonical: `${SITE}/faq/`,
    ogTitle: seoPage("faq", "ogTitle") || `${FAQ_T === "Research FAQ" ? "Research FAQ: code clones and LLMs for software engineering" : FAQ_T} | ${NAME}`,
    description: metaDesc(seoPage("faq", "description") || `Answers on clone benchmarks, detecting clones in LLM-generated code, compressing code LLMs and merging fine-tuned models, with links to the papers.`),
    crumbs: `<p class="crumbs"><a href="/">Home</a> / ${esc(FAQ_T)}</p>\n`, body,
    head: `<link rel="alternate" type="text/markdown" href="/faq.md">\n`,
    jsonld: {
      "@context": "https://schema.org",
      "@graph": [
        { "@type": "FAQPage", "@id": `${SITE}/faq/#page`, url: `${SITE}/faq/`, isPartOf: { "@id": WEBSITE_ID }, author: { "@id": PERSON_ID },
          mainEntity: faqItems.map((f) => ({ "@type": "Question", name: f.q, acceptedAnswer: { "@type": "Answer", text: mdParas(f.a, true) } })) },
        websiteNode, personNode(false), breadcrumbLd([["Home", `${SITE}/`], [FAQ_T, `${SITE}/faq/`]]),
      ],
    },
  }));
  write("faq.md", `# Research FAQ: ${NAME}\n\n${faqItems.map((f) => `## ${f.q}\n\n${mdSafeLinks(f.a)}`).join("\n\n")}\n`);
}

// ---------------------------------------------------------------- about
// The full profile: biography, nominations, every leadership role (incl. ROBU) and the
// references note live here, so the homepage can stay short (IA-decision.md).
const placeText = (s) => stripEmoji(s).replace(/\s*\|\s*/g, ", ");
// Same period format as the homepage (fmtPeriod in App.tsx): en dash, "May–Aug 2022".
function fmtPeriod(v) {
  const t = stripEmoji(v).replace(/\s+/g, " ").trim();
  if (!t || /^\d{4}-\d{2}(-\d{2})?$/.test(t)) return t;
  const parts = t.split(/\s*[-–—]\s*|\s+to\s+/i).map((x) => x.trim()).filter(Boolean);
  if (parts.length !== 2) return t;
  const [a, b] = parts, ym = /^([A-Za-z]+\.?)\s+((?:19|20)\d{2})$/;
  const ma = a.match(ym), mb = b.match(ym);
  if (ma && mb && ma[2] === mb[2]) return `${ma[1]}–${mb[1]} ${mb[2]}`;
  if (mb && /^[A-Za-z]+\.?$/.test(a)) return `${a}–${b}`;
  return `${a} – ${b}`;
}
// "University of Saskatchewan | 2024 - Present" -> "University of Saskatchewan, 2024–Present"
const placeFmt = (s) => { const p = stripEmoji(s).split("|").map((x) => x.trim()).filter(Boolean); return p.length > 1 ? `${p.slice(0, -1).join(", ")}, ${fmtPeriod(p[p.length - 1])}` : p.join(""); };
// One row per role: entries with the same role and organization are merged, periods listed together.
function mergeRoles(list) {
  const m = new Map();
  for (const l of list) {
    const k = [l.role, l.organization || l.place].map((x) => stripEmoji(x).toLowerCase().replace(/[^a-z0-9]+/g, " ").trim()).join("|");
    const period = fmtPeriod(l.period);
    if (m.has(k)) { if (period && !m.get(k).periods.includes(period)) m.get(k).periods.push(period); } else m.set(k, { ...l, periods: period ? [period] : [] });
  }
  return [...m.values()];
}
// Teaching & mentoring rows (about.experience categories teaching/mentoring/supervision and the
// service.json supervision/mentoring items), invited talks and reviewing (service.json).
const TEACH_RE = /^(teaching|mentoring|mentorship|supervision)$/i;
// Same rule as the website (App.tsx isTeach): the category decides; a row with no category goes by
// its job title.
const ROLE_TEACH_RE = /\b(teach\w*|mentor\w*|supervis\w*|tutor\w*|instructor|lecturer|marker|grader)\b/i;
const expTeach = (e) => (str(e.category) ? TEACH_RE.test(str(e.category)) : ROLE_TEACH_RE.test(str(e.role)));
const sortKey = (x) => { const d = isoDay(x.date) || str(x.date); if (d) return d; const ys = (str(x.period || x.place).match(/(?:19|20)\d{2}/g) || []); return /present|current|ongoing/i.test(str(x.period || x.place)) ? "9999" : ys.pop() || ""; };
const orderNum = (v) => { const n = Number(str(v)); return str(v) !== "" && Number.isFinite(n) ? n : Infinity; };
const roleOrg = (x) => stripEmoji(x.venue || x.organization || x.org || "");
const teachRows = [
  ...(about.experience || []).filter((e) => e && e.role && expTeach(e)).map((e) => {
    const parts = stripEmoji(e.place).split("|").map((t) => t.trim()).filter(Boolean);
    return { role: stripEmoji(e.role), org: parts.length > 1 ? parts.slice(0, -1).join(", ") : stripEmoji(e.organization || parts[0] || ""), period: fmtPeriod(parts.length > 1 ? parts[parts.length - 1] : e.period), description: stripEmoji(e.description), details: stripEmoji(e.details), date: e.date, order: orderNum(e.order), bullets: expBullets(e) };
  }),
  ...serviceItems.filter((x) => /^(supervision|mentoring|mentorship|teaching)$/i.test(str(x.category))).map((x) => ({ role: stripEmoji(x.role), org: roleOrg(x), period: fmtPeriod(x.period), description: stripEmoji(x.description), details: stripEmoji(x.details), date: x.date, order: orderNum(x.order), bullets: [] })),
// Same order as the homepage Teaching & Mentoring list: the admin's `order` (1 = first), then newest.
].sort((a, b) => (a.order - b.order) || sortKey(b).localeCompare(sortKey(a)));
const researchRows = (about.experience || []).filter((e) => e && e.role && !expTeach(e));
const talks = serviceItems.filter((x) => str(x.category).toLowerCase() === "talk")
  .map((x) => ({ title: stripEmoji(x.description), role: stripEmoji(x.role), venue: roleOrg(x), period: fmtPeriod(x.period), date: x.date, url: safeUrl(x.link || x.url), order: orderNum(x.order) }))
  // The admin's `order` (set by dragging talks), then newest first, as on the homepage.
  .filter((t) => t.title).sort((a, b) => ((a.order - b.order) || 0) || sortKey(b).localeCompare(sortKey(a)));
// "Invited Talk (Guest Speaker)" -> "Guest Speaker"; plain "Invited Talk" adds nothing.
const talkRole = (t) => { const m = t.role.match(/^invited talk\s*\((.+)\)$/i); return m ? m[1] : /^invited talk$/i.test(t.role) ? "" : t.role; };
// Thesis of a degree row: the education row's own thesis fields, else the thesis publication
// for that degree level.
const thesisFor = (e) => {
  const deg = stripEmoji(e.degree);
  const lvl = /m\.?\s?sc|master/i.test(deg) ? /m\.?\s?sc|master/i : /ph\.?\s?d|doctor/i.test(deg) ? /ph\.?\s?d|doctor/i : null;
  const pub = (str(e.thesis_slug) && pubs.find((p) => p.slug === slugify(e.thesis_slug)))
    || (lvl && pubs.find((p) => p.type === "thesis" && lvl.test(`${p.dissertationName} ${p.inSupportOf}`)));
  if (pub) return { title: pub.title, url: `/publications/${pub.slug}/` };
  const t = stripEmoji(e.thesis || e.thesis_title);
  return t ? { title: t, url: safeUrl(e.thesis_url) } : null;
};
// "University of Saskatchewan, 2024 – Aug 2028 (expected)" for the PhD row when expected is set.
const eduPlace = (e) => {
  const exp = e === PHD_ROW ? EXPECTED : stripEmoji(e.expected);
  const p = placeFmt(e.place);
  if (!exp) return p;
  return /present|current/i.test(p) ? p.replace(/[-–]\s*(present|current)\b/i, `– ${exp} (expected)`).replace(/(\d)–\s/, "$1 – ") : `${p} (expected ${exp})`;
};

const nominations = highlights.filter((h) => h && isNom(h));
// Service rows other than talks, teaching and reviewing (University governance, organizing).
const serviceRows = serviceItems.filter((x) => !/^(talk|review|reviewing|supervision|mentoring|mentorship|teaching)$/i.test(str(x.category)))
  .map((x) => ({ role: stripEmoji(x.role), org: roleOrg(x), period: fmtPeriod(x.period), description: [stripEmoji(x.description), stripEmoji(x.details)].filter(Boolean).join(" "), url: safeUrl(x.link || x.url) }));
const reviewer = serviceItems.find((x) => /^(review|reviewing)$/i.test(str(x.category)) && str(x.venues));
// The venues may be [text](url) links: kept as safe markdown links in llms-full.txt, as links on /about/.
const reviewerLine = reviewer ? `${stripEmoji(reviewer.role) || "Reviewer"}: ${mdSafeLinks(stripEmoji(reviewer.venues))}${str(reviewer.period) ? ` (${fmtPeriod(reviewer.period)})` : ""}` : "";
const newsDate = (d) => { const m = str(d).match(/^(\d{4})-(\d{2})/); return m ? `${["Jan", "Feb", "Mar", "Apr", "May", "Jun", "Jul", "Aug", "Sep", "Oct", "Nov", "Dec"][+m[2] - 1]} ${m[1]}` : ""; };
const newsRows = [...IN_THE_NEWS.filter((n) => n.kind === "article").sort((a, b) => b.date.localeCompare(a.date)), ...IN_THE_NEWS.filter((n) => n.kind === "profile")];
// The profile photo next to the name on /about/: the same photo as the homepage hero (the uploaded
// photo with its resized copies, else the bundled headshot with its WebP copies <name>-200w.webp ...)
// and the same alt text. Same as aboutPhoto() in api/seo/lib/gen.php.
const ABOUT_PHOTO = (() => {
  const h = HEADSHOTS[0];
  if (!h) return "";
  let set = PHOTO_SET.srcset && PHOTO_SET.jpg === h.u ? PHOTO_SET.srcset : "", type = PHOTO_SET.type || "image/webp";
  if (!set && /^\/[^?#]*\.(jpe?g|png)$/i.test(h.u)) {
    const stem = h.u.replace(/\.[a-z]+$/i, "");
    set = [200, 240, 480].map((w) => `${stem}-${w}w.webp`).concat(`${stem}.webp`)
      .map((u) => [u, localImageSize(u)]).filter(([, z]) => z).map(([u, z]) => `${encPath(u)} ${z.w}w`).join(", ");
    type = "image/webp";
  }
  const img = `<img src="${esc(encPath(h.u))}" alt="${esc(PHOTO_ALT)}"${h.size ? ` width="${h.size.w}" height="${h.size.h}"` : ""} class="bio-photo" loading="eager" decoding="async" fetchpriority="high">`;
  return set ? `<picture><source srcset="${esc(set)}" sizes="(min-width: 768px) 160px, 112px" type="${type}">${img}</picture>` : img;
})();
{
  const paras = (about.paragraphs || []).map(stripEmoji).filter(Boolean);
  const edu = (about.education || []).filter((e) => e && e.degree);
  const lead = mergeRoles(leadership);
  const refs = headings?.references || {};
  const refNote = [stripEmoji(refs.subtitle), stripEmoji(refs.note)].filter(Boolean);
  const roleRow = (period, what) => `<li><span class="d">${esc(period)}</span><span>${what}</span></li>`;
  // A leadership role with its description and impact bullets (a list needs a block, not a span).
  const leadRow = (l) => {
    const what = `${esc(stripEmoji(l.role))}, ${safeUrl(l.link) ? `<a href="${esc(l.link)}">${esc(stripEmoji(l.organization))}</a>` : esc(stripEmoji(l.organization))}${str(l.place) ? `, ${esc(placeText(l.place))}` : ""}${str(l.description) ? `<br><span class="small">${inlineMd(stripEmoji(l.description))}</span>` : ""}`;
    const hl = (Array.isArray(l.highlights) ? l.highlights : []).filter((h) => typeof h === "string").map(stripEmoji).filter(Boolean);
    return hl.length ? `<li><span class="d">${esc(l.periods.join(", "))}</span><div>${what}<ul>${hl.map((h) => `<li>${inlineMd(h)}</li>`).join("")}</ul></div></li>` : roleRow(l.periods.join(", "), what);
  };
  const glance = GLANCE.length ? `<section class="glance" aria-labelledby="glance-h"><h2 id="glance-h">At a glance</h2>\n<ul class="plain">${GLANCE.map((g) => `<li>${inlineMd(g)}</li>`).join("")}</ul></section>` : "";
  const bio = paras.map((p) => `<p>${inlineMd(p)}</p>`);
  if (glance) bio.splice(Math.min(1, bio.length), 0, glance);
  const body = `${ABOUT_PHOTO ? ABOUT_PHOTO + "\n" : ""}<h1>${esc(NAME)}</h1>
<p class="meta nl">${nameLineHtml()}</p>
<p class="small">${PUBLISHED_AS ? `Published as ${esc(PUBLISHED_AS)} · ` : ""}<a href="https://orcid.org/${ORCID}">ORCID ${ORCID}</a></p>
${bio.join("\n")}
${galleryItems.length ? `<p><a href="/photos/">Photos</a></p>` : ""}
<h2>Research</h2>
${themeCardsHtml()}
<p><a href="/publications/">All publications</a>${faqItems.length ? ` · <a href="/faq/">Research FAQ</a>` : ""}</p>
${edu.length ? `<h2>Education</h2>\n<ul class="plain">${edu.map((e) => { const th = thesisFor(e); return `<li>${esc(stripEmoji(e.degree))}, ${esc(eduPlace(e))}${th ? `<br><span class="small">Thesis: ${th.url ? `<a href="${esc(th.url)}">${esc(th.title)}</a>` : esc(th.title)}</span>` : ""}</li>`; }).join("")}</ul>` : ""}
${teachRows.length ? `<h2>Teaching and mentoring</h2>\n<ul class="roles">${teachRows.map((t) => { const what = `${esc(t.role)}${t.org ? `, ${esc(t.org)}` : ""}${t.description || t.details ? `<br><span class="small">${esc([t.description, t.details].filter(Boolean).join(" "))}</span>` : ""}`; return t.bullets.length ? `<li><span class="d">${esc(t.period)}</span><div>${what}<ul>${t.bullets.map((h) => `<li>${inlineMd(h)}</li>`).join("")}</ul></div></li>` : roleRow(t.period, what); }).join("")}</ul>` : ""}
${researchRows.length ? `<h2>Research positions</h2>\n<ul class="plain">${researchRows.map((e) => `<li>${esc(stripEmoji(e.role))}, ${esc(placeFmt(e.place))}${expBullets(e).length ? `<ul>${expBullets(e).map((h) => `<li>${inlineMd(h)}</li>`).join("")}</ul>` : ""}</li>`).join("")}</ul>` : ""}
${talks.length ? `<h2>Invited talks</h2>\n<ul class="roles">${talks.map((t) => roleRow(t.period, `${t.url ? `<a href="${esc(t.url)}">${esc(t.title)}</a>` : esc(t.title)}${t.venue ? `, ${esc(t.venue)}` : ""}${talkRole(t) ? ` <span class="small">(${esc(talkRole(t))})</span>` : ""}`)).join("")}</ul>` : ""}
${lead.length ? `<h2>Leadership</h2>\n<ul class="roles">${lead.map(leadRow).join("")}</ul>\n<p><a href="/leadership/">Leadership outcomes and committee seats</a></p>` : ""}
${awards.length ? `<h2>Awards</h2>\n<ul class="plain">${awards.map((a) => `<li>${esc(a)}</li>`).join("")}</ul>` : ""}
${serviceRows.length || reviewerLine ? `<h2>Service</h2>\n<ul class="roles">${serviceRows.map((r) => roleRow(r.period, `${r.url ? `<a href="${esc(r.url)}">${esc(r.role)}</a>` : esc(r.role)}${r.org ? `, ${esc(r.org)}` : ""}${r.description ? `<br><span class="small">${inlineMd(r.description)}</span>` : ""}`)).join("")}${reviewerLine ? roleRow(fmtPeriod(reviewer.period), `${esc(stripEmoji(reviewer.role) || "Reviewer")}: ${inlineMd(stripEmoji(reviewer.venues))}`) : ""}</ul>` : ""}
${nominations.length ? `<h2>Nominations</h2>\n<ul class="plain">${nominations.map((n) => `<li>${esc(stripEmoji(n.description) || stripEmoji(n.title))}${str(n.organization) ? ` <span class="small">(${esc(stripEmoji(n.organization))})</span>` : ""}</li>`).join("")}</ul>` : ""}
${newsRows.length ? `<h2>In the news</h2>\n<ul class="roles">${newsRows.map((n) => roleRow(n.kind === "profile" ? "Profile" : newsDate(n.date), `<a href="${esc(n.url)}">${esc(n.title)}</a>${n.publisher ? `, ${esc(n.publisher)}` : ""}`)).join("")}</ul>` : ""}
${refNote.length ? `<h2>${esc(stripEmoji(refs.title) || "References")}</h2>\n${refNote.map((r) => `<p>${inlineMd(r)}</p>`).join("\n")}` : ""}
<h2>Profiles and contact</h2>
<ul class="plain"><li>Email: ${emLink("Email me")}</li>${IDS.map((i) => `<li>${esc(i.propertyID)}: ${i.url ? `<a href="${esc(i.url)}">${esc(i.value)}</a>` : esc(i.value)}</li>`).join("")}</ul>`;
  write("about/index.html", page({
    title: seoPage("about", "title") || `About ${NAME}: Biography, Education, Awards`, canonical: `${SITE}/about/`, ogType: "profile",
    ogTitle: seoPage("about", "ogTitle") || `About ${NAME} | PhD Researcher, University of Saskatchewan`,
    description: metaDesc(seoPage("about", "description") || `Biography of ${NAME}${ALT_NAMES[0] ? ` (${ALT_NAMES[0]})` : ""}, PhD researcher at the University of Saskatchewan: education, teaching, leadership, awards and news coverage.`),
    crumbs: `<p class="crumbs"><a href="/">Home</a> / ${esc(htitle("aboutPage", "About"))}</p>\n`, body, active: "about",
    jsonld: {
      "@context": "https://schema.org",
      "@graph": [
        { "@type": "AboutPage", "@id": `${SITE}/about/#page`, url: `${SITE}/about/`, name: `About ${NAME}`, isPartOf: { "@id": WEBSITE_ID }, mainEntity: { "@id": PERSON_ID }, about: { "@id": PERSON_ID } },
        websiteNode, { ...personNode(true), mainEntityOfPage: undefined }, breadcrumbLd([["Home", `${SITE}/`], [htitle("aboutPage", "About"), `${SITE}/about/`]]),
      ],
    },
  }));
}

// ---------------------------------------------------------------- photos
// gallery.json -> /photos/. Captions and alt text come from the admin (title, description,
// altText); `featuresOwner` (true/false) says whether he is in the photo. When it is not set,
// a photo counts as his when its alt text, title or description names him.
const MONTHS = ["Jan", "Feb", "Mar", "Apr", "May", "Jun", "Jul", "Aug", "Sep", "Oct", "Nov", "Dec"];
const showDate = (d) => { const m = str(d).match(/^(\d{4})-(\d{2})/); return m ? `${MONTHS[+m[2] - 1] || ""} ${m[1]}`.trim() : str(d); };
const GALLERY_SIZES = "(min-width: 960px) 286px, (min-width: 884px) calc((100vw - 104px) / 3), (min-width: 640px) calc((100vw - 84px) / 2), (min-width: 580px) calc((100vw - 60px) / 2), calc(100vw - 40px)";
const photos = galleryItems.map((g) => {
  const src = safeUrl(g.image);
  if (!src) return null;
  const title = stripEmoji(g.title), desc = stripEmoji(g.description), altText = stripEmoji(g.altText);
  const owner = typeof g.featuresOwner === "boolean" ? g.featuresOwner : /palash/i.test([g.altText, g.title, g.description].join(" "));
  const alt = altText || [title, desc].filter(Boolean).join(". ") || (owner ? `Photo of ${NAME}` : "Photo");
  const caption = owner && !/palash/i.test(alt) ? `${NAME}: ${alt}` : alt;
  // Visible caption: the admin's caption, else the alt text (third person, names him), else the
  // description. Older descriptions are first person ("my final address"), so they come last.
  const visible = stripEmoji(g.caption) || altText || desc;
  return { src, url: encPath(src), size: localImageSize(src), title, desc, alt, caption, visible, owner, date: str(g.date), credit: stripEmoji(g.creditText || g.credit) };
}).filter(Boolean);
for (const ph of photos) if (!ph.size) console.warn(`  [seo] warn: photo ${ph.src} is not in the build (or unreadable); no width/height on /photos/`);
if (photos.length) {
  // Smaller WebP copies made by `npm run images` (scripts/image-variants.mjs), when present: the
  // browser picks the one closest to the shown size (one column on phones, up to three of
  // about 286px on wide screens). The link still opens the original file.
  const variantSet = (src) => {
    if (!src.startsWith("/images/")) return "";
    const rel = safeDecode(src.split(/[?#]/)[0]);
    const ws = [...VARIANT_WIDTHS, ...(localImageSize(src) ? [localImageSize(src).w] : [])].filter((w, k, a) => a.indexOf(w) === k).sort((a, b) => a - b);
    // Each URL carries ?v=<content hash>: images are cached for a year (.htaccess), so a copy
    // regenerated under the same name still reaches returning visitors after the next build.
    return ws.filter((w) => existsSync(path.join(ROOT, "public", variantPath(rel, w))))
      .map((w) => `${variantPath(rel, w)}?v=${createHash("sha256").update(readFileSync(path.join(ROOT, "public", variantPath(rel, w)))).digest("hex").slice(0, 10)} ${w}w`).join(", ");
  };
  const fig = (ph, i) => {
    const img = `<img src="${esc(ph.url)}" alt="${esc(ph.alt)}"${ph.size ? ` width="${ph.size.w}" height="${ph.size.h}"` : ` class="noar"`} loading="${i === 0 ? "eager" : "lazy"}"${i === 0 ? ` fetchpriority="high"` : ""} decoding="async">`;
    const set = variantSet(ph.src);
    return `<figure>
<a class="ph" href="${esc(ph.url)}">${set ? `<picture><source type="image/webp" srcset="${esc(set)}" sizes="${GALLERY_SIZES}">${img}</picture>` : img}</a>
<figcaption>${ph.title ? `<strong>${esc(ph.title)}</strong>` : ""}${ph.visible ? `${esc(ph.visible)}` : ""}${((meta) => (meta.length ? `<span class="small">${meta.join(" · ")}</span>` : ""))([ph.owner && !/palash/i.test(ph.title + " " + ph.visible) && `Pictured: ${NAME}`, esc(showDate(ph.date)), ph.credit && `Photo: ${esc(ph.credit)}`].filter(Boolean))}</figcaption>
</figure>`;
  };
  const PH_T = htitle("photos", "Photos");
  const body = `<h1>${esc(PH_T)}</h1>
<p>${hsub("photos") ? inlineMd(hsub("photos")) : `Photos of ${esc(NAME)} at university events and on ${PRON[1]} travels.`}</p>
<div class="gallery wide">
${photos.map(fig).join("\n")}
</div>`;
  write("photos/index.html", page({
    title: seoPage("photos", "title") || `${PH_T} | ${NAME}`, canonical: `${SITE}/photos/`, wide: true, ogTitle: seoPage("photos", "ogTitle"),
    description: metaDesc(seoPage("photos", "description") || `Photos of ${NAME}, PhD researcher at the University of Saskatchewan: ${photos.filter((p) => p.owner).map((p) => p.title).filter(Boolean).join(", ")}.`),
    crumbs: `<p class="crumbs"><a href="/">Home</a> / ${esc(PH_T)}</p>\n`, body,
    jsonld: {
      "@context": "https://schema.org",
      "@graph": [
        { "@type": "ImageGallery", "@id": `${SITE}/photos/#gallery`, url: `${SITE}/photos/`, name: `Photos of ${NAME}`, inLanguage: "en",
          isPartOf: { "@id": WEBSITE_ID }, about: { "@id": PERSON_ID },
          associatedMedia: photos.map((ph) => imageObject(ph.src, ph.size, {
            name: ph.title || undefined, caption: ph.caption, description: ph.desc || undefined,
            ...(ph.owner ? { about: { "@id": PERSON_ID } } : {}),
            ...photoRights(ph.credit),
            ...(isoStamp(ph.date) ? { dateCreated: isoStamp(ph.date) } : {}),
          })) },
        // The medium Person node with every photo of the owner (still one image list).
        websiteNode, { ...personNode(false), image: PERSON_IMAGES.length ? PERSON_IMAGES : [IMAGE_FALLBACK] }, breadcrumbLd([["Home", `${SITE}/`], [PH_T, `${SITE}/photos/`]]),
      ],
    },
  }));
}

// ---------------------------------------------------------------- leadership
// /leadership/: every leadership role with all its outcomes (highlights) and the committee seats held
// in it (service items whose `under` is the role's id), then the other committee and organizing work.
// The homepage shows each role with its first outcomes and links here (#anchor). Same as
// leadershipOut() in api/seo/lib/gen.php; leadAnchor() as in src/App.tsx.
const leadAnchor = (l) => (str(l.id) ? slugify(l.id) : slugify(`${stripEmoji(l.role)} ${stripEmoji(l.organization)}`));
const LEAD_ROLES = mergeRoles(leadership);
if (LEAD_ROLES.length) {
  const LP_T = htitle("leadershipPage", "Leadership and service");
  const gov = serviceItems.filter((x) => /^(governance|organizing)$/i.test(str(x.category)));
  const ids = new Set(LEAD_ROLES.map((l) => str(l.id)).filter(Boolean));
  const seatsOf = (l) => (str(l.id) ? gov.filter((x) => str(x.under) === str(l.id)) : []);
  const other = gov.filter((x) => !ids.has(str(x.under)));
  const section = (l) => {
    const periods = l.periods.join(", ");
    const org = safeUrl(l.link) ? `<a href="${esc(l.link)}">${esc(stripEmoji(l.organization))}</a>` : esc(stripEmoji(l.organization));
    const hl = (Array.isArray(l.highlights) ? l.highlights : []).filter((h) => typeof h === "string").map(stripEmoji).filter(Boolean);
    const seats = seatsOf(l);
    return `<section id="${esc(leadAnchor(l))}">
<h2>${esc(stripEmoji(l.role))}, ${org}</h2>
${periods ? `<p class="meta">${esc(periods)}</p>\n` : ""}${str(l.description) ? `<p>${inlineMd(stripEmoji(l.description))}</p>\n` : ""}${hl.length ? `<h3>Outcomes</h3>\n<ul>${hl.map((h) => `<li>${inlineMd(h)}</li>`).join("")}</ul>\n` : ""}${seats.length ? `<h3>Committee seats</h3>\n<ul>${seats.map((x) => `<li>${esc(stripEmoji(x.role))}${fmtPeriod(x.period) && fmtPeriod(x.period) !== periods ? `, ${esc(fmtPeriod(x.period))}` : ""}</li>`).join("")}</ul>\n` : ""}</section>`;
  };
  const otherRow = (x) => `<li><span class="d">${esc(fmtPeriod(x.period))}</span><span>${safeUrl(x.link || x.url) ? `<a href="${esc(x.link || x.url)}">${esc(stripEmoji(x.role))}</a>` : esc(stripEmoji(x.role))}${roleOrg(x) ? `, ${esc(roleOrg(x))}` : ""}${str(x.description) ? `<br><span class="small">${inlineMd(stripEmoji(x.description))}</span>` : ""}</span></li>`;
  const body = `<h1>${esc(LP_T)}</h1>
${hsub("leadershipPage") ? `<p>${inlineMd(hsub("leadershipPage"))}</p>\n` : ""}${LEAD_ROLES.map(section).join("\n")}
${other.length ? `<h2>Other committee and organizing work</h2>\n<ul class="roles">${other.map(otherRow).join("")}</ul>\n` : ""}<p><a href="/about/">About ${esc(NAME)}</a></p>`;
  write("leadership/index.html", page({
    title: seoPage("leadership", "title") || `${LP_T} | ${NAME}`, canonical: `${SITE}/leadership/`, ogTitle: seoPage("leadership", "ogTitle"),
    description: metaDesc(seoPage("leadership", "description") || `${LP_T} of ${NAME}: ${LEAD_ROLES.map((l) => `${stripEmoji(l.role)}, ${stripEmoji(l.organization)}`).join("; ")}.`),
    crumbs: `<p class="crumbs"><a href="/">Home</a> / ${esc(LP_T)}</p>\n`, body,
    jsonld: {
      "@context": "https://schema.org",
      "@graph": [
        // WebPage, not ProfilePage: the homepage is the one profile page of the person.
        { "@type": "WebPage", "@id": `${SITE}/leadership/#webpage`, url: `${SITE}/leadership/`, name: `${LP_T} | ${NAME}`, inLanguage: "en",
          isPartOf: { "@id": WEBSITE_ID }, about: { "@id": PERSON_ID }, mainEntity: { "@id": PERSON_ID } },
        websiteNode, breadcrumbLd([["Home", `${SITE}/`], [LP_T, `${SITE}/leadership/`]]),
      ],
    },
  }));
}

// ---------------------------------------------------------------- privacy
// /privacy/: what the site collects. The built-in text below (same in cpanel-backend/api/seo/lib/gen.php)
// is used unless the owner saved their own (admin: Other pages -> Privacy page, settings.privacyText).
// Blocks are separated by a blank line: "## Heading", a list ("- " on every line), or a paragraph.
// {email}, {name} and {year} are filled in.
{
  const PR_T = htitle("privacy", "Privacy");
  const own = str(settings.privacyText);
  const text = fillTokens(own || PRIVACY_DEFAULT);
  const updated = PRIVACY_UPDATED;
  const blocks = text.replace(/\r\n?/g, "\n").split(/\n\s*\n/).map((b) => b.trim()).filter(Boolean).map((b) => {
    if (/^##\s+/.test(b) && !b.includes("\n")) return `<h2>${esc(b.replace(/^##\s+/, ""))}</h2>`;
    const lines = b.split("\n").map((l) => l.trim());
    if (lines.every((l) => /^- /.test(l))) return `<ul>${lines.map((l) => `<li>${inlineMd(l.slice(2))}</li>`).join("")}</ul>`;
    return `<p>${inlineMd(lines.join(" "))}</p>`;
  });
  const body = `<h1>${esc(PR_T)}</h1>
${hsub("privacy") ? `<p>${inlineMd(hsub("privacy"))}</p>\n` : ""}${emFill(blocks.join("\n"))}
<h2 id="photos">Using photos from this site</h2>
<p>The photos on this site are © ${esc(NAME)}. All rights reserved. Please ask before you reuse any of them, including the portrait on the homepage. You can ask through the contact details on the <a href="/#contact">homepage</a>.</p>
<p class="small">Last updated: ${esc(updated)}</p>`;
  write("privacy/index.html", page({
    title: seoPage("privacy", "title") || `${PR_T} | ${NAME}`, canonical: `${SITE}/privacy/`, ogTitle: seoPage("privacy", "ogTitle"),
    description: metaDesc(seoPage("privacy", "description") || `What ${NAME}'s website collects about visitors, and how to ask about your data.`),
    crumbs: `<p class="crumbs"><a href="/">Home</a> / ${esc(PR_T)}</p>\n`, body,
    jsonld: {
      "@context": "https://schema.org",
      "@graph": [
        { "@type": "WebPage", "@id": `${SITE}/privacy/#webpage`, url: `${SITE}/privacy/`, name: `${PR_T} | ${NAME}`, inLanguage: "en", dateModified: isoStamp(updated),
          isPartOf: { "@id": WEBSITE_ID }, about: { "@id": WEBSITE_ID } },
        websiteNode, breadcrumbLd([["Home", `${SITE}/`], [PR_T, `${SITE}/privacy/`]]),
      ],
    },
  }));
}

// ---------------------------------------------------------------- blog feed
// /blog/feed.xml (Atom), linked from every page head. Always written (an empty feed while there are
// no posts), so the link never breaks. Same output as feedOut() in api/seo/lib/gen.php.
{
  const atomDay = (d) => (isoDay(d) ? `${isoDay(d)}T00:00:00Z` : "");
  const entry = (b) => {
    const url = `${SITE}/blog/${encodeURIComponent(str(b.slug) || slugify(b.title))}/`;
    const pub = atomDay(b.date), upd = atomDay(blogLastmod(b)) || pub || `${PRIVACY_DATE}T00:00:00Z`;
    return `  <entry>
    <title>${esc(stripEmoji(b.title))}</title>
    <link rel="alternate" type="text/html" href="${esc(url)}"/>
    <id>${esc(url)}</id>
${pub ? `    <published>${pub}</published>\n` : ""}    <updated>${upd}</updated>
${str(b.summary) ? `    <summary>${esc(stripEmoji(b.summary))}</summary>\n` : ""}  </entry>`;
  };
  const updated = atomDay(newest(blogPosts.map(blogLastmod))) || `${PRIVACY_DATE}T00:00:00Z`;
  write("blog/feed.xml", `<?xml version="1.0" encoding="utf-8"?>
<feed xmlns="http://www.w3.org/2005/Atom" xml:lang="en">
  <title>${esc(BLOG_FEED_TITLE)}</title>
  <link rel="alternate" type="text/html" href="${SITE}/blog/"/>
  <link rel="self" type="application/atom+xml" href="${SITE}/blog/feed.xml"/>
  <id>${SITE}/blog/</id>
  <updated>${updated}</updated>
  <author><name>${esc(NAME)}</name><uri>${SITE}/</uri></author>
${blogPosts.map(entry).join("\n")}${blogPosts.length ? "\n" : ""}</feed>
`);
}

// ---------------------------------------------------------------- blog (fallback)
// prerender.mjs snapshots the React blog (index with its empty state, and each published post).
// If that did not happen, write a plain blog index here so /blog/ is never a broken route.
if (!existsSync(path.join(DIST, "blog", "index.html"))) {
  const bh = headings?.blog || {};
  const postSlug = (b) => str(b.slug) || slugify(b.title);
  const body = `<h1>${esc(stripEmoji(bh.title) || "Blog")}</h1>
${stripEmoji(bh.subtitle) ? `<p class="meta">${inlineMd(stripEmoji(bh.subtitle))}</p>` : ""}
${blogPosts.length ? blogPosts.map((b) => `<article class="post"><p class="small">${esc(showDate(b.date))}</p><h2><a href="/blog/${esc(encodeURIComponent(postSlug(b)))}/">${esc(stripEmoji(b.title))}</a></h2>${str(b.summary) ? `<p>${esc(stripEmoji(b.summary))}</p>` : ""}</article>`).join("\n")
    : `<p class="empty">${esc(stripEmoji(bh.emptyTitle) || "Posts coming soon")}.</p>`}`;
  write("blog/index.html", page({
    title: seoPage("blog", "title") || `${stripEmoji(bh.title) || "Blog"} | ${NAME}`, canonical: `${SITE}/blog/`, active: "blog",
    robots: blogPosts.length ? "" : "noindex, follow",
    description: metaDesc(seoPage("blog", "description") || [plainFromMd(stripEmoji(bh.subtitle)), `Posts by ${NAME}, PhD researcher in Computer Science at the University of Saskatchewan.`].filter(Boolean).join(" ")),
    crumbs: `<p class="crumbs"><a href="/">Home</a> / Blog</p>\n`, body,
    jsonld: { "@context": "https://schema.org", "@graph": [websiteNode, personNode(false), breadcrumbLd([["Home", `${SITE}/`], ["Blog", `${SITE}/blog/`]])] },
  }));
  console.warn("  [seo] warn: no prerendered /blog/ found; wrote the static fallback blog index");
}

// ---------------------------------------------------------------- maintenance page
// Served by .htaccess with HTTP 503 + Retry-After while /.maintenance exists (SPEC-round2 §7).
// Self-contained (inline CSS; only /fonts/ and the favicon, which stay reachable). The admin
// replaces only the text between the marker comments (HTML-escaped) when it turns maintenance on.
{
  const scholar = profileByKind("scholar") || { k: "scholar", label: "Google Scholar", url: "https://scholar.google.com/citations?user=Vy_sw5UAAAAJ" };
  const orcid = profileByKind("orcid") || { k: "orcid", label: "ORCID", url: `https://orcid.org/${ORCID}` };
  write("maintenance.html", `<!doctype html>
<html lang="en">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title>${esc(stripEmoji(isObj(settings.maintenance) ? settings.maintenance.title : "") || "Back soon")} | ${esc(NAME)}</title>
<meta name="robots" content="noindex">
<meta name="description" content="The website of ${esc(NAME)} is undergoing maintenance.">
<link rel="icon" href="/favicon.svg" type="image/svg+xml">
<link rel="icon" href="/favicon.ico" sizes="32x32">
<script>${THEME_JS}</script>
<style>${CSS}
.maint{min-height:100vh;display:flex;flex-direction:column;justify-content:center;padding-top:48px;padding-bottom:48px}
.maint .until:empty{display:none}
.maint ul.prof a{color:var(--muted);display:inline-flex;align-items:center;gap:6px;min-height:40px}
.maint ul.prof a:hover{color:var(--accent)}</style>
</head>
<body>
<main id="main" class="wrap maint">
<h1>${esc(NAME)}</h1>
<p class="meta nl">${nameLineHtml()}</p>
<p><!--MAINT-MESSAGE-->The site is undergoing maintenance. It will be back soon.<!--/MAINT-MESSAGE--></p>
<p class="small until"><!--MAINT-UNTIL--><!--/MAINT-UNTIL--></p>
<ul class="prof" aria-label="Contact and profiles"><li>${emLink("Email", icon("email"))}</li><li>${profileLink(scholar)}</li><li>${profileLink(orcid)}</li></ul>
</main>
<script>${EM_JS}</script>
</body>
</html>
`);
}

// ---------------------------------------------------------------- 404
// Texts: admin Sections & Headings -> Page not found (headings.notFound).
const NF = isObj(headings?.notFound) ? headings.notFound : {};
const NF_T = stripEmoji(NF.title) || "Page not found";
write("404.html", page({
  title: `${NF_T} | ${NAME}`, description: stripEmoji(NF.description) || "This page does not exist.", canonical: "", beacon: false, fonts: [500],
  body: `<h1>${esc(NF_T)}</h1>
<p>${stripEmoji(NF.text) ? emFill(inlineMd(fillTokens(stripEmoji(NF.text)))) : "There is no page at this address. It may have moved."}</p>
<ul class="plain"><li><a href="/">Home</a></li>${FOOTER_PAGES.map(([l, u]) => `<li><a href="${u}">${esc(l)}</a></li>`).join("")}</ul>`,
}));

// ---------------------------------------------------------------- tools & benchmarks
// Only software.json items that are themselves the subject of a published paper (a tool,
// benchmark or dataset paper; SPEC-round3 §8). Code and replication packages of other papers
// stay on their paper entries.
const shortName = (p) => { const c = p.title.split(":")[0].trim(); return c.length <= 40 && c !== p.title ? c : p.title; };
const SW_KIND = { tool: "tool", dataset: "dataset", benchmark: "benchmark" };
// Description cut at a sentence end when it is long (never mid-word with "…").
const swDesc = (d) => {
  const t = stripEmoji(d).replace(/\s+/g, " ").trim();
  if (t.length <= 320) return t.replace(/[.\s]+$/, "");
  const cut = t.slice(0, 320), end = cut.lastIndexOf(". ");
  return (end > 80 ? cut.slice(0, end) : clip(t, 320)).replace(/[.\s]+$/, "");
};
const software = softwareItems.map((s) => {
  const paper = pubs.find((p) => p.slug === slugify(s.paper_slug));
  const kind = SW_KIND[str(s.publication_kind).toLowerCase()] || SW_KIND[str(s.kind).toLowerCase()] || "tool";
  const links = [];
  const add = (label, u) => { u = safeUrl(u); if (u && !links.some((l) => l[1] === u)) links.push([label, u]); };
  // Same order and labels as the Tools & Benchmarks rows in src/App.tsx and api/seo/lib/gen.php:
  // Live tool (a hosted tool; a GitHub address counts as Code), Dataset, Code, Replication package.
  const gh = /^https?:\/\/(www\.)?github\.com\//i.test(str(s.url));
  add(gh ? "Code" : kind === "tool" ? "Live tool" : "Dataset", s.url);
  add("Dataset", s.dataset_url);
  add("Dataset", paper && paper.dataset);
  add(/^https?:\/\/(www\.)?pypi\.org\//i.test(str(s.code_url)) ? "Python package" : "Code", s.code_url);
  add("Replication package", s.artifact_url);
  add("Replication package", paper && paper.artifact);
  return { name: stripEmoji(s.name), kind, desc: swDesc(s.description), paper, links };
}).filter((s) => s.links.length);
const TOOLS_HEADING = TOOLS_LABEL;

// ---------------------------------------------------------------- llms.txt / llms-full.txt
const intro = `> ${NAME} (${LLMS_AS ? `published as ${LLMS_AS}; ` : ""}ORCID ${ORCID}) is a ${PERSON_DESC}`;
const eqPapers = pubs.filter((p) => p.authors.some((a) => isOwner(a) && isEqual(p, a)));
const prose = [
  LABS_LINE,
  eqPapers.length ? `${PRON[0]} ${PRON[2]} co-first author (equal contribution) of ${eqPapers.map((p) => `${shortName(p)} (${p.venueShort}; with ${p.authors.filter((a) => isEqual(p, a) && !isOwner(a)).join(" and ")})`).join(" and of ")}.` : "",
  DISAMBIGUATION,
  // The official photo, so a tool that reads only this file can match the name to a face.
  `Photo: ${HEADSHOTS[0] ? abs(encPath(HEADSHOTS[0].u)) : IMAGE}`,
  `Each paper below has an HTML page with the abstract and BibTeX and a Markdown version (linked here). Contact: ${SITE}/#contact.`,
].filter(Boolean).join("\n\n");
const paperLine = (p) => `- [${p.title}](${SITE}/publications/${p.slug}.md): ${acceptedPrefix(p)}${p.venueShort}${p.type === "doctoral_symposium" && !/doctoral/i.test(p.venueShort) ? " (Doctoral Symposium)" : ""}.${p.award ? ` ${p.award}.` : ""}${eqSentence(p) ? ` ${eqSentence(p)}` : ""}${((c) => (c ? ` ${c}` : ""))(clip(p.problem || p.description || firstSentence(p.abstract), 240))}${p.doi ? ` DOI ${p.doi}.` : ""}${p.arxiv ? ` arXiv ${p.arxiv}.` : ""}${p.handle ? ` Handle ${p.handle}.` : ""}`.replace(/\s+$/, "");
// Papers grouped by the two umbrella areas, AI for Software Engineering (AI4SE) and Software
// Engineering for AI (SE4AI); a paper in both is listed under both. Papers in neither go under
// their first area. Without any tags (an older database copy) the research themes are used.
let paperSections;
if (pubs.some((p) => p.tags.length)) {
  const groups = [];
  for (const u of UMBRELLA_TAGS) {
    const ps = pubs.filter((p) => p.tags.includes(u));
    if (ps.length) groups.push([tagLong(u), ps]);
  }
  const rest = pubs.filter((p) => !p.tags.some((t) => UMBRELLA_TAGS.includes(t)));
  for (const p of rest) {
    const h = p.tags.length ? tagLong(p.tags[0]) : "Other work";
    const g = groups.find((x) => x[0] === h);
    if (g) g[1].push(p); else groups.push([h, [p]]);
  }
  paperSections = groups.map(([h, ps]) => `## Papers: ${h}\n\n${ps.map(paperLine).join("\n")}`);
} else {
  const listed = new Set();
  paperSections = themesUsed.map((t) => {
    const ps = t.papers.filter((p) => !listed.has(p.slug));
    ps.forEach((p) => listed.add(p.slug));
    return ps.length ? `## Papers: ${t.name}\n\n${ps.map(paperLine).join("\n")}` : "";
  }).filter(Boolean);
  const rest = pubs.filter((p) => !listed.has(p.slug));
  if (rest.length) paperSections.push(`## Papers: other\n\n${rest.map(paperLine).join("\n")}`);
}
// Index of the broad SE areas and of the AI/ML topics (SPEC-round3 §20-21), so area- and
// ML-phrased queries find the papers. Each paper appears in full once, above.
const refLine = (ps) => ps.map((p) => `[${shortName(p)}](${SITE}/publications/${p.slug}.md) (${p.venueShort})`).join("; ");
const seIndex = AREA_TAGS.map((t) => [tagLong(t), pubs.filter((p) => p.tags.some((x) => x.toLowerCase() === t.toLowerCase()))]).filter(([, ps]) => ps.length);
const mlIndex = mlUsed.map((a) => [mlLong(a.tag), a.papers]);
if (seIndex.length) paperSections.push(`## Research areas (software engineering)\n\n${seIndex.map(([h, ps]) => `- ${h}: ${refLine(ps)}`).join("\n")}`);
if (mlIndex.length) paperSections.push(`## AI/ML research\n\nThe same papers grouped by machine-learning topic.\n\n${mlIndex.map(([h, ps]) => `- ${h}: ${refLine(ps)}`).join("\n")}`);
const swLine = (s) => `- [${s.name}](${s.links[0][1]}): ${s.desc ? s.desc + ". " : ""}${s.paper ? `${s.kind === "tool" ? "Tool" : s.kind === "benchmark" ? "Benchmark" : "Dataset"} paper: ${s.paper.venueShort} (${s.paper.url}).` : "Open-source tool."}${s.links.slice(1).map(([l, u]) => ` ${l}: ${u}.`).join("")}`;
const awardLines = awards.map((a) => `- ${a}`).join("\n");
const teachLine = (t) => { const d = [t.description, t.details].filter(Boolean).join(" "); return `- ${t.role}${t.org ? `, ${t.org}` : ""}${t.period ? ` (${t.period})` : ""}${d ? `: ${d.replace(/[.\s]+$/, "")}.` : "."}${(t.bullets || []).map((h) => `\n  - ${mdSafeLinks(h)}`).join("")}`; };
const talkLine = (t) => `- ${t.period ? `${t.period}: ` : ""}"${t.title}"${t.venue ? `, ${t.venue}` : ""}${talkRole(t) ? ` (${talkRole(t)})` : ""}.${t.url ? ` ${t.url}` : ""}`;

// Admin-editable profiles (socials.json, non-hidden) not already covered by the scholarly IDs.
const LLMS_PROFILES = profileLinks.filter((p) => !["scholar", "orcid", "dblp"].includes(p.k) && !IDS.some((i) => i.url === p.url));
const blogLine = (b) => `- [${stripEmoji(b.title)}](${SITE}/blog/${encodeURIComponent(str(b.slug) || slugify(b.title))}/)${isoDay(b.date) ? ` (${isoDay(b.date)})` : ""}${str(b.summary) ? `: ${clip(stripEmoji(b.summary), 240)}` : ""}`;
// llms.txt starts with what an answer engine needs first: the date, the owner's key facts (about.json
// glance) and the selected papers (newest first; the newest five when none is marked), then the
// papers by topic.
const isSelected = (p) => p.raw.selected === true || /^(true|yes|1)$/i.test(str(p.raw.selected));
const SELECTED = pubs.some(isSelected) ? pubs.filter(isSelected) : pubs.slice(0, 5);
const llmsTop = [
  ...(GLANCE.length ? [`## Key facts\n\n${GLANCE.map((g) => `- ${plainFromMd(g)}`).join("\n")}`] : []),
  ...(SELECTED.length ? [`## Selected papers (newest first)\n\n${SELECTED.map(paperLine).join("\n")}`] : []),
];
const llms = `# ${NAME}

${intro}

${HOME_LASTMOD ? `Last updated: ${HOME_LASTMOD}\n\n` : ""}${prose}

${[...llmsTop, ...paperSections].join("\n\n")}
${software.length ? `\n## ${TOOLS_HEADING}\n\n${software.map(swLine).join("\n")}\n` : ""}${awards.length ? `\n## Awards\n\n${awardLines}\n` : ""}${teachRows.length ? `\n## Teaching and mentoring\n\n${teachRows.map(teachLine).join("\n")}\n` : ""}${talks.length ? `\n## Invited talks\n\n${talks.map(talkLine).join("\n")}\n` : ""}${blogPosts.length ? `\n## Blog\n\n${blogPosts.map(blogLine).join("\n")}\n` : ""}${faqItems.length ? `\n## Research questions\n\n- [Questions this research addresses](${SITE}/faq.md): ${faqItems.map((f) => f.q).join(" ")}\n` : ""}
## Profiles

${IDS.map((i) => (i.url ? `- [${i.propertyID}](${i.url}): ${i.value}` : `- ${i.propertyID}: ${i.value}`)).join("\n")}
${LLMS_PROFILES.map((p) => `- [${p.label}](${p.url})`).join("\n")}

## Optional

- [Full text of paper summaries, abstracts and BibTeX](${SITE}/llms-full.txt)
- [Publication list](${SITE}/publications.md)
- [About page](${SITE}/about/)
${photos.length ? `- [Photos](${SITE}/photos/)\n` : ""}${documents.map((d) => `- [${d.label}](${abs(d.url)})\n`).join("")}`;
write("llms.txt", llms);

const bio = (about.paragraphs || []).map((s) => plainFromMd(stripEmoji(s))).filter(Boolean).join("\n\n");
const eduLines = EDU.map((e) => { const th = thesisFor(e); return `- ${stripEmoji(e.degree)}, ${eduPlace(e)}${th ? `. Thesis: "${th.title}"${th.url ? ` (${abs(th.url)})` : ""}` : ""}.`; }).join("\n");
const llmsFull = `# ${NAME}

${intro}

${prose}
${bio ? `\n## Biography\n\n${bio}\n` : ""}${EDU.length ? `\n## Education\n\n${eduLines}\n` : ""}
## Publications

${pubs.map((p) => paperMd(p, bibtexFor(p), 3)).join("\n")}
${software.length ? `\n## ${TOOLS_HEADING}\n\n${software.map((s) => `- ${s.name}: ${s.desc ? s.desc + ". " : ""}${s.paper ? `${s.kind === "tool" ? "Tool" : s.kind === "benchmark" ? "Benchmark" : "Dataset"} paper: ${s.paper.title}, ${s.paper.venueShort} (${s.paper.url}).` : "Open-source tool."} Links: ${s.links.map(([l, u]) => `${l} ${u}`).join("; ")}.`).join("\n")}\n` : ""}${awards.length ? `\n## Awards\n\n${awardLines}\n` : ""}${teachRows.length ? `\n## Teaching and mentoring\n\n${teachRows.map(teachLine).join("\n")}\n` : ""}${talks.length ? `\n## Invited talks\n\n${talks.map(talkLine).join("\n")}\n` : ""}${researchRows.length ? `\n## Research and professional positions\n\n${researchRows.map((e) => `- ${stripEmoji(e.role)}, ${placeFmt(e.place)}${str(e.description) ? `: ${stripEmoji(e.description).replace(/[.\s]+$/, "")}.` : "."}${expBullets(e).map((h) => `\n  - ${mdSafeLinks(h)}`).join("")}`).join("\n")}\n` : ""}${leadership.length || serviceRows.length || reviewerLine ? `\n## Leadership and service\n\n${[
  ...mergeRoles(leadership).map((l) => `- ${stripEmoji(l.role)}, ${stripEmoji(l.organization)}${str(l.place) ? `, ${placeText(l.place)}` : ""}${l.periods.length ? ` (${l.periods.join(", ")})` : ""}${str(l.description) ? `: ${stripEmoji(l.description).replace(/[.\s]+$/, "")}.` : "."}${(Array.isArray(l.highlights) ? l.highlights : []).map((h) => `\n  - ${stripEmoji(h)}`).join("")}`),
  ...serviceRows.map((r) => `- ${r.url ? `[${r.role}](${abs(r.url)})` : r.role}${r.org ? `, ${r.org}` : ""}${r.period ? ` (${r.period})` : ""}${r.description ? `: ${mdSafeLinks(r.description).replace(/[.\s]+$/, "")}.` : "."}`),
  ...(reviewerLine ? [`- ${reviewerLine}.`] : []),
].join("\n")}\n` : ""}${nominations.length ? `\n## Nominations\n\n${nominations.map((n) => `- ${stripEmoji(n.title)}: ${stripEmoji(n.description)}`).join("\n")}\n` : ""}${blogPosts.length ? `\n## Blog\n\n${blogPosts.map(blogLine).join("\n")}\n` : ""}${newsRows.length ? `\n## In the news\n\n${newsRows.map((n) => `- [${n.title}](${n.url})${n.publisher ? `, ${n.publisher}` : ""}${n.kind === "article" && n.date ? ` (${n.date})` : n.kind === "profile" ? " (lab profile page)" : ""}`).join("\n")}\n` : ""}${faqItems.length ? `\n## Research questions\n\n${faqItems.map((f) => `### ${f.q}\n\n${mdSafeLinks(f.a)}`).join("\n\n")}\n` : ""}
## Profiles

${IDS.map((i) => `- ${i.propertyID}: ${i.url || i.value}`).join("\n")}
${LLMS_PROFILES.map((p) => `- ${p.label}: ${p.url}`).join("\n")}
`;
write("llms-full.txt", llmsFull);

// ---------------------------------------------------------------- sitemap
// Image entries (xmlns:image): the portraits on the homepage, the gallery on /photos/.
const imgLocs = (list) => list.map((u) => abs(encPath(u)));
const urls = [
  [`${SITE}/`, "1.0", HOME_LASTMOD, imgLocs(HEADSHOTS.slice(0, 1).map((h) => h.u))], [`${SITE}/publications/`, "0.9", PUBS_LASTMOD],
  ...pubs.map((p) => [p.url, "0.8", paperLastmod(p)]),
  ...(faqItems.length ? [[`${SITE}/faq/`, "0.6", newest(readJson("faq", {}).updated, PUBS_LASTMOD)]] : []),
  [`${SITE}/about/`, "0.6", newest(about.updated, HOME_LASTMOD), imgLocs(HEADSHOTS.slice(0, 1).map((h) => h.u))],
  ...(LEAD_ROLES.length ? [[`${SITE}/leadership/`, "0.5", newest(HOME_LASTMOD)]] : []),
  // lastmod is always a full date (YYYY-MM-DD): gallery.json `updated`, else the newest photo with
  // a full date. Year- or month-only photo dates are not a modification date, so then none is given.
  ...(photos.length ? [[`${SITE}/photos/`, "0.5", newest(readJson("gallery", {}).updated, photos.map((p) => p.date)), imgLocs(photos.map((p) => p.src))]] : []),
  // The empty blog index is noindex, so it is listed only once a post is published.
  ...(blogPosts.length ? [[`${SITE}/blog/`, "0.5", newest(blogPosts.map(blogLastmod))], ...blogPosts.map((b) => [`${SITE}/blog/${encodeURIComponent(str(b.slug) || slugify(b.title))}/`, "0.5", blogLastmod(b), imgLocs([safeUrl(b.cover)].filter(Boolean))])] : []),
  ...pubs.filter((p) => p.pdf).map((p) => [abs(pdfUrl(p)), "0.5", paperLastmod(p)]),
  [`${SITE}/privacy/`, "0.3", PRIVACY_UPDATED],
];
const locEsc = (u) => esc(encodeURI(safeDecode(u)));
write("sitemap.xml", `<?xml version="1.0" encoding="UTF-8"?>
<urlset xmlns="http://www.sitemaps.org/schemas/sitemap/0.9" xmlns:image="http://www.google.com/schemas/sitemap-image/1.1">
${urls.map(([u, pr, lm, imgs = []]) => `  <url><loc>${locEsc(u)}</loc>${lm ? `<lastmod>${lm}</lastmod>` : ""}<priority>${pr}</priority>${[...new Set(imgs)].map((i) => `<image:image><image:loc>${locEsc(i)}</image:loc></image:image>`).join("")}</url>`).join("\n")}
</urlset>
`);
// /.well-known/security.txt (RFC 9116): where to report a security problem. Build-only (the live
// renderer does not make it), so it is written outside write(); the expiry is one year after the build.
{
  const exp = new Date(Date.now() + 365 * 86400000).toISOString().replace(/\.\d{3}Z$/, "Z");
  mkdirSync(path.join(DIST, ".well-known"), { recursive: true });
  writeFileSync(path.join(DIST, ".well-known", "security.txt"), `Contact: ${SITE}/#contact
Expires: ${exp}
Preferred-Languages: en
Canonical: ${SITE}/.well-known/security.txt
`);
}
// Stale files from older builds that are no longer generated.
for (const f of ["sitemap-index.xml", "about.html", "_redirects"]) rmSync(path.join(DIST, f), { force: true });

// ---------------------------------------------------------------- dist/_seo (live renderer)
// Build facts for cpanel-backend/api/seo/ (never served: _seo/.htaccess and the root .htaccess
// deny it). SEO_API changes only when the PHP renderer and this file stop agreeing on the format.
{
  const SEO_API = 1;
  mkdirSync(path.join(SEO_DIR, "content"), { recursive: true });
  writeFileSync(path.join(SEO_DIR, ".htaccess"), "# Build metadata for the PHP renderer (api/seo/). Never served.\nRequire all denied\n");
  const shared = {
    SITE, NAME: DEFAULT_NAME, ORCID: DEFAULT_ORCID, EMAIL: DEFAULT_EMAIL, IMAGE, IDS: IDS_DEFAULT, EXTRA_SAMEAS, ALT_NAMES: ALT_NAMES_DEFAULT, ORGS, KNOWS_ABOUT, SUMMARY,
    FALLBACK_THEMES: FALLBACK_THEMES.map((t) => ({ id: t.id, name: t.name, source: t.re.source, flags: t.re.flags })),
    DEFAULT_TAGS, UMBRELLA_TAGS, MONTHS_LONG, DOC_LABELS, KNOWN_TYPES, TYPE_LABEL, EQ_NOTE,
    KW_BROAD: [...KW_BROAD], KW_UMBRELLA: [...KW_UMBRELLA], KW_KIND: [...KW_KIND], KW_GENERIC: [...KW_GENERIC], KW_SPECIFIC,
    CSS, THEME_JS, ANALYTICS_JS, EM_JS, TOGGLE_JS, PROMPT_JS, FILTER_JS, MENU_ICON, SUN, MOON, ICON_PATHS, ICON_SPECIAL, PLATFORM_LABEL, PLATFORM_ORDER,
    GALLERY_SIZES, VARIANT_WIDTHS,
  };
  const sharedJson = JSON.stringify(shared);
  writeFileSync(path.join(SEO_DIR, "shared.json"), sharedJson);
  // Bundled content (what this build used): sections the database does not have fall back to it.
  for (const f of readdirSync(CONTENT).filter((x) => x.endsWith(".json")).sort()) copyFileSync(path.join(CONTENT, f), path.join(SEO_DIR, "content", f));
  const blogPostsShells = {};
  for (const rel of SHELLS) { const m = rel.match(/^blog\/([^/]+)\/index\.html$/); if (m) blogPostsShells[m[1]] = rel; }
  const count = (rel, re) => (existsSync(path.join(DIST, rel)) ? (readFileSync(path.join(DIST, rel), "utf8").match(re) || []).length : 0);
  const manifest = {
    seoApi: SEO_API, builtAt: new Date().toISOString().replace(/\.\d+Z$/, "Z"), visitUrl: VISIT_URL,
    shells: { home: "index.html", blogIndex: SHELLS.includes("blog/index.html") ? "blog/index.html" : "", blogPosts: blogPostsShells },
    staticFiles: [...WRITTEN].sort(),
    // Papers whose PDF is announced at /publications/<slug>/<file name> -> the real file ("/papers/CTT.pdf"):
    // api/seo/serve.php streams it from these when the live pages cannot answer (database down).
    pdfs: pubs.reduce((o, p) => { if (p.pdf && pdfUrl(p) !== p.pdf && !Object.prototype.hasOwnProperty.call(o, p.slug)) o[p.slug] = p.pdf; return o; }, {}),
    checks: {
      homeLdCount: count("index.html", /<script type="application\/ld\+json">/g),
      homeHeroWrap: count("index.html", /<div class="hero-photo-wrap">/g),
      blogLdCount: count("blog/index.html", /<script type="application\/ld\+json">/g),
    },
  };
  manifest.hash = createHash("sha256").update(sharedJson).update(JSON.stringify(manifest))
    .update(SHELLS.map((r) => readFileSync(path.join(SHELL_DIR, r))).reduce((h, b) => h.update(b), createHash("sha256")).digest("hex")).digest("hex");
  writeFileSync(path.join(SEO_DIR, "manifest.json"), JSON.stringify(manifest, null, 2) + "\n");
}

console.log(`  [seo] wrote ${pubs.length} paper pages, publications index, ${faqItems.length ? "FAQ, " : ""}about, ${photos.length ? `photos (${photos.length}), ` : ""}404, maintenance, llms.txt, llms-full.txt, sitemap (${urls.length} URLs)`);
