/* Karte der Registry-Einträge (map.php). Leaflet + MarkerCluster liegen lokal in assets/leaflet. */
(function () {
    'use strict';
    var el = document.getElementById('registryMap');
    var dataEl = document.getElementById('mapData');
    if (!el || !dataEl || typeof L === 'undefined') { return; }

    var data = JSON.parse(dataEl.textContent || '{}');
    var map = L.map(el, { scrollWheelZoom: true }).setView([46.8, 8.2], 8);
    L.tileLayer(data.tileUrl, { maxZoom: 19, attribution: data.attribution }).addTo(map);

    var group = (typeof L.markerClusterGroup === 'function') ? L.markerClusterGroup({ showCoverageOnHover: false }) : L.layerGroup();
    var bounds = [];
    var markers = {};

    function node(tag, text, cls) {
        var n = document.createElement(tag);
        if (cls) { n.className = cls; }
        if (text !== undefined) { n.textContent = text; }
        return n;
    }

    // Popup aus DOM-Knoten (textContent) statt HTML-Strings: keine Injection über Namen/Adressen.
    function popup(p) {
        var box = node('div', undefined, 'map-popup');
        p.names.forEach(function (n) {
            var row = node('div', undefined, 'map-popup-name');
            var a = node('a', n.name || n.did);
            a.href = data.explorerUrl + encodeURIComponent(n.name || n.did);
            a.title = data.labels.open;
            row.appendChild(a);
            box.appendChild(row);
        });
        box.appendChild(node('div', p.address, 'map-popup-line'));
        box.appendChild(node('div', data.labels.uid + ': ' + p.uid, 'map-popup-line'));
        if (p.approx) { box.appendChild(node('div', data.labels.approx, 'map-popup-approx')); }
        return box;
    }

    data.points.forEach(function (p) {
        var m = L.marker([p.lat, p.lon], { title: p.names.map(function (n) { return n.name; }).join(', ') });
        m.bindPopup(function () { return popup(p); });
        group.addLayer(m);
        markers[String(p.uid).replace(/\D/g, '')] = { marker: m, lat: p.lat, lon: p.lon };
        bounds.push([p.lat, p.lon]);
    });
    group.addTo(map);

    // ?focus=<UID>: auf diese Firma zoomen und ihr Popup öffnen (Link aus der Tabelle).
    var target = data.focus ? markers[data.focus] : null;
    if (target) {
        map.setView([target.lat, target.lon], 17);
        if (typeof group.zoomToShowLayer === 'function') {
            group.zoomToShowLayer(target.marker, function () { target.marker.openPopup(); });
        } else {
            target.marker.openPopup();
        }
    } else if (bounds.length > 0) {
        map.fitBounds(bounds, { padding: [30, 30], maxZoom: 14 });
    }
}());
