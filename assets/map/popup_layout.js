const POPUP_TIP_HEIGHT = 20;
const POPUP_GAP_TO_MARKER = 4;
const POPUP_BOTTOM_MARGIN = 10;
const FIT_SAFETY_MARGIN = 10;
const MAX_PADDING_RATIO_OF_MAP_SIZE = 0.8;
const MAXIMUM_FIT_PLACEMENT_ROUNDS = 3;
const POPUP_PLACEMENT_CLASS_PREFIX = 'map-popup-';

const PopupPlacement = Object.freeze({
  Above: 'above',
  Below: 'below',
  Right: 'right',
  Left: 'left',
});

const PLACEMENTS_IN_TRY_ORDER = Object.values(PopupPlacement);

// Last placement of each object's popup, kept for the markers that are recreated at each refresh
const popupPlacementByObjectName = new Map();

const measurePopupElementSize = (popup) => {
  const popupElement = popup.getElement();
  if (!popupElement) {
    return null;
  }

  return { width: popupElement.offsetWidth, height: popupElement.offsetHeight };
};

const measureOpenPopupSize = (marker) => {
  if (!marker.isPopupOpen()) {
    return null;
  }

  return measurePopupElementSize(marker.getPopup());
};

// Leaflet icon options give a size, an anchor or an offset as a number, an [x, y] array or a point
const toCoordinatePair = (value) => {
  if (typeof value === 'number') {
    return { x: value, y: value };
  }

  if (Array.isArray(value)) {
    return { x: value[0], y: value[1] };
  }

  return { x: value.x, y: value.y };
};

// Icon box and popup anchor are relative to the marker point, which is the icon anchor
const readMarkerIconGeometry = (L, marker) => {
  const iconOptions = marker.options.icon.options;
  const markerElement = marker.getElement();
  const iconSize = iconOptions.iconSize !== undefined
    ? toCoordinatePair(iconOptions.iconSize)
    : { x: markerElement?.offsetWidth ?? 0, y: markerElement?.offsetHeight ?? 0 };

  let iconAnchor = { x: 0, y: 0 };
  if (iconOptions.iconAnchor !== undefined) {
    iconAnchor = toCoordinatePair(iconOptions.iconAnchor);
  } else if (iconOptions.iconSize !== undefined) {
    iconAnchor = { x: iconSize.x / 2, y: iconSize.y / 2 };
  }

  const popupAnchor = iconOptions.popupAnchor !== undefined ? toCoordinatePair(iconOptions.popupAnchor) : { x: 0, y: 0 };

  return {
    iconBox: {
      left: -iconAnchor.x,
      right: iconSize.x - iconAnchor.x,
      top: -iconAnchor.y,
      bottom: iconSize.y - iconAnchor.y,
    },
    popupAnchor,
    defaultPopupOffsetY: toCoordinatePair(L.Popup.prototype.options.offset).y,
  };
};

const createBox = (left, top, popupSize) => ({
  left,
  right: left + popupSize.width,
  top,
  bottom: top + popupSize.height,
});

// Box of the popup content, relative to the marker point
const computePopupBoxAroundMarker = (placement, popupSize, { iconBox, defaultPopupOffsetY }) => {
  const iconCenterX = (iconBox.left + iconBox.right) / 2;
  const iconMiddleY = (iconBox.top + iconBox.bottom) / 2;
  const horizontallyCenteredLeft = iconCenterX - Math.round(popupSize.width / 2);
  const verticallyCenteredTop = iconMiddleY - popupSize.height / 2;

  switch (placement) {
    case PopupPlacement.Above: {
      const bottom = iconBox.top + defaultPopupOffsetY - POPUP_TIP_HEIGHT;
      return createBox(horizontallyCenteredLeft, bottom - popupSize.height, popupSize);
    }
    case PopupPlacement.Below:
      return createBox(horizontallyCenteredLeft, iconBox.bottom + POPUP_GAP_TO_MARKER + POPUP_TIP_HEIGHT, popupSize);
    case PopupPlacement.Right:
      return createBox(iconBox.right + POPUP_GAP_TO_MARKER, verticallyCenteredTop, popupSize);
    case PopupPlacement.Left:
      return createBox(iconBox.left - POPUP_GAP_TO_MARKER - popupSize.width, verticallyCenteredTop, popupSize);
    default:
      throw new Error(`Unhandled popup placement: ${placement}`);
  }
};

