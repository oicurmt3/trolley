# Handover Document -- WA Trolley Report

**Project:** WA Trolley Report
**URL:** https://sandgroper.net/trolley/
**Date:** April 2026
**Contact:** info@sandgroper.net


## 1. Project Summary

WA Trolley Report is a community web app for reporting abandoned shopping trolleys across Western Australia. Users submit GPS-tagged reports via a mobile-friendly form, optionally emailing brand owners and local councils. All reports are publicly viewable on an interactive map and sortable list.

The app runs on shared hosting with SQLite, no frameworks, and no build step. Reports are saved by `log_trolley.php`. Public maps and the list read `api_logs.php`. The home report map reads `api_recent_reports.php`.


## 2. Current State

**Status:** Live and operational.

**As built (January 2027):** Reports are stored in SQLite (`trolley_data.db`). The home report map loads recent uncollected trolleys from `api_recent_reports.php` and shows them as round brand badges. **Report again** posts `originalReportId` to `log_trolley.php`, links the new row with `original_report_id`, and then opens the email prompt so the reporter can email the brand. The public list groups a re-reported trolley into one row and shows every report in the detail panel. Admin sets the recent-trolley age (default 14 days, 0 hides the badges) and the age at which public-map markers become red dots. Public maps load `map_mouse_pan.js` so a desktop mouse drag can pan the map. Brand maps for IGA, Coles, Woolworths, Aldi, Spudshed, Kmart, Bunnings, and Big W load `iga_store_layer.js` and the matching `*_wa_stores.json` file, draw store pins, and show a nearest-store label. Coles uses **Nearest Coles**; the others use **Likely nearest …**. That label is location context only. An IGA submit response can include `nearestIgaStore` for the email prompt.

**Data volume:** Reports live in `trolley_data.db`. `trolley_logs.json` is a legacy snapshot and is not the live write target.

**Known operational issue:** Nominatim (OpenStreetMap) intermittently blocks requests with 403/509 errors. When this happens, submissions still succeed but suburb, state, and LGA fields are `null`. The error log shows this has occurred periodically since April 2025. This does not cause data loss -- it only affects the richness of the geocoded data.

**Outstanding technical debt:**

| Item                          | Severity | Notes                                                    |
|-------------------------------|----------|----------------------------------------------------------|
| `lga_emails.json` unused       | Info     | Legacy file; not referenced by any active code            |
| Inline styles in some places   | Info     | A few `style=""` attributes remain in JS-generated HTML   |
| Brand emails loaded from server config | Info | `index.html` starts with fallbacks, then loads brand contacts from `log_trolley.php` |
| Legacy brand map URLs          | Info     | `map_coles.html` and the other old brand pages redirect to `map_brand.html` |


## 3. Architecture at a Glance

```
Frontend (browser)              Backend (server)                Storage (filesystem)
------------------              ----------------                --------------------
index.html                      log_trolley.php                 trolley_data.db
  - Form, GPS, or map pin         - CSRF + rate limit             - SQLite reports
  - Recent brand badges           - Nominatim reverse geocode
  - Report again                  - LGA lookup (2-step)         suburb_lga_mapping.json
  - Email prompt modal            - SQLite insert                 - Suburb -> LGA key
  - Rate limiting (cookies)       - Returns enriched logData
                                api_recent_reports.php          lga_contact_details.json
view_logs.php                     - Recent uncollected trolleys   - LGA key -> name + email
  - Fetches api_logs.php
  - Sortable paginated table

map_view.html / map_brand.html
  - Leaflet.js + MarkerCluster
  - Fetches api_logs.php
  - map_mouse_pan.js for desktop drag
  - Brand maps load iga_store_layer.js and *_wa_stores.json
```


## 4. File Inventory

### Core Application Files

