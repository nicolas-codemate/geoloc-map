const MARKER_ICON_WIDTH = 25;
const MARKER_ICON_HEIGHT = 41;
const POPUP_TIP_HEIGHT = 20;
const POPUP_DEFAULT_OFFSET_Y = 7;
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

// Leaflet anchors a popup at the marker's popupAnchor (icon top), then moves it by this offset
const computePopupOffset = (placement, popupSize) => {
  const halfIconWidth = MARKER_ICON_WIDTH / 2;
  const distanceToMarkerSide = halfIconWidth + POPUP_GAP_TO_MARKER;
  const popupHalfWidth = Math.round(popupSize.width / 2);
  const sideOffsetY = popupSize.height / 2 + MARKER_ICON_HEIGHT / 2 + POPUP_TIP_HEIGHT;

  switch (placement) {
    case PopupPlacement.Above:
      return [0, POPUP_DEFAULT_OFFSET_Y];
    case PopupPlacement.Below:
      return [0, popupSize.height + POPUP_GAP_TO_MARKER + POPUP_TIP_HEIGHT + MARKER_ICON_HEIGHT + POPUP_TIP_HEIGHT];
    case PopupPlacement.Right:
      return [distanceToMarkerSide + popupHalfWidth, sideOffsetY];
    case PopupPlacement.Left:
      return [popupHalfWidth - popupSize.width - distanceToMarkerSide, sideOffsetY];
    default:
      throw new Error(`Unhandled popup placement: ${placement}`);
  }
};

// Box of the popup content, relative to the marker point (the bottom center of its icon)
const computePopupBoxAroundMarker = (placement, popupSize) => {
  const [offsetX, offsetY] = computePopupOffset(placement, popupSize);
  const left = offsetX - Math.round(popupSize.width / 2);
  const bottom = offsetY - MARKER_ICON_HEIGHT - POPUP_TIP_HEIGHT;

  return { left, right: left + popupSize.width, top: bottom - popupSize.height, bottom };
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

const applyPopupPlacement = (popup, placement, popupSize) => {
  popup.options.offset = computePopupOffset(placement, popupSize);

  const popupClassList = popup.getElement().classList;
  popupClassList.remove(...PLACEMENTS_IN_TRY_ORDER.map((otherPlacement) => `${POPUP_PLACEMENT_CLASS_PREFIX}${otherPlacement}`));
  popupClassList.add(`${POPUP_PLACEMENT_CLASS_PREFIX}${placement}`);

  popup.update();
};

export const applyKeptPopupPlacement = (marker) => {
  const keptPlacement = popupPlacementByObjectName.get(marker.options.title);
  if (keptPlacement === undefined) {
    return;
  }

  const popupSize = measureOpenPopupSize(marker);
  if (popupSize === null) {
    return;
  }

  applyPopupPlacement(marker.getPopup(), keptPlacement, popupSize);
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

  markersFromTopToBottom.forEach(({ marker, popupSize }) => {
    const markerPoint = markerPointByMarker.get(marker);
    const boxByPlacement = new Map(
      PLACEMENTS_IN_TRY_ORDER.map((placement) => [
        placement,
        translateBox(computePopupBoxAroundMarker(placement, popupSize), markerPoint),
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

const measureMarkersWithOpenPopup = (markers) => markers
  .map((marker) => ({ marker, popupSize: measureOpenPopupSize(marker) }))
  .filter(({ popupSize }) => popupSize !== null);

export const placePopupsWithoutOverlap = (map, markers) => {
  const markersWithOpenPopup = measureMarkersWithOpenPopup(markers);
  const placementByMarker = choosePopupPlacements(
    markersWithOpenPopup,
    (marker) => map.latLngToContainerPoint(marker.getLatLng()),
    map.getSize(),
  );

  popupPlacementByObjectName.clear();
  markersWithOpenPopup.forEach(({ marker, popupSize }) => {
    const placement = placementByMarker.get(marker);
    popupPlacementByObjectName.set(marker.options.title, placement);
    applyPopupPlacement(marker.getPopup(), placement, popupSize);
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

const computeMarkerAndPopupExtents = (placement, popupSize) => {
  const popupBox = computePopupBoxAroundMarker(placement, popupSize);

  return {
    left: Math.max(MARKER_ICON_WIDTH / 2, -popupBox.left),
    right: Math.max(MARKER_ICON_WIDTH / 2, popupBox.right),
    top: Math.max(MARKER_ICON_HEIGHT, -popupBox.top),
    bottom: Math.max(POPUP_BOTTOM_MARGIN, popupBox.bottom),
  };
};

const computeFitPaddingForPlacements = (mapSize, markersWithOpenPopup, placementByMarker) => {
  const extentsOfOpenPopups = markersWithOpenPopup.map(({ marker, popupSize }) => (
    computeMarkerAndPopupExtents(placementByMarker.get(marker), popupSize)
  ));
  const largestExtentOf = (side) => Math.max(...extentsOfOpenPopups.map((extents) => extents[side])) + FIT_SAFETY_MARGIN;

  return scaleFitPaddingToMapSize(mapSize, {
    left: largestExtentOf('left'),
    top: largestExtentOf('top'),
    right: largestExtentOf('right'),
    bottom: largestExtentOf('bottom'),
  });
};

// Same center and zoom as Leaflet's fitBounds() computes for these options
const computeFitView = (map, bounds, { paddingTopLeft, paddingBottomRight }, maxZoom) => {
  const totalPadding = [paddingTopLeft[0] + paddingBottomRight[0], paddingTopLeft[1] + paddingBottomRight[1]];
  const zoom = Math.min(maxZoom, map.getBoundsZoom(bounds, false, totalPadding));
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
export const computeFitPaddingForPopups = (map, markers, bounds, fallbackPadding, maxZoom) => {
  const mapSize = map.getSize();
  const markersWithOpenPopup = measureMarkersWithOpenPopup(markers);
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
