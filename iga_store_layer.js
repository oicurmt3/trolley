/**
 * IGA WA store overlay and nearest-store helpers.
 * Nearest store is location context only — not proof of trolley ownership.
 */
(function (global) {
    'use strict';

    function escapeHtml(text) {
        if (text === null || text === undefined) return '';
        return String(text).replace(/[&<>"']/g, function (ch) {
            return ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#039;' })[ch];
        });
    }

    function haversineKm(lat1, lon1, lat2, lon2) {
        var earthKm = 6371;
        var dLat = (lat2 - lat1) * Math.PI / 180;
        var dLon = (lon2 - lon1) * Math.PI / 180;
        var a = Math.sin(dLat / 2) * Math.sin(dLat / 2)
            + Math.cos(lat1 * Math.PI / 180) * Math.cos(lat2 * Math.PI / 180)
            * Math.sin(dLon / 2) * Math.sin(dLon / 2);
        return 2 * earthKm * Math.asin(Math.min(1, Math.sqrt(a)));
    }

    function formatDistance(km) {
        if (typeof km !== 'number' || isNaN(km)) return '';
        if (km < 1) return 'about ' + Math.round(km * 1000) + ' m';
        return 'about ' + km.toFixed(km < 10 ? 1 : 0) + ' km';
    }

    function loadStores() {
        return fetch('iga_wa_stores.json').then(function (response) {
            if (!response.ok) throw new Error('HTTP ' + response.status);
            return response.json();
        }).then(function (data) {
            var stores = data && Array.isArray(data.stores) ? data.stores : [];
            return stores.filter(function (store) {
                var lat = parseFloat(store.latitude);
                var lon = parseFloat(store.longitude);
                return store && store.name && !isNaN(lat) && !isNaN(lon);
            });
        });
    }

    function nearestStore(stores, latitude, longitude) {
        var lat = parseFloat(latitude);
        var lon = parseFloat(longitude);
        if (!Array.isArray(stores) || isNaN(lat) || isNaN(lon)) return null;
        var best = null;
        var bestKm = null;
        stores.forEach(function (store) {
            var km = haversineKm(lat, lon, parseFloat(store.latitude), parseFloat(store.longitude));
            if (bestKm === null || km < bestKm) {
                bestKm = km;
                best = store;
            }
        });
        if (!best) return null;
        return {
            name: best.name || '',
            address: best.address || '',
            suburb: best.suburb || '',
            postcode: best.postcode || null,
            latitude: parseFloat(best.latitude),
            longitude: parseFloat(best.longitude),
            distanceKm: Math.round(bestKm * 100) / 100
        };
    }

    function storePopup(store) {
        var html = '<b>' + escapeHtml(store.name || 'IGA store') + '</b>';
        var line = [store.address, store.suburb, store.postcode].filter(Boolean).join(', ');
        if (line) html += '<br>' + escapeHtml(line);
        html += '<br><i>Listed IGA store</i>';
        return html;
    }

    function addStoreLayer(map, stores) {
        var group = L.layerGroup();
        var icon = L.divIcon({
            className: 'iga-store-pin',
            html: '<span>IGA</span>',
            iconSize: [30, 30],
            iconAnchor: [15, 15],
            popupAnchor: [0, -12]
        });
        stores.forEach(function (store) {
            var lat = parseFloat(store.latitude);
            var lon = parseFloat(store.longitude);
            if (isNaN(lat) || isNaN(lon)) return;
            L.marker([lat, lon], { icon: icon, zIndexOffset: -200 })
                .bindPopup(storePopup(store))
                .addTo(group);
        });
        group.addTo(map);
        return group;
    }

    function nearestSummary(nearest) {
        if (!nearest || !nearest.name) return '';
        var parts = [nearest.name];
        if (nearest.suburb) parts.push(nearest.suburb);
        var text = parts.join(', ');
        var dist = formatDistance(nearest.distanceKm);
        if (dist) text += ' (' + dist + ')';
        return text;
    }

    global.TrolleyIgaStores = {
        loadStores: loadStores,
        nearestStore: nearestStore,
        formatDistance: formatDistance,
        addStoreLayer: addStoreLayer,
        nearestSummary: nearestSummary,
        escapeHtml: escapeHtml
    };
})(window);
