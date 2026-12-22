/**
 * Shared report-marker ageing for trolley maps.
 * Reports at or older than the admin day count render as a red dot.
 */
(function (global) {
    'use strict';

    var ageDays = 0;
    var greyIcon = null;

    // Store pins, report markers, and clusters otherwise swallow mouse-down,
    // so a drag that starts on a pin cannot pan the map.
    if (global.L && L.Marker) {
        L.Marker.mergeOptions({ bubblingMouseEvents: true });
    }
    if (global.L && L.MarkerCluster) {
        L.MarkerCluster.mergeOptions({ bubblingMouseEvents: true });
    }

    function ensureStyle() {
        if (document.getElementById('trolley-aged-marker-style')) return;
        var style = document.createElement('style');
        style.id = 'trolley-aged-marker-style';
        style.textContent =
            '.aged-trolley-marker{background:transparent;border:0;}' +
            '.aged-trolley-marker span{display:block;width:12px;height:12px;border-radius:50%;' +
            'background:#d32f2f;border:2px solid #fff;box-shadow:0 0 2px rgba(0,0,0,0.45);box-sizing:border-box;}';
        document.head.appendChild(style);
    }

    function greyDotIcon() {
        ensureStyle();
        if (!greyIcon && global.L) {
            greyIcon = L.divIcon({
                className: 'aged-trolley-marker',
                html: '<span aria-hidden="true"></span>',
                iconSize: [16, 16],
                iconAnchor: [8, 8],
                popupAnchor: [0, -8]
            });
        }
        return greyIcon;
    }

    function parseReportDate(log) {
        var ts = log && (log.serverTimestampUTC || log.timestamp);
        if (!ts) return null;
        var date = new Date(ts);
        if (isNaN(date.getTime())) {
            date = new Date(String(ts).replace('T', ' ').replace(/-/g, '/'));
        }
        return isNaN(date.getTime()) ? null : date;
    }

    function isAgedReport(log, days) {
        var limit = (days == null) ? ageDays : days;
        limit = parseInt(limit, 10);
        if (!isFinite(limit) || limit < 1) return false;
        var date = parseReportDate(log);
        if (!date) return false;
        return (Date.now() - date.getTime()) >= (limit * 86400000);
    }

    function iconFor(log, normalIcon, days) {
        return isAgedReport(log, days) ? greyDotIcon() : normalIcon;
    }

    function setAgeDays(days) {
        var n = parseInt(days, 10);
        ageDays = (isFinite(n) && n > 0) ? n : 0;
        return ageDays;
    }

    async function loadAgeDays() {
        try {
            var response = await fetch('api_map_settings.php', { cache: 'no-store' });
            if (!response.ok) return ageDays;
            var data = await response.json();
            return setAgeDays(data && data.greyMarkerAgeDays);
        } catch (e) {
            return ageDays;
        }
    }

    global.TrolleyMarkerAge = {
        loadAgeDays: loadAgeDays,
        getAgeDays: function () { return ageDays; },
        setAgeDays: setAgeDays,
        isAgedReport: isAgedReport,
        iconFor: iconFor,
        greyDotIcon: greyDotIcon
    };
})(window);
