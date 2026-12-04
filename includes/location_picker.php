<?php
// Map-based location field. Click the map (or drag the pin, or use "my location") and the latitude/longitude
// inputs fill in; typing numbers moves the pin. Uses Leaflet + OpenStreetMap tiles: no API key needed.
// Returns the HTML for the field group. Call location_picker_head() once inside <head>, and include
// location_picker_scripts() before </body>.

function location_picker_head($root = '../')
{
    return '    <link rel="stylesheet" href="https://unpkg.com/leaflet@1.9.4/dist/leaflet.css">' . "\n";
}

function location_picker_scripts($root = '../')
{
    return '    <script src="https://unpkg.com/leaflet@1.9.4/dist/leaflet.js"></script>' . "\n"
         . '    <script src="' . $root . 'js/location_picker.js"></script>' . "\n";
}

function render_location_picker($lat, $lng, $required = false)
{
    $latValue = htmlspecialchars((string)$lat, ENT_QUOTES, 'UTF-8');
    $lngValue = htmlspecialchars((string)$lng, ENT_QUOTES, 'UTF-8');
    $req = $required ? ' required' : '';
    $star = $required ? ' *' : '';
    return <<<HTML
            <div class="form-group">
                <label id="location-label">Location{$star}</label>
                <p style="font-size: 0.9rem; color: #666; margin: 0 0 0.5rem;">Click the map to place the pin (you can drag it), or use your current location.</p>
                <div id="location-map" role="application" aria-labelledby="location-label" style="height: 320px; border-radius: 8px; border: 1px solid #ddd;"></div>
                <button type="button" id="use-my-location" class="btn btn-small" style="margin-top: 0.5rem;">Use my current location</button>
                <div style="display: flex; gap: 0.5rem; margin-top: 0.5rem;">
                    <div style="flex: 1;">
                        <label for="latitude">Latitude</label>
                        <input type="number" step="any" id="latitude" name="latitude" min="-90" max="90" value="{$latValue}"{$req}>
                    </div>
                    <div style="flex: 1;">
                        <label for="longitude">Longitude</label>
                        <input type="number" step="any" id="longitude" name="longitude" min="-180" max="180" value="{$lngValue}"{$req}>
                    </div>
                </div>
            </div>
HTML;
}