// Leaflet puts the popup tip at the popupAnchor of the icon, then moves the popup by this offset
const computePopupOffset = (placement, popupSize, iconGeometry) => {
  const popupBox = computePopupBoxAroundMarker(placement, popupSize, iconGeometry);
  const { popupAnchor } = iconGeometry;

  return [
    popupBox.left + Math.round(popupSize.width / 2) - popupAnchor.x,
    popupBox.bottom - popupAnchor.y + POPUP_TIP_HEIGHT,
  ];
};

const translateBox = (box, point) => ({
  left: box.left + point.x,
  right: box.right + point.x,
  top: box.top + point.y,
  bottom: box.bottom + point.y,
});

const boxesIntersect = (firstBox, secondBox) => (
  firstBox.left < secondBox.right
  && firstBox.right > secondBox.left
  && firstBox.top < secondBox.bottom
  && firstBox.bottom > secondBox.top
);

const getKeptPlacement = (marker) => popupPlacementByObjectName.get(marker.options.title) ?? PopupPlacement.Above;

const applyPopupPlacement = (popup, placement, popupSize, iconGeometry) => {
  const placementClass = `${POPUP_PLACEMENT_CLASS_PREFIX}${placement}`;
  const popupClassList = popup.getElement().classList;
  if (!popupClassList.contains(placementClass)) {
    popupClassList.remove(...PLACEMENTS_IN_TRY_ORDER.map((otherPlacement) => `${POPUP_PLACEMENT_CLASS_PREFIX}${otherPlacement}`));
    popupClassList.add(placementClass);
  }

  const [offsetX, offsetY] = computePopupOffset(placement, popupSize, iconGeometry);
  const currentOffset = toCoordinatePair(popup.options.offset);
  const isOffsetUnchanged = currentOffset.x === offsetX && currentOffset.y === offsetY;
  if (isOffsetUnchanged) {
    return;
  }

  // Leaflet has no setter for the offset of a popup that is already open
  popup.options.offset = [offsetX, offsetY];
  popup.update();
};

// Leaflet centres the popup with the width it measured at its last update: a width that changes later
// (the Leaflet stylesheet arriving after the popups opened) leaves it off-centre until an update.
// Returns the function that stops the observation.
export const observePopupSizeChanges = (popup) => {
  const popupSizeObserver = new ResizeObserver(() => popup.update());
  popupSizeObserver.observe(popup.getElement());

  return () => popupSizeObserver.disconnect();
};

export const applyKeptPopupPlacement = (L, marker) => {
  const keptPlacement = popupPlacementByObjectName.get(marker.options.title);
  if (keptPlacement === undefined) {
    return;
  }

  const popupSize = measureOpenPopupSize(marker);
  if (popupSize === null) {
    return;
  }

  applyPopupPlacement(marker.getPopup(), keptPlacement, popupSize, readMarkerIconGeometry(L, marker));
};

const isBoxInsideMap = (box, mapSize) => (
  box.left >= 0
  && box.top >= 0
  && box.right <= mapSize.x
  && box.bottom <= mapSize.y
);

