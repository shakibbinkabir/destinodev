# Blockers

Track items that need a human (usually the client) before the next stage can proceed. Append entries; do not edit history.

Format per entry:

```
## YYYY-MM-DD — short title
**Stage:** N
**Owner:** who needs to provide the answer
**What we need:** the missing input
**Impact if not resolved:** what gets stubbed or skipped
```

---

## 2026-05-09 — Replace Unsplash placeholders with real photography
**Stage:** 2
**Owner:** Client (content team)
**What we need:** Photography for the 22 in-house and API-source cars in `src/data/cars.js` and the 12 delivered cars in `src/data/company.js`. Image URLs are currently absolute Unsplash CDN links seeded into `car_images.path` and `delivered_cars.image_path`; we never download or rehost them.
**Impact if not resolved:** The public site still renders the placeholder images on the hostinger domain via the API. Storage usage stays at zero, but the catalog never reflects the real fleet. Stage 4's `stock:sync` will overwrite the API-source images, so the urgency is mostly for the 9 in-house cars.

## 2026-05-09 — Page copy migration from JSX into DB
**Stage:** 2
**Owner:** Client / copywriter
**What we need:** Final marketing copy for the about / shipping / contact pages. We seeded what exists in `src/pages/AboutPage.jsx` plus a short shipping summary and a placeholder for contact, but the React About/Contact pages also rely on dynamic settings (`company.address`, `phone`, etc.) for the bulk of their content. The shipping page in particular is presently a PDF iframe + link cards; the markdown body we seeded is a fallback.
**Impact if not resolved:** Public pages will read the seeded text. It is on-brand and accurate, but not necessarily what the client wants to ship in production.

## 2026-05-09 — Real partner logos — RESOLVED 2026-06-18
**Stage:** 2
**Owner:** Client
**What we need:** Logo files (SVG or high-res PNG) and final URLs for the 10 partners listed in `src/components/Partners.jsx`. Currently every partner row points to `/logo-link.png` (the DESTINO logo placeholder).
**Impact if not resolved:** The partners strip on the homepage and About page renders the same DESTINO logo for every entry. This is a UX bug visible to every site visitor, but not a blocker for the data pipeline.
**Resolution:** Client supplied logo links for 9 partners and asked to drop "Fekema" (an unidentifiable entry). Logos are downloaded and self-hosted in the frontend at `public/partners/` (caterham, lotus, morgan, yokohama, caterpillar, jumvea, uss, aucnet, mkseiko); `PartnersSeeder` points each `logo_path` at `https://destinocojp.com/partners/<file>` and deletes the Fekema row. The card grid CSS was switched to `object-fit: contain` on white so logos display centred rather than cropped. Requires `php artisan db:seed --class=PartnersSeeder` on prod to take effect (the deploy webhook skips seeds).

## 2026-05-09 — Real social media URLs
**Stage:** 2
**Owner:** Client
**What we need:** Final Facebook, Instagram, YouTube, LinkedIn, X URLs. The seeded `social.*` settings store empty strings (the React source had `"#"` placeholders).
**Impact if not resolved:** The header/footer social icons link to nothing useful. The frontend should hide icons whose URL is empty; if it does not, the change is small.

## 2026-05-09 — YouTube channel ID returns 404
**Stage:** 4
**Owner:** Client
**What we need:** The correct YouTube channel ID for Destino. The PRD §11 and `.env.example` set `YOUTUBE_CHANNEL_ID=UC9r_ugFs9RL4OkeEAwztQ7g`, but `https://www.youtube.com/feeds/videos.xml?channel_id=UC9r_ugFs9RL4OkeEAwztQ7g` returns HTTP 404 from YouTube on 2026-05-09. The proxy endpoint (`/api/v1/youtube-feed`) is wired correctly and gracefully falls back to last_known on failure; with no last_known cached value the endpoint returns 503 to the public client.
**Impact if not resolved:** The homepage YouTube section will fall back to its empty/error state on the React side. No code changes are required to fix once the correct channel ID lands — only a env update + cache flush.

## 2026-05-09 — One-Price Stock API documentation pending
**Stage:** 4
**Owner:** Client / vendor (One-Price Stock)
**What we need:** Endpoint URL, auth scheme, request/response shapes, pagination behaviour, rate limits, and (if any) sandbox credentials for the One-Price Stock listings API. Per PRD §15 this was supposed to land before Stage 4 began.
**Impact if not resolved:** `App\Services\OnePriceStockService` is implemented against a documented STUB shape (see the class docblock); `php artisan stock:sync` short-circuits to a logged warning + exit 0 while `ONE_PRICE_STOCK_API_URL` / `ONE_PRICE_STOCK_API_KEY` remain `CHANGE_ME_*` placeholders, so the scheduler does not spam errors. When the real shape arrives, update `OnePriceStockService::normalize()` AND this entry in lockstep — do not edit the schema to fit the API.