| File               | Type | Size  | Description                                    |
|--------------------|------|-------|------------------------------------------------|
| `index.html`       | HTML | 72 KB | Report form (single-file: HTML + CSS + JS)      |
| `log_trolley.php`  | PHP  | 11 KB | Backend API endpoint                            |
| `view_logs.php`    | PHP  | 28 KB | Log viewer page (server-rendered HTML + client JS) |
| `map_view.html`    | HTML |       | All-brands interactive map                      |
| `map_brand.html`   | HTML |       | Brand-filtered map (`?brand=Coles` and others)  |
| `iga_store_layer.js` | JS |       | Brand store overlay and nearest-store helpers   |
| `report_location_map.js` | JS |    | Home report map, recent badges, Report again    |
| `map_mouse_pan.js` | JS |         | Desktop mouse pan fallback for public maps      |
| `api_logs.php`     | PHP  |       | Public report reads from SQLite                 |
| `api_recent_reports.php` | PHP |  | Recent uncollected trolleys for the home map |
| `admin.php`        | PHP  |       | Admin login, logs, collections, map age settings |
| `map_<brand>.html` | HTML |       | Legacy redirects to `map_brand.html`            |

### Data Files

| File                       | Format | Description                            | Writable |
|----------------------------|--------|----------------------------------------|----------|
| `trolley_data.db`          | SQLite | All report entries (main data store)    | Yes      |
| `trolley_logs.json`        | JSON   | Legacy snapshot; not the live write target | No    |
| `suburb_lga_mapping.json`  | JSON   | Suburb name to LGA key lookup (~359 entries) | No  |
| `lga_contact_details.json` | JSON   | LGA key to full name + email (30 LGAs)  | No      |
| `lga_emails.json`          | JSON   | Legacy suburb/LGA/email mapping (unused) | No     |
| `iga_wa_stores.json`       | JSON   | Listed IGA stores (202)                 | No     |
| `coles_wa_stores.json`     | JSON   | Listed Coles stores (99)                | No     |
| `woolworths_wa_stores.json`| JSON   | Listed Woolworths stores (117)          | No     |
| `aldi_wa_stores.json`      | JSON   | Listed Aldi stores (54)                 | No     |
| `spudshed_wa_stores.json`  | JSON   | Listed Spudshed stores (22)             | No     |
| `kmart_wa_stores.json`     | JSON   | Listed Kmart stores (30)                | No     |
| `bunnings_wa_stores.json`  | JSON   | Listed Bunnings stores (38)             | No     |
| `bigw_wa_stores.json`      | JSON   | Listed Big W stores (17)                | No     |

### Content Pages

| File           | Description          |
|----------------|----------------------|
| `privacy.html` | Privacy policy        |
| `terms.html`   | Terms and conditions  |
| `faq.html`     | FAQ, including recent map badges and Report again |

### Other

| File         | Description                          |
|--------------|--------------------------------------|
| `error_log`  | PHP error log (Nominatim 403s, etc.) |
| `test.html`  | Empty test file (0 bytes)            |


## 5. External Dependencies

| Dependency           | Type      | Loaded From                          | Version | Purpose              |
|----------------------|-----------|--------------------------------------|---------|----------------------|
| Leaflet.js           | CDN (JS)  | unpkg.com/leaflet@1.9.4              | 1.9.4   | Map rendering         |
| Leaflet MarkerCluster| CDN (JS)  | unpkg.com/leaflet.markercluster@1.4.1| 1.4.1   | Marker grouping       |
| OpenStreetMap Tiles   | Tile API  | tile.openstreetmap.org               | N/A     | Map tiles             |
| Nominatim            | REST API  | nominatim.openstreetmap.org          | N/A     | Reverse geocoding     |

No server-side dependencies. No `composer.json`, no `package.json`, no build tooling.


## 6. How to Make Common Changes

### Add a New Brand

