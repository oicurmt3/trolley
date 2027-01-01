# Deployment Guide -- WA Trolley Report

**Target Environment:** Shared hosting (Apache) with PHP 8+
**Current Production URL:** `https://sandgroper.net/trolley/`


## Prerequisites

- Web server with PHP 8+ (Apache recommended; nginx with PHP-FPM also works)
- `file_get_contents()` enabled for external URLs (for Nominatim API calls)
- `allow_url_fopen = On` in `php.ini`
- SSL/TLS certificate (HTTPS required for Geolocation API in modern browsers)
- Write permissions on the deployment directory for PHP process


## Step 1: Upload Files

Upload all project files to your target directory. The expected structure is:

```
/public_html/trolley/          (or equivalent webroot subdirectory)
|-- index.html
|-- log_trolley.php
|-- view_logs.php
|-- map_view.html
|-- map_brand.html
|-- iga_store_layer.js
|-- iga_wa_stores.json
|-- coles_wa_stores.json
|-- woolworths_wa_stores.json
|-- aldi_wa_stores.json
|-- spudshed_wa_stores.json
|-- kmart_wa_stores.json
|-- bunnings_wa_stores.json
|-- bigw_wa_stores.json
|-- api_logs.php
|-- api_recent_reports.php
|-- report_location_map.js
|-- map_mouse_pan.js
|-- trolley_data.db
|-- suburb_lga_mapping.json
|-- lga_contact_details.json
|-- lga_emails.json
|-- privacy.html
|-- terms.html
|-- faq.html
```

All paths in the application are relative, so the app will work in any subdirectory.


## Step 2: Set File Permissions

The PHP process needs to read and write the SQLite database and read the mapping files.

```bash
# Make the trolley directory writable (for error_log)
chmod 755 /path/to/trolley/

# SQLite database -- read/write for PHP, blocked from the web by .htaccess
chmod 664 /path/to/trolley/trolley_data.db

# Mapping files -- read-only
chmod 644 /path/to/trolley/suburb_lga_mapping.json
chmod 644 /path/to/trolley/lga_contact_details.json
chmod 644 /path/to/trolley/lga_emails.json

# PHP files -- readable/executable
chmod 644 /path/to/trolley/log_trolley.php
chmod 644 /path/to/trolley/view_logs.php
```

On shared hosting (cPanel), the user and PHP process typically run as the same user, so `644` for all files and `755` for the directory is usually sufficient.


## Step 3: Initialise the Data File

On a fresh deploy, the first submission creates `trolley_data.db`. On an existing site, leave the live database in place and do not upload a local copy over it.


## Step 4: Verify PHP Configuration

Check that the following PHP settings are active:

```php
// Required
allow_url_fopen = On          // For Nominatim API calls
date.timezone = "UTC"         // Recommended for consistent timestamps

// Recommended
display_errors = Off          // Do not expose errors to users
log_errors = On               // Log to error_log file
error_log = /path/to/trolley/error_log
```

If you cannot modify `php.ini`, you can set these at runtime in `log_trolley.php` (before any output):

```php
ini_set('display_errors', 0);
ini_set('log_errors', 1);
```


## Step 5: Verify Nominatim Compliance

The app uses OpenStreetMap's Nominatim API for reverse geocoding. Nominatim has strict usage policies:

- **Maximum 1 request per second** (this app makes 1 request per form submission)
- **Must include a valid User-Agent** with contact details
- **No heavy usage from shared hosting IP ranges** without prior arrangement

The User-Agent is set in `log_trolley.php`:

```php
$nominatimUserAgent = 'TrolleyReportApp/1.3 (sandgroper.net; admin@sandgroper.net)';
```

Update the domain and email to match your deployment. If Nominatim blocks your IP (403/509 errors), consider:

1. Implementing a local geocoding cache
2. Using a self-hosted Nominatim instance
3. Switching to an alternative geocoding API (e.g., LocationIQ, Google Geocoding API)


