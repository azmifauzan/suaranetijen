---
paths:
  - 'app/Domains/Sources/Adapters/**'
  - app/Domains/Sources/Adapters/AbstractHttpSourceAdapter.php
  - app/Domains/Sources/Adapters/KaskusAdapter.php
---

# Adapters

## AbstractHttpSourceAdapter::request() query-string trap
Always call `$this->request($url)` with the page/cursor query string already embedded in `$url` (via `pageUrl()`/`offsetUrl()` or your own concatenation) — never pass a second `$query` array unless it's actually non-empty.

Why: `Illuminate\Http\Client\PendingRequest::get()` only omits Guzzle's `query` request option when called with exactly one argument. `request()` used to always call `->get($url, $query)` with two arguments even when `$query` defaulted to `[]`, which set `'query' => []` and made Guzzle replace the URL's own query string with nothing — silently discarding every page/cursor param and re-fetching page 1 forever. Fixed in `request()` to only pass `$query` when non-empty, but any new adapter method that calls Laravel's HTTP client directly (bypassing `request()`) can reintroduce this.

Regression test: `tests/Feature/Sources/AbstractHttpSourceAdapterTest.php` asserts the exact requested URL (not `str_contains`) to catch this class of bug — prefer exact-URL assertions over `str_contains` in new adapter tests for the same reason; `str_contains` matchers hid this bug for months across every adapter.

## Rotation-index bug pattern: never read list[0] without advancing
Third time this exact bug class has been found (IndoForum forum_ids[0], SerayaMotor forum_ids[0], now KaskusAdapter queries[0]): an adapter that discovers from a list (forum ids, search queries, category URLs) but only ever reads index 0 and never advances gets stuck crawling the first item forever, with no error — health_state stays healthy, crawl_states keeps advancing pages, it just silently never touches items 1..n.

Any new adapter (or edit to an existing one) that discovers from a list must track an explicit `*_index` cursor field, rotate to `(index + 1) % count` when the current item's page returns zero results, and reset to page 1 on rotation — see `IndoForumAdapter::discover()`'s `forum_index` or `KaskusAdapter::discoverByQuery()`'s `query_index` for the reference pattern. A single fixed item (one forum, one listing_url) doesn't need this — only a list does.

## FlareSolverr: one browser session per slot, capped, rotated, with a crash breaker
Every FlareSolverr session is a resident Chromium. Measured on staging (27-29 Sep 2026, 1-2GB containers): three per-host sessions grew from ~40MB to the container limit within hours; and with six crawl processes hitting one container, 40-104 request.get/min ALL ended "tab crashed" while the failed jobs' retries sustained the load. In AbstractHttpSourceAdapter:
- `withFlareSolverrSlot()` allows `services.flaresolverr.max_concurrent` (default 1) renders at once per container (Cache::lock per `gethostname()`, since every worker runs its own FlareSolverr while Redis is shared) and bounces the job with RateLimitExceededException after `slot_wait_seconds`.
- The session id is per slot (`src-slotN`), never per host, so a session is never used by two requests at once and only N browsers stay resident.
- The session is destroyed then created every `session_ttl_minutes` (15); the "session missing" recovery only creates it.
- After a "tab crashed" the session is destroyed and the container refuses requests for `crash_cooldown_seconds` (60), bouncing jobs instead of feeding a retry storm.
More Horizon crawl processes do not add throughput for FlareSolverr-routed sources. Raise the container's memory before raising max_concurrent.

## KASKUS listing pages ignore ?page=N: cursor paging finds nothing new
Measured 30 Sep 2026 through FlareSolverr: pages 1, 300, 412, 414 and 900 of /komunitas/306/fashion all return the identical 5 thread links (first id 6a9977f9c7dbcf11e00970e6), the HTML has a "load more" control, and one of the titles is unrelated to the forum, so those links are probably a trending widget while the real thread list loads client-side. The `page_N` cursor of the category sources (kaskus_fashion/otomotif/isp/bisnis/kuliner) therefore walks pages that do not exist (kaskus_fashion was on page 412 with no new document since 24 Sep). discoverExplicitListing() wraps to page 1 on an empty page, which only helps when a page really is empty. Discovering the forum's actual threads needs Kaskus's own JSON endpoint or a browser "load more" click, an operator decision (unofficial API), not a selector tweak. Do not assume a deeper `?page=` exists.

## No whole-page fallback selector in an adapter's extract()
An extract() selector list that ends in //main or //body turns any page without a post node (bot challenge, unhydrated shell, changed markup) into one big "opinion", and every site-wide mention in boilerplate then matches an entity. IndoForum did this: 1,197 of its 1,243 observations (96%, one per unrelated thread, all positive) went to GitHub before anyone saw it, and Kaskus had the same bug earlier. Extract nothing and retry next cycle instead. Other HTML adapters (DiskusiWebHosting, LowEndTalk, MediaKonsumen, Mojok, SerayaMotor) still end in //main and //body; production data shows no concentration there (top entity 9-16% of each source), so they were left alone, but check any new one. monitor:metrics now alerts when one entity takes more than 60% of a source's last-24h observations. To clean up a polluted entity: entities:purge-mismatched-opinions --entity=X --purge-unverifiable=X --source=Y (use --dry-run first).

