export const LIVE_COMPONENT_CONTENT_TYPE = 'application/vnd.live-component+html';
export const MAP_PAGE_VERSION_HEADER = 'X-Geoloc-Map-Version';
export const REFUSED_MAP_PAGE_HEADER = 'X-Geoloc-Map-Page-Refused';

export const OutdatedPageReason = Object.freeze({
  ANOTHER_VERSION: 'another-version',
  REFUSED_BY_SERVER: 'refused-by-server',
  FROZEN_COMPONENT: 'frozen-component',
});

function findOutdatedPageReason(response, openPageVersion) {
  const answeringVersion = response.headers.get(MAP_PAGE_VERSION_HEADER);
  if (answeringVersion !== null && openPageVersion !== null && answeringVersion !== openPageVersion) {
    return OutdatedPageReason.ANOTHER_VERSION;
  }

  if (response.headers.has(REFUSED_MAP_PAGE_HEADER)) {
    return OutdatedPageReason.REFUSED_BY_SERVER;
  }

  return null;
}

export function describeRefreshAnswer(response, openPageVersion) {
  return {
    hasNewPositions: response.headers.get('Content-Type')?.includes(LIVE_COMPONENT_CONTENT_TYPE) ?? false,
    outdatedPageReason: findOutdatedPageReason(response, openPageVersion),
  };
}
