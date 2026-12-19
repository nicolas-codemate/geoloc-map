import { Controller } from '@hotwired/stimulus';

const TILE_URL = 'https://tile.openstreetmap.org/{z}/{x}/{y}.png';
const TILE_ATTRIBUTION = '© <a href="https://www.openstreetmap.org/copyright">OpenStreetMap</a>';
const COORDINATE_DECIMALS = 7;
const COORDINATE_PAIR_PATTERN = /^\s*(-?\d+(?:\.\d+)?)\s*[,;\s]\s*(-?\d+(?:\.\d+)?)\s*$/;
const LOAD_FAILURE_MESSAGE = "La carte n'a pas pu se charger. Saisissez la latitude, la longitude et le niveau de zoom.";

function readNumber(field) {
    const value = Number.parseFloat(field.value);

    return Number.isFinite(value) ? value : null;
}

export default class extends Controller {
    static targets = ['picker', 'status', 'map', 'latitudeField', 'longitudeField', 'zoomLevelField'];

    leafletMap = null;
    isUpdatingFromFields = false;
    // Leaflet ends a change of the map size with a moveend whose center is off by a fraction of a pixel: nobody chose it.
    isNextMoveEndCausedByResize = false;

    async connect() {
        let leaflet;
        try {
            [leaflet] = await Promise.all([import('leaflet'), import('leaflet/dist/leaflet.min.css')]);
        } catch {
            this.statusTarget.textContent = LOAD_FAILURE_MESSAGE;
            return;
        }

        if (!this.element.isConnected) {
            return;
        }

        this.startMap(leaflet);
    }

    disconnect() {
        this.leafletMap?.remove();
        this.leafletMap = null;
    }

    startMap(leaflet) {
        const fallbackCenter = [
            Number.parseFloat(this.pickerTarget.dataset.fallbackLatitude),
            Number.parseFloat(this.pickerTarget.dataset.fallbackLongitude),
        ];
        const fallbackZoomLevel = Number.parseInt(this.pickerTarget.dataset.fallbackZoomLevel, 10);

        const map = leaflet.map(this.mapTarget, {
            center: this.readCenter() ?? fallbackCenter,
            zoom: this.readZoomLevel() ?? fallbackZoomLevel,
            minZoom: this.minimumZoomLevel(),
            maxZoom: this.maximumZoomLevel(),
            zoomControl: false,
        });
        leaflet.control.zoom({ zoomInTitle: 'Zoomer', zoomOutTitle: 'Dézoomer' }).addTo(map);
        map.attributionControl.setPrefix('<a href="https://leafletjs.com">Leaflet</a>');
        this.statusTarget.remove();

        // The administration sends no referrer, and the tile server refuses requests without one.
        leaflet.tileLayer(TILE_URL, { attribution: TILE_ATTRIBUTION, referrerPolicy: 'strict-origin-when-cross-origin' }).addTo(map);

        map.on('resize', () => {
            this.isNextMoveEndCausedByResize = true;
        });
        map.on('moveend', () => this.writeCenterToFields(map));

        this.leafletMap = map;
    }

    writeCenterToFields(map) {
        if (this.isUpdatingFromFields) {
            return;
        }

        if (this.isNextMoveEndCausedByResize) {
            this.isNextMoveEndCausedByResize = false;
            return;
        }

        const center = map.getCenter().wrap();
        this.writeField(this.latitudeFieldTarget, center.lat.toFixed(COORDINATE_DECIMALS));
        this.writeField(this.longitudeFieldTarget, center.lng.toFixed(COORDINATE_DECIMALS));
        this.writeField(this.zoomLevelFieldTarget, String(map.getZoom()));
    }

    followFields() {
        const center = this.readCenter();
        const zoomLevel = this.readZoomLevel();
        if (this.leafletMap === null || center === null || zoomLevel === null) {
            return;
        }

        this.isUpdatingFromFields = true;
        this.leafletMap.setView(center, zoomLevel, { animate: false });
        this.isUpdatingFromFields = false;
    }

    fillBothFieldsFromPaste(pasteEvent) {
        const pastedText = pasteEvent.clipboardData?.getData('text') ?? '';
        const coordinatePair = this.parseCoordinatePair(pastedText);
        if (coordinatePair === null) {
            return;
        }

        pasteEvent.preventDefault();
        this.writeField(this.latitudeFieldTarget, coordinatePair.latitudeText);
        this.writeField(this.longitudeFieldTarget, coordinatePair.longitudeText);
        this.longitudeFieldTarget.dispatchEvent(new Event('change', { bubbles: true }));
    }

    writeField(field, value) {
        if (field.value === value) {
            return;
        }

        field.value = value;
        field.dispatchEvent(new Event('input', { bubbles: true }));
    }

    parseCoordinatePair(text) {
        const match = COORDINATE_PAIR_PATTERN.exec(text);
        if (match === null) {
            return null;
        }

        const [, latitudeText, longitudeText] = match;
        if (!this.isWithinCoordinateBounds(Number.parseFloat(latitudeText), Number.parseFloat(longitudeText))) {
            return null;
        }

        return { latitudeText, longitudeText };
    }

    isWithinCoordinateBounds(latitude, longitude) {
        return Math.abs(latitude) <= Number(this.latitudeFieldTarget.max) && Math.abs(longitude) <= Number(this.longitudeFieldTarget.max);
    }

    readCenter() {
        const latitude = readNumber(this.latitudeFieldTarget);
        const longitude = readNumber(this.longitudeFieldTarget);
        if (latitude === null || longitude === null || !this.isWithinCoordinateBounds(latitude, longitude)) {
            return null;
        }

        return [latitude, longitude];
    }

    readZoomLevel() {
        const zoomLevel = readNumber(this.zoomLevelFieldTarget);
        if (zoomLevel === null) {
            return null;
        }

        return Math.min(this.maximumZoomLevel(), Math.max(this.minimumZoomLevel(), Math.round(zoomLevel)));
    }

    minimumZoomLevel() {
        return Number(this.zoomLevelFieldTarget.min);
    }

    maximumZoomLevel() {
        return Number(this.zoomLevelFieldTarget.max);
    }
}
