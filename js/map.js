let map;
let markers = [];

function initMap() {
    map = L.map('map').setView([12.9716, 77.5946], 12); // fallback centre: Bengaluru
    
    L.tileLayer('https://{s}.tile.openstreetmap.org/{z}/{x}/{y}.png', {
        attribution: '&copy; <a href="https://www.openstreetmap.org/copyright">OpenStreetMap</a> contributors'
    }).addTo(map);
    
    loadDonationMarkers();
}

function loadDonationMarkers() {
    markers.forEach(marker => map.removeLayer(marker));
    markers = [];
    
    if (typeof donations === 'undefined') return;
    
    donations.forEach(donation => {
        const lat = parseFloat(donation.latitude);
        const lng = parseFloat(donation.longitude);
        // Donors without valid coordinates still appear in the list view, but are not pinned to a made-up place.
        if (isNaN(lat) || isNaN(lng)) return;
        
        const dietaryLabels = [];
        if (donation.is_vegetarian == 1) dietaryLabels.push('Vegetarian');
        if (donation.is_vegan == 1) dietaryLabels.push('Vegan');
        if (donation.is_Non_Veg == 1) dietaryLabels.push('Non-Veg');
        if (donation.is_kosher == 1) dietaryLabels.push('Kosher');
        if (donation.is_gluten_free == 1) dietaryLabels.push('Gluten-Free');
        
        const dietaryTags = dietaryLabels.length > 0 
            ? '<div class="dietary-tags">' + dietaryLabels.map(l => '<span class="dietary-tag">' + l + '</span>').join('') + '</div>'
            : '';
        
        const ratingDisplay = donation.average_rating > 0 
            ? '<div class="rating">⭐ ' + parseFloat(donation.average_rating).toFixed(1) + ' (' + donation.total_ratings + ' reviews)</div>'
            : '';
        
        const popupContent = `
            <div style="min-width: 200px;">
                <h3 style="color: #667eea; margin-bottom: 0.5rem;">${escapeHtml(donation.business_name)}</h3>
                ${ratingDisplay}
                <p><strong>Food:</strong> ${escapeHtml(donation.description)}</p>
                ${donation.quantity_display ? '<p><strong>Quantity:</strong> ' + escapeHtml(donation.quantity_display) + '</p>' : ''}
                ${dietaryTags}
                <p><strong>Address:</strong> ${escapeHtml(donation.address)}</p>
                <p><strong>Pickup:</strong><br>${formatDateTime(donation.pickup_start_time)} to ${formatDateTime(donation.pickup_end_time)}</p>
                ${donation.deadline_display ? '<p><strong>Available until:</strong> ' + escapeHtml(donation.deadline_display) + '</p>' : ''}
            </div>
        `;
        
        const marker = L.marker([lat, lng]).addTo(map)
            .bindPopup(popupContent);
        markers.push(marker);
    });
    
    if (markers.length > 0) {
        const group = L.featureGroup(markers);
        map.fitBounds(group.getBounds().pad(0.1));
    }
}

function escapeHtml(text) {
    const map = {
        '&': '&amp;',
        '<': '&lt;',
        '>': '&gt;',
        '"': '&quot;',
        "'": '&#039;'
    };
    return String(text == null ? '' : text).replace(/[&<>"']/g, m => map[m]);
}

function formatDateTime(dateStr) {
    const date = new Date(dateStr);
    return date.toLocaleString('en-US', { 
        month: 'short', 
        day: 'numeric', 
        year: 'numeric',
        hour: 'numeric',
        minute: '2-digit'
    });
}

document.addEventListener('DOMContentLoaded', function() {
    const listViewBtn = document.getElementById('listViewBtn');
    const mapViewBtn = document.getElementById('mapViewBtn');
    const listView = document.getElementById('listView');
    const mapView = document.getElementById('mapView');
    
    if (listViewBtn && mapViewBtn) {
        listViewBtn.addEventListener('click', function() {
            listView.style.display = 'grid';
            mapView.style.display = 'none';
            listViewBtn.classList.add('active');
            mapViewBtn.classList.remove('active');
        });
        
        mapViewBtn.addEventListener('click', function() {
            listView.style.display = 'none';
            mapView.style.display = 'block';
            mapViewBtn.classList.add('active');
            listViewBtn.classList.remove('active');
            
            if (!map) {
                initMap();
            } else {
                map.invalidateSize();
            }
        });
    }
});
