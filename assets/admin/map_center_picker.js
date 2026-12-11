const TILE_URL = 'https://tile.openstreetmap.org/{z}/{x}/{y}.png';
const TILE_ATTRIBUTION = '© <a href="https://www.openstreetmap.org/copyright">OpenStreetMap</a>';
const COORDINATE_DECIMALS = 7;
const MINIMUM_ZOOM_LEVEL = 0;
const MAXIMUM_ZOOM_LEVEL = 19;
const FALLBACK_CENTER = [46.6, 2.4];
const FALLBACK_ZOOM_LEVEL = 5;

function readNumber(field) {
    const value = Number.parseFloat(field.value);

    return Number.isFinite(value) ? value : null;
}

function readCenter(latitudeField, longitudeField) {
    const latitude = readNumber(latitudeField);
    const longitude = readNumber(longitudeField);
    if (latitude === null || longitude === null || Math.abs(latitude) > 90 || Math.abs(longitude) > 180) {
        return null;
    }

    return [latitude, longitude];
}

function readZoomLevel(zoomLevelField) {
    const zoomLevel = readNumber(zoomLevelField);
    if (zoomLevel === null) {
        return null;
    }

    return Math.min(MAXIMUM_ZOOM_LEVEL, Math.max(MINIMUM_ZOOM_LEVEL, Math.round(zoomLevel)));
}

function writeField(field, value) {
    if (field.value === value) {
        return;
    }

    field.value = value;
    field.dispatchEvent(new Event('input', { bubbles: true }));
}

async function startCenterPicker(pickerElement) {
    if (pickerElement.dataset.centerPickerStarted === 'true') {
        return;
    }
    pickerElement.dataset.centerPickerStarted = 'true';

    const latitudeField = document.getElementById(pickerElement.dataset.latitudeFieldId);
    const longitudeField = document.getElementById(pickerElement.dataset.longitudeFieldId);
    const zoomLevelField = document.getElementById(pickerElement.dataset.zoomLevelFieldId);
    if (!latitudeField || !longitudeField || !zoomLevelField) {
        return;
    }

    const [leaflet] = await Promise.all([import('leaflet'), import('leaflet/dist/leaflet.min.css')]);

    pickerElement.hidden = false;
    pickerElement.parentElement.querySelector('[data-map-center-picker-help]')?.removeAttribute('hidden');

    const map = leaflet.map(pickerElement.querySelector('.center-picker-map'), {
        center: readCenter(latitudeField, longitudeField) ?? FALLBACK_CENTER,
        zoom: readZoomLevel(zoomLevelField) ?? FALLBACK_ZOOM_LEVEL,
        minZoom: MINIMUM_ZOOM_LEVEL,
        maxZoom: MAXIMUM_ZOOM_LEVEL,
    });
    // The administration sends no referrer, and the tile server refuses requests without one.
    leaflet.tileLayer(TILE_URL, { attribution: TILE_ATTRIBUTION, referrerPolicy: 'strict-origin-when-cross-origin' }).addTo(map);

    let isUpdatingFromFields = false;
    // Leaflet ends a change of the map size with a moveend whose center is off by a fraction of a pixel: nobody chose it.
    let isNextMoveEndCausedByResize = false;

    map.on('resize', () => {
        isNextMoveEndCausedByResize = true;
    });

    map.on('moveend', () => {
        if (isUpdatingFromFields) {
            return;
        }

        if (isNextMoveEndCausedByResize) {
            isNextMoveEndCausedByResize = false;
            return;
        }

        const center = map.getCenter().wrap();
        writeField(latitudeField, center.lat.toFixed(COORDINATE_DECIMALS));
        writeField(longitudeField, center.lng.toFixed(COORDINATE_DECIMALS));
        writeField(zoomLevelField, String(map.getZoom()));
    });

    const followFields = () => {
        const center = readCenter(latitudeField, longitudeField);
        const zoomLevel = readZoomLevel(zoomLevelField);
        if (center === null || zoomLevel === null) {
            return;
        }

        isUpdatingFromFields = true;
        map.setView(center, zoomLevel, { animate: false });
        isUpdatingFromFields = false;
    };

    for (const field of [latitudeField, longitudeField, zoomLevelField]) {
        field.addEventListener('change', followFields);
    }
}

function startCenterPickersOfPage() {
    document.querySelectorAll('[data-map-center-picker]').forEach((pickerElement) => {
        startCenterPicker(pickerElement);
    });
}

// Turbo fires turbo:load after a visit, but only turbo:render when it shows a form refused by the server (422).
document.addEventListener('turbo:load', startCenterPickersOfPage);
document.addEventListener('turbo:render', startCenterPickersOfPage);
