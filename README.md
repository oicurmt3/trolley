# WA Trolley Report

**Find & Report Abandoned Shopping Trolleys in Western Australia**

A community-driven web application that allows members of the public to report abandoned shopping trolleys, view reports on an interactive map, and optionally email brand owners and local councils (LGAs) with pre-filled report details.

Live at: [https://sandgroper.net/trolley/](https://sandgroper.net/trolley/)


## Overview

Abandoned shopping trolleys are a persistent urban problem across Perth and regional WA. This app provides a simple "3-tap" reporting workflow:

1. **Set the location** with "Get Trolley Location", a map tap, a dragged pin, or **Report again** on a recent trolley
2. **Tap** the trolley brand(s) found (Coles, Woolworths, Aldi, IGA, Kmart, Big W, Bunnings, Spudshed, Other)
3. **Tap** "Submit Now"

After submission, users can optionally email the report to the trolley's brand owner and/or the relevant local council.


## Features

- **GPS-based reporting** -- captures device location and timestamp at the trolley's position
- **Multi-brand selection** -- report multiple brands in a single submission
- **Condition tracking** -- per-brand condition assessment (Good, Needs Cleaning, Rusty, Damaged Wheel, Bent Frame, Broken Handle, Child Seat Issue, Other)
- **Reverse geocoding** -- server-side suburb/state/LGA lookup via Nominatim (OpenStreetMap)
- **Email integration** -- generates pre-filled `mailto:` links for brand owners and LGA councils
- **Public log viewer** -- sortable, paginated table of all reports (`view_logs.php`)
- **Interactive maps** -- Leaflet.js maps with marker clustering for all reports and per-brand filtered views
- **Brand store pins** -- brand maps for IGA, Coles, Woolworths, Aldi, Spudshed, Kmart, Bunnings, and Big W show listed store pins and a nearest-store label. That label is location context only, not proof of trolley ownership
- **Recent trolleys on the home map** -- uncollected reports inside the admin age limit appear as round brand badges; tap a badge to report that trolley again and see how many times it has been reported
- **Aged map markers** -- admin can turn reports older than a set number of days into red dots
- **Mouse and touch map pan** -- public maps pan by drag on desktop and phone
- **Rate limiting** -- cookie-based client cap plus server hashed-IP limit (`rate_limits.json`)
- **SQLite storage** -- writes via `log_trolley.php`; public reads via `api_logs.php`
- **Mobile-first design** -- dark theme, responsive layout, 44px+ touch targets
- **No login required** -- anonymous reporting with no user accounts


## Tech Stack

| Layer       | Technology                                                    |
|-------------|---------------------------------------------------------------|
| Frontend    | Vanilla HTML5, CSS3, JavaScript (ES6+)                        |
| Backend     | PHP 8+                                                        |
| Data Store  | SQLite (`trolley_data.db`); public reads via `api_logs.php`   |
| Geocoding   | Nominatim (OpenStreetMap) reverse geocoding API               |
| Maps        | Leaflet.js 1.9.4 + Leaflet.markercluster 1.4.1               |
| Hosting     | Shared hosting (Apache) at `sandgroper.net/trolley/`          |
| Build       | None -- no frameworks, no build step, no package manager      |


## Project Structure

```
trolley/
|-- index.html                  # Main report form and recent-trolley map
|-- log_trolley.php             # Backend API -- receives, validates, geocodes, saves reports
|-- api_recent_reports.php      # Recent uncollected trolleys for the home map
|-- api_logs.php                # Public report reads
|-- view_logs.php               # Public log viewer (sortable table with pagination)
|-- map_view.html               # Interactive map -- all brands (Leaflet + MarkerCluster)
|-- map_brand.html              # Brand-filtered map (`?brand=Coles` and the other brands)
|-- iga_store_layer.js          # Brand store overlay and nearest-store helpers
|-- iga_wa_stores.json          # Listed IGA stores (202)
|-- coles_wa_stores.json        # Listed Coles stores (99)
|-- woolworths_wa_stores.json   # Listed Woolworths stores (117)
|-- aldi_wa_stores.json         # Listed Aldi stores (54)
|-- spudshed_wa_stores.json     # Listed Spudshed stores (22)
|-- kmart_wa_stores.json        # Listed Kmart stores (30)
|-- bunnings_wa_stores.json     # Listed Bunnings stores (38)
|-- bigw_wa_stores.json         # Listed Big W stores (17)
|-- report_location_map.js      # Home report map, recent badges, and Report again
|-- map_mouse_pan.js            # Desktop mouse pan fallback for public maps
|-- trolley_data.db             # SQLite data store (not web-accessible)
|-- suburb_lga_mapping.json     # Lookup: suburb name -> LGA key
|-- lga_contact_details.json    # Lookup: LGA key -> full name + email
|-- lga_emails.json             # Legacy/alternate suburb-to-LGA-email mapping
|-- privacy.html                # Privacy policy page
|-- terms.html                  # Terms and conditions page
|-- faq.html                    # Frequently asked questions page
|-- error_log                   # PHP error log (server-side)
|-- config.local.example.php    # Template for server-only admin hash
```


## Quick Start

1. Upload all files to a PHP-enabled web server (Apache recommended)
2. Create `config.local.php` on the server from the example (see `DEPLOYMENT.md`)
3. Ensure the web directory is writable so SQLite can create/update `trolley_data.db`
4. Navigate to `https://yourdomain.com/trolley/index.html`
5. Grant location permissions when prompted
6. Report your first trolley


## Configuration

Key settings in `log_trolley.php`:

- `$nominatimUserAgent` -- User-Agent string for Nominatim API requests (must comply with their usage policy)
- `$nominatimBaseUrl` -- Nominatim API endpoint
- `$rateLimitMaxRequests` / `$rateLimitWindowSeconds` -- server submission cap

Admin map settings (Logs tab): red-dot age, and how many days recent trolleys stay on the home map (default 14; 0 hides them).

Key settings in `index.html` (JavaScript):

- `brandEmailAddresses` object -- maps brand names to their email addresses
- `maxChars` -- comment character limit (default: 200)
- Cookie names `trolley_submissions_v2` / `trolley_first_submission_v2` -- rate limiting


## External Dependencies

- **Nominatim API** (OpenStreetMap) -- reverse geocoding; subject to usage policy and rate limits
- **Leaflet.js** (CDN: unpkg.com) -- interactive map rendering
- **Leaflet.markercluster** (CDN: unpkg.com) -- marker clustering on maps
- **OpenStreetMap tiles** -- map tile layer


## Browser Support

Tested on modern browsers with Geolocation API support:

- Chrome/Edge (Android, Desktop)
- Safari (iOS, macOS)
- Firefox (Desktop, Android)


## Licence

This project is independently operated. Not affiliated with or endorsed by any retailer or local government authority.

Contact: info@sandgroper.net