Assumed item shape (mirrors PRD §7.1 column names):

```
{
  "id":              string  // → cars.external_id
  "make":            string,
  "model":           string,
  "year":            int,
  "price_jpy":       number,
  "mileage_km":      int,
  "fuel":            "gasoline" | "hybrid" | "ev" | "diesel",
  "transmission":    "automatic" | "manual" | "cvt",
  "body_type":       string,
  "color":           string,
  "drive_type":      "2wd" | "4wd" | "awd" | "fwd" | "rwd",
  "engine_size":     string?,
  "seats":           int,
  "doors":           int,
  "condition":       string,
  "battery_capacity": string?,
  "motor_output":    string?,
  "description":     string,
  "image_urls":      string[]
}
```

Assumed transport: bearer-token auth in the `Authorization` header (`Http::withToken(...)`), and either a flat list or one wrapped under `data` / `items` / `results`.

**RESOLVED 2026-05-20.** Vendor delivered `JDM One Price API Doc.pdf` plus three reference SQL dumps (maker / car_model / chassis_code). The real surface is two GET endpoints under `https://jdmauction.live/oneprice/api/` — `search-auction` and `lot-detail` — authed with two custom headers, `username` + `api-key` (NOT bearer). Search is per-(maker, model) only; there is no "fetch all" call, so `OnePriceStockService::iterateLots()` walks the vendor's pagination envelope (`auctionData[]`, `totalPages`, `currentPage` 0-indexed) for one pair at a time, and `StockSync` iterates an env allowlist `ONE_PRICE_STOCK_MAKERS` (CSV of maker.company_id values) crossed with each maker's distinct `model_name_ref` list. Reference data lives at `database/data/oneprice/{makers,car-models,chassis-codes}.json` (regenerate via `php scripts/build-oneprice-lookups.php` whenever the vendor updates the dumps). Sold-marking is scoped to the (make, model) pairs visited in the current run so partial syncs cannot mark unrelated catalog rows as sold. Two columns added to `cars` in migration `2026_05_20_120000_add_oneprice_provenance_to_cars`: `lot_bid` (required by lot-detail), `chassis_code`, `auction_house`, `auction_grade`. CLI overrides for ad-hoc fetches: `--maker=`, `--model=`, `--max-pages=`, `--dry-run`. Live sync confirmed `2026-05-20`: `php artisan stock:sync --maker=9 --model=718 --max-pages=1` ingested 50 Toyota Prius lots correctly normalized (1.8L hybrid, ZVW50/ZVW51 chassis, Ippatsu Stock provenance, 3 images each).

## 2026-06-10 — Exchange-rate source switched to MUFG (PRD §6.4.4 deviation)
**Stage:** post-launch change request
**Owner:** Client (decision) / dev (implementation, done)
**What changed:** Per client instruction, USD→JPY is now scraped from MUFG Bank's published TT-rate page (`EXCHANGE_RATE_MUFG_URL`) and computed as `rate = USD T.T.B. − EXCHANGE_RATE_TTB_OFFSET` (offset default ¥4), refreshed every 3 hours by the `exchange-rate:sync` scheduled command. This replaces the PRD §6.4.4 design (exchangerate-api.com, 12 h cache, `EXCHANGE_RATE_API_KEY`). The `/api/v1/exchange-rate` response shape and the cache/stale-fallback contract are unchanged.
**Risk / impact:**
- **Scraping fragility.** A MUFG layout change or bot-block would break `ExchangeRateService::parse()`. Mitigated by the last-known stale fallback (the public endpoint keeps serving the previous rate) and the ability to re-run `php artisan exchange-rate:sync` after a fix. `parse()` is unit-tested and reads the T.T.B. column positionally so dash-padded rows don't misalign.
- **Unconfirmed windows.** MUFG publishes `----` for USD outside its update windows (nights/weekends). `parse()` throws on `----`, so the rate simply stays at last-known until the next confirmed publication — by design, not an error.