1. **index.html:** Add a button in `.brand-section .button-grid` with `data-value="BrandName"`. Add CSS for brand colour and active state. Add a new `.condition-section` with `data-brand="BrandName"`.
2. **index.html (JS):** Add the brand's email address to the `brandEmailAddresses` object.
3. **view_logs.php:** Add brand colour CSS variables. Add entry in `customBrandText` object for the 2-letter abbreviation.
4. **map_view.html:** No changes needed (it displays all brands automatically).
5. **map_brand.html:** Add the brand to the allowed brand list and colours.
6. **map_view.html:** Add a brand link button in `.brand-links` pointing at `map_brand.html?brand=...`.
7. **Home badges:** Add the short code and colours in `report_location_map.js`.
8. **Store overlay (optional):** Add a `*_wa_stores.json` file and register the brand in `iga_store_layer.js`. Add pin and legend colours in `map_brand.html`. The nearest-store label is location context only.

### Update a Brand Email Address

Edit the `brandEmailAddresses` object in `index.html` (around line 516-526).

### Add a New LGA

1. Add suburb entries to `suburb_lga_mapping.json` with the appropriate `LGAKey`
2. Add the LGA entry to `lga_contact_details.json` with `LGAFullName` and `Email`

### Update an LGA Email

Edit the relevant entry in `lga_contact_details.json`.

### Change the Submission Rate Limit

In `index.html`, find the `checkSubmissionLimit()` function (around line 549). Change the `count < 20` threshold and/or the `12 * 60 * 60 * 1000` window duration.

### Change Items Per Page in Log Viewer

In `view_logs.php`, change the `itemsPerPage` constant (currently `30`).


## 7. Hosting Details

- **Provider:** Shared hosting (cPanel-based)
- **Server path:** `/home/perthrel/sandgroper.net/trolley/` (visible in error log paths)
- **PHP version:** 8+ (check with hosting provider)
- **SSL:** Active (required for Geolocation API)
- **Domain:** sandgroper.net
- **Subdirectory:** /trolley/

All paths in the code are relative, so the app is portable to any subdirectory.


## 8. Backup and Recovery

There is no automated backup system. The critical file to back up is `trolley_data.db` -- it contains all report data. Copy the WAL/SHM sidecars too if they are present.

**Manual backup:**

```bash
cp trolley_data.db trolley_data_backup_$(date +%Y%m%d).db
```

**Recovery:** Replace `trolley_data.db` with the backup file. Keep the database blocked from the web by `.htaccess`.


## 9. Monitoring

Check `error_log` periodically for:

- Nominatim 403/509 blocks (indicates rate limiting or IP ban)
- JSON decode errors (indicates corrupted data file)
- File write errors (indicates permission issues)
- LGA mapping misses (suburbs outside the Perth metro coverage)


## 10. Future Considerations

These are documented observations, not commitments:

- **Photo upload:** Allowing users to attach a photo of the trolley
- **Regional expansion:** Extending suburb/LGA mapping beyond Perth metro

CSRF, server rate limiting, Nominatim caching, SQLite storage, and the admin page are already in place.


## 11. Documentation Index

| Document                          | Purpose                                          |
|-----------------------------------|--------------------------------------------------|
| [README.md](README.md)           | Project overview and quick start                  |
| [DOCUMENT.md](DOCUMENT.md)       | Full technical documentation                      |
| [API_REFERENCE.md](API_REFERENCE.md) | Detailed API endpoint reference               |
| [API.md](API.md)                  | Concise API usage guide                           |
| [DEPLOYMENT_GUIDE.md](DEPLOYMENT_GUIDE.md) | Step-by-step deployment instructions     |
| [DEPLOYMENT.md](DEPLOYMENT.md)   | Quick deployment checklist                        |
| [DICTIONARY.md](DICTIONARY.md)   | Glossary of terms, values, and abbreviations      |
| [CHANGELOG.md](CHANGELOG.md)     | Version history                                   |
| [JS_FUNCTIONS.md](JS_FUNCTIONS.md) | JavaScript function reference                   |
| [USER_MANUAL.md](USER_MANUAL.md) | End-user guide                                    |
| [HANDOVER.md](HANDOVER.md)       | This document -- developer handover               |
