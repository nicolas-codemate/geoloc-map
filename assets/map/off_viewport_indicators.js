const EDGE_MARGIN = 20;
const INDICATOR_CLASS = 'map-off-viewport-indicator';

export class OffViewportIndicators {
  constructor(map, onIndicatorClick) {
    this.map = map;
    this.onIndicatorClick = onIndicatorClick;
    this.indicatorsByObjectName = new Map();

    this.container = document.createElement('div');
    this.container.className = 'map-off-viewport-indicators';
    map.getContainer().appendChild(this.container);
  }

  update(markers) {
    const mapSize = this.map.getSize();
    const markersOutsideView = markers.filter((marker) => !this.isInsideView(marker, mapSize));
    const objectNamesOutsideView = new Set(markersOutsideView.map((marker) => marker.options.title));

    this.removeIndicatorsNotIn(objectNamesOutsideView);
    markersOutsideView.forEach((marker) => this.placeIndicator(marker, mapSize));
  }

  destroy() {
    this.indicatorsByObjectName.clear();
    this.container.remove();
  }

  isInsideView(marker, mapSize) {
    const point = this.map.latLngToContainerPoint(marker.getLatLng());

    return point.x >= 0 && point.x <= mapSize.x && point.y >= 0 && point.y <= mapSize.y;
  }

  removeIndicatorsNotIn(objectNamesToKeep) {
    this.indicatorsByObjectName.forEach((indicator, objectName) => {
      if (objectNamesToKeep.has(objectName)) {
        return;
      }

      indicator.button.remove();
      this.indicatorsByObjectName.delete(objectName);
    });
  }

  placeIndicator(marker, mapSize) {
    const objectName = marker.options.title;
    const indicator = this.indicatorsByObjectName.get(objectName) ?? this.createIndicator(objectName);
    indicator.marker = marker;

    const center = { x: mapSize.x / 2, y: mapSize.y / 2 };
    const markerPoint = this.map.latLngToContainerPoint(marker.getLatLng());
    const deltaX = markerPoint.x - center.x;
    const deltaY = markerPoint.y - center.y;

    const edgeHalfWidth = Math.max(center.x - EDGE_MARGIN, 0);
    const edgeHalfHeight = Math.max(center.y - EDGE_MARGIN, 0);
    const scaleToVerticalEdges = deltaX === 0 ? Infinity : edgeHalfWidth / Math.abs(deltaX);
    const scaleToHorizontalEdges = deltaY === 0 ? Infinity : edgeHalfHeight / Math.abs(deltaY);
    const scaleToEdge = Math.min(scaleToVerticalEdges, scaleToHorizontalEdges);

    const angleInDegrees = Math.atan2(deltaY, deltaX) * 180 / Math.PI;
    indicator.button.style.left = `${center.x + deltaX * scaleToEdge}px`;
    indicator.button.style.top = `${center.y + deltaY * scaleToEdge}px`;
    indicator.button.style.transform = `translate(-50%, -50%) rotate(${angleInDegrees}deg)`;
  }

  createIndicator(objectName) {
    const button = document.createElement('button');
    button.type = 'button';
    button.className = INDICATOR_CLASS;
    button.title = objectName;
    button.setAttribute('aria-label', `Centrer la carte sur ${objectName}`);

    const indicator = { button, marker: null };
    L.DomEvent.disableClickPropagation(button);
    button.addEventListener('click', () => this.onIndicatorClick(indicator.marker));

    this.container.appendChild(button);
    this.indicatorsByObjectName.set(objectName, indicator);

    return indicator;
  }
}
