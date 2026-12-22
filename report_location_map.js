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
    var onChange = null;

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

    function initReportLocationMap(config) {
        config = config || {};
        onChange = config.onChange || null;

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

        return {
            map: map,
            setTrolleyLocation: setTrolleyLocation
        };
    }

    global.initReportLocationMap = initReportLocationMap;
    global.setReportTrolleyLocation = setTrolleyLocation;
})(typeof window !== 'undefined' ? window : this);
