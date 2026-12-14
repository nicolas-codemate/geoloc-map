const TILE_URL = 'https://tile.openstreetmap.org/{z}/{x}/{y}.png';
const TILE_ATTRIBUTION = '© <a href="https://www.openstreetmap.org/copyright">OpenStreetMap</a>';
const COORDINATE_DECIMALS = 7;
const MINIMUM_ZOOM_LEVEL = 0;
const MAXIMUM_ZOOM_LEVEL = 19;
const MAXIMUM_LATITUDE = 90;
const MAXIMUM_LONGITUDE = 180;
const COORDINATE_PAIR_PATTERN = /^\s*(-?\d+(?:\.\d+)?)\s*[,;\s]\s*(-?\d+(?:\.\d+)?)\s*$/;
const LOAD_FAILURE_MESSAGE = "La carte n'a pas pu se charger. Saisissez la latitude, la longitude et le niveau de zoom.";

function readNumber(field) {
    const value = Number.parseFloat(field.value);

    return Number.isFinite(value) ? value : null;
}

function isWithinCoordinateBounds(latitude, longitude) {
    return Math.abs(latitude) <= MAXIMUM_LATITUDE && Math.abs(longitude) <= MAXIMUM_LONGITUDE;
}

function readCenter(latitudeField, longitudeField) {
    const latitude = readNumber(latitudeField);
    const longitude = readNumber(longitudeField);
    if (latitude === null || longitude === null || !isWithinCoordinateBounds(latitude, longitude)) {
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

function parseCoordinatePair(text) {
    const match = COORDINATE_PAIR_PATTERN.exec(text);
    if (match === null) {
        return null;
    }

    const [, latitudeText, longitudeText] = match;
    if (!isWithinCoordinateBounds(Number.parseFloat(latitudeText), Number.parseFloat(longitudeText))) {
        return null;
    }

    return { latitudeText, longitudeText };
}

function listenToCoordinatePairPaste(latitudeField, longitudeField) {
    const fillBothFieldsFromPaste = (event) => {
        const pastedText = event.clipboardData?.getData('text') ?? '';
        const coordinatePair = parseCoordinatePair(pastedText);
        if (coordinatePair === null) {
            return;
        }

        event.preventDefault();
        writeField(latitudeField, coordinatePair.latitudeText);
        writeField(longitudeField, coordinatePair.longitudeText);
        longitudeField.dispatchEvent(new Event('change', { bubbles: true }));
    };

    latitudeField.addEventListener('paste', fillBothFieldsFromPaste);
    longitudeField.addEventListener('paste', fillBothFieldsFromPaste);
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

    const fallbackCenter = [
        Number.parseFloat(pickerElement.dataset.fallbackLatitude),
        Number.parseFloat(pickerElement.dataset.fallbackLongitude),
    ];
    const fallbackZoomLevel = Number.parseInt(pickerElement.dataset.fallbackZoomLevel, 10);

    listenToCoordinatePairPaste(latitudeField, longitudeField);

    const statusElement = pickerElement.querySelector('[data-map-center-picker-status]');

    let leaflet;
    try {
        [leaflet] = await Promise.all([import('leaflet'), import('leaflet/dist/leaflet.min.css')]);
    } catch {
        if (statusElement) {
            statusElement.textContent = LOAD_FAILURE_MESSAGE;
        }
        return;
    }

    const map = leaflet.map(pickerElement.querySelector('.center-picker-map'), {
        center: readCenter(latitudeField, longitudeField) ?? fallbackCenter,
        zoom: readZoomLevel(zoomLevelField) ?? fallbackZoomLevel,
        minZoom: MINIMUM_ZOOM_LEVEL,
        maxZoom: MAXIMUM_ZOOM_LEVEL,
        zoomControl: false,
    });
    leaflet.control.zoom({ zoomInTitle: 'Zoomer', zoomOutTitle: 'Dézoomer' }).addTo(map);
    map.attributionControl.setPrefix('<a href="https://leafletjs.com">Leaflet</a>');
    statusElement?.remove();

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
