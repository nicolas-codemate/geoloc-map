const MARKER_ICON_HEIGHT = 41;
const POPUP_TIP_HEIGHT = 20;
const POPUP_BOTTOM_MARGIN = 10;
const FIT_SAFETY_MARGIN = 10;
const MAX_PADDING_RATIO_OF_MAP_SIZE = 0.8;

const measureOpenPopupSize = (marker) => {
  if (!marker.isPopupOpen()) {
    return null;
  }

  const popupElement = marker.getPopup().getElement();
  if (!popupElement) {
    return null;
  }

  return { width: popupElement.offsetWidth, height: popupElement.offsetHeight };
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

export const computeFitPaddingForPopups = (map, markers, fallbackPadding) => {
  const openPopupSizes = markers.map(measureOpenPopupSize).filter((popupSize) => popupSize !== null);
  if (openPopupSizes.length === 0) {
    return { paddingTopLeft: fallbackPadding, paddingBottomRight: fallbackPadding };
  }

  const largestPopupWidth = Math.max(...openPopupSizes.map((popupSize) => popupSize.width));
  const largestPopupHeight = Math.max(...openPopupSizes.map((popupSize) => popupSize.height));

  const paddingTop = MARKER_ICON_HEIGHT + POPUP_TIP_HEIGHT + largestPopupHeight + FIT_SAFETY_MARGIN;
  const paddingBottom = POPUP_BOTTOM_MARGIN + FIT_SAFETY_MARGIN;
  const paddingSide = largestPopupWidth / 2 + FIT_SAFETY_MARGIN;

  const mapSize = map.getSize();
  const [scaledLeft, scaledRight] = scalePaddingToMapSize(paddingSide, paddingSide, mapSize.x);
  const [scaledTop, scaledBottom] = scalePaddingToMapSize(paddingTop, paddingBottom, mapSize.y);

  return {
    paddingTopLeft: [scaledLeft, scaledTop],
    paddingBottomRight: [scaledRight, scaledBottom],
  };
};
