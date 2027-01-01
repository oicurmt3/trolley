# API -- WA Trolley Report

**Base URL:** `https://sandgroper.net/trolley/`

This document provides a concise usage guide for integrating with the Trolley Report API.


## Submit a Trolley Report

```
GET /log_trolley.php
POST /log_trolley.php
Content-Type: application/json
X-CSRF-Token: <token from the GET response>
```

A POST also needs a same-site session cookie from that GET. The browser flow already does this.

### Minimal Request

```json
{
  "latitude": "-32.038275",
  "longitude": "115.909398",
  "timestamp": "2025-04-12T20:10:23",
  "brands": ["Woolworths"]
}
```

### Full Request

```json
{
  "latitude": "-32.038275",
  "longitude": "115.909398",
  "timestamp": "2025-04-12T20:10:23",
  "brands": ["Woolworths", "Coles"],
  "conditions": {
    "Woolworths": ["Good Condition"],
    "Coles": ["Rusty Frame", "Damaged Wheel(s)"]
  },
  "comments": "Near the bus stop"
}
```

### Response (200 OK)

```json
{
  "status": "success",
  "message": "Log saved successfully.",
  "logData": {
    "latitude": "-32.038275",
    "longitude": "115.909398",
    "timestamp": "2025-04-12T20:10:23",
    "brands": ["Woolworths", "Coles"],
    "conditions": { ... },
    "comments": "Near the bus stop",
    "suburb": "Riverton",
    "state": "Western Australia",
    "lgaName": "City of Canning",
    "lgaEmail": "customer@canning.wa.gov.au",
    "serverTimestampUTC": "2025-04-12T12:10:30+00:00"
  }
}
```

An IGA report can also include `logData.nearestIgaStore` with the likely nearest listed store. That store is location context only.

### Error Responses

| Code | Cause                                        |
|------|----------------------------------------------|
| 400  | Missing/invalid JSON, missing required fields |
| 405  | Method not POST                               |
| 500  | Server write error                            |

All error responses follow the format:

```json
{
  "status": "error",
  "message": "Description of the error."
}
```


## Report a recent trolley again

Send the same POST to `/log_trolley.php` with `originalReportId` set to the first report's id, plus a current `timestamp`. The server reuses that trolley's saved location and brands.

```json
{
  "originalReportId": 296,
  "timestamp": "2027-01-01T14:55:00"
}
```

The trolley must still be uncollected and inside the admin recent-report age. The response `logData.originalReportId` is the first report id.

## Recent trolleys for the home map

```
GET /api_recent_reports.php
```

Returns `{ "ageDays": 14, "reports": [ ... ] }`. Each report includes `id`, coordinates, `brands`, `reportCount`, and `lastReportedUTC`. `ageDays` 0 returns an empty list.

## Read All Reports

```
GET /api_logs.php
```

Returns a JSON array of all report objects. Optional filters: `brand`, `after`, `before`, `limit`, `offset`.

### Example (cURL)

```bash
curl -s "https://sandgroper.net/trolley/api_logs.php" | python3 -m json.tool
```


## Read LGA Data

### Suburb-to-LGA Mapping

```
GET /suburb_lga_mapping.json
```

Returns: `[{"Suburb": "Armadale", "LGAKey": "City of Armadale"}, ...]`

### LGA Contact Details

```
GET /lga_contact_details.json
```

Returns: `{"City of Armadale": {"LGAFullName": "City of Armadale", "Email": "info@armadale.wa.gov.au"}, ...}`


## Quick Integration Example (JavaScript)

```javascript
'use strict';

async function submitTrolleyReport(lat, lon, brands) {
  const payload = {
    latitude: String(lat),
    longitude: String(lon),
    timestamp: new Date().toISOString().slice(0, 19),
    brands: brands
  };

  try {
    const response = await fetch('https://sandgroper.net/trolley/log_trolley.php', {
      method: 'POST',
      headers: { 'Content-Type': 'application/json' },
      body: JSON.stringify(payload)
    });
    const result = await response.json();

    if (response.ok && result.status === 'success') {
      console.log('Report saved:', result.logData);
      return result.logData;
    } else {
      console.error('Submission failed:', result.message);
      return null;
    }
  } catch (error) {
    console.error('Network error:', error);
    return null;
  }
}
```


## Accepted Values

### Brands

`Coles`, `Woolworths`, `Aldi`, `IGA`, `Kmart`, `BigW`, `Bunnings`, `Spudshed`, `Other`

### Conditions

`Good Condition`, `Needs Cleaning`, `Rusty Frame`, `Damaged Wheel(s)`, `Bent Frame`, `Broken Handle`, `Child Seat Issue`, `Other Damage`


## Notes

- **CORS:** Restricted to `sandgroper.net`
- **CSRF:** POST requires `X-CSRF-Token` from `GET /log_trolley.php` and the matching session cookie
- **Rate limiting:** Client cookie cap (20 per 12 hours) plus a server hashed-IP limit
- **Geocoding:** Server enriches with suburb/state/LGA via Nominatim; may return `null` if rate-limited by Nominatim. Report again skips a new geocode and copies the original suburb, state, and LGA
- **Storage:** Reports are saved in SQLite (`trolley_data.db`). Public reads use `api_logs.php` and `api_recent_reports.php`
- **No reporter accounts:** Submitting a report needs the CSRF session token. Admin tools use a separate login