## 2026-06-10 — Car prices are USD; verify legacy in-house rows
**Stage:** post-launch change request
**Owner:** Client / operator
**What we need:** A review of every **in-house** car's price. The `cars.price_jpy` column actually stores the **USD** base price (the One-Price sync writes USD `startPriceNum`; the customer Yen price is now computed client-side from the MUFG rate). The Filament field was previously mislabelled "Price (JPY) ¥" and is now "Price (USD) $". Any in-house car whose price was typed as **yen** under the old label will display as a wildly inflated Yen amount after conversion.
**Impact if not resolved:** Affected in-house listings show incorrect (huge) prices. No automatic conversion was applied — we can't reliably tell which rows were entered in yen vs USD. API-source rows are unaffected (always USD). Column not renamed to `price_usd` to avoid a data migration; the misnomer is documented in `CarResource` and `ExchangeRateService`.

## 2026-05-09 — AuctionPage final disposition
**Stage:** 5
**Owner:** Client
**What we need:** A decision on the `/auction` page per PRD §15: (a) keep as a static "managed showcase" of upcoming/closed lots editable from admin (adds an `auction_lots` table + Filament resource), (b) replace with a hero block linking out to autobidjp.com, or (c) drop from navigation entirely.
**Impact if not resolved:** Stage 5 left the page on its existing static `src/data/auctions.js` data and added a banner reading "Auctions are managed at autobidjp.com — click to view live lots". `src/data/auctions.js` was not deleted because `src/pages/AuctionPage.jsx` still imports it. The bid-placing UI on the page is still visually live but doesn't talk to anything; clicking "Place Bid" only updates local state. Options (b) and (c) are clean follow-ups that touch only the React repo; option (a) would require backend work.


