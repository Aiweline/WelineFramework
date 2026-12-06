---
name: quality-link-prospect
description: >
  Professional link prospecting for one URL. Analyze the page, derive keywords,
  and return a short list of relevant platforms to submit. Use when the user or
  OPC gives a page URL and wants a prospect list, anchor keywords, then a
  quality directory, manufacturer profile, RSS, or archive submission.
  Triggers: 外链清单, 给链接找平台, link prospect, 外链投放清单.
---

# Quality Link Prospect

One page URL in. A short, checkable prospect list out. Then submit only the rows marked fit to submit.

This is the OPC SEO off-site skill for **quality placements**. It is not a bulk directory blaster, PBN, comment network, or reciprocal-link scheme.

## When to use

- The operator gives one public URL (article, guide, manufacturer page, or homepage).
- OPC `R6_seo` needs keywords plus a platform list before any submission.
- A prior list exists and the ticket is to submit the next approved row and verify it.

## Do not use

- Spray the URL across dozens of generic directories.
- Paid featured listings, forced reciprocal links, CAPTCHA bypass, or mass account creation.
- Invent search volume, domain authority, or “this link will rank”.

FCDC Motor still follows `AGENTS.md` backlink rules: few relevant international links, each recorded as submitted, published, pending verification, rejected, blocked, or not suitable.

## Inputs

| Input | Required |
| --- | --- |
| Target URL | Yes. One URL per run. |
| Brand | Default `FCDC Motor` when the host is fcdcmotor.com. Keep the exact strings `FCDC` and `FCDC Motor` untranslated. |
| Market | Default international English B2B (dealer, importer, wholesale). |

## Phase A — Analyze and list

Do this before any form submit.

1. Read the live page (Firecrawl scrape or an equivalent fetch). Record the final URL, title, and the buyer job the page actually serves.
2. Pull entities from the page: model names, category, buyer role, and the conversion path (Get Quote or contact). Do not invent specs, MOQ, price, or certifications that are not on the page.
3. Derive 5–12 keywords from the page language plus a live public search for how buyers name that job. Mark each keyword `page` or `search`. If volume is unknown, write `Unknown`. Never fabricate volume.
4. Search for platforms that already publish the same kind of company or content: motorcycle / off-road / electric bike directories, B2B manufacturer profiles, reputable business directories, search submission, RSS aggregators, archive snapshots.
5. Score each candidate before it enters the list:
   - Relevant to motorcycles, off-road, or B2B supply.
   - A human can open the listing later and see the brand plus the target URL.
   - Reject spam networks, link farms, forced reciprocal forms, paid upsells, and CAPTCHA walls that cannot be passed honestly.
6. Emit at most **8** rows. Fewer is correct when the search is thin.

### List columns

| Column | Meaning |
| --- | --- |
| platform | Name |
| url | The public page or the official submit URL |
| why | One sentence tying it to this page |
| keyword | The anchor or profile phrase to use |
| fit | `submit` or `reject` |
| risk | captcha, paid upsell, reciprocal, silent editor, or none |

Write the list to the OPC run as `evidence/link_prospects.json` plus a short markdown table. `reject` rows stay on the list so the next run does not rediscover them.

## Pipeline handoff

If the site already has a backlink operating ledger or daily pipeline (`data/seo/backlinks/04-prospects.csv`, `05-outreach.csv`, `06-placements.csv`), do not leave `link_prospects.json` as an orphan artifact:

1. Normalize every row into `04-prospects.csv` with score, `fit`, evidence, and reject reason. Rejected rows must remain visible so future runs do not rediscover them.
2. Any actual submission/pitch must create or update a `05-outreach.csv` row; any public placement must be verified into `06-placements.csv`. No ledger row means the placement work is not operationally done.
3. If a daily backlink pipeline exists, it owns reply detection, follow-up timing, bounce handling, and survival verification. Do not run a parallel manual chase that bypasses the pipeline state.
4. If the row is only a one-off prospecting exercise and is not migrated, say so explicitly in the handoff with the reason.

## Phase B — Submit

Submit only when the OPC ticket is formal and `R_decision` has approved off-site placement, or the user explicitly said to submit this list.

1. Take the next `fit=submit` row that is not already logged.
2. Submit through the official form. Use the page title, the target URL, `FCDC Motor`, and the chosen keyword. Do not bypass CAPTCHA, payment, or identity checks. If one of those blocks the form, mark the row `blocked` and stop that row.
3. After submit, open the public listing or the platform’s confirmation. Record one of: `submitted`, `published`, `pending_verification`, `rejected`, `blocked`, `not_suitable`.
4. A row is `published` only when the public page shows `FCDC Motor` and the target URL. A contact-form thank-you page is `pending_verification`.
5. One platform per step. Do not finish the whole list in one unattended blast.

## Done when

- Phase A: the prospect file exists, every keyword has a source label, and every platform row is `submit` or `reject` with a reason.
- Pipeline handoff: rows are migrated into the site backlink ledger when one exists, or the non-migration reason is explicit.
- Phase B: each touched row has a status and a URL that was actually opened.

## Handoff

- Keywords that belong on the site go to `keyword-research` / the on-page owner. This skill does not rewrite the page.
- Existing referring-domain audits stay on `offsite-signal-analyzer`.
- OPC execution seat remains `R6_seo`.
