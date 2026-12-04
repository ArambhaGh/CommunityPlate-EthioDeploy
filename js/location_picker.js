// Click-to-pick location for forms. Expects #location-map, #latitude, #longitude and optionally #use-my-location.
(function () {
    var mapEl = document.getElementById('location-map');
    var latInput = document.getElementById('latitude');
    var lngInput = document.getElementById('longitude');
    if (!mapEl || !latInput || !lngInput) return;

    if (typeof L === 'undefined') {
        // Leaflet could not load (offline): the number inputs still work on their own.
        mapEl.style.display = 'none';
        return;
    }

    var DEFAULT_CENTER = [12.9716, 77.5946]; // Bengaluru
    var marker = null;

    function validPair(lat, lng) {
        return isFinite(lat) && isFinite(lng) && lat >= -90 && lat <= 90 && lng >= -180 && lng <= 180;
    }

    var startLat = parseFloat(latInput.value);
    var startLng = parseFloat(lngInput.value);
    var hasStart = validPair(startLat, startLng);

    var map = L.map(mapEl).setView(hasStart ? [startLat, startLng] : DEFAULT_CENTER, hasStart ? 15 : 11);
    L.tileLayer('https://{s}.tile.openstreetmap.org/{z}/{x}/{y}.png', {
        attribution: '&copy; OpenStreetMap contributors',
        maxZoom: 19
    }).addTo(map);

    function placeMarker(lat, lng) {
        if (marker) {
            marker.setLatLng([lat, lng]);
            return;
        }
        marker = L.marker([lat, lng], { draggable: true }).addTo(map);
        marker.on('dragend', function () {
            var p = marker.getLatLng();
            setPoint(p.lat, p.lng, false);
        });
    }

    function setPoint(lat, lng, pan) {
        // Normalise longitude if the user panned the world map around the antimeridian.
        lng = ((lng + 180) % 360 + 360) % 360 - 180;
        latInput.value = lat.toFixed(6);
        lngInput.value = lng.toFixed(6);
        placeMarker(lat, lng);
        if (pan) map.setView([lat, lng], Math.max(map.getZoom(), 15));
    }

    if (hasStart) placeMarker(startLat, startLng);

    map.on('click', function (e) { setPoint(e.latlng.lat, e.latlng.lng, false); });

    function onTyped() {
        var lat = parseFloat(latInput.value);
        var lng = parseFloat(lngInput.value);
        if (validPair(lat, lng)) {
            placeMarker(lat, lng);
            map.setView([lat, lng], Math.max(map.getZoom(), 15));
        }
    }
    latInput.addEventListener('change', onTyped);
    lngInput.addEventListener('change', onTyped);

    var geoButton = document.getElementById('use-my-location');
    if (geoButton) {
        if (!navigator.geolocation) {
            geoButton.style.display = 'none';
        } else {
            geoButton.addEventListener('click', function () {
                geoButton.disabled = true;
                navigator.geolocation.getCurrentPosition(function (pos) {
                    setPoint(pos.coords.latitude, pos.coords.longitude, true);
                    geoButton.disabled = false;
                }, function () {
                    alert('Could not get your location. Please click the map instead.');
                    geoButton.disabled = false;
                }, { enableHighAccuracy: true, timeout: 10000 });
            });
        }
    }
})();