## 2026-11-25 — AUCNET SFTP access (server IP + auth method)
**Stage:** post-launch change request (AUCNET stock feed)
**Owner:** Dev (find IP, generate key) → AUCNET (Yoshikawa, Digital Solutions Dept.) to provision
**What we need:**
1. **The production server's outbound global IP.** `api.destinocojp.com` sits behind Cloudflare, so DNS doesn't show it. Get it over SSH on Hostinger with `curl -4 -s https://api.ipify.org`, or from hPanel → the dedicated IP of the Cloud Startup plan. Add a dev/office IP too if anyone needs to test locally. AUCNET allowlists both SFTP and the image host per IP.
2. **The auth choice.** We recommend key auth. Generate the key on the server (`ssh-keygen -t rsa -b 4096 -m PEM -f ~/.ssh/aucnet_sftp -N ""`) and send AUCNET `~/.ssh/aucnet_sftp.pub`. The private key never leaves the server.
3. **From AUCNET, once provisioned:** the SFTP host, username and port, plus the **image host** (the spec only says `xxx.zzz.com`).
4. **A fresh sample `aucnet_data.json`.** The 2026-10-06 S3 links expired after 7 days. Until we have one, the top-level JSON shape is unconfirmed; `AucnetStockService::records()` accepts a bare array or one wrapped array.
AUCNET quoted **2–3 weeks** to provision after they get (1) and (2). They chased on 2026-11-06.
**Impact if not resolved:** `aucnet:sync` is built and tested against the spec but no-ops (logs a warning and exits 0) while `AUCNET_SFTP_HOST` is blank. No AUCNET cars appear on the site.
**Client decisions still open (defaults in brackets):**
- Which makers to show [all; `AUCNET_MAKERS` CSV of MAKER_CD]. The feed is AUCNET's entire shared inventory, possibly tens of thousands of cars. A 40k-car synthetic snapshot (~220 MB) parsed in ~35 s under a 128 MB memory cap; first import is estimated at ~4 min, later runs under 1 min.
- Pricing [AUCNET `WHOLESALE_PRICE`, tax-excluded dealer price, with no markup]. This is a B2B figure being shown publicly. Confirm whether Destino wants a margin added.
- Trucks (`aucnet_truck.json`) [not imported, as it uses a different image scheme].
**Progress 2026-11-26:** Production outbound IP confirmed as `82.25.82.247` (via `curl api.ipify.org` on the server; it matches the hPanel SSH IP). Key auth chosen. The RSA-4096 key pair is at `/home/u472293838/.ssh/aucnet_sftp` on the server, so set `AUCNET_SFTP_PRIVATE_KEY=/home/u472293838/.ssh/aucnet_sftp`. The public key is ready to send to AUCNET. Now waiting on AUCNET for the SFTP host/username, the image host, and a fresh sample file. If Hostinger ever moves the site to another server, the IP changes and AUCNET must be told.
**Sent 2026-11-26:** Replied to AUCNET (Yoshikawa, with rownak@destino.co.jp and the AUCNET team in CC) with the IP `82.25.82.247`, our choice of key authentication, and the public key file `destino_aucnet_sftp.pub` (fingerprint `SHA256:bBXc5+nQFxwldO44GVDaJP0ynz16a5NejtoMDPkW1c0`). Asked for the SFTP host/port/username, the image host, and a new sample link. Expect provisioning around mid-December 2026 (2–3 weeks).
**Sample received 2026-11-27** (link valid until 2026-12-04; a copy is kept at `backend/storage/app/private/aucnet/sample-2026-11-27.json.zip`, which is gitignored). Contents: **73,829 cars**, 390 MB JSON / 39 MB zip, a bare top-level array. The importer was adapted to the real data (see the commit `feat(aucnet): adapt importer to the real AUCNET sample`). A full local import ran clean: 73,403 cars, 1.76M image rows, 0 errors, ~11 min the first time; later runs only touch changed rows. This leaves the SFTP host/username and the image host from AUCNET.
Cars per maker in the sample, to help the client choose `AUCNET_MAKERS`: Toyota 21.4k, Nissan 8.4k, Honda 7.5k, Suzuki 7.0k, Daihatsu 5.2k, Mazda 3.3k, BMW 3.1k, Mitsubishi 3.0k, Subaru 2.4k, Hino 2.1k (trucks), Isuzu 2.0k (trucks), Mercedes Benz 2.0k, Mitsubishi Fuso 1.1k (trucks), Audi 770, VW 570, then a long tail (Porsche 348, Ferrari 108, Lamborghini 52 …). Body types: Minivan 18k, SUV 17.7k, Hatchback 9k, Truck 8.2k. Prices range from ¥10,000 to ¥90M, median ¥1.78M.
**Client decisions 2026-12-01 (Rownak), implemented on `feat/aucnet-markup-trucks`:**
- **All makers.** `AUCNET_MAKERS` stays blank. A local import of the sample gave 73,627 cars, 0 errors, 12.6 min for the first run. With that catalogue loaded, `/cars` (filters, sorts, search), `/cars/{id}`, `/similar`, `/makes` and `/body-types` all answer in 0.06–0.33 s on SQLite.
- **Price = AUCNET + ¥50,000 (FOB).** `AUCNET_PRICE_MARKUP_JPY=50000` (also the default). The exact customer yen is stored in `cars.source_price_jpy` and the API converts it at the live rate, so the site shows exactly AUCNET + ¥50,000. Checked on 500 random imported cars: 0 mismatches.
- **Trucks: yes.** They're already in `aucnet_data.json` (9,040 bus/truck rows). Every one of the 5,871 vehicles in `aucnet_truck.json` is also in the car file, with the same inventory number (minus `T`), VIN, name and grade, so the truck file is deliberately **not** imported; it would duplicate every truck. Truck body style is translated into the description ("Body: Wing truck"), and common Japanese-only truck names are translated (Elf, Canter, Dutro …).
- **Image host (unconfirmed):** every truck-file image URI is `https://retro-pxe-00001-hs.angpla-net.com/stock/{YEAR}/{NO[0..2]}/{NO[3..5]}/{NO}_{NN}.jpg`, which is exactly the car spec's scheme. That's probably the car image host too, but wait for AUCNET's account email before setting `AUCNET_IMAGE_BASE_URL`.
- **Behaviour change:** public browsing (`/cars`, `/similar`, `/makes`, `/body-types`) now lists only `available` cars. Sold cars had been listed as if for sale, for One-Price too, because the frontend has no sold state. A sold car's own page still opens.
- **PRD §8.1 deviation (additive):** for AUCNET cars, `price` is the USD at the live rate as a decimal, not an integer, and a new `price_yen` field carries the exact customer yen. The frontend displays `price_yen` when present (`formatCarPrice`), because its cached rate can be a day old in a long-open tab. `price_yen` is null for in-house and One-Price cars, which behave as before.
- **Brand names:** AUCNET groupings are mapped to the brands the site's brand grid uses. ROVER → Land Rover, MINI under BMW → Mini, MCC → Smart, INFINITY → Infiniti, FUSOU → Fuso.
- **Hosting limits to check in hPanel before the first import (owner: dev/client):** at "all makers" expect about 74k cars, about 1.8M `car_images` rows (≈300–400 MB of DB; today the DB is 1.1 MB), and a photo cache that is pruned daily to photos viewed in the last 14 days (`routes/console.php`). Confirm the Cloud Startup database-size and inode limits. Production today: 50 cars, 387 MB on disk, ~22.5k files.
- **Before the first production import:** run `php artisan aucnet:sync --dry-run` and check `errors=0`. Both full imports so far were on SQLite, which doesn't enforce column lengths or strict mode, although every mapped value fits the spec lengths.
**SFTP account issued 2026-12-04** (AUCNET account ID V020286; details in their password-protected zip, which is not stored in the repo). Host `retro-pxe-00001-sf.angpla-net.com:22`, key auth with `/home/u472293838/.ssh/aucnet_sftp`, host key RSA `SHA256:GbyE+D7Hzv5M7EbQE5Ora3J0DSVHyHyfiREa295FN8U` (pinned via `AUCNET_SFTP_HOST_FINGERPRINT`). Image base `https://retro-pxe-00001-hs.angpla-net.com/`, confirmed by AUCNET's `image_uri_structure.xlsx`, which matches the importer's URL scheme. Verified from production on 2026-12-23: SFTP login with the pinned key works, the 42 MB zip downloads in ~9 s, and the image host returns 640×480 JPEGs (~72 KB) to our IP. The SFTP root also holds `aucnet_tvaa.json/.zip`, which isn't in the spec and is empty (3 bytes); ignored.