// A popup cut by the map edge is worse than two popups overlapping: inside the map comes first, then free of other popups
const choosePopupPlacements = (markersWithPopupSize, markerPointOf, mapSize) => {
  const markerPointByMarker = new Map(
    markersWithPopupSize.map(({ marker }) => [marker, markerPointOf(marker)]),
  );
  const markersFromTopToBottom = [...markersWithPopupSize].sort(
    (first, second) => markerPointByMarker.get(first.marker).y - markerPointByMarker.get(second.marker).y,
  );

  const placementByMarker = new Map();
  const placedBoxes = [];

  markersFromTopToBottom.forEach(({ marker, popupSize, iconGeometry }) => {
    const markerPoint = markerPointByMarker.get(marker);
    const boxByPlacement = new Map(
      PLACEMENTS_IN_TRY_ORDER.map((placement) => [
        placement,
        translateBox(computePopupBoxAroundMarker(placement, popupSize, iconGeometry), markerPoint),
      ]),
    );
    const isInsideMap = (placement) => isBoxInsideMap(boxByPlacement.get(placement), mapSize);
    const isFreeOfOtherPopups = (placement) => (
      placedBoxes.every((placedBox) => !boxesIntersect(boxByPlacement.get(placement), placedBox))
    );

    const chosenPlacement = PLACEMENTS_IN_TRY_ORDER.find((placement) => isInsideMap(placement) && isFreeOfOtherPopups(placement))
      ?? PLACEMENTS_IN_TRY_ORDER.find(isInsideMap)
      ?? PLACEMENTS_IN_TRY_ORDER.find(isFreeOfOtherPopups)
      ?? PopupPlacement.Above;

    placedBoxes.push(boxByPlacement.get(chosenPlacement));
    placementByMarker.set(marker, chosenPlacement);
  });

  return placementByMarker;
};

const measureMarkersWithOpenPopup = (L, markers) => markers
  .map((marker) => ({ marker, popupSize: measureOpenPopupSize(marker) }))
  .filter(({ popupSize }) => popupSize !== null)
  .map(({ marker, popupSize }) => ({ marker, popupSize, iconGeometry: readMarkerIconGeometry(L, marker) }));

export const placePopupsWithoutOverlap = (L, map, markers) => {
  const markersWithOpenPopup = measureMarkersWithOpenPopup(L, markers);
  const placementByMarker = choosePopupPlacements(
    markersWithOpenPopup,
    (marker) => map.latLngToContainerPoint(marker.getLatLng()),
    map.getSize(),
  );

  popupPlacementByObjectName.clear();
  markersWithOpenPopup.forEach(({ marker, popupSize, iconGeometry }) => {
    const placement = placementByMarker.get(marker);
    popupPlacementByObjectName.set(marker.options.title, placement);
    applyPopupPlacement(marker.getPopup(), placement, popupSize, iconGeometry);
  });
};

// A small iframe must still fit the markers: the padding never takes more than 80 % of the map
const scalePaddingToMapSize = (paddingStart, paddingEnd, mapLength) => {
  const totalPadding = paddingStart + paddingEnd;
  const maximumPadding = mapLength * MAX_PADDING_RATIO_OF_MAP_SIZE;
  if (totalPadding <= maximumPadding) {
    return [paddingStart, paddingEnd];
  }

  const scaleRatio = maximumPadding / totalPadding;
  return [paddingStart * scaleRatio, paddingEnd * scaleRatio];
};

const scaleFitPaddingToMapSize = (mapSize, { left, top, right, bottom }) => {
  const [scaledLeft, scaledRight] = scalePaddingToMapSize(left, right, mapSize.x);
  const [scaledTop, scaledBottom] = scalePaddingToMapSize(top, bottom, mapSize.y);

  return {
    paddingTopLeft: [scaledLeft, scaledTop],
    paddingBottomRight: [scaledRight, scaledBottom],
  };
};

const computeMarkerAndPopupExtents = (placement, popupSize, iconGeometry) => {
  const popupBox = computePopupBoxAroundMarker(placement, popupSize, iconGeometry);
  const { iconBox } = iconGeometry;

  return {
    left: Math.max(-iconBox.left, -popupBox.left),
    right: Math.max(iconBox.right, popupBox.right),
    top: Math.max(-iconBox.top, -popupBox.top),
    bottom: Math.max(POPUP_BOTTOM_MARGIN, iconBox.bottom, popupBox.bottom),
  };
};