## Step 6: HTTPS Requirement

Modern browsers require HTTPS for the Geolocation API. Ensure your server has a valid SSL certificate.

If using shared hosting, most providers offer free SSL via Let's Encrypt / AutoSSL.

If using Apache, ensure the SSL module is loaded and force HTTPS redirect:

```apache
# .htaccess
RewriteEngine On
RewriteCond %{HTTPS} off
RewriteRule ^(.*)$ https://%{HTTP_HOST}%{REQUEST_URI} [L,R=301]
```


## Step 7: Test the Deployment

1. **Report form:** Navigate to `https://yourdomain.com/trolley/index.html`
   - Verify GPS capture works (requires HTTPS and location permission)
   - Submit a test report and confirm success message
   - Check that `trolley_logs.json` contains the new entry

2. **Log viewer:** Navigate to `https://yourdomain.com/trolley/view_logs.php`
   - Verify the table loads and displays entries
   - Test sorting and pagination

3. **Map view:** Navigate to `https://yourdomain.com/trolley/map_view.html`
   - Verify markers appear on the Leaflet map
   - Test popup content and marker clustering

4. **Email prompt:** Submit a report and verify the email modal appears
   - Test a `mailto:` link opens your email client
   - Verify manual copy fallback works

5. **Error log:** Check `error_log` for any PHP warnings (especially Nominatim 403s)


## Step 8: Optional -- Apache Configuration

### Restrict Direct Access to Log File

You may want to prevent direct browsing of certain files:

```apache
# .htaccess
<FilesMatch "^(error_log|lga_emails\.json)$">
    Order deny,allow
    Deny from all
</FilesMatch>
```

**Note:** Public pages read reports from `api_logs.php` and `api_recent_reports.php`. Keep `trolley_data.db` blocked from the web.

### Enable Compression

```apache
<IfModule mod_deflate.c>
    AddOutputFilterByType DEFLATE application/json text/html text/css application/javascript
</IfModule>
```

### Cache Control

```apache
<FilesMatch "\.(html|css|js)$">
    Header set Cache-Control "public, max-age=3600"
</FilesMatch>
<FilesMatch "\.(html|php)$">
    Header set Cache-Control "no-cache, must-revalidate"
</FilesMatch>
```


## Troubleshooting

| Symptom                                   | Likely Cause                                          | Fix                                                    |
|-------------------------------------------|-------------------------------------------------------|--------------------------------------------------------|
| GPS says "Permission denied"              | HTTPS not configured or user denied permission         | Ensure HTTPS is active; user must grant location access |
| Submissions fail with 500 error            | `trolley_data.db` not writable                         | Check file/directory permissions                        |
| Suburb/State/LGA are null in responses     | Nominatim API blocked (403/509)                        | Check error_log; comply with Nominatim usage policy     |
| Map shows no markers                       | `api_logs.php` failed or the database is empty         | Check the API response and `trolley_data.db`            |
| Email links do not open                    | No `mailto:` handler on device                         | Manual copy fallback is provided in the modal           |
| Brand maps show no data                    | No reports for that brand                              | Expected behaviour for brands with zero reports         |
| Home map shows no recent badges            | Admin recent age is 0, or no uncollected recent reports | Check admin Logs settings and `api_recent_reports.php` |


## Production Hardening Checklist

- [ ] Confirm CORS stays limited to sandgroper.net
- [ ] Enable HTTPS redirect via `.htaccess` or server config
- [ ] Set `display_errors = Off` in PHP
- [ ] Confirm server-side rate limiting and the CSRF token are active
- [ ] Set up automated backup for `trolley_data.db`
- [ ] Monitor `error_log` for Nominatim blocks
- [ ] Consider Content Security Policy (CSP) headers
- [ ] Restrict direct access to `error_log` and `lga_emails.json`
- [ ] Update Nominatim User-Agent to match your domain/contact