## 2026-12-23 — Scheduler (cron) has never run on production
**Stage:** post-launch
**Owner:** Dev/client with hPanel access
**What we found:** No scheduled task has ever run on production. The `jobs` table holds 18 queued mails that were never sent, all with attempts=0: 9 `NewInquiryNotification` (to Destino) and 9 `CustomerInquiryConfirmation` (to customers), from 2026-05-12 to 2026-11-27. The One-Price cars were last updated 2026-05-20, and no `stock:sync` entry appears in any log. The hPanel cron for `php artisan schedule:run` is missing or points at the wrong folder (SSH has no `crontab`; it can only be managed in hPanel → Advanced → Cron Jobs).
**What we need:** (1) A decision on the 18 stale mails *before* the cron goes in, because `queue:work` sends them all within a minute, including 7-month-old "we received your inquiry" confirmations to customers. (2) The cron itself, every minute: `cd /home/u472293838/domains/destinocojp.com/public_html/api.destinocojp.com/backend && php artisan schedule:run >> /dev/null 2>&1`.
**Impact if not resolved:** No inquiry emails, no exchange-rate refresh except on demand, no shipping-schedule refresh, and AUCNET stock goes stale after its first import (sold cars stay listed).

## 2026-12-23 — One-Price API endpoint gone (404); prices were stored ~150x
**Stage:** post-launch
**Owner:** Client / vendor (JDMAuction)
**What we found:** `GET https://jdmauction.live/oneprice/api/search-auction` now returns `{"status":404,"error":"Not Found"}` with valid credentials, while the jdmauction.live site itself is up. The endpoint has moved or been retired. Separately, `startPriceNum` is **yen**, contrary to the 2026-06-10 entry above, which assumed USD. The 50 live One-Price cars therefore showed about 150x their price (a 2016 Prius at ¥221M). Fixed in code: `source_price_jpy` holds the yen and `price_jpy` the USD. The 50 stale cars (April lots, photos 404 upstream) were marked sold, with prices corrected.
**What we need:** The vendor's current API base URL/docs, or confirmation that the One-Price API is discontinued.
**Impact if not resolved:** No One-Price stock. `stock:sync` fails each hour once the cron runs; that's harmless but logs an error.

**AUCNET live 2026-12-23 06:14 JST.** First import on production: 80,287 rows, 80,122 cars created, 165 skipped, 0 errors, 279 s. DB is now 341 MB (Cloud Startup limit 6 GB), with 1.92M `car_images` rows. Spot check: inventory 2026/35565501 has WHOLESALE_PRICE ¥200,000 and the site shows ¥250,000. Photos load via Cloudflare (MISS then HIT). A crawler or script asking for an uncached photo gets 403 and nothing is fetched or cached. Photos Cloudflare has already cached are served to anyone, bots included, until the WAF rule in docs/runbook.md §9b is added. Prod `.env` was backed up to `backend/.env.bak-20261222-210847` before the AUCNET keys were added. **Still open:** the cron (see the scheduler entry above). Until it runs, AUCNET only refreshes when someone runs `php artisan aucnet:sync` by hand.
**RESOLVED 2026-12-23 06:50 JST.** The cause was the cron command, not a missing cron: Hostinger's cron runner starts commands without a shell, so `cd … && php artisan schedule:run >> /dev/null 2>&1` failed to start every time ("The cron job didn't start"). The cron is now one plain command, `/usr/bin/php /home/u472293838/domains/destinocojp.com/public_html/api.destinocojp.com/backend/artisan schedule:run`, and it fires every minute (watched at 06:50:01, 06:51:00, 06:52:01 JST). On the user's instruction, the 18 stale mails (9 to Destino, 9 customer confirmations) were all sent at 06:23 JST: 18 done, 0 failed. Deploy docs, runbook and README updated with the working command.