const computeFitPaddingForPlacements = (mapSize, markersWithOpenPopup, placementByMarker) => {
  const extentsOfOpenPopups = markersWithOpenPopup.map(({ marker, popupSize, iconGeometry }) => (
    computeMarkerAndPopupExtents(placementByMarker.get(marker), popupSize, iconGeometry)
  ));
  const largestExtentOf = (side) => Math.max(...extentsOfOpenPopups.map((extents) => extents[side])) + FIT_SAFETY_MARGIN;

  return scaleFitPaddingToMapSize(mapSize, {
    left: largestExtentOf('left'),
    top: largestExtentOf('top'),
    right: largestExtentOf('right'),
    bottom: largestExtentOf('bottom'),
  });
};

// Same center and zoom as Leaflet 1.9.4 Map._getBoundsCenterZoom() gives fitBounds(), with public methods only
const computeFitView = (map, bounds, { paddingTopLeft, paddingBottomRight }, maxZoom) => {
  const totalPadding = [paddingTopLeft[0] + paddingBottomRight[0], paddingTopLeft[1] + paddingBottomRight[1]];
  const boundsZoom = map.getBoundsZoom(bounds, false, totalPadding);
  const zoom = typeof maxZoom === 'number' ? Math.min(maxZoom, boundsZoom) : boundsZoom;
  if (zoom === Infinity) {
    return { center: bounds.getCenter(), zoom };
  }

  const paddingOffset = [
    (paddingBottomRight[0] - paddingTopLeft[0]) / 2,
    (paddingBottomRight[1] - paddingTopLeft[1]) / 2,
  ];
  const southWestPoint = map.project(bounds.getSouthWest(), zoom);
  const northEastPoint = map.project(bounds.getNorthEast(), zoom);
  const center = map.unproject(southWestPoint.add(northEastPoint).divideBy(2).add(paddingOffset), zoom);

  return { center, zoom };
};

const computeContainerPointInView = (map, latLng, view) => {
  const mapSize = map.getSize();
  const projectedPoint = map.project(latLng, view.zoom);
  const projectedCenter = map.project(view.center, view.zoom);

  return {
    x: projectedPoint.x - projectedCenter.x + mapSize.x / 2,
    y: projectedPoint.y - projectedCenter.y + mapSize.y / 2,
  };
};

const havePlacementsChanged = (previousPlacementByMarker, nextPlacementByMarker) => (
  [...nextPlacementByMarker].some(([marker, placement]) => previousPlacementByMarker.get(marker) !== placement)
);

// The placements depend on the view, and the view on the padding the placements need: a few rounds settle both
export const computeFitPaddingForPopups = (L, map, markers, bounds, fallbackPadding, maxZoom) => {
  const mapSize = map.getSize();
  const markersWithOpenPopup = measureMarkersWithOpenPopup(L, markers);
  if (markersWithOpenPopup.length === 0) {
    const [horizontalPadding, verticalPadding] = fallbackPadding;

    return scaleFitPaddingToMapSize(mapSize, {
      left: horizontalPadding,
      top: verticalPadding,
      right: horizontalPadding,
      bottom: verticalPadding,
    });
  }

  let placementByMarker = new Map(markersWithOpenPopup.map(({ marker }) => [marker, getKeptPlacement(marker)]));
  let fitPadding = computeFitPaddingForPlacements(mapSize, markersWithOpenPopup, placementByMarker);

  for (let round = 0; round < MAXIMUM_FIT_PLACEMENT_ROUNDS; round++) {
    const fitView = computeFitView(map, bounds, fitPadding, maxZoom);
    const placementByMarkerInFitView = choosePopupPlacements(
      markersWithOpenPopup,
      (marker) => computeContainerPointInView(map, marker.getLatLng(), fitView),
      mapSize,
    );
    if (!havePlacementsChanged(placementByMarker, placementByMarkerInFitView)) {
      break;
    }

    placementByMarker = placementByMarkerInFitView;
    fitPadding = computeFitPaddingForPlacements(mapSize, markersWithOpenPopup, placementByMarker);
  }

  return fitPadding;
};
