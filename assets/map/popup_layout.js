const MARKER_ICON_WIDTH = 25;
const MARKER_ICON_HEIGHT = 41;
const POPUP_TIP_HEIGHT = 20;
const POPUP_DEFAULT_OFFSET_Y = 7;
const POPUP_GAP_TO_MARKER = 4;
const POPUP_BOTTOM_MARGIN = 10;
const FIT_SAFETY_MARGIN = 10;
const MAX_PADDING_RATIO_OF_MAP_SIZE = 0.8;
const POPUP_PLACEMENT_CLASS_PREFIX = 'map-popup-';

export const PopupPlacement = Object.freeze({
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

  switch (placement) {
    case PopupPlacement.Above:
      return [0, POPUP_DEFAULT_OFFSET_Y];
    case PopupPlacement.Below:
      return [0, popupSize.height + POPUP_GAP_TO_MARKER + POPUP_TIP_HEIGHT + MARKER_ICON_HEIGHT + POPUP_TIP_HEIGHT];
    case PopupPlacement.Right:
      return [distanceToMarkerSide + popupHalfWidth, popupSize.height / 2 + MARKER_ICON_HEIGHT / 2 + POPUP_TIP_HEIGHT];
    case PopupPlacement.Left:
      return [popupHalfWidth - popupSize.width - distanceToMarkerSide, popupSize.height / 2 + MARKER_ICON_HEIGHT / 2 + POPUP_TIP_HEIGHT];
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

export const applyPopupPlacement = (popup, placement) => {
  const popupSize = measurePopupElementSize(popup);
  if (popupSize === null) {
    return;
  }

  popup.options.offset = computePopupOffset(placement, popupSize);

  const popupClassList = popup.getElement().classList;
  PLACEMENTS_IN_TRY_ORDER.forEach((otherPlacement) => {
    popupClassList.remove(`${POPUP_PLACEMENT_CLASS_PREFIX}${otherPlacement}`);
  });
  popupClassList.add(`${POPUP_PLACEMENT_CLASS_PREFIX}${placement}`);

  popup.update();
};

export const applyKeptPopupPlacement = (marker) => {
  const keptPlacement = popupPlacementByObjectName.get(marker.options.title);
  if (keptPlacement === undefined || !marker.isPopupOpen()) {
    return;
  }

  applyPopupPlacement(marker.getPopup(), keptPlacement);
};

export const placePopupsWithoutOverlap = (map, markers) => {
  const markersWithOpenPopup = markers.filter((marker) => measureOpenPopupSize(marker) !== null);
  const markerPointByMarker = new Map(
    markersWithOpenPopup.map((marker) => [marker, map.latLngToContainerPoint(marker.getLatLng())]),
  );
  markersWithOpenPopup.sort((first, second) => markerPointByMarker.get(first).y - markerPointByMarker.get(second).y);

  popupPlacementByObjectName.clear();
  const placedBoxes = [];

  markersWithOpenPopup.forEach((marker) => {
    const popupSize = measureOpenPopupSize(marker);
    const markerPoint = markerPointByMarker.get(marker);

    const boxByPlacement = new Map(
      PLACEMENTS_IN_TRY_ORDER.map((placement) => [
        placement,
        translateBox(computePopupBoxAroundMarker(placement, popupSize), markerPoint),
      ]),
    );
    const freePlacement = PLACEMENTS_IN_TRY_ORDER.find((placement) => (
      placedBoxes.every((placedBox) => !boxesIntersect(boxByPlacement.get(placement), placedBox))
    ));
    const chosenPlacement = freePlacement ?? PopupPlacement.Above;

    placedBoxes.push(boxByPlacement.get(chosenPlacement));
    popupPlacementByObjectName.set(marker.options.title, chosenPlacement);
    applyPopupPlacement(marker.getPopup(), chosenPlacement);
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

const computeMarkerAndPopupExtents = (marker, popupSize) => {
  const popupBox = computePopupBoxAroundMarker(getKeptPlacement(marker), popupSize);

  return {
    left: Math.max(MARKER_ICON_WIDTH / 2, -popupBox.left),
    right: Math.max(MARKER_ICON_WIDTH / 2, popupBox.right),
    top: Math.max(MARKER_ICON_HEIGHT, -popupBox.top),
    bottom: Math.max(POPUP_BOTTOM_MARGIN, popupBox.bottom),
  };
};

export const computeFitPaddingForPopups = (map, markers, fallbackPadding) => {
  const extentsOfOpenPopups = markers
    .map((marker) => {
      const popupSize = measureOpenPopupSize(marker);
      return popupSize === null ? null : computeMarkerAndPopupExtents(marker, popupSize);
    })
    .filter((extents) => extents !== null);
  if (extentsOfOpenPopups.length === 0) {
    return { paddingTopLeft: fallbackPadding, paddingBottomRight: fallbackPadding };
  }

  const largestExtentOf = (side) => Math.max(...extentsOfOpenPopups.map((extents) => extents[side])) + FIT_SAFETY_MARGIN;

  const mapSize = map.getSize();
  const [scaledLeft, scaledRight] = scalePaddingToMapSize(largestExtentOf('left'), largestExtentOf('right'), mapSize.x);
  const [scaledTop, scaledBottom] = scalePaddingToMapSize(largestExtentOf('top'), largestExtentOf('bottom'), mapSize.y);

  return {
    paddingTopLeft: [scaledLeft, scaledTop],
    paddingBottomRight: [scaledRight, scaledBottom],
  };
};
