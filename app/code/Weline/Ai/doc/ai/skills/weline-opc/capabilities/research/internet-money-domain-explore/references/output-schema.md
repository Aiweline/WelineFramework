# domain_paths.json schema

```json
{
  "retrieved_at": "ISO-8601",
  "mode": "live_web",
  "queries": ["..."],
  "tooling": {"search": "firecrawl --sources web", "scrape": "firecrawl scrape"},
  "paths": [
    {
      "id": "P1",
      "name": "Productized services",
      "how_money_works": "fixed-scope offer → invoice clients",
      "speed_to_cash_hint": "days–weeks (source-stated)",
      "ceiling_hint": "time-bound; source-stated only",
      "evidence_urls": ["https://..."],
      "claim_status": "source_stated|estimate|marketing-claim|unverified",
      "fit_solo": "high|mid|low",
      "red_flags": ["..."],
      "notes": "optional"
    }
  ],
  "shortlist_for_opc": ["P3", "P2"],
  "blocked": null
}
```

`claim_status`：

| 值 | 含义 |
|----|------|
| `source_stated` | 原文明确写出（仍可能是博主观点） |
| `estimate` | 第三方估测，已标明 |
| `marketing-claim` | 标题党/保证致富话术，不得当事实 |
| `unverified` | 未在正文核到 |
