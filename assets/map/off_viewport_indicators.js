const EDGE_MARGIN = 20;
const INDICATOR_HALF_SIZE = 16;
const GAP_TO_CONTROLS = 4;
const INDICATOR_CLASS = 'map-off-viewport-indicator';
const BOTTOM_RIGHT_CONTROLS_SELECTOR = '.leaflet-bottom.leaflet-right';

export class OffViewportIndicators {
  constructor(L, map, onIndicatorClick) {
    this.L = L;
    this.map = map;
    this.onIndicatorClick = onIndicatorClick;
    this.indicatorsByObjectName = new Map();

    this.container = document.createElement('div');
    this.container.className = 'map-off-viewport-indicators';
    map.getContainer().appendChild(this.container);
  }

  update(markers) {
    const mapSize = this.map.getSize();
    const markersOutsideView = markers
      .map((marker) => ({ marker, markerPoint: this.map.latLngToContainerPoint(marker.getLatLng()) }))
      .filter(({ markerPoint }) => !this.isInsideView(markerPoint, mapSize));
    const objectNamesOutsideView = new Set(markersOutsideView.map(({ marker }) => marker.options.title));

    this.removeIndicatorsNotIn(objectNamesOutsideView);
    if (markersOutsideView.length === 0) {
      return;
    }

    const bottomRightControlsBox = this.measureBottomRightControlsBox();
    markersOutsideView.forEach(({ marker, markerPoint }) => this.placeIndicator(marker, markerPoint, mapSize, bottomRightControlsBox));
  }

  destroy() {
    this.container.remove();
  }

  isInsideView(point, mapSize) {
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

  // The Recentrer button and the attribution sit in that corner, above the indicators
  measureBottomRightControlsBox() {
    const controlsCorner = this.map.getContainer().querySelector(BOTTOM_RIGHT_CONTROLS_SELECTOR);
    if (!controlsCorner) {
      return null;
    }

    const cornerRect = controlsCorner.getBoundingClientRect();
    if (cornerRect.width === 0 || cornerRect.height === 0) {
      return null;
    }

    const containerRect = this.map.getContainer().getBoundingClientRect();
    return {
      left: cornerRect.left - containerRect.left,
      top: cornerRect.top - containerRect.top,
    };
  }

  moveOutOfControlsBox(position, mapSize, controlsBox) {
    if (controlsBox === null) {
      return position;
    }

    const clearance = INDICATOR_HALF_SIZE + GAP_TO_CONTROLS;
    const isOverlappingControls = position.x + clearance > controlsBox.left && position.y + clearance > controlsBox.top;
    if (!isOverlappingControls) {
      return position;
    }

    const movedUpAlongRightEdge = { x: position.x, y: controlsBox.top - clearance };
    const movedLeftAlongBottomEdge = { x: controlsBox.left - clearance, y: position.y };
    const isOnRightEdge = position.x >= mapSize.x - EDGE_MARGIN - 1;
    const isOnBottomEdge = position.y >= mapSize.y - EDGE_MARGIN - 1;
    if (isOnRightEdge && isOnBottomEdge) {
      const distanceMovingUp = position.y - movedUpAlongRightEdge.y;
      const distanceMovingLeft = position.x - movedLeftAlongBottomEdge.x;

      return distanceMovingUp <= distanceMovingLeft ? movedUpAlongRightEdge : movedLeftAlongBottomEdge;
    }

    return isOnRightEdge ? movedUpAlongRightEdge : movedLeftAlongBottomEdge;
  }

  placeIndicator(marker, markerPoint, mapSize, bottomRightControlsBox) {
    const objectName = marker.options.title;
    const indicator = this.indicatorsByObjectName.get(objectName) ?? this.createIndicator(objectName);
    indicator.marker = marker;

    const center = { x: mapSize.x / 2, y: mapSize.y / 2 };
    const deltaX = markerPoint.x - center.x;
    const deltaY = markerPoint.y - center.y;

    const edgeHalfWidth = Math.max(center.x - EDGE_MARGIN, 0);
    const edgeHalfHeight = Math.max(center.y - EDGE_MARGIN, 0);
    const scaleToVerticalEdges = deltaX === 0 ? Infinity : edgeHalfWidth / Math.abs(deltaX);
    const scaleToHorizontalEdges = deltaY === 0 ? Infinity : edgeHalfHeight / Math.abs(deltaY);
    const scaleToEdge = Math.min(scaleToVerticalEdges, scaleToHorizontalEdges);

    const angleInDegrees = Math.atan2(deltaY, deltaX) * 180 / Math.PI;
    const position = this.moveOutOfControlsBox(
      { x: center.x + deltaX * scaleToEdge, y: center.y + deltaY * scaleToEdge },
      mapSize,
      bottomRightControlsBox,
    );
    indicator.button.style.left = `${position.x}px`;
    indicator.button.style.top = `${position.y}px`;
    indicator.button.style.transform = `translate(-50%, -50%) rotate(${angleInDegrees}deg)`;
  }

  createIndicator(objectName) {
    const button = document.createElement('button');
    button.type = 'button';
    button.className = INDICATOR_CLASS;
    button.title = objectName;
    button.setAttribute('aria-label', `Centrer la carte sur ${objectName}`);

    const indicator = { button, marker: null };
    this.L.DomEvent.disableClickPropagation(button);
    button.addEventListener('click', () => this.onIndicatorClick(indicator.marker));

    this.container.appendChild(button);
    this.indicatorsByObjectName.set(objectName, indicator);

    return indicator;
  }
}
