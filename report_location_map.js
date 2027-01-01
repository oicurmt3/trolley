/**
 * Report-form OpenStreetMap picker.
 * Places a draggable trolley pin and writes lat/lon into the hidden form fields.
 */
(function (global) {
    'use strict';

    var PERTH_CENTER = [-31.9523, 115.8613];
    var DEFAULT_ZOOM = 12;
    var PIN_ZOOM = 17;
    var WA_BOUNDS = { latMin: -35.5, latMax: -13.5, lonMin: 112.5, lonMax: 129.5 };

    var map = null;
    var trolleyMarker = null;
    var recentLayer = null;
    var onChange = null;
    var onReportAgain = null;
    var brandMeta = {
        Coles: { abbr: 'CO', cls: 'recent-brand-coles' },
        Woolworths: { abbr: 'WO', cls: 'recent-brand-woolworths' },
        Aldi: { abbr: 'AL', cls: 'recent-brand-aldi' },
        IGA: { abbr: 'IG', cls: 'recent-brand-iga' },
        Kmart: { abbr: 'KM', cls: 'recent-brand-kmart' },
        BigW: { abbr: 'BI', cls: 'recent-brand-bigw' },
        Bunnings: { abbr: 'BU', cls: 'recent-brand-bunnings' },
        Spudshed: { abbr: 'SP', cls: 'recent-brand-spudshed' },
        Other: { abbr: 'OT', cls: 'recent-brand-other' }
    };

    function isInsideWa(lat, lng) {
        return lat >= WA_BOUNDS.latMin && lat <= WA_BOUNDS.latMax &&
            lng >= WA_BOUNDS.lonMin && lng <= WA_BOUNDS.lonMax;
    }

    function formatCoord(value) {
        return Number(value).toFixed(6);
    }

    function notifyChange(lat, lng, source) {
        if (typeof onChange === 'function') {
            onChange({
                latitude: formatCoord(lat),
                longitude: formatCoord(lng),
                insideWa: isInsideWa(lat, lng),
                source: source || 'map'
            });
        }
    }

    function ensureMarker(lat, lng) {
        var latlng = L.latLng(lat, lng);
        if (!trolleyMarker) {
            trolleyMarker = L.marker(latlng, {
                draggable: true,
                autoPan: true,
                bubblingMouseEvents: false,
                title: 'Trolley location',
                alt: 'Trolley location'
            }).addTo(map);
            trolleyMarker.bindPopup('Drag the pin onto the trolley');
            var syncDraggedPin = function () {
                var pos = trolleyMarker.getLatLng();
                notifyChange(pos.lat, pos.lng, 'drag');
            };
            trolleyMarker.on('drag', syncDraggedPin);
            trolleyMarker.on('dragend', syncDraggedPin);
        } else {
            trolleyMarker.setLatLng(latlng);
        }
        return trolleyMarker;
    }

    function setTrolleyLocation(lat, lng, options) {
        if (!map) {
            return;
        }
        options = options || {};
        ensureMarker(lat, lng);
        var requestedZoom = typeof options.zoom === 'number' ? options.zoom : PIN_ZOOM;
        var zoom = Math.max(map.getZoom(), requestedZoom);
        if (options.pan !== false) {
            map.setView([lat, lng], zoom, { animate: options.animate !== false });
        }
        if (options.notify !== false) {
            notifyChange(lat, lng, options.source || 'map');
        }
        setTimeout(function () {
            map.invalidateSize();
        }, 50);
    }

    function escapeHtml(value) {
        return String(value == null ? '' : value)
            .replace(/&/g, '&amp;')
            .replace(/</g, '&lt;')
            .replace(/>/g, '&gt;')
            .replace(/"/g, '&quot;')
            .replace(/'/g, '&#39;');
    }

    function formatPopupDate(value) {
        if (!value) {
            return '';
        }
        var date = new Date(value);
        if (isNaN(date.getTime())) {
            return '';
        }
        return date.toLocaleDateString('en-AU', {
            timeZone: 'Australia/Perth',
            day: '2-digit',
            month: '2-digit',
            year: 'numeric'
        });
    }

    function reportedDateLabels(report) {
        var source = Array.isArray(report.reportedAt) && report.reportedAt.length
            ? report.reportedAt
            : [report.lastReportedUTC || report.serverTimestampUTC];
        var labels = [];
        source.forEach(function (value) {
            var label = formatPopupDate(value);
            if (label) {
                labels.push(label);
            }
        });
        return labels;
    }

    function primaryBrand(brands) {
        if (!Array.isArray(brands) || brands.length === 0) {
            return 'Other';
        }
        return brandMeta[brands[0]] ? brands[0] : 'Other';
    }

    function recentIcon(report) {
        var brand = primaryBrand(report.brands);
        var meta = brandMeta[brand];
        var count = Number(report.reportCount) || 1;
        var countHtml = count > 1
            ? '<span class="recent-trolley-count">' + escapeHtml(String(count)) + '</span>'
            : '';
        return L.divIcon({
            className: 'recent-trolley-icon',
            html: '<span class="recent-trolley-marker ' + meta.cls + '">' + escapeHtml(meta.abbr) + countHtml + '</span>',
            iconSize: [36, 36],
            iconAnchor: [18, 18],
            popupAnchor: [0, -16]
        });
    }

    function popupHtml(report) {
        var brands = Array.isArray(report.brands) ? report.brands.map(escapeHtml).join(', ') : 'Unknown';
        var dates = reportedDateLabels(report);
        var count = dates.length || Number(report.reportCount) || 1;
        var html = '<div class="recent-trolley-popup">';
        html += '<b>Brand(s):</b> ' + brands + '<br>';
        html += '<b>Reported ' + escapeHtml(String(count)) + (count === 1 ? ' time' : ' times') + ':</b>';
        if (dates.length) {
            html += ' ' + dates.map(escapeHtml).join(', ');
        }
        html += '<button type="button" class="recent-report-again" data-report-id="' + escapeHtml(String(report.id)) + '">Report again</button>';
        html += '</div>';
        return html;
    }

    function setRecentReports(reports) {
        if (!map) {
            return;
        }
        if (recentLayer) {
            map.removeLayer(recentLayer);
            recentLayer = null;
        }
        if (!Array.isArray(reports) || reports.length === 0) {
            return;
        }
        recentLayer = typeof L.markerClusterGroup === 'function'
            ? L.markerClusterGroup({ showCoverageOnHover: false, maxClusterRadius: 42 })
            : L.layerGroup();
        reports.forEach(function (report) {
            var lat = parseFloat(report.latitude);
            var lon = parseFloat(report.longitude);
            if (isNaN(lat) || isNaN(lon)) {
                return;
            }
            var marker = L.marker([lat, lon], {
                icon: recentIcon(report),
                keyboard: true,
                title: 'Recent trolley report',
                bubblingMouseEvents: false
            });
            marker.bindPopup(popupHtml(report));
            marker.on('popupopen', function (event) {
                var popupEl = event.popup.getElement();
                if (!popupEl) {
                    return;
                }
                L.DomEvent.disableClickPropagation(popupEl);
                var button = popupEl.querySelector('.recent-report-again');
                if (!button || button.dataset.bound === '1') {
                    return;
                }
                button.dataset.bound = '1';
                button.addEventListener('click', function () {
                    if (button.dataset.confirm !== '1') {
                        button.dataset.confirm = '1';
                        button.textContent = 'Confirm report again';
                        return;
                    }
                    if (typeof onReportAgain !== 'function') {
                        return;
                    }
                    button.disabled = true;
                    button.textContent = 'Saving...';
                    Promise.resolve(onReportAgain(report)).then(function () {
                        map.closePopup();
                    }).catch(function () {
                        button.disabled = false;
                        button.dataset.confirm = '1';
                        button.textContent = 'Confirm report again';
                    });
                });
            });
            recentLayer.addLayer(marker);
        });
        map.addLayer(recentLayer);
        if (trolleyMarker) {
            trolleyMarker.setZIndexOffset(800);
        }
    }

    function initReportLocationMap(config) {
        config = config || {};
        onChange = config.onChange || null;
        onReportAgain = config.onReportAgain || null;

        var container = document.getElementById(config.mapId || 'report-location-map');
        if (!container || typeof L === 'undefined') {
            console.warn('initReportLocationMap: map container or Leaflet missing');
            return null;
        }

        if (L.Icon && L.Icon.Default) {
            L.Icon.Default.imagePath = 'https://unpkg.com/leaflet@1.9.4/dist/images/';
        }

        map = L.map(container, {
            scrollWheelZoom: true,
            tap: true
        }).setView(PERTH_CENTER, DEFAULT_ZOOM);

        L.tileLayer('https://{s}.tile.openstreetmap.org/{z}/{x}/{y}.png', {
            maxZoom: 19,
            attribution: '&copy; <a href="https://www.openstreetmap.org/copyright">OpenStreetMap</a> contributors'
        }).addTo(map);

        map.on('click', function (event) {
            var target = event.originalEvent && event.originalEvent.target;
            if (target && typeof target.closest === 'function' &&
                target.closest('.recent-trolley-icon, .recent-trolley-marker, .marker-cluster, .leaflet-popup, .leaflet-control')) {
                return;
            }
            setTrolleyLocation(event.latlng.lat, event.latlng.lng, { source: 'tap', pan: false });
        });

        if (typeof attachMapMyLocationControl === 'function') {
            attachMapMyLocationControl(map, {
                locateZoom: PIN_ZOOM,
                onLocated: function (lat, lng) {
                    setTrolleyLocation(lat, lng, { source: 'gps', pan: true, zoom: PIN_ZOOM });
                }
            });
        }

        var refresh = function () { map.invalidateSize(); };
        requestAnimationFrame(refresh);
        setTimeout(refresh, 200);
        window.addEventListener('resize', refresh);

        if (Array.isArray(config.recentReports)) {
            setRecentReports(config.recentReports);
        }

        return {
            map: map,
            setTrolleyLocation: setTrolleyLocation,
            setRecentReports: setRecentReports
        };
    }

    global.initReportLocationMap = initReportLocationMap;
    global.setReportTrolleyLocation = setTrolleyLocation;
    global.setReportRecentReports = setRecentReports;
})(typeof window !== 'undefined' ? window : this);