## Kaskus politics polls rendered public links only
For kaskus_politik use crawl_policy.single_page=true: the public community ignores ?page=N, so a stale page cursor must still fetch page 1 each cycle. Coverage is the rendered listing/hot-thread links, not the full archive. Live robots.txt checked 21 Oct 2026 disallows /api/; do not switch discovery to that endpoint. Seed stays disabled for per-environment live checks; public-figure scope follows ADR-010's existing override.

## Kaskus politics community and reply boundaries
Use main Berita dan Politik community /komunitas/10/berita-dan-politik, not the old low-traffic /komunitas/1167/berita-dan-politik-indonesia. In explicit listings ignore med=hot_thread before dedup. For kaskus_politik extract rendered reply bodies only (html-content plus w-full and py-2 tokens), not news starters or display names: live samples falsely attributed factual news mentions to Talenta, Dukcapil, Wulan Guritno, Pertamina and BNI. Keep single_page=true and never use robots-disallowed /api/.

## Kaskus politics polls rendered public links only
For kaskus_politik use crawl_policy.single_page=true: the public community ignores ?page=N, so stale cursors still fetch page 1 each cycle. Use community 10 and only its rendered main-list links; exclude med=hot_thread widgets before dedup, and extract reply bodies only. Coverage is not the full archive. Robots.txt checked 21 Oct 2026 disallows /api/; do not switch discovery to it. Seed stays disabled for per-environment live checks; public-figure scope follows ADR-010's existing override.

## Wait for Kaskus client rendering before parsing
Kaskus community/search/thread pages need FlareSolverr's native waitInSeconds=3 after browser load; root and robots preflight stay at 0. Live community 10 returned only widget links without this wait and 20 main-list threads with it. Preserve the FlareSolverr slot/session/quarantine guards when adding render options; do not compensate for empty renders by accepting hot-thread widgets or broad post selectors.

## Wait for Kaskus client rendering before parsing
Use FlareSolverr's native waitInSeconds=8 on Kaskus community listings, 3 on search/thread pages, 0 on root/robots preflight. Live tests: 3 seconds sometimes yielded 20 main-list threads and sometimes only widgets; 8 seconds loaded the list. Preserve slot/session/quarantine guards. Empty renders must not fall back to hot-thread widgets or broad post selectors.

## Current Kaskus politics contract supersedes earlier notes
This is the current rule and supersedes earlier Kaskus politics/render-wait entries in this file: community 10 (/komunitas/10/berita-dan-politik), single_page=true, main thread-list links only (exclude med=hot_thread before dedup), reply-body extraction only (html-content with w-full and py-2). FlareSolverr waitInSeconds: community=8, search/thread=3, root/robots=0. Empty render => no documents, never widget fallback; /api/ remains robots-disallowed. Use stable unique FLARESOLVERR_INSTANCE_ID per sidecar. Quarantine recovery must drain/stop callers, stop and verify sidecar exited, clear only that instance's cache markers, then start sidecar and callers (docs/16).

## FlareSolverr error replies reopen a slot only after a confirmed session destroy
A parseable FlareSolverr reply with status=error (tab crashed, "Error solving the challenge. Timeout after 45.0 seconds.") goes through recoverFromFlareSolverrError(): sessions.destroy must be confirmed ok, then cooldown, then the slot reopens. A failed destroy, a dropped connection, or a malformed/ok-without-solution reply still quarantines the slot (docs/16). Do not go back to quarantining every error reply: on 2 Nov 2026 routine SerayaMotor challenge timeouts quarantined both worker slots within 30 minutes of a manual reset and silenced all 9 FlareSolverr sources for days (29 Oct - 2 Nov). monitor:metrics now alerts when an operational source adds no items for 48h.

## Forum pagination end and IndoForum botguard: what the site actually returns
phpBB (SerayaMotor) never returns an empty page past the end: any start= beyond the last page renders the last page again, so "empty page means exhausted" never fires and the cursor sat on forum 64 page 613 of 65 for weeks. Detect the end from the page's own "Page X of Y". IndoForum's botguard answers the first visit of a FlareSolverr session with a "Validating browser…" page and passes the next request in that session (measured 2 Nov 2026), so IndoForumAdapter::request() retries once on that title. FlareSolverr reports status 200 for an origin error page (Kaskus /komunitas returned nginx "504 Gateway Time-out" for everyone on 2 Nov 2026), so an empty Kaskus listing can be an outage, not an end.

## Detik page size cap and LowEndTalk /pN paging
Detik comment GraphQL rejects size > 10 with HTTP 200 + errors "size is too large" and data.search null; a rejected query must throw, never read as "no comments" (a month of empty fetches, Nov-Dec 2026). LowEndTalk (Vanilla) pages as /pN, ignores ?page=N, and 404s past the last page: rotate category and restart at page 1.

## Redeploying a crawl worker must reset its FlareSolverr slot
Recreating a worker mid-render orphans flaresolverr:in-flight:<instance>:<slot>, which silences every FlareSolverr source on that host (10 Nov and 8 Dec 2026). On every worker deploy: horizon:terminate, stop worker and sidecar, clear that instance's in-flight/session/cooldown keys, start the sidecar, then recreate the worker (docs/16 recovery).
